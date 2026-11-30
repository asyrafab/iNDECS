# KEJ-001: Signed LJUP decision letters and public verification — design

Date: 2026-11-30. Workshop item KEJ-001 (Bengkel URS, Wave 4). Builds on ADR-392 increment 1.

## Intent

JKEJ wants every document it issues through iNDECS to prove it is genuine and unedited, without a visible
signature image. If anyone edits a single byte, Adobe Reader and the iNDECS verify page must both show the
document was changed. Banks, the Land Office, site inspectors and the public check printouts by scanning a
QR code or typing a code.

The owner's choices (2026-11-30):

- **Sign both** PSP-submitted documents and MBSP's own approval documents, but only within MBSP's
  jurisdiction. That excludes other agencies' letters (TNB, Bomba, JPS clearances), documents issued by KPKT
  OSC 3.0 Plus, and sites outside Seberang Perai.
- **iNDECS generates** the approval letter from a template. Officers do not upload a finished letter.
- **A different approver issues the letter.** The officer who records the recommendation cannot confirm the
  decision or issue the letter (ADR-392 separation of duties).
- **Approach:** PHP renders the letter (dompdf and a QR library); pyHanko adds an invisible PAdES signature.
  Phase 1 uses an iNDECS pilot certificate. Phase 2 switches to a licensed, AATL-listed MBSP e-seal plus a
  timestamp service, through configuration only.
- **The verify page is public** to anyone holding the code.

Reference material the owner supplied (in Downloads, not committed):

- `indecs_pades_qr_verification_architecture.md`
- `aatl_ca_procurement_technical_rfq_specification.md`
- `legal_framework_ctc_sop_bilingual_disclaimers.md`

This design adopts their dual-layer model: an invisible signature, plus a QR code and verify page showing
database fields and status. The deviations are listed under Constraints.

## Goals

1. A delegated JKEJ approver confirms or returns the latest LJUP recommendation. Confirming records an
   immutable decision.
2. On issue, iNDECS:
   - renders the official letter from a versioned template, with an official reference, a verification code
     and a QR code;
   - signs it invisibly (PAdES);
   - stores the signed file and its fingerprint;
   - marks the application with stage history.
3. On a Lulus letter, iNDECS also signs the PDFs of the accepted submission (the approved plans). It stores
   signed copies alongside the originals, each with its own code, all listed on the letter's verify page.
4. A public verify page at a fixed path `/sahkan/{code}` shows:
   - the document type and official reference;
   - the application reference and issue date;
   - the outcome and site/lot (mukim);
   - the masked applicant name;
   - the issuer;
   - a status: **Aktif**, **Digantikan** or **Dibatalkan**.
5. A file checker on that page fingerprints a PDF in the browser and compares the fingerprint with the
   record. The file itself is never uploaded.
6. The applicant downloads the signed letter and the signed approved plans from the portal, and is notified
   by email.
7. A delegated approver can revoke an issued letter (reason required). Issuing a newer letter for the same
   application supersedes the older one.
8. Certificate expiry alerts go to system administrators at 90, 60 and 30 days.

## Non-goals (this increment)

- **Other departments' letters.** Same machinery, but each department confirms its own wording later.
- **Official issue of Perlu pindaan.** ADR-392 requires a post-handover resubmission contract first. Only
  **Lulus** and **Tolak** can be issued. An approver may still confirm a Perlu pindaan decision internally,
  but no letter is issued and no status changes.
- **Signing every submission at AIRS handover.** The signer is built so that this becomes one call site later
  (see Left to the builder). This increment signs submitted PDFs at approval, which is when they become
  approved plans.
- **Certified true copy (CTC) counter log, holograms, security paper.**
- **A watermarked public preview of the plans.**
- **Procuring the licensed certificate.** The RFQ document is the owner's procurement brief.
- **Hosting on `verify.mbsp.gov.my`.** MBSP ICT can point that domain at `/sahkan` later. QR codes encode a
  configurable base URL.

## Anti-goals

These would make it a failure even if it technically works:

