#!/usr/bin/env python3
"""
Parallel PKM OSC Brief Extractor for iNDECS Planning (Jabatan Perancang Bandar).
Extracts structured information from .docx, .pdf, and .doc brief files (PKM 4 Standard,
PKM 4 Rayuan, PKM 2 Mendengar Bantahan, and PKM 10 Legacy templates).

Usage:
    python extract_pkm_briefs.py <input_jsonl> <output_jsonl> [workers]
"""

from __future__ import annotations

import json
import os
import re
import sys
import zipfile
from concurrent.futures import ProcessPoolExecutor
from datetime import datetime
from typing import Any
from xml.etree import ElementTree as ET

try:
    import pymupdf as fitz  # type: ignore
except ImportError:
    try:
        import fitz  # type: ignore
    except ImportError:
        fitz = None

W_NS = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"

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
    "DISEMBER": 12, "DIS": 12, "DEC": 12, "DECEMBER": 12,
}

AGENCY_MAP = [
    (r"\bJ\.?K\.?R\b|JABATAN KERJA RAYA", "JKR", "Jabatan Kerja Raya (JKR)"),
    (r"\bJ\.?P\.?S\b|JABATAN PENGAIRAN", "JPS", "Jabatan Pengairan dan Saliran (JPS)"),
    (r"\bP\.?T\.?D\b|PEJABAT TANAH DAN DAERAH", "PTD", "Pejabat Tanah dan Daerah (PTD)"),
    (r"\bP\.?T\.?G\b|PEJABAT TANAH DAN GALIAN", "PTG", "Pejabat Tanah dan Galian (PTG)"),
    (r"\bBOMBA\b|\bJ\.?B\.?P\.?M\b", "BOMBA", "Jabatan Bomba dan Penyelamat Malaysia (JBPM)"),
    (r"\bS\.?K\.?M\.?M\b|\bM\.?C\.?M\.?C\b", "SKMM", "Suruhanjaya Komunikasi dan Multimedia Malaysia (SKMM)"),
    (r"\bTELEKOM\b|\bT\.?M\b", "TELEKOM", "Telekom Malaysia (TM)"),
    (r"\bP\.?B\.?A\b|PBAPP|PERBADANAN BEKALAN AIR", "PBA", "Perbadanan Bekalan Air Pulau Pinang (PBAPP)"),
    (r"\bI\.?W\.?K\b|INDAH WATER|\bJ\.?P\.?P\b|PERKHIDMATAN PEMBETUNGAN", "IWK", "Indah Water Konsortium / JPP"),
    (r"\bT\.?N\.?B\b|TENAGA NASIONAL", "TNB", "Tenaga Nasional Berhad (TNB)"),
    (r"\bJ\.?A\.?S\b|JABATAN ALAM SEKITAR", "JAS", "Jabatan Alam Sekitar (JAS)"),
    (r"PLAN\s*MALAYSIA|\bJ\.?P\.?B\.?D\b.*PULAU PINANG|PERANCANG BANDAR DAN DESA", "PLANMALAYSIA", "PLANMalaysia Pulau Pinang"),
    (r"\bJ\.?M\.?G\b|MINERAL DAN GEOSAINS", "JMG", "Jabatan Mineral dan Geosains (JMG)"),
    (r"\bT\.?U\.?D\.?M\b", "TUDM", "Tentera Udara Diraja Malaysia (TUDM)"),
    (r"\bM\.?A\.?I\.?N\.?P\.?P\b|MAJLIS AGAMA ISLAM", "MAINPP", "Majlis Agama Islam Negeri Pulau Pinang (MAINPP)"),
    (r"PETRONAS", "PETRONAS", "Petronas Gas Berhad"),
    (r"PELESENAN", "MBSP_PELESENAN", "Jabatan Pelesenan MBSP"),
    (r"KEJURUTERAAN\s*(?:MBSP|MPSP)?", "MBSP_JKEJ", "Jabatan Kejuruteraan MBSP"),
    (r"PERBANDARAN\s*(?:&|DAN)\s*KESIHATAN", "MBSP_KESIHATAN_PERBANDARAN", "Jabatan Perbandaran & Kesihatan MBSP"),
    (r"KESIHATAN\s*(?:MBSP|MPSP)?", "MBSP_KESIHATAN", "Jabatan Perkhidmatan Kesihatan MBSP"),
    (r"PERKHIDMATAN\s+PERBANDARAN", "MBSP_PERBANDARAN", "Jabatan Perkhidmatan Perbandaran MBSP"),
    (r"PENILAIAN", "MBSP_PENILAIAN", "Jabatan Penilaian & Pengurusan Harta MBSP"),
    (r"LAND?SKAP", "MBSP_LANDSKAP", "Jabatan Landskap MBSP"),
    (r"PESURUHJAYA\s+BANGUNAN|\bC\.?O\.?B\b", "MBSP_COB", "Jabatan Pesuruhjaya Bangunan (COB) MBSP"),
    (r"JABATAN\s+BANGUNAN", "MBSP_BANGUNAN", "Jabatan Bangunan MBSP"),
]


def clean_ws(text: str | None) -> str:
    if not text:
        return ""
    text = text.replace("\xa0", " ").replace("\u2013", "-").replace("\u2014", "-").replace("\r", "\n")
    text = re.sub(r"[ \t\f\v]+", " ", text)
    text = re.sub(r"\n{3,}", "\n\n", text)
    return text.strip()


def clean_single_line(text: str | None) -> str:
    if not text:
        return ""
    return re.sub(r"\s+", " ", clean_ws(text)).strip()


def parse_date(raw: str | None) -> str | None:
    if not raw:
        return None
    s = clean_single_line(raw).upper()
    m = re.search(r"\b(\d{1,2})[./\-](\d{1,2})[./\-](\d{2,4})\b", s)
    if m:
        d, mo, y = int(m.group(1)), int(m.group(2)), int(m.group(3))
        if y < 100:
            y += 2000 if y < 70 else 1900
        if 1 <= mo <= 12 and 1 <= d <= 31 and 1980 <= y <= 2035:
            try:
                return datetime(y, mo, d).strftime("%Y-%m-%d")
            except ValueError:
                pass
    m2 = re.search(r"\b(\d{1,2})\s+([A-Z]{3,10})\.?\s+(\d{4})\b", s)
    if m2:
        d = int(m2.group(1))
        mo_name = m2.group(2)
        y = int(m2.group(3))
        mo = MALAY_MONTHS.get(mo_name)
        if mo and 1 <= d <= 31 and 1980 <= y <= 2035:
            try:
                return datetime(y, mo, d).strftime("%Y-%m-%d")
            except ValueError:
                pass
    return None


def parse_money(raw: str | None) -> float | None:
    if not raw:
        return None
    s = clean_single_line(raw)
    m = re.search(r"RM\s*([0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]{1,2})?|[0-9]+(?:\.[0-9]{1,2})?)", s, re.I)
    if not m:
        m = re.search(r"\b([0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]{2}))\b", s)
    if m:
        try:
            val = float(m.group(1).replace(",", ""))
            if val >= 0:
                return round(val, 2)
        except ValueError:
            pass
    return None


def parse_float_num(raw: str | None) -> float | None:
    if not raw:
        return None
    s = clean_single_line(raw).replace(",", "")
    m = re.search(r"(-?\d+(?:\.\d+)?)", s)
    if m:
        try:
            return float(m.group(1))
        except ValueError:
            return None
    return None


def parse_dms_coordinates(raw: str | None) -> tuple[float | None, float | None]:
    if not raw:
        return None, None
    s = clean_single_line(raw)
    pattern = r"(\d{1,2})\s*[°ºd]\s*(\d{1,2})\s*['’′m]\s*(\d{1,2}(?:\.\d+)?)\s*[\"”″s]?\s*([NS])[,;\s]+(\d{2,3})\s*[°ºd]\s*(\d{1,2})\s*['’′m]\s*(\d{1,2}(?:\.\d+)?)\s*[\"”″s]?\s*([EW])"
    m = re.search(pattern, s, re.I)
    if m:
        lat = int(m.group(1)) + int(m.group(2)) / 60.0 + float(m.group(3)) / 3600.0
        if m.group(4).upper() == "S":
            lat = -lat
        lon = int(m.group(5)) + int(m.group(6)) / 60.0 + float(m.group(7)) / 3600.0
        if m.group(8).upper() == "W":
            lon = -lon
        if 4.5 <= lat <= 6.5 and 99.5 <= lon <= 101.5:
            return round(lat, 7), round(lon, 7)
    m2 = re.search(r"\b(5\.\d{4,8})\s*[,/\s]\s*(100\.\d{4,8})\b", s)
    if m2:
        return round(float(m2.group(1)), 7), round(float(m2.group(2)), 7)
    return None, None


def extract_docx(path: str) -> tuple[str, list[list[list[str]]]]:
    """Return full text and list of tables (recursively handling nested tables)."""
    lines: list[str] = []
    tables: list[list[list[str]]] = []
    with zipfile.ZipFile(path, "r") as zf:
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
                # If cell has direct paragraphs use them; if it contains a nested table, also gather paragraphs inside
                cell_paras = [para_text(p) for p in tc.findall(f"{W_NS}p")]
                if not any(cell_paras):
                    cell_paras = [para_text(p) for p in tc.findall(f".//{W_NS}p")]
                cell_str = "\n".join([cp for cp in cell_paras if cp])
                row_cells.append(cell_str)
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
                    lines.append("\n".join(row_cells))

    return "\n".join(lines), tables


def extract_pdf(path: str, max_pages: int = 20) -> tuple[str, list[list[list[str]]]]:
    if fitz is None:
        return "", []
    lines: list[str] = []
    tables: list[list[list[str]]] = []
    doc = fitz.open(path)
    try:
        page_limit = min(len(doc), max_pages)
        for pno in range(page_limit):
            page = doc[pno]
            text = page.get_text("text") or ""
            cleaned = clean_ws(text)
            if cleaned:
                lines.append(cleaned)
    finally:
        doc.close()
    return "\n".join(lines), tables


