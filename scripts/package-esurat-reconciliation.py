"""Package private before/after reconciliation results, without source credentials."""
import collections,csv,json,pathlib,zipfile
F=pathlib.Path(__file__).resolve().parents[1]/'output/esurat-reconciliation-2026-11-27'
def read(name):return json.loads((F/name).read_text(encoding='utf-8'))
def lines(name):
 with (F/name).open(encoding='utf-8') as h:
  for line in h:yield json.loads(line)
def safe(value):
 value=str(value or '')
 return "'"+value if value.startswith(('=','+','-','@')) else value
plan=read('applied-plan.json');result=read('apply-result.json');preservation=read('preservation-result.json')
before={a['id']:a for a in lines('local_applications.jsonl')};after={a['id']:a for a in lines('after-applications.jsonl')}
with (F/'resolved-master-files.csv').open('w',encoding='utf-8-sig',newline='') as h:
 w=csv.writer(h);w.writerow(['iNDECS','department','raw_reference_preserved','previous_master_file','resolved_master_file','volume','plan_enclosure','source_kind','source_table','source_row_id','registry_corroborations','document_id'])
 for p in plan['patches']:
  a=before[p['application_id']];e=p['evidence'];v=p['after']
  w.writerow([a['application_reference'],a['responsible_department_id'],safe(a['external_reference']),p['before']['base_file_reference'],v['base_file_reference'],v['file_volume_code'],v['plan_enclosure_no'],e['kind'],e.get('source'),e.get('source_id'),len(e.get('registry_rows',[])),e.get('document_id')])
with (F/'grouped-site-components.csv').open('w',encoding='utf-8-sig',newline='') as h:
 w=csv.writer(h);w.writerow(['case_reference','member_count','new_links','master_files','iNDECS_references','district','mukim','section','lot_types','lot_numbers'])
 for g in plan['case_groups']:
  members=[after[x] for x in g['members']]
  lot_keys=[json.loads(key) for key in json.loads(g['site_signature'])]
  w.writerow([members[0]['case_reference'],len(members),sum(v['case'] is None for v in g['members'].values()),'; '.join(sorted({a['base_file_reference'] or 'Unresolved' for a in members})),'; '.join(a['application_reference'] for a in members),
   '; '.join(sorted({k['district'] for k in lot_keys})), '; '.join(sorted({k['mukim'] for k in lot_keys})),
   '; '.join(sorted({k['section'] for k in lot_keys})), '; '.join(sorted({k['lot_type'] for k in lot_keys})),
   '; '.join(sorted({k['lot_number'] for k in lot_keys}))])
with (F/'review-holds.csv').open('w',encoding='utf-8-sig',newline='') as h:
 w=csv.writer(h);w.writerow(['reason','iNDECS_references','current_master_files','candidate_references'])
 for hold in plan['holds']:
  ids=hold.get('application_ids') or [hold['application_id']]
  w.writerow([hold['reason'],'; '.join(before[x]['application_reference'] for x in ids),'; '.join(sorted({after[x]['base_file_reference'] or 'Unresolved' for x in ids})),'; '.join(hold.get('candidates',[]))])
summary={'source':'E-Surat Oracle read-only snapshot and original application-bound evidence',**result['result'],
 'missing_references_before':sum(a['base_file_reference'] is None for a in before.values()),
 'missing_references_filled':sum(p['before']['base_file_reference'] is None for p in plan['patches']),
 'osc_references_refined_to_department':sum(p['before']['base_file_reference'] is not None and p['before']['base_file_reference']!=p['after']['base_file_reference'] for p in plan['patches']),
 'missing_references_after':sum(a['base_file_reference'] is None for a in after.values()),
 'unresolved_project_references':sum(a['base_file_reference'] is None for a in after.values())-plan['dispositions'].get('general_registry_excluded',0),
 'same_site_components_processed':len(plan['case_groups']), 'hold_reasons':dict(collections.Counter(h['reason'] for h in plan['holds'])),
 'general_registry_files_excluded':plan['dispositions'].get('general_registry_excluded',0),'registry_corroborated_corrections':sum(bool(p['evidence'].get('registry_rows')) for p in plan['patches']),
 'attachment_backed_corrections':sum(bool(p['evidence'].get('document_id')) for p in plan['patches']),
 'preservation':preservation,'source_manifest_sha256':plan['source_manifest_sha256'],'plan_sha256':result['plan_sha256']}
(F/'result-summary.json').write_text(json.dumps(summary,indent=2),encoding='utf-8')
(F/'README.txt').write_text('''E-Surat file and site reconciliation 27 November 2026

Only derived master-file anatomy and previously unassigned case links were changed.
Raw/generated references, ULIDs, statuses, stages, site/lot/document links, original
cases, history and original audits are preserved. No application identities were merged.

resolved-master-files.csv: each applied correction and its source lineage.
grouped-site-components.csv: declared complete-lot groups and actual case references.
review-holds.csv: ambiguous, unsupported or conflicting source/case evidence.

Shared lot sets are corroborated with file/source references. They are not a cadastral
boundary certification. General DDMS registry folders remain excluded. Existing cases
were never overwritten. Oracle and source attachments were read only.
''',encoding='utf-8')
with zipfile.ZipFile(F/'esurat-reconciliation-results.zip','w',zipfile.ZIP_DEFLATED) as z:
 for name in ['README.txt','result-summary.json','resolved-master-files.csv','grouped-site-components.csv','review-holds.csv','preservation-result.json']:
  z.write(F/name,arcname=name)
print(json.dumps(summary,indent=2))
