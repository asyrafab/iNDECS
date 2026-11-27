"""Read-only source review for PKM records whose titles supplied no cadastral lots."""
import collections, concurrent.futures, hashlib, importlib.util, json, pathlib, re, sys

ROOT=pathlib.Path(__file__).resolve().parents[1];sys.path.insert(0,str(ROOT))
from scripts.osc.extract_phase1_papers import extract_location_and_lots
spec=importlib.util.spec_from_file_location('attachment_reader',ROOT/'scripts/recheck-esurat-remaining-attachments.py')
reader=importlib.util.module_from_spec(spec);spec.loader.exec_module(reader)
F=ROOT/'output/boundary-extraction-review-2026-11-27'
def rows(name):return [json.loads(l) for l in (F/(name+'.jsonl')).open(encoding='utf-8')]
def extract(path):return reader.extract(path)
def path_for(d):
    scheme,rel=d['storage_path'].split('://',1)
    root=pathlib.Path(r'O:\Projects\mjkp\web') if scheme=='mjkp' else ROOT/('output/'+{'bantahan':'bantahan-hearings','osc-papers':'osc-papers'}[scheme])
    return str(root/rel)

if __name__=='__main__':
    apps={a['id']:a for a in rows('applications')};ids=set(json.loads((F/'candidate-ids.json').read_text()))
    docs=rows('documents');usage=collections.Counter(d['storage_path'] for d in docs)
    selected=[d for d in docs if d['application_id'] in ids and d['storage_path'].startswith(('bantahan://','osc-papers://','mjkp://doc/')) and pathlib.Path(d['storage_path']).suffix.lower() in {'.docx','.doc','.pdf'}]
    journal=F/'source-text.jsonl';texts={r['absolute_path']:r for r in map(json.loads,journal.open(encoding='utf-8'))} if journal.exists() else {}
    todo=sorted({path_for(d) for d in selected}-texts.keys())
    with concurrent.futures.ProcessPoolExecutor(max_workers=4) as pool,journal.open('a',encoding='utf-8') as h:
        for i,result in enumerate(pool.map(extract,todo),1):
            texts[result['absolute_path']]=result;h.write(json.dumps(result,ensure_ascii=False)+'\n');h.flush()
            if i%20==0:print(f'Source extraction checks {i}/{len(todo)}',flush=True)
    report=[];by_app=collections.defaultdict(list);lots=collections.defaultdict(list)
    for l in rows('lots'):lots[l['application_id']].append(l)
    for d in selected:
        a=apps[d['application_id']];t=texts[path_for(d)];loc=extract_location_and_lots(t.get('text',''))
        legacy_fingerprint=d['storage_path'].startswith('mjkp://') and (d.get('verification_remarks') or '').startswith('Rujukan terus ke lokasi asal MJKP')
        source_ok=bool(t.get('sha256')) and (legacy_fingerprint or t.get('sha256')==d['checksum_sha256'])
        recovered=bool(loc['title'] and loc['lots'] and 'BRIF' not in loc['title'].upper())
        r={'application_id':a['id'],'reference':a['base_file_reference'],'document_id':d['id'],'sha256':t.get('sha256'),'source_path':path_for(d),
           'source_status':t['status'],'registered_checksum_compatible':source_ok,'registered_checksum_semantics':'legacy_metadata_fingerprint' if legacy_fingerprint else 'byte_sha256','unique_container':usage[d['storage_path']]==1,
           'original_title':a['title'],'recovered_proposal':loc['title'],'recovered_lots':loc['lots'],'district':loc['district'],'mukim':loc['mukim'],
           'site_context_matches':loc['district']==a['district'] and loc['mukim']==a['mukim'],'recovered_proposal_found':recovered}
        report.append(r);by_app[a['id']].append(r)
    (F/'source-review.json').write_text(json.dumps(report,indent=2,ensure_ascii=False),encoding='utf-8')
    target=next(a for a in apps.values() if a['base_file_reference']=='MBSP/70/30-47/9')
    matches=[r for r in by_app[target['id']] if r['recovered_proposal_found'] and r['site_context_matches'] and r['unique_container'] and r['registered_checksum_compatible']]
    assert len(matches)==1
    r=matches[0];assert r['recovered_lots']==[f'Lot {i}' for i in range(2625,2630)]
    evidence={'application_id':target['id'],'document_id':r['document_id'],'sha256':r['sha256'],
        'expected_title':target['title'],'expected_row_version':target['row_version'],'expected_lots':[{k:v for k,v in l.items() if k!='application_id'} for l in lots[target['id']]],
        'proposal_title':r['recovered_proposal'],'lot_numbers':[str(i) for i in range(2625,2630)],'district':r['district'],'mukim':r['mukim']}
    (F/'target-evidence.json').write_text(json.dumps(evidence,indent=2,ensure_ascii=False),encoding='utf-8')
    summary={'all_application_records_checked':len(apps),'pkm_missing_boundary_and_title_lots':len(ids),'source_documents_checked':len(selected),
        'source_files_checked':len(texts),'records_with_recovered_proposal':sum(any(r['recovered_proposal_found'] for r in rs) for rs in by_app.values()),
        'records_without_selected_readable_source':len(ids-set(by_app)),
        'unique_owned_source_with_matching_context':sum(any(r['recovered_proposal_found'] and r['unique_container'] and r['site_context_matches'] and r['registered_checksum_compatible'] for r in rs) for rs in by_app.values())}
    (F/'extraction-summary.json').write_text(json.dumps(summary,indent=2),encoding='utf-8');print(json.dumps(summary,indent=2))