- **Claiming legal force the signature lacks.** While the pilot certificate is in use, letters and portal
  text must not cite the Digital Signature Act 1997 or claim legal equivalence to a wet-ink signature. That
  wording is switched on only with the licensed certificate and after MBSP's Legal Unit confirms it.
- **Altering a PSP's drawing content.** No flattening, PDF/A conversion or stamping of submitted drawings.
  Only an incremental signature is appended, so any earlier PSP signature remains valid.
- **Publishing private data.** The verify page never shows an IC number, address, contact details, drafts,
  internal recommendations or the PDF itself.
- **"Issued" with no file.** If rendering or signing fails, the letter is never shown as issued.
- **A guessable code** or an internal database ID in the QR URL.
- **An AIRS score or missing-document flag producing a decision.** Decisions are human only.

## Constraints

- Follow AGENTS.md and `docs/DESIGN-DIRECTION.md` for officer and portal screens. The letter PDF follows
  ADR-392's letter layout: MBSP crest, divider, iNDECS; Bahasa Melayu.
- **Stage history** on every status change.
- **Permissions** in `core.role_permissions`, seeded idempotently by a support class with `apply()`, called
  from a migration and from `DatabaseSeeder` (same pattern as `KmValidityPermissions`).
  - New permissions: `kejuruteraan.ljup.decide` (confirm, return, issue, revoke).
  - Recommending keeps `kejuruteraan.ljup.review`.
  - Do not grant `decide` to any existing role by assumption. Create role `kejuruteraan_ljup_approver` with
    it, assigned to nobody.
- **Concurrency:** lock the application and the recommendation. Check the expected revision and the source
  hash, as `ApplicationRecommendationService` does. Use `DB::afterCommit` for jobs and notifications, with
  try/catch and `report()`.
- **Signing secrets never enter the repository.** The certificate and key file path, and its passphrase, are
  `.env` values the owner fills in. The pilot key is generated locally by a documented command.
- **No IC numbers stored.** The CTC reference schema's `requester_id_no` is not adopted.
- **Dependencies need the owner's OK before download:**
  - `dompdf/dompdf`
  - a pure-PHP QR library (`chillerlan/php-qrcode`)
  - `pyhanko` in a Python virtual environment (Python 3.14 is on this machine)
  - Pin exact versions.
- **The disk is 96% full (42 GB free).** Signed copies roughly double the storage of approved plans; record
  the size of each.
- **Tests never call real pyHanko** except one opt-in integration test, skipped when the signer is not
  configured.

## Approaches considered

| Approach | Trade-off | Outcome |
|---|---|---|
| **A. dompdf + pyHanko worker** | Two extra installs. Real PAdES now; B-T/B-LT with timestamp and LTV; works with HSM/PKCS#11 and remote signing later through configuration. | **Chosen** |
| B. All-PHP (TCPDF signing) | Nothing outside PHP, but only a legacy PKCS#7 signature: no timestamps, no LTV, no HSM. The signing part would be rebuilt in Phase 2. | Rejected |
| C. Wait for the CA's signing API | No pilot work, but nothing is tamper-evident for months, and the API is vendor-specific until the procurement is done. | Rejected |

## The design

### Flow

1. **Recommend** (exists): the reviewer records the recommendation and draft (ADR-392 increment 1).
2. **Confirm or return:**
   - On the LJUP record, an officer with `decide` sees the latest recommendation.
   - Allowed only if that officer is not the recommendation's actor, and not the actor of any earlier
     revision the decision relies on. Separation is checked against the latest revision's actor.
   - **Return** writes an internal note, and the reviewer records a new revision.
   - **Confirm** creates an immutable `core.application_decisions` row pinning:
     - recommendation id, revision and source hash;
     - accepted submission id and document set hash;
     - outcome, approver and time.
   - A newer recommendation revision blocks confirming the older one.
3. **Issue** (for confirmed Lulus or Tolak only):
   - **Re-authentication:** the approver re-enters their password within 15 minutes before issuing.
     Laravel's `password.confirm` is not set up today; the builder adds it for this route. If a staff
     account has no local password (check how staff sign in), the builder raises it — see Open items.
   - **One transaction:**
     - lock the application;
     - reserve the official reference from a yearly sequence;
     - create `core.issued_letters` (state `pending`, content snapshot, template key and version, a random
       verification code);
     - mark any earlier active letter for the application `superseded` once the new one is issued, not
       before;
     - write the audit row;
     - dispatch the issue job after commit.
