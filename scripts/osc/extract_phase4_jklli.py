#!/usr/bin/env python3
r"""
Phase 4 JK Lalu Lintas dan Infrastruktur (JKLLI) Stream-Extractor for iNDECS Engineering (JKEJ).

Processes:
  - Phase 4A (2024-2026): MEETING / MEETING_FAIL (Mesyuarat JK Lalu Lintas dan Infrastruktur, JENIS IN ('K','KEP','M'))
    from \\10.10.1.115\wwwroot\E-Surat\storage\app\files
  - Phase 4B (2003-2024): MEETING_OLD KODJK = 4 (JK Lalu Lintas dan Infrastruktur, JENIS IN ('K','KM','M'))
    from \\10.10.1.115\wwwroot\E-Surat\storage\app\upload

Extracts structured traffic & infrastructure decisions:
  - file_reference (MBSP/50/... or MPSP/50/...)
  - paper_number (Kertas Mesyuarat Bil. X/YYYY)
  - meeting_number & decision_date
  - category:
      aliran_lalulintas (one-way streets, U-turns, traffic lights, speed humps, junctions)
      had_berat_kenderaan (5-ton lorry restrictions, heavy vehicle routes)
      naiktaraf_jalan_parit (road widening, bridges, monsoon drains, pump stations, flood mitigation)
      tlk_berkupon_petak (coupon parking gazette, OKU/season parking bays, bus stops)
      penutupan_jalan_utiliti (temporary road closures, utility trenching / IWK / TNB / PBA TMP)
      lain_lain_infrastruktur (streetlights, safety railings, general infrastructure)
  - road_names (primary & secondary streets)
  - taman_or_precinct, mukim, district
  - applicant_or_agency (MPKK, ADUN, JKR, PDC, IWK, Developer, etc.)
  - decision_code (LULUS, LULUS_PERCUBAAN, TOLAK, TANGGUH, MAKLUMAN)
  - summary_text & decision_text

Outputs:
  - output/jklli-kejuruteraan/phase4_manifest.jsonl
  - output/jklli-kejuruteraan/phase4_decisions.jsonl
  - output/jklli-kejuruteraan/phase4_summary.json
"""

from __future__ import annotations

import hashlib
import json
import pathlib
import re
import sys
import tempfile
from concurrent.futures import ProcessPoolExecutor, as_completed
from datetime import datetime
from typing import Any

import pymupdf

pymupdf.TOOLS.mupdf_display_errors(False)

ROOT_DIR = pathlib.Path(__file__).resolve().parents[2]
if str(ROOT_DIR) not in sys.path:
    sys.path.insert(0, str(ROOT_DIR))

from scripts.osc.extract_osc_corpus import extract_doc_file
from scripts.osc.extract_phase1_papers import (
    detect_magic_format,
    extract_docx_bytes,
    extract_odt_bytes,
    parse_oracle_date,
)
from scripts.perancang.extract_pkm_briefs import (
    clean_single_line,
    clean_ws,
    parse_date,
    parse_dms_coordinates,
)

JKEJ_FILE_REF_RE = re.compile(
    r"((?:MBSP|MPSP)\s*/\s*50\s*/\s*[0-9A-Za-z.\-/() ]{3,55})",
    re.IGNORECASE,
)

ROAD_TOKEN_RE = re.compile(
    r"\b((?:Jalan|Lorong|Persiaran|Lebuh|Lebuhraya|Lintang|Susur|Jambatan)\s+(?:Susur\s+)?[A-Z0-9][A-Za-z0-9 './\-]{2,52}?)"
    r"(?=\s*(?:,|\.|;|\(|\bdari\b|\bhingga\b|\bke\b|\bdan\b|\btermasuk\b|\bberhadapan\b|\bbersebelahan\b|\bdi\b|\bTaman\b|\bBandar\b|\bKampung\b|\bMukim\b|\bSeberang\b|\n|\||$))",
    re.IGNORECASE,
)

