# G035 and G057 original paper review

Reviewed **25 November 2026**. Status: **source-paper-based recommendations; no database correction, UID issuance or approved disposition**. Perancang remains the departmental reviewer. Existing application ULIDs, original paper IDs, PMHs, document IDs and histories are unchanged.

## Conclusion

**Both groups contain papers concerning different underlying applications and should remain separated.** The original file references differ within each pair. The previously shared references are imported source assertions that conflict with the papers; retain them as historical assertions while proposing reviewed corrections.

G057 has an additional distinction: its housing-development paper is a **condition-variation request concerning that development's earlier approval**. It should be related to its own verified parent application/decision. It must not be grouped with the unrelated individual-house alteration, and it must not automatically receive a fresh application UID just because it is a separate paper.

## Source access and verification

The folder `O:\Projects\mjkp\web\doc` was accessible in the user's desktop Explorer session, although the background shell could not see the mapped drive. Read access through its observed network-share path succeeded after sandbox escalation. The earlier missing-drive conclusion was therefore a process-access limitation, not proof that the folder or original files were absent.

Four referenced PDFs and their four DOCX counterparts were copied into the private, ignored review directory and hashed from actual bytes. The source folder was read only. Each PDF's first-page identity block was rendered and visually inspected, and its text was compared with the DOCX identity text. The housing-development paper's site/parent narrative, condition comparison and scanned applicant letter were also visually inspected. Relevant source references, subjects, lots and meeting context were read from the papers. No external cloud service was used.

The PDF copies have 14, 17, 9 and 11 physical pages respectively. Page citations below use **physical PDF pages**; printed page footers are not consistently sequential. Rendered images and extracted text remain private. Reviewing these briefs establishes evidence for identity separation, not an official committee decision or certified cadastral boundary.

## G035 recommendation

| Evidence | First paper | Second paper |
|---|---|---|
| Proposed works | Change of use and alteration/extension of an existing shop to a budget hotel | New industrial building with office and guardhouse |
| File reference | Distinct original file identity A | Different original file identity B |
| OSC reference and paper number | Distinct original OSC/paper references | Different original OSC/paper references |
| Declared site | One lot in SPU | Six lots in SPT |
| Meeting | Same committee meeting | Same committee meeting |
| PDF anchors | Page 1 identity/title/site; pages 2 and 4 particulars | Page 1 identity/title/site; pages 2–3 land particulars |

**Recommendation: keep the two application identities separate.** The common meeting does not make them the same application. Original file and OSC references, declared site/locality and proposed works independently support separation. The second imported record's shared reference conflicts with its own original paper.

Proposed correction sequence: record the document-backed reference assertion with its page and byte hash; obtain attributed Perancang confirmation; correct only the appropriate current reference projection through a reviewed service, retaining the old imported reference and provenance; then have MIDR review the existing over-grouped PMH's source associations. Keep both iNDECS ULIDs and their dependent rows. Which association retains the existing PMH and whether another existing PMH already resolves the second application must be determined by the registry steward before any allocation.

## G057 recommendation

| Evidence | First paper | Second paper |
|---|---|---|
| Actual paper purpose | Variation/cancellation of a condition of the housing scheme's earlier approval | Alteration/extension of an individual existing house |
| Underlying application | Housing-development application with its own parent file lineage | Different house-alteration application |
| Original file reference | Housing-development file identity | Different house-alteration file identity |
| Declared site | Temporary-lot/plot references in Mukim 13, SPS | Different lot in Mukim 20, SPT |
| Meeting context | 2021 committee paper | 2019 committee paper |
| PDF anchors | Pages 1–2 file/site/parent; pages 4–5 requested condition variation; pages 6–7 applicant letter | Page 1 file/title/site; page 2 land particulars; page 6 subject reference |

**Recommendation: keep the underlying applications separate and classify the first source as a condition-variation paper linked to its own housing-development parent.** Its original file reference differs from the house paper, despite their shared imported reference. The applicant letter reinforces that the request concerns a condition in that development's own approval.

Proposed correction sequence: preserve both original ULIDs and paper identities; capture the housing paper's correct file reference and explicit parent-decision relationship as source-backed assertions; verify whether its operational parent already exists; propose the condition-variation subject link without automatically creating a new PMH or changing approval conditions; retain the house paper against its separate application. MIDR then reviews the wrong shared association under its correction/lifecycle contract. No automatic UID survivor is selected here.

The two papers both use a local plan-revision label corresponding to 11A. That label is scoped to its own file and is not an application identifier. Dates mentioned in a paper's historic narrative also cannot join unrelated files. The housing brief contains an inconsistent approval-validity range; preserve it as a quality flag and confirm the underlying decision if that history is later promoted. It does not weaken the independent file/site evidence for separating these two subjects.

## Root cause supported by the evidence

The review establishes disagreement between **original paper references** and **imported reference fields**. MIDR's reference-based grouping inherited those source assertions. It does not establish who introduced the mismatch or at which earlier extraction/editing stage. Do not silently fix the raw source payload, attribute blame or treat reference normalisation as sufficient to repair identity.

Add an original-paper reference cross-check to future ingestion: compare the namespaced original paper key, document identity block and source metadata; queue disagreements for review before application identity is grouped or confirmed. References and plan labels remain contextual identifiers, not global uniqueness guarantees.

## Preservation and next gate

- Retain four original application ULIDs and four source-paper identities in their existing records.
- Retain both existing group PMHs and their old source-link history while the steward designs the correction. No PMH was retired, reassigned or issued.
- Leave all document revisions, parties, sites, lots, stage history, conditions and technical evidence on their original rows.
- Add source-backed correction assertions and explicit application/paper relationships only in a later reviewed implementation with attributed acceptance.
- Neither brief's recommendation text is treated as proof that a committee granted approval or changed a condition.

The proposed identity conclusion is now **keep separate, supported by original papers** for both groups. Source/reference correction, parent application resolution and MIDR lifecycle decisions remain pending approval and implementation.

Follow-up: [parent trace and reference/UID correction plan](pkm-g035-g057-reference-uid-correction-plan.md) records the housing documentary lineage, candidate exclusions and staged correction gates. The operational parent ULID/PMH remains unverified.

## Private evidence dossier

`output/pkm-original-papers-2026-11-25/` contains the four label-named PDF/DOCX pairs, source-file hashes, locators, rendered pages, extracted text and the detailed reference-comparison dossier. It contains sensitive source documents and remains ignored/private. The tracked report deliberately omits actual file references, personal names, precise addresses, source IDs and application/Master IDs.

Related baseline: [71-group design](pkm-application-paper-separation-design.md), [proposed dispositions](pkm-group-proposed-dispositions-perancang.csv), [UID ownership contract](../integration/midr-uid-ownership-contract.md). This follow-up refines G035/G057's evidence basis; it does not modify the 24 November baseline or approve its other groups.

Validation: all eight local review copies matched their recorded source-byte SHA-256 hashes; the repeated read-only query returned identical selected application/paper locator and document metadata. Four case entries and distinct original file references within each pair were checked. PHP syntax/Pint and local report links passed. Original source files, database records and UID mappings were not written. These checks cover selected evidence and copies, not a full database or source-share checksum.
