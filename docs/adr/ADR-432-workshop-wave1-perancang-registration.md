# ADR-432: Workshop Wave 1 — Perancang registration details and records outside MBSP

Date: 2026-11-27. Status: accepted for Bengkel URS (Jabatan Perancang Bandar, 23 November
2026) items PRC-004, PRC-002 and PRC-006. Design:
`docs/superpowers/specs/2026-11-27-workshop-wave1-perancang-design.md`.

**PRC-004.** `perancang.app_pkm_applications.amendment_scope` (enum `AmendmentScope`:
keseluruhan, tambahan, sebahagian) is required when Jenis KM is "Pindaan Kebenaran
Merancang" or Kategori KM is "Pindaan Pelan", and prohibited otherwise. Shown on the record
and exported.

**PRC-002.** One PKM may carry any combination of add-on applications
(`additional_applications`: Nama Taman & Jalan, Pecah Sempadan, Perlanjutan KM, Tukarguna,
Skim Kejiranan Berpengawal). Kategori "Penyerahan Hak Kebenaran Merancang" requires the
original KM reference, assignor and assignee. `PkmDetailFields` is the single definition of the
optional detail sections (pemohon/Borang 49 with structured directors, data pembangunan and
facilities, perihal tanah, pengesahan zoning, caj pemajuan); it drives the shared form
partial, validation, the "Butiran belum diisi" list and export labels. Details are optional
(owner decision): registration requirements are unchanged. Officers with
`perancang.pkm.register` complete them later at `perancang.details.edit`; each change is
audited as `pkm_details_updated` with changed fields only. Brief-imported free text
(`developer_directors`) is kept beside the structured list. Facility rows are updated in
place by id (validated to the same application), so imported columns not on the form are
preserved. Four optional PKM supporting documents are added by migration and seeder, so new
completeness reviews list them as optional items.

**PRC-006.** `perancang.external_planning_records` keeps Rundingan Seksyen 20A and
Pengecualian PKM records. They are not `applications`: no reference generator, stage, SLA,
fee, task or GIS record. Reference is unique per kind. Viewing needs PKM access; registering
needs `perancang.pkm.register`. The optional letter is stored on the private local disk with
a SHA-256 checksum. "Rekod luar MBSP" is a Perancang-only menu extra after the common
department actions (alongside ADR-412's Bangunan legacy lookup); the common set and its order
are unchanged.

Not decided here: per-add-on required documents, KM validity/extension tracking (PRC-003),
and linking a Penyerahan Hak or related KM to its record by id (free-text reference for now).
