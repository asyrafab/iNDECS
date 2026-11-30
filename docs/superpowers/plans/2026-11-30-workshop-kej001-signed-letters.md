# KEJ-001 Signed LJUP Decision Letters Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A delegated JKEJ approver confirms an LJUP recommendation and issues an iNDECS-generated letter.
The letter carries an invisible PAdES signature, a QR code and a verification code, and anyone can check it
on a public `/sahkan` page.

**Architecture:**
- New `core` records cover decisions, issued letters, signed documents, yearly reference counters and a
  notification outbox.
- Issuing reserves the reference inside a transaction. A queued, idempotent job then:
  1. renders the letter (Blade → dompdf, with a QR from chillerlan);
  2. signs it through the `PdfSigner` contract (pyHanko wrapper script; a fake in tests);
  3. signs the approved plans;
  4. moves the application through `WorkflowService`.

**Tech Stack:**
- Laravel 12 / PHP 8.5, PostgreSQL (`core` schema)
- dompdf, chillerlan/php-qrcode
- Python 3.14 + pyHanko in `tools/signer/.venv`
- PHPUnit feature tests

**Spec:** `docs/superpowers/specs/2026-11-30-workshop-kej001-signed-letters-design.md`. Background:
ADR-392.

## Global Constraints

- **AGENTS.md** and `docs/DESIGN-DIRECTION.md` for every officer or portal screen: Archivo, zero radius,
  2px rules, flush left, colours only from `public/css/tokens.css`. The letter PDF follows ADR-392's
  letter layout (MBSP crest, divider, iNDECS; Bahasa Melayu).
- **Stage history and audit** on every application status change, through `WorkflowService::transition`.
  No direct status updates.
- **Permissions** are seeded by `App\Support\LjupDecisionPermissions::apply()`, called from a migration
  and at the end of `DatabaseSeeder`.
  - Grant `kejuruteraan.ljup.decide` to the new role `kejuruteraan_ljup_approver` (JKEJ, LJUP) and to
    `system_admin` only.
  - The approver role also gets `kejuruteraan.ljup.access` and `kejuruteraan.ljup.review`, because
    `LjupRecommendationSource::lock` requires both.
  - Assign the role to nobody.
- **Separation of duties:** the approver ≠ the actor of the latest recommendation revision.
- **Issuable outcomes:** only `approve` (Lulus) and `reject` (Tolak). `amend` can be confirmed but never
  issued.
- **Template gate:** while `config('signing.templates.<key>.approved')` is false, Issue renders only an
  unsigned preview watermarked `DRAF — BUKAN SURAT RASMI`. It creates no reference, no row and no code.
- **Pilot footer:** while `config('signing.legal_footer')` is false, no text cites the Digital Signature
  Act 1997.
- **Verification code:** 12 characters from the alphabet `ABCDEFGHJKLMNPQRSTUVWXYZ23456789`, displayed
  as `XXXX-XXXX-XXXX`, made with `random_int`. Lookup ignores case and hyphens.
- **QR URL:** `rtrim(config('signing.verify_base_url'), '/').'/sahkan/'.$code`. `verify_base_url`
  defaults to `APP_URL`.
- **Reference pattern:** default `MBSP/JKEJ/LJUP/{YYYY}/{NNNNN}`, configurable as
  `signing.reference_patterns.LJUP`. The counter is per year.
- **Masking:** keep the first word, then the initials of the remaining words followed by a dot
  ("Syarikat Taman Bukit Sdn Bhd" → "Syarikat T. B. S. B.").
- **Never public:** IC numbers, addresses (including `applications.description`), contact details,
  drafts, recommendations, or the PDF bytes.
- **Secrets:** never commit them. `.env` keys:
  - `SIGNING_ENABLED`, `SIGNING_DRIVER` (`pyhanko` | `fake`)
  - `SIGNING_PYTHON`, `SIGNING_PKCS12_PATH`, `SIGNING_PKCS12_PASSPHRASE`
  - `SIGNING_PKCS11_MODULE`, `SIGNING_PKCS11_TOKEN_LABEL`, `SIGNING_PKCS11_KEY_LABEL`
  - `SIGNING_CERT_PEM_PATH`, `SIGNING_TSA_URL`, `SIGNING_WITH_LTV`
  - `SIGNING_VERIFY_BASE_URL`, `SIGNING_LEGAL_FOOTER`
  - `.env.example` gets every key with empty values.
- **No IC numbers** stored anywhere.
- **Dependency downloads** (composer packages, pip packages) need the owner's explicit OK in chat
  first. The executor stops and asks.
- **Tests:** run suites alone (concurrent runs deadlock). `php artisan test` targets `indecs_test` on
  port 5434. The full suite baseline is 1203/1207: the 2 known AMIRA `PublicPortalTest` failures, plus
  2 skipped.
- **Do not push to GitHub.**

## Review Focus

1. **Signing fails partway** (pyHanko missing, wrong passphrase, encrypted plan PDF). The letter stays
   `pending` with `last_error`, the application doesn't move, the applicant sees nothing, and a retry
   reuses the same reference and code. Pinned in Task 5.
2. **Two approvers press Issue at once, or a double click.** Exactly one letter and one reference.
   Pinned in Task 5 by the decision lock and a unique `issued_letters.decision_id`.
3. **Superseding.** A second issued letter makes the first `superseded` only when the second becomes
   `issued`, never while it is pending. Pinned in Task 5.
4. **The verify page leaking data**: address, IC-like strings, unmasked names, or a different response
   for a revoked versus an unknown code beyond the status text. Pinned in Task 6.
