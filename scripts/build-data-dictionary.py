"""Build the review dictionary from PostgreSQL metadata, never business rows.

Usage: python scripts/build-data-dictionary.py tmp/schema-review-2026-11-24.json
Definitions below are review proposals. Observed DDSA specifications are kept
separately; verification of a reference does not establish field compliance.
"""
import csv
import fnmatch
import hashlib
import json
from collections import Counter
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'docs/data-governance'
RULES = []


def rule(tables, fields, label, definition, reference, status, gap, unit='', validation=''):
    RULES.append(dict(tables=tables.split(), fields=fields.split(), label_ms=label,
                      definition=definition, reference=reference, mapping_status=status,
                      gap=gap, unit=unit, proposed_validation=validation))


rule('core.parties public.users application.party airs.users', 'name', 'Nama pihak/pengguna',
     'Name supplied for the person or organisation; authoritative identity name is not yet distinguished.',
     'DDSA generic: name (candidate; exact element pending)', 'candidate_ddsa', 'DG-03 DG-01')
rule('core.parties application.party', 'registration_number registration_no', 'Nombor pengenalan atau pendaftaran pihak',
     'Unqualified party identifier; current field does not specify issuing authority or identifier scheme.',
     'DDSA identity/organisation identifiers (candidate)', 'candidate_ddsa', 'DG-03',
     validation='Propose scheme + issuer + identifier string; retain original; no cross-scheme deduplication.')
rule('core.parties public.users airs.users', 'email', 'Alamat e-mel', 'Contact or login e-mail; verification and purpose are separate facts.',
     'DDSA generic: e-mail (candidate)', 'candidate_ddsa', 'DG-01 DG-04', validation='Keep login/contact distinction and verification; obtain exact DDSA limits.')
rule('core.parties', 'phone', 'Nombor telefon', 'Declared contact telephone; country code/extension not separately represented.',
     'DDSA generic: telephone (candidate)', 'candidate_ddsa', 'DG-04', validation='Preserve source; propose normalised international number and separate extension; confirm DDSA.')
rule('core.parties core.sites core.applicant_drafts', 'address development_address site_address', 'Alamat',
     'Free-text contact or development address; not a structured postal or administrative-code record.',
     'DDSA generic/address; land and GIS (candidate)', 'candidate_ddsa', 'DG-04 DG-02')
rule('core.sites core.lots public.users bangunan.legacy_permohonan', 'state district mukim', 'Nama negeri/daerah/mukim',
     'Administrative display name; district is also used for access scope and cannot be recoded without permission review.',
     'DDSA land/GIS; PGN UPI administrative hierarchy (candidate)', 'candidate_ddsa', 'DG-02',
     validation='Add versioned authoritative codes alongside retained labels; distinguish land district, PBT and electoral areas.')
rule('core.lots', 'lot_number lot_type section', 'Rujukan lot tanah',
     'Declared lot identifier/type/section; not independently sufficient to establish cadastral parcel identity.',
     'PGN UPI and DDSA land/GIS (candidate)', 'candidate_gis', 'DG-05', validation='Preserve PT/temporary/old-lot qualifiers; never infer a unique parcel from lot number alone.')
rule('core.complete_cadastral application.application_lot', 'upi', 'Pengenal pasti unik petak tanah',
     'Source parcel identifier; FT/QT/strata variant, authoritative version and validation remain to be confirmed.',
     'PGN UPI guidance; exact variant specification pending', 'candidate_gis', 'DG-05 DG-11', validation='Keep as string including leading zeros; validate by confirmed UPI variant, not a guessed fixed length.')
rule('core.complete_cadastral application.application_lot catalogue.upi_*',
     'negeri daerah mukim seksyen lot norm_daerah norm_mukim norm_seksyen norm_lot kod_negeri kod_daerah kod_mukim kod_seksyen state_code district_code mukim_code code',
     'Kod komponen pentadbiran tanah', 'Cadastral/admin-code component; code-list provenance and validity must be verified.',
     'PGN UPI; DDSA land/GIS (candidate)', 'candidate_gis', 'DG-02 DG-05', validation='Use parent-scoped codes; preserve zeros; verify code source, edition and lengths.')
