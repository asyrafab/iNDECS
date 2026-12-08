# Borang J — Plan 1: Follow-up core Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every conditional PKM decision gets one Borang J follow-up with condition items, responsible parties, a 115-day deadline, Perancang recommendation, hall decisions and a C1 hold — replacing the PRC-008 two-meeting follow-up.

**Architecture:** New `perancang.pkm_condition_*` tables and a `App\Services\Perancang\BorangJ` service group. Follow-ups start from the NADI decision receipt (or manually), are moved by an hourly command, and are shown in a new PKM section and the Perancang dashboard. PRC-008 stops proposing agenda items; its open rows are converted once.

**Tech Stack:** Laravel 12, PHP 8.4, Postgres (schema `perancang`), Blade, PHPUnit feature tests (`php artisan test`).

**Spec:** `docs/superpowers/specs/2026-12-08-borang-j-condition-followup-design.md`

**Scope of this plan:** spec sections 1, 2, 5, 6, 8, 9, 10 (PKM page + dashboard) and designer's calls 1, 2, 6, 8. Later plans: **Plan 2** feedback requests (internal inbox, agency directory, email link + code — sections 3, 4, calls 3, 5, 7); **Plan 3** the Borang J paper (section 7, sets `menunggu_keputusan`).

## Global Constraints

- Deadline: **115 calendar days** from the source meeting date, zone `Asia/Kuala_Lumpur`; one constant `FollowupDeadline::DAYS = 115`.
- iNDECS never withdraws or rejects by itself; only a recorded committee decision changes the application to rejected/withdrawn.
- One open follow-up per application (partial unique index).
- Every state change and officer action writes an `AuditLog` row; every application status change writes a stage history row (AGENTS.md).
- Officer actions require `canAccessApplication($application)` and `canPerformPkm('perancang.km.amendment')` (the existing PRC-008 permission).
- User-facing copy in Bahasa Melayu; UI follows AGENTS.md and `docs/DESIGN-DIRECTION.md` (tokens from `public/css/tokens.css`, no hard-coded colour/font/spacing).
- Item statuses: `belum`, `dipatuhi`, `tidak_berkaitan`. Follow-up states: `menunggu_maklumbalas`, `sedia_diperaku`, `disyorkan_tarik_balik`, `menunggu_keputusan`, `selesai`.
- Recommendations: `belum`, `lulus`, `tolak`, `tangguh`. Hall decisions: `lulus`, `tambah_masa`, `tangguh`, `tarik_balik`, `tolak`, `rujuk_spc`, `rujuk_jpn`.
- Feedback never changes an item's status; only the officer does (designer's call 2).

## Review Focus

1. **NADI receipt replayed or delivered twice** → still exactly one follow-up (idempotent on `decision_id`). Test in Task 3.
2. **Officer records a manual conditional decision while a NADI-started follow-up is open** → refused with a clear message, no second follow-up. Test in Task 3.
3. **Hall decides `tangguh` and the next OSC meeting passes with no new decision** → `disyorkan_tarik_balik` returns; before that meeting it does not. Test in Task 5.
4. **Officer tries to record the KM/C1 issue date while the follow-up is open (including `sedia_diperaku`)** → refused; allowed after a `lulus` decision. Test in Task 6.
5. **PRC-008 cutover run twice, or a PRC-008 agenda item already in a published agenda** → no duplicates; published item untouched. Test in Task 7.

---

### Task 1: Schema

**Files:**
- Create: `database/migrations/2026_12_08_000100_create_pkm_condition_followups.php`
- Test: `tests/Feature/Perancang/BorangJ/BorangJSchemaTest.php`