4. **Issue job** (idempotent per letter id; safe to retry; never reserves a second reference):
   1. Render the letter (Blade view → dompdf) with the QR code and footer.
   2. Sign it through `PdfSigner`, then verify that the output fingerprint can be computed and that the file
      re-opens.
   3. Store it under `storage/app/signed/letters/…`.
   4. For Lulus, sign each PDF in the accepted submission's `document_manifest` into
      `storage/app/signed/plans/…`. Encrypted or password-locked PDFs and non-PDF files are not signed;
      they are listed on the verify page by their existing SHA-256 only, with a note.
   5. In one transaction:
      - set the letter to `issued` (signed SHA-256, unsigned SHA-256, certificate fingerprint, signature
        level);
      - move the application (Lulus → `approval_issued`; Tolak → `decision` stage with a refused status;
        the builder picks the matching existing status values) with stage history;
      - supersede the previous letter;
      - write the audit row.
   6. After commit, notify the applicant.
   7. **On failure:**
      - the letter stays `pending` with `last_error`, and an officer sees "Gagal dikeluarkan — cuba semula";
      - an artisan command and an officer button can retry it;
      - nothing is shown to the applicant.
5. **Revoke:** an approver with `decide` gives a reason. The letter becomes `revoked`, and its signed plans
   show Dibatalkan. Audit and stage history are written. The application status is not changed
   automatically; the officer handles that.

### Records (`core` schema)

- **`application_decisions`**
  - application, recommendation id and revision, source hash, accepted submission id, document set hash;
  - outcome, approver id, `decided_at`, note.
  - Immutable.
- **`decision_returns`** (or a nullable `returned` form of the decisions table; the builder picks): the
  internal returns.
- **`issued_letters`**
  - decision id, application id, official reference (unique), template key and version, content snapshot;
  - verification code (unique);
  - state (`pending`, `issued`, `failed`) and status (`active`, `superseded`, `revoked`);
  - unsigned and signed SHA-256, storage path, byte size;
  - certificate fingerprint and subject, signature level;
  - `issued_at`, `revoked_at`, revoke reason, `last_error`.
- **`signed_documents`**
  - one row per signed or listed file: kind (`letter`, `approved_plan`), issued letter id, application
    document id;
  - verification code (unique; each plan has its own, so a plan's verify page links back to its letter);
  - original SHA-256, signed SHA-256 (null when not signable), not-signed reason, storage path, byte size.
  - Status follows the letter.
- **Reference sequence:** a yearly counter table. Format (configurable pattern until JKEJ confirms):
  `MBSP/JKEJ/LJUP/{YYYY}/{NNNNN}`.

### Verification code and QR

- **Code:** 12 characters from an unambiguous alphabet (no 0/O/1/I), shown as `XXXX-XXXX-XXXX`, generated
  with `random_bytes`.
- **QR:** encodes `{VERIFY_BASE_URL}/sahkan/{code}`. `VERIFY_BASE_URL` defaults to `APP_URL`.
- **Lookup:** throttled, case- and hyphen-insensitive.

### Public verify page `/sahkan/{code}` and `/sahkan` (enter a code)

- **Fields:** listed under Goals 4. For an approved plan, it also shows the file name and a link to its
  letter's page.
- **Applicant name masked:** first word kept, the rest initials (e.g. "Syarikat T. B. S. B.").
- **Lot/site:** from the application's linked sites and lots (mukim and lot number). No address.
- **File checker:** the visitor picks a PDF; the browser computes SHA-256 with Web Crypto and sends only the
  hash. It shows "Sepadan — fail ini ialah salinan rasmi" or "Tidak sepadan — fail ini bukan salinan rasmi
  yang ditandatangani". The signed hash is authoritative; the unsigned hash matching is reported as
  "salinan sebelum ditandatangani".
- **Status wording:** Aktif / Digantikan (with a link to the newer one) / Dibatalkan (date, no reason text
  shown publicly).
- **Guidance:** a line saying that web-browser PDF viewers don't show the signature, and to open the file in
  Adobe Reader or use this page.
- **Unknown code:** a neutral "Kod tidak dijumpai". No enumeration hints, and a throttle.

### Letter content

- **Template:** a versioned Blade view per outcome: `ljup-lulus-v1` and `ljup-tolak-v1`.
- **Contents:**
  - recipient, subject, application and letter references, decision;
  - for Lulus, conditions and the list of approved plans with their codes;
  - signatory block (name, post, "bagi pihak Datuk Bandar" wording pending JKEJ), date;
  - QR code and verification code.
- **Footer (pilot):** "Dokumen ini ditandatangani secara digital oleh iNDECS, MBSP. Sahkan di {url} dengan
  kod {code}. Jangan simpan semula, mampat atau gabung fail ini kerana tandatangan digital akan terbatal."
  The Digital Signature Act wording replaces it only with the licensed certificate, behind a config flag.
- **Template approval gate:** each template has an `approved` flag in config. Until JKEJ supplies and
  confirms the wording, the flag is false, and Issue produces only an internal preview watermarked "DRAF —
  BUKAN SURAT RASMI". It is unsigned, has no reference, and no record or code is created.

### Signer

- **Interface:** `App\Contracts\PdfSigner`, with
  `sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult`. `SignatureResult`
  carries the certificate fingerprint, subject, signature level and signed SHA-256.
- **`PyHankoSigner`:**
  - runs the configured Python executable with pyHanko's CLI (or a tiny pinned wrapper script in
    `tools/signer/`) through Symfony Process, with a timeout;
  - adds an invisible signature field `iNDECS-MBSP`;
  - uses `incremental` mode;
  - sets the reason "Dikeluarkan oleh iNDECS" and the location "Seberang Perai".
