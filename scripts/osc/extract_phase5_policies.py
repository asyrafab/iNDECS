#!/usr/bin/env python3
r"""
Phase 5 MMK / MMKN & Council Development-Control Policy Library Extractor.

Reads output/policy-library/_raw_5_all.tsv (POL_DOK, POL_MOD, POL_OLD),
filters strictly to development-control guidelines, standards, by-laws, fee schedules,
and State EXCO (MMK) development decisions across JPBD, JBANG, JKEJ, and JLAND,
extracts full text (including OCR fallback on short scanned MMK PDFs),
produces a clean valid PDF for every entry (preserving native PDFs and rendering
Word .doc/.docx guidelines into clean A4 PDFs via PyMuPDF Story/Page),
and writes:
  - output/policy-library/phase5_policies.jsonl
  - output/policy-library/phase5_summary.json
  - output/policy-library/pdfs/<slug>.pdf
"""

from __future__ import annotations

import hashlib
import json
import os
import pathlib
import re
import subprocess
import sys
import tempfile
from concurrent.futures import ProcessPoolExecutor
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
from scripts.perancang.extract_pkm_briefs import clean_single_line, clean_ws

TESSERACT_EXE = r"C:\Program Files\Tesseract-OCR\tesseract.exe"

EXCLUDE_NON_DEV_RE = re.compile(
    r"(?:COVID[\s\-]*19|NAJIS\s+KHINZIR|STADIUM\s+MINI|UNESCO|PASAR\s+AWAM|GERAI|PENJAJA|"
    r"KERUSI\s+DAN\s+MEJA\s+TAMBAHAN|MELETAKKAN\s+KERUSI\s+MEJA|SIAR\s+KAKI.*PERNIAGAAN|"
    r"MEMBINA\s+SPEED\s+TABLE|MEMBATALKAN.*SPEED\s+TABLE|LESEN\s+PREMIS\s+DAN\s+IKLAN|"
    r"PEMASANGAN\s+IKLAN|ANJING|KUCING|KITAR\s+SEMULA|SISA\s+PEPEJAL|CUKAI\s+TAKSIRAN|"
    r"PERJAWATAN|BELANJAWAN|BAJET\s+TAHUNAN|PELANTIKAN\s+AHLI)",
    re.IGNORECASE,
)

INCLUDE_DEV_POLICY_RE = re.compile(
    r"(?:GARIS\s+PANDUAN|DASAR\s+|UNDANG[\s\-]*UNDANG\s+KECIL|\bUUK\b|PIAWAIAN|SYARAT\s+BARU|"
    r"KEBENARAN\s+MERANCANG|PELAN\s+BANGUNAN|ANJAKAN\s+BANGUNAN|KEPADATAN\s+PEMBANGUNAN|"
    r"NISBAH\s+PLOT|RANCANGAN\s+TEMPATAN|RANCANGAN\s+STRUKTUR|SEKIM\s+PERUMAHAN|SKIM\s+PERUMAHAN|"
    r"RUMAH\s+MAMPU\s+MILIK|ASRAMA\s+PEKERJA|PENGINAPAN\s+PEKERJA|PUSAT\s+JAGAAN|TASKA|TADIKA|"
    r"TANAH\s+LAPANG|KAWASAN\s+LAPANG|POKOK|LAND?SKAP|LAMPU\s+JALAN|SMART\s+STREET\s+POLE|"
    r"TELEKOMUNIKASI|PERPARITAN|SALIRAN|TEBING|CERUN|KERJA\s+TANAH|PALANG\s+BESI|"
    r"CAJ\s+PEMAJUAN|BAYARAN\s+SUMBANGAN|PENGECUALIAN.*MERANCANG|\bEVCB\b|\bSPAH\b|\bOTTV\b)",
    re.IGNORECASE,
)


def is_genuine_dev_policy(title: str) -> bool:
    t = clean_single_line(title)
    if len(t) < 18:
        return False
    if EXCLUDE_NON_DEV_RE.search(t):
        return False
    return bool(INCLUDE_DEV_POLICY_RE.search(t))


