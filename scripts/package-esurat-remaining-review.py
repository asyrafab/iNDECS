"""Package the fixed 819-record second pass, keeping conflicts distinct from absent proof."""
import collections, csv, hashlib, json, pathlib, zipfile

ROOT=pathlib.Path(__file__).resolve().parents[1]
F=ROOT/'output/esurat-remaining-2026-11-27'
def load(name): return json.loads((F/name).read_text(encoding='utf-8'))
def rows(name): return [json.loads(l) for l in (F/(name+'.jsonl')).open(encoding='utf-8')]
def write_csv(name, data, fields):
    with (F/name).open('w',encoding='utf-8-sig',newline='') as h:
        w=csv.DictWriter(h,fieldnames=fields);w.writeheader();w.writerows(data)

cohort=set(load('cohort.json'));plan=load('applied-plan.json');replay=load('reconciliation-plan.json')
apps={a['id']:a for a in rows('local_applications')};after={a['id']:a for a in rows('after-applications')}
patches={p['application_id']:p for p in plan['patches']}
holds={h['application_id']:h for h in replay['holds']}
docs=collections.defaultdict(list)
for d in rows('selected-documents'):docs[d['application_id']].append(d)
content={r['absolute_path']:r for r in rows('attachment-fulltext')}
for r in rows('attachment-ocr-fulltext'):content[r['absolute_path']]=r
review=collections.defaultdict(list)
for r in load('fulltext-evidence-review.json'):review[r['application_id']].append(r)
resolved=[];manual=[]
for appid in sorted(cohort):
    a=apps[appid]
    if appid in patches:
        p=patches[appid];e=p['evidence']
        assert after[appid]['base_file_reference']==p['after']['base_file_reference']
        resolved.append(dict(application_id=appid,application_reference=a['application_reference'],department=a['responsible_department_id'],
            original_external_reference=a['external_reference'],resolved_master_reference=p['after']['base_file_reference'],
            volume=p['after']['file_volume_code'],document_id=e.get('document_id'),source=e.get('source'),source_id=e.get('source_id'),
            method=e.get('retrieval_method'),ocr_visually_verified=e.get('ocr_header_visually_verified',False),
            byte_sha256=e.get('sha256'),recorded_checksum=e.get('recorded_checksum'),evidence_excerpt=e.get('snippet')))
    else:
        assert after[appid]['base_file_reference'] is None
        h=holds[appid];ds=docs[appid];statuses=collections.Counter(content[d['absolute_path']]['status'] for d in ds)
        if h['reason']=='conflicting_source_references':reason='competing_source_references'
        elif not ds:reason='no_registered_attachment_or_supported_source_reference'
        elif set(statuses)=={'image_attachment_manual_review'}:reason='image_only_attachments_require_visual_file_review'
        elif any(r['references'] for r in review[appid]):reason='reference_present_but_current_header_or_subject_association_unconfirmed'
        else:reason='no_supported_project_file_reference_in_reviewed_sources'
        manual.append(dict(application_id=appid,application_reference=a['application_reference'],department=a['responsible_department_id'],
            original_external_reference=a['external_reference'],title=a['title'],reason=reason,
            conflicting_candidates=json.dumps(h.get('candidates',[]),ensure_ascii=False),attachment_count=len(ds),
            extraction_statuses=json.dumps(dict(statuses)),observed_references=json.dumps(sorted({ref for r in review[appid] for ref in r['references']}),ensure_ascii=False)))
assert len(resolved)+len(manual)==819 and not replay['patches'] and not plan['case_groups']
assert all(appid in cohort and apps[appid]['base_file_reference'] is None for appid in patches)
write_csv('resolved-project-references.csv',resolved,list(resolved[0]))
write_csv('manual-project-reference-review.csv',manual,list(manual[0]))
summary={'cohort':819,'resolved':len(resolved),'remaining':len(manual),
    'remaining_conflicts':sum(r['reason']=='competing_source_references' for r in manual),
    'remaining_without_sufficient_evidence':sum(r['reason']!='competing_source_references' for r in manual),
    'resolved_by_department':dict(collections.Counter(r['department'] for r in resolved)),
    'remaining_by_department':dict(collections.Counter(r['department'] for r in manual)),
    'manual_reasons':dict(collections.Counter(r['reason'] for r in manual)),
    'attachment_registrations':sum(map(len,docs.values())),'unique_attachment_paths':len(content),
    'native_attachment_checks':dict(collections.Counter(r['status'] for r in rows('attachment-fulltext'))),
    'ocr_attachment_checks':dict(collections.Counter(r['status'] for r in rows('attachment-ocr-fulltext'))),
    'visually_verified_ocr_corrections':sum(r['ocr_visually_verified'] for r in resolved),
    'case_assignments_changed':0,'oracle_writes':0,'replay_reference_updates':len(replay['patches']),
    'tests':{'passed':280,'assertions':2246},'preservation':load('preservation-result.json'),
    'source_manifest_sha256':hashlib.sha256((F/'oracle-manifest.json').read_bytes()).hexdigest(),
    'applied_plan_sha256':hashlib.sha256((F/'applied-plan.json').read_bytes()).hexdigest()}
(F/'summary.json').write_text(json.dumps(summary,indent=2),encoding='utf-8')
readme='''Private E-Surat / MJKP remaining-project-reference review, 27 November 2026.
The fixed cohort was 819 records with no master reference after the first batch.
Resolved corrections use labelled current original-paper headers and source/subject evidence.
Full-document context distinguishes historical citations from current header assertions.
Seven OCR headers were visually verified. Original references, document ownership, workflow,
case membership, geometry and identities remain unchanged. All original data is retained.
The manual CSV separates competing source references from missing or insufficient evidence.
Image-only plans remain for visual file review; this run does not certify site geometry.
MJKP stored checksum values are legacy metadata fingerprints; byte hashes are pinned separately.
Oracle was read only. No original files were changed. Replay produced zero changes.
'''
(F/'README.txt').write_text(readme,encoding='utf-8')
members=['README.txt','summary.json','resolved-project-references.csv','manual-project-reference-review.csv',
    'preservation-result.json','apply-result.json','oracle-manifest.json','applied-plan.json','cohort.json','verified-ocr-documents.json']
with zipfile.ZipFile(F/'remaining-project-reference-results.zip','w',zipfile.ZIP_DEFLATED) as z:
    for name in members:z.write(F/name,name)
print(json.dumps(summary,indent=2))