- **Levels:**
  - no TSA configured → PAdES-B-B (pilot);
  - TSA configured → B-T;
  - TSA plus LTV enabled → B-LT.
- **Key source:**
  - PKCS#12 file (pilot);
  - PKCS#11 (HSM or token) for the licensed certificate, by config only.
  - A CA remote-signing API is not built now; the interface allows it.
- **`FakePdfSigner`** for tests: appends deterministic bytes, so the hash changes.
- **Pilot certificate:** `php artisan signing:pilot-certificate` creates a self-signed "MBSP iNDECS
  (Perintis)" RSA-3072 certificate and key into a path outside the repo. The owner keeps the passphrase in
  `.env`. Adobe shows "identity unknown" until the certificate is trusted on MBSP machines; this is
  documented.
- **Certificate expiry alerts:** a scheduled daily command reads the certificate's validity and notifies
  system administrators at 90, 60 and 30 days, once per threshold.

### Screens

- **Officer LJUP record:** add a "Keputusan dan surat" section. It shows the latest recommendation, the
  Confirm and Return actions (approver only), decisions, and issued letters with state and status,
  download, retry and revoke.
- **Applicant portal:** an issued letters list on the application, with downloads of the signed letter and
  the signed plans.
- **Public `/sahkan`.**

## Decisions after the builder check (designer's calls; owner may override)

- **Approved plans selection:**
  - Sign PDFs in the manifest whose `ApplicationDocument` document type belongs to the LJUP document
    checklist (the drawings and reports the PSP must submit).
  - Any other file stays listed on the verify page as "tidak ditandatangani — dokumen pihak lain / bukan
    pelan". This keeps other agencies' clearances out of MBSP's seal.
- **Owner and lot capture.** The owner chose this on 2026-11-30.
  - **Portal form:** the LJUP application form gains:
    - owner/developer name (required);
    - one or more lots, each with a lot number and a mukim picked from the Seberang Perai mukim list
      (required).
    - The existing draft prefiller may suggest values from uploaded PDFs; the applicant confirms them.
  - **On submission:** each lot is created or matched in `core.lots` (lot number, mukim, district) and
    linked through `core.application_lots`. The owner is recorded as an application party (role owner,
    via the existing `Party`/`ApplicationParty` models).
  - **Officer step:** in "Keputusan dan surat", an officer with `review` can correct the owner and lots
    (audited) before a decision. Confirming a decision pins them in the decision snapshot, and the letter
    and verify page use the pinned values.
  - **Rules:** a decision cannot be confirmed without an owner and at least one lot. Applications already
    in progress get these fields filled by the officer.
  - **Verify page:**
    - shows the lot numbers and mukim;
    - shows the owner name masked (first word kept, the rest initials);
    - shows the PSP name masked;
    - never shows the free-text site address.
