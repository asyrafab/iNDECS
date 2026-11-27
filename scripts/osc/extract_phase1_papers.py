#!/usr/bin/env python3
r"""
Phase 1 JKOSC Working Papers (Kertas Mesyuarat) Stream-Extractor.
Processes:
  - Phase 1A (2024-2026): MEETING JENIS IN ('K','KM','KEP') from \\10.10.1.115\wwwroot\E-Surat\storage\app\files
  - Phase 1B (2007-2024): MEETING_OLD KODJK=21 JENIS IN ('K','KM') from \\10.10.1.115\wwwroot\E-Surat\storage\app\upload
  - Native-text OSC/BGN working paper transcriptions in output/osc-minutes/corpus.jsonl

Outputs:
  - output/osc-papers/phase1_manifest.jsonl
  - output/osc-papers/phase1_pkm_ptj_extracted.jsonl
  - output/osc-papers/phase1_bgn_extracted.jsonl
  - output/osc-papers/phase1_summary.json
"""

from __future__ import annotations

import hashlib
import io
import json
import os
import pathlib
import re
import sys
import tempfile
import zipfile
from concurrent.futures import ProcessPoolExecutor, as_completed
from datetime import datetime
from typing import Any
from xml.etree import ElementTree as ET

import pymupdf

pymupdf.TOOLS.mupdf_display_errors(False)

ROOT_DIR = pathlib.Path(__file__).resolve().parents[2]
if str(ROOT_DIR) not in sys.path:
    sys.path.insert(0, str(ROOT_DIR))

from scripts.osc.extract_osc_corpus import extract_doc_file
from scripts.perancang.extract_pkm_briefs import (
    AGENCY_MAP,
    clean_single_line,
    clean_ws,
    parse_agency_review,
    parse_brief_content,
    parse_date,
    parse_dms_coordinates,
    parse_float_num,
    parse_money,
)

W_NS = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
ODT_TEXT_NS = "{urn:oasis:names:tc:opendocument:xmlns:text:1.0}"
ODT_TABLE_NS = "{urn:oasis:names:tc:opendocument:xmlns:table:1.0}"

PAPER_CODE_RE = re.compile(
    r"\b(OSC\s*/\s*(BGN|PKM|PTJ|KEJ|LSK|LAN|KTUP|JP)\s*/\s*[0-9A-Za-z.\-]+(?:\s*/\s*\d{2,4})?(?:\s*\([A-Za-z0-9]+\))?)",
    re.IGNORECASE,
)

DEPT_FILE_BGN_RE = re.compile(
    r"((?:MBSP|MPSP)\s*/\s*40\s*/\s*[0-9A-Za-z.\-/() ]{3,55})",
    re.IGNORECASE,
)
DEPT_FILE_PKM_RE = re.compile(
    r"((?:MBSP|MPSP)\s*/\s*7[01]\s*/\s*[0-9A-Za-z.\-/() ]{3,55})",
    re.IGNORECASE,
)
OSC_REF_RE = re.compile(
    r"((?:MBSP|MPSP)\s*/\s*15\s*/\s*[0-9A-Za-z.\-/()+ ]{4,65})",
    re.IGNORECASE,
)


def normalise_paper_code(raw: str | None) -> str | None:
    if not raw:
        return None
    m = PAPER_CODE_RE.search(raw)
    if not m:
        return None
    code = re.sub(r"\s+", "", m.group(1).upper())
    return code[:100]


def classify_paper_dept(tajuk: str, lamp: str = "") -> str:
    up = f"{tajuk} {lamp}".upper()
    if "OSC/BGN" in up or "OSC-BGN" in up or "/BGN/" in up or "SKP 8" in up or "SKP8" in up:
        return "BGN"
    if "OSC/PTJ" in up or "OSC-PTJ" in up or "/PTJ/" in up or "NAMA TAMAN" in up or "PENAMAAN TAMAN" in up:
        return "PTJ"
    if "OSC/PKM" in up or "OSC-PKM" in up or "/PKM/" in up or "PKM 10" in up or "PKM10" in up or "PKM 4" in up or "PKM4" in up:
        return "PKM"
    if "OSC/KEJ" in up or "OSC/KTUP" in up or "OSC/JP" in up:
        return "KEJ"
    if "OSC/LSK" in up or "OSC/LAN" in up:
        return "LSK"
    return "OTHER"


def parse_oracle_date(raw: str) -> str | None:
    s = raw.strip()
    if not s:
        return None
    if re.fullmatch(r"\d{4}-\d{2}-\d{2}", s):
        return s
    m = re.fullmatch(r"(\d{1,2})-([A-Z]{3})-(\d{2,4})", s.upper())
    if m:
        months = {
            "JAN": 1, "FEB": 2, "MAR": 3, "APR": 4, "MAY": 5, "JUN": 6,
            "JUL": 7, "AUG": 8, "SEP": 9, "OCT": 10, "NOV": 11, "DEC": 12,
        }
        d, mo, y = int(m.group(1)), months.get(m.group(2), 0), int(m.group(3))
        if y < 100:
            y += 2000 if y < 70 else 1900
        if 1 <= mo <= 12:
            try:
                return datetime(y, mo, d).strftime("%Y-%m-%d")
            except ValueError:
                return None
    return parse_date(s)


def detect_magic_format(head: bytes, full_data: bytes | None = None) -> tuple[str, str]:
    """Return (format_code, canonical_ext) from magic bytes."""
    if head.startswith(b"%PDF"):
        return "pdf", ".pdf"
    if head[:8] == b"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1":
        return "doc", ".doc"
    if head[:4] == b"PK\x03\x04":
        if full_data is not None:
            try:
                with zipfile.ZipFile(io.BytesIO(full_data), "r") as zf:
                    names = set(zf.namelist())
                    if "word/document.xml" in names:
                        return "docx", ".docx"
                    if "content.xml" in names:
                        return "odt", ".odt"
                    return "zip", ".zip"
            except Exception:
                return "zip", ".zip"
        return "zip_or_docx", ".docx"
    if head.startswith(b"{\\rtf"):
        return "rtf", ".rtf"
    return "other", ""