5. **Approver loses `decide` or access between issue and job run.** The job fails visibly; it does not
   transition as an unauthorised actor. Pinned in Task 5.

---

### Task 1: Signing foundation (dependencies, signer, pilot certificate)

**Files:**
- Modify: `composer.json`, `composer.lock`, `.env.example`, `.gitignore` (`tools/signer/.venv/`,
  `storage/app/signing/`)
- Create:
  - `config/signing.php`
  - `app/Contracts/PdfSigner.php`
  - `app/Support/Signing/SignatureRequest.php`
  - `app/Support/Signing/SignatureResult.php`
  - `app/Support/Signing/SigningFailed.php` (`RuntimeException`)
  - `app/Services/Signing/PyHankoSigner.php`
  - `app/Services/Signing/FakePdfSigner.php`
  - `app/Console/Commands/SigningPilotCertificate.php`
  - `tools/signer/sign.py`, `tools/signer/requirements.txt`, `tools/signer/README.md`
- Modify: `app/Providers/AppServiceProvider.php` (bind `PdfSigner` by `signing.driver`)
- Test:
  - `tests/Unit/Signing/FakePdfSignerTest.php`
  - `tests/Feature/Signing/PilotCertificateCommandTest.php`
  - `tests/Feature/Signing/PyHankoSignerIntegrationTest.php`

**Interfaces — produces:**
- `interface PdfSigner { public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult; }`
- `final readonly class SignatureRequest(string $reason, string $location, string $fieldName = 'iNDECS-MBSP')`
- `final readonly class SignatureResult(string $signedSha256, string $certificateFingerprint, string $certificateSubject, string $level)`
  - `$level` is one of `PAdES-B-B`, `PAdES-B-T`, `PAdES-B-LT`.
- `PdfSigner::sign` throws `SigningFailed` on any failure, including an encrypted input (message contains
  `encrypted`).
- `config('signing.*')`:
  - `enabled`, `driver`, `python`, `script` (default `base_path('tools/signer/sign.py')`), `timeout`
    (120);
  - `pkcs12.path`, `pkcs12.passphrase`; `pkcs11.module`, `pkcs11.token_label`, `pkcs11.key_label`;
    `cert_pem_path`;
  - `tsa_url`, `with_ltv`;
  - `verify_base_url`, `legal_footer`;
  - `reference_patterns` (`['LJUP' => 'MBSP/JKEJ/LJUP/{YYYY}/{NNNNN}']`);
  - `templates` (`['ljup-lulus-v1' => ['approved' => false], 'ljup-tolak-v1' => ['approved' => false]]`);
  - `storage_disk` (`local`);
  - `signatories` (`['LJUP' => ['name' => env('SIGNING_LJUP_SIGNATORY_NAME', ''), 'post' => env('SIGNING_LJUP_SIGNATORY_POST', ''), 'on_behalf' => env('SIGNING_LJUP_ON_BEHALF', '')]]`).
  - The `approved` flags come from env `SIGNING_TEMPLATE_LJUP_LULUS_V1_APPROVED` /
    `SIGNING_TEMPLATE_LJUP_TOLAK_V1_APPROVED`.

- [ ] **Step 1: Ask the owner for the download OK, then install.**
  - Stop and ask in chat. Name the packages: composer `dompdf/dompdf` and `chillerlan/php-qrcode`; pip
    `pyHanko` with the `pkcs11` extra, into `tools/signer/.venv`, using the current release; give the
    approximate sizes.
  - On yes:
    - `composer require dompdf/dompdf chillerlan/php-qrcode`
    - `py -3.14 -m venv tools/signer/.venv`
    - `tools/signer/.venv/Scripts/pip install "pyHanko[pkcs11]"`
    - Write the exact installed versions with `==` into `tools/signer/requirements.txt`.
  - Expected: `composer show dompdf/dompdf` and `tools/signer/.venv/Scripts/python -m pyhanko --version`
    both print versions.

- [ ] **Step 2: Write the failing tests.**
  - `FakePdfSignerTest::test_signed_copy_differs_and_reports_pilot_level`: signing a fixture PDF writes the
    output; its SHA-256 differs from the input and equals `result->signedSha256`;
    `level === 'PAdES-B-B'`. An input starting with `%PDF` and containing `/Encrypt` throws `SigningFailed`
    whose message contains `encrypted`.
  - `PilotCertificateCommandTest::test_creates_pkcs12_outside_repo`:
    - `signing:pilot-certificate --path={tmp}/pilot.p12 --days=730` with passphrase env `secret-test`
      exits 0;
    - `openssl_pkcs12_read` succeeds with that passphrase;
    - the subject CN is `MBSP iNDECS (Perintis)`, the key is RSA with 3072 bits, and validity is about
      730 days.
    - Run again without `--force` → exit 1, file unchanged. A path under `base_path()` (not
      `storage/app/signing`) → exit 1.
  - `PyHankoSignerIntegrationTest::test_real_signature_validates`: `markTestSkipped` unless
    `SIGNING_INTEGRATION=1` and the venv python exists. It creates a pilot certificate in a tmp dir, signs
    a fixture PDF, and asserts the output starts with the input bytes (an incremental update). Then it runs
    `sign.py validate` and asserts JSON `{"intact": true, "valid": true}`.