TAMAN_TOKEN_RE = re.compile(
    r"\b((?:Taman|Bandar|Kampung|Kg\.?|Kawasan\s+Perindustrian|Pusat\s+Perniagaan)\s+[A-Z0-9][A-Za-z0-9 '\-]{2,48}?)"
    r"(?=\s*(?:,|\.|;|\(|\bMukim\b|\bSeberang\b|\bPulau\b|\b1[234]\d{3}\b|\n|\||$))",
    re.IGNORECASE,
)

NOISE_ROAD_SUBSTRINGS = (
    "PERDA UTAMA",
    "SEHALA",
    "DUA HALA",
    "MASUK SAHAJA",
    "KELUAR SAHAJA",
    "UTAMA DAN",
    "BERKENAAN",
    "TERSEBUT",
    "SEDIA ADA",
    "SEDIADA",
    "NEGERI",
    "PERSEKUTUAN DARI",
    "ALTERNATIF",
    "KAMPUNG DAN",
    "AWAM",
    "BELAKANG",
    "SISI",
)


def classify_jklli_category(title: str, body: str = "") -> str:
    up = f"{title} {body[:800]}".upper()
    if re.search(r"HAD\s+BERAT|KENDERAAN\s+BERAT|\bLORI\b|\b5\s*TAN\b|LARANGAN\s+KENDERAAN", up):
        return "had_berat_kenderaan"
    if re.search(r"BERKUPON|PETAK\s+LETAK|TEMPAT\s+LETAK\s+KERETA|PETAK\s+KHAS|PETAK\s+OKU|HENTIAN\s+BAS|PONDOK\s+BAS|TEKSI", up):
        return "tlk_berkupon_petak"
    if re.search(r"PENUTUPAN\s+JALAN|PELAN\s+PENGURUSAN\s+LALU\s*LINTAS|\bTMP\b|KOREKAN\s+JALAN|PAIP\s+IWK|KABEL\s+TNB|PAIP\s+PBA", up):
        return "penutupan_jalan_utiliti"
    if re.search(r"PARIT\s+MONSOON|NAIK\s*TARAF\s+PARIT|SISTEM\s+PERPARITAN|BANJIR|KOLAM\s+TAKUNGAN|PELEBARAN\s+JALAN|JAMBATAN|NAIK\s*TARAF\s+JALAN", up):
        return "naiktaraf_jalan_parit"
    if re.search(r"JALAN\s+SEHALA|ALIRAN\s+LALU\s*LINTAS|BONGGOL|LAMPU\s+ISYARAT|PERSIMPANGAN|PUSINGAN\s+U|U[\s\-]*TURN|GARISAN\s+KUNING|PENGHADANG\s+JALAN", up):
        return "aliran_lalulintas"
    return "lain_lain_infrastruktur"


