# Guided start for a new application Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** "Permohonan baharu" starts with "Ya, saya ada semua dokumen" (drop everything, type optional, system suggests the type) or "Saya tidak pasti" (AMIRA's scripted questions with chips, typed answers via her AI, files at any point, tailored downloadable checklist).

**Architecture:**
- **Untyped drafts.** The draft's type becomes nullable. The local pre-check ranks an untyped draft's files against every published catalogue and stores per-type candidates. A suggester sums them, and confirming a type places files from the stored candidates.
- **The questions.** A config-driven script is rendered client-side in AMIRA's panel. A read-only endpoint returns the tailored checklist, and a print page serves downloads.
- **Typed answers.** These reuse the AMIRA chat, with the current step attached.

**Tech Stack:** Laravel 12, PHP 8.3, PostgreSQL, Blade, plain JS (`amira-intake.js`), node:test for JS, the AMIRA PHP backend.

**Spec:** `docs/superpowers/specs/2026-11-19-guided-start-design.md`

## Global Constraints

- Tokens only, Bahasa Melayu, Lucide icons, reduced motion respected.
- No AI reads document contents. Type suggestion and sorting are local (`DocumentSorter`).
- The PSP always confirms the type. Nothing is chosen automatically.
- Every intake step can be skipped ("Langkau"), and a drop target is always available.
- The chips, drop zone and downloads work without the AI. Only typed answers need it.
- An untyped draft has no checklist, no particulars form, no payment and no AIRS.
- Upload safety is unchanged: rules, sniff, background ClamAV, SHA-256, quota, ZIP.
- No new PDF dependency. The checklist is a print page saved with the browser's "Save as PDF".
- No commits (owner). The ADR is numbered ADR-414.

## Review Focus

1. **An untyped draft reaches code that assumes a type** (board, list, editor, payment, AMIRA context). It must render "Jenis belum ditentukan" and refuse payment, never a 500. Tests: `UntypedDraftTest::*_renders`, `payment_is_refused_for_untyped`.
2. **A type is confirmed while files are still being read** (pending). Pending files must place themselves when their check finishes, not be stranded in the tray. Test: `pending_file_places_itself_after_type_is_confirmed`.
3. **A forged type or particulars in the checklist and drop query strings** (an unknown type, a type without a catalogue, out-of-range storeys). Expect 404 or ignored values, never a 500. Tests: `ChecklistSheetTest::unknown_type_404`, `IntakeDropTest::forged_answers_are_ignored`.
4. **A skipped answer must never drop a conditional document.** Test: `ChecklistSheetTest::skipped_storeys_marks_structure_plan_maybe`.
5. **AMIRA's typed-answer proposal for a different step, or none at all.** The script must keep the chips and not advance. JS test: `typed_answer_without_proposal_keeps_step`.

---

### Task 1: Untyped drafts, type suggestion and confirmation

**Files:**
- Create:
  - `database/migrations/2026_11_19_000100_untyped_drafts.php`
  - `app/Services/Precheck/DraftTypeSuggester.php`
  - `app/Services/Precheck/DraftTypeService.php`
  - `resources/views/public/drafts/partials/type-pending.blade.php`
- Modify:
  - `app/Services/Precheck/DraftDropService.php` (`createDraft`)
  - `app/Http/Controllers/PortalDraftDocumentController.php` (`drop`, new `confirmType`)
  - `app/Jobs/PrecheckDraftDocument.php`
  - `routes/public.php`
  - `resources/views/public/partials/file-board.blade.php`
  - `resources/views/public/drafts/list.blade.php`
  - `resources/views/public/drafts/edit.blade.php`
  - `app/Services/PaidCheck/CheckPaymentService.php`
  - `app/Services/Amira/ContextBuilder.php`
- Test: `tests/Feature/Intake/UntypedDraftTest.php`, `tests/Feature/Intake/TypeSuggestionTest.php`

**Interfaces:**
- **Migration.**
  - `core.applicant_drafts.application_type_id` becomes nullable (the FK is kept).
  - `core.applicant_draft_documents.type_candidates` is added as jsonb, nullable.
  - Its shape is `{ "<TYPE>": {"code": string, "score": int, "runner": int, "name_score": int, "matched": list<string>} }`.
