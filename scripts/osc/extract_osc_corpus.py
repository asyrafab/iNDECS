#!/usr/bin/env python3
"""
Parallel corpus text & table extractor for all JKOSC Minit Mesyuarat (.pdf, .docx, .doc).
Reads output/osc-minutes/manifest.jsonl and writes output/osc-minutes/corpus.jsonl.
"""

from __future__ import annotations

import json
import os
import pathlib
import re
import struct
import subprocess
import sys
import tempfile
import zipfile
from concurrent.futures import ProcessPoolExecutor, as_completed
from typing import Any
from xml.etree import ElementTree as ET

import pymupdf

W_NS = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
TESSERACT_EXE = r"C:\Program Files\Tesseract-OCR\tesseract.exe"

TABLE_PAGE_RE = re.compile(
    r"(?:PEMAKLUMAN\s+KEPUTUSAN|PELAN\s+KEJURUTERAAN|PELAN\s+LAND?SKAP|"
    r"NO\.?\s*FAIL\s+JABATAN|NO\.?\s*RUJ\.?\s*FAIL\s+OSC|"
    r"\b50/(?:9|10|23)-|\b45/200-|\bKTUP\b|\bLJUP\b|"
    r"SENARAI\s+KELULUSAN\s+PELAN|KEPUTUSAN\s+PELAN)",
    re.IGNORECASE,
)


def clean_ws(text: str | None) -> str:
    if not text:
        return ""
    text = (
        text.replace("\xa0", " ")
        .replace("\u2013", "-")
        .replace("\u2014", "-")
        .replace("\u2018", "'")
        .replace("\u2019", "'")
        .replace("\u201c", '"')
        .replace("\u201d", '"')
        .replace("\r\n", "\n")
        .replace("\r", "\n")
    )
    return text


def extract_docx_file(path: pathlib.Path) -> tuple[str, list[dict[str, Any]], int]:
    lines: list[str] = []
    tables: list[dict[str, Any]] = []
    with zipfile.ZipFile(path, "r") as zf:
        if "word/document.xml" not in zf.namelist():
            return "", [], 0
        xml_bytes = zf.read("word/document.xml")

    root = ET.fromstring(xml_bytes)
    body = root.find(f"{W_NS}body")
    if body is None:
        return "", [], 0

    def para_text(p_elem: ET.Element) -> str:
        parts: list[str] = []
        for elem in p_elem.iter():
            if elem.tag == f"{W_NS}t" and elem.text:
                parts.append(elem.text)
            elif elem.tag == f"{W_NS}tab":
                parts.append("\t")
            elif elem.tag in (f"{W_NS}br", f"{W_NS}cr"):
                parts.append("\n")
        return clean_ws("".join(parts)).strip()

    t_idx = 0
    for child in body:
        if child.tag == f"{W_NS}p":
            t = para_text(child)
            if t:
                lines.append(t)
        elif child.tag == f"{W_NS}tbl":
            t_idx += 1
            tbl_rows: list[list[str]] = []
            for tr in child.findall(f"{W_NS}tr"):
                row_cells: list[str] = []
                for tc in tr.findall(f"{W_NS}tc"):
                    c_paras = [para_text(p) for p in tc.findall(f".//{W_NS}p")]
                    cell_str = " ".join(cp for cp in c_paras if cp).strip()
                    row_cells.append(cell_str)
                if any(c for c in row_cells):
                    tbl_rows.append(row_cells)
                    lines.append(" | ".join(row_cells))
            if tbl_rows:
                tables.append({"page": t_idx, "rows": tbl_rows})

    return "\n".join(lines), tables, max(1, t_idx)