def extract_roads_and_precinct(title: str, text: str) -> tuple[list[str], str | None, str | None, str | None]:
    combined = f"{title}\n{text[:2500]}"
    roads: list[str] = []
    for m in ROAD_TOKEN_RE.finditer(combined):
        cand = clean_single_line(m.group(1)).strip(" ,.-:/")
        up_c = cand.upper()
        if len(cand) < 8 or any(bad in up_c for bad in NOISE_ROAD_SUBSTRINGS):
            continue
        # Normalize casing nicely while keeping Roman/numeric suffixes
        if not any(cand.upper() == r.upper() for r in roads):
            roads.append(cand[:120])
        if len(roads) >= 8:
            break

    taman = None
    for m_t in TAMAN_TOKEN_RE.finditer(combined):
        tc = clean_single_line(m_t.group(1)).strip(" ,.-:/")
        if "BANDAR PERDA" in tc.upper() and "MENARA BANDARAYA" in combined[:500].upper() and tc.upper() not in title.upper():
            continue
        taman = tc[:140]
        break

    up = combined.upper()
    district = None
    if "SEBERANG PERAI UTARA" in up or re.search(r"\b(?:S\.?P\.?U|BUTTERWORTH|KEPALA\s+BATAS|TASEK\s+GELUGOR|BERTAM|BAGAN\s+AJAM|TELUK\s+AIR\s+TAWAR|SUNGAI\s+DUA)\b", up):
        district = "Seberang Perai Utara"
    elif "SEBERANG PERAI TENGAH" in up or re.search(r"\b(?:S\.?P\.?T|BUKIT\s+MERTAJAM|PERAI|SEBERANG\s+JAYA|ALMA|JURU|PERMATANG\s+PAUH|BUKIT\s+TENGAH|BUKIT\s+MINYAK|SIMPANG\s+EMPAT\s+BM)\b", up):
        district = "Seberang Perai Tengah"
    elif "SEBERANG PERAI SELATAN" in up or re.search(r"\b(?:S\.?P\.?S|NIBONG\s+TEBAL|SIMPANG\s+AMPAT|JAWI|BATU\s+KAWAN|BANDAR\s+CASSIA|SUNGAI\s+BAKAP|VALDOR|BUKIT\s+TAMBUN)\b", up):
        district = "Seberang Perai Selatan"

    mukim = None
    m_mk = re.search(r"\b(MUKIM\s+\d{1,2}|SEKSYEN\s+\d{1,2})\b", combined, re.IGNORECASE)
    if m_mk:
        mukim = clean_single_line(m_mk.group(1)).title()

    return roads, taman, mukim, district


def classify_decision(text: str, is_paper_only: bool) -> tuple[str, str | None]:
    tail = text[-3500:] if len(text) > 3500 else text
    dec_txt: str | None = None
    m_hdr = re.search(r"(?:Keputusan|Selepas\s+perbincangan,\s*Jawatankuasa)\b", tail, re.IGNORECASE)
    if m_hdr:
        sub = tail[m_hdr.end() : m_hdr.end() + 950].lstrip(" :.\t\r\n")
        m_end = re.search(r"\n\s*(?:\d+\.\d+\s+Kertas|Tindakan\s*:|AGENDA|PENANGGUHAN)\b", sub, re.IGNORECASE)
        raw_d = sub[: m_end.start()] if m_end else sub[:750]
        if len(raw_d.strip()) >= 15:
            dec_txt = clean_single_line(raw_d)[:1000]
    probe = (dec_txt or tail).upper()

    if "TEMPOH PERCUBAAN" in probe:
        return "LULUS_PERCUBAAN", dec_txt
    if "MENOLAK" in probe or "TIDAK DILULUSKAN" in probe or "DITOLAK" in probe:
        return "TOLAK", dec_txt
    if "MENANGGUHKAN" in probe or "DITANGGUHKAN" in probe or "LAWATAN TAPAK" in probe:
        return "TANGGUH", dec_txt
    if "MEMPERAKUKAN" in probe or "MELULUSKAN" in probe or "TIADA HALANGAN" in probe or "BERSETUJU" in probe:
        return ("SYOR_JABATAN" if is_paper_only and not m_hdr else "LULUS"), dec_txt
    if "MAKLUMAN" in probe or "MENGAMBIL MAKLUM" in probe:
        return "MAKLUMAN", dec_txt
    return ("SYOR_JABATAN" if is_paper_only else "MAKLUMAN"), dec_txt


