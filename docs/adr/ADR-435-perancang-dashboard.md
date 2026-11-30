# ADR-435: Perancang dashboard by Kategori KM, OSC meetings and work in process

Date: 2026-11-30. Status: accepted for Bengkel URS item PRC-005 (Jabatan Perancang Bandar).
Design: `docs/superpowers/specs/2026-11-30-workshop-prc005-perancang-dashboard-design.md`.

`PerancangDashboardService` adds three panels to the Perancang dashboard, all within the
dashboard's existing scope (`visibleTo`, no technical duplicates):

- **Kategori KM:** counts per category of PKMs in process, approved, rejected, other and total.
- **OSC meetings** (`/perancang/mesyuarat-osc`): historical meetings are grouped from the PKM's
  recorded committee, meeting number and date (key `h-<md5>`); meetings in the iNDECS OSC module
  (key `m-<id>`) list agenda items of every department. A paper links to its record only when the
  user can already open it (`DepartmentReferralService::canOpen`); otherwise the summary line
  only. Meeting status counts come from each application's current status.
- **In process** (`/perancang/dalam-proses`): PKMs not approved, rejected, withdrawn or closed,
  with stage, PIC, target date and ADR-433 timer, and open ADR-434 referrals; filters by stage,
  category, PIC and overdue.

Imported meeting data is shown as recorded (committee name variants and date typos are not
corrected here).