- **`DraftDropService::createDraft(User $owner, ?string $applicationTypeId, array $answers = []): ApplicantDraft`.**
  - `$answers` keys are `work_type`, `building_category`, `storeys`, `floor_area`, `site_conditions` and `lighting_types`. They are cleaned by `IntakeAnswers::clean()` (Task 4; until then, pass `[]`).
  - Answers are saved as confirmed values in the first revision snapshot.
- **`PortalDraftDocumentController::drop`.** `application_type_id` becomes `nullable`, with the same catalogue rule when present.
- **The job.** When the draft has no type, for each type in `DraftTypeSuggester::candidateTypes()`, rank with `DocumentSorter::rank` against `catalogueItems($type)`. Keep the best item, the runner-up score, the name score, and that item's keywords found in `$text`. Save to `type_candidates`. Do not auto-place.
- **`DraftTypeSuggester`.**
  - `candidateTypes(): list<string>`: portal types with a row in `core.document_catalogues`.
  - `suggest(ApplicantDraft $draft): ?array{type: string, name: string, score: int}`. Sum `type_candidates[T].score` over the draft's non-rejected documents, done or pending. Suggest the top type when its total is at least `config('kaunter.intake.suggest_min', 3)` and leads the next by at least `config('kaunter.intake.suggest_margin', 2)`. Otherwise return null.
- **`DraftTypeService::confirm(User $owner, ApplicantDraft $draft, string $type): void`.**
  - Owner only. The draft must be untyped and the type a candidate type; otherwise it throws `ValidationException` on `application_type_id`.
  - In a transaction it sets the type, increments the version and records a revision.
  - For each unsorted done document, it calls `DraftDocumentPlacer::autoPlace($doc, [ranked from candidates])`, building the ranked entry `['code', 'score', 'name_score']` plus a runner-up entry `['code' => '', 'score' => runner]`. After a successful place it sets `matched_keywords = candidates[type].matched`.
  - Pending documents are left alone: the job places them (see Review Focus 2).
- **Route.** `POST /portal/drafts/{draft}/type` → `portal.drafts.type.confirm`, throttle 20/min, body `application_type_id`. It redirects to the edit page `#dokumen` with the status "Jenis permohonan ditetapkan. Fail sedang disusun."
- **Job, Review Focus 2.** When a pending document belongs to a draft that became typed while it was being read, the job takes the normal typed path (rank and auto-place) instead of storing candidates. It decides by the draft's current type at the time of ranking.
- **Views.**
  - Null type → "Jenis belum ditentukan" in the board, list and badges.
  - The edit page shows `type-pending` instead of the particulars and checklist. It contains:
    - the suggestion ("Dokumen anda paling sepadan dengan <ID · nama>" with a "Ya, gunakan" form);
    - a select of the candidate types with "Tetapkan";
    - the list of uploaded files and their status.
- **Payment.** `CheckPaymentService` start throws `ValidationException` "Tetapkan jenis permohonan dahulu." when the type is null.
- **AMIRA context.** `ContextBuilder` gives `application_type` null and `particulars` null for an untyped draft.

- [ ] **Step 1: Write failing tests** in `UntypedDraftTest`:
  - `drop_without_type_creates_untyped_draft` (assertRedirect to edit, `application_type_id` null, files unsorted);
  - `home_board_renders`, `draft_list_renders`, `edit_page_renders` (see "Jenis belum ditentukan");
  - `payment_is_refused_for_untyped`;
  - `confirm_sets_type_records_revision_and_places_files`;
  - `confirm_by_other_user_is_404`;
  - `confirm_twice_is_refused`;
  - `pending_file_places_itself_after_type_is_confirmed`.

  And in `TypeSuggestionTest` (seed the TEL and PB catalogues with distinct keywords, files whose names match one):
  - `job_stores_candidates_per_type`;
  - `suggests_clear_leader`;
  - `no_suggestion_when_close`;
  - `rejected_files_are_ignored`.
