# Bengkel URS iNDECS — comment site

Temporary, local-only site for the URS workshop (23–27 November 2026). The presenter
demos iNDECS and records each agreed comment here with pasted screenshots.
Design: `docs/superpowers/specs/2026-11-19-bengkel-urs-comment-site-design.md`.

## Run

From the repository root (or start `bengkel-urs` from `.claude/launch.json`):

```powershell
php -d post_max_size=128M -d memory_limit=512M -d upload_max_filesize=50M -d max_file_uploads=30 -S 127.0.0.1:8090 -t tools/bengkel-urs/public tools/bengkel-urs/public/index.php
```

Open http://127.0.0.1:8090. It opens on the department scheduled for today.

Additional session: **Unit OSC — Friday, 27 November 2026**. Select **OSC**
for its attendance, comments, summary and exports (`OSC-001` onwards). OSC is
the default on that Friday; existing Engineering sessions remain selectable.

## On the day

1. **Kehadiran:** register attendees (staff number, name, post, unit). The same staff
   number updates the existing row. You can also register someone from the entry page with **+ Daftar**.
2. **Rekod ulasan:** choose the category (Sah / Pembetulan / Keperluan baharu / Soalan / Dokumen rujukan), application type and who raised it, type the agreed
   wording, then press Ctrl+V to paste one or more screenshots (PNG/JPEG, up to 10 MB). Save with the
   button or Ctrl+Enter. Attach documents the department hands over (PDF, Word, Excel, PowerPoint, DWG, ZIP and similar,
   up to 50 MB each) under **Dokumen**. If a save fails, attached files are kept on the form. References run PRC-001, BGN-001, LSK-001, KEJ-001, OSC-001.
3. **Ringkasan:** print the day's list with the attendance and signature table for confirmation.
   **Muat turun** has one summary for the whole workshop (overview table by department and category, then each
   department on its own printed pages) and lists every department and day: a single HTML file with screenshots embedded (opens offline,
   print to PDF from the browser), or a ZIP with that summary, a CSV, screenshots and documents.
4. **Senarai:** filter, edit, set status (Baharu / Diterima / Ditolak / Selesai) and the
   settlement note when settling items later. Export CSV (opens in Excel) or ZIP with screenshots and documents.

## Data

On **Kehadiran** and **+ Daftar**, entering a staff number fills blank name,
post and unit fields from an exact existing workshop attendance record. The
selected department takes priority; conflicting records in other departments
require manual entry. Values remain editable and lookup never saves a participant.
Lookup first queries the MBSP staff details API (distinct from staff login),
which needs only the staff number plus server-side service authentication.
It fills name, post and department (in Unit / bahagian). Only these three fields
reach the browser; identity-card numbers, email and service details are discarded.
Local configuration is `data/staff-directory.json` (git-ignored), containing
`url`, `basic_username`, `basic_password`, `api_key`, `api_token` and optional
`ca_bundle`. Never commit credentials or disable TLS verification.

If the directory is unavailable or has no exact match, lookup retains the active
linked iNDECS staff-name and saved workshop-profile fallbacks. Manual entry stays
available. The MBSP login API is unchanged; no employee password is requested.

Everything is in `tools/bengkel-urs/data/` (SQLite, `shots/`, `docs/`; `pending/` holds files from unsaved forms for a day). It is git-ignored, so
**copy that folder to a backup at the end of each day**. Removing a screenshot or document from an item
leaves the file on disk.

## Tests

```powershell
php tools/bengkel-urs/tests/run.php
```