ESURAT_STAMP_RE = re.compile(
    r"\(T\)\s*Majlis\s+Bandaraya\s+Seberang\s+Perai\s+(?:Dokumen|Surat)\s+\S+\s+telah\s+(?:dicetak|diterima)[\s\S]{0,160}?(?:am|pm)\b",
    re.IGNORECASE,
)


def strip_esurat_stamp(text: str) -> str:
    return clean_ws(ESURAT_STAMP_RE.sub("", text or ""))


def clean_policy_title(raw_title: str, source_kind: str, bil_mesy: str) -> str:
    s = raw_title.replace("\\n", " ")
    s = re.sub(r"^\s*potongan\s+minit\s*:\s*", "", s, flags=re.IGNORECASE)
    # Fix legacy Oracle WE8MSWIN1252 smart-quote '?' artifacts around quoted phrases
    s = re.sub(r"\?([A-Za-z0-9][^?]{2,60}[A-Za-z0-9])\?", r'"\1"', s)
    # Remove trailing "(Perkara X.X dari butir-butir...)" repetition in MMK titles
    s = re.split(r"\(\s*Perkara\s+\d+", s, flags=re.IGNORECASE)[0]
    s = clean_single_line(s).strip(" -:;.")
    if source_kind == "POL_DOK" and "MMK" not in s.upper() and bil_mesy:
        s = f"[MMK {bil_mesy}] {s}"
    return s[:250]


def map_department_and_types(title: str, text: str) -> tuple[str, list[str], str]:
    """Return (department_id, application_type_ids, library_category) prioritizing title over body text."""
    t_up = title.upper()
    probe = f"{t_up}\n{text[:1200].upper()}"

    # Category mapping into LibraryDocument::CATEGORIES
    if re.search(r"UNDANG[\s\-]*UNDANG\s+KECIL|\bUUK\b|\bAKTA\b|PERATURAN|PENGUATKUASAAN", t_up):
        cat = "undang_undang"
    elif re.search(r"\bPIAWAIAN\b|SPESIFIKASI|SYARAT\s+BARU|ANJAKAN\s+BANGUNAN", t_up):
        cat = "piawaian"
    elif re.search(r"GARIS\s+PANDUAN|\bGP\b|PANDUAN|MANUAL", t_up):
        cat = "garis_panduan"
    else:
        cat = "lain"

    # Title-first department & application_types routing so cross-references in body don't misroute
    if re.search(r"KERJA\s+TANAH|BONGGOL\s+JALAN|\bHUMP\b|PALANG\s+BESI|LAMPU\s+ISYARAT|PERPARITAN|SALIRAN|TEBING|CERUN|SAMBUNGAN\s+JALAN|JALAN\s+80\s+KAKI|\bBORR\b|PENINGKATAN\s+INFRASTRUKTUR|MENAIKTARAF\s+JALAN", t_up):
        return "JKEJ", ["PKT", "PKP"], cat
    if re.search(r"LAMPU\s+JALAN|SMART\s+STREET\s+POLE", t_up):
        return "JKEJ", ["LJUP", "PKP"], cat
    if re.search(r"TELEKOMUNIKASI|MENARA\s+PEMANCAR|STRUKTUR\s+PEMANCAR", t_up):
        return "JBANG", ["TEL", "PB"], cat
    if re.search(r"BINAAN\s+TAMBAHAN|ANJAKAN\s+BANGUNAN|PELAN\s+BANGUNAN|PERMIT\s+SEMENTARA|TEMPAT\s+INAP|\bSPAH\b|\bOTTV\b|BANGUNAN\s+WARISAN", t_up):
        return "JBANG", ["PB", "PBK", "PBS"], cat
    if re.search(r"TANAH\s+LAPANG|KAWASAN\s+LAPANG|\bPOKOK\b|LAND?SKAP|VERTICAL\s+LANDSCAPE|TAMAN\s+REKREASI|ALAT\s+PERMAINAN|BAHAN\s+TANAMAN", t_up):
        return "JLAND", ["PL"], cat
    if re.search(r"KEBENARAN\s+MERANCANG|PUSAT\s+JAGAAN|TASKA|TADIKA|CAJ\s+PEMAJUAN|CAJ\s+PEMBANGUNAN|NISBAH\s+PLOT|SEKIM\s+PERUMAHAN|SKIM\s+PERUMAHAN|RUMAH\s+MAMPU\s+MILIK|PEKERJA\s+ASING|PENGINAPAN\s+PEKERJA|ASRAMA\s+PEKERJA|TEMPAT\s+LETAK|\bEVCB\b|TUKAR\s*GUNA|MENUKAR\s+KEGUNAAN|GUARDED|ZERO\s+LOT|BURUNG\s+WALIT|AKUAKULTUR|KEMPEN\s+PEMILIKAN\s+RUMAH", t_up):
        return "JPBD", ["PKM"], cat

    # Fallback to body inspection
    if re.search(r"TANAH\s+LAPANG|KAWASAN\s+LAPANG|POKOK|LAND?SKAP", probe):
        return "JLAND", ["PL"], cat
    if re.search(r"LAMPU\s+JALAN|SMART\s+STREET\s+POLE", probe):
        return "JKEJ", ["LJUP", "PKP"], cat
    if re.search(r"PERPARITAN|SALIRAN|KERJA\s+TANAH|CERUN", probe):
        return "JKEJ", ["PKT", "PKP"], cat
    if re.search(r"TELEKOMUNIKASI|MENARA\s+PEMANCAR", probe):
        return "JBANG", ["TEL", "PB"], cat
    if re.search(r"PELAN\s+BANGUNAN|BINAAN\s+TAMBAHAN|\bSPAH\b|\bOTTV\b", probe):
        return "JBANG", ["PB", "PBK", "PBS"], cat

    return "JPBD", ["PKM"], cat