def extract_docx_bytes(data: bytes) -> tuple[str, list[list[list[str]]]]:
    lines: list[str] = []
    tables: list[list[list[str]]] = []
    with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
        if "word/document.xml" not in zf.namelist():
            return "", []
        xml_bytes = zf.read("word/document.xml")

    root = ET.fromstring(xml_bytes)
    body = root.find(f"{W_NS}body")
    if body is None:
        return "", []

    def para_text(p_elem: ET.Element) -> str:
        parts: list[str] = []
        for elem in p_elem.iter():
            if elem.tag == f"{W_NS}t" and elem.text:
                parts.append(elem.text)
            elif elem.tag == f"{W_NS}tab":
                parts.append("\t")
            elif elem.tag in (f"{W_NS}br", f"{W_NS}cr"):
                parts.append("\n")
        return clean_ws("".join(parts))

    for tbl in body.iter(f"{W_NS}tbl"):
        tbl_rows: list[list[str]] = []
        for tr in tbl.findall(f"{W_NS}tr"):
            row_cells: list[str] = []
            for tc in tr.findall(f"{W_NS}tc"):
                cell_paras = [para_text(p) for p in tc.findall(f"{W_NS}p")]
                if not any(cell_paras):
                    cell_paras = [para_text(p) for p in tc.findall(f".//{W_NS}p")]
                row_cells.append("\n".join([cp for cp in cell_paras if cp]))
            if any(c.strip() for c in row_cells):
                tbl_rows.append(row_cells)
        if tbl_rows:
            tables.append(tbl_rows)

    for child in body:
        if child.tag == f"{W_NS}p":
            t = para_text(child)
            if t:
                lines.append(t)
        elif child.tag == f"{W_NS}tbl":
            for tr in child.iter(f"{W_NS}tr"):
                row_cells = []
                for tc in tr.findall(f"{W_NS}tc"):
                    cp = [para_text(p) for p in tc.findall(f"{W_NS}p")]
                    cs = "\n".join([x for x in cp if x])
                    if cs:
                        row_cells.append(cs)
                if row_cells:
                    lines.append(" | ".join(row_cells))

    return "\n".join(lines), tables


def extract_odt_bytes(data: bytes) -> tuple[str, list[list[list[str]]]]:
    lines: list[str] = []
    tables: list[list[list[str]]] = []
    with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
        if "content.xml" not in zf.namelist():
            return "", []
        xml_bytes = zf.read("content.xml")
    root = ET.fromstring(xml_bytes)
    for elem in root.iter():
        if elem.tag == f"{ODT_TEXT_NS}p":
            t = clean_ws("".join(elem.itertext()))
            if t:
                lines.append(t)
        elif elem.tag == f"{ODT_TABLE_NS}table":
            rows: list[list[str]] = []
            for tr in elem.findall(f".//{ODT_TABLE_NS}table-row"):
                cells = [clean_ws("".join(tc.itertext())) for tc in tr.findall(f"{ODT_TABLE_NS}table-cell")]
                if any(cells):
                    rows.append(cells)
            if rows:
                tables.append(rows)
    return "\n".join(lines), tables


def extract_doc_bytes(data: bytes) -> tuple[str, list[list[list[str]]]]:
    with tempfile.NamedTemporaryFile(suffix=".doc", delete=False) as tf:
        tf.write(data)
        tmp_path = pathlib.Path(tf.name)
    try:
        status, txt, tbl_dicts, _ = extract_doc_file(tmp_path)
        tables = [t["rows"] for t in tbl_dicts if isinstance(t, dict) and "rows" in t]
        return txt, tables
    finally:
        tmp_path.unlink(missing_ok=True)


def extract_pdf_bytes(data: bytes, max_pages: int = 16) -> tuple[str, list[list[list[str]]]]:
    lines: list[str] = []
    doc = pymupdf.open(stream=data, filetype="pdf")
    try:
        for pno in range(min(len(doc), max_pages)):
            t = clean_ws(doc[pno].get_text("text") or "")
            if t:
                lines.append(t)
    finally:
        doc.close()
    return "\n".join(lines), []


def extract_zip_inner_doc(data: bytes) -> tuple[str, list[list[list[str]]], str]:
    """If a .zip contains a .docx or .doc brief inside, extract the first readable brief."""
    try:
        with zipfile.ZipFile(io.BytesIO(data), "r") as zf:
            candidates = [
                n for n in zf.namelist()
                if not n.endswith("/") and n.lower().endswith((".docx", ".doc", ".pdf"))
            ]
            # Prefer docx, then doc, then pdf
            candidates.sort(key=lambda x: (0 if x.lower().endswith(".docx") else (1 if x.lower().endswith(".doc") else 2), len(x)))
            for name in candidates[:3]:
                inner = zf.read(name)
                fmt, _ = detect_magic_format(inner[:16], inner)
                if fmt == "docx":
                    txt, tbls = extract_docx_bytes(inner)
                    if len(txt) >= 80:
                        return txt, tbls, "docx_in_zip"
                elif fmt == "doc":
                    txt, tbls = extract_doc_bytes(inner)
                    if len(txt) >= 80:
                        return txt, tbls, "doc_in_zip"
                elif fmt == "pdf" and len(inner) <= 8_000_000:
                    txt, tbls = extract_pdf_bytes(inner)
                    if len(txt) >= 80:
                        return txt, tbls, "pdf_in_zip"
    except Exception:
        pass
    return "", [], "zip"


def proposal_title(text: str) -> str | None:
    """Choose the proposal containing its site, rather than the form/meeting masthead."""
    head = text[:12000]
    candidates = []
    for match in re.finditer(r"(?im)^[ \t|]*(?:PERMOHONAN\b|CADANGAN\b|PINDAAN\s+DAN\s+TAMBAHAN\b|RAYUAN\b)", head):
        body = head[match.start():]
        end = re.search(r"\n\s*(?:1\s*\.|NAMA\s*(?:&|DAN)\s*ALAMAT|UNTUK\s*:?\s*(?:TETUAN|EN\.|PN\.)|NO\.?\s*RUJ|KERTAS\s*MESYUARAT|PELAN\s*SUSUNATUR)", body[25:], re.I)
        candidate = body[:25+end.start()] if end else body[:2000]
        if (len(candidate) <= 2000 and re.search(r"\b(?:DI\s+)?ATAS\s+(?:SEBAHAGIAN\s+)?(?:LOT|PT|PLOT)\b", candidate, re.I)
                and not re.search(r"BRIF\s*J/?K|MESYUARAT\s+JAWATANKUASA|MS\s*ISO", candidate, re.I)):
            candidates.append(clean_single_line(candidate))
    return candidates[0] if candidates else None


