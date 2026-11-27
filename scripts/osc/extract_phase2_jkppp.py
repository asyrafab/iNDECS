#!/usr/bin/env python3
r"""
Phase 2 JKPPP (Jawatankuasa Perancangan, Pembangunan dan Pengindahan)
Landscape, Tree-Felling (Menebang Pokok Teduhan) & Open-Space Extractor.

Processes:
  - Phase 2A (2024-2026): MEETING / MEETING_FAIL (Mesyuarat JK Perancangan, Pembangunan dan Pengindahan)
    from \\10.10.1.115\wwwroot\E-Surat\storage\app\files
  - Phase 2B (2004-2024): MEETING_OLD KODJK = 5 (JK Pembangunan dan Pengindahan)
    from \\10.10.1.115\wwwroot\E-Surat\storage\app\upload

Extracts:
  1. All JKPPP Minutes (JENIS='M') -> splits every Kertas Mesyuarat item & filters strictly to
     actionable Jabatan Landskap (JLAND) tree-felling, landscape beautification (7P's / pengindahan),
     and park/open-space/playground proposals (excluding routine monthly Kitar Semula / Bersih reports).
  2. All Landscape Working Papers (JENIS='K') -> extracts native Word (.doc/.docx) & PDF papers
     (including targeted 2-page OCR on scanned 2024-2026 Landscape 'K' papers so 0 modern papers are missed),
     capturing MBSP/45/... file references, arborist species tables (Tebang / Ubah Tanam / Kekal),
     replacement ratios (1:1, 1:2, 1:3), open-space areas, locations, applicants, and decisions.

Outputs:
  - output/jkppp-landskap/phase2_manifest.jsonl
  - output/jkppp-landskap/phase2_landskap_cases.jsonl
  - output/jkppp-landskap/phase2_summary.json
"""

from __future__ import annotations

import hashlib
import io
import json
import os
import pathlib
import re
import subprocess
import sys
import tempfile
import zipfile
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
    parse_float_num,
)

TESSERACT_EXE = r"C:\Program Files\Tesseract-OCR\tesseract.exe"

MALAY_NUMBER_WORDS = {
    "SATU": 1, "SEBATANG": 1, "DUA": 2, "TIGA": 3, "EMPAT": 4, "LIMA": 5,
    "ENAM": 6, "TUJUH": 7, "LAPAN": 8, "SEMBILAN": 9, "SEPULUH": 10,
    "SEBELAS": 11, "DUA BELAS": 12, "TIGA BELAS": 13, "EMPAT BELAS": 14,
    "LIMA BELAS": 15, "ENAM BELAS": 16, "TUJUH BELAS": 17, "LAPAN BELAS": 18,
    "SEMBILAN BELAS": 19, "DUA PULUH": 20, "TIGA PULUH": 30, "EMPAT PULUH": 40,
    "LIMA PULUH": 50,
}

KNOWN_TREE_SPECIES = [
    (r"SAMANEA\s+SAMAN|HUJAN[\s\-]*HUJAN|PUKUL\s+LIMA", "Samanea saman (Hujan-Hujan)"),
    (r"KHAYA\s+SENEGALENSIS|\bKHAYA\b", "Khaya senegalensis (Khaya)"),
    (r"PTEROCARPUS\s+INDICUS|\bANGSANA\b|\bSENA\b", "Pterocarpus indicus (Angsana)"),
    (r"TABEBUIA\s+(?:ROSEA|PENTAPHYLLA|SPP\.?)|\bTECOMA\b", "Tabebuia rosea (Tecoma)"),
    (r"BUCIDA\s+MOLINETI|\bBUCIDA\b| DOA\b", "Bucida molineti (Bucida)"),
    (r"HOPEA\s+ODORATA|MERAWAN\s+SIPUT\s+JANTAN", "Hopea odorata (Merawan Siput Jantan)"),
    (r"PELTOPHORUM\s+PTEROCARPUM|BATA\s*i\s+LAUT|JEMERLANG", "Peltophorum pterocarpum (Jemerlang)"),
    (r"MIMUSOPS\s+ELENGI|BUNGA\s+TANJUNG|\bTANJUNG\b", "Mimusops elengi (Tanjung)"),
    (r"CINNAMOMUM\s+INERS|KAYU\s+MANIS|MEDANG\s+TEJA", "Cinnamomum iners (Medang Teja)"),
    (r"LAGERSTROEMIA\s+SPECIOSA|\bBUNGOR\b", "Lagerstroemia speciosa (Bungor)"),
    (r"DELONIX\s+REGIA|SEMARAK\s+API", "Delonix regia (Semarak Api)"),
    (r"ROYSTONEA\s+REGIA|ROYAL\s+PALM", "Roystonea regia (Royal Palm)"),
    (r"ARECA\s+CATECHU|POKOK\s+PINANG", "Areca catechu (Pinang)"),
    (r"GREWIA\s+TOMENTOSA|\bCENDERAI\b", "Grewia tomentosa (Cenderai)"),
    (r"FICUS\s+(?:BENJAMINA|MICROCARPA|SPP\.?)|BERINGIN|JEJAWI|\bARA\b", "Ficus spp. (Ara / Beringin)"),
    (r"SWIETENIA\s+MACROPHYLLA|\bMAHOGANI\b|\bMAHOGANY\b", "Swietenia macrophylla (Mahogani)"),
    (r"ALSTONIA\s+(?:ANGUSTILOBA|SCHOLARIS)|\bPULAI\b", "Alstonia angustiloba (Pulai)"),
    (r"TERMINALIA\s+CATAPPA|\bKETAPANG\b", "Terminalia catappa (Ketapang)"),
    (r"MILLETTIA\s+PINNATA|PONGAMIA|\bMEMPARI\b", "Millettia pinnata (Mempari)"),
    (r"SYZYGIUM\s+(?:GRANDE|CAMPANULATUM|MYRTIFOLIUM)|KELAT\s+PAYA|JAMBU\s+LAUT", "Syzygium spp. (Kelat Paya)"),
    (r"CERBERA\s+ODOL+AM|PONG[\s\-]*PONG", "Cerbera odollam (Pong-Pong)"),
    (r"PLUMERIA|\bKEMBOJA\b", "Plumeria spp. (Kemboja)"),
    (r"XANTHOSTEMON\s+CHRYSANTHUS|GOLDEN\s+PENDA", "Xanthostemon chrysanthus (Golden Penda)"),
    (r"MESUA\s+FERREA|\bPENAGA\s+LILIN\b", "Mesua ferrea (Penaga Lilin)"),
]