def extract_doc_binary(path: str) -> str:
    """Fallback binary text extraction for Word 97-2003 .doc files."""
    with open(path, "rb") as f:
        data = f.read()
    chunks: list[str] = []
    for m in re.finditer(rb"[\x20-\x7e\r\n\t]{12,}", data):
        s = m.group(0).decode("latin-1", errors="ignore").strip()
        if any(bad in s for bad in ("Microsoft Word", "MSWordDoc", "Word.Document", "Normal.dot", "Times New Roman", "Arial", "Root Entry", "CompObj")):
            continue
        chunks.append(s)
    for m in re.finditer(rb"(?:[\x20-\x7e\r\n\t]\x00){12,}", data):
        s = m.group(0).decode("utf-16le", errors="ignore").strip()
        chunks.append(s)
    return clean_ws("\n".join(chunks))


def classify_agency(raw_name: str) -> tuple[str, str]:
    up = clean_single_line(raw_name).upper()
    up = re.sub(r"^\d+(?:\.\d+)?\s*[.)\-:]?\s*", "", up).strip(" :.-")
    for pat, code, canonical in AGENCY_MAP:
        if re.search(pat, up, re.I):
            return code, canonical
    cleaned = clean_single_line(re.sub(r"^\d+(?:\.\d+)?\s*[.)\-:]?\s*", "", raw_name)).strip(" :.-")
    return "OTHER", cleaned[:250] if cleaned else "Jabatan Teknikal"


def classify_stance(comment: str) -> str:
    up = comment.upper()
    if "TIDAK MENYOKONG" in up or "TIDAK DISOKONG" in up or "TOLAK" in up or "TIDAK DAPAT MENGULAS" in up:
        return "tidak_menyokong"
    if "BELUM DIPEROLEHI" in up or "TIADA ULASAN" in up or "BELUM DITERIMA" in up:
        return "belum_diperolehi"
    if "TIDAK BERKAITAN" in up or "TIDAK TERTAKLUK" in up:
        return "tidak_berkaitan"
    if "TIADA HALANGAN" in up or "MEMATUHI SYARAT" in up or "MENYOKONG" in up or "DISOKONG" in up:
        return "tiada_halangan"
    return "makluman"


def parse_agency_review(item_no: str | None, agency_raw: str, comment_raw: str, sort_order: int) -> dict[str, Any] | None:
    comment = clean_single_line(comment_raw.lstrip(":- "))
    if not comment or len(comment) < 3:
        return None
    code, canonical = classify_agency(agency_raw)
    stance = classify_stance(comment)
    is_osc_online = bool(re.search(r"OSC\s*ONLINE", comment, re.I))
    review_date = parse_date(comment)

    ref_no = None
    m_ref = re.search(
        r"(?:surat\s+bil\.?|ulasan\s+ruj\.?|ruj\.?|bil\.?)\s*[:.]?\s*([A-Z0-9()/\-.,_ ]{5,90}?)(?=\s+bertarikh|\s*$)",
        comment,
        re.I,
    )
    if m_ref:
        cand = clean_single_line(m_ref.group(1)).strip(" .:-,")
        if cand and not re.fullmatch(r"OSC\s*ONLINE", cand, re.I):
            ref_no = cand[:250]
    elif is_osc_online:
        ref_no = "OSC Online"

    return {
        "item_number": item_no[:20] if item_no else None,
        "agency_code": code,
        "agency_name": canonical,
        "stance": stance,
        "reference_no": ref_no,
        "review_date": review_date,
        "is_osc_online": is_osc_online,
        "comments": comment,
        "sort_order": sort_order,
    }


def classify_facility_type(name: str) -> str:
    up = name.upper()
    if "KAWASAN LAPANG" in up or "REKREASI" in up:
        return "kawasan_lapang"
    if "SURAU" in up or "SEMBAHYANG" in up or "MASJID" in up:
        return "surau"
    if "KOMUNITI" in up or "DEWAN" in up:
        return "pusat_komuniti"
    if "RIBI" in up or "IBADAT BUKAN ISLAM" in up:
        return "ribi"
    if "PENCAWANG" in up or "TNB" in up:
        return "pencawang_elektrik"
    if "BOMBA" in up or "PILI" in up:
        return "pili_bomba"
    if "NAJIS" in up or "KUMBAHAN" in up or "SEPTIK" in up or "IWK" in up:
        return "tangki_najis"
    if "TADAHAN" in up or "KOLAM TAKUNGAN" in up or "OSD" in up:
        return "kawasan_tadahan"
    if "SAMPAH" in up or "DEPO" in up:
        return "pusat_sampah"
    if "EVCB" in up or ("ELEKTRIK" in up and "PETAK" in up):
        return "tlk_evcb"
    if "OKU" in up:
        return "tlk_oku"
    if "MOTOSIKAL" in up:
        return "tlk_motosikal"
    if "LETAK KERETA" in up or "LETAK KENDERAAN" in up or "TLK" in up:
        return "tlk_kereta"
    if "PENGURUSAN" in up:
        return "pejabat_pengurusan"
    return "lain_lain"


def parse_area_to_sqm(raw: str | None) -> float | None:
    if not raw:
        return None
    s = clean_single_line(raw).lower().replace(",", "")
    m_mp = re.search(r"(\d+(?:\.\d+)?)\s*(?:mp|m2|m²|meter\s*persegi)", s)
    if m_mp:
        return round(float(m_mp.group(1)), 2)
    m_kp = re.search(r"(\d+(?:\.\d+)?)\s*(?:kp|kps|kaki\s*persegi|sq\.?\s*ft)", s)
    if m_kp:
        return round(float(m_kp.group(1)) * 0.092903, 2)
    m_ek = re.search(r"(\d+(?:\.\d+)?)\s*(?:ekar|ek\b|acres?)", s)
    if m_ek:
        return round(float(m_ek.group(1)) * 4046.8564, 2)
    m_ha = re.search(r"(\d+(?:\.\d+)?)\s*(?:hektar|ha\b)", s)
    if m_ha:
        return round(float(m_ha.group(1)) * 10000.0, 2)
    return None


def split_name_address(block: str) -> tuple[str | None, str | None]:
    cleaned = clean_ws(block)
    cleaned = re.sub(r"^[:.\-\s]+", "", cleaned)
    cleaned = re.split(r"\bTarikh\s+(?:Rayuan\s+)?Dikemukakan|\bBayaran\s+Pelan", cleaned, flags=re.I)[0].strip()
    if not cleaned:
        return None, None
    lines = [clean_single_line(ln) for ln in cleaned.split("\n") if clean_single_line(ln)]
    if not lines:
        return None, None
    first = lines[0]
    if len(lines) == 1 and "," in first:
        parts = [p.strip() for p in first.split(",") if p.strip()]
        return parts[0][:255], ", ".join(parts[1:]) if len(parts) > 1 else None
    name = first[:255]
    addr = ", ".join(lines[1:]) if len(lines) > 1 else None
    return name, addr