def declared_lot_tokens(clause: str) -> list[str]:
    """Expand bounded final-lot ranges, retaining temporary-lot types and uncertain ranges."""
    clause = re.sub(r"\(\s*LOT\s+(?:LAMA|ASAL)[^)]*\)", "", clause, flags=re.I)
    pieces = re.split(r"\b(LOT\s*-\s*LOT|LOT|PT|PLOT)\b", clause, flags=re.I)
    result = []
    prefix = 'Lot '
    for piece in pieces:
        marker = piece.strip().upper()
        if re.fullmatch(r'LOT\s*-\s*LOT|LOT|PT|PLOT', marker):
            prefix = 'PT ' if marker == 'PT' else ('Plot ' if marker == 'PLOT' else 'Lot ')
            continue
        for m in re.finditer(r"\b(\d{1,7}[A-Za-z]?)(?:\s*[-–—]\s*(\d{1,7}[A-Za-z]?))?\b", piece):
            first, last = m.groups()
            if last and first.isdigit() and last.isdigit() and 0 <= int(last)-int(first) < 250:
                values = map(str, range(int(first), int(last)+1))
            else:
                values = [f'{first} - {last}' if last else first]
            for value in values:
                token = prefix+value
                if token not in result: result.append(token)
    return result


def extract_location_and_lots(text: str) -> dict[str, Any]:
    """Extract proposal title, lots, mukim, and district from MBSP/MPSP paper headers."""
    proposal = proposal_title(text)
    head = proposal or text[:3500]
    district = None
    up = head.upper()
    if "SEBERANG PERAI UTARA" in up or re.search(r"\bS\.?P\.?U\b", up):
        district = "Seberang Perai Utara"
    elif "SEBERANG PERAI TENGAH" in up or re.search(r"\bS\.?P\.?T\b", up):
        district = "Seberang Perai Tengah"
    elif "SEBERANG PERAI SELATAN" in up or re.search(r"\bS\.?P\.?S\b", up):
        district = "Seberang Perai Selatan"

    mukim = None
    m_mukim = re.search(
        r"\b(MUKIM\s+\d{1,2}|BANDAR\s+(?:BUTTERWORTH|BUKIT\s+MERTAJAM|PERAI|NIBONG\s+TEBAL|KEPALA\s+BATAS)(?:\s+SEKSYEN\s+\d{1,2})?)",
        head,
        re.IGNORECASE,
    )
    if m_mukim:
        raw_m = clean_single_line(m_mukim.group(1)).upper()
        if raw_m.startswith("MUKIM"):
            num = re.search(r"\d+", raw_m)
            mukim = f"Mukim {int(num.group(0))}" if num else raw_m.title()
        else:
            mukim = raw_m.title()

    lots: list[str] = []
    m_lot_clause = re.search(
        r"\b(?:DI\s+)?ATAS\s+((?:SEBAHAGIAN\s+)?(?:LOT|PT|PLOT|H\.?S\.?\([DM]\))[^.\n|]{2,500}?)(?=\s*,?\s*(?:MUKIM|BANDAR|SEKSYEN|JALAN|LORONG|UNTUK\s+TETUAN|DAERAH|$))",
        head,
        re.IGNORECASE,
    )
    lot_source = m_lot_clause.group(1) if m_lot_clause else head[:1600]
    if m_lot_clause:
        lots = declared_lot_tokens(lot_source)
    # Remove parenthetical old-lot notes like "(LOT LAMA 1134)" to keep primary lot clean, or extract primary tokens
    lot_source_clean = re.sub(r"\(\s*LOT\s+LAMA[^)]*\)", "", lot_source, flags=re.IGNORECASE)
    for m_l in re.finditer(r"\b(?:LOT|PT|PLOT)\s*(?:NO\.?\s*)?([0-9]{1,7}[A-Za-z]?(?:\s*-\s*[0-9]{1,7}[A-Za-z]?)?)\b", lot_source_clean, re.IGNORECASE):
        prefix = "PT " if m_l.group(0).upper().startswith("PT") else ("Plot " if m_l.group(0).upper().startswith("PLOT") else "Lot ")
        tok = f"{prefix}{clean_single_line(m_l.group(1))}"
        if not m_lot_clause and tok not in lots:
            lots.append(tok)
        if len(lots) >= 25:
            break

    # Proposal title
    title = proposal
    m_title = re.search(
        r"((?:PERMOHONAN\s+(?:KEBENARAN\s+MERANCANG|PENAMAAN\s+TAMAN|NAMA\s+TAMAN|PELAN\s+BANGUNAN)|CADANGAN\s+|PINDAAN\s+DAN\s+TAMBAHAN|RAYUAN\s+)[\s\S]{25,900}?)(?=\n\s*(?:1\.|Pemohon\s*:|UNTUK\s*:?\s*TETUAN[^\n]+\n|No\.\s*Rujukan))",
        head,
        re.IGNORECASE,
    )
    if proposal:
        title = proposal[:500]
    elif m_title:
        t_clean = clean_single_line(m_title.group(1))
        # Append UNTUK TETUAN line if right after
        title = t_clean[:500]
    else:
        m_tajuk = re.search(r"1\.\s*\|?\s*TAJUK\s*:?\s*\|?\s*([\s\S]{20,600}?)(?=\n\s*\|?\s*2\.|\bPEMAJU\b|\bPEMOHON\b)", head, re.IGNORECASE)
        if m_tajuk:
            title = clean_single_line(m_tajuk.group(1))[:500]

    return {
        "title": title,
        "lots": lots,
        "mukim": mukim,
        "district": district,
    }


def clean_file_ref(raw: str | None) -> str | None:
    if not raw:
        return None
    s = clean_single_line(raw)
    s = re.sub(r"^(?:Bil\.?\s*\([^)]+\)\s*dl?m\.?\s*|dl?m\.?\s*)", "", s, flags=re.IGNORECASE).strip(" :.-|,)")
    # Stop before trailing labels
    s = re.split(r"\b(?:No\.?\s*Ruj|Tarikh|Kertas\s+Mesyuarat|Pelan\s+Susun|Koordinat|Lokasi)\b", s, flags=re.IGNORECASE)[0].strip(" :.-|,")
    s = re.sub(r"\s*/\s*", "/", s)
    return s[:120] if len(s) >= 6 else None