EXCLUDE_NON_LANDSKAP_RE = re.compile(
    r"(?:KITAR\s+SEMULA|JAWATANKUASA\s+BERTINDAK\s+BERSIH|SPEED\s+MBSP|ASRAMA\s+PEKERJA|"
    r"PENAMAAN\s+TAMAN\s+DAN\s+JALAN|NAMA\s+TAMAN\s+DAN\s+JALAN|PAPAN\s+IKLAN|BILLBOARD|"
    r"LAPORAN\s+BULANAN|MAKLUM\s*BALAS\s+MESYUARAT|AGENDA\s+MESYUARAT|SENARAI\s+KEHADIRAN|"
    r"KUTIPAN\s+SAMPAH|SISA\s+PEPEJAL|DENGGI|ANJING\s+LIAR|KUCING|PENJAJA|PASAR\s+MALAM)",
    re.IGNORECASE,
)

ACTIONABLE_LANDSKAP_RE = re.compile(
    r"(?:MENEBANG\s+.*POKOK|TEBANG\s+.*POKOK|PENEBANGAN\s+POKOK|UBAH\s*TANAM\s+POKOK|"
    r"POKOK\s+TEDUHAN|PENGINDAHAN\s+LAND?SKAP|NAIK\s*TARAF\s+LAND?SKAP|"
    r"NAIK\s*TARAF\s+TAMAN|PEMBANGUNAN\s+LAND?SKAP|TAMAN\s+POKET|POCKET\s+PARK|"
    r"TAMAN\s+REKREASI|TAMAN\s+AWAM|KAWASAN\s+LAPANG.*LAND?SKAP|PROGRAM\s+7P|"
    r"CADANGAN\s+PENGINDAHAN|KERJA[\s\-]*KERJA\s+LAND?SKAP|ALAT\s+PERMAINAN.*NAIK\s*TARAF)",
    re.IGNORECASE,
)

JLAND_FILE_REF_RE = re.compile(
    r"((?:MBSP|MPSP)\s*/\s*45\s*/\s*[0-9A-Za-z.\-/() ]{3,50})",
    re.IGNORECASE,
)


def is_actionable_landskap(title: str, body: str = "") -> bool:
    t_up = clean_single_line(title).upper()
    if not t_up or len(t_up) < 15:
        return False
    if EXCLUDE_NON_LANDSKAP_RE.search(t_up):
        return False
    if t_up.startswith("LAPORAN ") or t_up.startswith("KERTAS MAKLUMAT"):
        return False
    if ACTIONABLE_LANDSKAP_RE.search(t_up):
        return True
    if body:
        has_45 = bool(JLAND_FILE_REF_RE.search(body[:2500]))
        has_pengarah = bool(re.search(r"Pengarah\s+Land?skap|Jabatan\s+Land?skap", body, re.IGNORECASE))
        if (has_45 or has_pengarah) and ACTIONABLE_LANDSKAP_RE.search(body[:3000]):
            return True
    return False


def classify_landscape_category(title: str, body: str = "") -> str:
    up = f"{title} {body[:600]}".upper()
    if re.search(r"MENEBANG|TEBANG|PENEBANGAN|UBAH\s*TANAM", up):
        return "Kebenaran Menebang Pokok Teduhan"
    if re.search(r"ALAT\s+PERMAINAN|TAMAN\s+PERMAINAN|REKREASI|GELANGGANG|TREK\s+JOGING", up):
        return "Naik Taraf Taman Rekreasi & Alat Permainan"
    if re.search(r"7P|PENGINDAHAN|TAMAN\s+POKET|POCKET\s+PARK", up):
        return "Program Pengindahan Landskap & Kerjasama Komuniti"
    return "Pembangunan Landskap & Kawasan Lapang (JKPPP)"


def extract_species_list(text: str) -> str | None:
    found: list[str] = []
    for pat, canonical in KNOWN_TREE_SPECIES:
        if re.search(pat, text, re.IGNORECASE) and canonical not in found:
            found.append(canonical)
    # Also capture explicit scientific binomials in parentheses like "Pokok X (Genus species)"
    for m in re.finditer(r"\(\s*([A-Z][a-z]{3,18}\s+[a-z]{3,18})\s*\)", text):
        binom = clean_single_line(m.group(1))
        if not any(binom.lower() in f.lower() for f in found):
            if not any(bad in binom.lower() for bad in ("seberang perai", "pulau pinang", "majlis bandaraya", "ahli majlis", "jalan ", "taman ")):
                found.append(binom)
    if not found:
        return None
    return ", ".join(found[:8])[:500]


