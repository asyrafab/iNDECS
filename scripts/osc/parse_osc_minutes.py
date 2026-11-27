#!/usr/bin/env python3
"""
Parse all JKOSC Minit Mesyuarat from output/osc-minutes/corpus.jsonl into:
  - output/osc-minutes/meetings_parsed.jsonl
  - output/osc-minutes/decisions.jsonl & decisions.csv
  - output/osc-minutes/kejuruteraan_landskap_candidates.jsonl & .csv
  - output/osc-minutes/parse_summary.json
"""

from __future__ import annotations

import csv
import json
import pathlib
import re
from collections import Counter
from typing import Any

MALAY_MONTHS = {
    "JANUARI": 1, "JAN": 1, "JANUARY": 1,
    "FEBRUARI": 2, "FEB": 2, "FEBRUARY": 2,
    "MAC": 3, "MAR": 3, "MARCH": 3,
    "APRIL": 4, "APR": 4,
    "MEI": 5, "MAY": 5,
    "JUN": 6, "JUNE": 6,
    "JULAI": 7, "JUL": 7, "JULY": 7,
    "OGOS": 8, "AUG": 8, "AUGUST": 8,
    "SEPTEMBER": 9, "SEP": 9, "SEPT": 9,
    "OKTOBER": 10, "OKT": 10, "OCT": 10, "OCTOBER": 10,
    "NOVEMBER": 11, "NOV": 11,
    "DISEMBER": 12, "DIS": 12, "DESEMBER": 12, "DISERMBER": 12, "DEC": 12, "DECEMBER": 12,
}

# Paper header matcher in JKOSC minutes (2007-2026)
PAPER_HEADING_RE = re.compile(
    r"(?im)^[ \t]*(?:(?P<sec>\d+(?:\.\d+){1,2})\.?[ \t]+)?"
    r"(?:\([ \t]*)?KERTAS[ \t]+(?:MESYUARAT|KERJA|PERAKUAN)[ \t]*"
    r"(?:BIL\.?[ \t]*:?[ \t]*)?"
    r"(?P<code>OSC[ \t]*/[ \t]*[A-Za-z]+(?:[ \t]*/[ \t]*[A-Za-z]+)?[ \t]*/[ \t]*\d+[ \t]*/[ \t]*\d{4}[ \t]*(?:\([ \t]*[A-Za-z0-9]+[ \t]*\))?)"
    r"[^\n]*$"
)

# Top-level section stopper (so the last paper in section 5 or 6 doesn't swallow section 7/8/9)
NEXT_MAJOR_SECTION_RE = re.compile(
    r"(?im)^[ \t]*(?:[456789]|1[012])\.0\b[ \t]+"
    r"(?:PEMBENTANGAN|PERBENTANGAN|PEMAKLUMAN|HAL-HAL|PENANGGUHAN|PENUTUP|KEPUTUSAN\s+PELAN)"
)

DECISION_HEADER_RE = re.compile(
    r"Keputusan\s+Mesyuarat(?:\s+Jawatankuasa)?\s+(?:Pusat\s+Setempat\s*\(?OSC\)?|OSC)\b[^:\n]{0,80}:?",
    re.IGNORECASE,
)

COMMITTEE_DECISION_CLAUSE_RE = re.compile(
    r"(?:Selepas\s+perbincangan|Setelah\s+(?:berbincang|perbincangan)|Jawatankuasa\s+berbincang)"
    r"[^.]{0,140}?\b(?:Jawatankuasa|Mesyuarat)\b.{0,1200}?(?=\n[ \t]*\d+\.\d+(?:\.\d+)?\b|\n[ \t]*Tindakan\s*:|\Z)"
    r"|"
    r"\b(?:Jawatankuasa|Mesyuarat)\s+(?!juga\b)(?:berbincang\s+dan\s+|turut\s+)?(?:bersetuju|memutuskan|berpendapat|meluluskan|menolak|menangguhkan)\s+"
    r"(?!mengesahkan\s+keputusan)(?!bahawa\s+keputusan\s+mesyuarat)(?!supaya\s+pelan\s+dan\s+surat)"
    r".{0,1200}?(?=\n[ \t]*\d+\.\d+(?:\.\d+)?\b|\n[ \t]*Tindakan\s*:|\Z)",
    re.IGNORECASE | re.DOTALL,
)


def norm_space(s: str | None) -> str:
    if not s:
        return ""
    return re.sub(r"\s+", " ", s.replace("<<<PAGE", " ").replace(">>>", " ")).strip()


def clean_page_markers(text: str) -> str:
    text = re.sub(r"<<<PAGE \d+>>>\s*", "\n", text)
    text = re.sub(r"(?m)^[ \t]*SULIT[ \t]*\d*[ \t]*SULIT?[ \t]*$", "", text)
    return text