def parse_ptj_content(full_text: str, tables: list[list[list[str]]]) -> dict[str, Any]:
    """Parse OSC/PTJ (Penamaan Taman dan Jalan) working paper into PKM-compatible + PTJ payload."""
    base = parse_brief_content(full_text, tables)
    loc = extract_location_and_lots(full_text)

    base["brief_form_code"] = base.get("brief_form_code") or "OSC/PTJ"
    if not base.get("meeting_paper_ref"):
        base["meeting_paper_ref"] = normalise_paper_code(full_text[:1500])

    m_ruj = DEPT_FILE_PKM_RE.search(full_text[:1500])
    if m_ruj and not base.get("file_reference"):
        base["file_reference"] = clean_file_ref(m_ruj.group(1))

    # Parent PKM approval ref
    parent_pkm_ref = None
    parent_pkm_date = None
    m_parent = re.search(
        r"Kelulusan\s+PKM[\s\S]{0,80}?(?:Pada\s*:?\s*([0-9./\-]{8,10}))?[\s\S]{0,80}?((?:MBSP|MPSP)\s*/\s*7[01]\s*/\s*[0-9A-Za-z.\-/() ]{4,45})",
        full_text[:3000],
        re.IGNORECASE,
    )
    if m_parent:
        if m_parent.group(1):
            parent_pkm_date = parse_date(m_parent.group(1))
        parent_pkm_ref = clean_file_ref(m_parent.group(2))

    # Applicant & Consultant fallback from pipe-joined lines
    if not base.get("applicant_name"):
        m_ap = re.search(r"Pemohon\s*\|\s*([^|\n]{4,200})", full_text, re.IGNORECASE)
        if m_ap:
            base["applicant_name"] = clean_single_line(m_ap.group(1))[:200]
    if not base.get("architect_name"):
        m_pr = re.search(r"Perunding\s*\|\s*([^|\n]{4,200})", full_text, re.IGNORECASE)
        if m_pr:
            base["architect_name"] = clean_single_line(m_pr.group(1))[:200]

    # Fee fallback
    if base.get("plan_fee_amount") is None:
        m_fee = re.search(r"(?:Bayaran|Fee)[^\n]{0,60}?(RM\s*[0-9,]+(?:\.[0-9]{2})?)", full_text[:3000], re.IGNORECASE)
        if m_fee:
            base["plan_fee_amount"] = parse_money(m_fee.group(1))

    # Proposed Taman & Road names
    garden_names: list[str] = []
    road_names: list[str] = []
    for m_g in re.finditer(r"Nama\s+Taman\s*[:|\n]\s*([A-Za-z0-9 '&/\-]{3,80})", full_text, re.IGNORECASE):
        cand = clean_single_line(m_g.group(1))
        if cand and cand.upper() not in ("NAMA JALAN", "CADANGAN", "ULASAN JABATAN") and cand not in garden_names:
            garden_names.append(cand)
    for m_r in re.finditer(r"\b((?:Jalan|Lorong|Persiaran|Lebuh|Lintang)\s+[A-Za-z0-9 '\-]{3,65})(?=\s*(?:\(|Tiada|Disokong|\n|\||$))", full_text):
        rname = clean_single_line(m_r.group(1))
        if any(bad in rname.upper() for bad in ("PERDA UTAMA", "YONG SHOOK LIN", "CANTONMENT", "SELAT", "MASJID NEGERI")):
            continue
        if rname not in road_names:
            road_names.append(rname)
        if len(road_names) >= 30:
            break

    base["ptj_details"] = {
        "parent_pkm_ref": parent_pkm_ref,
        "parent_pkm_approved_at": parent_pkm_date,
        "proposed_garden_names": garden_names[:5],
        "proposed_road_names": road_names[:30],
    }
    base["extracted_title"] = loc["title"]
    base["extracted_lots"] = loc["lots"]
    base["extracted_mukim"] = loc["mukim"]
    base["extracted_district"] = loc["district"]
    return base