def parse_jklli_block(
    *,
    phase: str,
    source_kind: str,
    source_table: str,
    source_id: int,
    meeting_number: str | None,
    meeting_date: str | None,
    fallback_title: str,
    text: str,
    local_attachment_path: str | None,
    sha256: str | None,
) -> dict[str, Any] | None:
    head = text[:3000]

    file_ref = None
    m_ref = JKEJ_FILE_REF_RE.search(head)
    if m_ref:
        file_ref = re.sub(r"\s*/\s*", "/", clean_single_line(m_ref.group(1))).strip(" :.-|,(")[:120]

    paper_no = None
    m_pno = re.search(r"Kertas\s+Mesyuarat\s*(?:Bil\.?)?\s*:?\s*([0-9]{1,4})\s*/\s*([0-9]{2,4})", f"{fallback_title}\n{head}", re.IGNORECASE)
    if m_pno:
        yr_p = int(m_pno.group(2))
        if yr_p < 100:
            yr_p += 2000 if yr_p < 70 else 1900
        paper_no = f"JKLLI/KM/{int(m_pno.group(1))}/{yr_p}"

    if not meeting_number:
        m_mn = re.search(
            r"(?:INFRASTRUKTUR|LALU\s*LINTAS)[\s\S]{0,60}?(?:KE|BIL\.?)\s*[-:]?\s*(\d{1,3}\s*/\s*\d{2,4})",
            f"{fallback_title}\n{head}",
            re.IGNORECASE,
        )
        if m_mn:
            meeting_number = m_mn.group(1).replace(" ", "")

    if not meeting_date:
        m_dt = re.search(
            r"(?:PADA|TARIKH\s*:)\s*([0-9]{1,2}[./\-][0-9]{1,2}[./\-][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+\s+\d{4})",
            head,
            re.IGNORECASE,
        )
        if m_dt:
            meeting_date = parse_date(m_dt.group(1))

    # Proposal title (linear-time slice)
    title = fallback_title
    if len(title) < 35 or title.upper().startswith(("MESYUARAT", "KERTAS MESYUARAT", "KM")):
        m_th = re.search(r"\b(?:CADANGAN|PERMOHONAN|PEMBENTANGAN|KAJIAN|PELAKSANAAN)\s+", head, re.IGNORECASE)
        if m_th:
            sub_t = head[m_th.start() : m_th.start() + 500]
            m_tend = re.search(r"\n\s*(?:TUJUAN|LATAR\s+BELAKANG|4\.1\s+Asas|2\.1\.1|\d+\.\d+\.\d+)\b", sub_t, re.IGNORECASE)
            cand_t = clean_single_line(sub_t[: m_tend.start()] if m_tend else sub_t[:320])
            if len(cand_t) >= 20:
                title = cand_t

    title = clean_single_line(title)
    if len(title) < 15 or re.match(r"^(?:AGENDA|MINIT\s+MESYUARAT|NOTIS\s+MESYUARAT|SENARAI\s+KEHADIRAN)\b", title, re.IGNORECASE):
        return None

    applicant = None
    m_ap = re.search(r"\bPEMOHON\s*\n+\s*([^\n]{4,180})", head, re.IGNORECASE)
    if m_ap:
        applicant = clean_single_line(m_ap.group(1))[:200]

    roads, taman, mukim, district = extract_roads_and_precinct(title, text)
    category = classify_jklli_category(title, text)
    dec_code, dec_text = classify_decision(text, is_paper_only=(source_kind == "jklli_paper"))
    lat, lon = parse_dms_coordinates(head)

    summary = None
    m_sum_hdr = re.search(r"\b(?:TUJUAN|Asas\s+Pertimbangan)\b", text[:3000], re.IGNORECASE)
    if m_sum_hdr:
        sub_s = text[m_sum_hdr.end() : m_sum_hdr.end() + 800].lstrip(" :.\t\r\n")
        m_s_end = re.search(r"\n\s*(?:PEMOHON|LATAR\s+BELAKANG|Keputusan|4\.2)\b", sub_s, re.IGNORECASE)
        raw_s = sub_s[: m_s_end.start()] if m_s_end else sub_s[:600]
        if len(raw_s.strip()) >= 15:
            summary = clean_single_line(raw_s)[:800]

    return {
        "phase": phase,
        "source_kind": source_kind,
        "source_table": source_table,
        "source_id": source_id,
        "paper_number": paper_no,
        "file_reference": file_ref,
        "meeting_number": meeting_number,
        "decision_date": meeting_date,
        "category": category,
        "title": title[:500],
        "road_name": roads[0] if roads else None,
        "road_names": roads,
        "taman_or_precinct": taman,
        "mukim": mukim,
        "district": district,
        "applicant_or_agency": applicant,
        "decision_code": dec_code,
        "summary_text": summary,
        "decision_text": dec_text,
        "latitude": lat,
        "longitude": lon,
        "local_attachment_path": local_attachment_path,
        "sha256": sha256,
    }


