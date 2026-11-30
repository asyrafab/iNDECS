# Workshop Wave 3: department referrals (LSK-001, LSK-002) — design

Status: draft for owner approval, 2026-11-30.

## Intent

Landskap asked at the workshop (LSK-001) for a place in iNDECS to give its input on other
departments' applications, PKM for example, and (LSK-002) for iNDECS to notice applications that
need Landskap, such as a Pindaan Pelan Bangunan conditioned on road widening that affects trees
(felling or transplanting), and to alert. Today a department can only see its own records, and
the "ulasan teknikal" on a PKM are imported records of outside agencies, not live requests. So
referrals happen on paper or by phone and nothing in iNDECS shows that Landskap was asked or what
it said.

## Owner decisions (2026-11-30)

- A PKM goes to Landskap when the officer decides to send it, not automatically.
- Detection raises an alert on the record; the owning officer confirms with one click. iNDECS
  never sends a referral by itself.
- Landskap receives referrals in a department inbox; any Landskap officer takes one and replies.
- One referral feature for all four departments (any department may ask any other). Detection
  rules are set up for Landskap now.
- A referral is seen, emailed and taken only by receiving officers in the record's district, plus
  officers with no district (the same rule as their own records).
- A Bangunan record is also checked against the conditions of its related PKM.
- OSC staff may send referrals too, on behalf of the owning department.

## Goals

- An officer of the owning department sends an application to another department with a short
  note of what is needed and an optional reply-by date.
- The receiving department sees incoming referrals in a "Rujukan jabatan" inbox, with a
  read-only summary of the referred record (it still cannot open the full record of another
  department), takes one, and replies with a position and comments.
- The reply, who gave it and when appear on the original record. The owning officer is told
  when a reply arrives.
- Detection: iNDECS scans the application's own text for Landskap words and shows an alert on the
  record naming the words found, with a button to send the referral.

## Non-goals

- Referrals to outside agencies (JKR, JPS...) stay as the imported technical reviews.
- No automatic referral, no blocking of the owning department's workflow while a referral is
  open, no escalation emails, no rotation inside the receiving department.
- No document upload in the reply in this wave (comments text only).

## Anti-goals

- A referral must never give the receiving department the full record or its documents beyond
  the summary, or let it change the record.
- Detection must not nag: once an officer sends or dismisses the alert, it stays quiet for that
  application until the matched text changes.

## Approaches considered

1. **A core referral record with a receiving-department inbox (chosen).** New
   `core.department_referrals` table, one inbox page per department, reply on the referral.
   Works for every department and application type, and keeps the receiving department out of the
   owner's record.
2. **Officer tasks across departments.** Reuse `core.officer_tasks` and assign to a Landskap
   officer. Rejected: tasks are scoped to the owning department's records and need a named
   assignee, which contradicts the department inbox decision and would widen record access.
3. **Landskap-only fields on PKM and Bangunan.** Simplest for LSK-001 alone, but duplicates per
   application type and cannot serve the "any department" decision.

## Design

**Data.** `core.department_referrals`: application, from department, to department, reason
(required, up to 2,000 characters), reply-by date (optional), trigger (`manual` or
`detection` with the matched words), status (`menunggu`, `diambil`, `dijawab`, `ditarik balik`),
requested by/at, taken by/at, reply position, reply comments, replied by/at, row version. One open
(not replied, not withdrawn) referral per application and receiving department.
`core.referral_detection_dismissals`: application, department, fingerprint of the matched text,
dismissed by/at.

**Positions** for the reply: Tiada halangan, Disokong dengan syarat, Tidak disokong, Tidak
berkaitan. Comments required except for Tidak berkaitan.

**Permissions** (in `core.role_permissions`, seeded idempotently like Wave 2):
`core.referrals.send` for the department officer roles and their seniors, scoped to their
department, plus `osc_secretary` and `osc_steno` (who may send for any application they can see in
the OSC register); `core.referrals.respond` for the receiving department's officer roles. A user's
"own department" is `users.department_id` (JPBD, JBANG, JKEJ, JLAND). A department officer sends
only for records they can already open. A receiving officer sees, takes and answers a referral only
when it is addressed to their department and the record passes the same district rule as their own
records (`Application::scopeVisibleTo`: matching district, or the officer has none). System admin
has both permissions and sees every department's inbox with a department filter.

**Sending.** A "Rujuk kepada jabatan" panel on the record pages of all four departments (PKM;
Bangunan; Landskap; Kejuruteraan's native PKT/PKP view and LJUP view) and on the OSC register
summary: choose the department (not the owning one), write the reason, optional reply-by date.
Audited. The receiving officers who may see it (above) get an email (after commit, failures
reported, never blocking). Legacy Bangunan records outside `core.applications` cannot be referred.

**Inbox.** `/rujukan` lists incoming referrals for the user's department with filters (status,
from department, overdue) and a count badge in the menu, counting referrals to the user's own
department whatever workspace they are browsing. Opening one shows a read-only
summary: reference, type, title, applicant, site and lots, district, stage, the reason, who sent
it, and the matched words when it came from detection. "Ambil" marks the user as handling it;
"Jawab" records the position and comments. A reply cannot be edited afterwards; a correction is a
new referral.

**On the original record.** A "Rujukan jabatan" section lists each referral with its status and
reply. The sender may withdraw an open referral. Email to the sender when a reply is recorded.

**Detection (Landskap rules).** Case-insensitive whole-word match in free text written for the
application: title and description; PKM proposed land use, planning standards, technical
conditions (`technical_conditions`) and condition rows (`perancang.app_pkm_conditions`), and
facility names/notes (not facility type codes or add-on codes, which are fixed lists and would match
every record with open space); Bangunan technical notes, plus the conditions of the related PKM
(same base file reference or development case). Starting word list, kept in config so Landskap can extend
it: perlebaran jalan, pelebaran jalan, pokok, tebang, penebangan, ubah tanam, pindah tanam,
landskap, rizab hijau, kawasan lapang. When a match is found and no referral to Landskap is open,
and neither a reply nor a dismissal covers the same matched text (fingerprint), the record shows a red "Perlu rujukan Landskap" alert listing the words, with
"Rujuk kepada Landskap" (prefilled reason) and "Abaikan" (recorded with the officer's name). Detection
runs when the record page is shown; no background job. *(Builder's calls while building: the alert
shows only while the application is in progress, because about half of imported PKMs carry
standard KM conditions mentioning pokok or pelebaran jalan; the dashboard alert count is left
out, because counting would mean scanning every record on each dashboard load.)*

**Reports.** The OSC register and Excel export gain "Rujukan Landskap" status columns.

## Left to the builder

Exact screen layout within the design tokens, the menu placement, summary fields for each
department type, the email wording, and how the fingerprint is computed.

## Not decided here

Referral timers on the working calendar, escalation, attachments in replies, and auto-referral
rules for other departments.