def parse_malay_or_numeric_date(raw: str | None) -> str | None:
    if not raw:
        return None
    s = raw.upper().strip()
    # YYYY-MM-DD
    m = re.search(r"\b(20\d{2})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])\b", s)
    if m:
        return f"{m.group(1)}-{m.group(2)}-{m.group(3)}"
    # DD.MM.YYYY or DD/MM/YYYY or DD-MM-YYYY
    m = re.search(r"\b(0?[1-9]|[12]\d|3[01])[./-](0?[1-9]|1[0-2])[./-](20\d{2})\b", s)
    if m:
        return f"{int(m.group(3)):04d}-{int(m.group(2)):02d}-{int(m.group(1)):02d}"
    # DD MONTH YYYY
    m = re.search(r"\b(0?[1-9]|[12]\d|3[01])\s+([A-Z]+)\s+(20\d{2})\b", s)
    if m and m.group(2) in MALAY_MONTHS:
        return f"{int(m.group(3)):04d}-{MALAY_MONTHS[m.group(2)]:02d}-{int(m.group(1)):02d}"
    # DD-MON-YY (Oracle raw like 17-DEC-07)
    m = re.search(r"\b(0?[1-9]|[12]\d|3[01])-([A-Z]{3})-(\d{2})\b", s)
    if m and m.group(2) in MALAY_MONTHS:
        yr = 2000 + int(m.group(3))
        return f"{yr:04d}-{MALAY_MONTHS[m.group(2)]:02d}-{int(m.group(1)):02d}"
    return None


def parse_meeting_header(rec: dict[str, Any], clean_txt: str) -> dict[str, Any]:
    title = rec.get("title") or ""
    head = clean_txt[:3500]

    # Extract Bil / Year: check document header first (avoids DB title typos), then title
    bil_num: int | None = None
    bil_year: int | None = None
    is_khas = bool(re.search(r"\bKHAS\b", title + " " + head[:600], re.I))

    for src in (head[:800], title):
        m = re.search(r"(?:BIL\.?|KE[- ]?|YANG\s+KE[- ]?|\()\s*(\d{1,2})\s*[~/.-]\s*(20\d{2})", src, re.I)
        if m:
            bil_num = int(m.group(1))
            bil_year = int(m.group(2))
            break

    # Extract actual meeting date (prefer TARIKH : <date> in header, then PADA <date> in title, then record_date)
    meeting_date: str | None = None
    m_tarikh = re.search(r"TARIKH\s*:\s*([^\n]{6,45})", head, re.I)
    if m_tarikh:
        meeting_date = parse_malay_or_numeric_date(m_tarikh.group(1))
    if not meeting_date:
        m_pada = re.search(r"PADA\s+([^\n(]{6,30})", title, re.I)
        if m_pada:
            meeting_date = parse_malay_or_numeric_date(m_pada.group(1))
    if not meeting_date:
        meeting_date = parse_malay_or_numeric_date(rec.get("record_date"))

    if meeting_date and bil_year and abs(int(meeting_date[:4]) - bil_year) >= 1 and int(meeting_date[:4]) >= 2007:
        # Secretariat typo in year (e.g. 'PADA 23.2.2011 BIL 4/2010')
        bil_year = int(meeting_date[:4])

    if not bil_year and meeting_date:
        bil_year = int(meeting_date[:4])

    venue = None
    m_tempat = re.search(r"TEMPAT\s*:\s*([^\n]{4,120})", head, re.I)
    if m_tempat:
        venue = norm_space(m_tempat.group(1))

    chair = None
    m_chair = re.search(r"([^\n]{5,90}?)\s*[-–]\s*Pengerusi", head, re.I)
    if m_chair:
        chair = norm_space(m_chair.group(1))

    if bil_year and bil_num is not None:
        canonical_key = f"JKOSC-{bil_year}-{bil_num:02d}" + ("-KHAS" if is_khas else "")
    elif bil_year and is_khas:
        canonical_key = f"JKOSC-{bil_year}-KHAS-{rec['record_id']}"
    else:
        canonical_key = f"JKOSC-{rec['source']}-{rec['record_id']}"

    return {
        "canonical_meeting_key": canonical_key,
        "meeting_number": f"{bil_num:02d}/{bil_year}" if (bil_num is not None and bil_year) else (f"KHAS/{bil_year}" if bil_year else title[:30]),
        "bil": bil_num,
        "year": bil_year,
        "is_special": is_khas,
        "meeting_date": meeting_date,
        "venue": venue,
        "chairperson": chair,
    }


def normalise_paper_code(raw: str) -> tuple[str, str, str | None]:
    """Return (canonical_code, category_code, district_letter)."""
    s = re.sub(r"\s+", "", raw.upper())
    m = re.match(r"^OSC/([A-Z]+(?:/[A-Z]+)?)/0*(\d+)/(\d{4})(?:\(([A-Z0-9]+)\))?$", s)
    if not m:
        return s, "OTHER", None
    cat, num, yr, dist = m.group(1), m.group(2), m.group(3), m.group(4)
    if cat == "OKM":
        cat = "PKM"
    elif cat == "BGN/BGN":
        cat = "BGN"
    canon = f"OSC/{cat}/{int(num)}/{yr}" + (f"({dist})" if dist else "")
    return canon, cat, dist


def map_paper_department_and_type(cat: str, title: str) -> tuple[str, str]:
    up = title.upper()
    if cat in ("PKM", "PTJ", "RAYUAN/PKM", "PKM/RAYUAN", "BATAL/PKM", "FPJ", "ZON"):
        return "JPBD", "PKM"
    if cat in ("BGN", "BGN/RAYUAN", "CCC"):
        return "JBANG", "PB"
    if cat in ("KEJ", "JP"):
        if "KERJA TANAH" in up or "KTUP" in up:
            return "JKEJ", "PKT"
        return "JKEJ", "PKP"
    if cat == "RAYUAN":
        if "PELAN BANGUNAN" in up or "MPSP/40/" in up or "MBSP/40/" in up:
            return "JBANG", "PB"
        if "JALAN DAN PARIT" in up or "MPSP/50/10" in up or "MBSP/50/10" in up:
            return "JKEJ", "PKP"
        if "KERJA TANAH" in up or "MPSP/50/9" in up or "MBSP/50/9" in up:
            return "JKEJ", "PKT"
        if "LANDSKAP" in up or "LANSKAP" in up or "POKOK" in up:
            return "JLAND", "PL"
        return "JPBD", "PKM"
    return "OSC", "OTHER"