def split_jklli_composite(full_text: str) -> tuple[str | None, str | None, list[tuple[str, str]]]:
    """Split a JKLLI Minit ('M') or Keputusan ('KEP') PDF/DOC into individual Kertas Mesyuarat items."""
    head = full_text[:2500]
    m_no = None
    m_dt = None
    m_mn = re.search(r"(?:INFRASTRUKTUR|LALU\s*LINTAS)[\s\S]{0,60}?(?:KE|BIL\.?)\s*[-:]?\s*(\d{1,3}\s*/\s*\d{2,4})", head, re.IGNORECASE)
    if m_mn:
        m_no = m_mn.group(1).replace(" ", "")
    m_md = re.search(r"(?:TARIKH\s*:|pada)\s*([0-9]{1,2}\s+[A-Za-z]+\s+\d{4}|\d{1,2}[./\-][0-9]{1,2}[./\-][0-9]{2,4})", head, re.IGNORECASE)
    if m_md:
        m_dt = parse_date(m_md.group(1))

    split_re = re.compile(
        r"(?=(?:^|\n)\s*(?:\d+\.\d+\s+)?Kertas\s+Mesyuarat\s+Bil\.?\s*\d{1,4}\s*/\s*\d{2,4}\b)",
        re.IGNORECASE,
    )
    chunks = split_re.split(full_text)
    items: list[tuple[str, str]] = []
    stop_re = re.compile(r"\n\s*(?:HAL-HAL\s+LAIN|PENANGGUHAN\s+MESYUARAT|KERTAS\s+MAKLUMAT)\b", re.IGNORECASE)

    for ch in chunks[1:]:
        m_stop = stop_re.search(ch[100:])
        body = ch[: 100 + m_stop.start()] if m_stop else ch[:10000]
        top = body[:650]
        m_hdr = re.match(r"\s*(?:\d+\.\d+\s+)?Kertas\s+Mesyuarat\s+Bil\.?\s*\d{1,4}\s*/\s*\d{2,4}\b", top, re.IGNORECASE)
        after_hdr = top[m_hdr.end() :].lstrip(" \t\r\n") if m_hdr else top
        m_tend = re.search(r"\n\s*(?:\d+\.\d+(?:\.\d+)?\s+|Asas\s+Pertimbangan|TUJUAN|Mesyuarat\s+dimaklumkan)\b", after_hdr, re.IGNORECASE)
        it_title = clean_single_line(after_hdr[: m_tend.start()] if m_tend else after_hdr[:260])
        items.append((it_title, body))

    return m_no, m_dt, items


def load_phase4_index(out_dir: pathlib.Path, smb_root: pathlib.Path) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    f4a = out_dir / "_raw_4a.tsv"
    if f4a.is_file():
        for line in f4a.read_text(encoding="utf-8-sig", errors="replace").splitlines():
            parts = line.split("\t")
            if len(parts) < 10 or parts[0] != "ROW4A":
                continue
            _, mid, fid, jenis, tkh, status, tajuk, nota, no_fail, nama = parts[:10]
            if jenis.strip() not in ("K", "KEP", "M"):
                continue
            rel = nama.strip().lstrip("/\\")
            if rel.lower().startswith("files/") or rel.lower().startswith("files\\"):
                rel = rel[6:].lstrip("/\\")
            rows.append({
                "phase": "4A",
                "source_table": "MEETING",
                "source_id": int(fid) if fid.isdigit() and int(fid) > 0 else int(mid),
                "jenis": jenis.strip(),
                "meeting_date": parse_oracle_date(tkh),
                "tajuk": clean_single_line(tajuk or nota),
                "lampiran": nama.strip(),
                "smb_path": str(smb_root / "files" / rel) if rel else None,
            })

    f4b = out_dir / "_raw_4b.tsv"
    if f4b.is_file():
        for line in f4b.read_text(encoding="utf-8-sig", errors="replace").splitlines():
            parts = line.split("\t")
            if len(parts) < 11 or parts[0] != "ROW4B":
                continue
            _, rid, idmes, bilmes, kodjk, kod, jenis, tkh, nfail, tajuk, dokumen = parts[:11]
            if jenis.strip() not in ("K", "M"):
                continue
            rel = dokumen.strip().lstrip("/\\")
            rows.append({
                "phase": "4B",
                "source_table": "MEETING_OLD",
                "source_id": int(rid),
                "jenis": jenis.strip(),
                "meeting_date": parse_oracle_date(tkh),
                "tajuk": clean_single_line(tajuk),
                "lampiran": dokumen.strip(),
                "smb_path": str(smb_root / "upload" / rel) if rel else None,
            })
    return rows