- [ ] **Step 2: Run `php artisan test tests/Feature/Intake`.** Expected: FAIL (missing column, route and classes).
- [ ] **Step 3: Implement.** Migration, services, job branch, route, views, payment guard, context.
- [ ] **Step 4: Run `php artisan test tests/Feature/Intake tests/Feature/Precheck tests/Feature/Portal`.** Expected: PASS.

### Task 2: Checklist sheet (tailored and general) and download page

**Files:**
- Create:
  - `app/Services/Checklist/ChecklistSheet.php`
  - `app/Http/Controllers/PortalChecklistController.php`
  - `resources/views/public/checklist.blade.php`
- Modify:
  - `routes/public.php`
  - `resources/views/public/home.blade.php` (enable "Senarai semak" in the download dialog, always shown before library docs)
  - `resources/views/public/drafts/partials/checklist.blade.php` (link "Muat turun senarai semak")
  - `public/css/indecs.css` (print styles)
- Test: `tests/Feature/Intake/ChecklistSheetTest.php`

**Interfaces:**
- **`ChecklistSheet::for(string $type, ?array $answers): array{type: array{id,name}, catalogue: array{version:int, source:string, confirmed_at:?string}, items: list<array{code,name,guidance,is_required:bool,status:'applies'|'maybe'|'always',condition:string}>}`.**
  - `$answers === null` → general: every active item. Its `status` is `always` when unconditional, else `maybe`, with `condition = ChecklistRuleEvaluator::describe()`.
  - **With answers:** an unconditional item → `always`. A conditional item →
    - `applies` when `matches()` is true;
    - `maybe` when a key its conditions use is missing from the answers (null or empty);
    - left out when every key it uses is answered and `matches()` is false.
  - Throws `ModelNotFoundException` when the type is not a portal type or has no catalogue.
- **`ChecklistSheet::answersFromQuery(mixed $query): ?array`.** Reuses the `PublicPortalController::prefill` cleaning; move that logic to `IntakeAnswers::clean()` in `app/Services/Intake/IntakeAnswers.php` (also used in Task 4).
  - Clean keys: `work_type`, `building_category`, `storeys` (1–100), `floor_area`, `site_conditions` and `lighting_types` (keys of `config('airs.lighting_types')`).
  - Returns null when the query has no `a` flag. The page passes `a=1` when tailored.
- **Routes.**
  - `GET /portal/checklist/{type}` → `portal.checklist`. Its HTML view has a "Cetak / Simpan PDF" button (`onclick=print`) and the footer "Dijana oleh Kaunter Maya MBSP pada <tarikh> · Katalog versi N · <source>".
  - `GET /portal/intake/checklist/{type}` → `portal.intake.checklist`. Returns JSON, the same array plus `print_url`.
  - Both throttle 60/min.

- [ ] **Step 1: Write failing tests.**
  - `general_lists_all_with_conditions` (TEL demo catalogue: Pelan struktur `maybe` with "Wajib jika: 3 tingkat ke atas");
  - `tailored_three_storeys_applies`;
  - `tailored_two_storeys_leaves_it_out`;
  - `skipped_storeys_marks_structure_plan_maybe`;
  - `unknown_type_404` and `type_without_catalogue_404` (PKM);
  - `json_endpoint_returns_items_and_print_url`;
  - `home_download_dialog_links_checklist`;
  - `draft_page_links_tailored_checklist`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** Also switch `PublicPortalController::prefill` to `IntakeAnswers::clean`, keeping its existing tests green.
- [ ] **Step 4: Run `php artisan test tests/Feature/Intake tests/Feature/Amira tests/Feature/Portal`.** Expected: PASS.

### Task 3: Start dialog with two choices; create page with optional type

**Files:**
- Modify:
  - `resources/views/public/home.blade.php` (`#portal-new`)
  - `resources/views/public/drafts/partials/drop-zone.blade.php`
  - `public/css/indecs.css`
- Test: `tests/Feature/Intake/StartDialogTest.php`

**Interfaces:**
- `#portal-new` starts with two choice cards:
  - `a.portal-start-choice[href=route('portal.drafts.create', ['mula' => 'dokumen'])]` "Ya, saya ada semua dokumen". Description: "Seret semua fail anda. Sistem akan membaca dan menyusunnya."
  - `button.portal-start-choice[data-amira-intake-start]` "Saya tidak pasti". Description: "AMIRA akan membantu menentukan permohonan anda."
