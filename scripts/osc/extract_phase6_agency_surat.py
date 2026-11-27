#!/usr/bin/env python3
r"""
Phase 6 Targeted External Technical Agency Clearances Extractor (SYSSURAT.SURAT).

Reads:
  - output/agency-clearances/_raw_6_surat.tsv
  - output/agency-clearances/_indecs_apps_index.json

Filters strictly to genuine external technical agencies (JKR, JPS, JBPM, TNB, IWK,
PBAPP, PTG, PTD, JAS, PLANMalaysia, SKMM, LPNPP, PDC, MAINPP, JMG, LLM, CAAM, JKKP),
matches letters deterministically against authoritative iNDECS applications across
JPBD, JBANG, JKEJ, and JLAND (by MBSP/OSC file reference, Lot+Mukim+Year, or
Page-1 header reference), extracts technical stance & summary, and copies ONLY
verified matched PDFs into output/agency-clearances/pdfs/.
"""

from __future__ import annotations

import hashlib
import json
import pathlib
import re
import sys
from concurrent.futures import ProcessPoolExecutor
from datetime import datetime
from typing import Any

import pymupdf

pymupdf.TOOLS.mupdf_display_errors(False)

ROOT_DIR = pathlib.Path(__file__).resolve().parents[2]
if str(ROOT_DIR) not in sys.path:
    sys.path.insert(0, str(ROOT_DIR))

from scripts.osc.extract_phase5_policies import strip_esurat_stamp
from scripts.perancang.extract_pkm_briefs import clean_single_line

MAX_SYNCED_CLEARANCES = 1200
MAX_PDF_BYTES = 12_500_000
MAX_HEADER_SCAN_CANDIDATES = 600

INTERNAL_MBSP_SENDER_RE = re.compile(
    r"^(?:BANGUNAN|KEJURUTERAAN|PERANCANG\s+BANDAR|UNIT\s+OSC|LANDSKAP|KORPORAT.*|"
    r"KHIDMAT\s+PENGURUSAN|SETIAUSAHA\s+BANDARAYA|PELESENAN|PENILAIAN.*|UNDANG[\s\-]*UNDANG|"
    r"DIREKTORAT.*|PERBENDAHARAAN|DATUK\s+BANDAR|PESURUHJAYA\s+BANGUNAN|"
    r"MAJLIS\s+(?:BANDARAYA|PERBANDARAN)\s+SEBERANG\s+PERAI.*)$",
    re.IGNORECASE,
)

EXCLUDE_SURAT_RE = re.compile(
    r"(?:LESEN\s+PENDUDUKAN\s+SEMENTARA|\bLPS\b|KARNIVAL|JEMPUTAN\s+MESYUARAT|"
    r"SEBUT\s*HARGA|\bTENDER\b|ADUAN\s+AWAM|KURSUS|BENGKEL|TAKLIMAT|PERJAWATAN|"
    r"TUNTUTAN\s+BAYARAN|BIL\s+ELEKTRIK|BIL\s+AIR|\bSAMAN\b|MAHKAMAH|"
    r"PERMOHONAN\s+CUTI|PELANTIKAN)",
    re.IGNORECASE,
)

DEV_CONTROL_SUBJECT_RE = re.compile(
    r"(?:KEBENARAN\s+MERANCANG|PELAN\s+BANGUNAN|PELAN\s+SETARA|TAMBAHAN\s+DAN\s+PINDAAN|"
    r"PINDAAN\s+DAN\s+TAMBAHAN|JALAN\s+DAN\s+PARIT|JALAN\s+DAN\s+PERPARITAN|"
    r"PELAN\s+JALAN|KERJA\s+TANAH|KAWALAN\s+HAKISAN|PELAN\s+LAND?SKAP|"
    r"MENARA\s+TELEKOMUNIKASI|STRUKTUR\s+PEMANCAR|RUMAH\s+MAMPU\s+MILIK|MUTIARAKU|"
    r"SEKSYEN\s+124A|SEKSYEN\s+204D|SERAH\s+BALIK\s+DAN\s+BERIMILIK|\bA21\b|\bA20\b|"
    r"CADANGAN\s+MENDIRIKAN|CADANGAN\s+MEMBINA|CADANGAN\s+PEMAJUAN|CADANGAN\s+PEMBANGUNAN)",
    re.IGNORECASE,
)