def parse_bgn_paper_content(full_text: str, tables: list[list[list[str]]], fallback_paper_code: str | None = None) -> dict[str, Any]:
    """Parse OSC/BGN working paper (SKP 8 Word/PDF or JKOSC Minute transcription)."""
    head = full_text[:4500]
    paper_code = normalise_paper_code(head) or fallback_paper_code

    dept_ref = None
    m_bgn = re.search(
        r"No\.?\s*Rujukan\s+Bangunan\s*[:|]?\s*:?\s*([^\n|]+)",
        head,
        re.IGNORECASE,
    )
    if m_bgn:
        dept_ref = clean_file_ref(m_bgn.group(1))
    if not dept_ref:
        m_b2 = DEPT_FILE_BGN_RE.search(head)
        if m_b2:
            dept_ref = clean_file_ref(m_b2.group(1))

    osc_ref = None
    m_osc = re.search(r"No\.?\s*Rujukan\s+OSC\s*[:|]?\s*:?\s*([^\n|]+)", head, re.IGNORECASE)
    if m_osc:
        osc_ref = clean_file_ref(m_osc.group(1))
    if not osc_ref:
        m_o2 = OSC_REF_RE.search(head)
        if m_o2:
            osc_ref = clean_file_ref(m_o2.group(1))

    layout_ref = None
    m_lay = re.search(r"(?:No\.?\s*)?Ruj(?:ukan)?\.?\s*Pelan\s+Susun\s*atur\s*[:|]?\s*:?\s*([^\n|]+)", head, re.IGNORECASE)
    if m_lay:
        val_l = clean_single_line(m_lay.group(1)).strip(" :|-")
        if val_l and val_l != "-":
            layout_ref = val_l[:120]

    meeting_no = None
    meeting_date = None
    m_m1 = re.search(r"Bil\.?\s*(\d{1,3}\s*/\s*\d{4})\s+pada\s+([0-9]{1,2}\s+[A-Za-z]+\s+\d{4}|\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4})", full_text[:2500], re.IGNORECASE)
    if m_m1:
        meeting_no = clean_single_line(m_m1.group(1)).replace(" ", "")
        meeting_date = parse_date(m_m1.group(2))
    else:
        m_m2 = re.search(r"\(\s*(\d{1,3}\s*/\s*\d{4})\s*\)\s*PADA\s*([0-9]{1,2}\s+[A-Za-z]+\s+\d{4}|\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4})", head, re.IGNORECASE)
        if m_m2:
            meeting_no = clean_single_line(m_m2.group(1)).replace(" ", "")
            meeting_date = parse_date(m_m2.group(2))

    loc = extract_location_and_lots(full_text)
    # Minute-format OSC/BGN block has title right after OSC/BGN/... line!
    if not loc["title"] and paper_code:
        m_mt = re.search(
            r"OSC\s*/\s*BGN\s*/\s*[0-9A-Za-z/\-() ]+\n\s*([\s\S]{25,500}?)(?=\n\s*Pemohon\s*:)",
            head,
            re.IGNORECASE,
        )
        if m_mt:
            loc["title"] = clean_single_line(m_mt.group(1))[:500]

    applicant = None
    m_ap = re.search(r"(?:Pemohon|PEMAJU)\s*[:|]+\s*([^\n|]{3,200})", head, re.IGNORECASE)
    if m_ap:
        applicant = clean_single_line(m_ap.group(1)).strip(" :|-")[:200]

    owner = None
    m_ow = re.search(r"Pemilik\s+Tanah(?:\s*/\s*Bangunan)?\s*[:|\-]+\s*([^\n|]{3,200})", head, re.IGNORECASE)
    if m_ow:
        owner = clean_single_line(m_ow.group(1)).strip(" :|-")[:200]

    consultant = None
    m_co = re.search(r"(?:Perunding|ARKITEK\s*/\s*JURUTERA\s*:?\s*PERUNDING|Orang\s+Utama\s+Yang\s+Mengemukakan)\s*[:|]+\s*([^\n|]{3,200})", head, re.IGNORECASE)
    if m_co:
        consultant = clean_single_line(m_co.group(1)).strip(" :|-")[:200]

    location_str = None
    m_loc = re.search(r"\bLokasi\s*[:|]+\s*([^\n|]{4,220})", head, re.IGNORECASE)
    if m_loc:
        location_str = clean_single_line(m_loc.group(1)).strip(" :|-")[:250]

    lat, lon = None, None
    m_coord = re.search(r"Koordinat\s*[:|]+\s*([^\n|]{8,80})", head, re.IGNORECASE)
    if m_coord:
        lat, lon = parse_dms_coordinates(m_coord.group(1))
    if lat is None:
        lat, lon = parse_dms_coordinates(head)

    fee_amount = None
    m_fee = re.search(r"Jumlah\s+Bayaran\s*[:|]+\s*(RM\s*[0-9,]+(?:\.[0-9]{2})?)", head, re.IGNORECASE)
    if m_fee:
        fee_amount = parse_money(m_fee.group(1))

    submitted_at = None
    m_sub = re.search(r"Tarikh\s+Pelan\s+Dikemukakan\s*[:|]+\s*([0-9./\-]{6,12})", head, re.IGNORECASE)
    if m_sub:
        submitted_at = parse_date(m_sub.group(1))

    # Building blocks from SKP 8 table 5.3 ("Jenis Bangunan | Bil. Tingkat | Bil Unit | Jumlah Keluasan")
    blocks: list[dict[str, Any]] = []
    for tbl in tables:
        flat_h = " ".join([" ".join(r) for r in tbl[:3]]).upper()
        if "JENIS BANGUNAN" in flat_h and ("TINGKAT" in flat_h or "UNIT" in flat_h):
            for row in tbl:
                cells = [clean_single_line(c) for c in row if clean_single_line(c)]
                if len(cells) < 2:
                    continue
                if "JENIS BANGUNAN" in cells[0].upper() or "KELUASAN RUANG" in cells[0].upper():
                    continue
                btype = cells[0]
                nums = [parse_float_num(c) for c in cells[1:]]
                nums_clean = [n for n in nums if n is not None]
                if not nums_clean:
                    continue
                storeys = int(nums_clean[0]) if len(nums_clean) >= 1 and 1 <= nums_clean[0] <= 120 else None
                units = int(nums_clean[1]) if len(nums_clean) >= 2 and 1 <= nums_clean[1] <= 10000 else None
                unit_area_sqm = nums_clean[2] if len(nums_clean) >= 3 and nums_clean[2] > 0 else None
                blocks.append({
                    "building_type": btype[:160],
                    "storeys": storeys,
                    "units": units,
                    "unit_area_sqm": unit_area_sqm,
                    "total_area_sqm": round(unit_area_sqm * (units or 1), 2) if unit_area_sqm else None,
                })

    # Fallback inference of storeys / units / use from title if SKP 8 table is absent
    title_str = loc["title"] or ""
    max_storeys = max([b["storeys"] for b in blocks if b.get("storeys")], default=None)
    total_units = sum([b["units"] for b in blocks if b.get("units")]) if any(b.get("units") for b in blocks) else None
    total_gfa_sqm = sum([b["total_area_sqm"] for b in blocks if b.get("total_area_sqm")]) if any(b.get("total_area_sqm") for b in blocks) else None

    if max_storeys is None and title_str:
        st_matches = [int(m.group(1)) for m in re.finditer(r"\b(\d{1,2})\s*(?:1/2|½)?\s*TINGKAT\b", title_str, re.IGNORECASE) if 1 <= int(m.group(1)) <= 100]
        if st_matches:
            max_storeys = max(st_matches)
        elif re.search(r"\bSETINGKAT\b", title_str, re.IGNORECASE):
            max_storeys = 1

    if total_units is None and title_str:
        u_matches = [int(m.group(1)) for m in re.finditer(r"\b(\d{1,4})\s*UNIT\b", title_str, re.IGNORECASE) if 1 <= int(m.group(1)) <= 5000]
        if u_matches:
            total_units = sum(u_matches)
        elif re.search(r"\bSEBUAH\s+(?:RUMAH|KILANG|BANGUNAN|GUDANG|DEWAN|MASJID|STESEN)\b", title_str, re.IGNORECASE):
            total_units = 1

    if total_gfa_sqm is None:
        m_gfa_mp = re.search(r"(?:keluasan\s+lantai|jumlah\s+keluasan)[^\d\n]{0,35}([0-9,]+(?:\.\d+)?)\s*(?:m\.?p\.?|meter\s+persegi|m2|m²)\b", full_text, re.IGNORECASE)
        if m_gfa_mp:
            v = parse_float_num(m_gfa_mp.group(1))
            if v and 5.0 <= v <= 2_000_000:
                total_gfa_sqm = round(v, 2)
        else:
            m_gfa_kp = re.search(r"(?:keluasan\s+lantai|jumlah\s+keluasan)[^\d\n]{0,35}([0-9,]+(?:\.\d+)?)\s*(?:k\.?p\.?s?\.?|kaki\s+persegi)\b", full_text, re.IGNORECASE)
            if m_gfa_kp:
                v = parse_float_num(m_gfa_kp.group(1))
                if v and 50.0 <= v <= 20_000_000:
                    total_gfa_sqm = round(v * 0.092903, 2)

    building_use = None
    if blocks:
        seen_u: list[str] = []
        for b in blocks:
            if b["building_type"] not in seen_u:
                seen_u.append(b["building_type"])
        building_use = ", ".join(seen_u)[:250]
    elif title_str:
        building_use = infer_building_use_from_title(title_str)

    # Agency clearances summarized
    agencies: list[str] = []
    for pat, code, canonical in AGENCY_MAP:
        if re.search(pat, full_text, re.IGNORECASE):
            if code not in agencies:
                agencies.append(code)

    return {
        "paper_code": paper_code,
        "department_file_ref": dept_ref,
        "osc_file_ref": osc_ref,
        "layout_plan_ref": layout_ref,
        "meeting_number": meeting_no,
        "meeting_date": meeting_date,
        "submitted_at": submitted_at,
        "plan_fee_amount": fee_amount,
        "title": loc["title"],
        "applicant_name": applicant,
        "owner_name": owner,
        "consultant_name": consultant,
        "location": location_str,
        "lots": loc["lots"],
        "mukim": loc["mukim"],
        "district": loc["district"],
        "latitude": lat,
        "longitude": lon,
        "building_use": building_use,
        "number_of_storeys": max_storeys,
        "number_of_units": total_units,
        "gross_floor_area_sqm": total_gfa_sqm,
        "blocks": blocks,
        "agencies_consulted": agencies,
    }


