# Workshop Wave 1 — Perancang registration details (PRC-004, PRC-002, PRC-006)

Source: Bengkel URS iNDECS, Jabatan Perancang Bandar, 23 November 2026 (items PRC-002,
PRC-004, PRC-006). Owner decisions 2026-11-27: add-ons are tick boxes on one PKM;
new detail inputs are optional and the record shows what is still missing.

## Intent

Officers must be able to record the details the department asked for at registration,
or later, without blocking registration. Records that never went through MBSP
(Rundingan Seksyen 20A, Pengecualian PKM) must be kept, but outside the PKM workflow.

## PRC-004 — amendment scope

- New `perancang.app_pkm_applications.amendment_scope`: `keseluruhan` (KM belum
  dibangunkan, pindaan keseluruhan), `tambahan` (KM telah dibangunkan, tambahan
  pembangunan), `sebahagian` (KM belum dibangunkan, sebahagian pembangunan berubah).
- Required when Jenis KM is "Pindaan Kebenaran Merancang" or Kategori KM is "Pindaan
  Pelan"; rejected (must be empty) otherwise.
- Shown in the summary card and the Excel export.

## PRC-002 — add-on applications and detail sections

- `additional_applications` (jsonb list) from a fixed catalogue: Nama Taman & Jalan,
  Pecah Sempadan, Perlanjutan Kebenaran Merancang, Tukarguna, Skim Kejiranan
  Berpengawal. Any combination; shown as tags.
- Kategori KM gains "Penyerahan Hak Kebenaran Merancang" (reassignment). It shows
  assignor, assignee and the original KM reference.
- New columns: `developer_form49_ref`, `developer_director_list` (jsonb name + address
  rows; the imported free-text `developer_directors` stays), `land_owner_type`
  (individu / syarikat), `related_km_reference`, `related_km_status`, `assignor_name`,
  `assignee_name`, `development_charge_amount`, `development_charge_basis`.
- Existing extracted columns become editable: developer/SSM/addresses, land
  owners, land category, declared area, DUN/Parlimen, site condition, assessment tax,
  placement, zoning (RS/RT), density and plot ratio allowances, rezoning, GDV, parking,
  infrastructure charges.
- One shared detail partial is used by the registration form (optional sections)
  and a new "Kemaskini butiran" page (`perancang.details.edit/update`, permission
  `perancang.pkm.register`). Updates are audited (before/after).
- The record page lists the detail groups that are still empty, linking to the edit
  page. Nothing is required beyond today's required fields.
- Supporting documents (surat sokongan, kelulusan perlingkungan semula / khas,
  SIA/TIA/EIA, kelulusan bekalan air) become optional PKM document types.

## PRC-006 — records outside MBSP

- New table `perancang.external_planning_records` (kind `rundingan_20a` |
  `pengecualian_pkm`, reference, title, issuing body, decision date, location / lot
  text, mukim, notes, optional letter file, created_by, timestamps).
- Not an `applications` row: no reference generator, stage, SLA, fee or task.
- Perancang menu "Rekod luar MBSP": list with kind filter, register form, detail page
  with letter download. Same permissions as PKM register/view.

## Not in Wave 1

Per-add-on required documents, validity/extension tracking (PRC-003), linking a
Penyerahan Hak to its original record by id (the reference is free text for now).