def extract_tree_metrics(title: str, text: str, tables: list[list[list[str]]]) -> dict[str, Any]:
    """
    Extract existing_trees, felled_trees, retained_trees (kekal + ubah tanam),
    proposed_trees (replacement trees), and open_space_area / softscape_area / hardscape_area.
    """
    existing: int | None = None
    felled: int | None = None
    relocated: int = 0
    kept: int = 0
    proposed: int | None = None

    # 1. Check structured arborist table ("JUMLAH KESELURUHAN | 110 | 103 | 7 | -")
    for tbl in tables:
        flat_h = " ".join(" ".join(r) for r in tbl[:3]).upper()
        if "JENIS POKOK" in flat_h and ("KUANTITI" in flat_h or "TEBANG" in flat_h):
            for row in tbl:
                cells = [clean_single_line(c) for c in row if clean_single_line(c)]
                if not cells:
                    continue
                if "JUMLAH" in cells[0].upper():
                    nums: list[int] = []
                    for c in cells[1:]:
                        if c in ("-", "–", "tiada", "Tiada"):
                            nums.append(0)
                        else:
                            m_n = re.match(r"^(\d{1,5})\b", c.replace(",", ""))
                            if m_n:
                                nums.append(int(m_n.group(1)))
                    if len(nums) >= 2 and nums[0] > 0:
                        existing = max(existing or 0, nums[0])
                        felled = nums[1]
                        if len(nums) >= 3:
                            relocated = nums[2]
                        if len(nums) >= 4:
                            kept = nums[3]

    # 2. Check pipe-joined JUMLAH KESELURUHAN line in text (from .doc table extraction)
    if existing is None:
        m_tot = re.search(
            r"JUMLAH\s+KESELURUHAN\s*\|\s*(\d{1,5})\s*\|\s*(\d{1,5})(?:\s*\|\s*(\d{1,5}|-))?(?:\s*\|\s*(\d{1,5}|-))?",
            text,
            re.IGNORECASE,
        )
        if m_tot:
            existing = int(m_tot.group(1))
            felled = int(m_tot.group(2))
            if m_tot.group(3) and m_tot.group(3).isdigit():
                relocated = int(m_tot.group(3))
            if m_tot.group(4) and m_tot.group(4).isdigit():
                kept = int(m_tot.group(4))

    # 3. Extract tree count from title ("MENEBANG TIGA PULUH TUJUH (37) BATANG POKOK" or "MENEBANG 12 BATANG POKOK")
    if existing is None:
        m_par = re.search(r"\(\s*(\d{1,4})\s*\)\s*BATANG\s+POKOK", f"{title}\n{text[:1500]}", re.IGNORECASE)
        if m_par:
            existing = int(m_par.group(1))
            felled = existing
        else:
            m_num = re.search(r"(?:MENEBANG|SEBANYAK|KESELURUHAN[^\d]{0,30})\s+(\d{1,4})\s*BATANG\s+POKOK", f"{title}\n{text[:2500]}", re.IGNORECASE)
            if m_num:
                existing = int(m_num.group(1))
                felled = existing
            else:
                up_t = title.upper()
                for word, val in sorted(MALAY_NUMBER_WORDS.items(), key=lambda x: -len(x[0])):
                    if re.search(rf"\b{word}\s+BATANG\s+POKOK\b", up_t):
                        existing = val
                        felled = val
                        break

    # 4. Check prose mentions of ubah tanam / dikekalkan if not from table
    if relocated == 0:
        m_ut = re.search(r"(\d{1,4})\s*(?:\(\d+\)\s*)?batang\s+pokok[^\n.]{0,35}?(?:di\s*ubah\s*tanam|ubah\s*tanam)", text, re.IGNORECASE)
        if m_ut:
            u_val = int(m_ut.group(1))
            if existing is None or u_val <= existing:
                relocated = u_val
    if kept == 0:
        m_kp = re.search(r"(\d{1,4})\s*(?:\(\d+\)\s*)?batang\s+pokok[^\n.]{0,35}?dikekalkan", text, re.IGNORECASE)
        if m_kp:
            k_val = int(m_kp.group(1))
            if existing is None or k_val <= existing:
                kept = k_val

    retained: int | None = None
    if existing is not None:
        retained = min(existing, relocated + kept)

    # 5. Replacement / proposed trees ("penggantian pada kadar 1:1 / 1:2 / 1:3" or "menanam X batang pokok")
    m_plant = re.search(
        r"(?:menanam(?:\s+semula)?|tanaman\s+gantian\s+sebanyak|diganti\s+dengan)\s+(?:[A-Za-z ]+\(\s*)?(\d{1,5})\s*\)?\s*batang\s+pokok",
        text,
        re.IGNORECASE,
    )
    ratio_str: str | None = None
    m_ratio = re.search(r"kadar\s+(1\s*:\s*([1-5]))\b", text, re.IGNORECASE)
    if m_ratio:
        ratio_str = m_ratio.group(1).replace(" ", "")
        mult = int(m_ratio.group(2))
        if m_plant:
            proposed = int(m_plant.group(1))
        elif felled and felled > 0:
            proposed = felled * mult
    elif m_plant:
        proposed = int(m_plant.group(1))

    # 6. Open space / landscape area in m²
    open_space_sqm: float | None = None
    m_area_sqm = re.search(r"keluasan[^\d\n]{0,30}([0-9,]+(?:\.\d+)?)\s*(?:meter\s+persegi|m\.?p\.?|m2|m²)\b", text, re.IGNORECASE)
    if m_area_sqm:
        v = parse_float_num(m_area_sqm.group(1))
        if v and 10.0 <= v <= 5_000_000:
            open_space_sqm = round(v, 4)
    else:
        m_area_ac = re.search(r"keluasan[^\d\n]{0,30}([0-9,]+(?:\.\d+)?)\s*ekar\b", text, re.IGNORECASE)
        if m_area_ac:
            v = parse_float_num(m_area_ac.group(1))
            if v and 0.01 <= v <= 1000:
                open_space_sqm = round(v * 4046.8564, 4)

    return {
        "existing_trees": existing,
        "felled_trees": felled,
        "relocated_trees": relocated,
        "kept_trees": kept,
        "retained_trees": retained,
        "proposed_trees": proposed,
        "replacement_ratio": ratio_str,
        "open_space_area": open_space_sqm,
    }


