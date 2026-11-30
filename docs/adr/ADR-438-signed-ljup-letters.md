# ADR-438: Signed LJUP decision letters and public verification

Date: 2026-11-30. Status: accepted for Bengkel URS item KEJ-001 (Jabatan Kejuruteraan). This is increment 2 of
ADR-392.
Design: `docs/superpowers/specs/2026-11-30-workshop-kej001-signed-letters-design.md`.
Plan: `docs/superpowers/plans/2026-11-30-workshop-kej001-signed-letters.md`.

## Decision

### Decisions and separation of duties

- A delegated LJUP approver confirms or returns the latest recommendation. The approver needs
  `kejuruteraan.ljup.decide` (role `kejuruteraan_ljup_approver`, assigned to nobody by default) and must not be
  the officer who wrote it.
- **Confirming** writes an immutable `core.application_decisions` row. The row pins:
  - the recommendation revision and source hash;
  - the accepted submission and document set hash;
  - the owner and lots.
- **Returning** records the note.
- **Preconditions to confirm:**
  - an owner;
  - at least one lot whose district and mukim are in `config/seberang_perai.php` (MBSP's jurisdiction).
- **Owner and lots** are captured on the LJUP portal form, linked as an `owner` application party and
  `core.application_lots`, and correctable by officers until a decision is confirmed.

### Issuing

- Only confirmed **Lulus** and **Tolak** decisions issue. Perlu pindaan waits for the resubmission
  contract (ADR-392).
- Issuing needs the password confirmed within 15 minutes, checked by the same driver as staff login (MBSP
  staff authentication in production).
- **One transaction** (`LjupLetterService::issue`):
  - reserves the yearly reference (`MBSP/JKEJ/LJUP/{YYYY}/{NNNNN}`, configurable);
  - generates verification codes (12 characters, no look-alike characters);
  - freezes the content.
- **`IssueLjupLetter` then:**
  1. signs the approved plans;
  2. renders the letter with dompdf, adding the QR code and footer;
  3. signs it invisibly through `PdfSigner`;
  4. in one transaction:
     - marks it issued;
     - supersedes the previous active letter;
     - moves the application through `WorkflowService` (`ljup_issue_approval` / `ljup_issue_refusal`, acting
       as the issuing approver);
     - queues the applicant notice in `core.notification_outbox`.
- **Failures** stay on the letter as `pending` with `last_error`. A letter becomes `failed` after three
  attempts. `letters:retry` or the officer's Cuba semula button retries it, keeping the same reference and
  codes.
- **Approved plans** are the accepted-submission files whose document type is listed in
  `signing.approved_plan_types.LJUP`. Encrypted PDFs, non-PDF files and other types (for example TNB
  confirmation, other departments' approvals) are listed by fingerprint only.

### Signing

- `PdfSigner` has two implementations:
  - `PyHankoSigner`: `tools/signer/sign.py`, run with `python -I`, with the secret passed by environment;
  - `FakePdfSigner`: tests and the `fake` driver.
- The signature is PAdES and invisible, added as an incremental update, so earlier PSP signatures stay
  valid.
- **Phase 1** uses a self-signed pilot certificate (`php artisan signing:pilot-certificate`). Adobe shows
  "identity unknown" until MBSP trusts it.
- **Phase 2** uses the licensed, AATL-listed MBSP e-seal: PKCS#11, a TSA URL and LTV, through `.env` only.
- **The letter footer** does not cite the Digital Signature Act 1997 until `SIGNING_LEGAL_FOOTER=true`,
  which needs the licensed certificate and Legal Unit approval.
- **Templates** (`letters/ljup-lulus-v1`, `ljup-tolak-v1`) issue only when
  `SIGNING_TEMPLATE_*_APPROVED=true`; until then officers get a watermarked preview only.

### Public verification

- **`/sahkan/{code}`** needs no login. It shows:
  - the document type and reference, the application reference and title;
  - the outcome and issue date;
  - the lots;
  - the masked owner and PSP names;
  - the issuer;
  - the status: Aktif, Digantikan or Dibatalkan.
- **Never shown:** the address, recipient, letter text, revoke reason, file or IC number.
- **Pending and unknown codes** return the same "Kod tidak dijumpai" page.
- **The file check** hashes the visitor's file in the browser; only the SHA-256 is sent.
- **Certificate expiry:** `signing:check-certificate` (daily) alerts system administrators once at 90, 60
  and 30 days before expiry.

## Consequences

- Each signed plan is a second copy; storage grows by roughly the size of approved plans (see the runbook).
- JKEJ still has to confirm:
  - the letter wording;
  - the reference format;
  - the signatory;
  - the approved-plan document types.
- Other departments reuse `PdfSigner`, `LetterRenderer`, `signed_documents` and `/sahkan` with their own
  templates and decision flows.
