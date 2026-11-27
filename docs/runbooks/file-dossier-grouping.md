# File dossier grouping

The `osc:group-file-dossiers` command derives file anatomy and navigation roles from
existing references and titles. It does not register applications, alter workflow,
issue MIDR identities or import documents. See ADR-427.

Run on the intended local PostgreSQL database:

```powershell
php artisan migrate
php -d memory_limit=2G artisan osc:group-file-dossiers
```

The command runs atomically and holds a PostgreSQL advisory transaction lock against
concurrent command retries. Failure rolls back all metadata, disposition, audit and
case-link writes. A repeat run should report zero metadata updates, duplicate links
and case links. Existing conflicting case assignments are skipped.

General DDMS series (`100-*` through `900-*`) are excluded from project dossiers.
Derived categories are hints; they do not establish an official submission role.
Departmental index/dashboard totals omit audited technical duplicates. Original routes
remain available. Original documents, minute decisions and stage histories stay on
their original records; the dossier card links to each source with independent access
checks. Out-of-scope sibling records show only their reference as plain text.

Duplicate disposition is limited to Phase 0 JKOSC-imported PKT/PKP/PL rows. Exact
normalised titles/type/year, displayed reference and original import department
reference must agree after removing only trailing periods, empty parentheses or
`Bertarikh`. Different parts/enclosures and unknown suffixes are not removed.
The retained record prefers the shortest cleaned source reference, then date/ULID.
Original import audit IDs and the rule version are recorded in the disposition audit.
PKM paper identity review and MIDR conflicts remain outside this command.

Rehearse with `php scripts/verify-database.php` (only `indecs_test`), the targeted
feature suites in the implementation plan and `FileDossierGroupingTest`. Before a
live run, retain a private baseline of application identity/reference/state fields,
original evidence/history rows and imported Bangunan records; compare after execution.
Do not use rollback to remove live disposition metadata. Use an audited forward fix
if reviewed data needs correction; do not update or delete existing audit/history.