**Interfaces:**
- Produces tables:
  - `perancang.pkm_condition_followups`: `id` ulid pk; `application_id` fk `core.applications` restrict; `decision_id` ulid nullable **unique** (NADI decision); `source` string(10) (`nadi`|`manual`); `source_meeting_number` string(60) nullable; `source_meeting_on` date; `agenda_number` string(20) nullable; `decision_text` text; `deadline_on` date; `state` string(30); `paused_until_meeting_id` ulid nullable; `perancang_note` text nullable; `recommendation` string(10) default `belum`; `issue_type` string(10) nullable; `legacy_followup_id` ulid nullable unique; `recorded_by` fk users nullable; `closed_reason` string(30) nullable; `closed_by` fk users nullable; `closed_at` timestamptz nullable; timestampsTz. Check constraints on `state`, `source`, `recommendation`. Partial unique index on `application_id` where `state <> 'selesai'`.
  - `perancang.pkm_condition_items`: `id` bigint pk; `followup_id` fk cascade; `position` smallint; `label` string(30) nullable; `text` text; `status` string(20) default `belum` (check); `marked_by` fk users nullable; `marked_at` timestamptz nullable; timestampsTz; unique (`followup_id`,`position`).
  - `perancang.pkm_condition_item_parties`: `id` bigint pk; `item_id` fk cascade; `party_type` string(12) (`department`|`agency`|`pemaju`, check); `party_code` string(20); unique (`item_id`,`party_type`,`party_code`).
  - `perancang.pkm_condition_decisions`: `id` bigint pk; `followup_id` fk cascade; `decision` string(15) (check, values in Global Constraints); `decided_on` date; `meeting_number` string(60) nullable; `new_deadline_on` date nullable; `note` text nullable; `recorded_by` fk users; timestampsTz.

- [ ] **Step 1: Write the failing test** — `test_second_open_followup_for_same_application_is_rejected`: insert one follow-up with state `menunggu_maklumbalas`, assert a second insert for the same `application_id` throws `QueryException`; then set the first to `selesai` and assert a new insert succeeds. `test_item_status_check_rejects_unknown_value`: inserting an item with status `siap` throws `QueryException`.
- [ ] **Step 2: Run** `php artisan test --filter=BorangJSchemaTest` — expect FAIL (relation does not exist).
- [ ] **Step 3: Write the migration** with the tables above; `down()` drops in reverse order.
- [ ] **Step 4: Run** `php artisan test --filter=BorangJSchemaTest` — expect PASS.
- [ ] **Step 5: Commit** `feat(perancang): Borang J follow-up schema`

### Task 2: Deadline, party suggestion and state resolution

**Files:**
- Create: `app/Services/Perancang/BorangJ/FollowupDeadline.php`, `app/Services/Perancang/BorangJ/PartySuggester.php`, `app/Services/Perancang/BorangJ/FollowupState.php`
- Test: `tests/Unit/Perancang/BorangJ/FollowupDeadlineTest.php`, `tests/Unit/Perancang/BorangJ/PartySuggesterTest.php`, `tests/Feature/Perancang/BorangJ/FollowupStateTest.php`

**Interfaces:**
- Produces:
  - `FollowupDeadline::DAYS = 115`; `FollowupDeadline::from(string $meetingDate): string` (Y-m-d).
  - `PartySuggester::suggest(string $text): list<array{party_type: string, party_code: string}>` — matches each `OscPhase6AgencyClearancesService::AGENCIES` code and full name (case-insensitive, word-bounded), and MBSP departments by name from `core.departments` (e.g. "Jabatan Kejuruteraan", "Jabatan Landskap", "Jabatan Pelesenan"); "bayaran|sumbangan|caj" adds `pemaju/PEMAJU`. No duplicates, order of first appearance.
  - `FollowupState::resolve(object $followup, Collection $items, ?CarbonImmutable $today = null): string` — pure rule:
    1. `selesai` stays `selesai`; `menunggu_keputusan` stays (Plan 3 owns it).
    2. If every item is `dipatuhi`/`tidak_berkaitan` and there is at least one item → `sedia_diperaku`.
    3. Else if `deadline_on < today` and not paused → `disyorkan_tarik_balik`.
    4. Else `menunggu_maklumbalas`.
    "Paused" = `paused_until_meeting_id` set and that meeting's `scheduled_at` (Asia/Kuala_Lumpur date) ≥ today.
  - `FollowupState::refresh(string $followupId): string` — locks the row, resolves, writes state if changed with audit event `borang_j_state_changed` (before/after state).