def read_ole_streams(data: bytes) -> dict[str, bytes]:
    if data[:8] != b"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1":
        raise ValueError("Not OLE2")
    sec_shift, mini_shift = struct.unpack_from("<HH", data, 0x1E)
    sec_size, mini_size = 1 << sec_shift, 1 << mini_shift
    (
        num_fat,
        first_dir,
        _,
        mini_cutoff,
        first_minifat,
        num_minifat,
        first_difat,
        num_difat,
    ) = struct.unpack_from("<IIIIIiII", data, 0x2C)
    difat = list(struct.unpack_from("<109I", data, 0x4C))
    sec = first_difat
    for _ in range(num_difat):
        if sec >= 0xFFFFFFFE:
            break
        off = (sec + 1) * sec_size
        vals = struct.unpack_from(f"<{sec_size // 4}I", data, off)
        difat.extend(vals[:-1])
        sec = vals[-1]
    fat: list[int] = []
    for s in difat[:num_fat]:
        if s >= 0xFFFFFFFE:
            continue
        off = (s + 1) * sec_size
        fat.extend(struct.unpack_from(f"<{sec_size // 4}I", data, off))

    def read_chain(start: int, size: int | None = None) -> bytes:
        out = bytearray()
        cur = start
        seen: set[int] = set()
        while cur < 0xFFFFFFFE and cur not in seen:
            seen.add(cur)
            off = (cur + 1) * sec_size
            out.extend(data[off : off + sec_size])
            cur = fat[cur] if cur < len(fat) else 0xFFFFFFFE
        return bytes(out[:size]) if size is not None else bytes(out)

    dir_bytes = read_chain(first_dir)
    minifat: list[int] = []
    if num_minifat > 0 and first_minifat < 0xFFFFFFFE:
        mf_bytes = read_chain(first_minifat)
        minifat = list(struct.unpack_from(f"<{len(mf_bytes) // 4}I", mf_bytes))
    root_start, root_size = struct.unpack_from("<II", dir_bytes, 0x74)
    ministream = read_chain(root_start, root_size) if root_start < 0xFFFFFFFE else b""

    def read_minichain(start: int, size: int) -> bytes:
        out = bytearray()
        cur = start
        seen: set[int] = set()
        while cur < 0xFFFFFFFE and cur not in seen:
            seen.add(cur)
            off = cur * mini_size
            out.extend(ministream[off : off + mini_size])
            cur = minifat[cur] if cur < len(minifat) else 0xFFFFFFFE
        return bytes(out[:size])

    streams: dict[str, bytes] = {}
    for i in range(0, len(dir_bytes), 128):
        entry = dir_bytes[i : i + 128]
        if len(entry) < 128:
            break
        name_len, obj_type = struct.unpack_from("<HB", entry, 0x40)
        if obj_type == 0 or name_len < 2:
            continue
        name = entry[: name_len - 2].decode("utf-16le", errors="ignore")
        start, size = struct.unpack_from("<II", entry, 0x74)
        if obj_type == 2:
            streams[name] = read_minichain(start, size) if size < mini_cutoff else read_chain(start, size)
    return streams


def extract_doc_fallback_binary(data: bytes) -> str:
    chunks: list[str] = []
    for m in re.finditer(rb"[\x20-\x7e\r\n\t]{12,}", data):
        s = m.group(0).decode("cp1252", errors="ignore").strip()
        if any(
            bad in s
            for bad in (
                "Microsoft Word",
                "MSWordDoc",
                "Word.Document",
                "Normal.dot",
                "Times New Roman",
                "Root Entry",
                "CompObj",
                "SummaryInformation",
            )
        ):
            continue
        chunks.append(s)
    for m in re.finditer(rb"(?:[\x20-\x7e\r\n\t]\x00){12,}", data):
        s = m.group(0).decode("utf-16le", errors="ignore").strip()
        chunks.append(s)
    return clean_ws("\n".join(chunks))


def parse_doc_raw_to_text_and_tables(raw: str) -> tuple[str, list[dict[str, Any]]]:
    """Convert raw MS-DOC character stream (with \\r and \\x07 cell/row markers) into text and tables."""
    tables: list[dict[str, Any]] = []
    lines: list[str] = []
    cur_table: list[list[str]] = []
    t_idx = 0

    # In MS-DOC, table rows are sequences of cell1\x07cell2\x07...\x07\x07 (or \r\x07)
    # Let's split while keeping track of \x07 rows.
    segments = raw.split("\x07\x07")
    if len(segments) > 1:
        for seg_i, seg in enumerate(segments):
            if "\x07" in seg:
                # The part before the first cell of a table might have normal paragraphs separated by \r
                cells = seg.split("\x07")
                if not cur_table and "\r" in cells[0]:
                    pre_paras = cells[0].split("\r")
                    for p in pre_paras[:-1]:
                        cp = clean_ws(p).strip()
                        if cp:
                            lines.append(cp)
                    cells[0] = pre_paras[-1]
                cleaned_cells = [re.sub(r"\s+", " ", clean_ws(c)).strip() for c in cells]
                if any(cleaned_cells):
                    cur_table.append(cleaned_cells)
                    lines.append(" | ".join(cleaned_cells))
            else:
                if cur_table:
                    t_idx += 1
                    tables.append({"page": t_idx, "rows": cur_table})
                    cur_table = []
                for p in seg.split("\r"):
                    cp = clean_ws(p).strip()
                    if cp:
                        lines.append(cp)
        if cur_table:
            t_idx += 1
            tables.append({"page": t_idx, "rows": cur_table})
    else:
        for p in raw.replace("\x07", " | ").split("\r"):
            cp = clean_ws(p).strip()
            if cp:
                lines.append(cp)

    return "\n".join(lines), tables