def extract_location_applicant_and_decision(title: str, text: str) -> dict[str, Any]:
    combined = f"{title}\n{text[:3000]}"
    up = combined.upper()

    district = None
    if "SEBERANG PERAI UTARA" in up or re.search(r"\b(?:S\.?P\.?U|KEPALA\s+BATAS|BUTTERWORTH|TASEK\s+GELUGOR|BERTAM|BAGAN\s+AJAM|BAGAN\s+DALAM|TELUK\s+AIR\s+TAWAR|SUNGAI\s+DUA)\b", up):
        district = "Seberang Perai Utara"
    elif "SEBERANG PERAI TENGAH" in up or re.search(r"\b(?:S\.?P\.?T|BUKIT\s+MERTAJAM|PERAI|SEBERANG\s+JAYA|ALMA|JURU|BANDAR\s+PERDA|PERMATANG\s+PAUH|BUKIT\s+TENGAH|MACHANG\s+BUBOK)\b", up):
        district = "Seberang Perai Tengah"
    elif "SEBERANG PERAI SELATAN" in up or re.search(r"\b(?:S\.?P\.?S|NIBONG\s+TEBAL|SIMPANG\s+AMPAT|JAWI|BATU\s+KAWAN|SUNGAI\s+BAKAP|VALDOR|BUKIT\s+TAMBUN)\b", up):
        district = "Seberang Perai Selatan"

    mukim = None
    m_mk = re.search(
        r"\b(MUKIM\s+\d{1,2}|BANDAR\s+(?:BUTTERWORTH|BUKIT\s+MERTAJAM|PERAI|NIBONG\s+TEBAL|KEPALA\s+BATAS)(?:\s+SEKSYEN\s+\d{1,2})?)",
        combined,
        re.IGNORECASE,
    )
    if m_mk:
        raw_m = clean_single_line(m_mk.group(1)).upper()
        if raw_m.startswith("MUKIM"):
            n = re.search(r"\d+", raw_m)
            mukim = f"Mukim {int(n.group(0))}" if n else raw_m.title()
        else:
            mukim = raw_m.title()

    lots: list[str] = []
    for m_l in re.finditer(r"\b(?:LOT|PT|PLOT)\s*(?:NO\.?\s*)?([0-9]{1,7}[A-Za-z]?)\b", combined[:2000], re.IGNORECASE):
        pref = "PT " if m_l.group(0).upper().startswith("PT") else "Lot "
        tok = f"{pref}{m_l.group(1)}"
        if tok not in lots:
            lots.append(tok)
        if len(lots) >= 15:
            break

    # Location address from DI ... in title
    address = None
    m_di = re.search(r"\bDI\s+((?:HADAPAN|TEPI|SEPANJANG|KAWASAN\s+LAPANG|ATAS\s+LOT|JALAN|LORONG|PERSIARAN|TAMAN|SEKOLAH|KAMPUNG)[^.\n]{8,240})", title, re.IGNORECASE)
    if m_di:
        address = clean_single_line(m_di.group(1)).strip(" ,.")
    if not address:
        address = clean_single_line(title)[:250]

    # File reference MBSP/45/...
    file_ref = None
    m_ref = JLAND_FILE_REF_RE.search(text[:2500])
    if m_ref:
        file_ref = re.sub(r"\s*/\s*", "/", clean_single_line(m_ref.group(1))).strip(" :.-|,")[:120]

    # Paper number ("Kertas Mesyuarat Bil. 7/2022")
    paper_no = None
    m_pno = re.search(r"Kertas\s+Mesyuarat\s+Bil\.?\s*([0-9]{1,3}\s*/\s*\d{4})", combined, re.IGNORECASE)
    if m_pno:
        paper_no = "JKPPP/KM/" + m_pno.group(1).replace(" ", "")

    # Applicant / requester ("diterima dari / daripada / oleh <Party> pada <Date>")
    applicant = None
    submitted_at = None
    m_app = re.search(
        r"(?:diterima\s+dari(?:pada)?|permohonan\s+dari(?:pada)?|dikemukakan\s+oleh|teduhan\s+sediada\s+oleh)\s+([^.\n]{4,140}?)(?:\s+pada\s+(?:tarikh\s+)?([0-9]{1,2}\s+[A-Za-z]+\s+\d{4}|\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4})|\s+bagi\b|\s+berkenaan\b|[.,\n])",
        text[:3500],
        re.IGNORECASE,
    )
    if m_app:
        cand_a = clean_single_line(m_app.group(1)).strip(" ,:-")
        if len(cand_a) >= 4 and not cand_a.lower().startswith("menebang"):
            applicant = cand_a[:200]
        if m_app.group(2):
            submitted_at = parse_date(m_app.group(2))

    # Decision classification
    decision_code = "DALAM_SEMAKAN"
    tail = text[-4500:] if len(text) > 4500 else text
    if re.search(r"bersetuju\s+menolak|tidak\s+diluluskan|ditolak\s+permohonan", tail, re.IGNORECASE):
        decision_code = "TOLAK"
    elif re.search(r"bersetuju\s+menangguhkan|ditangguhkan", tail, re.IGNORECASE):
        decision_code = "TANGGUH"
    elif re.search(r"bersetuju\s+memperakukan|diluluskan\s+dalam\s+Mesyuarat|Meluluskan\s+(?:kerja-kerja\s+penebangan|Permohonan)", tail, re.IGNORECASE):
        decision_code = "LULUS"

    # Recreation facilities if playground / park paper
    recreation: list[str] = []
    for pat, label in [
        (r"ALAT\s+PERMAINAN|TAMAN\s+PERMAINAN", "Alat permainan kanak-kanak"),
        (r"TREK\s+JOGING|LALUAN\s+PEJALAN\s+KAKI|WALKWAY", "Trek joging / laluan pejalan kaki"),
        (r"GAZEBO|WAKAF|PONDOK\s+REHAT", "Gazebo / wakaf rehat"),
        (r"ALAT\s+SENAMAN|OUTDOOR\s+GYM", "Peralatan senaman luar"),
        (r"GELANGGANG", "Gelanggang rekreasi"),
        (r"BANGKU\s+TAMAN|KERUSI\s+TAMAN", "Bangku taman & perabot jalan"),
    ]:
        if re.search(pat, text, re.IGNORECASE) and label not in recreation:
            recreation.append(label)

    # Reason / summary conditions
    reason = None
    m_rsn = re.search(
        r"(?:kerana|disebabkan|bagi\s+kerja-kerja|bagi\s+membolehkan)\s+([^.\n]{15,280})\.",
        text,
        re.IGNORECASE,
    )
    if m_rsn:
        reason = clean_single_line(m_rsn.group(0))[:350]

    lat, lon = parse_dms_coordinates(combined)

    return {
        "file_reference": file_ref,
        "paper_code": paper_no,
        "applicant_name": applicant,
        "submitted_at": submitted_at,
        "address": address,
        "district": district,
        "mukim": mukim,
        "lots": lots,
        "latitude": lat,
        "longitude": lon,
        "decision_code": decision_code,
        "recreation_facilities": ", ".join(recreation) if recreation else None,
        "reason_summary": reason,
    }


