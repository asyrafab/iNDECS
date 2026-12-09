# Borang J: conditional PKM follow-up with agency feedback — design

Status: draft for owner approval, 2026-12-08. Replaces the follow-up mechanism of
[PRC-008](2026-11-30-workshop-prc008-approval-with-amendments-design.md).

## Intent

When the OSC committee approves a PKM with conditions or plan amendments, the approved plan and
Borang C1 are held until the developer meets every condition, many of which belong to other
departments and outside agencies (JKR, TNB, JPS, PTD, PBAPP, LPNPP, Jabatan Kejuruteraan MBSP and
others). MBSP now tracks this with **Borang J**: a paper the OSC secretary presents at every OSC
meeting, one section per earlier decision meeting, listing each application, its conditions, each
certifying department's feedback, the Perancang recommendation and a 115-day deadline. The hall
decides each row; the decision is recorded in the minute paper.

Today officers fill Borang J by hand in a spreadsheet (sample: JKOSC 18, 19, 20/2026 reported at
meetings 22, 23, 24/2026), chasing each agency for its status. iNDECS should keep the record as the
work happens, collect agency feedback directly, and produce the paper.

## Owner decisions

- 2026-12-07: the earlier C1 status sheet (18 issue types and their standard recommendations) is
  officer reference, not data. Once live, iNDECS records everything; no backlog import.
- 2026-12-07: the final decision on each case is the committee's, recorded from the minute paper.
  iNDECS only recommends.
- 2026-12-08: Borang H is replaced by Borang J, which carries feedback from outside technical
  departments.
- 2026-12-08: outside agencies give feedback in iNDECS. Access is temporary, for one application,
  shows limited data, and lets them give feedback. Chosen method: an **email link plus a one-time
  code** sent to the agency's registered official address.
- 2026-12-08: Borang J **replaces** the PRC-008 two-meeting follow-up. There is one follow-up per
  PKM, not two.

## Goals

- Every conditional PKM decision has one follow-up record that lists its conditions, the
  department(s) each condition depends on, and each department's feedback.
- Outside agencies answer through a scoped link; internal MBSP departments answer in iNDECS with
  their normal staff sign-in.
- A 115-day deadline per follow-up; overdue and unmet follow-ups are flagged
  "Disyorkan tarik balik" for the committee.
- iNDECS drafts the Borang J paper for each OSC meeting; the secretary reviews and tables it.
- The committee's decision on each row is recorded and drives what happens next (C1 may be issued,
  more time, withdrawn/rejected, referred to SPC/JPN).

## Non-goals

- iNDECS never withdraws or rejects by itself.
- No permanent agency accounts (possible later, once usage is known).
- No import of historical cases or of the existing spreadsheets.
- No change to how the C1/KM issue date is recorded (PRC-003, `KmValidityService::issue`).
- Application types other than PKM (Bangunan etc.) are out of scope for now.
- Recording hall decisions directly in NADI during the meeting is out of scope; the officer
  records them from the minutes, as PRC-008 does.

## Anti-goals

- A shared code that anyone holding it can use, with no record of who answered.
- An agency seeing anything beyond the one application and the conditions that name it.
- Two clocks or two agenda appearances for the same PKM.
- Officers keeping the spreadsheet alongside iNDECS because the paper iNDECS prints is not the one
  the hall expects.

## Constraints

- Builds on: `core.osc_application_decision_receipts` (NADI decision with exact condition text,
  ADR-445), `perancang.pkm_amendment_followups` and `PkmAmendmentFollowupService` (PRC-008),
  `AgendaService::proposeStandalone` (standalone agenda papers), `OscPhase6AgencyClearancesService::AGENCIES`
  (canonical agency codes), `EmailOtpService` (6-digit email codes with rate limits, currently
  sandbox only), `DepartmentReferral` positions (tiada halangan / disokong bersyarat / tidak
  disokong / tidak berkaitan).
- UI follows AGENTS.md and `docs/DESIGN-DIRECTION.md`; no hard-coded colours, fonts or spacing.
- Postgres stays the engine (memory: stay on Postgres).
- External access is a new trust boundary and needs its own ADR before release.
- Outbound email depends on MBSP's mail relay being configured for the deployment.

## Approaches considered

1. **Evolve the PRC-008 follow-up into Borang J (chosen).** One follow-up per PKM; the two-meeting
   rounds become a 115-day deadline; the per-PKM agenda items become one Borang J paper per meeting;
   compliance becomes per-condition with per-department feedback. Keeps PRC-008's "recommend, never
   decide" rule and its decision recording.