- Below them, `<details>` "Saya tahu jenis permohonan" contains today's type list unchanged.
- On the drop zone, the type `select` is no longer `required`. Its label is "Jenis permohonan (jika tahu)", with the hint "Jika tidak dipilih, sistem akan mencadangkan jenis daripada dokumen anda."

- [ ] **Step 1: Write failing tests.**
  - `dialog_offers_two_choices_and_type_list`;
  - `drop_zone_type_is_optional`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run `php artisan test tests/Feature/Intake tests/Feature/Portal`.** Expected: PASS.

### Task 4: AMIRA guided questions (script, engine, panel, drop with answers)

**Files:**
- Create:
  - `app/Services/Intake/IntakeAnswers.php` (from Task 2)
  - `app/Services/Intake/IntakeScript.php`
  - `public/js/amira-intake.js`
  - `resources/views/partials/amira-intake.blade.php`
  - `tests/Js/amira-intake.test.cjs`
- Modify:
  - `config/kaunter.php` (`intake`)
  - `resources/views/components/portal-counter.blade.php` (include intake data)
  - `resources/views/layouts/portal.blade.php` (script)
  - `app/Http/Controllers/PortalDraftDocumentController.php` (`drop` accepts `answers[...]`)
  - `public/css/indecs.css`
- Test: `tests/Feature/Intake/IntakeDropTest.php`, `tests/Feature/Intake/IntakeScriptTest.php`

**Interfaces:**
- **`config('kaunter.intake.steps')`.** An ordered list of
  `{key, question, source, multiple: bool, skippable: true, when?: {branch: 'building'|'lighting'|'other'}}`.
  - `branch`: "Apa yang anda rancang?" with options `building` "Kerja bangunan (baharu, tambahan, ubah suai…)", `lighting` "Lampu jalan (LJUP)" and `other` "Lain-lain permohonan".
  - Then `work_type`, `building_category`, `storeys`, `floor_area`, `site_conditions` (all `when building`), `lighting_types` (`when lighting`) and `application_type` (always).
- **The source of each step's options:**
  - `work_type`, `building_category` and `site_conditions` use their `kaunter.*` lists;
  - `lighting_types` uses `airs.lighting_types`;
  - `storeys` uses chips 1–5 plus `input:number` (1–100);
  - `floor_area` uses `input:number`;
  - `application_type` uses the catalogue types for the branch: building = `BangunanApplication::TYPES` ∩ catalogue; lighting = LJUP; other = the rest.
- `kaunter.intake.suggest_min = 3`, `suggest_margin = 2`.
- **`IntakeScript::forView(): array`.** Steps with resolved `options: list<{value,label}>`, plus the URLs `checklist` (template with `{type}`), `print`, `create`, `drop`.
- **`amira-intake.js`.** It exposes `window.AmiraIntake` for tests, with the pure functions:
  - `nextStep(script, answers, skipped) -> step|null` honours `when` and skips answered or skipped steps;
  - `prefillQuery(answers) -> string`;
  - `applyProposal(step, proposal) -> answers|null` returns null when the proposal has nothing for this step.
- **The UI in AMIRA's panel.**
  - **Starting:** `[data-amira-intake-start]` starts it; so does `?mula=amira` on home.
  - **Each step:** AMIRA's bubble shows the question, then a chip row and "Langkau". There is a "Mula semula" link, and clicked answers show as PSP bubbles.
  - **State:** `sessionStorage` `indecs.amira.intake`.
  - **The end:** a card showing the checklist from `portal.intake.checklist`, with items grouped "Wajib / Mungkin diperlukan / Pilihan", and the buttons "Muat turun senarai semak" (print URL with answers), "Mulakan draf" (create with `prefill[...]` and `type`) and "Saya ada dokumen ini — hantar sekarang" (`create?type=…&mula=dokumen`).
  - **Files:** a drop target in the panel posts to `portal.drafts.drop` with `application_type_id` (if answered) and `answers[...]`.
