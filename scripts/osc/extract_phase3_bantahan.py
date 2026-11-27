#!/usr/bin/env python3
r"""
Phase 3 JK Mendengar Bantahan (Section 21(6) Town and Country Planning Act 1976 / Akta 172)
Neighbour Objection Hearing Papers (PKM 2) & Minutes Stream-Extractor.

Processes:
  - Phase 3A (2024-2026): MEETING / MEETING_FAIL (Mesyuarat JK Bantahan, JENIS IN ('K','M','KEP'))
    from \\10.10.1.115\wwwroot\E-Surat\storage\app\files
  - Phase 3B (2003-2024): MEETING_OLD KODJK = 9 (JK Mendengar Bantahan, JENIS IN ('K','M','KM'))
    from \\10.10.1.115\wwwroot\E-Surat\storage\app\upload

Extracts:
  - Parent PKM Reference (MBSP/70/... or MPSP/70/...) & OSC Reference (MBSP/15/...)
  - Hearing Paper Code (JPB/MB/... or JPBP/MB/...)
  - Hearing Meeting Number & Date
  - Development Proposal Title, Applicant, Consultant, Development Lots, Mukim, District, Coordinates
  - Neighbour Objectors & Objector Lots (Section 21(6) table & written/oral objector blocks)
  - Written/Oral Objection Reasons, Developer/Consultant Responses, and Committee Decision (Berkaitan / Tidak Berkaitan / Tangguh)

Outputs:
  - output/bantahan-hearings/phase3_manifest.jsonl
  - output/bantahan-hearings/phase3_hearings.jsonl
  - output/bantahan-hearings/phase3_summary.json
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

import pymupdf

pymupdf.TOOLS.mupdf_display_errors(False)

ROOT_DIR = pathlib.Path(__file__).resolve().parents[2]
if str(ROOT_DIR) not in sys.path:
    sys.path.insert(0, str(ROOT_DIR))

from scripts.osc.extract_osc_corpus import extract_doc_file
from scripts.osc.extract_phase1_papers import (
    DEPT_FILE_PKM_RE,
    OSC_REF_RE,
    clean_file_ref,
    detect_magic_format,
    extract_docx_bytes,
    extract_location_and_lots,
    extract_odt_bytes,
    extract_zip_inner_doc,
    parse_oracle_date,
)
from scripts.perancang.extract_pkm_briefs import (
    clean_single_line,
    clean_ws,
    parse_date,
    parse_dms_coordinates,
)

MB_PAPER_CODE_RE = re.compile(
    r"\b(JPB[P]?\s*[/.]\s*MB\s*[/.]\s*\d{1,4}\s*[/.]\s*\d{2,4}(?:\s*\([A-Za-z0-9]+\))?)",
    re.IGNORECASE,
)


def normalise_mb_code(raw: str | None) -> str | None:
    if not raw:
        return None
    m = MB_PAPER_CODE_RE.search(raw)
    if not m:
        return None
    s = re.sub(r"\s+", "", m.group(1).upper()).replace(".", "/")
    return s[:100]


def extract_objectors_from_pkm2(full_text: str, tables: list[list[list[str]]]) -> list[dict[str, Any]]:
    objectors: list[dict[str, Any]] = []
    seen_lots: set[str] = set()

    # 1. Inspect DOCX/DOC tables for "Bil. | Nama & Alamat | Lot"
    for tbl in tables:
        flat = " ".join(" ".join(r) for r in tbl[:4]).upper()
        if "PEMBANTAH" in flat or ("NAMA" in flat and "LOT" in flat and "LAMPIRAN" in flat):
            for row in tbl:
                cells = [clean_single_line(c) for c in row if clean_single_line(c)]
                if len(cells) < 2:
                    continue
                up_r = " ".join(cells).upper()
                if "NAMA & ALAMAT" in up_r or up_r.startswith("PEMBANTAH") or up_r == "BIL. NAMA LOT":
                    continue
                # Strip leading row index "1." or "1"
                if re.fullmatch(r"\d{1,3}\.?", cells[0]) and len(cells) >= 3:
                    cells = cells[1:]
                name_addr = cells[0]
                lot_cell = cells[1] if len(cells) >= 2 else ""
                # Ignore trailing single-letter Lampiran column if cells[1] wasn't lot
                if len(cells) >= 3 and not re.search(r"\d", lot_cell) and re.search(r"\d", cells[2]):
                    lot_cell = cells[2]

                lot_tokens = re.findall(r"(?:LOT\s*|PT\s*|NO\.?\s*)?(\d{1,7}[A-Za-z]?)", lot_cell, re.IGNORECASE)
                if not lot_tokens and re.search(r"\b(?:LOT|PT)\s*\d+", name_addr, re.IGNORECASE):
                    lot_tokens = re.findall(r"\b(?:LOT|PT)\s*(\d{1,7}[A-Za-z]?)", name_addr, re.IGNORECASE)

                clean_name = name_addr.split(",")[0].strip()[:200] if "," in name_addr else name_addr[:200]
                if len(clean_name) < 3 or re.fullmatch(r"[A-Z]", clean_name):
                    continue

                if lot_tokens:
                    for lt in lot_tokens[:8]:
                        lot_lbl = f"Lot {lt}"
                        key = f"{lot_lbl.upper()}|{clean_name.upper()[:40]}"
                        if key not in seen_lots:
                            seen_lots.add(key)
                            objectors.append({
                                "lot_number": lot_lbl,
                                "objector_name": clean_name,
                                "has_objection": True,
                                "objection_letter_date": parse_date(row[-1]) if row else None,
                                "objection_reasons": None,
                            })
                else:
                    key = f"JIRAN|{clean_name.upper()[:40]}"
                    if key not in seen_lots and len(objectors) < 30:
                        seen_lots.add(key)
                        objectors.append({
                            "lot_number": "Lot Berjiran",
                            "objector_name": clean_name,
                            "has_objection": True,
                            "objection_letter_date": None,
                            "objection_reasons": None,
                        })

    # 2. Fallback from "3. Objektif : ... mendengar bantahan pemilik tanah lot 820 dan 10086"
    if not objectors:
        m_obj = re.search(
            r"mendengar\s+bantahan[^\n.]{0,120}?\b(?:lot|pt)\s*([0-9A-Za-z ,&/dan\-]{1,100}?)(?=\s*,?\s*Mukim|\s*,?\s*Seksyen|\.|\n)",
            full_text[:3000],
            re.IGNORECASE,
        )
        if m_obj:
            for m_l in re.finditer(r"\b(\d{1,7}[A-Za-z]?)\b", m_obj.group(1)):
                lot_lbl = f"Lot {m_l.group(1)}"
                if lot_lbl not in seen_lots:
                    seen_lots.add(lot_lbl)
                    objectors.append({
                        "lot_number": lot_lbl,
                        "objector_name": None,
                        "has_objection": True,
                        "objection_letter_date": None,
                        "objection_reasons": None,
                    })

    # 3. Fallback from Minute section "ULASAN PEMBANTAH ... <Name> - Lot <No> ... surat bantahan bertarikh <Date>"
    for m_ub in re.finditer(
        r"ULASAN\s+PEMBANTAH[^\n]*\n+\s*([^\n\-:]{4,120}?)\s*[-:]+\s*((?:Lot|PT)[^\n]{1,80})",
        full_text,
        re.IGNORECASE,
    ):
        oname = clean_single_line(m_ub.group(1))[:200]
        lot_raw = clean_single_line(m_ub.group(2))
        window = full_text[m_ub.end() : m_ub.end() + 400]
        letter_dt = None
        m_ldt = re.search(r"bertarikh\s+([0-9]{1,2}[./\-][0-9]{1,2}[./\-][0-9]{2,4}|\d{1,2}\s+[A-Za-z]+\s+\d{4})", window, re.IGNORECASE)
        if m_ldt:
            letter_dt = parse_date(m_ldt.group(1))
        lots_found = re.findall(r"\b(\d{1,7}[A-Za-z]?)\b", lot_raw)
        for lt in (lots_found[:6] or ["Lot Berjiran"]):
            lot_lbl = lt if lt == "Lot Berjiran" else f"Lot {lt}"
            key = f"{lot_lbl.upper()}|{oname.upper()[:40]}"
            if key not in seen_lots:
                seen_lots.add(key)
                objectors.append({
                    "lot_number": lot_lbl,
                    "objector_name": oname,
                    "has_objection": True,
                    "objection_letter_date": letter_dt,
                    "objection_reasons": None,
                })

    return objectors[:40]


def parse_hearing_block(
    *,
    phase: str,
    source_kind: str,
    source_table: str,
    source_id: int,
    meeting_number: str | None,
    meeting_date: str | None,
    fallback_title: str,
    text: str,
    tables: list[list[list[str]]],
    local_attachment_path: str | None,
    sha256: str | None,
    size_bytes: int | None,
) -> dict[str, Any] | None:
    head = text[:3500]

    # Parent PKM ref (MBSP/70/... or MPSP/70/...)
    pkm_ref = None
    m_pkm = DEPT_FILE_PKM_RE.search(head)
    if m_pkm:
        pkm_ref = clean_file_ref(m_pkm.group(1))

    osc_ref = None
    m_osc = OSC_REF_RE.search(head)
    if m_osc:
        osc_ref = clean_file_ref(m_osc.group(1))

    mb_code = normalise_mb_code(head) or normalise_mb_code(fallback_title)

    if not meeting_number:
        m_mn = re.search(
            r"MENDENGAR\s+BANTAHAN[\s\S]{0,60}?(?:BIL\.?|YANG\s+[A-Z ]+\()\s*([0-9]{1,3}\s*/\s*\d{2,4})",
            head,
            re.IGNORECASE,
        )
        if m_mn:
            meeting_number = m_mn.group(1).replace(" ", "")

    if not meeting_date:
        m_md = re.search(
            r"(?:PADA|TARIKH\s*:)\s*([0-9]{1,2}[./\-][0-9]{1,2}[./\-][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+\s+\d{4})",
            head,
            re.IGNORECASE,
        )
        if m_md:
            meeting_date = parse_date(m_md.group(1))

    loc = extract_location_and_lots(text)
    title = loc["title"] or fallback_title
    lat, lon = parse_dms_coordinates(head)

    objectors = extract_objectors_from_pkm2(text, tables)

    # Extract Objection Reasons, Developer Response, and Committee Decision
    reasons_text = None
    m_rsn = re.search(
        r"(?:ULASAN\s+PEMBANTAH|ALASAN[\s\-]*ALASAN\s+BANTAHAN|KOMEN\s+KE\s+ATAS\s+PELAN)[\s\S]{0,120}?[:\-]\s*([\s\S]{30,3000}?)(?=\n\s*(?:\d+\.\d+\.\d+\s+)?(?:ULASAN\s+PEMOHON|ULASAN\s+PEMAJU|MAKLUM\s*BALAS\s+PEMAJU|ULASAN\s+JABATAN|ULASAN\s+AHLI|KEPUTUSAN\b|8\.\s*Syor|$))",
        text,
        re.IGNORECASE,
    )
    if m_rsn:
        reasons_text = clean_ws(m_rsn.group(1))[:2500]
    else:
        m_obj_line = re.search(r"3\.\s*\|?\s*Objektif\s*:?\s*\|?\s*([^\n]{15,400})", head, re.IGNORECASE)
        if m_obj_line:
            reasons_text = clean_single_line(m_obj_line.group(1))[:600]

    dev_response = None
    m_dev = re.search(
        r"(?:ULASAN\s+PEMOHON\s*(?:/\s*PERUNDING)?|MAKLUM\s*BALAS\s+PEMAJU)[^\n]*\n+([\s\S]{25,2500}?)(?=\n\s*(?:\d+\.\d+\.\d+\s+)?(?:ULASAN\s+AHLI|ULASAN\s+JABATAN|KEPUTUSAN\b|$))",
        text,
        re.IGNORECASE,
    )
    if m_dev:
        dev_response = clean_ws(m_dev.group(1))[:2200]

    decision_summary = None
    decision_stance = "didengar"
    m_kep = re.search(
        r"(?:\d+\.\d+\.\d+\s+)?KEPUTUSAN\s*\n+([\s\S]{25,1800}?)(?=\n\s*(?:\d+\.\d+\.\d+\s+Jawatankuasa\s+bersetuju\s+untuk\s+mengesahkan|Tindakan\s*:|5\.0\s+HAL|\d+\.\d+\s+PERMOHONAN|$))",
        text,
        re.IGNORECASE,
    )
    if m_kep:
        decision_summary = clean_single_line(m_kep.group(1))[:1500]
        up_k = decision_summary.upper()
        if "TIDAK BERKAITAN" in up_k or "DITOLAK BANTAHAN" in up_k:
            decision_stance = "bantahan_tidak_berkaitan"
        elif "BERKAITAN" in up_k or "DITERIMA" in up_k:
            decision_stance = "bantahan_berkaitan"
        elif "TANGGUH" in up_k or "LAWATAN TAPAK" in up_k:
            decision_stance = "ditangguhkan"

    if objectors and reasons_text:
        short_r = clean_single_line(reasons_text)[:500]
        for o in objectors:
            if not o.get("objection_reasons"):
                o["objection_reasons"] = short_r

    if not pkm_ref and not osc_ref and not mb_code and not loc["lots"]:
        return None

    return {
        "phase": phase,
        "source_kind": source_kind,
        "source_table": source_table,
        "source_id": source_id,
        "mb_paper_code": mb_code,
        "pkm_file_ref": pkm_ref,
        "osc_file_ref": osc_ref,
        "hearing_meeting": f"JK Mendengar Bantahan Bil. {meeting_number}" if meeting_number else (mb_code or "JK Mendengar Bantahan"),
        "hearing_number": meeting_number,
        "hearing_date": meeting_date,
        "title": (title or "")[:500],
        "lots": loc["lots"],
        "mukim": loc["mukim"],
        "district": loc["district"],
        "latitude": lat,
        "longitude": lon,
        "objectors": objectors,
        "objection_reasons": reasons_text,
        "developer_response": dev_response,
        "decision_stance": decision_stance,
        "decision_summary": decision_summary,
        "local_attachment_path": local_attachment_path,
        "sha256": sha256,
        "size_bytes": size_bytes,
    }


def split_bantahan_minute(full_text: str) -> tuple[str | None, str | None, list[tuple[str, str]]]:
    head = full_text[:2500]
    m_no = None
    m_dt = None
    m_mn = re.search(
        r"MENDENGAR\s+BANTAHAN[\s\S]{0,60}?(?:BIL\.?|YANG\s+[A-Z ]+\()\s*([0-9]{1,3}\s*/\s*\d{2,4})",
        head,
        re.IGNORECASE,
    )
    if m_mn:
        m_no = m_mn.group(1).replace(" ", "")
    m_md = re.search(
        r"(?:TARIKH\s*:|pada)\s*([0-9]{1,2}\s+[A-Za-z]+\s+\d{4}|\d{1,2}[./\-]\d{1,2}[./\-]\d{2,4})",
        head,
        re.IGNORECASE,
    )
    if m_md:
        m_dt = parse_date(m_md.group(1))

    # Split on case items: "4.1 PERMOHONAN KEBENARAN MERANCANG..." or "KES 1..."
    split_re = re.compile(
        r"(?=(?:^|\n)\s*\d+\.\d+\s+(?:PERMOHONAN\s+KEBENARAN\s+MERANCANG|CADANGAN\s+|RAYUAN\s+))",
        re.IGNORECASE,
    )
    parts = split_re.split(full_text)
    items: list[tuple[str, str]] = []
    stop_re = re.compile(r"\n\s*(?:5\.0|6\.0|7\.0)?\s*(?:HAL-HAL\s+LAIN|PENANGGUHAN\s+MESYUARAT)\b", re.IGNORECASE)

    for ch in parts[1:]:
        m_stop = stop_re.search(ch[100:])
        body = ch[: 100 + m_stop.start()] if m_stop else ch[:15000]
        m_t = re.match(r"\s*\d+\.\d+\s+([\s\S]{25,650}?)(?=\n\s*(?:Pemohon\s*:|4\.\d+\.\d+|ULASAN\s+PEMBANTAH))", body, re.IGNORECASE)
        it_title = clean_single_line(m_t.group(1)) if m_t else clean_single_line(body[:300])
        items.append((it_title, body))

    return m_no, m_dt, items


def load_phase3_index(out_dir: pathlib.Path, smb_root: pathlib.Path) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    f3a = out_dir / "_raw_3a.tsv"
    if f3a.is_file():
        for line in f3a.read_text(encoding="utf-8-sig", errors="replace").splitlines():
            parts = line.split("\t")
            if len(parts) < 10 or parts[0] != "ROW3A":
                continue
            _, mid, fid, jenis, tkh, status, tajuk, nota, no_fail, nama = parts[:10]
            if jenis.strip() not in ("K", "M", "KEP"):
                continue
            rel = nama.strip().lstrip("/\\")
            if rel.lower().startswith("files/") or rel.lower().startswith("files\\"):
                rel = rel[6:].lstrip("/\\")
            rows.append({
                "phase": "3A",
                "source_table": "MEETING",
                "source_id": int(fid) if fid.isdigit() and int(fid) > 0 else int(mid),
                "jenis": jenis.strip(),
                "meeting_date": parse_oracle_date(tkh),
                "tajuk": clean_single_line(tajuk or nota),
                "lampiran": nama.strip(),
                "smb_path": str(smb_root / "files" / rel) if rel else None,
            })

    f3b = out_dir / "_raw_3b.tsv"
    if f3b.is_file():
        for line in f3b.read_text(encoding="utf-8-sig", errors="replace").splitlines():
            parts = line.split("\t")
            if len(parts) < 11 or parts[0] != "ROW3B":
                continue
            _, rid, idmes, bilmes, kodjk, kod, jenis, tkh, nfail, tajuk, dokumen = parts[:11]
            if jenis.strip() not in ("K", "M", "KM"):
                continue
            rel = dokumen.strip().lstrip("/\\")
            rows.append({
                "phase": "3B",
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
    if size <= 0 or size > 25_000_000:
        manifest["extraction_status"] = "empty_or_oversize"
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

    # Save local copy for all compact 3A files (<= 15 MB) so modern PKM 2 briefs & minutes are downloadable
    local_rel: str | None = None
    if item["phase"] == "3A" and size <= 15_000_000:
        sub = attach_dir / "3a" / item["jenis"].lower()
        sub.mkdir(parents=True, exist_ok=True)
        orig_stem = pathlib.Path(item["lampiran"]).stem or f"bantahan_{item['source_id']}"
        safe_stem = re.sub(r"[^A-Za-z0-9._\-]+", "_", orig_stem).strip("_")[:65]
        ext = canon_ext or p.suffix.lower() or ".docx"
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
        elif fmt == "zip":
            full_text, tables, _ = extract_zip_inner_doc(data)
    except Exception as exc:
        manifest["extraction_status"] = f"parse_error:{type(exc).__name__}"
        return manifest, []

    if len(full_text.strip()) < 60:
        manifest["extraction_status"] = "unreadable_or_scanned"
        return manifest, []

    hearings: list[dict[str, Any]] = []
    if item["jenis"] == "M":
        manifest["extraction_status"] = "extracted_minute"
        m_no, m_dt, items = split_bantahan_minute(full_text)
        eff_dt = m_dt or item["meeting_date"]
        for it_title, it_body in items:
            rec = parse_hearing_block(
                phase=item["phase"],
                source_kind="bantahan_minute",
                source_table=item["source_table"],
                source_id=item["source_id"],
                meeting_number=m_no,
                meeting_date=eff_dt,
                fallback_title=it_title,
                text=it_body,
                tables=[],
                local_attachment_path=local_rel,
                sha256=sha if local_rel else None,
                size_bytes=size if local_rel else None,
            )
            if rec is not None:
                hearings.append(rec)
        return manifest, hearings

    # Working paper ('K' / 'KM' / 'KEP')
    rec = parse_hearing_block(
        phase=item["phase"],
        source_kind="bantahan_paper",
        source_table=item["source_table"],
        source_id=item["source_id"],
        meeting_number=None,
        meeting_date=item["meeting_date"],
        fallback_title=item["tajuk"],
        text=full_text,
        tables=tables,
        local_attachment_path=local_rel,
        sha256=sha if local_rel else None,
        size_bytes=size if local_rel else None,
    )
    if rec is None:
        manifest["extraction_status"] = "no_hearing_identifiers"
        return manifest, []

    manifest["extraction_status"] = "extracted_paper"
    return manifest, [rec]


def deduplicate_hearings(raw_hearings: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """
    Merge PKM 2 Working Paper + Minute Hearing Item for the same PKM application
    so each parent PKM gets the union of objector lots, reasons, developer responses,
    committee decision summary, and best local attachment.
    """
    merged: dict[str, dict[str, Any]] = {}

    for h in raw_hearings:
        p_ref = (h.get("pkm_file_ref") or "").upper().replace("MPSP/", "MBSP/").replace(" ", "")
        o_ref = (h.get("osc_file_ref") or "").upper().replace("MPSP/", "MBSP/").replace(" ", "")
        mb_code = (h.get("mb_paper_code") or "").upper().replace(" ", "")
        yr = (h.get("hearing_date") or "0000")[:4]
        lot_sig = ",".join(sorted(h.get("lots") or [])[:4])

        if p_ref and len(p_ref) >= 8:
            key = f"PKM:{p_ref}"
        elif o_ref and len(o_ref) >= 8:
            key = f"OSC:{o_ref}"
        elif mb_code:
            key = f"MB:{mb_code}"
        else:
            key = f"LOT:{yr}:{h.get('mukim') or ''}:{lot_sig}"

        prev = merged.get(key)
        if prev is None:
            merged[key] = dict(h)
            continue

        for fld in (
            "mb_paper_code", "pkm_file_ref", "osc_file_ref", "hearing_number",
            "hearing_date", "mukim", "district", "latitude", "longitude",
            "objection_reasons", "developer_response", "decision_summary",
        ):
            if not prev.get(fld) and h.get(fld):
                prev[fld] = h[fld]
            elif fld in ("objection_reasons", "developer_response", "decision_summary") and h.get(fld) and len(str(h[fld])) > len(str(prev.get(fld) or "")):
                prev[fld] = h[fld]

        if h.get("decision_stance") != "didengar" and prev.get("decision_stance") == "didengar":
            prev["decision_stance"] = h["decision_stance"]

        # Merge objector lots without duplicates
        existing_obj = prev.get("objectors") or []
        seen_o = {f"{o['lot_number'].upper()}|{(o.get('objector_name') or '').upper()[:35]}" for o in existing_obj}
        for o in (h.get("objectors") or []):
            ok = f"{o['lot_number'].upper()}|{(o.get('objector_name') or '').upper()[:35]}"
            if ok not in seen_o and len(existing_obj) < 50:
                seen_o.add(ok)
                existing_obj.append(o)
        prev["objectors"] = existing_obj

        # Prefer PKM 2 brief attachment if available
        if h.get("local_attachment_path") and (
            not prev.get("local_attachment_path") or h.get("source_kind") == "bantahan_paper"
        ):
            prev["local_attachment_path"] = h["local_attachment_path"]
            prev["sha256"] = h["sha256"]
            prev["size_bytes"] = h["size_bytes"]

    out = list(merged.values())
    out.sort(key=lambda x: (x.get("hearing_date") or "", x.get("pkm_file_ref") or ""))
    return out


def main() -> int:
    out_dir = ROOT_DIR / "output" / "bantahan-hearings"
    attach_dir = out_dir / "attachments"
    out_dir.mkdir(parents=True, exist_ok=True)
    attach_dir.mkdir(parents=True, exist_ok=True)

    smb_root = pathlib.Path(r"\\10.10.1.115\wwwroot\E-Surat\storage\app")
    rows = load_phase3_index(out_dir, smb_root)
    print(f"Loaded {len(rows)} JK Mendengar Bantahan rows (3A + 3B).", flush=True)

    manifests: list[dict[str, Any]] = []
    raw_hearings: list[dict[str, Any]] = []
    done = 0

    with ProcessPoolExecutor(max_workers=12) as pool:
        futures = [pool.submit(process_row, r, attach_dir) for r in rows]
        for fut in as_completed(futures):
            m, h_list = fut.result()
            manifests.append(m)
            raw_hearings.extend(h_list)
            done += 1
            if done % 400 == 0 or done == len(rows):
                print(f"  Processed {done}/{len(rows)} | Raw hearing records={len(raw_hearings)}", flush=True)

    deduped = deduplicate_hearings(raw_hearings)
    manifests.sort(key=lambda x: (x["phase"], x["source_id"]))

    with open(out_dir / "phase3_manifest.jsonl", "w", encoding="utf-8") as fh:
        for m in manifests:
            fh.write(json.dumps(m, ensure_ascii=False) + "\n")

    with open(out_dir / "phase3_hearings.jsonl", "w", encoding="utf-8") as fh:
        for h in deduped:
            fh.write(json.dumps(h, ensure_ascii=False) + "\n")

    by_status: dict[str, int] = {}
    saved_files = 0
    saved_bytes = 0
    for m in manifests:
        st = m["extraction_status"]
        by_status[st] = by_status.get(st, 0) + 1
        if m.get("local_attachment_path"):
            saved_files += 1
            saved_bytes += int(m.get("size_bytes") or 0)

    summary = {
        "generated_at": datetime.now().isoformat(),
        "total_rows_processed": len(manifests),
        "by_extraction_status": dict(sorted(by_status.items())),
        "raw_hearing_records": len(raw_hearings),
        "deduplicated_hearings": len(deduped),
        "with_pkm_file_ref": sum(1 for h in deduped if h.get("pkm_file_ref")),
        "with_objectors": sum(1 for h in deduped if h.get("objectors")),
        "total_objector_lot_entries": sum(len(h.get("objectors") or []) for h in deduped),
        "with_developer_response": sum(1 for h in deduped if h.get("developer_response")),
        "with_decision_summary": sum(1 for h in deduped if h.get("decision_summary")),
        "local_attachments_saved": saved_files,
        "local_attachments_mb": round(saved_bytes / (1024 * 1024), 2),
    }
    with open(out_dir / "phase3_summary.json", "w", encoding="utf-8") as fh:
        json.dump(summary, fh, indent=2, ensure_ascii=False)

    print("=== PHASE 3 JK BANTAHAN SUMMARY ===")
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