rule('core.sites', 'longitude latitude', 'Koordinat titik tapak',
     'Site point coordinates in decimal degrees; distinct from boundary centroid and declared coordinate text.',
     'RFC 7946 section 3.1.1; PGN CRS/metadata review', 'technical_alignment', 'DG-07', 'decimal degrees',
     'Propose paired nullability, longitude -180..180, latitude -90..90 and consistency with location; GeoJSON uses longitude then latitude.')
rule('core.sites', 'boundary location', 'Geometri tapak',
     'Working site boundary or point in SRID 4326; source/verification role must remain distinct from legal cadastral authority.',
     'RFC 7946 exchange; PGN metadata; MS 1759 feature classification pending', 'technical_alignment', 'DG-07 DG-08 DG-09')
rule('core.gis_features', 'geom geom_web', 'Geometri lapisan GIS',
     'Replicated feature geometry: geom is geographic 4326; geom_web is derived 3857 display geometry.',
     'RFC 7946 for geographic exchange; PGN metadata/MS 1759 classification pending', 'technical_alignment', 'DG-08 DG-09',
     validation='Retain source CRS/transform provenance; 3857 display area is not a survey-area authority.')
rule('core.gis_features', 'attributes', 'Atribut fitur GIS',
     'Source feature properties in JSONB; per-layer schema and MS 1759 crosswalk are not explicit in this column.',
     'MS 1759 features/attributes; PGN metadata (candidate)', 'candidate_gis', 'DG-08 DG-09 DG-13')
rule('core.gis_layers core.gis_layer_snapshots core.geometry_version core.import_batch',
     'source_url layer_id source source_crs derived_from source_file_name source_sha256 schema_fingerprint started_at finished_at',
     'Metadata sumber dan pemprosesan spatial', 'Partial source/processing lineage; does not establish a complete MGMS metadata record.',
     'PGN MGMS metadata guidance (candidate profile)', 'candidate_gis', 'DG-09')
rule('core.sites', 'boundary_status boundary_confidence boundary_match_tier boundary_checks boundary_verified_at boundary_verified_by',
     'Kualiti dan pengesahan sempadan', 'Local match/verification evidence; confidence is a local indicator, not positional accuracy in metres.',
     'MBSP local quality; PGN metadata quality mapping pending', 'local_extension', 'DG-07 DG-09')
rule('core.sites', 'arcgis_global_id', 'ID fitur ArcGIS', 'External ArcGIS feature reference; not an application ID, cadastral UPI or proof of integration.',
     'External provider identifier; local integration contract', 'local_extension', 'DG-05 DG-09')
rule('core.lots core.sites', 'land_area site_area', 'Keluasan tanah/tapak', 'Declared or imported area paired with a unit; basis and source must distinguish declared, calculated and approved area.',
     'DDSA land/GIS measurement (candidate)', 'candidate_ddsa', 'DG-06', 'paired unit field')
rule('core.lots core.sites application.development_item catalogue.area_unit', 'land_area_unit site_area_unit area_unit code',
     'Kod unit keluasan', 'Area-unit code; current writers use both square_metre and m² for the same physical unit.',
     'MBSP unit contract; relevant DDSA unit element pending', 'local_extension', 'DG-06',
     validation='Propose canonical square_metre/hectare/square_foot with display labels; preserve original and use explicit conversions.')
rule('core.applications', 'id development_case_id application_type_id responsible_department_id workflow_template_id',
     'Identiti dan pemilikan permohonan', 'Internal application identity, case grouping, approved type/department and workflow-template linkage.',
     'ADR-393 local application model; DDSA project metadata candidate only', 'local_extension', 'DG-01 DG-12')
rule('core.applications core.development_cases', 'application_reference external_reference reference',
     'Nombor rujukan permohonan/kes', 'Application or case business reference; external reference has independent namespace and may repeat.',
     'MBSP reference contract; exact DDSA correspondence element pending', 'local_extension', 'DG-12')
rule('core.applications', 'submission_date submission_year', 'Tarikh/tahun permohonan',
     'Current application submission calendar date/year; do not equate legacy receipt or paid-check acceptance without provenance.',
     'DDSA date semantics (candidate); MBSP event definition', 'candidate_ddsa', 'DG-10 DG-12', 'calendar date/year')
rule('core.application_parties', 'role is_primary submitted_snapshot', 'Peranan dan butiran pihak ketika penyerahan',
     'Application-party role and submitted facts snapshot, distinct from mutable party master.',
     'MBSP record/evidence contract; DDSA role crosswalk pending', 'local_extension', 'DG-03 DG-12 DG-13')
