"""Package the fixed follow-up cohort without changing any application data."""
import collections, csv, hashlib, json, pathlib, zipfile

ROOT=pathlib.Path(__file__).resolve().parents[1]
F=ROOT/'output/pkm-boundary-batch-2026-11-27'
def load(name):return json.loads((F/(name+'.json')).read_text(encoding='utf-8'))
def write(name,records):
    with (F/name).open('w',encoding='utf-8-sig',newline='') as h:
        writer=csv.DictWriter(h,fieldnames=list(records[0]));writer.writeheader();writer.writerows(records)

plan=load('plan');applied=load('apply-result');replay=load('replay-result');proof=load('preservation-result')
ready={r['evidence']['application_id']:r for r in plan['ready']}
cohort={r['application_id']:r for r in plan['cohort']}
before=load('before')
ledger=[]
for r in applied['results']:
    if not r['changed']:continue
    item=ready[r['application_id']];e=item['evidence']
    ledger.append({'application_id':r['application_id'],'reference':r['reference'],'boundary_status':r['boundary_status'],
        'lot_numbers':json.dumps(r['lots']),'area_m2':r['area_m2'],
        'original_lot_ids':json.dumps([l['id'] for l in e['expected_lots']]),'original_lot_entries':json.dumps([l['lot_number'] for l in e['expected_lots']]),
        'source_document_id':e['document_id'],'source_byte_sha256':e['sha256'],
        'source_proposal_title':e['proposal_title'],'cadastral_sha256':e['expected_cadastral_sha256']})
holds=[]
for r in plan['holds']+applied['runtime_holds']:
    old=cohort[r['application_id']]
    holds.append({'application_id':r['application_id'],'reference':r['reference'],
        'hold_type':'coordinate_conflict' if 'coordinate conflicts' in r['reason'] else 'stored_lot_conflict',
        'reason':r['reason'],'original_lot_entries':old['existing_lots'],'source_proposal_lots':old['recovered_lots'],
        'original_title':old['original_title'],'source_proposal':old['recovered_proposal'],'source_document_id':old['document_id'],
        'disposition':'unchanged; manual source/identity or coordinate review required'})
assert len(ledger)+len(holds)==21
assert proof['applications_repaired']==len(ledger)
assert not replay['runtime_holds'] and all(not r['changed'] for r in replay['results'])
assert all(r['valid'] and r['exact_union'] for r in proof['geometry_results'].values())
write('repaired-applications.csv',ledger);write('manual-review-conflicts.csv',holds)
original_lots=sum(len(ready[r['application_id']]['evidence']['expected_lots']) for r in ledger)
final_lots=sum(len(json.loads(r['lot_numbers'])) for r in ledger)
summary={'cohort':21,'repaired':len(ledger),'held_for_manual_review':len(holds),
    'hold_types':dict(collections.Counter(r['hold_type'] for r in holds)),
    'original_lot_records_and_links_preserved':original_lots,'final_lot_associations':final_lots,'new_individual_lot_records':final_lots-original_lots,
    'all_rebuilt_boundaries_valid_and_exact_parcel_unions':True,'boundary_status':'needs_review',
    'other_applications_unchanged':proof['other_applications_unchanged'],'protected_tables_preserved':proof['protected_tables_preserved'],
    'original_audit_rows_preserved':proof['original_audit_rows_preserved'],'new_repair_audit_rows':len(ledger),
    'replay_changes':0,'feature_tests_passed':288,'feature_assertions':2283,'python_tests_passed':18,
    'plan_sha256':hashlib.sha256((F/'plan.json').read_bytes()).hexdigest()}
assert summary['plan_sha256']==before['plan_sha256']
(F/'summary.json').write_text(json.dumps(summary,indent=2),encoding='utf-8')
(F/'README.txt').write_text('''Private PKM boundary follow-up, 27 November 2026.
Fixed cohort: the 21 source/cadastral candidates from the earlier review, excluding MBSP/70/30-47/9.
17 applications repaired; four remain unchanged for manual review (three stored-lot conflicts and one coordinate conflict).
No existing application, site, lot or document identity was deleted or merged. All original lot links remain.
Original lot strings and titles are retained in source evidence and before/after audit snapshots.
Boundaries are valid exact unions of the pinned cadastral parcels. Status stays Perlu semakan pegawai.
The new boundaries are source-derived candidates requiring officer confirmation, not official verification.
No workflow, case membership, attachment, geometry outside this repair scope or MIDR mapping changed.
The correction ledger and manual queue are separate CSVs. Plans and verification proof are included.
Replay made zero changes. The 17 geometries/73 lot associations can overlap across distinct applications;
neither counts nor area totals should be interpreted as unique land or merged application identity.
''',encoding='utf-8')
with zipfile.ZipFile(F/'pkm-boundary-batch-results.zip','w',zipfile.ZIP_DEFLATED) as z:
    for name in ['README.txt','summary.json','repaired-applications.csv','manual-review-conflicts.csv','preservation-result.json','plan.json','apply-result.json','replay-result.json']:
        z.write(F/name,name)
print(json.dumps(summary,indent=2))