def process_row(item: dict[str, Any], attach_dir: pathlib.Path) -> tuple[dict[str, Any], list[dict[str, Any]]]:
    manifest = {k: v for k, v in item.items() if k != "smb_path"}
    manifest["file_exists"] = False
    manifest["size_bytes"] = None
    manifest["detected_format"] = None
    manifest["local_attachment_path"] = None
    manifest["sha256"] = None
    manifest["extraction_status"] = "no_file"

    smb_str = item.get("smb_path")
    if not smb_str:
        return manifest, []

    p = pathlib.Path(smb_str)
    try:
        st = p.stat()
    except OSError:
        manifest["extraction_status"] = "missing_on_smb"
        return manifest, []

    manifest["file_exists"] = True
    size = st.st_size
    manifest["size_bytes"] = size
    if size <= 0 or size > 35_000_000:
        manifest["extraction_status"] = "empty_or_oversize"
        return manifest, []

    if p.suffix.lower() in (".ppt", ".pptx", ".xls", ".xlsx", ".htm", ".html"):
        manifest["detected_format"] = p.suffix.lower().lstrip(".")
        manifest["extraction_status"] = "skipped_non_doc"
        return manifest, []

    try:
        data = p.read_bytes()
    except OSError:
        manifest["extraction_status"] = "read_error"
        return manifest, []

    fmt, canon_ext = detect_magic_format(data[:32], data)
    manifest["detected_format"] = fmt
    sha = hashlib.sha256(data).hexdigest()
    manifest["sha256"] = sha

    # Save compact 4A K & KEP files locally (<= 10 MB, skipping 400-page bulk M PDFs on disk to save space while still parsing them in memory!)
    local_rel: str | None = None
    if item["phase"] == "4A" and item["jenis"] in ("K", "KEP") and size <= 10_000_000:
        sub = attach_dir / "4a" / item["jenis"].lower()
        sub.mkdir(parents=True, exist_ok=True)
        orig_stem = pathlib.Path(item["lampiran"]).stem or f"jklli_{item['source_id']}"
        safe_stem = re.sub(r"[^A-Za-z0-9._\-]+", "_", orig_stem).strip("_")[:65]
        ext = canon_ext or p.suffix.lower() or ".docx"
        local_file = sub / f"{item['source_id']}_{safe_stem}{ext}"
        if not local_file.is_file() or local_file.stat().st_size != size:
            local_file.write_bytes(data)
        local_rel = str(local_file.relative_to(ROOT_DIR)).replace("\\", "/")
        manifest["local_attachment_path"] = local_rel

    full_text = ""
    try:
        if fmt == "docx":
            full_text, _ = extract_docx_bytes(data)
        elif fmt == "doc":
            with tempfile.NamedTemporaryFile(suffix=".doc", delete=False) as tf:
                tf.write(data)
                tmp_doc = pathlib.Path(tf.name)
            try:
                _, full_text, _, _ = extract_doc_file(tmp_doc)
            finally:
                tmp_doc.unlink(missing_ok=True)
        elif fmt == "odt":
            full_text, _ = extract_odt_bytes(data)
        elif fmt == "pdf":
            doc = pymupdf.open(stream=data, filetype="pdf")
            try:
                max_pg = min(len(doc), 120) if item["jenis"] in ("M", "KEP") else min(len(doc), 16)
                full_text = "\n".join(clean_ws(doc[i].get_text("text") or "") for i in range(max_pg))
            finally:
                doc.close()
    except Exception as exc:
        manifest["extraction_status"] = f"parse_error:{type(exc).__name__}"
        return manifest, []

    if len(full_text.strip()) < 50:
        manifest["extraction_status"] = "unreadable_or_scanned"
        return manifest, []

    decisions: list[dict[str, Any]] = []
    if item["jenis"] in ("M", "KEP"):
        manifest["extraction_status"] = f"extracted_{item['jenis'].lower()}"
        m_no, m_dt, items = split_jklli_composite(full_text)
        eff_dt = m_dt or item["meeting_date"]
        for it_title, it_body in items:
            rec = parse_jklli_block(
                phase=item["phase"],
                source_kind=f"jklli_{item['jenis'].lower()}",
                source_table=item["source_table"],
                source_id=item["source_id"],
                meeting_number=m_no,
                meeting_date=eff_dt,
                fallback_title=it_title,
                text=it_body,
                local_attachment_path=local_rel,
                sha256=sha if local_rel else None,
            )
            if rec is not None:
                decisions.append(rec)
        return manifest, decisions

    rec = parse_jklli_block(
        phase=item["phase"],
        source_kind="jklli_paper",
        source_table=item["source_table"],
        source_id=item["source_id"],
        meeting_number=None,
        meeting_date=item["meeting_date"],
        fallback_title=item["tajuk"],
        text=full_text,
        local_attachment_path=local_rel,
        sha256=sha if local_rel else None,
    )
    if rec is None:
        manifest["extraction_status"] = "filtered_non_decision"
        return manifest, []

    manifest["extraction_status"] = "extracted_paper"
    return manifest, [rec]