rule('core.application_sites core.application_lots', 'application_id site_id lot_id is_primary', 'Hubungan permohonan dengan tapak/lot',
     'Application-level site/lot association; no direct site-to-lot association is present here for multi-site cases.',
     'MBSP relational contract', 'local_extension', 'DG-05 DG-12')
rule('core.application_documents core.applicant_draft_documents core.library_document_versions core.osc_agenda_item_papers airs.review_files',
     'sha256 checksum_sha256 size_bytes revision_number version supersedes_id document_set_hash',
     'Identiti dan versi bukti dokumen', 'File integrity/version identifier or byte count; pin exact revision rather than mutable latest content.',
     'MBSP evidence contract; DDSA document metadata candidate', 'local_extension', 'DG-13')
rule('core.check_payments', 'amount_sen', 'Amaun bayaran dalam sen',
     'Paid-check amount in integer sen; distinct from decimal amounts extracted from historical briefs.',
     'DDSA accounting/finance (candidate); MBSP finance contract pending', 'candidate_ddsa', 'DG-14', 'sen',
     'Propose explicit MYR currency/scale contract, payment authority and reconciliation; do not infer paid status from brief amounts.')
rule('application.payment', 'amount currency reference_no payment_date raw_status', 'Fakta bayaran sumber',
     'Source payment amount/currency/reference/date/status; not proof of live finance settlement.',
     'DDSA accounting/finance (candidate)', 'candidate_ddsa', 'DG-14')
rule('perancang.app_pkm_applications perancang.app_pkm_issues bangunan.legacy_permohonan',
     'plan_fee_amount gdv_amount infra_charge_density_amount infra_charge_floor_area_amount infra_charge_plot_ratio_amount charge_amount pmn_bayaran pmn_bayaran_cagaran',
     'Amaun diisytihar atau diekstrak', 'Decimal monetary value from brief/legacy source; currency, scale, purpose and settlement authority require explicit mapping.',
     'DDSA accounting/finance (candidate)', 'candidate_ddsa', 'DG-14', 'not explicit in column')
rule('perancang.app_pkm_applications', 'developer_company_name developer_ssm_number developer_registered_address developer_operating_address land_owners_text',
     'Butiran pihak dalam brif', 'Source-declared/extracted party facts retained in the PKM extension; reconcile with core roles without overwriting submitted history.',
     'DDSA organisation/address candidates; MBSP source facts', 'candidate_ddsa', 'DG-03 DG-04 DG-12 DG-16')
rule('perancang.app_pkm_applications', 'declared_coordinates_text declared_dun declared_parliament declared_land_area_text',
     'Butiran tapak diisytihar dalam brif', 'Source declaration, distinct from current computed electoral match or verified survey result.',
     'DDSA land/GIS candidate; source assertion', 'candidate_gis', 'DG-07 DG-12 DG-16')
rule('perancang.app_pkm_applications', 'existing_land_use proposed_land_use structure_plan_zoning local_plan_zoning',
     'Guna tanah dan pengezonan', 'Existing/proposed use and plan-specific zoning; plan authority, edition and effective date are required for a controlled crosswalk.',
     'MS 1759 classification candidate; department-approved planning code list', 'candidate_gis', 'DG-08 DG-12')
rule('perancang.app_pkm_applications', 'permission_category permission_type', 'Kategori dan jenis kebenaran merancang',
     'Local planning service classification; not automatically an MS 1759 feature code.',
     'MBSP/Perancang service catalogue; DDSA project candidate', 'local_extension', 'DG-12')
rule('perancang.app_pkm_applications', 'density plot_ratio building_height', 'Ukuran perancangan',
     'Planning measure; density denominator and height datum must be defined; plot ratio is dimensionless.',
     'Department measurement contract; DDSA candidate only', 'local_extension', 'DG-06', 'needs field-specific definition')
rule('perancang.* bangunan.app_pb_applications *_draft_particulars',
     'floor_area gross_floor_area total_floor_area_sqft total_floor_area_sqm unit_floor_area_sqft unit_floor_area_sqm area_sqm open_space_required_sqm open_space_provided_sqm',
     'Keluasan lantai/kemudahan', 'Area measure; suffix units are explicit where supplied, otherwise confirm unit, gross/net basis and aggregate versus per-unit meaning.',
     'DDSA measurement candidate; MBSP department definition', 'local_extension', 'DG-06', 'sqm=m²; sqft=ft²; otherwise unconfirmed')