- [ ] **Step 3: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Unit/Signing tests/Feature/Signing`
  - Expected: FAIL, class not found.

- [ ] **Step 4: Implement.**
  - **`tools/signer/sign.py`**, run with `-I`, two subcommands:
    - `sign --in --out --field --reason --location [--pkcs12 PATH] [--pkcs11-module --token-label --key-label] [--tsa-url] [--ltv]`
      - Reads the passphrase or PIN from env `SIGNING_SECRET`, never from argv.
      - Uses `pyhanko.sign.signers.PdfSigner` with `IncrementalPdfFileWriter`, an invisible field, and
        `subfilter=PADES`. `--tsa-url` adds `HTTPTimeStamper`; `--ltv` sets `embed_validation_info=True`
        with a validation context from the signer chain.
      - Prints JSON `{signed_sha256, cert_sha256, subject, level}`.
      - Exits non-zero with JSON `{error}` on failure, including encrypted input.
    - `validate --in` prints `{intact, valid, modification_level}` via
      `pyhanko.sign.validation.validate_pdf_signature`.
  - **`PyHankoSigner`** runs `[python, '-I', script, 'sign', …]` with `Symfony\Component\Process\Process`.
    - It passes env `SIGNING_SECRET` and the configured timeout, decodes the JSON, and maps a non-zero exit
      to `SigningFailed`.
    - It recomputes `hash_file('sha256', $outputPath)` and throws if that differs from the script's output.
  - **`FakePdfSigner`** copies the input, appends `"\n%iNDECS-fake-signature\n"`, and returns fingerprint
    `str_repeat('f', 64)`, subject `CN=Fake`, level `PAdES-B-B`. It throws on `/Encrypt`.
  - **`SigningPilotCertificate`** uses `openssl_pkey_new` (RSA 3072), a CSR with CN
    `MBSP iNDECS (Perintis)`, O `Majlis Bandaraya Seberang Perai`, C `MY`, and `openssl_csr_sign` with a
    temp openssl config giving `keyUsage = critical, digitalSignature, nonRepudiation`. It exports with
    `openssl_pkcs12_export` using `config('signing.pkcs12.passphrase')`.
    - Refuses an empty passphrase, an existing file without `--force`, and paths inside `base_path()`
      except `storage/app/signing/`.
  - **`AppServiceProvider`** binds `PdfSigner` to `FakePdfSigner` when the driver is `fake` or the app
    runs tests, otherwise to `PyHankoSigner`.
  - **`tools/signer/README.md`** covers: install, `php artisan signing:pilot-certificate`, the `.env` keys,
    that Adobe shows "identity unknown" until the pilot certificate is trusted, and the switch to PKCS#11
    plus TSA for the licensed certificate.

- [ ] **Step 5: Run the tests.**
  - Run: `php artisan test tests/Unit/Signing tests/Feature/Signing`, then the integration test once with
    `SIGNING_INTEGRATION=1`.
  - Expected: PASS. The integration test passes locally; skipped in the default run.

- [ ] **Step 6: Commit.**
  - Message: `feat(signing): PdfSigner contract, pyHanko worker and pilot certificate (KEJ-001)`.

### Task 2: Owner and lot capture on the LJUP portal form

**Files:**
- Create:
  - `config/seberang_perai.php`
  - migration `database/migrations/2026_11_30_000600_add_owner_and_lots_to_applicant_drafts.php`
  - `app/Services/Kejuruteraan/LjupParticulars.php`
- Modify:
  - `app/Models/ApplicantDraft.php` (casts `lots` to array)
  - `app/Http/Controllers/PublicPortalController.php` (validation near line 202)
  - the LJUP draft form partial under `resources/views/public/drafts/`
  - `app/Services/PaidCheck/PaidCheckJourneyService.php` (`paid()` and `submitAmendment()`)
- Test: `tests/Feature/Kejuruteraan/LjupOwnerLotCaptureTest.php`

**Interfaces — produces:**
- `config('seberang_perai.mukims')`: a list of strings. `Mukim 1`–`Mukim 21` for each of SPT, SPU and SPS,
  stored as `"{district}: Mukim N"`, plus `SPT: Bandar Bukit Mertajam`, `SPT: Bandar Perai`,
  `SPU: Bandar Butterworth`, `SPU: Bandar Kepala Batas`, `SPS: Bandar Nibong Tebal`,
  `SPS: Bandar Sungai Bakap`. This mirrors `BoundaryController::mukimLabel` (daerah 01 = SPT, 02 = SPU,
  03 = SPS).
- `applicant_drafts.owner_name` (`string`, nullable); `applicant_drafts.lots` (`jsonb`, nullable,
  `[{lot_number, mukim}]`).
- `LjupParticulars`:
  - `link(Application $application, string $ownerName, array $lots, ?string $actorId): void`
    - Upserts a `Party` (`party_type` `organisation`, `name`) and an `ApplicationParty` (role `owner`,
      `is_primary` true). There is exactly one owner row per application, and it is replaced.
    - Matches `core.lots` on (lot_number, mukim, district) or creates the lot, then syncs
      `core.application_lots`.
    - Writes an `AuditLog` event `ljup_particulars_linked` with before/after values.
  - `current(Application $application): array{owner: ?string, lots: list<array{lot_number:string, mukim:string, district:string}>}`

- [ ] **Step 1: Write the failing tests.**
  - `test_ljup_draft_requires_owner_and_lot_with_seberang_perai_mukim`: saving an LJUP draft without
    `owner_name` → error on `owner_name`. `lots.0.mukim = 'Mukim 99'` → error on `lots.0.mukim`. Valid
    input saves.
  - `test_non_ljup_drafts_ignore_owner_and_lots`.
  - `test_paid_journey_links_owner_party_and_lots`: after `paid()`:
    - `LjupParticulars::current()` returns the owner and the lots;
    - `core.application_lots` has the rows;
    - the lot's `district` is `SPT` for `SPT: Mukim 5`.
  - `test_amendment_relinks_particulars`.

- [ ] **Step 2: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Feature/Kejuruteraan/LjupOwnerLotCaptureTest.php`
  - Expected: FAIL.

