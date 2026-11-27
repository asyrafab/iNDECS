# ADR-422: Workshop lookup includes linked iNDECS staff

Date: 2026-11-24
Status: Accepted at the owner's request. Extends ADR-421.

The workshop's exact-number lookup also reads existing active staff accounts in
the same iNDECS application's PostgreSQL database, using its configured Laravel
connection. It returns only the name for an exact `staff_number` match. Never
return public accounts, inactive staff, emails, credentials, roles or permissions.
Prefer this staff name to the manually entered workshop name. This is not a
complete MBSP directory; unlinked staff still need manual entry or a supplied
directory source. No accounts or attendance records are created by lookup.

Failure to reach the core database leaves the independent workshop usable with
its saved profiles and manual entry. Reuse the existing CSRF-protected POST,
no-store response, debounce and stale-response protection. Do not use the MBSP
credential API without a staff password. Identity and access rules are unchanged.