MBSP_REF_EXTRACT_RE = re.compile(
    r"(?:MBSP|MPSP)\s*/\s*(?:15|40|45|50|70|71)\s*/\s*[A-Z0-9.\-]+(?:\s*/\s*[A-Z0-9.\-]+)?|"
    r"OSC\s*/\s*(?:PKM|BGN|PB|KEJ|KT|JP|LAN|PL|PTJ)\s*[0-9A-Z/\-.]+",
    re.IGNORECASE,
)

AGENCY_PATTERNS: list[tuple[str, str, re.Pattern[str]]] = [
    ("JKR", "Jabatan Kerja Raya (JKR)", re.compile(r"\bJKR\b|KERJA\s+RAYA|^PKR\.PP|\bPKR\.PP", re.I)),
    ("JPS", "Jabatan Pengairan dan Saliran (JPS)", re.compile(r"\bJPS\b|PENGAIRAN\s+DAN\s+SALIRAN", re.I)),
    ("JBPM", "Jabatan Bomba dan Penyelamat Malaysia (JBPM)", re.compile(r"\bBOMBA\b|\bJBPM\b|KESELAMATAN\s+KEBAKARAN", re.I)),
    ("TNB", "Tenaga Nasional Berhad (TNB)", re.compile(r"\bTNB\b|TENAGA\s+NASIONAL", re.I)),
    ("IWK", "Indah Water Konsortium (IWK)", re.compile(r"\bIWK\b|INDAH\s+WATER", re.I)),
    ("PBAPP", "Perbadanan Bekalan Air Pulau Pinang (PBAPP)", re.compile(r"\bPBAPP\b|PERBADANAN\s+BEKALAN\s+AIR", re.I)),
    ("PTG", "Pejabat Tanah dan Galian Pulau Pinang (PTG)", re.compile(r"PEJABAT\s+TANAH\s+DAN\s+GALIAN|\bPTG\.?PP\b|^PTG/", re.I)),
    ("PTD", "Pejabat Daerah dan Tanah (PDT)", re.compile(r"PEJABAT\s+DAERAH\s+DAN\s+TANAH|\bPDTSP[UTS]\b|\bPTSP[UTS]\b", re.I)),
    ("JAS", "Jabatan Alam Sekitar (JAS)", re.compile(r"JABATAN\s+ALAM\s+SEKITAR|\bJAS\.?PP\b|^JAS/", re.I)),
    ("PLANMALAYSIA", "PLANMalaysia Pulau Pinang", re.compile(r"PERANCANG\s+BANDAR\s+DAN\s+DESA|PLANMALAYSIA|\bJPBD\.?PP\b", re.I)),
    ("SKMM", "Suruhanjaya Komunikasi dan Multimedia Malaysia (SKMM)", re.compile(r"KOMUNIKASI\s+DAN\s+MULTIMEDIA|\bSKMM\b|\bMCMC\b", re.I)),
    ("LPNPP", "Lembaga Perumahan Negeri Pulau Pinang (LPNPP)", re.compile(r"LEMBAGA\s+PERUMAHAN|\bLPNPP\b", re.I)),
    ("PDC", "Perbadanan Pembangunan Pulau Pinang (PDC)", re.compile(r"PERBADANAN\s+PEMBANGUNAN\s+PULAU\s+PINANG|\bPPPP\.", re.I)),
    ("MAINPP", "Majlis Agama Islam Negeri Pulau Pinang (MAINPP)", re.compile(r"MAJLIS\s+AGAMA\s+ISLAM|\bMAINPP\b", re.I)),
    ("JMG", "Jabatan Mineral dan Geosains (JMG)", re.compile(r"MINERAL\s+DAN\s+GEOSAINS|\bJMG\b", re.I)),
    ("LLM", "Lembaga Lebuhraya Malaysia (LLM)", re.compile(r"LEBUHRAYA\s+MALAYSIA|\bLLM\b", re.I)),
    ("CAAM", "Pihak Berkuasa Penerbangan Awam Malaysia (CAAM)", re.compile(r"PENERBANGAN\s+AWAM|\bCAAM\b", re.I)),
    ("JKKP", "Jabatan Keselamatan dan Kesihatan Pekerjaan (JKKP)", re.compile(r"KESELAMATAN\s+DAN\s+KESIHATAN\s+PEKERJAAN|\bJKKP\b|\bDOSH\b", re.I)),
]