def map_district(raw: str | None, fallback_text: str = "") -> str | None:
    for candidate in (raw or "", fallback_text):
        u = candidate.upper().strip()
        if u in ("U", "SPU") or "SEBERANG PERAI UTARA" in u or re.search(r"\bSPU\b", u):
            return "Seberang Perai Utara"
        if u in ("T", "SPT") or "SEBERANG PERAI TENGAH" in u or re.search(r"\bSPT\b", u):
            return "Seberang Perai Tengah"
        if u in ("S", "SPS") or "SEBERANG PERAI SELATAN" in u or re.search(r"\bSPS\b", u):
            return "Seberang Perai Selatan"
    return None


def classify_decision(text: str) -> str:
    u = re.sub(r"\s+", " ", text.upper()).strip()
    if not u:
        return "TIDAK_DINYATAKAN"
    # Direct short table tokens first
    if re.match(r"^BATAL\b", u) or "DIBATALKAN" in u:
        return "BATAL"
    if re.match(r"^TARIK\s*BALIK\b", u) or "DITARIK BALIK" in u:
        return "TARIK_BALIK"
    if re.match(r"^TOLAK\b", u) or "TIDAK MELULUSKAN" in u or "MENOLAK" in u or "DITOLAK" in u or "TIDAK DILULUSKAN" in u:
        return "TOLAK"
    if re.match(r"^TANGGUH\b", u) or "MENANGGUHKAN" in u or "DITANGGUHKAN" in u or "DITANGGUH" in u:
        return "TANGGUH"
    if "LULUS BERSYARAT" in u or "MELULUSKAN DENGAN SYARAT" in u or ("MELULUSKAN" in u and "DENGAN SYARAT" in u) or ("DILULUSKAN" in u and "SYARAT" in u):
        return "LULUS_BERSYARAT"
    if re.match(r"^LULUS\b", u) or "MELULUSKAN" in u or "DILULUSKAN" in u or "BERSETUJU MELULUSKAN" in u or "TIADA HALANGAN" in u:
        return "LULUS"
    if "MAKLUMAN" in u or "AMBIL MAKLUM" in u:
        return "MAKLUMAN"
    return "LAIN_LAIN"


def extract_labeled_value(block: str, label_regex: str) -> str | None:
    m = re.search(
        rf"(?im)^[ \t]*(?:{label_regex})[ \t]*:[ \t]*([^\n]+(?:\n[ \t]{{10,}}[^\n:]+)?)",
        block,
    )
    if m:
        val = norm_space(m.group(1))
        if val and val not in ("-", "Tiada", "TIADA"):
            return val[:300]
    return None


def extract_lots_from_text(text: str) -> list[str]:
    m = re.search(
        r"(?i)\b(?:di\s+atas\s+)?((?:sebahagian\s+|sbhg\.?\s+)?(?:lot|pt|plot)\s+[0-9A-Za-z,./&\-\s()]{1,140}?)(?=\s*,\s*(?:jalan|lorong|mukim|mk\.?|seksyen|sek\.?|bandar|daerah|seberang)|\n|$)",
        text,
    )
    if not m:
        return []
    raw = norm_space(m.group(1))
    tokens = [t.strip(" ,.;") for t in re.split(r"\s*(?:,|&|;|\bdan\b)\s*", raw, flags=re.I) if t.strip(" ,.;")]
    return [t[:100] for t in tokens[:25]]


def extract_mukim_from_text(text: str) -> str | None:
    m = re.search(r"(?i)\b(Mukim\s+\d+|Mk\.?\s*\d+|Seksyen\s+\d+|Sek\.?\s*\d+|Bandar\s+[A-Za-z ]{3,25})\b", text)
    if m:
        raw = norm_space(m.group(1))
        raw = re.sub(r"(?i)^Mk\.?\s*", "Mukim ", raw)
        raw = re.sub(r"(?i)^Sek\.?\s*", "Seksyen ", raw)
        return raw[:100]
    return None