def build_case_record(
    *,
    phase: str,
    source_kind: str,
    source_table: str,
    source_id: int,
    meeting_number: str | None,
    meeting_date: str | None,
    title: str,
    body_text: str,
    tables: list[list[list[str]]],
    local_attachment_path: str | None,
    sha256: str | None,
    size_bytes: int | None,
    fallback_file_ref: str | None = None,
) -> dict[str, Any]:
    clean_title = clean_single_line(title)
    cat = classify_landscape_category(clean_title, body_text)
    trees = extract_tree_metrics(clean_title, body_text, tables)
    species = extract_species_list(f"{clean_title}\n{body_text}")
    meta = extract_location_applicant_and_decision(clean_title, body_text)

    file_ref = meta["file_reference"] or (clean_single_line(fallback_file_ref) if fallback_file_ref else None)
    paper_code = meta["paper_code"]

    # Build authoritative replacement_conditions / technical notes summary
    cond_lines: list[str] = []
    if meeting_number or meeting_date:
        cond_lines.append(
            f"[Mesyuarat JKPPP {meeting_number or '-'}{' · ' + meeting_date if meeting_date else ''}]"
            + (f" {paper_code}" if paper_code else "")
            + f" — Status: {meta['decision_code']}"
        )
    if trees["existing_trees"] is not None:
        parts_t = [f"Pokok terlibat: {trees['existing_trees']} batang"]
        if trees["felled_trees"] is not None:
            parts_t.append(f"Ditebang: {trees['felled_trees']} batang")
        if trees["relocated_trees"] > 0:
            parts_t.append(f"Ubah tanam: {trees['relocated_trees']} batang")
        if trees["kept_trees"] > 0:
            parts_t.append(f"Dikekalkan: {trees['kept_trees']} batang")
        if trees["replacement_ratio"]:
            parts_t.append(f"Kadar tanaman gantian: {trees['replacement_ratio']}")
        cond_lines.append(" · ".join(parts_t) + ".")
    if meta["reason_summary"]:
        cond_lines.append("Justifikasi / Sebab: " + meta["reason_summary"])

    return {
        "phase": phase,
        "source_kind": source_kind,
        "source_table": source_table,
        "source_id": source_id,
        "meeting_number": meeting_number,
        "meeting_date": meeting_date,
        "paper_code": paper_code,
        "file_reference": file_ref,
        "title": clean_title[:500],
        "landscape_category": cat,
        "applicant_name": meta["applicant_name"],
        "submitted_at": meta["submitted_at"] or meeting_date,
        "address": meta["address"],
        "district": meta["district"],
        "mukim": meta["mukim"],
        "lots": meta["lots"],
        "latitude": meta["latitude"],
        "longitude": meta["longitude"],
        "decision_code": meta["decision_code"],
        "open_space_area": trees["open_space_area"],
        "existing_trees": trees["existing_trees"],
        "retained_trees": trees["retained_trees"],
        "proposed_trees": trees["proposed_trees"],
        "proposed_species": species,
        "recreation_facilities": meta["recreation_facilities"],
        "replacement_conditions": "\n".join(cond_lines) if cond_lines else None,
        "local_attachment_path": local_attachment_path,
        "sha256": sha256,
        "size_bytes": size_bytes,
    }


