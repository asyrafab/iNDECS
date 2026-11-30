<?php

/*
 * KEJ-001: invisible PAdES signatures on iNDECS-issued documents.
 * Secrets (passphrase, PIN) live only in .env. See docs/runbooks/signing-certificate.md.
 */
return [
    'enabled' => (bool) env('SIGNING_ENABLED', false),
    'driver' => env('SIGNING_DRIVER', 'pyhanko'),

    'python' => env('SIGNING_PYTHON', base_path('tools/signer/.venv/Scripts/python.exe')),
    'script' => base_path('tools/signer/sign.py'),
    'timeout' => (int) env('SIGNING_TIMEOUT', 120),

    'pkcs12' => [
        'path' => env('SIGNING_PKCS12_PATH', storage_path('app/signing/pilot.p12')),
        'passphrase' => env('SIGNING_PKCS12_PASSPHRASE', ''),
    ],
    'pkcs11' => [
        'module' => env('SIGNING_PKCS11_MODULE'),
        'token_label' => env('SIGNING_PKCS11_TOKEN_LABEL'),
        'key_label' => env('SIGNING_PKCS11_KEY_LABEL'),
        'pin' => env('SIGNING_PKCS11_PIN', ''),
    ],
    'cert_pem_path' => env('SIGNING_CERT_PEM_PATH'),

    'tsa_url' => env('SIGNING_TSA_URL'),
    'with_ltv' => (bool) env('SIGNING_WITH_LTV', false),

    'verify_base_url' => env('SIGNING_VERIFY_BASE_URL', env('APP_URL', 'http://localhost')),
    // Cites the Digital Signature Act 1997 only with a licensed certificate and Legal Unit approval.
    'legal_footer' => (bool) env('SIGNING_LEGAL_FOOTER', false),

    'reference_patterns' => [
        'LJUP' => env('SIGNING_REFERENCE_PATTERN_LJUP', 'MBSP/JKEJ/LJUP/{YYYY}/{NNNNN}'),
    ],

    // A template issues official letters only once its department has approved the wording.
    'templates' => [
        'ljup-lulus-v1' => ['approved' => (bool) env('SIGNING_TEMPLATE_LJUP_LULUS_V1_APPROVED', false)],
        'ljup-tolak-v1' => ['approved' => (bool) env('SIGNING_TEMPLATE_LJUP_TOLAK_V1_APPROVED', false)],
    ],

    'signatories' => [
        'LJUP' => [
            'name' => env('SIGNING_LJUP_SIGNATORY_NAME', ''),
            'post' => env('SIGNING_LJUP_SIGNATORY_POST', ''),
            'on_behalf' => env('SIGNING_LJUP_ON_BEHALF', ''),
        ],
    ],

    // Accepted-submission files signed as approved plans on a Lulus letter. Everything else (other agencies'
    // letters, supporting forms, photos) is listed on the verify page by fingerprint only.
    'approved_plan_types' => [
        'LJUP' => ['kej_ljup_pelan_lampu_jalan', 'kej_ljup_laporan_fotometrik'],
    ],

    'storage_disk' => env('SIGNING_STORAGE_DISK', 'local'),
];