def infer_building_use_from_title(title: str) -> str | None:
    up = title.upper()
    matches: list[str] = []
    patterns = [
        (r"RUMAH\s+TERES", "Rumah Teres"),
        (r"RUMAH\s+BERKEMBAR|RUMAH\s+KEMBAR", "Rumah Berkembar"),
        (r"RUMAH\s+SESEBUAH|BANGLO", "Rumah Sesebuah / Banglo"),
        (r"PANGSAPURI|APARTMEN|KONDOMINIUM", "Pangsapuri / Kondominium"),
        (r"RUMAH\s+BANDAR|TOWN\s*HOUSE", "Rumah Bandar"),
        (r"ASRAMA\s+PEKERJA|PENGINAPAN\s+PEKERJA|CLQ|TLQ", "Penginapan Pekerja (CLQ/TLQ)"),
        (r"KEDAI\s+PEJABAT|RUMAH\s+KEDAI", "Kedai Pejabat"),
        (r"KOMPLEKS\s+PERNIAGAAN|PUSAT\s+MEMBELI", "Kompleks Perniagaan"),
        (r"RESTORAN\s+PANDU\s+LALU|RESTORAN|MEDAN\s+SELERA", "Restoran / Premis Makanan"),
        (r"HOTEL|MOTEL", "Hotel"),
        (r"STESEN\s+MINYAK", "Stesen Minyak"),
        (r"KILANG\s+SESEBUAH|KILANG\s+BERKEMBAR|KILANG\s+TERES|KILANG", "Kilang Perindustrian"),
        (r"GUDANG|LOGISTIK", "Gudang / Logistik"),
        (r"PEJABAT", "Pejabat"),
        (r"TASKA|TADIKA", "Taska / Tadika"),
        (r"SEKOLAH|KOLEJ|INSTITUSI", "Institusi Pendidikan"),
        (r"MASJID|SURAU", "Masjid / Surau"),
        (r"TOKONG|KUIL|GEREJA|RUMAH\s+IBADAT", "Rumah Ibadat"),
        (r"DEWAN", "Dewan"),
        (r"PENCAWANG\s+ELEKTRIK|PPU|SSU", "Pencawang Elektrik"),
        (r"MENARA\s+TELEKOMUNIKASI|STRUKTUR\s+TELEKOMUNIKASI|PEMANCAR", "Struktur Telekomunikasi"),
    ]
    for pat, label in patterns:
        if re.search(pat, up) and label not in matches:
            matches.append(label)
    if matches:
        return ", ".join(matches[:4])[:250]
    return None


def load_raw_index(out_dir: pathlib.Path, smb_root: pathlib.Path) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    f1a = out_dir / "_raw_1a.tsv"
    if f1a.is_file():
        with open(f1a, "r", encoding="utf-8", errors="replace") as fh:
            for line in fh:
                parts = line.rstrip("\r\n").split("\t")
                if len(parts) < 8 or parts[0] != "ROW1A":
                    continue
                _, mid, bil, jenis, tkh, status, tajuk, lamp = parts[:8]
                rel_lamp = lamp.strip().lstrip("/\\")
                if rel_lamp.lower().startswith("files/") or rel_lamp.lower().startswith("files\\"):
                    rel_lamp = rel_lamp[6:].lstrip("/\\")
                dept = classify_paper_dept(tajuk, rel_lamp)
                rows.append({
                    "phase": "1A",
                    "source_table": "MEETING",
                    "source_id": int(mid),
                    "bil_or_kod": bil.strip(),
                    "jenis": jenis.strip(),
                    "meeting_date": parse_oracle_date(tkh),
                    "status": status.strip(),
                    "tajuk": clean_single_line(tajuk),
                    "paper_code": normalise_paper_code(tajuk),
                    "paper_dept": dept,
                    "lampiran": lamp.strip(),
                    "smb_path": str(smb_root / "files" / rel_lamp) if rel_lamp else None,
                })

    f1b = out_dir / "_raw_1b.tsv"
    if f1b.is_file():
        with open(f1b, "r", encoding="utf-8", errors="replace") as fh:
            for line in fh:
                parts = line.rstrip("\r\n").split("\t")
                if len(parts) < 9 or parts[0] != "ROW1B":
                    continue
                _, mid, id_col, bilm, kod, jenis, tkh, tajuk, lamp = parts[:9]
                rel_lamp = lamp.strip().lstrip("/\\")
                dept = classify_paper_dept(tajuk, rel_lamp)
                rows.append({
                    "phase": "1B",
                    "source_table": "MEETING_OLD",
                    "source_id": int(id_col),
                    "meeting_id": int(mid),
                    "bil_or_kod": kod.strip() or bilm.strip(),
                    "jenis": jenis.strip(),
                    "meeting_date": parse_oracle_date(tkh),
                    "status": "Arkib",
                    "tajuk": clean_single_line(tajuk),
                    "paper_code": normalise_paper_code(tajuk),
                    "paper_dept": dept,
                    "lampiran": lamp.strip(),
                    "smb_path": str(smb_root / "upload" / rel_lamp) if rel_lamp else None,
                })
    return rows


