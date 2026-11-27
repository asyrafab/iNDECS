"""Augment the fixed cohort with owned, subject-corroborated original paper headers."""
import collections, hashlib, json, pathlib, re

ROOT=pathlib.Path(__file__).resolve().parents[1]
F=ROOT/'output/esurat-remaining-2026-11-27'
def rows(name): return [json.loads(l) for l in (F/(name+'.jsonl')).open(encoding='utf-8')]
def norm(s): return re.sub(r'[^A-Z0-9]','',str(s or '').upper())
def basename(s): return pathlib.PurePosixPath(str(s or '').replace('\\','/')).name.lower()
apps={a['id']:a for a in rows('local_applications')}
cohort=set(json.loads((F/'cohort.json').read_text()))
evidence={r['application_id']:r for r in rows('evidence')}
docs=rows('local_documents');usage=collections.Counter(d['storage_path'] for d in docs)
texts={r['absolute_path']:r for r in rows('attachment-fulltext')}
for r in rows('attachment-ocr-fulltext'):texts[r['absolute_path']]=r
verified_ocr=set(json.loads((F/'verified-ocr-documents.json').read_text(encoding='utf-8'))) if (F/'verified-ocr-documents.json').exists() else set()
lots=collections.defaultdict(list)
for l in rows('local_lots'): lots[l['application_id']].append(l)
pkm={p['application_id']:p for p in rows('local_pkm')}
aliases={}
for filename in ['output/osc-papers/phase1_manifest.jsonl','output/jkppp-landskap/phase2_manifest.jsonl','output/bantahan-hearings/phase3_manifest.jsonl']:
    for line in (ROOT/filename).open(encoding='utf-8'):
        r=json.loads(line)
        if r.get('local_attachment_path') and r.get('lampiran'):
            aliases[basename(r['local_attachment_path'])]=(r['source_table'],str(r['source_id']),r['lampiran'])
oracle={}
meeting_files=collections.defaultdict(list)
for r in rows('meeting_fail'):meeting_files[str(r.get('MEETING_ID'))].append(r)
for table,field in [('meeting_fail','NAMA'),('meeting_old','DOKUMEN'),('meeting','NAMA')]:
    for r in rows(table): oracle[(table.upper(),str(r['ID']))]=r