def split_jkppp_minute_items(full_text: str) -> tuple[str | None, str | None, list[tuple[str, str]]]:
    """Return (meeting_number, meeting_date, list of (item_title, item_body)) from a JKPPP Minute."""
    head = full_text[:2500]
    m_no = None
    m_dt = None
    m_hdr = re.search(
        r"PENGINDAHAN\s+(?:KALI\s+KE[\s\-]*|BIL\.?\s*)([0-9]{1,3}\s*/\s*\d{4})",
        head,
        re.IGNORECASE,
    )
    if m_hdr:
        m_no = m_hdr.group(1).replace(" ", "")
    m_date = re.search(r"TARIKH\s*:\s*([0-9]{1,2}\s+[A-Za-z]+\s+\d{4}|\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4})", head, re.IGNORECASE)
    if m_date:
        m_dt = parse_date(m_date.group(1))

    # Split on "Kertas Mesyuarat Bil. X/YYYY" sections inside the minute
    pattern = re.compile(
        r"(?=(?:^|\n)\s*(?:\d+\.\d+\s+)?Kertas\s+Mesyuarat\s+Bil\.?\s*\d{1,3}\s*/\s*\d{4}\b)",
        re.IGNORECASE,
    )
    chunks = pattern.split(full_text)
    items: list[tuple[str, str]] = []
    stop_re = re.compile(
        r"\n\s*(?:4\.0\s+PEMBENTANGAN\s+KERTAS-KERTAS\s+MAKLUMAT|KERTAS\s+MAKLUMAT\s+BIL|PENANGGUHAN\s+MESYUARAT|MAKLUM\s+BALAS)\b",
        re.IGNORECASE,
    )
    for ch in chunks[1:]:
        m_stop = stop_re.search(ch[100:])
        body = ch[: 100 + m_stop.start()] if m_stop else ch[:10000]
        # Extract title lines right after "Kertas Mesyuarat Bil. X/YYYY" until "X.X.1" or paragraph body
        m_t = re.match(
            r"\s*(?:\d+\.\d+\s+)?(Kertas\s+Mesyuarat\s+Bil\.?\s*\d{1,3}\s*/\s*\d{4})\s*\n+\s*([\s\S]{15,420}?)(?=\n\s*\d+\.\d+\.\d+\b|\n\s*TUJUAN\b|\n\s*Kertas\s+(?:kerja|cadangan)\s+ini)",
            body,
            re.IGNORECASE,
        )
        if m_t:
            item_title = clean_single_line(m_t.group(2))
        else:
            lines = [clean_single_line(x) for x in body.split("\n") if clean_single_line(x)]
            item_title = " ".join(lines[1:3]) if len(lines) >= 2 else ""
        if is_actionable_landskap(item_title, body):
            items.append((item_title, body))

    return m_no, m_dt, items


def ocr_first_two_pages_pdf(data: bytes) -> str:
    if not os.path.isfile(TESSERACT_EXE):
        return ""
    texts: list[str] = []
    doc = pymupdf.open(stream=data, filetype="pdf")
    try:
        for pno in range(min(2, len(doc))):
            pix = doc[pno].get_pixmap(dpi=150)
            with tempfile.NamedTemporaryFile(suffix=".png", delete=False) as tf:
                pix.save(tf.name)
                png_path = pathlib.Path(tf.name)
            try:
                r = subprocess.run(
                    [TESSERACT_EXE, str(png_path), "stdout", "-l", "msa+eng"],
                    capture_output=True,
                    text=True,
                    timeout=25,
                )
                if r.stdout:
                    texts.append(clean_ws(r.stdout))
            except Exception:
                pass
            finally:
                png_path.unlink(missing_ok=True)
    finally:
        doc.close()
    return "\n".join(texts)


