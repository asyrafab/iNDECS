# ADR-436: KM validity, extensions and permanent approval through Borang B

Date: 2026-11-30. Status: accepted for Bengkel URS item PRC-003 Part 1 (Jabatan Perancang Bandar).
Design: `docs/superpowers/specs/2026-11-30-workshop-prc003-km-validity-design.md`.

`KmValidityService` owns KM validity. Tracking starts from now: an officer with
`perancang.km.validity` records the date the KM was issued, which sets `approval_valid_until` to the
day before its first anniversary. Each extension (`perancang.km_extensions`, sequence 1 to 4, 5 years
at most) adds one year to the current expiry and may be backdated; only the latest can be removed,
by `perancang.km.extension.remove`, with a reason. The issue date cannot change once an extension or
permanence exists. States: Tiada rekod tempoh, Sah, Akan tamat (90 days or less), Tamat tempoh, Kekal.

A Bangunan plan links to its PKM by file number or iNDECS reference (`pkm_application_id`, at
registration or on the plan page). When a building officer with `bangunan.borang_b.record` records
the Borang B date and the date work started, the linked KM becomes permanent with that plan as its
source, but only when the KM has a recorded issue date and the Borang B date falls between issue and
expiry; a Borang B after expiry leaves it not permanent and both pages warn, and a later backdated
extension that covers it re-checks and makes it permanent. A plan links only to a PKM in the same
district (when both have one). Once a plan has made a KM permanent, its PKM link and Borang B are
locked. Borang B is refused on rejected or withdrawn plans.
All changes are audited.

**Part 2: online requests.** `KmPortalService`: an officer with `perancang.km.validity` links a
verified public portal account to a PKM by email (`perancang.km_portal_access`, revocable). The
developer sees only linked PKMs at `/portal/km` and may request an extension with a PDF letter
(scanned by `DocumentScanner` before storage, private `local` disk) while the KM is tracked, not
permanent, under 4 extensions and with no other pending request (`perancang.km_extension_requests`,
one pending per PKM). The PIC gets a task and an email; approving records the extension with source
`portal`, rejecting needs a reason; the developer is emailed either way and may withdraw a pending
request. The PIC's task closes with the request (decided, withdrawn, or cancelled when the officer
revokes the developer's access, which also withdraws their pending request); decision emails go only
to developers who still have access. Extensions approved from a portal request cannot be removed.
The fee is paid at the counter until the MBSP payment gateway exists.