- [ ] **Step 3: Implement.**
  - **Validation:**
    - `owner_name`: `exclude_unless:application_type_id,LJUP|required|string|max:255`
    - `lots`: `exclude_unless:…|required|array|min:1|max:50`
    - `lots.*.lot_number`: `required|string|max:50`
    - `lots.*.mukim`: `required|in:config('seberang_perai.mukims')`
  - **Form:** an owner field and repeatable lot rows (number + mukim select). Use existing form
    components and tokens.
  - **`paid()` and `submitAmendment()`** call `LjupParticulars::link` inside their transactions, with the
    draft owner's user id as the actor.

- [ ] **Step 4: Run the tests.**
  - Run: the same file, then `php artisan test tests/Feature/PaidCheck tests/Feature/Kejuruteraan`.
  - Expected: PASS. Existing LJUP journey fixtures may need `owner_name`/`lots`; update
    `BuildsLjupJourney` defaults rather than individual tests.

- [ ] **Step 5: Commit.**
  - Message: `feat(kejuruteraan): capture LJUP owner and lots in the portal (KEJ-001)`.

### Task 3: Approver permission, LJUP workflow and password confirmation

**Files:**
- Create:
  - `app/Support/LjupDecisionPermissions.php`
  - migration `2026_11_30_000700_seed_ljup_decision_permissions_and_workflow.php`
  - `resources/views/auth/confirm-password.blade.php`
  - `app/Http/Controllers/Auth/ConfirmPasswordController.php`
- Modify:
  - `database/seeders/DatabaseSeeder.php` (call `apply()` at the end)
  - `app/Models/User.php` (`canAccessApplication`: add an `'LJUP'` arm; add `canDecideLjup()`)
  - `app/Services/PaidCheck/PaidCheckJourneyService.php` (set `workflow_template_id` on create)
  - `routes/web.php` (named routes `password.confirm` GET/POST)
- Test: `tests/Feature/Kejuruteraan/LjupDecisionSetupTest.php`