def classify_agency(pengirim: str, no_rujukan: str) -> tuple[str, str] | None:
    p_clean = clean_single_line(pengirim)
    if INTERNAL_MBSP_SENDER_RE.match(p_clean):
        return None
    probe = f"{p_clean} | {clean_single_line(no_rujukan)}"
    for code, label, rx in AGENCY_PATTERNS:
        if rx.search(probe):
            return code, label
    return None


def norm_ref(raw: str) -> str:
    s = raw.upper().strip()
    s = re.sub(r"^(?:BIL\.?\s*\([^)]*\)\s*DL?M\.?\s*|DL?M\.?\s*)", "", s)
    s = re.sub(r"\s+", "", s)
    s = s.replace("MPSP/", "MBSP/")
    return s.strip(".:;,-|()")


def stem_ref(norm: str) -> str:
    if not norm:
        return ""
    # Strip trailing -BGN / -PKM / -KEJ / -LAN / B.2 on MBSP/15, 40, 45, 50, 70
    m = re.match(r"^(MBSP/(?:15|40|45|50|70|71)/[A-Z0-9\-]+/[0-9]+)", norm)
    if m:
        return m.group(1)
    m2 = re.match(r"^(OSC/(?:PKM|BGN|PB|KEJ|KT|JP|LAN|PL|PTJ)[0-9]+/[0-9]{2,4})", norm)
    if m2:
        return m2.group(1)
    return norm


def infer_subject_target(subject: str) -> tuple[str | None, str | None]:
    """Return (preferred_dept, preferred_type) based on letter subject."""
    u = subject.upper()
    if re.search(r"JALAN\s+DAN\s+PARIT|JALAN\s+DAN\s+PERPARITAN|PELAN\s+JALAN|\bA21\b", u):
        return "JKEJ", "PKP"
    if re.search(r"KERJA\s+TANAH|KAWALAN\s+HAKISAN|\bA20\b", u) and "KEBENARAN MERANCANG" not in u:
        return "JKEJ", "PKT"
    if re.search(r"PELAN\s+LAND?SKAP|PENEBANGAN\s+POKOK", u):
        return "JLAND", "PL"
    if re.search(r"MENARA\s+TELEKOMUNIKASI|STRUKTUR\s+PEMANCAR", u) and "KEBENARAN MERANCANG" not in u:
        return "JBANG", "TEL"
    if re.search(r"PELAN\s+BANGUNAN|PELAN\s+SETARA|TAMBAHAN\s+LANTAI|BINAAN\s+TAMBAHAN|\-BGN\b", u) and "KEBENARAN MERANCANG" not in u:
        return "JBANG", "PB"
    if re.search(r"KEBENARAN\s+MERANCANG|MUTIARAKU|RUMAH\s+KOS\s+RENDAH|SEKSYEN\s+124A|SEKSYEN\s+204D", u):
        return "JPBD", "PKM"
    return None, None


def norm_mukim(raw: str | None) -> str:
    if not raw:
        return ""
    u = raw.upper()
    m = re.search(r"MUKIM\s*0*([0-9]{1,2})\b", u)
    if m:
        return f"M{m.group(1)}"
    if "BUTTERWORTH" in u:
        return "BW"
    if "BUKIT MERTAJAM" in u:
        return "BM"
    if "NIBONG TEBAL" in u:
        return "NT"
    if "PERAI" in u and "SEBERANG PERAI" not in u:
        return "PR"
    return ""


def norm_district(raw: str | None) -> str:
    if not raw:
        return ""
    u = raw.upper()
    if "UTARA" in u or "SPU" in u:
        return "SPU"
    if "TENGAH" in u or "SPT" in u:
        return "SPT"
    if "SELATAN" in u or "SPS" in u:
        return "SPS"
    return ""


def extract_lots_from_text(text: str) -> list[str]:
    u = text.upper()
    lots: list[str] = []
    for m in re.finditer(r"(?:\bLOT|\bPT|\bPLOT)\s*(?:BARU\s*|LAMA\s*)?0*([0-9]{1,6})\b", u):
        v = m.group(1)
        if v not in lots:
            lots.append(v)
    # Comma-separated lot lists right after LOT 12, 13, 14
    for m in re.finditer(r"\bLOT\s+([0-9]{1,6}(?:\s*[,&/]\s*[0-9]{1,6})+)", u):
        for sub in re.findall(r"\b0*([0-9]{1,6})\b", m.group(1)):
            if sub not in lots:
                lots.append(sub)
    return lots[:10]