rule('kejuruteraan.app_pkt_applications', 'existing_level platform_level cut_volume fill_volume slope_gradient',
     'Ukuran kerja tanah', 'Stored earthworks measurement; level datum, volume basis and slope representation are not encoded in field names.',
     'JKEJ approved measurement contract; GIS metadata where spatial', 'local_extension', 'DG-06', 'unconfirmed',
     'Confirm metres plus vertical datum, cubic metres, and slope ratio versus percent before enforcing or converting.')
rule('kejuruteraan.app_pkp_applications', 'catchment_area design_flow_rate drain_width drain_depth drain_reserve detention_volume outfall_location',
     'Ukuran saliran dan titik lepasan', 'Drainage quantity/location; exact units, design basis and structured outfall linkage await departmental confirmation.',
     'JKEJ measurement contract; MS 1759 drainage feature candidate', 'local_extension', 'DG-06 DG-08', 'unconfirmed')
rule('landskap.app_pl_applications', 'open_space_area softscape_area hardscape_area existing_trees retained_trees proposed_trees proposed_species',
     'Keluasan dan inventori landskap', 'Aggregate landscape measures/counts/species text; not individual tree identities or a planting schedule.',
     'JLAND measurement contract; MS 1759 vegetation feature candidate', 'local_extension', 'DG-06 DG-08 DG-15', 'area unconfirmed; trees=count')
rule('core.osc_meetings', 'scheduled_at proposal_cutoff_at paper_cutoff_at', 'Masa mesyuarat dan tarikh tutup',
     'Meeting instant/cutoff; UTC storage and Asia/Kuala_Lumpur display are configured separately.',
     'MBSP instant contract; DDSA date/time candidate', 'local_extension', 'DG-10', 'instant')
rule('application.* catalogue.* core.master_entity core.geometry_version core.source_* core.relationship', '*',
     'Elemen daftar induk/katalog sedia ada', 'Additional local master/import/catalogue structure discovered in metadata; reconcile ownership with operational core before reuse.',
     'Local master-data structure; external-standard mapping not established', 'unreviewed_external', 'DG-17')


def write_csv(name, rows, fields):
    with (OUT / name).open('w', newline='', encoding='utf-8') as f:
        writer = csv.DictWriter(f, fieldnames=fields, extrasaction='ignore')
        writer.writeheader()
        writer.writerows(rows)