def parse_paper_block(
    sec_no: str | None,
    heading_line: str,
    raw_code: str,
    block: str,
    meeting_info: dict[str, Any],
    rec: dict[str, Any],
) -> dict[str, Any]:
    canon_code, cat, dist_letter = normalise_paper_code(raw_code)
    head_zone = block[:2600]

    # Title: lines right after KERTAS MESYUARAT heading up to Pemohon / Perunding / Lokasi / Kertas mesyuarat ini / first X.Y.1 subclause
    after_heading = block[len(heading_line) :].lstrip()
    title_stop = re.search(
        r"(?im)^[ \t]*(?:Pemohon|Pemaju|Perunding|Arkitek|Lokasi|Koordinat|No\.?\s*Rujukan|No\.?\s*Fail|Kertas\s+mesyuarat\s+ini|\d+\.\d+\.\d+\b)",
        after_heading,
    )
    raw_title = after_heading[: title_stop.start()] if title_stop else after_heading[:600]
    title = norm_space(raw_title)
    if not title:
        # Older 2007-2012 format sometimes puts title inline or in x.y.1
        m_inline = re.search(r"(?is)\d+\.\d+\.1\.?\s+(.{20,500}?)(?=\n\s*\d+\.\d+\.2|\n\n|$)", block)
        title = norm_space(m_inline.group(1)) if m_inline else norm_space(heading_line)
    title = title[:1000]

    dept_id, app_type = map_paper_department_and_type(cat, title + " " + heading_line)

    applicant = extract_labeled_value(head_zone, r"Pemohon|Pemaju")
    if not applicant:
        m_inline_pem = re.search(r"\(\s*(?:Pemohon|Pemaju|Untuk)\s*:\s*([^)\n]{3,140})\)", head_zone, re.I)
        if m_inline_pem:
            applicant = norm_space(m_inline_pem.group(1))

    consultant = extract_labeled_value(head_zone, r"Perunding|Arkitek|Jururancang|PSP")
    location = extract_labeled_value(head_zone, r"Lokasi|Tempat")
    coords = extract_labeled_value(head_zone, r"Koordinat")
    dept_ref = extract_labeled_value(
        head_zone,
        r"No\.?\s*Rujukan(?:\s+Bangunan|\s+Jabatan|\s+Perancang|\s+Kejuruteraan)?|No\.?\s*Fail\s+Jabatan",
    )
    if not dept_ref:
        m_ref = re.search(
            r"\b((?:MBSP|MPSP)/\d{2}/[0-9A-Za-z/._\-]+(?:\s+(?:BAH|B|JIL|J)\.?\s*\d+)*(?:\s*\([0-9A-Za-z]+\))?)",
            block[:4000],
            re.IGNORECASE,
        )
        if m_ref and not m_ref.group(1).upper().startswith(("MBSP/15/", "MPSP/15/")):
            dept_ref = norm_space(m_ref.group(1))

    osc_ref = extract_labeled_value(head_zone, r"No\.?\s*Rujukan\s+OSC|No\.?\s*Fail\s+OSC")
    if not osc_ref:
        m_osc = re.search(r"\b((?:MBSP/|MPSP/)?15/[UTS]\d{1,3}-\d{4}/\d{3,5}[A-Za-z0-9 +()_.-]{0,35})", block[:4000], re.I)
        if m_osc:
            osc_ref = norm_space(m_osc.group(1))

    district = map_district(dist_letter, title + " " + (location or "") + " " + (osc_ref or ""))
    mukim = extract_mukim_from_text(title + " " + (location or ""))
    lots = extract_lots_from_text(title + " " + (location or ""))

    # Extract final decision from Keputusan Mesyuarat block (or last committee decision clause)
    decision_text = ""
    conditions_text = ""
    dec_hdrs = list(DECISION_HEADER_RE.finditer(block))
    if dec_hdrs:
        tail = block[dec_hdrs[-1].end() :]
        # Stop before "Jawatankuasa bersetuju mengesahkan keputusan" or "Tindakan :"
        stop_m = re.search(
            r"(?im)^[ \t]*(?:\d+\.\d+(?:\.\d+)?[ \t]+Jawatankuasa\s+(?:turut\s+)?bersetuju\s+mengesahkan|Tindakan\s*:)",
            tail,
        )
        dec_zone = tail[: stop_m.start()] if stop_m else tail[:3500]
        clauses = list(COMMITTEE_DECISION_CLAUSE_RE.finditer(dec_zone))
        if clauses:
            decision_text = norm_space(clauses[0].group(0))
            rest = dec_zone[clauses[0].end() :].strip()
            if rest:
                conditions_text = norm_space(rest)[:2000]
        else:
            decision_text = norm_space(dec_zone)[:1200]
    else:
        clauses = list(COMMITTEE_DECISION_CLAUSE_RE.finditer(block))
        if clauses:
            last_c = clauses[-1]
            decision_text = norm_space(last_c.group(0))
            rest = block[last_c.end() : last_c.end() + 2000]
            stop_m = re.search(r"(?im)^[ \t]*(?:\d+\.\d+(?:\.\d+)?[ \t]+Jawatankuasa.*mengesahkan|Tindakan\s*:)", rest)
            if stop_m:
                rest = rest[: stop_m.start()]
            conditions_text = norm_space(rest)[:2000]

    dec_code = classify_decision(decision_text)

    return {
        "item_kind": "paper",
        "canonical_meeting_key": meeting_info["canonical_meeting_key"],
        "meeting_number": meeting_info["meeting_number"],
        "meeting_date": meeting_info["meeting_date"],
        "meeting_year": meeting_info["year"],
        "source": rec["source"],
        "source_record_id": rec["record_id"],
        "local_path": rec["local_path"],
        "section_no": sec_no,
        "paper_code": canon_code,
        "paper_category": cat,
        "department_id": dept_id,
        "application_type_id": app_type,
        "sub_type": cat,
        "department_file_ref": dept_ref,
        "osc_file_ref": osc_ref,
        "title": title,
        "applicant_name": applicant,
        "consultant_name": consultant,
        "district": district,
        "mukim": mukim,
        "lots": lots,
        "location": location,
        "coordinates": coords,
        "decision_code": dec_code,
        "decision_date": meeting_info["meeting_date"],
        "decision_text": decision_text[:1500] if decision_text else None,
        "conditions_text": conditions_text or None,
    }