def load_phase2_index(out_dir: pathlib.Path, smb_root: pathlib.Path) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    f2a = out_dir / "_raw_2a.tsv"
    if f2a.is_file():
        for line in f2a.read_text(encoding="utf-8-sig", errors="replace").splitlines():
            parts = line.split("\t")
            if len(parts) < 10 or parts[0] != "ROW2A":
                continue
            _, mid, fid, jenis, tkh, status, tajuk, nota, no_fail, nama = parts[:10]
            rel = nama.strip().lstrip("/\\")
            if rel.lower().startswith("files/") or rel.lower().startswith("files\\"):
                rel = rel[6:].lstrip("/\\")
            # Process Minutes ('M') and Working Papers ('K')
            if jenis.strip() not in ("M", "K"):
                continue
            if jenis.strip() == "K" and not is_actionable_landskap(tajuk, nota):
                continue
            rows.append({
                "phase": "2A",
                "source_table": "MEETING",
                "source_id": int(fid) if fid.isdigit() and int(fid) > 0 else int(mid),
                "meeting_id": int(mid),
                "jenis": jenis.strip(),
                "meeting_date": parse_oracle_date(tkh),
                "no_fail": no_fail.strip(),
                "tajuk": clean_single_line(tajuk or nota),
                "lampiran": nama.strip(),
                "smb_path": str(smb_root / "files" / rel) if rel else None,
            })

    f2b = out_dir / "_raw_2b.tsv"
    if f2b.is_file():
        for line in f2b.read_text(encoding="utf-8-sig", errors="replace").splitlines():
            parts = line.split("\t")
            if len(parts) < 11 or parts[0] != "ROW2B":
                continue
            _, rid, idmes, bilmes, kodjk, kod, jenis, tkh, nfail, tajuk, dokumen = parts[:11]
            if kodjk.strip() != "5":
                continue
            j_clean = jenis.strip()
            if j_clean not in ("M", "K"):
                continue
            if j_clean == "K" and not is_actionable_landskap(tajuk, nfail):
                continue
            rel = dokumen.strip().lstrip("/\\")
            rows.append({
                "phase": "2B",
                "source_table": "MEETING_OLD",
                "source_id": int(rid),
                "meeting_id": int(idmes) if idmes.isdigit() else 0,
                "jenis": j_clean,
                "meeting_date": parse_oracle_date(tkh),
                "no_fail": nfail.strip(),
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

    # Skip PowerPoint slides (.ppt/.pptx) and Excel (.xls/.xlsx)
    if p.suffix.lower() in (".ppt", ".pptx", ".xls", ".xlsx"):
        manifest["detected_format"] = p.suffix.lower().lstrip(".")
        manifest["extraction_status"] = "skipped_presentation_or_sheet"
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

    # Save compact local attachment for Phase 2A (all M & K <= 15 MB) and Phase 2B actionable K / M (<= 8 MB)
    local_rel: str | None = None
    if (item["phase"] == "2A" and size <= 15_000_000) or (item["phase"] == "2B" and item["jenis"] == "K" and size <= 8_000_000):
        sub = attach_dir / item["phase"].lower() / item["jenis"].lower()
        sub.mkdir(parents=True, exist_ok=True)
        orig_stem = pathlib.Path(item["lampiran"]).stem or f"jkppp_{item['source_id']}"
        safe_stem = re.sub(r"[^A-Za-z0-9._\-]+", "_", orig_stem).strip("_")[:65]
        ext = canon_ext or p.suffix.lower() or ".pdf"
        local_file = sub / f"{item['source_id']}_{safe_stem}{ext}"
        if not local_file.is_file() or local_file.stat().st_size != size:
            local_file.write_bytes(data)
        local_rel = str(local_file.relative_to(ROOT_DIR)).replace("\\", "/")
        manifest["local_attachment_path"] = local_rel

    full_text = ""
    tables: list[list[list[str]]] = []
    try:
        if fmt == "docx":
            full_text, tables = extract_docx_bytes(data)
        elif fmt == "doc":
            with tempfile.NamedTemporaryFile(suffix=".doc", delete=False) as tf:
                tf.write(data)
                tmp_doc = pathlib.Path(tf.name)
            try:
                _, full_text, tbl_dicts, _ = extract_doc_file(tmp_doc)
                tables = [t["rows"] for t in tbl_dicts if isinstance(t, dict) and "rows" in t]
            finally:
                tmp_doc.unlink(missing_ok=True)
        elif fmt == "odt":
            full_text, tables = extract_odt_bytes(data)
        elif fmt == "pdf":
            doc = pymupdf.open(stream=data, filetype="pdf")
            try:
                max_pg = len(doc) if item["jenis"] == "M" else min(len(doc), 16)
                full_text = "\n".join(clean_ws(doc[i].get_text("text") or "") for i in range(max_pg))
            finally:
                doc.close()
            # If modern 2A Landscape Working Paper ('K') is a scanned PDF, OCR first 2 pages!
            if len(full_text.strip()) < 80 and item["phase"] == "2A" and item["jenis"] == "K":
                full_text = ocr_first_two_pages_pdf(data)
                manifest["detected_format"] = "pdf_ocr"
    except Exception as exc:
        manifest["extraction_status"] = f"parse_error:{type(exc).__name__}"
        return manifest, []

    cases: list[dict[str, Any]] = []
    if item["jenis"] == "M":
        if len(full_text.strip()) < 100:
            manifest["extraction_status"] = "scanned_minute"
            return manifest, []
        manifest["extraction_status"] = "extracted_minute"
        m_no, m_dt, minute_items = split_jkppp_minute_items(full_text)
        eff_dt = m_dt or item["meeting_date"]
        for it_title, it_body in minute_items:
            cases.append(
                build_case_record(
                    phase=item["phase"],
                    source_kind="jkppp_minute",
                    source_table=item["source_table"],
                    source_id=item["source_id"],
                    meeting_number=m_no,
                    meeting_date=eff_dt,
                    title=it_title,
                    body_text=it_body,
                    tables=[],
                    local_attachment_path=local_rel,
                    sha256=sha if local_rel else None,
                    size_bytes=size if local_rel else None,
                )
            )
        return manifest, cases

    # JENIS == 'K' (Working Paper)
    if len(full_text.strip()) < 40:
        # Even if a legacy scanned K PDF had no text layer, if its index title in 2A/2B is an explicit
        # tree-felling / landscape proposal ("PERMOHONAN KEBENARAN MENEBANG 37 BATANG POKOK..."), capture from title!
        if is_actionable_landskap(item["tajuk"], "") and len(item["tajuk"]) >= 35:
            manifest["extraction_status"] = "extracted_from_title_index"
            cases.append(
                build_case_record(
                    phase=item["phase"],
                    source_kind="jkppp_paper_index",
                    source_table=item["source_table"],
                    source_id=item["source_id"],
                    meeting_number=None,
                    meeting_date=item["meeting_date"],
                    title=item["tajuk"],
                    body_text=item["tajuk"],
                    tables=[],
                    local_attachment_path=local_rel,
                    sha256=sha if local_rel else None,
                    size_bytes=size if local_rel else None,
                    fallback_file_ref=item["no_fail"],
                )
            )
            return manifest, cases
        manifest["extraction_status"] = "scanned_paper_no_text"
        return manifest, []

    if not is_actionable_landskap(item["tajuk"], full_text):
        manifest["extraction_status"] = "filtered_non_landskap"
        return manifest, []

    manifest["extraction_status"] = "extracted_paper"
    # Extract clean proposal title from paper body if index title is generic like "Kertas Mesyuarat Bil.3/2024"
    eff_title = item["tajuk"]
    m_body_title = re.search(
        r"((?:Permohonan\s+Kebenaran\s+Menebang|Cadangan\s+(?:Pengindahan|Naik\s*taraf|Pembangunan)\s+Land?skap)[^\n]{15,350})",
        full_text[:2500],
        re.IGNORECASE,
    )
    if m_body_title and (len(eff_title) < 45 or "KERTAS MESY" in eff_title.upper()):
        eff_title = clean_single_line(m_body_title.group(1))

    m_mno = re.search(r"PENGINDAHAN[\s\S]{0,80}?BIL\.?\s*([0-9]{1,3}\s*/\s*\d{4})", full_text[:1200], re.IGNORECASE)
    cases.append(
        build_case_record(
            phase=item["phase"],
            source_kind="jkppp_paper",
            source_table=item["source_table"],
            source_id=item["source_id"],
            meeting_number=m_mno.group(1).replace(" ", "") if m_mno else None,
            meeting_date=item["meeting_date"],
            title=eff_title,
            body_text=full_text,
            tables=tables,
            local_attachment_path=local_rel,
            sha256=sha if local_rel else None,
            size_bytes=size if local_rel else None,
            fallback_file_ref=item["no_fail"],
        )
    )
    return manifest, cases


def deduplicate_cases(raw_cases: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """
    Merge duplicate representations of the same JKPPP landscape case
    (e.g. a Kertas Mesyuarat + its corresponding Minit Mesyuarat item + follow-up confirmation).
    """
    merged_by_key: dict[str, dict[str, Any]] = {}

    for c in raw_cases:
        f_ref = (c.get("file_reference") or "").upper().replace("MPSP/", "MBSP/").replace(" ", "")
        p_code = (c.get("paper_code") or "").upper().replace(" ", "")
        norm_title = re.sub(r"[^A-Z0-9]+", "", (c.get("title") or "").upper())[:90]
        yr = (c.get("meeting_date") or "0000")[:4]

        if f_ref and len(f_ref) >= 8:
            key = f"REF:{f_ref}"
        elif p_code:
            key = f"PAPER:{p_code}"
        else:
            key = f"TITLE:{yr}:{norm_title}"

        prev = merged_by_key.get(key)
        if prev is None:
            merged_by_key[key] = dict(c)
            continue

        # Merge: prefer working paper's rich species/table counts + local paper PDF,
        # and prefer minute's final LULUS/TOLAK/TANGGUH decision!
        for field in (
            "file_reference", "paper_code", "applicant_name", "address", "district",
            "mukim", "open_space_area", "existing_trees", "retained_trees",
            "proposed_trees", "proposed_species", "recreation_facilities",
        ):
            if prev.get(field) is None and c.get(field) is not None:
                prev[field] = c[field]

        if c.get("lots") and not prev.get("lots"):
            prev["lots"] = c["lots"]

        if c.get("decision_code") in ("LULUS", "TOLAK", "TANGGUH") and prev.get("decision_code") == "DALAM_SEMAKAN":
            prev["decision_code"] = c["decision_code"]

        # Prefer individual working paper attachment over bulk minute if both exist, or keep whichever exists
        if c.get("local_attachment_path") and (
            not prev.get("local_attachment_path") or c.get("source_kind", "").startswith("jkppp_paper")
        ):
            prev["local_attachment_path"] = c["local_attachment_path"]
            prev["sha256"] = c["sha256"]
            prev["size_bytes"] = c["size_bytes"]

        if c.get("replacement_conditions") and c["replacement_conditions"] not in (prev.get("replacement_conditions") or ""):
            prev["replacement_conditions"] = (
                (prev.get("replacement_conditions") or "") + "\n" + c["replacement_conditions"]
            ).strip()[:2000]

    out = list(merged_by_key.values())
    out.sort(key=lambda x: (x.get("meeting_date") or "", x.get("title") or ""))
    return out


def main() -> int:
    out_dir = ROOT_DIR / "output" / "jkppp-landskap"
    attach_dir = out_dir / "attachments"
    out_dir.mkdir(parents=True, exist_ok=True)
    attach_dir.mkdir(parents=True, exist_ok=True)

    smb_root = pathlib.Path(r"\\10.10.1.115\wwwroot\E-Surat\storage\app")
    rows = load_phase2_index(out_dir, smb_root)
    print(f"Loaded {len(rows)} candidate JKPPP Minute & Landscape Paper rows (2A + 2B).", flush=True)

    manifests: list[dict[str, Any]] = []
    raw_cases: list[dict[str, Any]] = []
    done = 0

    with ProcessPoolExecutor(max_workers=12) as pool:
        futures = [pool.submit(process_row, r, attach_dir) for r in rows]
        for fut in as_completed(futures):
            m, c_list = fut.result()
            manifests.append(m)
            raw_cases.extend(c_list)
            done += 1
            if done % 150 == 0 or done == len(rows):
                print(f"  Processed {done}/{len(rows)} | Raw landscape items={len(raw_cases)}", flush=True)

    deduped = deduplicate_cases(raw_cases)
    manifests.sort(key=lambda x: (x["phase"], x["source_id"]))

    with open(out_dir / "phase2_manifest.jsonl", "w", encoding="utf-8") as fh:
        for m in manifests:
            fh.write(json.dumps(m, ensure_ascii=False) + "\n")

    with open(out_dir / "phase2_landskap_cases.jsonl", "w", encoding="utf-8") as fh:
        for c in deduped:
            fh.write(json.dumps(c, ensure_ascii=False) + "\n")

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

    for c in deduped:
        cat = c["landscape_category"]
        by_cat[cat] = by_cat.get(cat, 0) + 1

    summary = {
        "generated_at": datetime.now().isoformat(),
        "candidate_rows_processed": len(manifests),
        "by_extraction_status": dict(sorted(by_status.items())),
        "raw_landscape_items_extracted": len(raw_cases),
        "deduplicated_landscape_cases": len(deduped),
        "by_landscape_category": dict(sorted(by_cat.items())),
        "with_tree_counts": sum(1 for c in deduped if c.get("existing_trees") is not None),
        "with_species": sum(1 for c in deduped if c.get("proposed_species") is not None),
        "with_open_space_area": sum(1 for c in deduped if c.get("open_space_area") is not None),
        "local_attachments_saved": saved_files,
        "local_attachments_mb": round(saved_bytes / (1024 * 1024), 2),
    }
    with open(out_dir / "phase2_summary.json", "w", encoding="utf-8") as fh:
        json.dump(summary, fh, indent=2, ensure_ascii=False)

    print("=== PHASE 2 JKPPP LANDSKAP SUMMARY ===")
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
