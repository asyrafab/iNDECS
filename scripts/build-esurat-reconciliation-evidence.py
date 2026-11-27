"""Build private, application-bound E-Surat evidence. No database writes or fuzzy matching."""
import collections,hashlib,json,pathlib,re,sys
ROOT=pathlib.Path(__file__).resolve().parents[1];F=ROOT/(sys.argv[1] if len(sys.argv)>1 else 'output/esurat-reconciliation-2026-11-27')
def rows(name):
    with (F/(name+'.jsonl')).open(encoding='utf-8') as h:
        for line in h:yield json.loads(line)
def basename(value):return pathlib.PurePosixPath(str(value or '').replace('\\','/')).name.lower()
apps={a['id']:a for a in rows('local_applications')};facts=collections.defaultdict(list);lots=collections.defaultdict(list)
def add(appid,value,kind,**source):
    if value and str(value).strip():facts[appid].append(dict(raw=str(value),kind=kind,**source))
for a in apps.values():add(a['id'],a.get('external_reference'),'external',source='core.applications',source_id=a['id'])
for p in rows('local_pkm'):
    add(p['application_id'],p.get('legacy_no_fail'),'native_file',source='perancang.app_pkm_applications',field='legacy_no_fail')
    add(p['application_id'],p.get('osc_reference'),'osc',source='perancang.app_pkm_applications',field='osc_reference')
for b in rows('local_building'):add(b['application_id'],b.get('file_reference'),'native_file',source='bangunan.app_pb_legacy_records',source_hash=b.get('source_hash'))
for a in rows('local_import_audits'):
    payload=a['after_values'];payload=json.loads(payload) if isinstance(payload,str) else payload
    for field in ['department_file_ref','file_reference']:add(a['auditable_id'],payload.get(field),'import_department',source='core.audit_logs',source_id=a['id'],field=field)
    add(a['auditable_id'],payload.get('osc_file_ref'),'osc',source='core.audit_logs',source_id=a['id'])
for m in rows('local_minutes'):
    if m.get('application_id'):
        add(m['application_id'],m.get('department_file_ref'),'minute_department',source='core.osc_minute_decisions',source_id=m['id'])
        add(m['application_id'],m.get('osc_file_ref'),'osc',source='core.osc_minute_decisions',source_id=m['id'])
for l in rows('local_lots'):lots[l['application_id']].append(l)
docs=list(rows('local_documents'));aliases={};agency_alias={}
for line in (ROOT/'output/osc-papers/phase1_manifest.jsonl').open(encoding='utf-8'):
    record=json.loads(line)
    if record.get('local_attachment_path') and record.get('lampiran'):
        aliases[basename(record['local_attachment_path'])]=basename(record['lampiran'])
for line in (ROOT/'output/agency-clearances/phase6_clearances.jsonl').open(encoding='utf-8'):
    record=json.loads(line);agency_alias[basename(record.get('local_pdf_rel'))]=record
names={aliases.get(basename(d['storage_path']),basename(d['storage_path'])) for d in docs};oracle=collections.defaultdict(list)
letters=collections.defaultdict(list)

for table,field in [('meeting_fail','NAMA'),('surat_fail','NAMA'),('meeting_old','DOKUMEN')]:
    for r in rows(table):
        name=basename(r.get(field))
        if table=='surat_fail':letters[str(r.get('SURAT_ID'))].append(dict(table='SURAT_FAIL',id=r['ID'],path=r.get(field),file=None))
        if name in names:oracle[name].append(dict(table=table.upper(),id=r['ID'],path=r.get(field),file=r.get('NO_FAIL') if table=='meeting_fail' else None))
content={}
for line in (ROOT/'output/site-review-2026-11-27/full-review/attachment-content-review.jsonl').open(encoding='utf-8'):
    r=json.loads(line);content[basename(r.get('absolute_path'))]=r
usage=collections.Counter(d['storage_path'] for d in docs)
for d in docs:
    if not d['is_current'] or not d['storage_path'].startswith(('osc-papers://','surat-agensi://','bantahan://','jkppp://')):continue
    name=basename(d['storage_path']);sources=oracle.get(aliases.get(name,name),[]);e=content.get(name)
    agency=agency_alias.get(name)
    if agency and agency.get('application_id')==d['application_id']:
        sources=letters.get(str(agency.get('surat_pk')),[])
    if not sources or not e or e['status'] not in ['text_extracted','ocr_text_extracted']:continue
    # Shared containers never supply a replacement master-file assertion.
    unique_source=len({(s['table'],s['id']) for s in sources})==1 and usage[d['storage_path']]==1
    for source in sources:
        add(d['application_id'],source.get('file'),'oracle_file' if unique_source else 'related',source=source['table'],source_id=source['id'],document_id=d['id'],sha256=e.get('sha256'))
    for ref,snippet in e['references'].items():
        text=re.sub(r'\s+',' ',snippet.upper());valid=lots[d['application_id']]
        corroborated=bool(valid) and all(str(l.get('lot_number') or '').strip() not in ['', '-', '0'] and re.search(r'(?<!\d)'+re.escape(str(l['lot_number']).strip())+r'(?!\d)',text) for l in valid)
        if corroborated:
            district=str(valid[0].get('district') or '').upper();mukim=str(valid[0].get('mukim') or '').upper()
            corroborated=bool(district and mukim and district in text and mukim in text)
        add(d['application_id'],ref,'header' if unique_source and corroborated else 'related',source=sources[0]['table'],source_id=sources[0]['id'],document_id=d['id'],sha256=e.get('sha256'),site_corroborated=corroborated,source_container_unique=unique_source,snippet=snippet)
manifest_sha=hashlib.sha256((F/'oracle-manifest.json').read_bytes()).hexdigest()
with (F/'evidence.jsonl').open('w',encoding='utf-8',newline='\n') as h:
    for appid in sorted(apps):
        source_fields=['external_reference','application_reference','application_type_id','responsible_department_id','title','description','submission_date','submission_year','current_stage','current_status','row_version','canonical_application_id']
        lot_fields=['id','state','district','mukim','section','lot_type','lot_number']
        source_lots=sorted([{k:row.get(k) for k in lot_fields} for row in lots[appid]],key=lambda r:r['id'])
        h.write(json.dumps({'application_id':appid,'oracle_manifest_sha256':manifest_sha,'source_application':{k:apps[appid].get(k) for k in source_fields},'source_lots':source_lots,'evidence':facts[appid]},ensure_ascii=False)+'\n')
print(json.dumps({'applications':len(apps),'evidence_items':sum(map(len,facts.values())),'oracle_attachment_filename_matches':len(oracle),'evidence_kinds':dict(collections.Counter(e['kind'] for es in facts.values() for e in es))},indent=2))