def parse_section8_tables(rec: dict[str, Any], meeting_info: dict[str, Any]) -> list[dict[str, Any]]:
    """Extract Kejuruteraan (KTUP/JP/LJUP) and Landskap (PL) table decisions, excluding Section 3 SLA tables."""
    items: list[dict[str, Any]] = []
    last_mode: str | None = None
    last_page: int = -10

    for tb in rec.get("tables", []):
        page = tb.get("page", 0)
        rows = tb.get("rows", [])
        if not rows:
            continue
        flat_top = " ".join(" ".join(r) for r in rows[:2]).upper()
        # Strictly skip Section 3 SLA reminder tables
        if "TAMAT TEMPOH" in flat_top or "BELUM DIKEMUKAKAN" in flat_top or "DALAM PIAGAM" in flat_top or "TARIKH ECOW" in flat_top:
            last_mode = None
            continue

        hdr0 = [c.upper().strip() for c in rows[0]]
        hdr_join = " | ".join(hdr0)

        mode: str | None = None
        start_row = 0
        if ("NO FAIL" in hdr_join or "NO. FAIL" in hdr_join) and "PERUNDING" in hdr_join and ("KEPUTUSAN" in hdr_join or "PERKARA" in hdr_join):
            mode = "LANDSKAP"
            start_row = 1
        elif ("NO FAIL" in hdr_join or "NO. FAIL" in hdr_join) and "JENIS PERMOHONAN" in hdr_join and ("PERKARA" in hdr_join or "KEPUTUSAN" in hdr_join):
            mode = "KEJURUTERAAN"
            start_row = 1
        elif page == last_page + 1 and last_mode is not None:
            # Check if headerless continuation page
            row_sample = " ".join(rows[0]).upper()
            if last_mode == "KEJURUTERAAN" and re.search(r"\b50/(?:9|10|23)-|\b(?:KTUP|JP|LJUP)\b", row_sample):
                mode = "KEJURUTERAAN"
                start_row = 0
            elif last_mode == "LANDSKAP" and re.search(r"\b45/200-|-\s*PL\b", row_sample):
                mode = "LANDSKAP"
                start_row = 0
        else:
            # Direct row-signature detection even if header row was split onto previous page text
            row_sample = " ".join(" ".join(r) for r in rows[:3]).upper()
            if re.search(r"\b50/(?:9|10|23)-\d", row_sample) and re.search(r"\b(?:LULUS|BATAL|TOLAK|TANGGUH)\b", row_sample) and "TAMAT TEMPOH" not in row_sample:
                mode = "KEJURUTERAAN"
                start_row = 0
            elif re.search(r"\b45/200-3/", row_sample) and re.search(r"\b(?:LULUS|BATAL|TOLAK|TANGGUH)\b", row_sample) and "TAMAT TEMPOH" not in row_sample:
                mode = "LANDSKAP"
                start_row = 0

        if not mode:
            continue

        last_mode = mode
        last_page = page

        for r in rows[start_row:]:
            cells = [norm_space(c) for c in r]
            if not any(cells):
                continue
            joined_r = " ".join(cells).upper()
            if "NO FAIL" in joined_r or "NO. FAIL" in joined_r or "TAMAT TEMPOH" in joined_r:
                continue

            # Strip leading Bil number column if present (e.g. '1.', '24', '')
            if len(cells) >= 8 and (re.match(r"^\d{1,3}\.?$", cells[0]) or cells[0] == ""):
                data_cells = cells[1:]
            else:
                data_cells = cells

            if len(data_cells) < 6:
                continue

            # Collapse extra empty split columns while keeping core fields aligned
            non_empty_tail = [c for c in data_cells[5:] if c]
            if mode == "KEJURUTERAAN":
                # Expected: [dept_ref, jenis, osc_ref, pemaju, daerah, mukim, lot, perkara]
                dept_ref = data_cells[0]
                jenis_raw = data_cells[1].upper()
                osc_ref = data_cells[2]
                applicant = data_cells[3]
                consultant = None
                daerah_raw = data_cells[4]
                mukim_raw = data_cells[5]
                lot_raw = data_cells[6] if len(data_cells) > 7 else (non_empty_tail[1] if len(non_empty_tail) > 2 else "")
                outcome_raw = non_empty_tail[-1] if non_empty_tail else ""

                if not dept_ref and not osc_ref and not applicant:
                    continue
                if "KTUP" in jenis_raw or "50/9-" in dept_ref:
                    app_type = "PKT"
                    sub_type = "KTUP"
                    type_label = "Pelan Kerja Tanah (KTUP)"
                elif "LJUP" in jenis_raw or "50/23-" in dept_ref:
                    app_type = "LJUP"
                    sub_type = "LJUP"
                    type_label = "Pelan Lampu Jalan (LJUP)"
                elif "JP" in jenis_raw or "50/10-" in dept_ref:
                    app_type = "PKP"
                    sub_type = "JP"
                    type_label = "Pelan Jalan dan Parit (JP)"
                else:
                    continue
                dept_id = "JKEJ"
            else:
                # Expected LANDSKAP: [dept_ref, osc_ref, pemaju, perunding, daerah, mukim, lot, keputusan]
                dept_ref = data_cells[0]
                osc_ref = data_cells[1]
                applicant = data_cells[2]
                consultant = data_cells[3]
                daerah_raw = data_cells[4]
                mukim_raw = data_cells[5]
                lot_raw = data_cells[6] if len(data_cells) > 7 else (non_empty_tail[1] if len(non_empty_tail) > 2 else "")
                outcome_raw = non_empty_tail[-1] if non_empty_tail else ""

                if not dept_ref and not osc_ref and not applicant:
                    continue
                if not re.search(r"45/200-|-\s*PL\b", dept_ref + " " + osc_ref, re.I):
                    continue
                dept_id = "JLAND"
                app_type = "PL"
                sub_type = "PL"
                type_label = "Pelan Landskap (PL)"

            dec_code = classify_decision(outcome_raw)
            if dec_code == "LAIN_LAIN" and not outcome_raw:
                continue

            # Check embedded decision date e.g. LULUS (21.12.2022)
            dec_date = parse_malay_or_numeric_date(outcome_raw) or meeting_info["meeting_date"]
            district = map_district(daerah_raw, osc_ref)
            mukim = norm_space(mukim_raw)
            if mukim and re.match(r"^\d+$", mukim):
                mukim = f"Mukim {mukim}"
            elif mukim:
                mukim = re.sub(r"(?i)^Mk\.?\s*", "Mukim ", mukim)
                mukim = re.sub(r"(?i)^Sek\.?\s*", "Seksyen ", mukim)

            lot_tokens = [
                t.strip(" ,.;")
                for t in re.split(r"\s*(?:,|&|;|\bdan\b)\s*", lot_raw, flags=re.I)
                if t.strip(" ,.;")
            ][:25]

            loc_parts = [p for p in (f"Lot {lot_raw}" if lot_raw and not lot_raw.upper().startswith(("LOT", "PT", "PLOT", "SBHG", "SEB")) else lot_raw, mukim, district) if p]
            loc_str = ", ".join(loc_parts)
            gen_title = f"{type_label} — {applicant or 'Pemohon Tidak Dinyatakan'}" + (f" ({loc_str})" if loc_str else "")

            items.append({
                "item_kind": "table_decision",
                "canonical_meeting_key": meeting_info["canonical_meeting_key"],
                "meeting_number": meeting_info["meeting_number"],
                "meeting_date": meeting_info["meeting_date"],
                "meeting_year": meeting_info["year"],
                "source": rec["source"],
                "source_record_id": rec["record_id"],
                "local_path": rec["local_path"],
                "section_no": "8.1" if mode == "KEJURUTERAAN" else "8.2",
                "paper_code": None,
                "paper_category": sub_type,
                "department_id": dept_id,
                "application_type_id": app_type,
                "sub_type": sub_type,
                "department_file_ref": dept_ref if dept_ref != "-" else None,
                "osc_file_ref": osc_ref if osc_ref != "-" else None,
                "title": gen_title[:1000],
                "applicant_name": applicant if applicant != "-" else None,
                "consultant_name": consultant if consultant and consultant != "-" else None,
                "district": district,
                "mukim": mukim or None,
                "lots": lot_tokens,
                "location": loc_str or None,
                "coordinates": None,
                "decision_code": dec_code,
                "decision_date": dec_date,
                "decision_text": outcome_raw,
                "conditions_text": None,
            })

    return items


