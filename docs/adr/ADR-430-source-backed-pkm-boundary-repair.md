# ADR-430: Source-backed PKM lot extraction and boundary repair

Date: 2026-11-27. Status: accepted for the owner's explicit boundary repair request.

MBSP/70/30-47/9 imported the PKM 2 masthead as its application title and stored
`Lot 2625 - 2629` as one lot entry. The cadastral generator found no title lots and
had no point fallback. The original application-owned brief identifies five final
lots in Mukim 17, Seberang Perai Tengah; the objector's Lot 2753 is a separate subject.

Select the proposal containing its site rather than the form/meeting masthead.
Expand bounded ascending numeric lot ranges and lists while preserving PT/Plot types,
uncertain ranges and old-lot distinctions. Do not extract objectors as development lots.
The shared working-paper extractor supplies this correction to future hearing imports.

An existing-record repair uses the current owned source attachment's pinned byte hash,
expected title/version/lots, exact district/mukim context and unique cadastral matches
for every final lot. Hold shared sites, competing extents, ambiguous parcels, existing
boundaries and revisions. Do not run the bulk import or destructive lot resynchronisation
to repair one record. The specific repair preserves the original lot ID and relationship,
normalises that compound entry to the first final lot, and adds the remaining individual
lots. Original values remain in the source document and attributed before/after audit.

Store the union as a valid MultiPolygon. Keep the rebuilt boundary `needs_review`, with
no invented coordinate or officer verification. The title, normalised lots and geometry
change atomically under locks. Repeat apply is idempotent. Preserve application identity,
generated/raw references, case membership, source/document links, workflow, decisions,
all unrelated geometry, original history and MIDR mappings.

The same-issue scan is read only outside an explicitly authorised repair cohort. Source/cadastral candidates and
unresolved source/parcel conflicts are reported separately. A compound lot string alone
does not authorise a geometry change. See the [runbook](../runbooks/pkm-source-boundary-repair.md).

The owner subsequently authorised the fixed 21-record follow-up cohort. Labelled atomic
lots may be normalised in place and missing final lot entries added when the existing
lot set is a supported subset of the proposal. Preserve every original lot ID/link and
before-value; never replace a different stored lot subject. Hold existing point anchors
more than 250 metres from the source parcels. Pin the entire site snapshot and cadastral
geometry hash between dry run and apply. Source metadata fingerprints remain distinct
from byte SHA-256. The batch repaired 17 records and retained four conflicts unchanged.
