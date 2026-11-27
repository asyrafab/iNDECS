# ADR-427: File dossiers and technical duplicate representations

Date: 2026-11-26. Status: accepted for the owner-requested local plan execution.

Add structured, derived file anatomy to core applications without changing raw references,
ULIDs, workflow, MIDR mappings or imported departmental records. A shared dossier is a
navigation grouping, never an application identity. Exclude general DDMS registry files.
Roles inferred from titles are navigation hints, not verified business classifications.

Only Phase 0 JKOSC-imported PKT/PKP/PL rows with identical normalised titles, type, year
and complete references differing solely by the documented trailing punctuation may be
marked technical duplicates. The displayed OSC reference may be identical when immutable
import audits preserve the distinct noisy department references (the Landskap example). Unknown reference suffixes, different enclosures/parts,
identical source department references, conflicting existing parents and non-imported records do not
qualify. Audit the original references, import evidence and retained ULID atomically.
Original routes and all linked evidence/history remain in place; canonical pages expose
links to original duplicate representations, subject to separate access checks. No evidence
FK is moved: the paper separation design's read-through preservation contract prevails.

Development cases may link only unassigned applications with an exact shared OSC stem,
or cross-department applications with an exact district/mukim/lot tuple and explicit
reference to the other dossier. Existing case assignments are never overwritten; conflicting
case groups are skipped. Dossier-only groups do not allocate development cases.

Default departmental lists and metrics omit marked technical duplicates. Direct access
remains unchanged. A global model scope is deliberately avoided so historical routes,
imports, audit and tasks retain their original records. No MIDR activation is included.
