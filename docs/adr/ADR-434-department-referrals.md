# ADR-434: Department referrals and the Landskap detection alert

Date: 2026-11-30. Status: accepted for Bengkel URS items LSK-001 and LSK-002 (Jabatan Landskap).
Design: `docs/superpowers/specs/2026-11-30-workshop-wave3-department-referrals-design.md`.

**Referrals.** `core.department_referrals` records one department asking another for its view on an
application (`DepartmentReferralService`). Officers of the owning department who can open the
record, OSC (`osc_secretary`, `osc_steno`) and system admin send (`core.referrals.send`); officers
of the receiving department answer (`core.referrals.respond`, scoped to `users.department_id`).
One open referral per application and receiving department (partial unique index). Statuses:
`menunggu`, `diambil`, `dijawab`, `ditarik_balik`. Positions: Tiada halangan, Disokong dengan
syarat, Tidak disokong, Tidak berkaitan (comments required except the last). A reply cannot be
edited; a correction is a new referral. Every step is audited; emails go after commit and never
block.

**Receiving side.** `/rujukan` (`referrals.*`) is the receiving department's inbox, with a menu
count of open referrals to the user's own department. Officers see, take and answer only referrals
whose record passes the same district rule as their own records (`Application::scopeVisibleTo`);
system admin sees all departments with a filter. The receiving department gets a read-only summary
only: never the full record, documents or any change to it.

**Landskap detection.** `ReferralDetector` matches the words in `config/referrals.php` as whole
words in the application's free text (title, description; PKM land use, planning standards,
technical conditions, condition rows, facility names and notes; Bangunan technical notes plus the
conditions of the related PKM by base file reference or development case). Fixed-list codes are
not scanned. The record shows "Perlu rujukan Landskap" to people who may send, only while the
application is in progress (not approved, rejected, withdrawn or closed), and stays quiet while a
referral to Landskap is open, or once a reply or a dismissal covers the same matched text
(fingerprint). iNDECS never sends a referral by itself.

**Not decided here:** reply timers on the working calendar, escalation, attachments in replies,
detection rules for other departments, and an alert count on department dashboards.