- [ ] **Step 1: Write failing tests**
  - `FollowupDeadlineTest::test_adds_115_days`: `from('2026-09-17') === '2027-01-10'`.
  - `PartySuggesterTest::test_suggests_agencies_departments_and_developer`: text `"semua syarat dan ulasan daripada JKR, TNB, Jabatan Kejuruteraan dan Jabatan Perkhidmatan Perbandaran dipatuhi ... menjelaskan bayaran caj"` yields agency JKR, agency TNB, department for Kejuruteraan, department for Perkhidmatan Perbandaran, pemaju/PEMAJU; `test_does_not_match_inside_words`: `"PTDX"` yields nothing.
  - `FollowupStateTest`: `test_all_items_met_is_ready`, `test_overdue_unmet_is_recommended_for_withdrawal` (deadline yesterday), `test_paused_until_next_meeting_then_flag_returns` (pause meeting tomorrow → `menunggu_maklumbalas`; move test clock past meeting → `disyorkan_tarik_balik`), `test_no_items_is_waiting`.
- [ ] **Step 2: Run** `php artisan test --filter=BorangJ` — expect FAIL.
- [ ] **Step 3: Implement the three classes** with the signatures above. Department names come from `core.departments.name`; skip departments whose name is generic ("Jabatan Perancang Bandar" is the certifier and is never suggested).
- [ ] **Step 4: Run** `php artisan test --filter=BorangJ` — expect PASS.
- [ ] **Step 5: Commit** `feat(perancang): Borang J deadline, party suggestion and state rules`

### Task 3: Starting a follow-up (NADI and manual)

**Files:**
- Create: `app/Services/Perancang/BorangJ/FollowupService.php`
- Modify: `app/Services/Osc/NadiDecisionWriteBack.php` (after the receipt is saved, ~line 170)
- Test: `tests/Feature/Perancang/BorangJ/StartFollowupTest.php`

