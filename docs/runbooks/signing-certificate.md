# Runbook: iNDECS document signing (KEJ-001, ADR-438)

## 1. Install the signer (once per server)

```powershell
py -3.14 -m venv tools/signer/.venv
tools/signer/.venv/Scripts/python -m pip install -r tools/signer/requirements.txt
```

Set `SIGNING_PYTHON` if the virtual environment is somewhere else.

## 2. Pilot certificate (Phase 1)

1. In `.env`, set `SIGNING_PKCS12_PASSPHRASE` to a long random passphrase. Never commit it.
2. Run `php artisan signing:pilot-certificate`. This writes `storage/app/signing/pilot.p12` (git-ignored) and
   prints its SHA-256 fingerprint.
3. Set `SIGNING_ENABLED=true` and `SIGNING_DRIVER=pyhanko`.
4. To make Adobe show the signer as trusted on MBSP PCs:
   1. export the certificate (`openssl pkcs12 -in pilot.p12 -clcerts -nokeys -out pilot.crt`);
   2. add `pilot.crt` in Adobe Reader under Preferences → Signatures → Identities & Trusted Certificates.
   - Without this, Adobe says "identity unknown". Tampering is still detected.
5. Check a signed file:
   `tools/signer/.venv/Scripts/python -I tools/signer/sign.py validate --in file.pdf`, which should report
   `intact` and `valid` true.

## 3. Licensed certificate (Phase 2)

Set the following, then restart the queue workers:

- `SIGNING_PKCS11_MODULE`, `SIGNING_PKCS11_TOKEN_LABEL`, `SIGNING_PKCS11_KEY_LABEL` and `SIGNING_PKCS11_PIN`;
  install `pyHanko[pkcs11]`;
- `SIGNING_CERT_PEM_PATH`, for expiry alerts;
- `SIGNING_TSA_URL` and `SIGNING_WITH_LTV=true`, for PAdES-B-LT;
- `SIGNING_LEGAL_FOOTER=true`, only after MBSP's Legal Unit approves the Digital Signature Act wording.

## 4. Templates and signatory

A letter issues only when:

- its template is approved: `SIGNING_TEMPLATE_LJUP_LULUS_V1_APPROVED` / `SIGNING_TEMPLATE_LJUP_TOLAK_V1_APPROVED`;
- the signatory is set: `SIGNING_LJUP_SIGNATORY_NAME`, `_POST` and `_ON_BEHALF`.

Change the wording by adding a `-v2` view. Never edit a template version that has already issued letters.

The approved-plan document types are in `config/signing.php` under `approved_plan_types.LJUP`.

## 5. Operations

- **`php artisan letters:retry`**: re-queues pending or failed letters; add `--id=` for one letter. Officers
  also have a Cuba semula button.
- **`php artisan notifications:outbox`** (every minute): sends applicant notices queued at issue.
- **`php artisan signing:check-certificate`** (daily, 08:00): alerts system administrators at 90, 60 and 30
  days before expiry.
- **Approvers:** assign role `kejuruteraan_ljup_approver` per officer. It is not given to any role by default.

## 6. Storage

- Signed letters are kept in `storage/app/signed/letters/{year}/`.
- Signed plans are kept in `storage/app/signed/plans/{letter}/`. Each is a full copy of the approved plan plus
  about 10–100 KB of signature data, so storage grows by roughly the size of each approved submission.
- Back up `storage/app/signed` with the database. The database fingerprints prove a file is unchanged.

## 7. Public verification

- `/sahkan` and `/sahkan/{code}` need no login. QR codes encode `SIGNING_VERIFY_BASE_URL/sahkan/{code}`.
- If MBSP later uses `verify.mbsp.gov.my`, point that domain at this application and keep the `/sahkan`
  path, so printed QR codes keep working.