def process_one_row(item: dict[str, Any], attach_dir: pathlib.Path) -> tuple[dict[str, Any], dict[str, Any] | None, dict[str, Any] | None]:
    """
    Inspect SMB file, optionally save compact local copy, and extract structured fields.
    Returns (manifest_entry, pkm_ptj_record_or_None, bgn_record_or_None).
    """
    manifest = dict(item)
    smb_str = item.get("smb_path")
    del manifest["smb_path"]

    manifest["file_exists"] = False
    manifest["size_bytes"] = None
    manifest["detected_format"] = None
    manifest["local_attachment_path"] = None
    manifest["sha256"] = None
    manifest["extraction_status"] = "no_file"

    if not smb_str:
        return manifest, None, None

    p = pathlib.Path(smb_str)
    try:
        st = p.stat()
    except OSError:
        manifest["extraction_status"] = "missing_on_smb"
        return manifest, None, None

    manifest["file_exists"] = True
    size = st.st_size
    manifest["size_bytes"] = size
    if size <= 0:
        manifest["extraction_status"] = "empty_file"
        return manifest, None, None

    dept = item["paper_dept"]
    phase = item["phase"]

    # Skip reading BGN .pdf files over SMB: BGN PDFs are scanned CAD + SKP8 bundles,
    # whereas native Word/ODT BGN working papers are parsed here and all digital BGN texts
    # are extracted directly from output/osc-minutes/corpus.jsonl.
    if dept == "BGN" and item["lampiran"].lower().endswith(".pdf"):
        manifest["detected_format"] = "pdf"
        manifest["extraction_status"] = "skipped_scanned_bgn_pdf"
        return manifest, None, None

    # Read magic header first without pulling huge files over SMB
    try:
        with open(p, "rb") as fh:
            head = fh.read(32)
    except OSError:
        manifest["extraction_status"] = "read_error"
        return manifest, None, None

    fmt_guess, ext_guess = detect_magic_format(head, None)

    if dept == "BGN" and fmt_guess == "pdf":
        manifest["detected_format"] = "pdf"
        manifest["extraction_status"] = "skipped_scanned_bgn_pdf"
        return manifest, None, None

    # Also cap any single file read at 25 MB to protect memory & disk
    if size > 25_000_000:
        manifest["detected_format"] = fmt_guess
        manifest["extraction_status"] = "skipped_oversize"
        return manifest, None, None

    try:
        data = p.read_bytes()
    except OSError:
        manifest["extraction_status"] = "read_error"
        return manifest, None, None

    fmt, canon_ext = detect_magic_format(data[:32], data)
    manifest["detected_format"] = fmt
    sha = hashlib.sha256(data).hexdigest()
    manifest["sha256"] = sha

    # Save compact local copy for:
    # - Phase 1A PKM / PTJ / OTHER / KEJ / LSK (<= 15 MB) and native/compact BGN (<= 4 MB)
    # - Phase 1B PTJ (<= 6 MB) so all newly registered PTJ records have downloadable briefs
    should_save_local = (
        (phase == "1A" and dept in ("PKM", "PTJ", "KEJ", "LSK", "OTHER") and size <= 15_000_000)
        or (phase == "1A" and dept == "BGN" and fmt in ("docx", "doc", "odt") and size <= 8_000_000)
        or (phase == "1B" and dept == "PTJ" and size <= 6_000_000)
    )
    if should_save_local:
        sub = attach_dir / phase.lower() / dept.lower()
        sub.mkdir(parents=True, exist_ok=True)
        orig_stem = pathlib.Path(item["lampiran"]).stem or f"{item['source_table']}_{item['source_id']}"
        safe_stem = re.sub(r"[^A-Za-z0-9._\-]+", "_", orig_stem).strip("_")[:70]
        ext = canon_ext or pathlib.Path(item["lampiran"]).suffix.lower() or ".bin"
        local_file = sub / f"{item['source_id']}_{safe_stem}{ext}"
        if not local_file.is_file() or local_file.stat().st_size != size:
            local_file.write_bytes(data)
        manifest["local_attachment_path"] = str(local_file.relative_to(ROOT_DIR)).replace("\\", "/")

    # Extract text & tables
    full_text = ""
    tables: list[list[list[str]]] = []
    actual_fmt = fmt
    try:
        if fmt == "docx":
            full_text, tables = extract_docx_bytes(data)
        elif fmt == "doc":
            full_text, tables = extract_doc_bytes(data)
        elif fmt == "odt":
            full_text, tables = extract_odt_bytes(data)
        elif fmt == "pdf":
            full_text, tables = extract_pdf_bytes(data)
        elif fmt == "zip":
            full_text, tables, actual_fmt = extract_zip_inner_doc(data)
    except Exception as exc:
        manifest["extraction_status"] = f"parse_error:{type(exc).__name__}"
        return manifest, None, None

    if not full_text or len(full_text.strip()) < 50:
        manifest["extraction_status"] = "unreadable_or_scanned"
        return manifest, None, None

    manifest["extraction_status"] = "extracted"

    if dept in ("PKM", "PTJ", "OTHER"):
        is_ptj = dept == "PTJ" or bool(re.search(r"\bOSC\s*/\s*PTJ\b|PENAMAAN\s+TAMAN\s+DAN\s+JALAN|PERMOHONAN\s+NAMA\s+TAMAN", full_text[:1800], re.IGNORECASE))
        if is_ptj:
            parsed = parse_ptj_content(full_text, tables)
            rec_kind = "PTJ"
        else:
            parsed = parse_brief_content(full_text, tables)
            loc = extract_location_and_lots(full_text)
            parsed["extracted_title"] = loc["title"]
            parsed["extracted_lots"] = loc["lots"]
            parsed["extracted_mukim"] = loc["mukim"]
            parsed["extracted_district"] = loc["district"]
            if not parsed.get("file_reference"):
                m_r = DEPT_FILE_PKM_RE.search(full_text[:1600])
                if m_r:
                    parsed["file_reference"] = clean_file_ref(m_r.group(1))
            rec_kind = "PKM"

        if not parsed.get("meeting_paper_ref") and item.get("paper_code"):
            parsed["meeting_paper_ref"] = item["paper_code"]
        if not parsed.get("meeting_date") and item.get("meeting_date"):
            parsed["meeting_date"] = item["meeting_date"]

        pkm_rec = {
            "phase": phase,
            "record_kind": rec_kind,
            "source_table": item["source_table"],
            "source_id": item["source_id"],
            "paper_code": parsed.get("meeting_paper_ref") or item.get("paper_code"),
            "meeting_date": parsed.get("meeting_date") or item.get("meeting_date"),
            "tajuk_index": item["tajuk"],
            "source_file": pathlib.Path(item["lampiran"]).name,
            "source_format": actual_fmt[:20],
            "local_attachment_path": manifest["local_attachment_path"],
            "sha256": sha,
            "size_bytes": size,
            "data": parsed,
        }
        return manifest, pkm_rec, None

    if dept == "BGN":
        bgn_parsed = parse_bgn_paper_content(full_text, tables, item.get("paper_code"))
        if not bgn_parsed.get("meeting_date") and item.get("meeting_date"):
            bgn_parsed["meeting_date"] = item["meeting_date"]
        bgn_rec = {
            "source": f"working_paper_{phase.lower()}",
            "source_table": item["source_table"],
            "source_id": item["source_id"],
            "source_format": actual_fmt[:20],
            "local_attachment_path": manifest["local_attachment_path"],
            "sha256": sha,
            **bgn_parsed,
        }
        return manifest, None, bgn_rec

    return manifest, None, None


