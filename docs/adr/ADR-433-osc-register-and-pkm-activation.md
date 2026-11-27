# ADR-433: OSC register and PKM activation after pre-consultation

Date: 2026-11-27. Status: accepted for Bengkel URS items OSC-001 (Unit OSC) and PRC-007
(Jabatan Perancang Bandar). Design: `docs/superpowers/specs/2026-11-27-workshop-wave2-osc-activation-design.md`.

**OSC register.** `/osc/permohonan` (`osc.applications.*`, permission `osc.applications.view`)
lists every application of all four departments, without technical duplicates, with filters
(department, type, stage, status, year, district, Pra-rundingan, overdue), search and an Excel
export (`ApplicationExportColumns` department `osc`). Its summary page is read-only and links to
the department record only when the user already has that access; the register never grants
department access. Routes sit outside `osc.access` so the register does not depend on meeting
access. "Daftar permohonan OSC" is a menu extra for holders of the permission only.

**Pra-rundingan.** `ApplicationStage::PreConsultation` (`pre_consultation`). Officer PKM
registration starts there; completeness review cannot start before activation. Holders of
`osc.applications.activate` press Aktifkan and give the file series. `PkmActivationService` in
one transaction: next serial in `MBSP/70/<series>/` under a per-series advisory lock (highest
numeric serial + 1; serials are shared across districts); dossier columns; Registration /
Submitted with stage history `osc_activated` and audit; PIC by district rotation; an officer
task for the PIC via `OfficerTaskService::createForAssignee`; `activated_at`, `activated_by`,
`timer_working_days`, `due_date`. The PIC email (`PkmAssignedToPic`) is sent after commit.
The printable docket (`osc.applications.docket`) is open to OSC viewers and users with access
to the record.

**District rotation.** `perancang.pic_rotation_members` (district, officer, order, active) and
`perancang.pic_rotation_state` (last officer per district, row-locked during activation). The
next active, eligible JPBD officer after the last one is chosen, wrapping to the first. A
district without eligible officers blocks activation with a message. Managed on
`perancang.settings.*` (permission `perancang.settings.manage`), audited.

**Timers.** `perancang.timer_settings` gives working days per Kategori KM and per add-on; the
longest applicable value is used with the public-holiday `WorkingCalendar`. Placeholder values
(60 / 30) are flagged unconfirmed until Perancang confirms them. Changing a setting does not move
dates of applications already activated.

Not decided here: pausing the clock while awaiting amendments, escalation, timers for other
departments, and Landskap referrals (LSK-001/002).