**Interfaces — produces:**
- **Permission:** `kejuruteraan.ljup.decide`. **Role:** `kejuruteraan_ljup_approver` (label "Pelulus
  LJUP"), created by `apply()` with `insertOrIgnore`.
- **`LjupDecisionPermissions::apply()`** also does three things:
  1. Upserts the `core.workflow_templates` row (`application_type_id` `LJUP`, version 1, `initial_stage`
     `technical_check`, `initial_status` `in_review`, active).
  2. Upserts six `core.workflow_transitions`, all with permission `kejuruteraan.ljup.decide` and guard
     null. Actions:
     - `ljup_issue_approval` to (`approval_issued`, `approved`);
     - `ljup_issue_refusal` to (`decision`, `rejected`);
     - each from (`technical_circulation`, `submitted`), (`approval_issued`, `approved`) and (`decision`,
       `rejected`).
  3. Backfills `workflow_template_id` on LJUP applications where it is null.
- **`User::canDecideLjup(): bool`**: active staff with `userCan(…, 'kejuruteraan.ljup.decide', department, 'LJUP')`.
- **`canAccessApplication`, LJUP arm:** `responsible_department_id === 'JKEJ' && canPerformLjup('access')`.
  The existing district check follows.
- **Password confirmation:** Laravel `password.confirm` middleware with
  `config('auth.password_timeout') = 900`.

- [ ] **Step 1: Write the failing tests.**
  - `test_decide_permission_and_role_seeded_idempotently`: `apply()` twice → one permission, one role,
    grants only to `kejuruteraan_ljup_approver` (JKEJ, LJUP) and `system_admin`. `engineering_officer`
    and `senior_engineering_officer` lack it.
  - `test_ljup_workflow_transitions_seeded_and_backfilled`.
  - `test_canAccessApplication_covers_ljup_in_department_and_district`.
  - `test_password_confirm_page_accepts_correct_password`: a POST with the wrong password → error; the
    right one → redirect to intended, with `auth.password_confirmed_at` set.

- [ ] **Step 2: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Feature/Kejuruteraan/LjupDecisionSetupTest.php`
  - Expected: FAIL.

- [ ] **Step 3: Implement as the interfaces state.**
  - The confirm-password page uses the staff layout and design tokens. Its copy: "Sahkan kata laluan
    anda untuk meneruskan."

- [ ] **Step 4: Run the tests.**
  - Run: the file, then `php artisan test tests/Feature/Kejuruteraan tests/Feature/OscSchemaTest.php`
  - Expected: PASS.

- [ ] **Step 5: Commit.**
  - Message: `feat(kejuruteraan): LJUP approver role, workflow and password confirmation (KEJ-001)`.

### Task 4: Decisions — confirm, return, correct particulars

**Files:**
- Create:
  - migration `2026_11_30_000800_create_application_decisions.php`
  - `app/Models/ApplicationDecision.php`
  - `app/Services/Kejuruteraan/LjupDecisionService.php`
  - `app/Http/Controllers/Kejuruteraan/LjupDecisionController.php`
  - `resources/views/kejuruteraan/decisions/section.blade.php`
- Modify:
  - `routes/web.php` (inside the kejuruteraan group)
  - `app/Http/Controllers/KejuruteraanApplicationController.php` (`show` passes the section data)
  - `resources/views/kejuruteraan/show.blade.php` (include the section)
- Test: `tests/Feature/Kejuruteraan/LjupDecisionTest.php` (uses `BuildsHandedOverLjup`)

**Interfaces — produces:**
- **Table `core.application_decisions`:**
  - Columns: `id` ULID, `application_id`, `recommendation_id` (FK, **unique**), `recommendation_revision`,
    `source_hash`, `accepted_submission_id`, `document_set_hash`, `outcome` (approve | amend | reject),
    `kind` (`confirmed` | `returned`), `note` text nullable, `particulars` jsonb (the owner and lots
    pinned at confirm), `actor_id`, `decided_at`.
  - No `updated_at`. Immutable: the model throws on update and delete.
- **`LjupDecisionService`:**
  - `confirm(User $approver, string $applicationId, string $recommendationId, int $expectedRevision, ?string $note): ApplicationDecision`
  - `return(User $approver, string $applicationId, string $recommendationId, int $expectedRevision, string $note): ApplicationDecision`
  - `correctParticulars(User $officer, string $applicationId, string $ownerName, array $lots): void`
    - Requires `canPerformLjup('review')` or `canDecideLjup()`.
    - Validates as in Task 2 and calls `LjupParticulars::link`.
    - Refused (409) once a confirmed decision exists for the latest recommendation.
- **Rules inside `confirm` and `return`, in one transaction:**
  1. Lock via `LjupRecommendationSource::lock($approver, …)`. The approver also needs `canDecideLjup()`;
     otherwise 403.
  2. The recommendation must be the latest revision, matching `$expectedRevision`; otherwise 409.
  3. `recommendation.actor_id !== approver.id`; otherwise 403 with "Pelulus mesti berbeza daripada
     pegawai yang menyediakan syor."
  4. `confirm` requires an owner and ≥1 lot, every lot's mukim in `config('seberang_perai.mukims')`,
     and the recommendation's `source_hash` equal to `hash(lock snapshot)`. Otherwise it fails validation
     in error bag `decision`.
  5. A second confirm or return for the same recommendation → 409 (unique index).
  6. Audit events: `ljup_decision_confirmed` / `ljup_decision_returned`.
- **Routes:**
  - `POST /kejuruteraan/permohonan/{application}/keputusan` → `kejuruteraan.decisions.confirm`
  - `POST …/keputusan/kembali` → `.return`
  - `POST …/butiran` → `kejuruteraan.particulars.update`

- [ ] **Step 1: Write the failing tests.**
  - `test_approver_confirms_latest_recommendation_and_pins_snapshot`
  - `test_recommender_cannot_confirm_own_recommendation` (403)
  - `test_officer_without_decide_cannot_confirm` (403)
  - `test_approver_from_other_district_cannot_see_record` (404)
  - `test_stale_revision_conflicts` (409)
  - `test_confirm_requires_owner_and_seberang_perai_lots`
  - `test_return_records_note_and_blocks_second_decision`
  - `test_amend_outcome_can_be_confirmed`
  - `test_particulars_correction_is_audited_and_locked_after_confirm`
  - `test_section_shows_actions_only_to_approver`

- [ ] **Step 2: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Feature/Kejuruteraan/LjupDecisionTest.php`
  - Expected: FAIL.

- [ ] **Step 3: Implement.**
  - The section heading is "Keputusan dan surat". It lists the latest recommendation, the particulars
    form, Confirm and Return (approver only), and the decision history.

- [ ] **Step 4: Run the tests.**
  - Run: the file, then `php artisan test tests/Feature/Kejuruteraan`
  - Expected: PASS.

- [ ] **Step 5: Commit.**
  - Message: `feat(kejuruteraan): LJUP approver decisions with separation of duties (KEJ-001)`.

### Task 5: Issuing letters — reference, render, sign, plans, workflow, retry, revoke

**Files:**
- Create:
  - migration `2026_11_30_000900_create_issued_letters_and_signed_documents.php`
  - `app/Models/IssuedLetter.php`
  - `app/Models/SignedDocument.php`
  - `app/Services/Signing/VerificationCode.php`
  - `app/Services/Signing/LetterReferenceSequence.php`
  - `app/Services/Signing/LetterRenderer.php`
  - `app/Services/Kejuruteraan/LjupLetterService.php`
  - `app/Jobs/IssueLjupLetter.php`
  - `app/Console/Commands/RetryPendingLetters.php`
  - `resources/views/letters/ljup-lulus-v1.blade.php`
  - `resources/views/letters/ljup-tolak-v1.blade.php`
  - `resources/views/letters/partials/footer.blade.php`
- Modify:
  - `routes/web.php`
  - `resources/views/kejuruteraan/decisions/section.blade.php`
  - `LjupDecisionController`
- Test: `tests/Feature/Kejuruteraan/LjupLetterIssueTest.php`, `tests/Unit/Signing/VerificationCodeTest.php`

**Interfaces — consumes:** `PdfSigner` (Task 1), `LjupParticulars` (Task 2), the workflow actions (Task 3),
`ApplicationDecision` (Task 4).

**Interfaces — produces:**
- **`core.letter_sequences`:** (`scope` string, `year` int, `last_number` int), primary key (scope, year).
- **`core.issued_letters`:**
  - `id`, `application_id`, `decision_id` (unique), `reference_no` (unique), `template_key`,
    `template_version`, `content_snapshot` jsonb, `verification_code` (unique);
  - `state` (pending | issued | failed), `status` (active | superseded | revoked);
  - `unsigned_sha256`, `signed_sha256`, `storage_path`, `byte_size`;
  - `certificate_fingerprint`, `certificate_subject`, `signature_level`;
  - `issued_by`, `issued_at`, `superseded_by` nullable, `revoked_by`, `revoked_at`, `revoke_reason`;
  - `last_error`, `attempts`, timestamps.
  - Partial unique index: one `status = 'active' AND state = 'issued'` row per `application_id`.
- **`core.signed_documents`:**
  - `id`, `issued_letter_id`, `kind` (letter | approved_plan | listed), `application_document_id`
    nullable, `file_name`, `verification_code` (unique);
  - `original_sha256`, `signed_sha256` nullable, `not_signed_reason` nullable (`encrypted` |
    `not_pdf` | `not_checklist`), `storage_path` nullable, `byte_size` nullable, `created_at`.
- **`VerificationCode`:** `static generate(): string` (12 characters); `static normalise(string): string`
  (uppercase, strips non-alphabet characters); `static format(string): string` (`XXXX-XXXX-XXXX`).
- **`LetterReferenceSequence::next(string $scope, CarbonInterface $at): string`** uses
  `INSERT … ON CONFLICT DO UPDATE … RETURNING last_number` inside the caller's transaction. It replaces
  `{YYYY}` and `{NNNNN}` (zero-padded to 5).
- **`LetterRenderer`:**
  - `render(string $templateKey, array $content, ?string $code, bool $draft): string` returns PDF bytes,
    via dompdf with embedded fonts and the QR (chillerlan, SVG → data URI). Draft mode adds the watermark
    and omits the QR.
- **`LjupLetterService`:**
  - `preview(User $approver, string $decisionId): string` (PDF bytes; template not approved, or any
    caller wanting a preview).
  - `issue(User $approver, string $decisionId): IssuedLetter`
    - Requires `canDecideLjup()`, a confirmed decision with outcome approve or reject, and an approved
      template; otherwise 409 with copy.
    - In one transaction: lock the decision, reserve the reference, generate the code, create the letter
      (`pending`, content snapshot), write audit `ljup_letter_reserved`.
    - `DB::afterCommit` → `IssueLjupLetter::dispatch($letter->id)`.
  - `revoke(User $approver, string $letterId, string $reason): void`
    - Requires `canDecideLjup()` and an issued, active letter; `reason` is required, max 2000.
    - Sets `status = revoked` and writes audit `ljup_letter_revoked`.
    - No workflow change.
- **`IssueLjupLetter::handle(PdfSigner, LetterRenderer, LjupParticulars, WorkflowService)`:**
  1. Load the letter. Return if `state = issued`.
  2. Render the PDF, write it to temp, and sign it to `signed/letters/{year}/{id}.pdf`.
  3. **Lulus only:** for each manifest entry whose `ApplicationDocument.document_type_id` is in the LJUP
     checklist:
     - a PDF → sign into `signed/plans/{letter_id}/{document_id}.pdf`;
     - otherwise, or on `SigningFailed('encrypted')` → a `listed` row with the reason.
     - Non-checklist documents → `listed` with `not_checklist`.
     - Each row gets its own code. Rows from a failed attempt are deleted and recreated, so retries are
       idempotent.
  4. One transaction:
     - lock the letter;
     - mark it `issued` with the hashes and signer result;
     - mark the previous active letter `superseded` (setting `superseded_by`);
     - run `WorkflowService::transition` with `ljup_issue_approval` or `ljup_issue_refusal`, the
       `row_version` from the locked application, and the approver from `decision.actor_id`;
     - insert the outbox row (Task 7);
     - write audit `ljup_letter_issued`.
  5. **On any `Throwable`:** increment `attempts`, set `last_error` (the message truncated to 1000), keep
     `state = pending`, `report()`, and re-throw only for queue retry while `attempts < 3`; after that,
     `state = failed`.
  - If the approver can no longer pass `WorkflowService`'s checks, the 403 surfaces as `last_error` and
    the letter does not issue.
- **`RetryPendingLetters`** (`letters:retry {--id=}`): re-dispatches `pending`/`failed` letters, resetting
  `failed` to `pending`. There is also an officer route `POST …/surat/{letter}/cuba-semula`.
- **Routes:**
  - `POST …/keputusan/{decision}/surat` → `kejuruteraan.letters.issue`, middleware `password.confirm`
  - `GET …/keputusan/{decision}/pratonton` → `.preview`
  - `GET …/surat/{letter}/muat-turun` → `.download`
  - `POST …/surat/{letter}/batal` → `.revoke`, middleware `password.confirm`
  - `POST …/surat/{letter}/cuba-semula` → `.retry`
- **Letter content snapshot:**
  - `reference_no`, `issued_date`, `recipient`, `subject` and conditions from the recommendation draft;
  - `outcome_label`; the pinned particulars (owner, lots);
  - `application_reference`, `title`;
  - signatory from `config('signing.signatories.LJUP')` (`name`, `post`, `on_behalf`; empty defaults
    show "[Penandatangan belum ditetapkan]" and keep the template unapproved);
  - for Lulus, the `plans` list (file name + code).
- **Footer copy (pilot):** "Dokumen ini ditandatangani secara digital oleh iNDECS, Majlis Bandaraya
  Seberang Perai. Sahkan di {url} dengan kod {code}. Jangan simpan semula, mampat atau gabung fail ini
  kerana tandatangan digital akan terbatal."
  - With `legal_footer` true, it is replaced by the spec's BM disclaimer citing Akta Tandatangan Digital
    1997.

- [ ] **Step 1: Write the failing tests.**
  - `VerificationCodeTest`: alphabet only, length 12, `normalise('abcd-efgh-jkmn') === 'ABCDEFGHJKMN'`,
    1000 codes unique.
  - `test_unapproved_template_only_previews` (no rows, no sequence change; the preview PDF contains
    `DRAF`).
  - `test_issue_requires_password_confirmation` (redirects to `password.confirm`).
  - `test_issue_reserves_reference_and_job_issues_lulus_letter`:
    - reference `MBSP/JKEJ/LJUP/2026/00001`;
    - after the job (fake signer): `state = issued`, `signed_sha256` = the hash of the stored file;
    - application at `approval_issued`/`approved`, with a stage history row for action
      `ljup_issue_approval`.
  - `test_lulus_signs_checklist_pdfs_and_lists_others` (fixtures: one checklist PDF; one encrypted PDF;
    one DWG; one non-checklist PDF).
  - `test_tolak_moves_to_decision_rejected_and_signs_no_plans`.
  - `test_amend_decision_cannot_be_issued` (409).
  - `test_double_issue_creates_one_letter` (second call → 409; one sequence number used).
  - `test_signing_failure_keeps_pending_and_retry_reuses_reference` (bind a signer that throws once).
  - `test_approver_lost_permission_fails_visibly`.
  - `test_new_letter_supersedes_previous_only_when_issued` (new recommendation revision → new decision →
    issue; the old letter stays active while the new one is pending).
  - `test_revoke_requires_reason_and_marks_revoked`.
  - `test_download_requires_ljup_access`.

- [ ] **Step 2: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Feature/Kejuruteraan/LjupLetterIssueTest.php tests/Unit/Signing`
  - Expected: FAIL.

- [ ] **Step 3: Implement per the interfaces.**

- [ ] **Step 4: Run the tests.**
  - Run: the files, then `php artisan test tests/Feature/Kejuruteraan`
  - Expected: PASS.

- [ ] **Step 5: Commit.**
  - Message: `feat(kejuruteraan): issue signed LJUP letters with approved plans (KEJ-001)`.

### Task 6: Public verify page `/sahkan`

**Files:**
- Create:
  - `app/Http/Controllers/VerifyDocumentController.php`
  - `app/Services/Signing/VerificationPresenter.php`
  - `resources/views/public/verify/index.blade.php`, `resources/views/public/verify/show.blade.php`
  - `public/js/verify-hash.js`
- Modify: `routes/public.php` (outside the `portal` group, no auth)
- Test: `tests/Feature/Signing/VerifyPageTest.php`

**Interfaces — produces:**
- **Routes:**
  - `GET /sahkan` → `verify.index`
  - `POST /sahkan` → `verify.lookup` (redirects to the normalised code), `throttle:20,1`
  - `GET /sahkan/{code}` → `verify.show`, `throttle:30,1`
  - `POST /sahkan/{code}/semak` → `verify.hash`, JSON `{result: signed|unsigned|none}`, input
    `sha256` (regex `^[a-f0-9]{64}$`), `throttle:20,1`
- **`VerificationPresenter::for(string $code): ?array`** returns:
  - `kind` (`Surat keputusan` | `Pelan diluluskan` | `Fail disenaraikan`);
  - `reference_no`, `application_reference`, `title`, `issued_date`, `outcome_label`;
  - `lots` (lot number + mukim);
  - `owner_masked`, `psp_masked`;
  - `issuer` ("Jabatan Kejuruteraan, MBSP");
  - `status_label` (Aktif | Digantikan | Dibatalkan); `revoked_date`; `superseded_by_code`;
  - `file_name` and `letter_code` (plans); `plans` (letter page); `not_signed_reason_label`.
  - It returns null for unknown codes and for letters not yet `issued`. Status comes from the letter.
- **Static method:** `VerificationPresenter::mask(string $name): string`.

- [ ] **Step 1: Write the failing tests.**
  - `test_letter_page_shows_record_fields_and_masked_names`.
  - `test_page_never_shows_address_or_description`: set `applications.description` to a sentinel and
    assert it is missing.
  - `test_plan_page_links_to_letter`.
  - `test_pending_and_unknown_codes_render_same_not_found_page`: 404 with "Kod tidak dijumpai"; identical
    bodies apart from the code.
  - `test_revoked_and_superseded_status_labels` (no revoke reason shown).
  - `test_lookup_normalises_code`.
  - `test_hash_check_signed_unsigned_none`.
  - `test_routes_are_throttled`.
  - `test_mask`: "Syarikat Taman Bukit Sdn Bhd" → "Syarikat T. B. S. B."; "Ali" → "Ali".

- [ ] **Step 2: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Feature/Signing/VerifyPageTest.php`
  - Expected: FAIL.

- [ ] **Step 3: Implement.**
  - **`verify-hash.js`** reads the chosen file with `FileReader`, runs `crypto.subtle.digest('SHA-256')`,
    and POSTs only the hex with the CSRF token. The result copy:
    - "Sepadan — fail ini ialah salinan rasmi yang ditandatangani."
    - "Sepadan dengan salinan sebelum ditandatangani."
    - "Tidak sepadan — fail ini bukan salinan rasmi."
  - **Page note:** "Pelayar web tidak memaparkan tandatangan digital. Buka fail dalam Adobe Acrobat Reader
    atau gunakan halaman ini."
  - **Style:** public layout and design tokens.

- [ ] **Step 4: Run the tests.**
  - Run: the file.
  - Expected: PASS.

- [ ] **Step 5: Commit.**
  - Message: `feat(signing): public verification page with in-browser file check (KEJ-001)`.

### Task 7: Applicant downloads and outbox notification

**Files:**
- Create:
  - migration `2026_11_30_001000_create_notification_outbox.php`
  - `app/Models/NotificationOutbox.php`
  - `app/Services/NotificationOutboxService.php`
  - `app/Console/Commands/SendNotificationOutbox.php`
  - `app/Notifications/Kejuruteraan/LjupLetterIssued.php`
- Modify:
  - `IssueLjupLetter` (insert the outbox row in its final transaction)
  - `routes/console.php` (schedule `notifications:outbox` every minute)
  - `app/Http/Controllers/PortalCheckResultController.php` (letters on `drafts.check` + download route)
  - `resources/views/public/…/check` view
  - `routes/public.php`
- Test: `tests/Feature/Kejuruteraan/LjupLetterPortalTest.php`

**Interfaces — produces:**
- **`core.notification_outbox`:** `id`, `user_id`, `notification` (class name), `payload` jsonb,
  `sent_at` nullable, `attempts`, `last_error`, `created_at`.
- **`NotificationOutboxService`:**
  - `queue(string $userId, string $notificationClass, array $payload): void` (must be called inside a
    transaction);
  - `sendDue(): int` locks rows with `FOR UPDATE SKIP LOCKED`, sends `new $class(...$payload)`, and sets
    `sent_at`. On failure it records the error and stops after 5 attempts.
- **`LjupLetterIssued(string $letterId)`:** mail only. Subject "Surat keputusan {reference_no}". It links
  to `portal.drafts.check`; no PDF is attached.
- **Route:** `GET /portal/drafts/{draft}/surat/{letter}/{document?}` → `portal.letters.download`,
  `throttle:30,1`.
  - Only the draft's owner. Only letters with `state = issued` and the signed documents with a
    `storage_path`.
  - Before streaming, the file is re-hashed and must equal `signed_sha256`; otherwise 409 with
    "Integriti dokumen tidak sepadan".

- [ ] **Step 1: Write the failing tests.**
  - `test_issue_queues_one_outbox_row_and_sweeper_sends_once` (`Notification::fake`).
  - `test_portal_lists_only_issued_letters_for_owner`.
  - `test_other_applicant_gets_404`.
  - `test_pending_letter_hidden`.
  - `test_download_checks_integrity`.

- [ ] **Step 2: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Feature/Kejuruteraan/LjupLetterPortalTest.php`
  - Expected: FAIL.

- [ ] **Step 3: Implement.**

- [ ] **Step 4: Run the tests.**
  - Run: the file, then `php artisan test tests/Feature/Kejuruteraan tests/Feature/PaidCheck`
  - Expected: PASS.

- [ ] **Step 5: Commit.**
  - Message: `feat(kejuruteraan): applicant letter downloads and notification outbox (KEJ-001)`.

### Task 8: Certificate expiry alerts, ADR and runbook

**Files:**
- Create:
  - migration `2026_11_30_001100_create_signing_certificate_alerts.php`
  - `app/Console/Commands/CheckSigningCertificate.php`
  - `app/Notifications/SigningCertificateExpiring.php`
  - `docs/adr/ADR-438-signed-ljup-letters.md`
  - `docs/runbooks/signing-certificate.md`
- Modify: `routes/console.php` (daily `signing:check-certificate`), `docs/adr/README.md`
- Test: `tests/Feature/Signing/CertificateExpiryAlertTest.php`

**Interfaces — produces:**
- **`core.signing_certificate_alerts`:** (`certificate_fingerprint`, `threshold_days`), unique, plus
  `sent_at`.
- **`signing:check-certificate`:**
  - Reads the certificate from `signing.cert_pem_path`, or else from the PKCS#12 using the passphrase.
  - Computes the days to `validTo`.
  - For the smallest threshold in [90, 60, 30] that is ≥ the days left and not yet recorded: notifies
    every active `system_admin` and records it.
  - When signing is disabled or no certificate is configured: exits 0 and does nothing.

- [ ] **Step 1: Write the failing tests.**
  - `test_alerts_once_per_threshold` (certificate expiring in 85 days → one 90-day alert; rerun → none;
    travel to 59 days → one 60-day alert).
  - `test_no_certificate_is_quiet`.

- [ ] **Step 2: Run the tests to verify they fail.**
  - Run: `php artisan test tests/Feature/Signing/CertificateExpiryAlertTest.php`
  - Expected: FAIL.

- [ ] **Step 3: Implement.** Write ADR-438 and the runbook. The runbook covers:
  - the pilot certificate and trusting it on MBSP PCs;
  - `.env` keys;
  - template approval flags;
  - switching to PKCS#11 plus TSA plus LTV for the licensed certificate;
  - the `letters:retry` and `notifications:outbox` commands;
  - storage growth.

- [ ] **Step 4: Run the tests.**
  - Run: the file, then the full suite once: `php artisan test`
  - Expected: PASS, except the 2 known AMIRA failures.

- [ ] **Step 5: Commit.**
  - Message: `feat(signing): certificate expiry alerts; ADR-438 and runbook (KEJ-001)`.