def parse_brief_content(full_text: str, tables: list[list[list[str]]]) -> dict[str, Any]:
    res: dict[str, Any] = {
        "brief_form_code": None,
        "brief_template_version": None,
        "committee_name": None,
        "meeting_number": None,
        "meeting_date": None,
        "meeting_paper_ref": None,
        "layout_plan_ref": None,
        "osc_reference": None,
        "file_reference": None,
        "is_appeal": False,
        "brief_title": None,
        "applicant_name": None,
        "applicant_address": None,
        "architect_name": None,
        "architect_address": None,
        "initial_submitted_at": None,
        "resubmitted_at": None,
        "plan_fee_paid_at": None,
        "plan_fee_amount": None,
        "development_summary": None,
        "gdv_amount": None,
        "total_units": None,
        "max_storeys": None,
        "total_floor_area_sqft": None,
        "total_floor_area_sqm": None,
        "density_numeric": None,
        "density_allowed_without_charge": None,
        "density_max_with_charge": None,
        "density_proposed_text": None,
        "plot_ratio_numeric": None,
        "plot_ratio_allowed_without_charge": None,
        "plot_ratio_allowed_with_charge": None,
        "plot_ratio_proposed_text": None,
        "open_space_required_sqm": None,
        "open_space_provided_sqm": None,
        "open_space_percentage": None,
        "open_space_notes": None,
        "car_parking_required": None,
        "car_parking_provided": None,
        "motorcycle_parking_required": None,
        "motorcycle_parking_provided": None,
        "oku_parking_provided": None,
        "evcb_parking_provided": None,
        "developer_company_name": None,
        "developer_ssm_number": None,
        "developer_registered_address": None,
        "developer_operating_address": None,
        "developer_directors": None,
        "land_owners_text": None,
        "land_owners_list": [],
        "power_of_attorney_ref": None,
        "land_category": None,
        "declared_land_area_text": None,
        "declared_land_area_sqm": None,
        "lot_areas": [],
        "site_placement": None,
        "declared_coordinates_text": None,
        "latitude": None,
        "longitude": None,
        "declared_parliament": None,
        "declared_dun": None,
        "site_condition": None,
        "assessment_tax_note": None,
        "structure_plan_zoning": None,
        "local_plan_zoning": None,
        "rezoning_notes": None,
        "road_access": None,
        "drainage_outfall": None,
        "infra_charge_density_amount": None,
        "infra_charge_floor_area_amount": None,
        "infra_charge_plot_ratio_amount": None,
        "infra_charge_details": {},
        "sec21_notice_taken": None,
        "objection_hearing_meeting": None,
        "objection_hearing_date": None,
        "objection_summary": None,
        "director_opinion": None,
        "committee_decision_request": None,
        "signatory_name": None,
        "signatory_title": None,
        "prepared_by": None,
        "reviewed_by_1": None,
        "reviewed_by_2": None,
        "components": [],
        "facilities": [],
        "technical_reviews": [],
        "neighbour_notices": [],
        "issues": [],
        "conditions": [],
    }

    if not full_text:
        return res

    # 1. Header & Template Code
    m_code = re.search(r"\b(PKM\s*(?:2|4|10))\b", full_text, re.I)
    if m_code:
        res["brief_form_code"] = re.sub(r"\s+", " ", m_code.group(1).upper())

    m_ver = re.search(r"((?:SOP\s*1-PKM|QP-PKM)\s*/\s*PBR[^\n]{0,60}(?:\n\s*Keluaran\s+No\.?\s*\d+\s*\([^)]+\))?)", full_text, re.I)
    if m_ver:
        res["brief_template_version"] = clean_single_line(m_ver.group(1))[:80]

    m_comm = re.search(
        r"(MESYUARAT\s+JAWATANKUASA\s+(?:PUSAT\s+SETEMPAT\s*\(OSC\)|PERANCANGAN\s+DAN\s+BANGUNAN|MENDENGAR\s+BANTAHAN)[^\n]*)",
        full_text,
        re.I,
    )
    if m_comm:
        res["committee_name"] = clean_single_line(m_comm.group(1))[:160]

    m_meet = re.search(r"\bKE\s*[-:]?\s*(\d{1,3}\s*/\s*\d{4})\s+PADA\s+([0-9]{1,2}(?:[./\-][0-9]{1,2}[./\-][0-9]{2,4}|\s+[A-Z]+\s+[0-9]{4}))", full_text, re.I)
    if m_meet:
        res["meeting_number"] = clean_single_line(m_meet.group(1)).replace(" ", "")[:40]
        res["meeting_date"] = parse_date(m_meet.group(2))

    m_ruj = re.search(r"No\.?\s*Rujukan\s*[:.]?\s*((?:MBSP|MPSP)\s*/\s*[0-9A-Z/\-. ]+?)(?=Kertas\s+Mesyuarat|Pelan\s+Susun|No\.?\s*Ruj|\n|$)", full_text, re.I)
    if m_ruj:
        res["file_reference"] = clean_single_line(m_ruj.group(1))[:120]

    m_paper = re.search(r"Kertas\s+Mesyuarat\s*(?:Bil\.?)?\s*[:.]?\s*(?:Bil\.?\s*)?([A-Z0-9/\-() ]+?)(?=Pelan\s+Susun|No\.?\s*Ruj|JABATAN|\n|$)", full_text, re.I)
    if m_paper:
        res["meeting_paper_ref"] = clean_single_line(m_paper.group(1)).replace(" ", "")[:120]

    m_plan = re.search(r"Pelan\s+Susun\s*atur\s+Bil\.?\s*[:.]?\s*(\(\s*[0-9A-Z]+\s*\)|[0-9A-Z]+)", full_text, re.I)
    if m_plan:
        res["layout_plan_ref"] = clean_single_line(m_plan.group(1)).replace(" ", "")[:80]

    m_osc = re.search(r"No\.?\s*Ruj\.?\s*OSC\s*[:.]?\s*((?:MBSP|MPSP)\s*/\s*[^\n|]+?)(?=Kertas\s+Mesyuarat|PERMOHONAN|\n|$)", full_text, re.I)
    if m_osc:
        res["osc_reference"] = clean_single_line(m_osc.group(1))[:160]

    if re.search(r"RAYUAN\s+TERHADAP\s+SYARAT|RAYUAN\s+SYARAT-SYARAT\s+KEBENARAN\s+MERANCANG|\b5\.\s*Rayuan\s+Pemaju", full_text, re.I):
        res["is_appeal"] = True

    # 2. Dates & Plan Fee
    m_sub = re.search(r"Tarikh\s+(?:Rayuan\s+)?Dikemukakan\s+(?:Pada\s*)?[:.\-]?\s*(\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4}|\d{1,2}\s+[A-Za-z]+\s+\d{4})", full_text, re.I)
    if m_sub:
        res["initial_submitted_at"] = parse_date(m_sub.group(1))

    m_resub = re.search(r"Tarikh\s+Dikemukakan\s+Semula\s+(?:Pada\s*)?[:.\-]?\s*(\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4}|\d{1,2}\s+[A-Za-z]+\s+\d{4})", full_text, re.I)
    if m_resub:
        res["resubmitted_at"] = parse_date(m_resub.group(1))

    m_fee_block = re.search(r"Bayaran\s+Pelan\s*[:.\-]?\s*(?:Pada\s*[:.\-]?\s*(\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4}|\d{1,2}\s+[A-Za-z]+\s+\d{4}))?[\s\S]{0,80}?Sebanyak\s*[:.\-]?\s*(RM\s*[0-9,.]+)", full_text, re.I)
    if m_fee_block:
        if m_fee_block.group(1):
            res["plan_fee_paid_at"] = parse_date(m_fee_block.group(1))
        res["plan_fee_amount"] = parse_money(m_fee_block.group(2))

    # 3. DOCX Table-first inspection for structured rows
    components: list[dict[str, Any]] = []
    comp_sort = 0
    tech_reviews: list[dict[str, Any]] = []
    tr_sort = 0
    notices: list[dict[str, Any]] = []
    n_sort = 0

    for tbl in tables:
        if not tbl:
            continue

        # Check if this is a Pembangunan / Komponen Pembangunan table
        tbl_flat_header = " ".join([" ".join(r) for r in tbl[:2]]).upper()
        if ("JENIS PEMBANGUNAN" in tbl_flat_header or "KOMPONEN PEMBANGUNAN" in tbl_flat_header) and ("UNIT" in tbl_flat_header or "LUAS" in tbl_flat_header):
            current_phase = None
            current_name = None
            for row in tbl:
                cells = [clean_single_line(c) for c in row]
                non_empty = [c for c in cells if c]
                if not non_empty:
                    continue
                row_text = " ".join(non_empty)
                up_row = row_text.upper()
                if any(h in up_row for h in ("JENIS PEMBANGUNAN", "KELUASAN/UNIT", "PEMBANGUNAN :", "KOMPONEN PEMBANGUNAN")):
                    continue
                if up_row.startswith("JUMLAH"):
                    for c in non_empty:
                        v = parse_float_num(c)
                        if v is not None and v > 500 and (res["total_floor_area_sqft"] is None or v > res["total_floor_area_sqft"]):
                            res["total_floor_area_sqft"] = round(v, 2)
                            res["total_floor_area_sqm"] = round(v * 0.092903, 2)
                    continue
                if len(non_empty) == 1 and re.match(r"^(FASA\s+\d+|PARCEL\s+\d+|PANGSAPURI\s+BLOK\s+[A-Z0-9]+)\b", non_empty[0], re.I):
                    current_phase = non_empty[0]
                    continue

                # Determine name and numeric tokens
                first_tok = non_empty[0]
                if re.fullmatch(r"\d+|[a-z]\)", first_tok, re.I) and len(non_empty) >= 2:
                    non_empty = non_empty[1:]
                    first_tok = non_empty[0]

                if not re.match(r"^[\d,]+(?:\.\d+)?(?:\s*(?:kp|mp))?$", first_tok, re.I):
                    m_fp = re.match(r"^(Fasa\s+\d+)\s+[iIvVxX0-9a-z]+[.)]\s*(.+)$", first_tok, re.I)
                    if m_fp:
                        current_phase = clean_single_line(m_fp.group(1))
                        current_name = clean_single_line(m_fp.group(2))
                    else:
                        current_name = first_tok
                    num_tokens = non_empty[1:]
                else:
                    num_tokens = non_empty

                if not current_name or not num_tokens:
                    continue

                parsed_nums: list[tuple[float, str]] = []
                for nt in num_tokens:
                    v = parse_float_num(nt)
                    if v is not None:
                        parsed_nums.append((v, nt))

                if not parsed_nums:
                    continue

                unit_sqft = None
                unit_sqm = None
                units_cnt = None
                total_sqft = None
                total_sqm = None
                pct = None

                if len(parsed_nums) >= 5:
                    units_cnt = int(parsed_nums[0][0])
                    unit_sqm = parsed_nums[1][0]
                    unit_sqft = parsed_nums[2][0]
                    total_sqm = parsed_nums[3][0]
                    total_sqft = parsed_nums[4][0]
                elif len(parsed_nums) == 3:
                    unit_sqft = parsed_nums[0][0]
                    units_cnt = int(parsed_nums[1][0])
                    total_sqft = parsed_nums[2][0]
                    unit_sqm = round(unit_sqft * 0.092903, 2)
                    total_sqm = round(total_sqft * 0.092903, 2)
                elif len(parsed_nums) == 2:
                    units_cnt = int(parsed_nums[0][0])
                    val2, raw2 = parsed_nums[1]
                    if "kp" in raw2.lower() or val2 > 100.0:
                        total_sqft = val2
                        total_sqm = round(val2 * 0.092903, 2)
                    else:
                        pct = val2
                elif len(parsed_nums) == 1:
                    units_cnt = int(parsed_nums[0][0])

                storeys = None
                m_st = re.search(r"(\d+)\s*tingkat", current_name, re.I)
                if m_st:
                    storeys = int(m_st.group(1))

                comp_sort += 1
                components.append({
                    "phase": current_phase,
                    "block_or_type": None,
                    "name": current_name[:250],
                    "category": "Kediaman" if re.search(r"rumah|pangsapuri|apartmen|kondominium|kuarters", current_name, re.I) else "Komersial / Industri",
                    "number_of_units": units_cnt,
                    "number_of_storeys": storeys,
                    "unit_floor_area_sqft": unit_sqft,
                    "unit_floor_area_sqm": unit_sqm,
                    "total_floor_area_sqft": total_sqft,
                    "floor_area": total_sqm,
                    "percentage": pct,
                    "notes": None,
                    "sort_order": comp_sort,
                })
            continue

        # Inspect general key-value rows in DOCX tables
        for row in tbl:
            non_empty_raw = [c.strip() for c in row if c.strip()]
            if not non_empty_raw:
                continue

            # Skip leading index cell like "1." or "5.1" if there are 2+ remaining cells
            if len(non_empty_raw) >= 3 and re.fullmatch(r"\d+(?:\.\d+)?\.?", non_empty_raw[0]):
                lbl_cell = non_empty_raw[1]
                val_cells = non_empty_raw[2:]
            elif len(non_empty_raw) >= 2:
                lbl_cell = non_empty_raw[0]
                val_cells = non_empty_raw[1:]
            else:
                continue

            lbl_up = clean_single_line(lbl_cell).upper()
            val_first = val_cells[0]

            if "NAMA & ALAMAT" in lbl_up and "PEMOHON" in lbl_up:
                n, a = split_name_address(val_first)
                if n:
                    res["applicant_name"] = n
                    res["applicant_address"] = a
            elif "NAMA & ALAMAT" in lbl_up and ("AKITEK" in lbl_up or "ARKITEK" in lbl_up or "PERUNDING" in lbl_up):
                n, a = split_name_address(val_first)
                if n:
                    res["architect_name"] = n
                    res["architect_address"] = a
            elif "RINGKASAN" in lbl_up and ("KEMAJUAN" in lbl_up or "PEMAJUAN" in lbl_up):
                summary = re.split(r"\bBayaran\s+Pelan", val_first, flags=re.I)[0].strip()
                if len(summary) > 10:
                    res["development_summary"] = clean_ws(summary)
            elif "KEPADATAN" in lbl_up and "CAJ" not in lbl_up:
                for ln in val_first.split("\n"):
                    ln_s = clean_single_line(ln)
                    if re.search(r"tanpa\s+caj", ln_s, re.I):
                        m_v = re.search(r"(\d+(?:\.\d+)?\s*unit\s*/\s*(?:ekar|hektar))", ln_s, re.I)
                        if m_v:
                            res["density_allowed_without_charge"] = m_v.group(1)
                    elif re.search(r"dikenakan\s+caj", ln_s, re.I):
                        m_v = re.search(r"([0-9\-–.\s]+unit\s*/\s*(?:ekar|hektar)(?:\s*-\s*\d+\s*unit\s*/\s*(?:ekar|hektar))?)", ln_s, re.I)
                        if m_v:
                            res["density_max_with_charge"] = clean_single_line(m_v.group(1))[:80]
                    elif re.search(r"dicadangkan", ln_s, re.I):
                        m_v = re.search(r"(\d+(?:\.\d+)?\s*unit\s*/\s*(?:ekar|hektar))", ln_s, re.I)
                        if m_v:
                            res["density_proposed_text"] = m_v.group(1)
                            res["density_numeric"] = parse_float_num(m_v.group(1))
            elif "MAKLUMAT" in lbl_up and "PEMAJU" in lbl_up:
                ssm_block = "\n".join(val_cells)
                m_n = re.search(r"Nama\s+Pemaju\s*[:\n]\s*([^\n]+)", ssm_block, re.I)
                if m_n:
                    res["developer_company_name"] = clean_single_line(m_n.group(1))[:255]
                m_s = re.search(r"No\.?\s*Syarikat\s*[:\n]\s*([^\n]+)", ssm_block, re.I)
                if m_s:
                    res["developer_ssm_number"] = clean_single_line(m_s.group(1))[:100]
                m_ra = re.search(r"Alamat\s+Pendaftaran\s+Syarikat\s*[:\n]\s*([\s\S]+?)(?=\n\s*Alamat\s+Operasi|\n\s*(?:Nama\s+)?Pengarah|$)", ssm_block, re.I)
                if m_ra:
                    res["developer_registered_address"] = clean_single_line(m_ra.group(1))
                m_oa = re.search(r"Alamat\s+Operasi\s+Syarikat\s*[:\n]\s*([\s\S]+?)(?=\n\s*(?:Nama\s+)?Pengarah|$)", ssm_block, re.I)
                if m_oa:
                    res["developer_operating_address"] = clean_single_line(m_oa.group(1))
                m_dr = re.search(r"(?:Nama\s+)?Pengarah\s+Syarikat(?:\s+Dan\s+Alamat)?\s*[:\n]\s*([\s\S]+)$", ssm_block, re.I)
                if m_dr:
                    res["developer_directors"] = clean_ws(m_dr.group(1))
            elif "KELUASAN TANAH" in lbl_up and ("PERLETAKAN" in lbl_up or "KORDINAT" in lbl_up or "KOORDINAT" in lbl_up):
                # Multi-label merged cell in Section 5 Perihal Tanah
                v_lines = [clean_single_line(x) for x in val_first.split("\n") if clean_single_line(x)]
                area_lines = []
                for vl in v_lines:
                    if re.search(r"\b(ekar|hektar|kp|mp)\b", vl, re.I):
                        area_lines.append(vl)
                    elif re.search(r"\d+\s*[°º]\s*\d+|\b5\.\d{4,8}\s*,\s*100\.\d{4,8}\b", vl):
                        res["declared_coordinates_text"] = vl[:120]
                        res["latitude"], res["longitude"] = parse_dms_coordinates(vl)
                    elif re.match(r"^P\d{1,3}\s*[-–]", vl, re.I):
                        res["declared_parliament"] = vl[:100]
                    elif re.match(r"^N\d{1,3}\s*[-–]", vl, re.I):
                        res["declared_dun"] = vl[:100]
                    elif "akan dinilai" in vl.lower() or "cukai" in vl.lower():
                        res["assessment_tax_note"] = vl
                    elif not res["site_placement"]:
                        res["site_placement"] = vl
                    elif not res["site_condition"]:
                        res["site_condition"] = vl
                if area_lines:
                    res["declared_land_area_text"] = " ; ".join(area_lines)
            elif re.match(r"^(?:\d+\.\d+\s*)?PEMILIK\s*:?$", lbl_up):
                res["land_owners_text"] = clean_ws(val_first)
            elif re.match(r"^(?:\d+\.\d+\s*)?KATEGORI\s+TANAH\s*:?$", lbl_up):
                res["land_category"] = clean_single_line(val_first)
            elif re.match(r"^(?:\d+(?:\.\d+)?\s*)?PERKAWASAN\s*/\s*:?\s*PERLINGKUNGAN\s*:?$", lbl_up):
                for para in val_first.split("\n"):
                    p_clean = clean_single_line(para)
                    if not p_clean:
                        continue
                    if "RANCANGAN STRUKTUR" in p_clean.upper() and not res["structure_plan_zoning"]:
                        res["structure_plan_zoning"] = p_clean
                    elif ("RANCANGAN TEMPATAN" in p_clean.upper() or "DERAF RANCANGAN" in p_clean.upper()) and not res["local_plan_zoning"]:
                        res["local_plan_zoning"] = p_clean
                    elif "PERLINGKUNGAN SEMULA" in p_clean.upper() or "BAYARAN SUMBANGAN" in p_clean.upper():
                        res["rezoning_notes"] = (res["rezoning_notes"] + "\n" + p_clean).strip() if res["rezoning_notes"] else p_clean
            elif re.match(r"^(?:\d+(?:\.\d+)?\s*)?JALAN\s*/\s*LALUAN\s*:?$", lbl_up):
                res["road_access"] = clean_single_line(val_first)
            elif re.match(r"^(?:\d+(?:\.\d+)?\s*)?PENGALIRAN\s*:?$", lbl_up):
                res["drainage_outfall"] = clean_ws(val_first)
            elif "PANDANGAN" in lbl_up and "PENGARAH" in lbl_up:
                res["director_opinion"] = clean_ws(val_first)
            elif "KEPUTUSAN JAWATANKUASA MENDENGAR BANTAHAN" in lbl_up or lbl_up == "ISU" or lbl_up.endswith("\nISU"):
                parts = re.split(r"\bJabatan\s+Teknikal\b|\bPerkara\s+yang\s+tidak\s+dipatuhi\b", val_first, flags=re.I)
                if "MENDENGAR BANTAHAN" in lbl_up:
                    res["objection_hearing_date"] = parse_date(lbl_cell)
                    res["objection_summary"] = clean_ws(parts[0])[:2000]
                if len(parts) > 1:
                    for p_body in parts[1:]:
                        p_clean = clean_ws(p_body)
                        if len(p_clean) > 10:
                            res["issues"].append({
                                "issue_category": "technical_agency",
                                "subject_or_agency": "Isu Jabatan Teknikal / Ketidakpatuhan",
                                "description": p_clean[:3500],
                                "charge_amount": parse_money(p_clean),
                                "developer_response": None,
                                "department_remarks": None,
                                "sort_order": len(res["issues"]) + 1,
                            })
                elif lbl_up == "ISU":
                    res["issues"].append({
                        "issue_category": "technical_agency",
                        "subject_or_agency": "Isu Perancangan / Teknikal",
                        "description": clean_ws(val_first)[:3500],
                        "charge_amount": parse_money(val_first),
                        "developer_response": None,
                        "department_remarks": None,
                        "sort_order": len(res["issues"]) + 1,
                    })
            else:
                # Check if this row is a technical agency review row in a DOCX table
                ag_lines = [clean_single_line(x) for x in lbl_cell.split("\n") if clean_single_line(x)]
                cm_lines = [clean_single_line(x) for x in val_first.split("\n") if clean_single_line(x)]
                if ag_lines and cm_lines and any(re.search(pat, ag_lines[0], re.I) for pat, _, _ in AGENCY_MAP):
                    if len(ag_lines) == len(cm_lines) and len(ag_lines) > 1:
                        for ag_l, cm_l in zip(ag_lines, cm_lines):
                            m_no = re.match(r"^(\d+\.\d+)\s+(.+)$", ag_l)
                            ino = m_no.group(1) if m_no else None
                            aname = m_no.group(2) if m_no else ag_l
                            tr_sort += 1
                            ptr = parse_agency_review(ino, aname, cm_l, tr_sort)
                            if ptr:
                                tech_reviews.append(ptr)
                    else:
                        m_no = re.match(r"^(\d+\.\d+)\s+(.+)$", ag_lines[0])
                        ino = m_no.group(1) if m_no else None
                        aname = m_no.group(2) if m_no else " ".join(ag_lines)
                        tr_sort += 1
                        ptr = parse_agency_review(ino, aname, " ".join(cm_lines), tr_sort)
                        if ptr:
                            tech_reviews.append(ptr)

    # 4. Text-based fallbacks when not populated by DOCX tables
    if not res["applicant_name"]:
        m_app = re.search(
            r"1\.?\s*Nama\s*&\s*Alamat\s*[:\s]*Pemohon\s*[:.|]?\s*([\s\S]{5,450}?)(?=\b2\.?\s*Nama\s*&\s*Alamat|\bTarikh\s+(?:Rayuan\s+)?Dikemukakan)",
            full_text,
            re.I,
        )
        if m_app:
            res["applicant_name"], res["applicant_address"] = split_name_address(m_app.group(1))

    if not res["architect_name"]:
        m_arc = re.search(
            r"2\.?\s*Nama\s*&\s*Alamat\s*[:\s]*(?:A(?:r)?kitek|Perunding)\s*[:.|]?\s*([\s\S]{5,450}?)(?=\b3\.?\s*(?:Ringkasan|Objektif)|\bTarikh\s+Dikemukakan\s+Semula|\bBayaran\s+Pelan)",
            full_text,
            re.I,
        )
        if m_arc:
            res["architect_name"], res["architect_address"] = split_name_address(m_arc.group(1))

    if not res["development_summary"]:
        m_sum = re.search(
            r"(?:3|4)\.?\s*Ringkasan\s*[:\s]*(?:Kemajuan|Pemajuan)\s*[:.|]?\s*([\s\S]{15,1200}?)(?=\bBayaran\s+Pelan|\b3\.1\s+Pembangunan|\bPembangunan\s*:|\b4\.\s*Komponen|\b5\.\s*Perihal\s+Tanah)",
            full_text,
            re.I,
        )
        if m_sum:
            res["development_summary"] = clean_ws(m_sum.group(1))

    # GDV, Density & Plot Ratio text fallbacks
    m_gdv = re.search(r"Gross\s+Dev(?:elopment)?\s+Value(?:\s*\(GDV\))?\s*[:.|]?\s*(?:Anggaran[\s\S]{0,60}?)?(?:RM\s*)?([0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]{2})?)", full_text, re.I)
    if m_gdv:
        try:
            res["gdv_amount"] = round(float(m_gdv.group(1).replace(",", "")), 2)
        except ValueError:
            pass

    if not res["density_allowed_without_charge"]:
        m_den_no_chg = re.search(r"(?:Bilangan\s+Unit\s+)?Yang\s+Dibenarkan\s+Tanpa\s+Caj\s*[:=|]?\s*(\d+(?:\.\d+)?\s*unit\s*/\s*(?:ekar|hektar))", full_text, re.I)
        if m_den_no_chg:
            res["density_allowed_without_charge"] = clean_single_line(m_den_no_chg.group(1))[:80]

    if not res["density_max_with_charge"]:
        m_den_max = re.search(r"(?:Densiti\s+maksima\s+)?Yang\s+dikenakan\s+caj\s*[:=|]?\s*([0-9\-–.\s]+unit\s*/\s*(?:ekar|hektar)(?:\s*-\s*\d+\s*unit\s*/\s*(?:ekar|hektar))?)", full_text, re.I)
        if m_den_max:
            res["density_max_with_charge"] = clean_single_line(m_den_max.group(1))[:80]

    if not res["density_proposed_text"]:
        m_den_prop = re.search(r"(?:Densiti\s+)?yang\s+dicadangkan\s*[:=|]?\s*(\d+(?:\.\d+)?\s*unit\s*/\s*(?:ekar|hektar))", full_text, re.I)
        if m_den_prop:
            res["density_proposed_text"] = clean_single_line(m_den_prop.group(1))[:80]
            res["density_numeric"] = parse_float_num(m_den_prop.group(1))

    if res["density_numeric"] is None:
        m_den_simple = re.search(r"3\.2\s*Kepadatan\s*[:.]?\s*(\d+(?:\.\d+)?)\s*unit\s*/\s*(ekar|hektar)", full_text, re.I)
        if m_den_simple:
            res["density_numeric"] = float(m_den_simple.group(1))
            res["density_proposed_text"] = f"{m_den_simple.group(1)} unit / {m_den_simple.group(2).lower()}"

    m_pr_block = re.search(r"Nisbah\s+Plot\s*[:.]?\s*([\s\S]{5,350}?)(?=\b3\.4|\bKemudahan\s+Awam|\b4\.\s*Maklumat)", full_text, re.I)
    if m_pr_block:
        pr_text = m_pr_block.group(1)
        m_pr1 = re.search(r"Tanpa\s+Caj\s*[=:]\s*(1\s*:\s*\d+(?:\.\d+)?)", pr_text, re.I)
        if m_pr1:
            res["plot_ratio_allowed_without_charge"] = clean_single_line(m_pr1.group(1)).replace(" ", "")
        m_pr2 = re.search(r"Dengan\s+Caj\s*[=:]\s*(1\s*:\s*\d+(?:\.\d+)?)", pr_text, re.I)
        if m_pr2:
            res["plot_ratio_allowed_with_charge"] = clean_single_line(m_pr2.group(1)).replace(" ", "")
        m_pr3 = re.search(r"dicadangkan\s*[=:]\s*(1\s*:\s*(\d+(?:\.\d+)?))", pr_text, re.I)
        if m_pr3:
            res["plot_ratio_proposed_text"] = clean_single_line(m_pr3.group(1)).replace(" ", "")
            res["plot_ratio_numeric"] = float(m_pr3.group(2))

    # Fallback regex for Section 3.1 Pembangunan in PDF / Legacy PKM 10 text
    if not components:
        m_pomb = re.search(
            r"(?:3\.1\.?\s*)?Pembangunan\s*[:.]?\s*([\s\S]{10,1500}?)(?=\b3\.2\.?\s*(?:Kepadatan|Kemudahan|Gross)|\bJumlah(?:\s+Keseluruhan)?\s*:?)",
            full_text,
            re.I,
        )
        if m_pomb:
            block_31 = m_pomb.group(1)
            for m_line in re.finditer(
                r"(?:^|\n)\s*(?:[a-z]\)|[ivx]+\)|\d+[.)])\s*([^\n\d]{3,90}?(?:\(\s*\d+\s*tingkat\s*\)|\d+\s*tingkat)?)\s+(\d{1,5})(?:\s+([\d,]+(?:\.\d+)?)\s*(kp|mp)?)?(?:\s+(\d{1,3}(?:\.\d+)?))?\s*(?=\n|$)",
                block_31,
                re.I,
            ):
                cname = clean_single_line(m_line.group(1))
                u_cnt = int(m_line.group(2))
                val3 = parse_float_num(m_line.group(3))
                unit3 = (m_line.group(4) or "").lower()
                val4 = parse_float_num(m_line.group(5))
                t_sqft = None
                t_sqm = None
                pct = None
                if val3 is not None:
                    if unit3 == "kp" or val3 > 100.0:
                        t_sqft = val3
                        t_sqm = round(val3 * 0.092903, 2)
                    elif unit3 == "mp":
                        t_sqm = val3
                        t_sqft = round(val3 / 0.092903, 2)
                    elif val3 <= 100.0:
                        pct = val3
                if val4 is not None and pct is None and val4 <= 100.0:
                    pct = val4
                st = None
                m_st = re.search(r"(\d+)\s*tingkat", cname, re.I)
                if m_st:
                    st = int(m_st.group(1))
                comp_sort += 1
                components.append({
                    "phase": None,
                    "block_or_type": None,
                    "name": cname[:250],
                    "category": "Kediaman" if re.search(r"rumah|pangsapuri|apartmen|kondominium", cname, re.I) else "Komersial / Industri",
                    "number_of_units": u_cnt,
                    "number_of_storeys": st,
                    "unit_floor_area_sqft": None,
                    "unit_floor_area_sqm": None,
                    "total_floor_area_sqft": t_sqft,
                    "floor_area": t_sqm,
                    "percentage": pct,
                    "notes": None,
                    "sort_order": comp_sort,
                })

    res["components"] = components
    if components:
        unit_sum = sum(c["number_of_units"] or 0 for c in components)
        if unit_sum > 0:
            res["total_units"] = unit_sum
        storeys_list = [c["number_of_storeys"] for c in components if c["number_of_storeys"] is not None]
        if storeys_list:
            res["max_storeys"] = max(storeys_list)
        if res["total_floor_area_sqft"] is None:
            sqft_sum = sum(c["total_floor_area_sqft"] or 0.0 for c in components)
            if sqft_sum > 0:
                res["total_floor_area_sqft"] = round(sqft_sum, 2)
                res["total_floor_area_sqm"] = round(sqft_sum * 0.092903, 2)

    # 6. Public Facilities & Parking
    facilities: list[dict[str, Any]] = []
    fac_sort = 0
    m_fac_block = re.search(
        r"(?:Kemudahan\s+Awam\s+Yang\s+Akan\s+Disediakan|3\.3\s+Kawasan\s+Lapang)\s*[:.]?\s*([\s\S]{10,2500}?)(?=\b4\.\s*(?:Perihal\s+Tanah|Maklumat\s+Pemaju)|\bMaklumat\s+Pemaju|\b5\.\s*Perihal\s+Tanah)",
        full_text,
        re.I,
    )
    fac_text = m_fac_block.group(1) if m_fac_block else ""

    m_os_req = re.search(r"Yang\s+diperlukan\s*[-:–|]?\s*([\d,]+(?:\.\d+)?)\s*(kp|mp|ekar)\.?(?:\s*\((\d+(?:\.\d+)?)%\))?", fac_text, re.I)
    if m_os_req:
        res["open_space_required_sqm"] = parse_area_to_sqm(f"{m_os_req.group(1)} {m_os_req.group(2)}")
        if m_os_req.group(3):
            res["open_space_percentage"] = float(m_os_req.group(3))

    m_os_prov = re.search(r"Yang\s+disediakan(?:\s+di\s+atas\s+tanah)?\s*[-:–|]?\s*(Tidak\s+disediakan|[\d,]+(?:\.\d+)?\s*(?:kp|mp|ekar))", fac_text, re.I)
    if m_os_prov:
        prov_raw = m_os_prov.group(1)
        if "tidak" in prov_raw.lower():
            res["open_space_provided_sqm"] = 0.0
            res["open_space_notes"] = "Tidak disediakan secara fizikal"
        else:
            res["open_space_provided_sqm"] = parse_area_to_sqm(prov_raw)

    car_req_total = 0
    car_prov_total = 0
    moto_req_total = 0
    moto_prov_total = 0
    evcb_prov_total = 0
    oku_prov_total = 0

    for m_oku in re.finditer(r"termasuk\s+(\d+)\s*petak\s+OKU", fac_text, re.I):
        oku_prov_total += int(m_oku.group(1))

    for m_pk in re.finditer(
        r"(Tempat\s+Letak\s+Kereta\s+EVCB|Tempat\s+Letak\s+Motosikal|Tempat\s+Letak\s+Kereta(?:\s*/\s*Motosikal)?)\s*[-:]?\s*Yang\s+diperlukan\s*[:\-]?\s*(\d+)\s*petak[\s\S]{0,80}?Yang\s+disediakan\s*[:\-]?\s*(\d+)\s*petak",
        fac_text,
        re.I,
    ):
        kind = clean_single_line(m_pk.group(1))
        req_n = int(m_pk.group(2))
        prov_n = int(m_pk.group(3))
        fac_sort += 1
        facilities.append({
            "phase": None,
            "facility_type": classify_facility_type(kind),
            "name": kind,
            "units_required": req_n,
            "units_provided": prov_n,
            "units_surplus": prov_n - req_n,
            "area_text": f"Diperlukan: {req_n} petak, Disediakan: {prov_n} petak",
            "area_sqm": None,
            "percentage": None,
            "notes": None,
            "sort_order": fac_sort,
        })
        if "EVCB" in kind.upper():
            evcb_prov_total += prov_n
        elif "MOTOSIKAL" in kind.upper() and "KERETA" not in kind.upper():
            moto_req_total += req_n
            moto_prov_total += prov_n
        else:
            car_req_total += req_n
            car_prov_total += prov_n

    if car_req_total > 0 or car_prov_total > 0:
        res["car_parking_required"] = car_req_total
        res["car_parking_provided"] = car_prov_total
    if moto_req_total > 0 or moto_prov_total > 0:
        res["motorcycle_parking_required"] = moto_req_total
        res["motorcycle_parking_provided"] = moto_prov_total
    if oku_prov_total > 0:
        res["oku_parking_provided"] = oku_prov_total
    if evcb_prov_total > 0:
        res["evcb_parking_provided"] = evcb_prov_total

    if fac_text:
        for line in fac_text.split("\n"):
            ln = clean_single_line(line)
            if not ln or re.search(r"^(?:Bil\.?\s*Unit|Perkara|Tempat\s+Letak|Yang\s+diperlukan|Yang\s+disediakan|Lebih\s+\d|Pengiraan\s+peruntukan)", ln, re.I):
                continue
            m_f = re.match(
                r"^(?:[a-j]\)\s*|\*\s*)?((?:Pusat\s+Pemungutan\s+Sampah|Pusat\s+Komuniti|Surau|Pejabat\s+Pengurusan|Pencawang\s+Elektrik|Pili\s+Bomba|\*?\s*Kawasan\s+Lapang|Ruang\s+rekreasi|Tangki\s+Najis|Kawasan\s+Tadahan)[^\d|\n]{0,70})(?:[|\s]+(\d{1,3}))?(?:[|\s]+([\d,.]+\s*(?:kp|mp)\.?|\d+[’']\s*x\s*\d+[’']))?",
                ln,
                re.I,
            )
            if m_f:
                fname = clean_single_line(m_f.group(1)).lstrip("* ").strip()
                funits = int(m_f.group(2)) if m_f.group(2) else None
                farea = clean_single_line(m_f.group(3)) if m_f.group(3) else None
                fac_sort += 1
                facilities.append({
                    "phase": None,
                    "facility_type": classify_facility_type(fname),
                    "name": fname[:250],
                    "units_required": None,
                    "units_provided": funits,
                    "units_surplus": None,
                    "area_text": farea[:160] if farea else None,
                    "area_sqm": parse_area_to_sqm(farea),
                    "percentage": None,
                    "notes": None,
                    "sort_order": fac_sort,
                })

    res["facilities"] = facilities

    # 7. Section 4 / 5: Perihal Tanah text fallbacks
    def extract_land_field(pattern: str) -> str | None:
        m = re.search(pattern, full_text, re.I)
        if not m:
            return None
        v = clean_ws(m.group(1).strip(" |:-"))
        return v if v else None

    if not res["land_owners_text"]:
        res["land_owners_text"] = extract_land_field(r"(?:(?:4|5)\.1\s+)?Pemilik\s*[:|]\s*([\s\S]{2,500}?)(?=\b(?:(?:4|5)\.2\s+)?Kategori\s+Tanah)")

    if res["land_owners_text"]:
        pemilik = res["land_owners_text"]
        m_pa = re.search(r"((?:P\.?A\.?|PA-SKW)[A-Z0-9/\-. ]{3,70})", pemilik, re.I)
        if m_pa:
            res["power_of_attorney_ref"] = clean_single_line(m_pa.group(1))[:255]
        owners = []
        # Strip parenthetical PA note before splitting owner lines
        pemilik_no_pa = re.sub(r"\(\s*Surat\s+kuasa[\s\S]*$", "", pemilik, flags=re.I)
        for ln in pemilik_no_pa.split("\n"):
            ln_clean = clean_single_line(ln)
            if not ln_clean or re.search(r"^(?:\(?(?:Surat\s+kuasa|P\.?A\.?|PA\s+kepada|PA-SKW|melalui|bertarikh)|\d+\s+[A-Za-z]+\s+\d{4})", ln_clean, re.I):
                continue
            name_part = re.split(r"\s+-\s+\(Lot|\(", ln_clean, flags=re.I)[0].strip(" -:,.")
            if len(name_part) >= 4 and not re.fullmatch(r"(?:Sdn\.?|Bhd\.?|\d+)", name_part, re.I):
                owners.append(name_part[:255])
        res["land_owners_list"] = list(dict.fromkeys(owners))

    if not res["land_category"]:
        kat_tanah = extract_land_field(r"(?:(?:4|5)\.2\s+)?Kategori\s+Tanah\s*[:|]\s*([\s\S]{2,400}?)(?=\b(?:(?:4|5)\.3\s+)?Keluasan\s+Tanah)")
        if kat_tanah:
            res["land_category"] = clean_single_line(kat_tanah)

    if not res["declared_land_area_text"]:
        kel_tanah = extract_land_field(r"(?:(?:4|5)\.3\s+)?Keluasan\s+Tanah\s*[:|]\s*([\s\S]{2,350}?)(?=\b(?:(?:4|5)\.4\s+)?Perletakan)")
        if kel_tanah:
            res["declared_land_area_text"] = clean_single_line(kel_tanah)

    if res["declared_land_area_text"]:
        res["declared_land_area_sqm"] = parse_area_to_sqm(res["declared_land_area_text"])
        for m_la in re.finditer(r"Lot\s+(\d+)\s*[-–:]\s*([\d,.]+\s*(?:kp|mp|hektar|ekar)(?:\s*/\s*[\d,.]+\s*ekar)?)", res["declared_land_area_text"], re.I):
            res["lot_areas"].append({
                "lot_number": m_la.group(1),
                "area_text": clean_single_line(m_la.group(2)),
                "area_sqm": parse_area_to_sqm(m_la.group(2)),
            })

    if not res["site_placement"]:
        perletakan = extract_land_field(r"(?:(?:4|5)\.4\s+)?Perletakan\s*[:|]\s*([\s\S]{2,250}?)(?=\b(?:(?:4|5)\.[5678]\s+)?(?:Keadaan|Koordinat|Kordinat|Parlimen|Kadun))")
        if perletakan:
            res["site_placement"] = clean_single_line(perletakan)

    if not res["declared_coordinates_text"]:
        m_coord = re.search(r"(?:5\.[57]\s+)?Ko?ordinat\s*[:|]?\s*([^\n|]+)", full_text, re.I)
        if m_coord:
            c_txt = clean_single_line(m_coord.group(1))
            if re.search(r"\d", c_txt):
                res["declared_coordinates_text"] = c_txt[:120]
                res["latitude"], res["longitude"] = parse_dms_coordinates(c_txt)

    if not res["declared_parliament"]:
        m_par = re.search(r"(?:5\.[56]\s+)?Parlimen\s*[:|]?\s*(P\d{1,3}\s*[-–]\s*[^\n|]+)", full_text, re.I)
        if m_par:
            res["declared_parliament"] = clean_single_line(m_par.group(1))[:100]

    if not res["declared_dun"]:
        m_dun = re.search(r"(?:5\.[67]\s+)?Kadun\s*[:|]?\s*(N\d{1,3}\s*[-–]\s*[^\n|]+)", full_text, re.I)
        if m_dun:
            res["declared_dun"] = clean_single_line(m_dun.group(1))[:100]

    if not res["site_condition"]:
        keadaan = extract_land_field(r"(?:4\.5|5\.[58])\s+Keadaan\s+Tapak\s*[:|]?\s*([\s\S]{2,250}?)(?=\b5\.(?:6|9|10)\s+(?:Jalan|Cukai)|\b[56]\.\s*Perkawasan|\b5\.1[01]\.?\s*Perkawasan)")
        if keadaan:
            res["site_condition"] = clean_single_line(keadaan)
            if not res["latitude"]:
                lat, lon = parse_dms_coordinates(keadaan)
                if lat and lon:
                    res["latitude"], res["longitude"] = lat, lon

    if not res["structure_plan_zoning"]:
        perkawasan = extract_land_field(
            r"(?:[56]\.|5\.1[01]\.?)\s*Perkawasan\s*/\s*:?\s*Perlingkungan\s*[:|]?\s*([\s\S]{5,1200}?)(?=\b[67]\.?\s*(?:Jalan|Pembantah|Pengiraan\s+Caj)|\bPengiraan\s+Caj\s+Peningkatan)"
        )
        if perkawasan:
            for para in perkawasan.split("\n"):
                p_clean = clean_single_line(para)
                if not p_clean:
                    continue
                if "RANCANGAN STRUKTUR" in p_clean.upper() and not res["structure_plan_zoning"]:
                    res["structure_plan_zoning"] = p_clean
                elif ("RANCANGAN TEMPATAN" in p_clean.upper() or "DERAF RANCANGAN" in p_clean.upper()) and not res["local_plan_zoning"]:
                    res["local_plan_zoning"] = p_clean
            if not res["structure_plan_zoning"]:
                res["structure_plan_zoning"] = clean_single_line(perkawasan)

    # 9. Infrastructure Charges (Section 6)
    m_ic_den = re.search(r"Caj\s+Infrastruktur\s+Kepadatan\s+(RM\s*[0-9,.]+)", full_text, re.I)
    if not m_ic_den:
        m_ic_den = re.search(r"Jumlah\s+(?:Dikenakan\s+)?Caj\s+Peningkatan\s+Infrastruktur(?:\s+yang\s+dikenakan|\s*\(Kepadatan\))[^=]{0,120}?=\s*(RM\s*[0-9,.]+)", full_text, re.I)
    if m_ic_den:
        res["infra_charge_density_amount"] = parse_money(m_ic_den.group(1))

    m_ic_flr = re.search(r"Caj\s+Infrastruktur\s+melebihi\s+Ruang\s+Lantai\s+Setara\s+(RM\s*[0-9,.]+)", full_text, re.I)
    if not m_ic_flr:
        m_ic_flr = re.search(r"Jumlah\s+Dikenakan\s+Caj\s+Peningkatan\s+Infrastruktur\s*\(Melebihi\s+Ruang\s+Lantai\s+Setara\)[^=]{0,120}?=\s*(RM\s*[0-9,.]+)", full_text, re.I)
    if m_ic_flr:
        res["infra_charge_floor_area_amount"] = parse_money(m_ic_flr.group(1))

    m_ic_pr = re.search(r"Luas\s+Lantai\s+Perniagaan\s+Yang\s+Dikenakan\s+Caj\s*[:|]?\s*([^\n]+)", full_text, re.I)
    if m_ic_pr:
        res["infra_charge_plot_ratio_amount"] = parse_money(m_ic_pr.group(1)) or 0.0
        res["infra_charge_details"]["plot_ratio_note"] = clean_single_line(m_ic_pr.group(1))

    # 10. Jalan / Laluan & Pengaliran text fallbacks
    if not res["road_access"]:
        jalan = extract_land_field(r"(?:5\.6|6|7)\.?\s*Jalan\s*/\s*Laluan\s*[:|]?\s*([\s\S]{5,400}?)(?=\b(?:6|7|8)\.?\s*(?:Pengaliran|Perkawasan)|\bPengaliran\s*:)")
        if jalan:
            res["road_access"] = clean_single_line(jalan)

    if not res["drainage_outfall"]:
        pengaliran = extract_land_field(r"(?:7|8)\.?\s*Pengaliran\s*[:|]?\s*([\s\S]{5,600}?)(?=\b(?:8|9)\.?\s*Ulasan\s+Jabatan|\bUlasan\s+Jabatan-Jabatan\s+Teknikal)")
        if pengaliran:
            pengaliran = re.sub(r"(?:SOP\s*1-PKM|QP-PKM)[^\n]+(?:\n\s*Keluaran\s+No[^\n]+)?", "", pengaliran, flags=re.I)
            res["drainage_outfall"] = clean_ws(pengaliran)

    # 11. Technical Agency Reviews text fallback
    if not tech_reviews:
        m_tr_sec = re.search(
            r"(?:(?:8|9)\.?\s*)?Ulasan\s+Jabatan-Jabatan\s+Teknikal\s*[:.]?\s*([\s\S]{20,5000}?)(?=\b(?:9|10)\.?\s*Akta\s+Perancangan\s+Bandar|\bAkta\s+Perancangan\s+Bandar\s+Dan\s+Desa\s+1976)",
            full_text,
            re.I,
        )
        if m_tr_sec:
            tr_text = m_tr_sec.group(1)
            for m_item in re.finditer(
                r"(?:^|\n)\s*(\d+\.\d{1,2})?\s*([A-Z][A-Z0-9 &/(),.\-]{1,65}?)\s*[:|]\s*([\s\S]+?)(?=(?:\n\s*(?:\d+\.\d{1,2}\s+)?[A-Z][A-Z0-9 &/(),.\-]{1,65}?\s*[:|])|$)",
                tr_text,
            ):
                item_no = clean_single_line(m_item.group(1)) if m_item.group(1) else None
                ag_name = clean_single_line(m_item.group(2))
                ag_comm = clean_single_line(m_item.group(3))
                if re.search(r"^(?:SURAT|BIL|RUJ|BERTARIKH|TIADA|TIDAK)\b", ag_name, re.I):
                    continue
                tr_sort += 1
                parsed_tr = parse_agency_review(item_no, ag_name, ag_comm, tr_sort)
                if parsed_tr:
                    tech_reviews.append(parsed_tr)

    res["technical_reviews"] = tech_reviews

    # 12. Section 9 / 10: Akta Perancangan Bandar Dan Desa 1976 Sek. 21(6) & Neighbour Notices
    if re.search(r"Akta\s+Perancangan\s+Bandar\s+dan\s+Desa\s+1976\s+Sek\.?\s*21\(6\)\s+telah\s+diambil", full_text, re.I):
        res["sec21_notice_taken"] = True

    m_sec21 = re.search(
        r"Akta\s+Perancangan\s+Bandar\s+Dan\s+Desa\s+1976\s*[:.]?\s*([\s\S]{10,2500}?)(?=\b1[012]\.?\s*(?:Perakuan|Keputusan\s+Jawatankuasa|Isu\s*:)|\bKeputusan\s+Jawatankuasa\s+Mendengar\s+Bantahan|\bIsu\s*:)",
        full_text,
        re.I,
    )
    if m_sec21:
        sec21_text = m_sec21.group(1)
        for m_nr in re.finditer(
            r"(?:^|\n|\|)\s*(Tanah\s+Kerajaan|(?:Lot\s*)?\d{1,6}[A-Z]?)\s*[|\s]+(\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4})\s*[|\s]+(Tiada(?:\s+Bantahan)?|Ada(?:\s+Bantahan)?)\b",
            sec21_text,
            re.I,
        ):
            lot_no = clean_single_line(m_nr.group(1))
            ndate = parse_date(m_nr.group(2))
            status_txt = clean_single_line(m_nr.group(3))
            has_obj = "ada" in status_txt.lower() and "tiada" not in status_txt.lower()
            n_sort += 1
            notices.append({
                "lot_number": lot_no[:120],
                "notice_date": ndate,
                "has_objection": has_obj,
                "objection_status_text": status_txt[:120],
                "objector_name": None,
                "objection_letter_date": None,
                "objection_reasons": None,
                "sort_order": n_sort,
            })

        if not notices:
            for m_leg in re.finditer(r"(?:^|\n)\s*\d+\.\s*(\d{1,6}[A-Z]?)\s*[-–:]\s*(Tiada\s+Bantahan|Ada\s+Bantahan|[^\n]+)", sec21_text, re.I):
                lot_no = clean_single_line(m_leg.group(1))
                status_txt = clean_single_line(m_leg.group(2))
                has_obj = "ada" in status_txt.lower() and "tiada" not in status_txt.lower()
                n_sort += 1
                notices.append({
                    "lot_number": lot_no[:120],
                    "notice_date": None,
                    "has_objection": has_obj,
                    "objection_status_text": status_txt[:120],
                    "objector_name": None,
                    "objection_letter_date": None,
                    "objection_reasons": None,
                    "sort_order": n_sort,
                })

    m_hear = re.search(
        r"Keputusan\s+Jawatankuasa\s+Mendengar\s+Bantahan\s+(?:Pada\s+)?(?:(Bil\.?\s*\d+/\d{4})\s+)?(?:Pada\s+)?(\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4})([\s\S]{20,3000}?)(?=\b12\.?\s*Isu|\bJabatan\s+Teknikal\b|\bPandangan\s*Pengarah)",
        full_text,
        re.I,
    )
    if m_hear:
        if m_hear.group(1):
            res["objection_hearing_meeting"] = clean_single_line(m_hear.group(1))[:120]
        res["objection_hearing_date"] = parse_date(m_hear.group(2))
        hear_body = clean_ws(m_hear.group(3))
        res["objection_summary"] = hear_body[:2000]
        m_obj_person = re.search(r"ULASAN\s+PEMBANTAH\s+SECARA\s+BERTULIS\s*\n\s*([^\n\-]+?)\s*-\s*Lot\s*(\d+)", hear_body, re.I)
        if m_obj_person:
            obj_name = clean_single_line(m_obj_person.group(1))
            obj_lot = clean_single_line(m_obj_person.group(2))
            for n in notices:
                if n["lot_number"] == obj_lot:
                    n["objector_name"] = obj_name[:255]
                    n["has_objection"] = True

    res["neighbour_notices"] = notices

    # 13. Issues
    issues: list[dict[str, Any]] = list(res.get("issues") or [])
    iss_sort = len(issues)
    if not issues:
        m_isu = re.search(
            r"(?:\b1[12]\.?\s*)?Isu\s*:?\s*([\s\S]{15,4000}?)(?=\b1[23]\.?\s*Pandangan\s+Pengarah|\bPandangan\s*Pengarah\s+Perancang\s+Bandar)",
            full_text,
            re.I,
        )
        if m_isu:
            isu_body = clean_ws(m_isu.group(1))
            parts = re.split(r"\bPerkara\s+yang\s+tidak\s+dipatuhi\b|\bB\)\s*PERLINGKUNGAN\s+SEMULA\b", isu_body, flags=re.I)
            tech_part = parts[0]
            if len(tech_part) > 10:
                iss_sort += 1
                issues.append({
                    "issue_category": "technical_agency",
                    "subject_or_agency": "Ulasan / Halangan Jabatan Teknikal",
                    "description": tech_part[:3500],
                    "charge_amount": None,
                    "developer_response": None,
                    "department_remarks": None,
                    "sort_order": iss_sort,
                })
            if len(parts) > 1 and len(parts[1].strip()) > 10:
                nc_part = parts[1].strip()
                iss_sort += 1
                issues.append({
                    "issue_category": "non_compliance",
                    "subject_or_agency": "Perkara Tidak Dipatuhi / Caj & Perlingkungan",
                    "description": nc_part[:3500],
                    "charge_amount": parse_money(nc_part),
                    "developer_response": None,
                    "department_remarks": None,
                    "sort_order": iss_sort,
                })

    if res["is_appeal"]:
        m_ray = re.search(r"5\.\s*Rayuan\s+Pemaju\s*:\s*([\s\S]{20,4000}?)(?=\b6\.\s*Keputusan)", full_text, re.I)
        if m_ray:
            iss_sort += 1
            issues.append({
                "issue_category": "developer_appeal",
                "subject_or_agency": "Rayuan Syarat-Syarat Kebenaran Merancang",
                "description": clean_ws(m_ray.group(1))[:3500],
                "charge_amount": parse_money(m_ray.group(1)),
                "developer_response": None,
                "department_remarks": None,
                "sort_order": iss_sort,
            })

    res["issues"] = issues

    # 14. Pandangan Pengarah, Perakuan Pengarah (Conditions 1..N), Keputusan, Signatory & Prepared/Reviewed By
    if not res["director_opinion"]:
        m_pandangan = re.search(
            r"Pandangan\s*Pengarah\s+Perancang\s+Bandar\s*[:|]?\s*([\s\S]{10,1800}?)(?=\b(?:\d+\.?\s*)?Perakuan\s+Pengarah\s+Perancang\s+Bandar)",
            full_text,
            re.I,
        )
        if m_pandangan:
            res["director_opinion"] = clean_ws(m_pandangan.group(1).strip(" |:"))

    m_perakuan = re.search(
        r"Perakuan\s+Pengarah\s+Perancang\s+Bandar\s*[:\-]?\s*([\s\S]{20,12000}?)(?=\b(?:\d{1,2}\.?\s*)?Keputusan\s*[:|\n])",
        full_text,
        re.I,
    )
    conditions: list[dict[str, Any]] = []
    if m_perakuan:
        perakuan_body = m_perakuan.group(1)
        perakuan_body = re.sub(r"(?:SULIT|(?:SOP\s*1-PKM|QP-PKM)[^\n]+\n(?:\s*Keluaran\s+No[^\n]+)?)", "", perakuan_body, flags=re.I)
        # Match numbered conditions (either "1. Semua..." or separate lines in DOCX)
        for m_c in re.finditer(
            r"(?:^|\n)\s*(\d{1,2})[.)]\s+([\s\S]+?)(?=(?:\n\s*\d{1,2}[.)]\s+[A-Z])|$)",
            perakuan_body,
        ):
            c_num = int(m_c.group(1))
            c_txt = clean_single_line(m_c.group(2))
            if c_txt and 1 <= c_num <= 60:
                conditions.append({
                    "source": "osc_brief",
                    "condition_number": c_num,
                    "condition_text": c_txt,
                })
        # If DOCX numbered list auto-numbering was stripped by Word XML (<w:numPr>), extract condition paragraphs starting with standard phrases
        if not conditions:
            c_idx = 0
            for ln in perakuan_body.split("\n"):
                ln_s = clean_single_line(ln)
                if len(ln_s) < 20 or re.search(r"memperakukan\s+pelan\s+susunatur", ln_s, re.I):
                    continue
                c_idx += 1
                conditions.append({
                    "source": "osc_brief",
                    "condition_number": c_idx,
                    "condition_text": ln_s,
                })
    res["conditions"] = conditions

    if not res["committee_decision_request"]:
        m_kep = re.search(
            r"(?:\d{1,2}\.?\s*)?(?:Keputusan|Syor\s+Jawatankuasa)\s*[:|\n]\s*([\s\S]{10,500}?)(?=\(\s*[A-Z][A-Z .'@\-]{4,60}\s*\)|Bertarikh\s*:|$)",
            full_text,
            re.I,
        )
        if m_kep:
            res["committee_decision_request"] = clean_single_line(m_kep.group(1).strip(" |:"))

    m_sig = re.search(
        r"\(\s*([A-Z][A-Z .'@/\-]{4,70}?)\s*\)\s*\n\s*([^\n]{5,120})",
        full_text[int(len(full_text) * 0.40):],
    )
    if m_sig:
        res["signatory_name"] = clean_single_line(m_sig.group(1))[:160]
        res["signatory_title"] = clean_single_line(m_sig.group(2))[:160]

    tail_text = full_text[int(len(full_text) * 0.50):]
    m_prep = re.search(r"Disediakan\s+oleh\s*[:.]+\s*([^\n|]{2,80})|Disediakan\s*:\.?\s*([A-Za-z .'@/\-]{2,60})(?=\n|$)", tail_text, re.I)
    if m_prep:
        res["prepared_by"] = clean_single_line(m_prep.group(1) or m_prep.group(2))[:160]

    m_rev1 = re.search(r"(?:Di\s*semak(?:\s*\(1\))?(?:\s+oleh)?|Penyemak\s+Pertama)\s*[:.]+\s*([^\n|]{2,80})", tail_text, re.I)
    if m_rev1:
        res["reviewed_by_1"] = clean_single_line(m_rev1.group(1))[:160]

    m_rev2 = re.search(r"(?:Di\s*semak\s*(?:oleh)?\s*\(2\)\s*(?:oleh)?|Penyemak\s+Kedua)\s*[:.]+\s*([^\n|]{2,80})", tail_text, re.I)
    if m_rev2:
        res["reviewed_by_2"] = clean_single_line(m_rev2.group(1))[:160]

    return res