- **Jurisdiction:** the mukim list is limited to Seberang Perai mukims, and a decision requires every
  pinned lot to be in that list. That is the jurisdiction guard. Other agencies' documents are handled by
  the approved-plans rule above.
- **Separation of duties:** the approver must not be the actor of the **latest** recommendation revision,
  the one being confirmed. Earlier revisions don't count. This resolves the contradiction in Flow 2.
- **Reissue:**
  - One letter per decision, and one active letter per application.
  - A corrected letter needs a new recommendation revision and a new decision. Its issue supersedes the
    old letter.
  - A revoked letter's decision cannot be issued again.
  - If the application is already `approval_issued`, the job records stage history without a second
    transition.
- **Status changes go through `WorkflowService`** (ADR-392 forbids a parallel updater):
  - Seed an LJUP workflow template with the transitions:
    - `technical_circulation` → `approval_issued` (Lulus);
    - `technical_circulation` → `decision`/refused (Tolak).
  - The issue job runs the transition as the approving officer. The permission is re-checked at job time;
    if it was withdrawn, the letter fails visibly.
- **Applicant notification uses a small outbox:**
  - A pending notification row is written in the same transaction that marks the letter issued.
  - A scheduled sweeper sends any row not yet sent.
  - This meets ADR-392's "transactional outbox".
- **Staff authentication:** staff sign in with a local password (`LoginRequest::authenticate`), so the
  issue route uses Laravel's `password.confirm` with a 15-minute window. Open item 3 is closed.

## Left to the builder

- Exact table and column names, and the indexes behind the rules above (one active letter per application
  via a partial unique index).
- Which existing `ApplicationStatus` values represent "approved" and "refused" for LJUP. The stages are
  `approval_issued` and `decision`.
- Queue connection (follow existing jobs) and the retry back-off.
- Mail template wording for the applicant notice.
- How to make "sign every accepted submission at handover" one call site later.

## Open items for JKEJ / the owner (non-blocking; the template gate covers them)

1. Approved Lulus and Tolak letter wording; the signatory name, post and delegation phrase.
2. The official reference number format.
3. How staff authenticate, for the issue re-authentication (local password vs MBSP sign-in).
4. When the licensed certificate arrives: the certificate, TSA URL and Legal Unit approval of the DSA 1997
   footer.

## Tests (TDD; Pest/PHPUnit as existing)

- Separation of duties:
  - the recommender cannot confirm;
  - a non-approver cannot confirm or issue;
  - an approver from another department or district cannot see the record.
- Stale recommendation revision → 409. Confirm pins the hashes.
- Perlu pindaan can be confirmed but not issued.
- With the template not approved, issue only previews: no reference, no record.
- Issue creates a pending letter and a reference. The job (fake signer) makes it issued, writes stage
  history, signs the plans, and lists encrypted and non-PDF files as not signed.
- The job fails → stays pending, no stage change, retry succeeds, and no second reference is reserved.
- A second issued letter supersedes the first. Revoke → Dibatalkan on the letter and its plans.
- Verify page:
  - shows the fields and masks the name;
  - never shows an IC number or address;
  - returns a neutral page for unknown codes;
  - is throttled;
  - hash check matches signed / unsigned / none.
- The portal shows only issued letters, to the owning applicant only.
- Expiry alert thresholds fire once each.
- Owner and lot capture:
  - the portal form requires an owner and at least one lot with a Seberang Perai mukim;
  - submission links the lots and the owner party;
  - an officer correction is audited;
  - a decision is refused without an owner and lots, or with a mukim outside the list;
  - the verify page shows the pinned lots and the masked owner.
- Optional integration test: real pyHanko signs a fixture PDF and the output validates (skipped when not
  configured).