2. Keep PRC-008 and add Borang J beside it. Rejected: two clocks and two hall appearances per PKM.
3. Borang J as a report only, officers typing feedback from letters. Rejected: the owner wants
   agencies to answer in iNDECS.

For agency sign-in:

1. **Email link plus one-time code to the agency's registered address (chosen).** Any officer at the
   agency can answer, but only through the agency's official mailbox; each answer records a name,
   position, email and time.
2. Coded temporary ID per application. Rejected: the code alone proves nothing about who answered
   and stays usable wherever it was forwarded.
3. Permanent agency accounts. Deferred: needs per-agency account administration.

## Design

### 1. Starting a follow-up

A follow-up starts when a NADI decision receipt for a PKM has outcome `approved_with_conditions`,
or when a Perancang officer records a conditional / "lulus dengan pindaan pelan" decision manually
(the PRC-008 entry point stays for decisions made outside NADI). It records the source meeting
(number and date), the agenda number, and the decision text.

**Deadline:** 115 calendar days from the source meeting date (Asia/Kuala_Lumpur). *Builder's note:
this is the designer's reading; the sample sheet's "tarikh akhir" values are inconsistent, so the
start date must be confirmed with OSC before release and kept in one constant.*

### 2. Conditions

The decision text is free text. The Perancang officer splits it into **condition items**, each with
its wording, an optional number (e.g. "5.1.28 a"), and the department(s) responsible: an internal
MBSP department, an outside agency (by `AGENCIES` code), or "Pemaju sahaja" (developer-only items
such as payments, checked by Perancang). iNDECS pre-suggests departments by matching agency names
and codes in the text; the officer confirms. Generic clauses ("semua syarat JKR, TNB … dipatuhi")
become one item per named department.

Each item has a status: `belum` (not yet met), `dipatuhi` (met), `tidak_berkaitan`.

### 3. Feedback requests

For each department on the follow-up, the officer sends a **feedback request**. One request per
department per follow-up; it covers all items naming that department.

- **Internal department:** creates a task in that department's iNDECS queue (reusing the referral
  inbox pattern); staff answer with normal sign-in.
- **Outside agency:** iNDECS emails the agency's registered address (see 4) a link.

**Agency answer flow:**
1. The link opens a page naming the application and asking for name and position.
2. A 6-digit code goes to the same registered address; the person enters it.
3. They see: application reference and title, developer, site/lots, the decision wording, the
   items that name their agency, and the current plan set. Nothing else (no other agencies'
   feedback, no internal notes, no other applications).
4. For each item: Sokong / Sokong bersyarat / Tidak sokong / Belum dapat diputuskan, a note, and
   optionally their letter (PDF) with its reference and date.
5. Submit. The request is closed; the session ends.

**Link rules:** the token is random, stored hashed, bound to one request; it expires on
submission, at the follow-up deadline, or when the officer cancels it. The code expires after 10
minutes, with the existing rate limits. The officer can resend (which cancels the old link) to ask
for an update; every submission is kept, newest shown. All steps are audited.

Agency letters that arrive through eSurat and are already matched by the Phase 6 agency clearance
import are shown beside the request, and the officer may record feedback from a letter on the
agency's behalf (marked "direkod oleh pegawai").

### 4. Agency directory

OSC maintains a list of agency contacts: agency code, office/district (e.g. JKR SPT), official
email address(es), active flag. Requests go to the contact for the application's district, falling
back to the agency's state office. Only addresses on this list ever receive links.

### 5. Perancang summary and recommendation

Per follow-up the Perancang officer keeps "Ulasan Jabatan Perancang" (free text, shown in the
paper) and the certifying department's
recommendation: Lulus / Tolak / Tangguh / Belum. Optionally the officer tags an issue type from the
C1 reference list (18 types) with its standard recommendation shown as guidance; this is a
designer's addition the owner may drop.

### 6. State and the deadline

States: `menunggu_maklumbalas` (waiting), `sedia_diperaku` (all items met or not applicable),
`disyorkan_tarik_balik` (deadline passed with items unmet), `menunggu_keputusan` (on a published
Borang J, awaiting the hall), `selesai` (closed). A daily job, and opening the PKM page, moves the
state. Closed by: committee decision, developer withdrawal letter, C1 issued, or application
rejected.

### 7. Borang J paper