- **`drop` and `answers`.** `drop` accepts `answers` (array) → `IntakeAnswers::clean`, which is passed to `createDraft` (Task 1 signature). An LJUP draft with no lighting types stays valid as a draft, as today's drop behaves.
- **The draft page.** For a typed draft, the panel offers "Lengkapkan butiran dengan AMIRA", which runs only the steps whose draft fields are empty (the draft values come from `data-intake-draft` JSON). Answers fill the form fields, as "Guna butiran ini" does.

- [ ] **Step 1: Write failing tests.**
  - PHP:
    - `IntakeScriptTest::building_branch_resolves_options`;
    - `IntakeScriptTest::type_step_lists_only_catalogue_types_per_branch`;
    - `IntakeDropTest::answers_become_confirmed_details`;
    - `IntakeDropTest::forged_answers_are_ignored`;
    - `IntakeDropTest::prefiller_does_not_overwrite_answers`.
  - JS:
    - `next_step_follows_branch`;
    - `skipped_steps_are_not_asked_again`;
    - `prefill_query_encodes_answers`;
    - `typed_answer_without_proposal_keeps_step`;
    - `proposal_for_step_is_applied`.
- [ ] **Step 2: Run `php artisan test tests/Feature/Intake` and `node --test tests/Js/amira-intake.test.cjs`.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run both commands.** Expected: PASS.

### Task 5: Typed answers through AMIRA with the current step

**Files:**
- Modify:
  - `app/Http/Controllers/AmiraChatController.php` (`ask` accepts `intake_step`)
  - `app/Services/Amira/ConversationService.php` (stores the step on the PSP message)
  - `app/Services/Amira/ContextBuilder.php` (`context.intake_step`)
  - a migration (`core.amira_messages.intake_step` jsonb nullable)
  - AMIRA backend: `src/Conversation.php` (validate and render), `resources/amira-persona.ms-MY.txt`, `tests/run.php`
  - `public/js/amira-intake.js` (send the step with typed text and read the proposal)
- Test: `tests/Feature/Intake/TypedAnswerTest.php`, AMIRA `tests/run.php`

**Interfaces:**
- **`intake_step`.** Shape: `{key: string ≤40, question: string ≤255, options: list<{value ≤40, label ≤255}> ≤60}` or null.
- **iNDECS.** It is validated in the controller and dropped unless `key` is in the intake script's keys.
- **AMIRA backend.**
  - `context.intake_step` (nullable) is added to the keys.
  - The prompt renders: "PSP sedang menjawab soalan: <question>. Pilihan kod: value=label; …. Isi 'proposal' untuk soalan ini jika jawapan PSP sepadan."
  - Proposal sanitising is unchanged: values outside the options are dropped.
- **JS.** A typed message during the questions → `ask` with `intake_step`. When AMIRA's reply arrives with a proposal, `applyProposal` produces the answers shown in "Saya faham: … — betul?" with "Ya" and "Tidak". With no proposal, or `null` from `applyProposal`, the step stays and AMIRA's line "Pilih daripada jawapan di atas" is shown locally.

- [ ] **Step 1: Write failing tests.**
  - iNDECS:
    - `ask_with_intake_step_sends_it_to_amira` (Http fake asserts `context.intake_step.key`);
    - `unknown_step_key_is_dropped`.
  - AMIRA:
    - the prompt contains "PSP sedang menjawab soalan";
    - an invalid `intake_step` gives 422.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run `php artisan test tests/Feature/Intake tests/Feature/Amira`, `php tests/run.php` (AMIRA) and the JS tests.** Expected: PASS.

### Task 6: Docs, full suite, review and live check

- [ ] **ADR and runbook.** Write `docs/adr/ADR-414-guided-start.md`, add it to the ADR index, and add an AGENTS.md section. Update the runbook for the untyped-draft and intake behaviour.
- [ ] **Run everything.** `php artisan test` (full) and all `tests/Js/*.cjs` → PASS.
- [ ] **Browser checks on the dev DB.**
  - **Option 1:** drop files without a type → suggestion → confirm → files sorted.
  - **Option 2:** chips through the building branch → tailored checklist → print page → "Mulakan draf" prefilled.
  - **Typed answers:** a typed answer gets a proposal confirm.
