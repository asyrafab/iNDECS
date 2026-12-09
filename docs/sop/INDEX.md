# SOP Jabatan — pulled from SPHub (e-QUALITY)

Source: sphub.mbsp.gov.my → e-QUALITY → Pusat Dokumen → SOP JABATAN. Pulled 2026-12-09.
Classification in SPHub: **Dalaman** (internal). The PDFs are excluded from git locally
(`.git/info/exclude`), so only this index, `_index.tsv` and `_folders.md` are visible to git.

- `_index.tsv` — one row per file: jabatan, SOP, title, no. rujukan, revisi, tarikh kuat kuasa, local path.
- `_folders.md` — every SOP folder per department with its file count in SPHub (including empty ones).

## Notes and analysis

Start with **[notes/SUMMARY.md](notes/SUMMARY.md)**: cross-department findings, official time limits, gaps against iNDECS,
suggested order of work and questions for each department. Per-SOP notes are in [`notes/`](notes/).

## Status

| Jabatan | Files in SPHub | Downloaded | Notes |
|---|---|---|---|
| Perancang Bandar | 19 | 19 | SOP 1 Kebenaran Merancang, SOP 2 Pecah Sempadan/Cantuman, SOP 3 Penamaan Taman & Jalan |
| Bangunan | 4 | 4 | Only attachments of SOP 1, 4, 7 exist; the other 15 SOP folders are empty |
| Kejuruteraan | 0 | 0 | 54 folders, all empty in SPHub |
| Landskap | 40 | 11 | SOP 1, 2, 4 (plan approval & PKM review). Operational SOPs (tree cutting, maintenance etc.) not pulled |
| Unit OSC | 9 | 9 | SOP 1 Pertimbangan Pelan-Pelan Pemajuan (Lampiran 7 "Digugurkan" is an empty folder) |
| Pesuruhjaya Bangunan | 25 | 0 | Strata/COB SOPs — listed in `_folders.md`, not pulled |

## Layout

```
docs/sop/
  perancang-bandar/SOP-1-kebenaran-merancang/      (8)
  perancang-bandar/SOP-2-pecah-sempadan/           (6, incl. an older v1.0 import of the main SOP)
  perancang-bandar/SOP-3-penamaan-taman-jalan/     (5)
  bangunan/SOP-1-permohonan-pelan-bangunan/        (2)
  bangunan/SOP-4-ccc/                              (1)
  bangunan/SOP-7-buku-panduan/                     (1)
  landskap/SOP-1-permohonan-pelan-landskap/        (6)
  landskap/SOP-2-pembatalan-pelan-landskap/        (2)
  landskap/SOP-4-ulasan-pkm-osc/                   (3)
  osc/SOP-1-pertimbangan-pelan/                    (9)
```