def deduplicate_decisions(raw_decisions: list[dict[str, Any]]) -> list[dict[str, Any]]:
    merged: dict[str, dict[str, Any]] = {}

    for d in raw_decisions:
        p_no = (d.get("paper_number") or "").upper()
        f_ref = (d.get("file_reference") or "").upper().replace("MPSP/", "MBSP/").replace(" ", "")
        yr = (d.get("decision_date") or "0000")[:4]
        t_norm = re.sub(r"[^A-Z0-9]+", "", (d.get("title") or "").upper())[:85]

        if p_no:
            key = f"PAPER:{p_no}"
        elif f_ref and len(f_ref) >= 10 and t_norm:
            key = f"REF:{f_ref}:{t_norm[:40]}"
        else:
            key = f"TITLE:{yr}:{t_norm}"

        prev = merged.get(key)
        if prev is None:
            merged[key] = {**d, "canonical_key": key[:160]}
            continue

        for fld in (
            "paper_number", "file_reference", "meeting_number", "decision_date",
            "road_name", "taman_or_precinct", "mukim", "district",
            "applicant_or_agency", "summary_text", "decision_text",
            "latitude", "longitude",
        ):
            if not prev.get(fld) and d.get(fld):
                prev[fld] = d[fld]

        # Merge road_names
        r_union = list(prev.get("road_names") or [])
        for rn in (d.get("road_names") or []):
            if not any(rn.upper() == x.upper() for x in r_union) and len(r_union) < 10:
                r_union.append(rn)
        prev["road_names"] = r_union
        if not prev.get("road_name") and r_union:
            prev["road_name"] = r_union[0]

        # Prefer actual committee decision (LULUS / LULUS_PERCUBAAN / TOLAK / TANGGUH) over SYOR_JABATAN
        if d.get("decision_code") in ("LULUS", "LULUS_PERCUBAAN", "TOLAK", "TANGGUH") and prev.get("decision_code") in ("SYOR_JABATAN", "MAKLUMAN"):
            prev["decision_code"] = d["decision_code"]
            if d.get("decision_text"):
                prev["decision_text"] = d["decision_text"]

        if d.get("local_attachment_path") and (
            not prev.get("local_attachment_path") or d.get("source_kind") == "jklli_paper"
        ):
            prev["local_attachment_path"] = d["local_attachment_path"]
            prev["sha256"] = d["sha256"]

    out = list(merged.values())
    out.sort(key=lambda x: (x.get("decision_date") or "", x.get("paper_number") or "", x.get("title") or ""))
    return out