def normalise_ref_key(ref: str | None) -> str:
    if not ref:
        return ""
    s = ref.replace("\u2013", "-").replace("\u2014", "-")
    s = re.sub(r"\s+", "", s.upper().strip())
    s = re.sub(r"^(?:BIL\.?)?\([0-9A-Z\-]+\)(?:DLM\.?)?", "", s)
    s = re.sub(r"^(?:MBSP|MPSP)/", "", s)
    return s.strip(".,; ")


def extract_osc_stem(osc_ref: str | None) -> str:
    """Extract base case key e.g. 15/S72-2608/1085 from MBSP/15/S72-2608/1085-KTUP."""
    if not osc_ref:
        return ""
    s = re.sub(r"\s+", "", osc_ref.upper())
    m = re.search(r"(15/[UTS]\d{1,3}-\d{4}/0*\d+)", s)
    return m.group(1) if m else ""


def main() -> int:
    repo_root = pathlib.Path(__file__).resolve().parents[2]
    osc_dir = repo_root / "output" / "osc-minutes"
    corpus_path = osc_dir / "corpus.jsonl"

    meetings_out: list[dict[str, Any]] = []
    raw_decisions: list[dict[str, Any]] = []

    # Read all corpus rows; prefer MEETING over MEETING_OLD when the exact same canonical_meeting_key exists twice
    corpus_rows = [json.loads(line) for line in corpus_path.read_text(encoding="utf-8").splitlines() if line.strip()]

    # Score records per canonical_meeting_key so duplicate uploads of the same meeting don't double-count decisions
    parsed_per_record: list[tuple[dict[str, Any], dict[str, Any], str]] = []
    best_record_for_meeting: dict[str, tuple[int, int, int]] = {}

    for idx, rec in enumerate(corpus_rows):
        txt = rec.get("text") or ""
        if not txt or rec["extract_status"].startswith(("no_local", "zero_byte", "password_", "skipped_")):
            continue
        # Skip non-minute Pelan Bangunan uploads
        if rec["source"] == "MEETING" and "MINIT" not in (rec["title"] or "").upper():
            continue

        clean_txt = clean_page_markers(txt)
        m_info = parse_meeting_header(rec, clean_txt)
        parsed_per_record.append((rec, m_info, clean_txt))

        key = m_info["canonical_meeting_key"]
        is_native = 0 if rec["extract_status"] == "ok_pdf_ocr" else 1
        priority = (1 if rec["source"] == "MEETING" else 0, is_native, len(clean_txt), rec["record_id"])
        if key not in best_record_for_meeting or priority > best_record_for_meeting[key]:
            best_record_for_meeting[key] = priority

    seen_meetings: set[str] = set()
    skipped_dup_meetings = 0

    for rec, m_info, clean_txt in parsed_per_record:
        key = m_info["canonical_meeting_key"]
        is_native = 0 if rec["extract_status"] == "ok_pdf_ocr" else 1
        prio = (1 if rec["source"] == "MEETING" else 0, is_native, len(clean_txt), rec["record_id"])
        if prio != best_record_for_meeting[key] or key in seen_meetings:
            skipped_dup_meetings += 1
            continue
        seen_meetings.add(key)

        # 1. Extract full presented papers (KERTAS MESYUARAT BIL. OSC/...)
        matches = list(PAPER_HEADING_RE.finditer(clean_txt))
        paper_items: list[dict[str, Any]] = []
        seen_codes_in_meeting: set[str] = set()

        for i, m in enumerate(matches):
            # Avoid matching inline references inside Section 3 tables if they lack a newline structure
            start = m.start()
            end = matches[i + 1].start() if i + 1 < len(matches) else len(clean_txt)
            chunk = clean_txt[start:end]
            # Clip at next major section (e.g. 7.0, 8.0, 9.0)
            maj = NEXT_MAJOR_SECTION_RE.search(chunk[len(m.group(0)) :])
            if maj:
                chunk = chunk[: len(m.group(0)) + maj.start()]
            # Must be a genuine presentation block (>180 chars), not a 1-line table mention
            if len(chunk.strip()) < 180:
                continue

            p_item = parse_paper_block(m.group("sec"), m.group(0), m.group("code"), chunk, m_info, rec)
            if p_item["paper_code"] in seen_codes_in_meeting:
                # Keep the longer / decided one if mentioned earlier in Perkara Berbangkit
                prev_idx = next(
                    (j for j, x in enumerate(paper_items) if x["paper_code"] == p_item["paper_code"]),
                    None,
                )
                if prev_idx is not None and p_item["decision_code"] != "TIDAK_DINYATAKAN":
                    paper_items[prev_idx] = p_item
                continue
            seen_codes_in_meeting.add(p_item["paper_code"])
            paper_items.append(p_item)

        # 2. Extract Section 8 Kejuruteraan & Landskap table decisions
        tbl_items = parse_section8_tables(rec, m_info)

        raw_decisions.extend(paper_items)
        raw_decisions.extend(tbl_items)

        meetings_out.append({
            **m_info,
            "source": rec["source"],
            "source_record_id": rec["record_id"],
            "source_title": rec["title"],
            "local_path": rec["local_path"],
            "extract_status": rec["extract_status"],
            "paper_decisions_count": len(paper_items),
            "table_decisions_count": len(tbl_items),
            "total_decisions_count": len(paper_items) + len(tbl_items),
        })

    # Build OSC stem -> project title map from presented PKM/BGN papers to enrich Section 8 Kejuruteraan/Landskap descriptions
    stem_to_project_title: dict[str, str] = {}
    for d in raw_decisions:
        if d["item_kind"] == "paper" and d.get("title"):
            st = extract_osc_stem(d.get("osc_file_ref"))
            if st and st not in stem_to_project_title:
                stem_to_project_title[st] = d["title"]

    # Build deduplicated Kejuruteraan (PKT, PKP, LJUP) & Landskap (PL) application candidates
    # Group by (application_type_id, canonical_ref_key) in chronological order so re-presentations update status cleanly
    kej_land_groups: dict[tuple[str, str], dict[str, Any]] = {}
    sorted_decisions = sorted(
        raw_decisions,
        key=lambda x: ((x.get("meeting_date") or "0000-00-00"), x.get("source_record_id") or 0),
    )

    for d in sorted_decisions:
        if d["department_id"] not in ("JKEJ", "JLAND"):
            continue
        app_type = d["application_type_id"]
        if app_type not in ("PKT", "PKP", "PL", "LJUP"):
            continue

        ref_key = (
            normalise_ref_key(d.get("department_file_ref"))
            or normalise_ref_key(d.get("osc_file_ref"))
            or d.get("paper_code")
            or f"{d['canonical_meeting_key']}-{d.get('applicant_name')}-{','.join(d.get('lots') or [])}"
        )
        gkey = (app_type, ref_key)
        st = extract_osc_stem(d.get("osc_file_ref"))
        sibling_title = stem_to_project_title.get(st) if st else None

        event = {
            "meeting_key": d["canonical_meeting_key"],
            "meeting_number": d["meeting_number"],
            "meeting_date": d["meeting_date"],
            "decision_date": d["decision_date"],
            "decision_code": d["decision_code"],
            "decision_text": d["decision_text"],
            "conditions_text": d["conditions_text"],
            "paper_code": d["paper_code"],
            "source": d["source"],
            "source_record_id": d["source_record_id"],
            "local_path": d["local_path"],
        }

        if gkey not in kej_land_groups:
            kej_land_groups[gkey] = {
                "application_type_id": app_type,
                "department_id": d["department_id"],
                "sub_type": d["sub_type"],
                "canonical_source_key": f"{app_type}:{ref_key}",
                "department_file_ref": d["department_file_ref"],
                "osc_file_ref": d["osc_file_ref"],
                "paper_code": d["paper_code"],
                "title": d["title"],
                "related_project_title": sibling_title,
                "applicant_name": d["applicant_name"],
                "consultant_name": d["consultant_name"],
                "district": d["district"],
                "mukim": d["mukim"],
                "lots": d["lots"],
                "location": d["location"],
                "coordinates": d["coordinates"],
                "first_meeting_date": d["meeting_date"],
                "latest_decision_date": d["decision_date"] or d["meeting_date"],
                "latest_decision_code": d["decision_code"],
                "latest_decision_text": d["decision_text"],
                "latest_conditions_text": d["conditions_text"],
                "latest_meeting_number": d["meeting_number"],
                "latest_local_path": d["local_path"],
                "osc_events": [event],
            }
        else:
            existing = kej_land_groups[gkey]
            existing["osc_events"].append(event)
            existing["latest_decision_date"] = d["decision_date"] or d["meeting_date"] or existing["latest_decision_date"]
            existing["latest_decision_code"] = d["decision_code"]
            existing["latest_decision_text"] = d["decision_text"] or existing["latest_decision_text"]
            existing["latest_conditions_text"] = d["conditions_text"] or existing["latest_conditions_text"]
            existing["latest_meeting_number"] = d["meeting_number"]
            existing["latest_local_path"] = d["local_path"]
            for fld in ("department_file_ref", "osc_file_ref", "paper_code", "applicant_name", "consultant_name", "district", "mukim", "location", "coordinates"):
                if not existing.get(fld) and d.get(fld):
                    existing[fld] = d[fld]
            if not existing.get("lots") and d.get("lots"):
                existing["lots"] = d["lots"]
            if not existing.get("related_project_title") and sibling_title:
                existing["related_project_title"] = sibling_title

    kej_land_list = list(kej_land_groups.values())

    # Write outputs
    (osc_dir / "meetings_parsed.jsonl").write_text(
        "\n".join(json.dumps(m, ensure_ascii=False) for m in meetings_out) + "\n",
        encoding="utf-8",
    )
    (osc_dir / "decisions.jsonl").write_text(
        "\n".join(json.dumps(d, ensure_ascii=False) for d in raw_decisions) + "\n",
        encoding="utf-8",
    )
    (osc_dir / "kejuruteraan_landskap_candidates.jsonl").write_text(
        "\n".join(json.dumps(c, ensure_ascii=False) for c in kej_land_list) + "\n",
        encoding="utf-8",
    )

    # Write CSVs
    csv_fields = [
        "item_kind", "canonical_meeting_key", "meeting_number", "meeting_date", "department_id",
        "application_type_id", "sub_type", "paper_code", "department_file_ref", "osc_file_ref",
        "decision_code", "decision_date", "applicant_name", "consultant_name", "district",
        "mukim", "lots", "title", "decision_text", "local_path",
    ]
    with (osc_dir / "decisions.csv").open("w", newline="", encoding="utf-8-sig") as cf:
        w = csv.DictWriter(cf, fieldnames=csv_fields)
        w.writeheader()
        for d in raw_decisions:
            row = {k: d.get(k) for k in csv_fields}
            row["lots"] = ", ".join(d.get("lots") or [])
            w.writerow(row)

    cand_fields = [
        "application_type_id", "department_id", "sub_type", "canonical_source_key",
        "department_file_ref", "osc_file_ref", "paper_code", "latest_decision_code",
        "first_meeting_date", "latest_decision_date", "latest_meeting_number",
        "applicant_name", "consultant_name", "district", "mukim", "lots",
        "title", "related_project_title", "latest_local_path",
    ]
    with (osc_dir / "kejuruteraan_landskap_candidates.csv").open("w", newline="", encoding="utf-8-sig") as cf:
        w = csv.DictWriter(cf, fieldnames=cand_fields)
        w.writeheader()
        for c in kej_land_list:
            row = {k: c.get(k) for k in cand_fields}
            row["lots"] = ", ".join(c.get("lots") or [])
            w.writerow(row)

    summary = {
        "canonical_meetings_parsed": len(meetings_out),
        "skipped_duplicate_meeting_files": skipped_dup_meetings,
        "total_decisions_extracted": len(raw_decisions),
        "by_item_kind": dict(Counter(d["item_kind"] for d in raw_decisions)),
        "by_department": dict(Counter(d["department_id"] for d in raw_decisions)),
        "by_application_type": dict(Counter(d["application_type_id"] for d in raw_decisions)),
        "by_decision_code": dict(Counter(d["decision_code"] for d in raw_decisions)),
        "kejuruteraan_landskap_unique_applications": len(kej_land_list),
        "kejuruteraan_landskap_by_type": dict(Counter(c["application_type_id"] for c in kej_land_list)),
        "kejuruteraan_landskap_by_decision": dict(Counter(c["latest_decision_code"] for c in kej_land_list)),
    }
    (osc_dir / "parse_summary.json").write_text(json.dumps(summary, indent=2, ensure_ascii=False), encoding="utf-8")
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