For each OSC meeting, the secretary opens "Borang J" and iNDECS drafts it: every follow-up that is
open, or closed since the last tabled Borang J, grouped by source meeting (one section per meeting,
as in the sample's tabs), ordered by agenda number. Columns follow the sample: Bil, No. agenda,
No. permohonan / tajuk, Pemaju, Daerah, Keputusan JK OSC, Syarat selepas JK OSC, Maklumbalas
jabatan memperaku (per department, with letter reference/date), Syor jabatan memperaku, Tarikh
akhir. Overdue rows show "Disyorkan tarik balik". The sample's "Pematuhan syarat (J)" column is
dropped (owner decision 2026-12-08): it was empty in practice and the per-department feedback
already shows what is met.

The secretary may edit row text for the paper only (the record is unchanged), then **freezes** it:
iNDECS stores the snapshot, renders a PDF and tables it as one standalone agenda paper
(`standalone_type` "Borang J") through `AgendaService`, so endorsement and publication work as for
any paper. A frozen Borang J is never regenerated.

### 8. Hall decision

After the meeting, the officer records the committee's decision per row from the minute paper:
Lulus (C1 may be issued; follow-up closes), Tambah masa (new deadline date), Tangguh, Tarik balik /
Tolak (application status changes accordingly), Rujuk SPC / JPN (stays open with a note). Audited.

**Owner decision (2026-12-08): after Tangguh or Rujuk SPC / JPN, the "Disyorkan tarik balik" flag
pauses until the next Borang J.** The 115-day date itself is unchanged, but on the next draft the
row shows the hall's last decision (e.g. "Rujuk SPC — dibawa semula ke JK OSC 23/2026") instead of
the recommendation. If that next meeting passes without a new decision, the flag returns.
This replaces PRC-008's `DECISIONS`.

### 9. Moving off PRC-008

The PRC-008 per-PKM agenda proposals stop. Existing open PRC-008 follow-ups become Borang J
follow-ups with a deadline of 115 days from their decision meeting and one condition item holding
the old amendment text; their round history stays readable. Where the PRC-008 page and dashboard
show follow-ups, they show the Borang J state instead.

### 10. Where it shows

- PKM page: a Borang J section (conditions, departments, feedback, deadline, decisions).
- Perancang dashboard: follow-ups by state, deadlines within 14 days, unanswered requests.
- OSC: agency directory and the Borang J draft/freeze page per meeting.
- Agency: the scoped feedback page only.

## Designer's calls (owner to confirm while reading)

These settle questions from the builder check. Each is marked so the owner can overturn it.

1. **C1 is held.** While a follow-up is open, `KmValidityService::issue` refuses to record a KM/C1
   date, with a message pointing to Borang J. The hold lifts when the committee decides Lulus. A
   follow-up started from NADI sets the application to `returned_for_amendment` ("Pindaan
   Diperlukan") as PRC-008 does, so dashboards and `RECORDABLE` checks behave as today.
2. **Feedback never changes item status by itself.** Agency and internal answers are evidence; the
   Perancang officer marks each item `dipatuhi` / `belum` / `tidak_berkaitan`. A "Sokong
   bersyarat" counts as met only when the officer marks it so.
3. **Internal departments use the same per-item scale** as agencies, on a Borang J request shown in
   their inbox. They are not `core.department_referrals` rows; only the inbox presentation is
   reused.
4. **"Jabatan memperaku" means Jabatan Perancang** (the sample's feedback cell opens with "Ulasan
   Jabatan Perancang" and lists the other departments beneath it). So "Syor jabatan memperaku" is
   one Perancang recommendation per follow-up, and "Maklumbalas" holds Perancang's summary plus
   one line per department.
5. **Agencies see only documents the officer chooses.** When sending a request the officer ticks the
   current documents to share (default: the latest plan drawings). Identity, land title and
   payment documents can never be shared through the link.
6. **Borang J items are the committee's conditions** from the decision ("syarat selepas JK OSC"),
   separate from the Perakuan & Syarat conditions in `perancang.app_pkm_conditions`. No link
   between the two.
7. **Staging first.** The build targets staging. The one-time code for agency contacts is a new
   small service modelled on `EmailOtpService`'s rate limits but not tied to `User`; staff sign-in
   (ADR-447) is untouched. Production needs the external-access ADR and MBSP's mail relay.
8. **Switching off PRC-008.** At cutover: PRC-008 agenda items in meetings not yet published are
   withdrawn; items already published stay and are decided under the old flow, then the follow-up
   moves to Borang J. A `disyorkan_tolak` follow-up becomes `disyorkan_tarik_balik`. Converted
   follow-ups get a deadline of the later of decision + 115 days and the second OSC meeting after
   cutover, so nothing turns overdue on day one.

## Left to the builder

Table and column names, the token and code storage details within the stated rules, the PDF
layout matching the columns above, how the department suggestion matches text, the email wording
(Bahasa Melayu), and the dashboard presentation within the design system.