def choose_best_app(
    app_ids: list[str],
    apps_by_id: dict[str, dict[str, Any]],
    pref_dept: str | None,
    pref_type: str | None,
    letter_year: int,
) -> str | None:
    if not app_ids:
        return None
    best_id = None
    best_score = -999
    for aid in app_ids:
        meta = apps_by_id.get(aid)
        if not meta:
            continue
        score = 0
        if pref_type and meta["type"] == pref_type:
            score += 40
        elif pref_dept and meta["dept"] == pref_dept:
            score += 25
        ay = meta.get("year") or 0
        if letter_year and ay:
            diff = abs(letter_year - ay)
            if diff <= 1:
                score += 15
            elif diff <= 3:
                score += 8
            elif diff > 6:
                score -= 10
        if score > best_score:
            best_score = score
            best_id = aid
    return best_id


def parse_stance_and_summary(text: str, fallback_subject: str) -> tuple[str, str]:
    u = text.upper()
    if re.search(r"TIDAK\s+DAPAT\s+DIPERTIMBANGKAN|TIDAK\s+MENYOKONG|TIDAK\s+DISOKONG|DITOLAK|MEMBANTAH", u):
        stance = "tidak_menyokong"
    elif re.search(r"TIADA\s+HALANGAN|DISOKONG\s+DENGAN|MENYOKONG|MELULUSKAN|DILULUSKAN", u):
        stance = "tiada_halangan"
    else:
        stance = "bersyarat"

    lines = [clean_single_line(ln) for ln in text.splitlines() if len(clean_single_line(ln)) >= 25]
    picked: list[str] = []
    for ln in lines:
        lu = ln.upper()
        if any(k in lu for k in ("TIADA HALANGAN", "DISOKONG", "TIDAK MENYOKONG", "SYARAT", "KEPERLUAN", "ULASAN", "PANDANGAN", "KELULUSAN")):
            if not lu.startswith(("RUJUKAN", "TARIKH", "KEPADA", "DARIPADA", "TUAN", "PUAN")):
                picked.append(ln)
                if len(" ".join(picked)) >= 280:
                    break
    summary = " ".join(picked)[:550] if picked else clean_single_line(fallback_subject)[:400]
    return stance, summary


def resolve_smb_candidates(smb_root_str: str, nama: str) -> list[str]:
    rel = nama.strip().lstrip("/\\")
    if not rel:
        return []
    root = pathlib.Path(smb_root_str)
    for prefix in ("files/", "files\\", "bukusurat/", "bukusurat\\"):
        if rel.lower().startswith(prefix):
            sub = prefix.rstrip("/\\")
            tail = rel[len(prefix):].lstrip("/\\")
            return [str(root / sub / tail)]
    return [str(root / sub / rel) for sub in ("files", "bukusurat", "upload")]


def first_existing_path(cands: list[str]) -> pathlib.Path | None:
    for c in cands:
        p = pathlib.Path(c)
        try:
            if p.is_file():
                return p
        except OSError:
            pass
    return None


def _header_scan_worker(item: tuple[str, list[str]]) -> tuple[str, str, str]:
    surat_key, smb_cands = item
    try:
        p = first_existing_path(smb_cands)
        if p is None:
            return (surat_key, "", "")
        st = p.stat()
        if st.st_size <= 0 or st.st_size > MAX_PDF_BYTES:
            return (surat_key, "", "")
        data = p.read_bytes()
        if not data.startswith(b"%PDF"):
            return (surat_key, "", "")
        doc = pymupdf.open(stream=data, filetype="pdf")
        try:
            chunks = [strip_esurat_stamp(doc[i].get_text("text") or "") for i in range(min(2, len(doc)))]
        finally:
            doc.close()
        return (surat_key, str(p), "\n".join(chunks))
    except Exception:
        return (surat_key, "", "")


