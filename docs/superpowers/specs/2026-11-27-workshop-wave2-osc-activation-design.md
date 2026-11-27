# Workshop Wave 2 — OSC register and PKM activation (OSC-001, PRC-007)

Sources: Bengkel URS iNDECS items OSC-001 (Unit OSC, 27 Nov 2026) and PRC-007 (Jabatan
Perancang Bandar, 23 Nov 2026). Owner decisions 2026-11-27: OSC must be able to retrieve every
development application record; PKMs wait in Pra-rundingan until OSC activates them; OSC picks
the file series and iNDECS numbers it; PIC is assigned per district by rotation among one or
more officers; timer durations are configurable and filled in later.

## OSC-001 — Daftar permohonan OSC

- New permission `osc.applications.view` (Setiausaha OSC and Pentadbir Sistem by default).
- `/osc/permohonan`: every application across Perancang, Bangunan, Kejuruteraan and Landskap
  (technical duplicates hidden, as on department lists). Filters: department, type, stage,
  status, year, district, Pra-rundingan only, overdue; search by reference, file number, OSC
  reference and title. Excel export of the shared core columns (reference, file number,
  department, type, title, applicant, district/mukim, stage, status, PIC, received, activated,
  due).
- Each row opens a read-only OSC summary (core details, parties, site/lots, stage history,
  timer). A link to the department record appears only when the user already has that access;
  no department access is granted by this page.

## PRC-007 — Pra-rundingan, activation, PIC and timer

- New stage `pre_consultation` (Pra-rundingan). Officer PKM registration now starts here: no
  file number, PIC, timer or task yet. Completeness review cannot start before activation.
- OSC users with new permission `osc.applications.activate` see the Pra-rundingan queue in
  the register and press **Aktifkan** on one record, choosing the file series (e.g. `39-75`).
  In one transaction iNDECS:
  1. allocates the next serial in `MBSP/70/<series>/` (locked; highest existing numeric
     serial + 1) and fills `base_file_reference` and the dossier columns;
  2. moves the record to Registration / Submitted with stage history and audit;
  3. assigns the area PIC by district rotation (below), sets `assigned_to`, and creates an
     officer task "Semak permohonan baharu" in their Tugasan pegawai;
  4. starts the timer: `activated_at`, `due_date` = working days for the type/add-ons
     (longest applicable) using the existing public-holiday calendar;
  5. after commit, emails the PIC (existing SMTP), never inside the transaction.
- The **docket**: a printable cover page (file number, title, applicant, site/lots, district,
  PIC, activation and due dates) from the record and the OSC summary.
- **District rotation**: Perancang setting page (permission `perancang.settings.manage`,
  Penolong Pengarah / Pentadbir Sistem) lists, per district, one or more active officers in
  order. Each activation takes the next officer after the one last assigned in that district
  and wraps to the first after the last. Inactive or removed officers are skipped. A district
  with no officer blocks activation with a clear message.
- **Timer settings**: same page; working days per Kategori KM and per add-on, seeded with
  placeholder values flagged "belum disahkan". The record and register show days used, days
  left and overdue.

## Not in Wave 2 part 1

Pausing the clock while awaiting applicant amendments, escalation emails, Landskap referrals
(LSK-001/002), live OSC decisions, and timers for other departments' applications.