pattern=re.compile(r'(?:MBSP|MPSP)\s*/\s*(70|71|40|45|50)\s*/\s*\d+\s*[-\u2013\u2014\u2212]\s*\d+\s*/\s*\d+(?=$|[\s.(,/]|B\.\s*\d)(?:\s*(?:B\.|BAH\.|JLD\.|JIL\.)\s*\d+)?',re.I)
own={'JPBD':{'70','71'},'JBANG':{'40'},'JLAND':{'45'},'JKEJ':{'50'}}
report=[]
for d in rows('selected-documents'):
    a=apps[d['application_id']];r=texts[d['absolute_path']];text=r.get('text','');ls=lots[a['id']]
    matches=[m for m in pattern.finditer(text) if m[1] in own.get(a['responsible_department_id'],set())]
    if not matches or not d['is_current']: continue
    title=norm(a['title']);normal_text=norm(text)
    fragments=[title[:100]] if len(title)>=100 else []
    fragments += [title[i:i+120] for i in range(0,max(0,len(title)-119),40)]
    title_fragment=next((part for part in fragments if part in normal_text),None)
    title_ok=bool(title_fragment)
    lot_ok=bool(ls) and all(str(l.get('lot_number') or '') not in ['', '-', '0'] and re.search(r'(?<!\d)'+re.escape(str(l['lot_number']))+r'(?!\d)',text) for l in ls)
    district_ok=bool(ls) and str(ls[0].get('district') or '').upper() in re.sub(r'\s+',' ',text.upper()) and bool(ls[0].get('district'))
    # A current labelled header is required. Other own-department assertions in
    # that same source are also supplied, so conflicting folders stay unresolved.
    labelled_matches=[m for m in matches if re.search(r'(?:NO\.?\s*(?:RUJ(?:UKAN)?|FAIL)|RUJUKAN\s*KAMI)\s*[:.()\d\s]*(?:DLM\.?)?\s*$',text[max(0,m.start()-80):m.start()],re.I)  ]
    labelled=bool(labelled_matches)
    source=None
    if d['storage_path'].startswith('mjkp://doc/'):
        p=pkm.get(a['id'],{});payload=p.get('legacy_payload') or {};payload=json.loads(payload) if isinstance(payload,str) else payload
        if basename(payload.get('doc'))==basename(d['storage_path']):
            source={'source':'MJKP','source_id':p.get('legacy_mjkp_id'),'source_field':'doc','source_path':d['absolute_path']}
    else:
        alias=aliases.get(basename(d['storage_path']))
        if alias:
            table,key,path=alias;record=oracle.get((table,key),{})
            field='DOKUMEN' if table=='MEETING_OLD' else 'NAMA'
            if table=='MEETING':
                matched=[r for r in meeting_files[key] if basename(r.get('NAMA'))==basename(path)]
                if not matched:
                    matched=[r for group in meeting_files.values() for r in group if basename(r.get('NAMA'))==basename(path)]
                if len(matched)==1:table='MEETING_FAIL';record=matched[0];key=str(record['ID'])
            if basename(record.get(field))==basename(path):
                source={'source':table,'source_id':key,'oracle_path':path}
    unique=usage[d['storage_path']]==1
    eligible=bool(source and unique and labelled and title_ok and (lot_ok and district_ok or not ls))
    ocr_pending=r.get('method')=='local_tesseract_msa_eng' and d['id'] not in verified_ocr
    qualifies=eligible
    eligible=eligible and not ocr_pending
    report.append({'qualifies_except_ocr':qualifies,'ocr_pending':ocr_pending,'application_id':a['id'],'document_id':d['id'],'eligible':eligible,'labelled_header':labelled,'exact_title':title_ok,'complete_lot_numbers':lot_ok,'district':district_ok,'source_owned':bool(source),'unique_container':unique,'references':list(dict.fromkeys(m.group() for m in matches))})
    # Full native context can disprove an excerpt's header classification even
    # when the source container cannot authorise a new reference.
    if not ocr_pending:
        current_keys={re.sub(r'(?:BAH|JLD|JIL|B)\d+$','',norm(m.group()).replace('MPSP','MBSP')) for m in labelled_matches}
        for previous in evidence[a['id']]['evidence']:
            if previous['kind']=='header' and previous.get('document_id')==d['id'] and norm(previous['raw']).replace('MPSP','MBSP') not in current_keys:
                previous['kind']='related'
                previous['context_review']='historical_citation_not_current_labelled_header'
    if not eligible: continue
    for previous in evidence[a['id']]['evidence']:
        if previous['kind']=='header' and previous.get('document_id')==d['id']:previous['kind']='related'
    for m in matches:
        fact={'kind':'owned_header' if m in labelled_matches else 'related','raw':m.group(),'document_id':d['id'],'sha256':r['sha256'],'retrieval_method':r.get('method'),'ocr_header_visually_verified':d['id'] in verified_ocr,'recorded_checksum':d['checksum_sha256'],'storage_path':d['storage_path'],
              'checksum_namespace':'mjkp_metadata_fingerprint' if d['storage_path'].startswith('mjkp://') else 'sha256',
              'source_container_unique':True,'subject_corroborated':True,'subject_evidence':{'exact_title_fragment':title_fragment,'lot_numbers':[l['lot_number'] for l in ls],'district':ls[0]['district'] if ls else None},
              'snippet':text[max(0,m.start()-100):m.end()+150],**source}
        evidence[a['id']]['evidence'].append(fact)
(F/'fulltext-evidence-review.json').write_text(json.dumps(report,indent=2,ensure_ascii=False),encoding='utf-8')
with (F/'evidence.jsonl').open('w',encoding='utf-8',newline='\n') as h:
    for i in sorted(cohort):h.write(json.dumps(evidence[i],ensure_ascii=False)+'\n')
print(json.dumps({'eligible_documents':sum(r['eligible'] for r in report),'eligible_applications':len({r['application_id'] for r in report if r['eligible']}),'reviewed_with_own_references':len(report)}))