def _copy_and_parse_worker(args: tuple[dict[str, Any], str]) -> dict[str, Any] | None:
    rec, pdf_dir_str = args
    try:
        p = pathlib.Path(rec["smb_path"]) if rec.get("smb_path") else first_existing_path(rec.get("smb_cands", []))
        if p is None:
            return None
        st = p.stat()
        if st.st_size <= 0 or st.st_size > MAX_PDF_BYTES:
            return None
        data = p.read_bytes()
        if not data.startswith(b"%PDF"):
            return None
        doc = pymupdf.open(stream=data, filetype="pdf")
        try:
            if len(doc) == 0:
                return None
            pages_txt = [strip_esurat_stamp(doc[i].get_text("text") or "") for i in range(min(3, len(doc)))]
        finally:
            doc.close()

        body_txt = "\n".join(x for x in pages_txt if x)
        stance, summary = parse_stance_and_summary(body_txt, rec["subject"])

        out_name = f"SURAT_{rec['surat_pk']}.pdf"
        out_path = pathlib.Path(pdf_dir_str) / out_name
        out_path.write_bytes(data)
        sha = hashlib.sha256(data).hexdigest()

        return {
            "surat_pk": rec["surat_pk"],
            "esurat_code": rec["esurat_code"],
            "application_id": rec["application_id"],
            "match_tier": rec["match_tier"],
            "matched_ref": rec.get("matched_ref", ""),
            "agency_code": rec["agency_code"],
            "agency_name": rec["agency_name"],
            "agency_sender_raw": rec["sender_raw"],
            "agency_ref_no": rec["agency_ref_no"],
            "letter_date": rec["letter_date"],
            "subject": rec["subject"],
            "stance": stance,
            "summary": summary,
            "local_pdf_rel": f"pdfs/{out_name}",
            "pdf_size_bytes": len(data),
            "pdf_sha256": sha,
        }
    except Exception:
        return None