def main():
    raw = Path(sys.argv[1]).read_text(encoding='utf-8-sig')
    data = json.loads(raw)
    OUT.mkdir(parents=True, exist_ok=True)
    catalogue = json.loads((OUT / 'ddsa-observations.json').read_text(encoding='utf-8'))
    (OUT / 'schema-snapshot.json').write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
    constraints = {}
    for c in data['constraints']:
        constraints.setdefault((c['table_schema'], c['table_name']), []).append(c['definition'])
    spatial = {}
    for c in data['geometry_columns']:
        spatial[(c['f_table_schema'], c['f_table_name'], c['f_geometry_column'])] = f"{c['type']}; SRID {c['srid']}; dimensions {c['coord_dimension']}"
    rows = []
    mapping_rows = []
    for c in data['columns']:
        key = (c['table_schema'], c['table_name'])
        table = '.'.join(key)
        field = c['column_name']
        matches = [r for r in RULES if any(fnmatch.fnmatchcase(table, t) for t in r['tables']) and any(fnmatch.fnmatchcase(field, p) for p in r['fields'])]
        # Specific mappings precede the broad imported/master-data fallback.
        r = matches[0] if matches else {}
        mapped = bool(r) and r['mapping_status'] != 'unreviewed_external'
        technical = field == 'id' or field.endswith('_id') or field in ('created_at', 'updated_at', 'deleted_at')
        status = r.get('mapping_status', 'technical_local' if technical else 'unreviewed')
        row = dict(schema=c['table_schema'], table=c['table_name'], field=field,
                   label_ms=r.get('label_ms', field.replace('_', ' ') + ' [label pending review]'),
                   aliases=field, definition=r.get('definition', c['description'] or 'Business definition not yet reviewed; infer no official meaning from field name.'),
                   definition_status='proposed_review_definition' if r else ('database_comment' if c['description'] else 'pending'),
                   pg_type=c['data_type'], pg_udt=c['udt_name'], max_length=c['character_maximum_length'],
                   precision=c['numeric_precision'], scale=c['numeric_scale'], nullable=c['is_nullable'], default=c['column_default'],
                   geometry=spatial.get((*key, field), ''), unit=r.get('unit', ''),
                   standard_reference=r.get('reference', 'Internal technical field; applicability pending' if technical else 'Not mapped'),
                   mapping_status=status, official_element_id='', official_format='',
                   proposed_validation=r.get('proposed_validation', ''),
                   owner_proposed={'core':'BTM/shared-core owner','perancang':'Perancang','bangunan':'Jabatan Bangunan','kejuruteraan':'JKEJ','landskap':'JLAND','airs':'AIRS review owner','public':'BTM/identity owner'}.get(c['table_schema'], 'BTM/source-system custodian'),
                   sensitivity='Pending owner classification; may contain personal, financial or security information',
                   gaps=r.get('gap', 'DG-01'),
                   database_comment=c['description'],
                   evidence='schema-snapshot.json; constraints.csv; review.md source references',
                   rationale='Cross-department consistency and controlled exchange; official catalogue match requires verification',
                   table_constraints=' | '.join(constraints.get(key, [])))
        observed = []
        if field == 'name' and table in ('core.parties','public.users','airs.users','application.party'):
            observed = ['22'] if table.endswith('users') else ['22','4210']
        elif field in ('registration_number','registration_no') and table in ('core.parties','application.party'):
            observed = ['1','4208']
        elif field == 'developer_company_name' and table == 'perancang.app_pkm_applications':
            observed = ['4210']
        elif field == 'developer_ssm_number' and table == 'perancang.app_pkm_applications':
            observed = ['4208']
        elif field == 'state' and table in ('core.sites','core.lots'):
            observed = ['4541']
        elif field == 'phone' and table == 'core.parties':
            observed = ['43']
        if observed:
            refs = [e for e in catalogue['entries'] if e['portal_element_id'] in observed]
            row['official_element_id'] = '; '.join('DDSA portal element '+e['portal_element_id'] for e in refs)
            row['official_format'] = '; '.join(e['element']+': '+e['observed_size'] for e in refs)
            row['standard_reference'] += '; verified reference detail in ddsa-observations.json (conditional applicability; not compliance)'
        rows.append(row)
        if mapped:
            mapping_rows.append({k: row[k] for k in ('schema','table','field','label_ms','definition','standard_reference','mapping_status','official_element_id','official_format','unit','proposed_validation','gaps')})
    assert len(rows) == len({(r['schema'],r['table'],r['field']) for r in rows})
    assert all(r['mapping_status'] != 'compliant' for r in rows)
    write_csv('data-dictionary.csv', rows, list(rows[0]))
    write_csv('standards-mapping.csv', mapping_rows, list(mapping_rows[0]))
    write_csv('constraints.csv', data['constraints'], ['table_schema','table_name','constraint_name','constraint_type','definition'])
    write_csv('indexes.csv', data['indexes'], ['table_schema','table_name','indexname','indexdef'])
    counts = Counter(r['schema'] for r in rows)
    included = {(r['schema'],r['table']) for r in rows}
    exclusions = [dict(**r, reason='Historical archive; table inventory only, columns and values not reviewed') for r in data['available_relations'] if (r['table_schema'],r['table_name']) not in included]
    write_csv('excluded-tables.csv', exclusions, ['table_schema','table_name','reason'])
    summary = dict(review_date=data['review_date'], tables=len(included), columns=len(rows), proposed_mapped_fields=len(mapping_rows),
                   mapping_status_counts=dict(Counter(r['mapping_status'] for r in rows)),
                   schemas={s:dict(tables=len({r['table'] for r in rows if r['schema']==s}),columns=n) for s,n in sorted(counts.items())},
                   excluded_tables=len(exclusions), database_column_comments=sum(bool(c['description']) for c in data['columns']),
                   ddsa_catalogue_entries_observed=len(catalogue['entries']),
                   fields_with_observed_ddsa_references=sum(bool(r['official_element_id']) for r in rows),
                   business_rows_read=0,
                   snapshot_sha256=hashlib.sha256((OUT/'schema-snapshot.json').read_bytes()).hexdigest())
    (OUT/'coverage.json').write_text(json.dumps(summary,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(summary,indent=2))


if __name__ == '__main__':
    main()