**Interfaces:**
- Consumes: `FollowupDeadline::from`, `PartySuggester::suggest`, `FollowupState::refresh`.
- Produces:
  - `FollowupService::OPEN_STATES` (all but `selesai`).
  - `FollowupService::current(Application $a): ?object` (latest follow-up).
  - `FollowupService::startFromReceipt(ApplicationDecisionReceipt $r): ?string` — only when `outcome === 'approved_with_conditions'` and the application type is PKM; idempotent on `decision_id` (returns existing id); source meeting date = `confirmed_at` in Asia/Kuala_Lumpur; `source_meeting_number = meeting_number`; `agenda_number` = the item position; `decision_text = conditions`; creates one item holding the full condition text with suggested parties; sets application `returned_for_amendment` / stage `committee_meeting` with history action `borang_j_started` (designer's call 1). Audit `borang_j_started`.
  - `FollowupService::startManual(User $actor, Application $a, array $input): string` — input `source_meeting_on` (required, ≤ today), `source_meeting_number` (nullable, max 60), `agenda_number` (nullable, max 20), `decision_text` (required, max 20000); allowed statuses = PRC-008 `RECORDABLE`; error bag `borangj`.
  - Both refuse when an open follow-up exists: message `Tindakan susulan Borang J bagi PKM ini masih terbuka.`

- [ ] **Step 1: Write failing tests** (setup copied from `PkmAmendmentFollowupTest::setUp`):
  - `test_conditional_nadi_receipt_starts_followup_with_deadline_and_suggested_parties` — create a receipt (outcome `approved_with_conditions`, confirmed_at `2026-09-17 10:00 +08`, conditions mentioning JKR) through the write-back path used in `NadiHallTest`; assert one follow-up, `deadline_on = 2027-01-10`, state `menunggu_maklumbalas`, one item with party agency/JKR, application status `returned_for_amendment`.
  - `test_replayed_receipt_does_not_duplicate` — call `startFromReceipt` twice; one row.
  - `test_unconditional_outcome_starts_nothing` — outcome `approved`; zero rows.
  - `test_manual_start_refused_while_nadi_followup_open` — asserts session error on `borangj` bag with the message above.
- [ ] **Step 2: Run** `php artisan test --filter=StartFollowupTest` — expect FAIL.
- [ ] **Step 3: Implement** `FollowupService` start methods; in `NadiDecisionWriteBack`, inside the same transaction right after a new receipt is saved, call `app(FollowupService::class)->startFromReceipt($receipt)`.
- [ ] **Step 4: Run** `php artisan test --filter="StartFollowupTest|NadiHallTest"` — expect PASS.
- [ ] **Step 5: Commit** `feat(perancang): start Borang J follow-ups from NADI decisions and manually`

### Task 4: Condition items, marking, note and recommendation

**Files:**
- Modify: `app/Services/Perancang/BorangJ/FollowupService.php`
- Create: `config/perancang_c1_issue_types.php` (the 18 issue types from the C1 reference sheet: code `I01`…`I18`, `label`, `guidance` = the sheet's SYOR text, blank guidance allowed)
- Test: `tests/Feature/Perancang/BorangJ/ConditionItemsTest.php`

**Interfaces:**
- Produces on `FollowupService`:
  - `replaceItems(User $actor, Application $a, array $items): void` — `items[] = {label?: string(30), text: string(5000), parties: list<{party_type, party_code}>}`; at least 1 item; `party_code` must be a known agency code, an existing `core.departments.id`, or `PEMAJU`; only while state ≠ `selesai`; positions renumbered from 1; existing item statuses kept when `text` is unchanged at the same position, else reset to `belum`. Audit `borang_j_items_replaced`.
  - `markItem(User $actor, Application $a, int $itemId, string $status): void` — sets status, `marked_by`, `marked_at`; refreshes state. Audit `borang_j_item_marked`.
  - `updateAssessment(User $actor, Application $a, array $input): void` — `perancang_note` (nullable, max 10000), `recommendation` (in list), `issue_type` (nullable, key of config). Audit `borang_j_assessed`.
  - `issueTypes(): array` reads the config.

- [ ] **Step 1: Write failing tests:** `test_marking_all_items_met_makes_followup_ready`; `test_unknown_party_code_is_rejected` (`XYZ` → error on `items.0.parties.0.party_code`); `test_editing_item_text_resets_its_status`; `test_items_locked_after_close`; `test_issue_type_must_exist`.
- [ ] **Step 2: Run** `php artisan test --filter=ConditionItemsTest` — expect FAIL.
- [ ] **Step 3: Implement** the methods and config.
- [ ] **Step 4: Run** `php artisan test --filter=ConditionItemsTest` — expect PASS.
- [ ] **Step 5: Commit** `feat(perancang): Borang J condition items and Perancang assessment`

### Task 5: Hall decisions, developer withdrawal and the hourly refresh

**Files:**
- Modify: `app/Services/Perancang/BorangJ/FollowupService.php`
- Create: `app/Console/Commands/RefreshBorangJFollowups.php` (signature `pkm:borang-j`)
- Modify: `routes/console.php` (replace the `pkm:amendment-followups` schedule with `pkm:borang-j` hourly, `withoutOverlapping`)
- Test: `tests/Feature/Perancang/BorangJ/HallDecisionTest.php`

**Interfaces:**
- Produces on `FollowupService`:
  - `recordDecision(User $actor, Application $a, array $input): void` — `decision` (in list), `decided_on` (≤ today), `meeting_number` (nullable), `new_deadline_on` (required iff `tambah_masa`, after `decided_on`), `note` (nullable). Effects:
    - `lulus` → close (`closed_reason = lulus`); application `approved` / `approval_issued`, history `borang_j_committee_approved`.
    - `tolak` → close; application `rejected` / `decision`, history `borang_j_committee_rejected`.
    - `tarik_balik` → close; application `withdrawn` / `decision`, history `borang_j_committee_withdrawn`.
    - `tambah_masa` → `deadline_on = new_deadline_on`, clear pause.
    - `tangguh`, `rujuk_spc`, `rujuk_jpn` → `paused_until_meeting_id` = first `core.osc_meetings` with `scheduled_at` after `decided_on` end of day (Asia/Kuala_Lumpur), any status except cancelled; null if none (then not paused).
    - Then `FollowupState::refresh`. Audit `borang_j_committee_decided`.
  - `recordDeveloperWithdrawal(User $actor, Application $a, array $input): void` — `letter_on` date, `letter_reference` (max 160); closes with `closed_reason = ditarik_pemaju`; application `withdrawn`. Audit.
  - `refreshAll(): int` — refresh every open follow-up; returns count.

- [ ] **Step 1: Write failing tests:** `test_lulus_closes_and_approves`; `test_tambah_masa_requires_new_deadline_and_moves_it`; `test_tangguh_pauses_flag_until_next_meeting` (Review Focus 3: overdue follow-up, decision `tangguh` on 2026-12-09, meeting on 2026-12-15 → state `menunggu_maklumbalas`; `Carbon::setTestNow('2026-12-16')`, run `pkm:borang-j` → `disyorkan_tarik_balik`); `test_tarik_balik_withdraws_application`; `test_developer_withdrawal_closes`.
- [ ] **Step 2: Run** `php artisan test --filter=HallDecisionTest` — expect FAIL.
- [ ] **Step 3: Implement** the methods, command and schedule change.
- [ ] **Step 4: Run** `php artisan test --filter=HallDecisionTest` — expect PASS.
- [ ] **Step 5: Commit** `feat(perancang): Borang J hall decisions and hourly state refresh`

### Task 6: C1 hold

**Files:**
- Modify: `app/Services/Perancang/KmValidityService.php` (`issue()`, inside the transaction before writing)
- Test: `tests/Feature/Perancang/BorangJ/C1HoldTest.php`

**Interfaces:**
- Consumes: `FollowupService::OPEN_STATES`.
- Behaviour: when an open follow-up exists, `issue()` fails on `km_issued_on` with `Borang C1 tidak boleh direkodkan selagi tindakan susulan Borang J belum diputuskan oleh Jawatankuasa OSC.`

- [ ] **Step 1: Write failing tests:** `test_issue_refused_while_followup_open` (also with state `sedia_diperaku`); `test_issue_allowed_after_lulus_decision`; existing `KmValidityTest` still passes.
- [ ] **Step 2: Run** `php artisan test --filter="C1HoldTest|KmValidityTest"` — expect the new tests FAIL.
- [ ] **Step 3: Implement** the guard.
- [ ] **Step 4: Run** `php artisan test --filter="C1HoldTest|KmValidityTest"` — expect PASS.
- [ ] **Step 5: Commit** `feat(perancang): hold Borang C1 while a Borang J follow-up is open`

### Task 7: Retire PRC-008 and convert its open follow-ups

**Files:**
- Create: `app/Services/Perancang/BorangJ/Prc008Cutover.php`, `app/Console/Commands/CutoverPrc008ToBorangJ.php` (signature `pkm:borang-j-cutover`), `database/migrations/2026_12_08_000200_allow_prc008_transferred_state.php`
- Modify: `app/Http/Controllers/Perancang/PkmAmendmentController.php` (`store` delegates to `FollowupService::startManual`, mapping `decided_on→source_meeting_on`, `meeting_number→source_meeting_number`, `amendments→decision_text`; `comply` and `decide` return 410), `routes/web.php:137-140` (keep `amendment.store`; remove `amendment.comply`/`amendment.decide`), delete `app/Console/Commands/AdvancePkmAmendmentFollowups.php`
- Modify: `tests/Feature/Perancang/PkmAmendmentFollowupTest.php` (delete tests for proposing rounds/comply/decide; keep one asserting `amendment.store` now creates a Borang J follow-up)
- Test: `tests/Feature/Perancang/BorangJ/Prc008CutoverTest.php`

**Interfaces:**
- Produces `Prc008Cutover::run(CarbonImmutable $today): array{converted: int, returned_items: int}`. For each PRC-008 follow-up in `PkmAmendmentFollowupService::OPEN` without a Borang J row having `legacy_followup_id = its id`:
  - create a Borang J follow-up: `source = manual`, `source_meeting_on = decided_on`, `source_meeting_number = meeting_number`, `decision_text = amendments`, one item with the amendments text and suggested parties, `legacy_followup_id` set, `deadline_on = max(decided_on + 115 days, date of the 2nd OSC meeting scheduled after today)` (fallback `today + 28 days` when fewer than two meetings exist), state via `FollowupState`; a PRC-008 `disyorkan_tolak` becomes `disyorkan_tarik_balik` regardless of deadline;
  - for each round agenda item whose meeting status is `draft` and item status is not `returned`: set item `status = returned`, `return_reason = 'Digantikan oleh Borang J'`, bump `row_version`, audit `osc_item_returned` with `source = borang_j_cutover`; items in `agenda_published` or later meetings are left;
  - close the PRC-008 row: state `dipindahkan`, `manual_reason = 'Dipindahkan ke Borang J'`, `closed_at = now()`, `closed_by = null`. Migration `2026_12_08_000200_allow_prc008_transferred_state.php` adds `dipindahkan` to `pkm_amendment_followups_state_check` (the open-row unique index already excludes it, since it lists only open states).

- [ ] **Step 1: Write failing tests:** `test_open_prc008_followup_is_converted_once` (run twice → one Borang J row, second run `converted = 0`); `test_unpublished_agenda_item_is_returned_published_one_untouched` (Review Focus 5); `test_recommended_rejection_becomes_recommended_withdrawal`; `test_converted_deadline_gets_grace_until_second_meeting`; `test_amendment_store_route_creates_borang_j_followup`.
- [ ] **Step 2: Run** `php artisan test --filter="Prc008CutoverTest|PkmAmendmentFollowupTest"` — expect FAIL.
- [ ] **Step 3: Implement** the migration, cutover service, command, controller/route changes; add `dipindahkan => 'Dipindahkan ke Borang J'` to `PkmAmendmentFollowupService::STATES`.
- [ ] **Step 4: Run** `php artisan test --filter="Prc008CutoverTest|PkmAmendmentFollowupTest"` — expect PASS.
- [ ] **Step 5: Commit** `feat(perancang): retire PRC-008 follow-up in favour of Borang J`

### Task 8: PKM page section, routes and dashboard

**Files:**
- Create: `app/Http/Controllers/Perancang/BorangJController.php`, `resources/views/perancang/borang-j/section.blade.php`
- Modify: `routes/web.php` (inside the `perancang.` group), `resources/views/pkm/show.blade.php:80` (replace `@include('perancang.amendment.section')` with `@include('perancang.borang-j.section')`), `app/Services/Perancang/PerancangDashboardService.php:49-57` (`amendments()` reads Borang J follow-ups, ordered `disyorkan_tarik_balik`, `sedia_diperaku`, then `deadline_on`), `resources/views/perancang/overview/dashboard-panels.blade.php:58` (link `#borang-j`, show state label and `deadline_on`), delete `resources/views/perancang/amendment/section.blade.php`
- Test: `tests/Feature/Perancang/BorangJ/BorangJPageTest.php`

**Interfaces:**
- Routes (all `whereUlid('application')`, POST, name prefix `perancang.borang-j.`): `/{application}/borang-j` → `start`; `/{application}/borang-j/syarat` → `items`; `/{application}/borang-j/syarat/{item}` → `mark` (`whereNumber('item')`); `/{application}/borang-j/penilaian` → `assess`; `/{application}/borang-j/keputusan` → `decide`; `/{application}/borang-j/tarik-balik-pemaju` → `withdraw`. Each authorises as `PkmAmendmentController::authorizeFor` and redirects back with fragment `borang-j`.
- `FollowupService::STATE_LABELS`: `menunggu_maklumbalas` "Menunggu maklum balas", `sedia_diperaku` "Sedia diperaku", `disyorkan_tarik_balik` "Disyorkan tarik balik", `menunggu_keputusan` "Menunggu keputusan JK OSC", `selesai` "Selesai".
- Section (`id="borang-j"`): source meeting and decision text; deadline with days left; items table (label, text, parties, status with mark buttons); Perancang note, recommendation, issue type with its guidance; decision history; forms for start (when none open), edit items (pre-filled with suggestions), assess, decide, developer withdrawal. Read-only for users without the permission.

- [ ] **Step 1: Write failing tests:** `test_section_shows_items_deadline_and_state`; `test_officer_without_permission_gets_403_on_actions`; `test_dashboard_lists_recommended_withdrawal_first`.
- [ ] **Step 2: Run** `php artisan test --filter=BorangJPageTest` — expect FAIL.
- [ ] **Step 3: Implement** controller, routes, view and dashboard changes.
- [ ] **Step 4: Run** `php artisan test --filter=BorangJPageTest` then the full suite `php artisan test` — expect PASS.
- [ ] **Step 5: Verify in the browser** with the `run` skill: open a seeded PKM, start a manual follow-up, mark items, record `tangguh`; screenshot the section.
- [ ] **Step 6: Commit** `feat(perancang): Borang J section on the PKM page and dashboard`