def extract_doc_file(path: pathlib.Path) -> tuple[str, str, list[dict[str, Any]], int]:
    data = path.read_bytes()
    if data[:4] == b"PK\x03\x04":
        txt, tbls, pgs = extract_docx_file(path)
        return "ok_docx_in_doc", txt, tbls, pgs

    streams = read_ole_streams(data)
    if "EncryptedPackage" in streams:
        return "password_protected_doc", "", [], 0
    if "WordDocument" not in streams:
        return "invalid_doc", "", [], 0

    wd = streams["WordDocument"]
    flags = struct.unpack_from("<H", wd, 0x0A)[0]
    if flags & 0x0100:  # fEncrypted
        return "password_protected_doc", "", [], 0

    try:
        csw = struct.unpack_from("<H", wd, 32)[0]
        pos = 34 + 2 * csw
        cslw = struct.unpack_from("<H", wd, pos)[0]
        ccp_text = struct.unpack_from("<I", wd, pos + 2 + 12)[0]
        pos += 2 + 4 * cslw
        fc_clx, lcb_clx = struct.unpack_from("<II", wd, pos + 2 + 33 * 8)
        tbl_name = "1Table" if (flags & 0x0200) else "0Table"
        tbl = streams[tbl_name]
        clx = tbl[fc_clx : fc_clx + lcb_clx]
        p2 = 0
        while p2 < len(clx) and clx[p2] == 1:
            p2 += 3 + struct.unpack_from("<H", clx, p2 + 1)[0]
        if p2 >= len(clx) or clx[p2] != 2:
            raise ValueError("No Pcdt in Clx")
        lcb = struct.unpack_from("<I", clx, p2 + 1)[0]
        plc = clx[p2 + 5 : p2 + 5 + lcb]
        n = (lcb - 4) // 12
        cps = struct.unpack_from(f"<{n + 1}I", plc, 0)
        po = 4 * (n + 1)
        out: list[str] = []
        for i in range(n):
            if cps[i] >= ccp_text:
                break
            cnt = min(cps[i + 1], ccp_text) - cps[i]
            fc = struct.unpack_from("<I", plc, po + i * 8 + 2)[0]
            if fc & 0x40000000:
                bo = (fc & ~0x40000000) // 2
                out.append(wd[bo : bo + cnt].decode("cp1252", errors="replace"))
            else:
                bo = fc & 0x3FFFFFFF
                out.append(wd[bo : bo + cnt * 2].decode("utf-16le", errors="replace"))
        raw = "".join(out)
        txt, tables = parse_doc_raw_to_text_and_tables(raw)
        return "ok_doc", txt, tables, max(1, len(tables))
    except Exception:
        fallback = extract_doc_fallback_binary(data)
        if len(fallback) >= 100:
            return "ok_doc_fallback", fallback, [], 1
        return "failed_doc", "", [], 0


def ocr_pdf_page(page: Any) -> str:
    if not os.path.isfile(TESSERACT_EXE):
        return ""
    pix = page.get_pixmap(dpi=200)
    with tempfile.NamedTemporaryFile(suffix=".png", delete=False) as tf:
        tmp_png = tf.name
    try:
        pix.save(tmp_png)
        proc = subprocess.run(
            [TESSERACT_EXE, tmp_png, "stdout", "-l", "msa+eng", "--psm", "6"],
            capture_output=True,
            text=True,
            encoding="utf-8",
            errors="replace",
            timeout=60,
        )
        return clean_ws(proc.stdout)
    except Exception:
        return ""
    finally:
        try:
            os.remove(tmp_png)
        except OSError:
            pass


