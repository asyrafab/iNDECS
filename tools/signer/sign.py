"""iNDECS PAdES signer (KEJ-001).

Run isolated: python -I sign.py sign|validate ...
The PKCS#12 passphrase or PKCS#11 PIN comes from env SIGNING_SECRET, never argv.
Prints one JSON object on stdout; exits non-zero with {"error": ...} on failure.
"""

import argparse
import hashlib
import json
import os
import sys


def fail(message, code=2):
    print(json.dumps({"error": str(message)}))
    sys.exit(code)


def cmd_sign(args):
    from pyhanko.pdf_utils.incremental_writer import IncrementalPdfFileWriter
    from pyhanko.sign import fields, signers, timestamps

    secret = os.environ.get("SIGNING_SECRET", "")

    if args.pkcs11_module:
        try:
            from pyhanko.sign.pkcs11 import PKCS11SigningContext  # noqa: F401
            from pyhanko.sign import pkcs11
        except ImportError:
            fail("PKCS#11 support is not installed (pip install 'pyHanko[pkcs11]').")
        session = pkcs11.open_pkcs11_session(args.pkcs11_module, token_label=args.token_label, user_pin=secret)
        signer = pkcs11.PKCS11Signer(session, key_label=args.key_label, cert_label=args.key_label)
    elif args.pkcs12:
        try:
            signer = signers.SimpleSigner.load_pkcs12(pfx_file=args.pkcs12, passphrase=secret.encode("utf-8"))
        except Exception as exc:  # wrong passphrase or unreadable file
            fail(f"Could not load PKCS#12: {exc}")
        if signer is None:
            fail("Could not load PKCS#12 (wrong passphrase or unreadable file).")
    else:
        fail("No key source configured.")

    timestamper = timestamps.HTTPTimeStamper(args.tsa_url) if args.tsa_url else None
    level = "PAdES-B-LT" if (args.tsa_url and args.ltv) else ("PAdES-B-T" if args.tsa_url else "PAdES-B-B")

    meta_kwargs = dict(
        field_name=args.field,
        reason=args.reason,
        location=args.location,
        subfilter=fields.SigSeedSubFilter.PADES,
    )
    if args.ltv:
        from pyhanko_certvalidator import ValidationContext

        meta_kwargs["embed_validation_info"] = True
        meta_kwargs["validation_context"] = ValidationContext(allow_fetching=True)

    try:
        with open(args.inp, "rb") as inf:
            writer = IncrementalPdfFileWriter(inf, strict=False)
            if writer.prev.encrypted:
                fail("PDF is encrypted and cannot be signed.", 3)
            pdf_signer = signers.PdfSigner(
                signers.PdfSignatureMetadata(**meta_kwargs),
                signer=signer,
                timestamper=timestamper,
                new_field_spec=fields.SigFieldSpec(sig_field_name=args.field),
            )
            with open(args.out, "wb") as outf:
                pdf_signer.sign_pdf(writer, output=outf)
    except SystemExit:
        raise
    except Exception as exc:
        message = str(exc)
        if "encrypt" in message.lower():
            fail("PDF is encrypted and cannot be signed.", 3)
        fail(f"Signing failed: {message}")

    with open(args.out, "rb") as f:
        signed_sha256 = hashlib.sha256(f.read()).hexdigest()
    cert = signer.signing_cert
    print(json.dumps({
        "signed_sha256": signed_sha256,
        "cert_sha256": cert.sha256.hex(),
        "subject": cert.subject.human_friendly,
        "level": level,
    }))


def cmd_validate(args):
    from pyhanko.pdf_utils.reader import PdfFileReader
    from pyhanko.sign.validation import validate_pdf_signature
    from pyhanko_certvalidator import ValidationContext

    try:
        with open(args.inp, "rb") as f:
            reader = PdfFileReader(f, strict=False)
            sigs = reader.embedded_signatures
            if not sigs:
                print(json.dumps({"intact": False, "valid": False, "modification_level": None, "signatures": 0}))
                return
            sig = sigs[-1]
            context = ValidationContext(trust_roots=[sig.signer_cert], allow_fetching=False)
            status = validate_pdf_signature(sig, context)
            print(json.dumps({
                "intact": bool(status.intact),
                "valid": bool(status.valid),
                "modification_level": str(status.modification_level) if status.modification_level else None,
                "signatures": len(sigs),
            }))
    except Exception as exc:
        print(json.dumps({"intact": False, "valid": False, "modification_level": None, "error": str(exc)}))
        sys.exit(1)


def main():
    parser = argparse.ArgumentParser()
    sub = parser.add_subparsers(dest="command", required=True)

    s = sub.add_parser("sign")
    s.add_argument("--in", dest="inp", required=True)
    s.add_argument("--out", required=True)
    s.add_argument("--field", default="iNDECS-MBSP")
    s.add_argument("--reason", required=True)
    s.add_argument("--location", required=True)
    s.add_argument("--pkcs12")
    s.add_argument("--pkcs11-module")
    s.add_argument("--token-label")
    s.add_argument("--key-label")
    s.add_argument("--tsa-url")
    s.add_argument("--ltv", action="store_true")
    s.set_defaults(func=cmd_sign)

    v = sub.add_parser("validate")
    v.add_argument("--in", dest="inp", required=True)
    v.set_defaults(func=cmd_validate)

    args = parser.parse_args()
    args.func(args)


if __name__ == "__main__":
    main()
