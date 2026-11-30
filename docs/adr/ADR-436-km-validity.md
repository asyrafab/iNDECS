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
source, unless the Borang B date is after the KM had expired, in which case both pages warn.
All changes are audited. Online extension requests by the developer are Part 2.
