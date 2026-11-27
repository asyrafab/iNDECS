# ADR-421: Workshop attendee name lookup

Date: 2026-11-24
Status: Accepted

## Decision

The local-only Bengkel URS tool fills attendee name, post and unit from an exact
staff-number match in its existing attendance records. Prefer the selected
department; use other departments only when their saved profiles agree. Missing
or conflicting records require manual entry. This is a convenience, not identity
verification, and lookup never registers attendees or changes existing records.

The MBSP login API requires a password and is not a password-free directory.
Do not call it with guessed or empty credentials. A broader directory needs an
authorised directory source supplied separately.

Use a same-origin CSRF-protected POST and return only the registration fields.
Keep manual editing available; discard stale responses and clear only previously
autofilled values when the number changes. Apply to both attendance and the quick
registration dialog. Keep the workshop's existing standalone storage unchanged.
