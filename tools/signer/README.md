# iNDECS signer (KEJ-001)

`sign.py` adds an invisible PAdES signature to a PDF with pyHanko, as an incremental update
(the original bytes are kept, so any earlier PSP signature stays valid).

## Install

```powershell
py -3.14 -m venv tools/signer/.venv
tools/signer/.venv/Scripts/python -m pip install -r tools/signer/requirements.txt
```

For a USB token or HSM (licensed certificate, Phase 2) also install `pyHanko[pkcs11]`.

## Pilot certificate

1. Put a passphrase in `.env` as `SIGNING_PKCS12_PASSPHRASE`.
2. `php artisan signing:pilot-certificate` writes `storage/app/signing/pilot.p12` (git-ignored).
3. Set `SIGNING_ENABLED=true`.

Adobe Reader shows the pilot signature as "identity unknown" until the certificate is trusted on
MBSP computers. Tampering is still detected.

## Licensed certificate (Phase 2)

Set `SIGNING_PKCS11_MODULE`, `SIGNING_PKCS11_TOKEN_LABEL`, `SIGNING_PKCS11_KEY_LABEL`, `SIGNING_PKCS11_PIN`,
`SIGNING_TSA_URL` and `SIGNING_WITH_LTV=true`. No code change.

## Check a file by hand

```powershell
tools/signer/.venv/Scripts/python -I tools/signer/sign.py validate --in signed.pdf
```