def render_text_to_pdf(title: str, subtitle: str, body_text: str, out_pdf: pathlib.Path) -> None:
    """Render extracted Word (.doc/.docx) policy text into a clean A4 PDF for LibraryController streaming."""
    doc = pymupdf.open()
    page_w, page_h = 595.0, 842.0
    margin = 50.0
    usable_w = page_w - 2 * margin
    fontsize = 10.0
    line_h = 14.5

    header_lines = [
        "MAJLIS BANDARAYA SEBERANG PERAI — ARKIB PERPUSTAKAAN DASAR & GARIS PANDUAN",
        title,
        subtitle,
        "-" * 92,
        "",
    ]

    wrapped_lines: list[str] = []
    for raw_ln in header_lines + body_text.splitlines():
        ln = raw_ln.expandtabs(4).rstrip()
        if not ln:
            wrapped_lines.append("")
            continue
        while len(ln) > 95:
            split_at = ln.rfind(" ", 0, 95)
            if split_at <= 20:
                split_at = 95
            wrapped_lines.append(ln[:split_at])
            ln = ln[split_at:].lstrip()
        wrapped_lines.append(ln)

    lines_per_page = int((page_h - 2 * margin) // line_h)
    for start in range(0, max(1, len(wrapped_lines)), lines_per_page):
        page = doc.new_page(width=page_w, height=page_h)
        y = margin
        for ln in wrapped_lines[start : start + lines_per_page]:
            # Sanitize characters outside WinAnsi for Base14 Helvetica fallback; use helv
            safe_ln = ln.encode("latin-1", errors="replace").decode("latin-1")
            page.insert_text((margin, y), safe_ln, fontsize=fontsize, fontname="helv")
            y += line_h

    doc.save(str(out_pdf))
    doc.close()


def ocr_pdf_pages(data: bytes, max_pages: int = 6) -> list[str]:
    if not os.path.isfile(TESSERACT_EXE):
        return []
    pages_out: list[str] = []
    doc = pymupdf.open(stream=data, filetype="pdf")
    try:
        for pno in range(min(len(doc), max_pages)):
            try:
                pix = doc[pno].get_pixmap(dpi=150)
                png_bytes = pix.tobytes("png")
                r = subprocess.run(
                    [TESSERACT_EXE, "stdin", "stdout", "-l", "msa+eng"],
                    input=png_bytes,
                    capture_output=True,
                    timeout=25,
                )
                raw_txt = (r.stdout or b"").decode("utf-8", errors="replace")
                cleaned = strip_esurat_stamp(raw_txt)
                if cleaned:
                    pages_out.append(cleaned)
            except Exception:
                pass
    finally:
        doc.close()
    return pages_out


def load_candidates(out_dir: pathlib.Path, smb_root: pathlib.Path) -> list[dict[str, Any]]:
    raw_file = out_dir / "_raw_5_all.tsv"
    candidates: list[dict[str, Any]] = []

    for line in raw_file.read_text(encoding="utf-8-sig", errors="replace").splitlines():
        parts = line.split("\t")
        kind = parts[0]
        if kind == "POL_DOK" and len(parts) >= 9:
            _, did, dfid, kat, tkh, bil, ruj, tajuk, nama = parts[:9]
            if not is_genuine_dev_policy(tajuk):
                continue
            rel = nama.strip().lstrip("/\\")
            if rel.lower().startswith(("files/", "files\\")):
                rel = rel[6:].lstrip("/\\")
            candidates.append({
                "source_kind": "POL_DOK",
                "source_id": f"DOK_{did}_{dfid}",
                "committee": kat.strip() or "Potongan Minit MMK",
                "doc_date": parse_oracle_date(tkh),
                "meeting_no": bil.strip(),
                "reference_no": ruj.strip(),
                "raw_title": tajuk,
                "smb_path": str(smb_root / "files" / rel) if rel else None,
                "orig_name": pathlib.Path(rel).name if rel else f"mmk_{did}.pdf",
            })
        elif kind == "POL_MOD" and len(parts) >= 9:
            _, mid, mfid, comm, tkh, jenis, ruj, tajuk, nama = parts[:9]
            if not is_genuine_dev_policy(tajuk):
                continue
            rel = nama.strip().lstrip("/\\")
            if rel.lower().startswith(("files/", "files\\")):
                rel = rel[6:].lstrip("/\\")
            candidates.append({
                "source_kind": "POL_MOD",
                "source_id": f"MOD_{mid}_{mfid}",
                "committee": comm.strip(),
                "doc_date": parse_oracle_date(tkh),
                "meeting_no": "",
                "reference_no": ruj.strip(),
                "raw_title": tajuk,
                "smb_path": str(smb_root / "files" / rel) if rel else None,
                "orig_name": pathlib.Path(rel).name if rel else f"policy_{mid}.pdf",
            })
        elif kind == "POL_OLD" and len(parts) >= 8:
            _, rid, kodjk, jenis, tkh, nfail, tajuk, dok = parts[:8]
            if not is_genuine_dev_policy(tajuk):
                continue
            rel = dok.strip().lstrip("/\\")
            comm_map = {"2": "JK Perancang & Bangunan", "4": "JK Lalu Lintas & Infrastruktur", "5": "JK Pembangunan & Pengindahan", "10": "Majlis Penuh", "21": "JK Pusat Setempat (OSC)"}
            candidates.append({
                "source_kind": "POL_OLD",
                "source_id": f"OLD_{rid}",
                "committee": comm_map.get(kodjk.strip(), "Jawatankuasa MBSP"),
                "doc_date": parse_oracle_date(tkh),
                "meeting_no": "",
                "reference_no": nfail.strip(),
                "raw_title": tajuk,
                "smb_path": str(smb_root / "upload" / rel) if rel else None,
                "orig_name": pathlib.Path(rel).name if rel else f"legacy_policy_{rid}.doc",
            })
    return candidates


def _worker(args: tuple[dict[str, Any], pathlib.Path]) -> dict[str, Any] | None:
    item, pdf_dir = args
    smb_str = item.get("smb_path")
    if not smb_str:
        return None
    p = pathlib.Path(smb_str)
    try:
        st = p.stat()
    except OSError:
        return None
    if st.st_size <= 0 or st.st_size > 30_000_000:
        return None
    if p.suffix.lower() in (".ppt", ".pptx", ".xls", ".xlsx"):
        return None

    try:
        data = p.read_bytes()
    except OSError:
        return None

    fmt, _ = detect_magic_format(data[:32], data)
    pages_text: list[str] = []

    try:
        if fmt == "pdf":
            doc = pymupdf.open(stream=data, filetype="pdf")
            try:
                for i in range(min(len(doc), 80)):
                    t = strip_esurat_stamp(doc[i].get_text("text") or "")
                    if t:
                        pages_text.append(t)
            finally:
                doc.close()
            if sum(len(x) for x in pages_text) < 160:
                ocr_pages = ocr_pdf_pages(data, max_pages=6)
                if sum(len(x) for x in ocr_pages) > sum(len(x) for x in pages_text):
                    pages_text = ocr_pages
        elif fmt == "docx":
            txt, _ = extract_docx_bytes(data)
            if txt:
                pages_text = [txt]
        elif fmt == "doc":
            with tempfile.NamedTemporaryFile(suffix=".doc", delete=False) as tf:
                tf.write(data)
                tmp_doc = pathlib.Path(tf.name)
            try:
                _, txt, _, _ = extract_doc_file(tmp_doc)
                if txt:
                    pages_text = [txt]
            finally:
                tmp_doc.unlink(missing_ok=True)
        elif fmt == "odt":
            txt, _ = extract_odt_bytes(data)
            if txt:
                pages_text = [txt]
    except Exception:
        return None

    full_text = "\n\n".join(pages_text).strip()
    if len(full_text) < 60:
        return None

    clean_title = clean_policy_title(item["raw_title"], item["source_kind"], item["meeting_no"])
    dept_id, app_types, category = map_department_and_types(clean_title, full_text)

    pdf_out = pdf_dir / f"{item['source_id']}.pdf"
    if fmt == "pdf":
        pdf_out.write_bytes(data)
    else:
        sub_line = f"{item['committee']} | Tarikh: {item['doc_date'] or '-'} | Rujukan: {item['reference_no'] or item['orig_name']}"
        render_text_to_pdf(clean_title, sub_line, full_text, pdf_out)

    pdf_bytes = pdf_out.read_bytes()
    pdf_sha = hashlib.sha256(pdf_bytes).hexdigest()

    return {
        "source_id": item["source_id"],
        "source_kind": item["source_kind"],
        "committee": item["committee"],
        "doc_date": item["doc_date"],
        "meeting_no": item["meeting_no"],
        "reference_no": item["reference_no"],
        "title": clean_title,
        "department_id": dept_id,
        "application_types": app_types,
        "category": category,
        "original_format": fmt,
        "original_name": pathlib.Path(item["orig_name"]).stem[:200] + ".pdf",
        "pdf_rel_path": str(pdf_out.relative_to(ROOT_DIR)).replace("\\", "/"),
        "pdf_size_bytes": len(pdf_bytes),
        "pdf_sha256": pdf_sha,
        "pages": pages_text,
    }


def deduplicate_policies(records: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """
    Deduplicate repeated MMK follow-up extracts ("Perkara 3.37 dari butir-butir Mesyuarat MMK...")
    keeping the latest confirmed version per normalized policy title.
    """
    by_norm_title: dict[str, dict[str, Any]] = {}
    for r in records:
        # Strip leading [MMK XX/YYYY] and item number "3.37 " when computing normalized subject key
        subj = re.sub(r"^\[MMK[^\]]+\]\s*", "", r["title"], flags=re.IGNORECASE)
        subj = re.sub(r"^\d+\.\d+\s+", "", subj)
        subj = re.sub(r"\(\s*Mesyuarat\s+MMK[^)]+\)", "", subj, flags=re.IGNORECASE)
        key = f"{r['department_id']}|" + re.sub(r"[^A-Z0-9]+", "", subj.upper())[:95]

        prev = by_norm_title.get(key)
        if prev is None or (r.get("doc_date") or "") >= (prev.get("doc_date") or ""):
            by_norm_title[key] = {**r, "canonical_key": key[:140]}

    out = list(by_norm_title.values())
    out.sort(key=lambda x: (x["department_id"], x.get("doc_date") or "", x["title"]))
    return out


def main() -> int:
    out_dir = ROOT_DIR / "output" / "policy-library"
    pdf_dir = out_dir / "pdfs"
    out_dir.mkdir(parents=True, exist_ok=True)
    pdf_dir.mkdir(parents=True, exist_ok=True)

    smb_root = pathlib.Path(r"\\10.10.1.115\wwwroot\E-Surat\storage\app")
    cands = load_candidates(out_dir, smb_root)
    # Pre-deduplicate repeated weekly MMK follow-up items before expensive OCR, keeping latest existing file per subject
    by_pre_key: dict[str, dict[str, Any]] = {}
    unique_cands: list[dict[str, Any]] = []
    for c in cands:
        if c["source_kind"] != "POL_DOK":
            unique_cands.append(c)
            continue
        if not c.get("smb_path") or not pathlib.Path(c["smb_path"]).exists():
            continue
        t = clean_policy_title(c["raw_title"], c["source_kind"], c["meeting_no"])
        subj = re.sub(r"^\[MMK[^\]]+\]\s*", "", t, flags=re.IGNORECASE)
        subj = re.sub(r"^\d+\.\d+\s+", "", subj)
        subj = re.sub(r"\(\s*Mesyuarat\s+MMK[^)]+\)", "", subj, flags=re.IGNORECASE)
        pkey = re.sub(r"[^A-Z0-9]+", "", subj.upper())[:90]
        prev = by_pre_key.get(pkey)
        if prev is None or (c.get("doc_date") or "") >= (prev.get("doc_date") or ""):
            by_pre_key[pkey] = c
    unique_cands.extend(by_pre_key.values())
    print(f"Loaded {len(cands)} candidates ({len(unique_cands)} unique readable items for extraction).", flush=True)

    extracted: list[dict[str, Any]] = []
    tasks = [(c, pdf_dir) for c in unique_cands]
    with ProcessPoolExecutor(max_workers=8) as pool:
        for res in pool.map(_worker, tasks, chunksize=8):
            if res is not None:
                extracted.append(res)

    deduped = deduplicate_policies(extracted)

    keep_pdfs = {pathlib.Path(d["pdf_rel_path"]).name for d in deduped}
    for f in pdf_dir.glob("*.pdf"):
        if f.name not in keep_pdfs:
            f.unlink(missing_ok=True)

    with open(out_dir / "phase5_policies.jsonl", "w", encoding="utf-8") as fh:
        for d in deduped:
            fh.write(json.dumps(d, ensure_ascii=False) + "\n")

    by_dept: dict[str, int] = {}
    by_cat: dict[str, int] = {}
    for d in deduped:
        by_dept[d["department_id"]] = by_dept.get(d["department_id"], 0) + 1
        by_cat[d["category"]] = by_cat.get(d["category"], 0) + 1

    summary = {
        "generated_at": datetime.now().isoformat(),
        "candidates_scanned": len(cands),
        "extracted_before_dedupe": len(extracted),
        "deduplicated_policies": len(deduped),
        "by_department": dict(sorted(by_dept.items())),
        "by_category": dict(sorted(by_cat.items())),
        "total_pdf_mb": round(sum(d["pdf_size_bytes"] for d in deduped) / (1024 * 1024), 2),
    }
    with open(out_dir / "phase5_summary.json", "w", encoding="utf-8") as fh:
        json.dump(summary, fh, indent=2, ensure_ascii=False)

    print("=== PHASE 5 POLICY LIBRARY SUMMARY ===")
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
