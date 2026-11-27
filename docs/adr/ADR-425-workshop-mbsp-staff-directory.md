# ADR-425: Workshop MBSP staff directory

Date: 2026-11-25
Status: Accepted at the owner's request. Extends ADR-421/422.

Use the owner-supplied API Details Staff enforce.pdf directory contract for
the workshop's exact-number lookup. This is a separate endpoint from staff
login: POST the configured token field and `nostaff`, with service Basic Auth;
no employee password is required. Validate returned NOSTAFF matches exactly.
Map NAMASTAFF to name, JAWATANSTAFF to post and DESCJABATANSTAFF to the existing
unit/department field. Return no identity-card, salary, email or service data.

Keep credentials in ignored tools/bengkel-urs/data/staff-directory.json only.
Do not send them to the browser, log response bodies, follow redirects or disable
TLS verification. Bound timeouts and response size. Keep CSRF, no-store,
session request limits and stale-response protection. Lookups create no accounts,
attendance, access permissions or workflow actions. If the directory fails or
has no match, retain the existing local staff/workshop fallback and manual entry.