def extract_pdf_file(path: pathlib.Path, title: str) -> tuple[str, str, list[dict[str, Any]], int]:
    if path.stat().st_size == 0:
        return "zero_byte_file", "", [], 0

    try:
        doc = pymupdf.open(path)
    except Exception as exc:
        return f"pdf_open_error:{exc}", "", [], 0

    try:
        if doc.needs_pass:
            if not doc.authenticate(""):
                return "password_protected_pdf", "", [], 0
        num_pages = len(doc)
        if num_pages == 0:
            return "password_protected_pdf", "", [], 0

        page_texts: list[str] = []
        tables: list[dict[str, Any]] = []
        native_chars = 0

        for pno in range(num_pages):
            pg = doc[pno]
            t = clean_ws(pg.get_text("text") or "").strip()
            native_chars += len(t)
            page_texts.append(t)
            if t and TABLE_PAGE_RE.search(t):
                try:
                    found = pg.find_tables()
                    for tb in found.tables:
                        rows = [
                            [re.sub(r"\s+", " ", clean_ws(c)).strip() if c else "" for c in r]
                            for r in tb.extract()
                        ]
                        rows = [r for r in rows if any(r)]
                        if rows:
                            tables.append({"page": pno + 1, "rows": rows})
                except Exception:
                    pass

        if native_chars >= 100:
            full = "\n\n".join(
                f"<<<PAGE {i + 1}>>>\n{pt}" for i, pt in enumerate(page_texts) if pt
            )
            return "ok_pdf", full, tables, num_pages

        # Scanned PDF: only OCR if title indicates actual Minit Mesyuarat (skip mis-tagged plan scans)
        if "MINIT" not in title.upper() and "MESYUARAT" not in title.upper():
            return "skipped_non_minute_scan", "", [], num_pages

        ocr_pages: list[str] = []
        for pno in range(num_pages):
            ot = ocr_pdf_page(doc[pno]).strip()
            if ot:
                ocr_pages.append(f"<<<PAGE {pno + 1}>>>\n{ot}")
        if ocr_pages:
            return "ok_pdf_ocr", "\n\n".join(ocr_pages), [], num_pages
        return "empty_pdf", "", [], num_pages
    finally:
        doc.close()


def process_one(rec: dict[str, Any], repo_root: str) -> dict[str, Any]:
    local_rel = rec.get("local_path")
    out_base = {
        "source": rec["source"],
        "record_id": rec["record_id"],
        "attachment_id": rec.get("attachment_id"),
        "code": rec.get("code"),
        "record_date": rec.get("record_date"),
        "title": rec.get("title") or "",
        "local_path": local_rel,
    }
    if not local_rel:
        return {**out_base, "extract_status": "no_local_file", "pages": 0, "char_count": 0, "tables": [], "text": ""}

    p = pathlib.Path(repo_root) / local_rel
    if not p.is_file():
        return {**out_base, "extract_status": "missing_local_file", "pages": 0, "char_count": 0, "tables": [], "text": ""}

    ext = p.suffix.lower()
    try:
        if ext == ".pdf":
            st, txt, tbls, pgs = extract_pdf_file(p, out_base["title"])
        elif ext == ".docx":
            txt, tbls, pgs = extract_docx_file(p)
            st = "ok_docx" if txt else "empty_docx"
        elif ext == ".doc":
            st, txt, tbls, pgs = extract_doc_file(p)
        else:
            st, txt, tbls, pgs = f"unsupported_ext:{ext}", "", [], 0
    except Exception as exc:
        st, txt, tbls, pgs = f"exception:{type(exc).__name__}:{exc}", "", [], 0

    return {
        **out_base,
        "extract_status": st,
        "pages": pgs,
        "char_count": len(txt),
        "table_count": len(tbls),
        "tables": tbls,
        "text": txt,
    }


def main() -> int:
    repo_root = pathlib.Path(__file__).resolve().parents[2]
    osc_dir = repo_root / "output" / "osc-minutes"
    manifest_path = osc_dir / "manifest.jsonl"
    corpus_path = osc_dir / "corpus.jsonl"

    records = [json.loads(line) for line in manifest_path.read_text(encoding="utf-8").splitlines() if line.strip()]
    print(f"Loaded {len(records)} manifest records. Extracting with ProcessPoolExecutor...", flush=True)

    results_by_idx: dict[int, dict[str, Any]] = {}
    workers = min(16, os.cpu_count() or 8)
    with ProcessPoolExecutor(max_workers=workers) as pool:
        fut_map = {pool.submit(process_one, rec, str(repo_root)): idx for idx, rec in enumerate(records)}
        done = 0
        for fut in as_completed(fut_map):
            idx = fut_map[fut]
            res = fut.result()
            results_by_idx[idx] = res
            done += 1
            if done % 50 == 0 or done == len(records):
                print(f"  Processed {done}/{len(records)} (last: {res['extract_status']} {res['local_path']})", flush=True)

    status_counts: dict[str, int] = {}
    total_chars = 0
    total_tables = 0
    with corpus_path.open("w", encoding="utf-8") as out_f:
        for idx in range(len(records)):
            r = results_by_idx[idx]
            st = r["extract_status"]
            status_counts[st] = status_counts.get(st, 0) + 1
            total_chars += r["char_count"]
            total_tables += r.get("table_count", 0)
            out_f.write(json.dumps(r, ensure_ascii=False) + "\n")

    print("Extraction summary:", json.dumps(status_counts, indent=2), flush=True)
    print(f"Total extracted characters: {total_chars:,}; Total extracted decision tables: {total_tables:,}", flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