def main() -> int:
    out_dir = ROOT_DIR / "output" / "agency-clearances"
    pdf_dir = out_dir / "pdfs"
    out_dir.mkdir(parents=True, exist_ok=True)
    pdf_dir.mkdir(parents=True, exist_ok=True)

    index_data = json.loads((out_dir / "_indecs_apps_index.json").read_text(encoding="utf-8"))
    apps_by_id: dict[str, dict[str, Any]] = {}
    by_exact_ref: dict[str, list[str]] = {}
    by_stem_ref: dict[str, list[str]] = {}
    by_case_id: dict[str, list[str]] = {}

    for a in index_data["apps"]:
        aid = a["id"]
        apps_by_id[aid] = a
        cid = a.get("case_id")
        if cid:
            by_case_id.setdefault(cid, []).append(aid)
        for r in a.get("refs", []):
            nr = norm_ref(r)
            if nr:
                if aid not in by_exact_ref.setdefault(nr, []):
                    by_exact_ref[nr].append(aid)
                sr = stem_ref(nr)
                if sr and aid not in by_stem_ref.setdefault(sr, []):
                    by_stem_ref[sr].append(aid)

    by_mukim_lot: dict[tuple[str, str], list[tuple[str, str]]] = {}
    for lk in index_data["lots"]:
        mk = norm_mukim(lk.get("m"))
        dk = norm_district(lk.get("d"))
        for lot_tok in extract_lots_from_text(f"LOT {lk.get('lot', '')}"):
            if mk and lot_tok:
                by_mukim_lot.setdefault((mk, lot_tok), []).append((lk["app_id"], dk))

    print(
        f"Indexed {len(apps_by_id)} iNDECS apps ({len(by_exact_ref)} exact refs, {len(by_mukim_lot)} mukim+lot keys).",
        flush=True,
    )

    smb_root = pathlib.Path(r"\\10.10.1.115\wwwroot\E-Surat\storage\app")
    raw_lines = (out_dir / "_raw_6_surat.tsv").read_text(encoding="utf-8-sig", errors="replace").splitlines()

    seen_surat_pk: set[str] = set()
    matched_candidates: list[dict[str, Any]] = []
    header_scan_pool: list[dict[str, Any]] = []
    agency_filtered_count = 0

    for ln in raw_lines:
        parts = ln.split("\t")
        if len(parts) < 10 or parts[0] != "SURAT6":
            continue
        _, spk, sfid, scode, tkh, ruj, pengirim, tajuk, lokasi, nama = parts[:10]
        if spk in seen_surat_pk:
            continue
        if not nama.lower().strip().endswith(".pdf"):
            continue

        ag = classify_agency(pengirim, ruj)
        if ag is None:
            continue
        if EXCLUDE_SURAT_RE.search(tajuk):
            continue

        agency_code, agency_name = ag
        agency_filtered_count += 1
        seen_surat_pk.add(spk)

        subj_clean = clean_single_line(tajuk)
        probe_text = f"{subj_clean} {lokasi} {ruj}"
        pref_dept, pref_type = infer_subject_target(subj_clean)
        lyear = int(tkh[:4]) if len(tkh) >= 4 and tkh[:4].isdigit() else 0

        # Tier 1: Direct MBSP / OSC reference in TAJUK or NO_RUJUKAN
        app_id = None
        matched_ref_str = ""
        match_tier = ""

        for m in MBSP_REF_EXTRACT_RE.finditer(probe_text):
            raw_tok = m.group(0)
            nr = norm_ref(raw_tok)
            sr = stem_ref(nr)
            cand_ids = list(by_exact_ref.get(nr, []))
            if not cand_ids and sr:
                cand_ids = list(by_stem_ref.get(sr, []))
            # Expand sibling case applications so e.g. MBSP/70/... or MBSP/15/... on a JKR Jalan & Parit letter routes to sibling PKP if present
            expanded_ids = list(cand_ids)
            for cid_app in cand_ids:
                case_id = apps_by_id.get(cid_app, {}).get("case_id")
                if case_id:
                    for sib in by_case_id.get(case_id, []):
                        if sib not in expanded_ids:
                            expanded_ids.append(sib)
            chosen = choose_best_app(expanded_ids, apps_by_id, pref_dept, pref_type, lyear)
            if chosen:
                app_id = chosen
                matched_ref_str = nr
                match_tier = "tier1_ref"
                break

        # Tier 2: Explicit Dev-Control Subject + Exact Mukim + Lot + Year proximity (±3 years)
        if app_id is None and DEV_CONTROL_SUBJECT_RE.search(subj_clean):
            mk = norm_mukim(f"{subj_clean} {lokasi}")
            dk = norm_district(f"{subj_clean} {lokasi} {pengirim}")
            lots = extract_lots_from_text(f"{subj_clean} {lokasi}")
            if mk and lots:
                lot_cand_ids: list[str] = []
                for lt in lots:
                    for cand_aid, cand_dk in by_mukim_lot.get((mk, lt), []):
                        if dk and cand_dk and dk != cand_dk:
                            continue
                        ay = apps_by_id[cand_aid].get("year") or 0
                        if lyear and ay and abs(lyear - ay) > 3:
                            continue
                        if cand_aid not in lot_cand_ids:
                            lot_cand_ids.append(cand_aid)
                chosen = choose_best_app(lot_cand_ids, apps_by_id, pref_dept, pref_type, lyear)
                if chosen:
                    app_id = chosen
                    matched_ref_str = f"{mk}:LOT_{lots[0]}"
                    match_tier = "tier2_lot_mukim"

        entry = {
            "surat_pk": spk,
            "esurat_code": scode.strip(),
            "agency_code": agency_code,
            "agency_name": agency_name,
            "sender_raw": clean_single_line(pengirim)[:200],
            "agency_ref_no": clean_single_line(ruj)[:200],
            "letter_date": tkh.strip()[:10] if tkh.strip() else "",
            "subject": subj_clean[:500],
            "nama": nama.strip(),
            "pref_dept": pref_dept,
            "pref_type": pref_type,
            "lyear": lyear,
        }

        smb_cands = resolve_smb_candidates(str(smb_root), nama)
        if not smb_cands:
            continue

        if app_id is not None:
            matched_candidates.append({
                **entry,
                "application_id": app_id,
                "matched_ref": matched_ref_str,
                "match_tier": match_tier,
                "smb_cands": smb_cands,
            })
        elif DEV_CONTROL_SUBJECT_RE.search(subj_clean) and len(header_scan_pool) < MAX_HEADER_SCAN_CANDIDATES:
            header_scan_pool.append({**entry, "smb_cands": smb_cands})

    print(
        f"Filtered {agency_filtered_count} external agency PDFs -> {len(matched_candidates)} matched via metadata; scanning {len(header_scan_pool)} PDF headers...",
        flush=True,
    )

    # Tier 3: Bounded Page-1 header scan for "Rujukan Tuan: MBSP/..."
    if header_scan_pool:
        scan_ByKey = {x["surat_pk"]: x for x in header_scan_pool}
        scan_tasks = [(x["surat_pk"], x["smb_cands"]) for x in header_scan_pool]
        with ProcessPoolExecutor(max_workers=8) as pool:
            for i in range(0, len(scan_tasks), 100):
                batch = scan_tasks[i : i + 100]
                for spk, resolved_p, hdr_txt in pool.map(_header_scan_worker, batch, chunksize=8):
                    if not hdr_txt:
                        continue
                    ent = scan_ByKey[spk]
                    for m in MBSP_REF_EXTRACT_RE.finditer(hdr_txt):
                        nr = norm_ref(m.group(0))
                        sr = stem_ref(nr)
                        cand_ids = list(by_exact_ref.get(nr, [])) or list(by_stem_ref.get(sr, []))
                        chosen = choose_best_app(cand_ids, apps_by_id, ent["pref_dept"], ent["pref_type"], ent["lyear"])
                        if chosen:
                            matched_candidates.append({
                                **ent,
                                "application_id": chosen,
                                "matched_ref": nr,
                                "match_tier": "tier3_pdf_header_ref",
                                "smb_path": resolved_p,
                            })
                            break

    # Deduplicate by (application_id, agency_code, agency_ref_no or letter_date)
    dedup_map: dict[tuple[str, str, str], dict[str, Any]] = {}
    for mc in matched_candidates:
        ref_key = re.sub(r"[^A-Z0-9]+", "", mc["agency_ref_no"].upper()) or mc["letter_date"]
        dkey = (mc["application_id"], mc["agency_code"], ref_key)
        if dkey not in dedup_map:
            dedup_map[dkey] = mc

    final_queue = list(dedup_map.values())[:MAX_SYNCED_CLEARANCES]
    print(f"Syncing and parsing {len(final_queue)} deduplicated external agency clearance PDFs...", flush=True)

    synced: list[dict[str, Any]] = []
    copy_tasks = [(mc, str(pdf_dir)) for mc in final_queue]
    with ProcessPoolExecutor(max_workers=8) as pool:
        for i in range(0, len(copy_tasks), 100):
            batch = copy_tasks[i : i + 100]
            for res in pool.map(_copy_and_parse_worker, batch, chunksize=8):
                if res is not None:
                    synced.append(res)

    keep_files = {pathlib.Path(r["local_pdf_rel"]).name for r in synced}
    for f in pdf_dir.glob("*.pdf"):
        if f.name not in keep_files:
            f.unlink(missing_ok=True)

    with open(out_dir / "phase6_clearances.jsonl", "w", encoding="utf-8") as fh:
        for r in synced:
            fh.write(json.dumps(r, ensure_ascii=False) + "\n")

    by_agency: dict[str, int] = {}
    by_dept: dict[str, int] = {}
    by_tier: dict[str, int] = {}
    by_stance: dict[str, int] = {}
    for r in synced:
        by_agency[r["agency_code"]] = by_agency.get(r["agency_code"], 0) + 1
        dept = apps_by_id[r["application_id"]]["dept"]
        by_dept[dept] = by_dept.get(dept, 0) + 1
        by_tier[r["match_tier"]] = by_tier.get(r["match_tier"], 0) + 1
        by_stance[r["stance"]] = by_stance.get(r["stance"], 0) + 1

    summary = {
        "generated_at": datetime.now().isoformat(),
        "raw_surat_rows_scanned": len(raw_lines),
        "external_agency_dev_pdfs": agency_filtered_count,
        "matched_clearances_synced": len(synced),
        "by_department": dict(sorted(by_dept.items())),
        "by_agency": dict(sorted(by_agency.items(), key=lambda kv: (-kv[1], kv[0]))),
        "by_match_tier": dict(sorted(by_tier.items())),
        "by_stance": dict(sorted(by_stance.items())),
        "total_pdf_mb": round(sum(r["pdf_size_bytes"] for r in synced) / (1024 * 1024), 2),
    }

    with open(out_dir / "phase6_summary.json", "w", encoding="utf-8") as fh:
        json.dump(summary, fh, indent=2, ensure_ascii=False)

    print("=== PHASE 6 EXTERNAL AGENCY CLEARANCES SUMMARY ===")
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