def extract_bgn_from_minutes_corpus(corpus_path: pathlib.Path) -> list[dict[str, Any]]:
    """Extract all native-text OSC/BGN working paper transcriptions from output/osc-minutes/corpus.jsonl."""
    results: list[dict[str, Any]] = []
    if not corpus_path.is_file():
        return results

    split_re = re.compile(
        r"(?=(?:No\.?\s*Kertas\s*Mesyuarat\s*:\s*)?\bOSC\s*/\s*BGN\s*/\s*\d{1,4}\s*/\s*\d{4}\s*(?:\([A-Za-z0-9]+\))?)",
        re.IGNORECASE,
    )
    stop_re = re.compile(
        r"\b(?:OSC\s*/\s*(?:PKM|PTJ|KEJ|KTUP|JP|LSK|LAN)\s*/\s*\d|PEMAKLUMAN\s+KEPUTUSAN|PENANGGUHAN\s+MESYUARAT)\b",
        re.IGNORECASE,
    )

    with open(corpus_path, "r", encoding="utf-8") as fh:
        for line in fh:
            rec = json.loads(line)
            txt = rec.get("text") or ""
            if "BGN" not in txt.upper():
                continue
            parts = split_re.split(txt)
            for chunk in parts[1:]:
                m_stop = stop_re.search(chunk[120:])
                block = chunk[: 120 + m_stop.start()] if m_stop else chunk[:9000]
                if len(block) < 120:
                    continue
                parsed = parse_bgn_paper_content(block, [])
                if not parsed.get("paper_code") and not parsed.get("department_file_ref"):
                    continue
                results.append({
                    "source": "jkosc_minutes_corpus",
                    "source_table": rec.get("source_table"),
                    "source_id": rec.get("source_id"),
                    "source_format": "minute_corpus",
                    "local_attachment_path": rec.get("local_path"),
                    "sha256": None,
                    **parsed,
                })
    return results


def main() -> int:
    out_dir = ROOT_DIR / "output" / "osc-papers"
    attach_dir = out_dir / "attachments"
    out_dir.mkdir(parents=True, exist_ok=True)
    attach_dir.mkdir(parents=True, exist_ok=True)

    smb_root = pathlib.Path(r"\\10.10.1.115\wwwroot\E-Surat\storage\app")
    raw_rows = load_raw_index(out_dir, smb_root)
    print(f"Loaded {len(raw_rows)} working paper index rows (1A + 1B).", flush=True)

    manifests: list[dict[str, Any]] = []
    pkm_ptj_records: list[dict[str, Any]] = []
    bgn_records: list[dict[str, Any]] = []

    done = 0
    with ProcessPoolExecutor(max_workers=12) as pool:
        futures = [pool.submit(process_one_row, r, attach_dir) for r in raw_rows]
        for fut in as_completed(futures):
            m, p_rec, b_rec = fut.result()
            manifests.append(m)
            if p_rec is not None:
                pkm_ptj_records.append(p_rec)
            if b_rec is not None:
                bgn_records.append(b_rec)
            done += 1
            if done % 1000 == 0 or done == len(raw_rows):
                print(
                    f"  Processed {done}/{len(raw_rows)} | PKM/PTJ={len(pkm_ptj_records)} | BGN(files)={len(bgn_records)}",
                    flush=True,
                )

    # Also extract native-text OSC/BGN transcriptions from JKOSC minutes corpus
    corpus_bgn = extract_bgn_from_minutes_corpus(ROOT_DIR / "output" / "osc-minutes" / "corpus.jsonl")
    print(f"Extracted {len(corpus_bgn)} native-text OSC/BGN blocks from JKOSC minutes corpus.", flush=True)
    bgn_records.extend(corpus_bgn)

    manifests.sort(key=lambda x: (x["phase"], x["source_id"]))
    pkm_ptj_records.sort(key=lambda x: (x["phase"], x["source_id"]))

    with open(out_dir / "phase1_manifest.jsonl", "w", encoding="utf-8") as fh:
        for m in manifests:
            fh.write(json.dumps(m, ensure_ascii=False) + "\n")

    with open(out_dir / "phase1_pkm_ptj_extracted.jsonl", "w", encoding="utf-8") as fh:
        for r in pkm_ptj_records:
            fh.write(json.dumps(r, ensure_ascii=False) + "\n")

    with open(out_dir / "phase1_bgn_extracted.jsonl", "w", encoding="utf-8") as fh:
        for r in bgn_records:
            fh.write(json.dumps(r, ensure_ascii=False) + "\n")

    by_status: dict[str, int] = {}
    by_dept_phase: dict[str, int] = {}
    saved_bytes = 0
    saved_files = 0
    for m in manifests:
        st = m["extraction_status"]
        by_status[st] = by_status.get(st, 0) + 1
        key = f"{m['phase']}_{m['paper_dept']}"
        by_dept_phase[key] = by_dept_phase.get(key, 0) + 1
        if m.get("local_attachment_path"):
            saved_files += 1
            saved_bytes += int(m.get("size_bytes") or 0)

    summary = {
        "generated_at": datetime.now().isoformat(),
        "total_working_papers_indexed": len(manifests),
        "by_phase_and_dept": dict(sorted(by_dept_phase.items())),
        "by_extraction_status": dict(sorted(by_status.items())),
        "local_attachments_saved": saved_files,
        "local_attachments_mb": round(saved_bytes / (1024 * 1024), 2),
        "pkm_extracted_total": sum(1 for r in pkm_ptj_records if r["record_kind"] == "PKM"),
        "pkm_extracted_1a": sum(1 for r in pkm_ptj_records if r["record_kind"] == "PKM" and r["phase"] == "1A"),
        "ptj_extracted_total": sum(1 for r in pkm_ptj_records if r["record_kind"] == "PTJ"),
        "ptj_extracted_1a": sum(1 for r in pkm_ptj_records if r["record_kind"] == "PTJ" and r["phase"] == "1A"),
        "bgn_extracted_from_working_papers": len(bgn_records) - len(corpus_bgn),
        "bgn_extracted_from_minutes_corpus": len(corpus_bgn),
        "bgn_extracted_total": len(bgn_records),
    }
    with open(out_dir / "phase1_summary.json", "w", encoding="utf-8") as fh:
        json.dump(summary, fh, indent=2, ensure_ascii=False)

    print("=== PHASE 1 EXTRACTION SUMMARY ===")
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