def _worker_star(args: tuple[dict[str, Any], pathlib.Path]) -> tuple[dict[str, Any], list[dict[str, Any]]]:
    try:
        return process_row(args[0], args[1])
    except Exception as exc:
        m = {k: v for k, v in args[0].items() if k != "smb_path"}
        m["extraction_status"] = f"worker_error:{type(exc).__name__}"
        return m, []


def main() -> int:
    out_dir = ROOT_DIR / "output" / "jklli-kejuruteraan"
    attach_dir = out_dir / "attachments"
    out_dir.mkdir(parents=True, exist_ok=True)
    attach_dir.mkdir(parents=True, exist_ok=True)

    smb_root = pathlib.Path(r"\\10.10.1.115\wwwroot\E-Surat\storage\app")
    rows = load_phase4_index(out_dir, smb_root)
    print(f"Loaded {len(rows)} JKLLI rows (4A + 4B).", flush=True)

    manifests: list[dict[str, Any]] = []
    raw_decisions: list[dict[str, Any]] = []
    done = 0

    batch_size = 120
    with ProcessPoolExecutor(max_workers=8) as pool:
        for start in range(0, len(rows), batch_size):
            batch = [(r, attach_dir) for r in rows[start : start + batch_size]]
            for m, d_list in pool.map(_worker_star, batch, chunksize=8):
                manifests.append(m)
                raw_decisions.extend(d_list)
                done += 1
            print(f"  Processed {done}/{len(rows)} | Raw JKLLI decisions={len(raw_decisions)}", flush=True)

    deduped = deduplicate_decisions(raw_decisions)
    manifests.sort(key=lambda x: (x["phase"], x["source_id"]))

    with open(out_dir / "phase4_manifest.jsonl", "w", encoding="utf-8") as fh:
        for m in manifests:
            fh.write(json.dumps(m, ensure_ascii=False) + "\n")

    with open(out_dir / "phase4_decisions.jsonl", "w", encoding="utf-8") as fh:
        for d in deduped:
            fh.write(json.dumps(d, ensure_ascii=False) + "\n")

    by_status: dict[str, int] = {}
    by_cat: dict[str, int] = {}
    saved_files = 0
    saved_bytes = 0
    for m in manifests:
        st = m["extraction_status"]
        by_status[st] = by_status.get(st, 0) + 1
        if m.get("local_attachment_path"):
            saved_files += 1
            saved_bytes += int(m.get("size_bytes") or 0)

    for d in deduped:
        cat = d["category"]
        by_cat[cat] = by_cat.get(cat, 0) + 1

    summary = {
        "generated_at": datetime.now().isoformat(),
        "total_rows_processed": len(manifests),
        "by_extraction_status": dict(sorted(by_status.items())),
        "raw_decisions_extracted": len(raw_decisions),
        "deduplicated_decisions": len(deduped),
        "by_category": dict(sorted(by_cat.items())),
        "with_road_name": sum(1 for d in deduped if d.get("road_name")),
        "with_taman_or_precinct": sum(1 for d in deduped if d.get("taman_or_precinct")),
        "with_file_reference": sum(1 for d in deduped if d.get("file_reference")),
        "local_attachments_saved": saved_files,
        "local_attachments_mb": round(saved_bytes / (1024 * 1024), 2),
    }
    with open(out_dir / "phase4_summary.json", "w", encoding="utf-8") as fh:
        json.dump(summary, fh, indent=2, ensure_ascii=False)

    print("=== PHASE 4 JKLLI SUMMARY ===")
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