def process_task(task: dict[str, Any]) -> dict[str, Any]:
    app_id = task["application_id"]
    docx_path = task.get("docx_path")
    pdf_path = task.get("pdf_path")
    doc_path = task.get("doc_path")

    chosen_file = None
    chosen_format = None
    full_text = ""
    tables: list[list[list[str]]] = []

    try:
        if docx_path and os.path.isfile(docx_path):
            full_text, tables = extract_docx(docx_path)
            chosen_file = os.path.basename(docx_path)
            chosen_format = "docx"

        if (not full_text or len(full_text) < 100) and pdf_path and os.path.isfile(pdf_path):
            pdf_text, pdf_tables = extract_pdf(pdf_path)
            if len(pdf_text) > len(full_text):
                full_text = pdf_text
                if not tables:
                    tables = pdf_tables
                chosen_file = os.path.basename(pdf_path)
                chosen_format = "pdf"

        if (not full_text or len(full_text) < 100) and doc_path and os.path.isfile(doc_path):
            doc_text = extract_doc_binary(doc_path)
            if len(doc_text) > len(full_text):
                full_text = doc_text
                chosen_file = os.path.basename(doc_path)
                chosen_format = "doc"

        if not full_text or len(full_text) < 40:
            return {
                "application_id": app_id,
                "status": "unreadable_or_empty",
                "source_file": chosen_file or (os.path.basename(pdf_path or doc_path or docx_path or "")),
                "source_format": chosen_format,
                "data": None,
            }

        parsed = parse_brief_content(full_text, tables)
        return {
            "application_id": app_id,
            "status": "extracted",
            "source_file": chosen_file,
            "source_format": chosen_format,
            "data": parsed,
        }
    except Exception as exc:
        return {
            "application_id": app_id,
            "status": "error",
            "error": str(exc)[:300],
            "source_file": chosen_file,
            "source_format": chosen_format,
            "data": None,
        }


def main() -> int:
    if len(sys.argv) < 3:
        print("Usage: extract_pkm_briefs.py <input_jsonl> <output_jsonl> [workers]", file=sys.stderr)
        return 1

    in_path = sys.argv[1]
    out_path = sys.argv[2]
    workers = int(sys.argv[3]) if len(sys.argv) >= 4 else 6

    tasks: list[dict[str, Any]] = []
    with open(in_path, "r", encoding="utf-8") as fh:
        for line in fh:
            s = line.strip()
            if s:
                tasks.append(json.loads(s))

    with open(out_path, "w", encoding="utf-8") as out_fh:
        if workers <= 1 or len(tasks) <= 4:
            for t in tasks:
                res = process_task(t)
                out_fh.write(json.dumps(res, ensure_ascii=False) + "\n")
        else:
            with ProcessPoolExecutor(max_workers=workers) as pool:
                for res in pool.map(process_task, tasks, chunksize=25):
                    out_fh.write(json.dumps(res, ensure_ascii=False) + "\n")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
