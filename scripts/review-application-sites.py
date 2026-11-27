"""Local attachment/site evidence review; never writes to the application database."""
from __future__ import annotations
import argparse, collections, concurrent.futures, csv, hashlib, json, pathlib, re, sys, zipfile
import xml.etree.ElementTree as ET
ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
REF = re.compile(r'(?:MBSP|MPSP)\s*/\s*(?:70|71|40|45|50)\s*/\s*[A-Z0-9]+\s*[-–—−]\s*[A-Z0-9]+\s*/\s*\d+\b', re.I)
UNKNOWN = {'', '-', '0', 'TIADA', 'TIDAK DIREKODKAN', 'TIDAK DIKETAHUI', 'UNKNOWN', 'N/A'}

def refs(text):
    result = {}
    for m in REF.finditer(text):
        key = re.sub(r'\s+', '', m.group()).upper().replace('MPSP/', 'MBSP/')
        key = re.sub('[–—−]', '-', key)
        result.setdefault(key, re.sub(r'\s+', ' ', text[max(0,m.start()-180):m.end()+300]))
    return result

def lot_key(row):
    norm = lambda s: re.sub(r'\s+', ' ', str(s or '').strip().upper())
    district = norm(row.get('district'))
    district = {'SPU':'SEBERANG PERAI UTARA','SPT':'SEBERANG PERAI TENGAH','SPS':'SEBERANG PERAI SELATAN'}.get(district,district)
    mukim = re.sub(r'\b(MUKIM|SEKSYEN)\s*0*(\d+)\b', r'\1 \2', norm(row.get('mukim')))
    number = norm(row.get('lot_number'))
    if any(x in UNKNOWN for x in (district,mukim,number)) or not re.search(r'\d',number):
        return None
    return (norm(row.get('state')),district,mukim,norm(row.get('section')),norm(row.get('lot_type')),number)

def checksum_semantics(document, extraction):
    if (document.get('storage_path','').startswith('mjkp://')
            and document.get('verification_remarks','').startswith('Rujukan terus ke lokasi asal MJKP')):
        return 'legacy_metadata_fingerprint_not_byte_checksum'
    return extraction.get('checksum_status','not_available')

def extract_one(item):
    path, expected = item
    out = {'absolute_path':path,'expected_checksums':sorted(expected),'status':'missing','references':{},'pages':0}
    if not path:
        out['status']='unresolved_storage_root'; return out
    p=pathlib.Path(path)
    if not p.is_file(): return out
    size=p.stat().st_size;out['size_bytes']=size
    if p.suffix.lower() in {'.jpg','.jpeg','.png','.tif','.tiff'}:
        out['status']='image_attachment_manual_review';out['checksum_status']='registered_checksum_not_byte_verified';return out
    if size>256*1024*1024:
        out['status']='size_limit'; return out
    try:
        data=p.read_bytes(); sha=hashlib.sha256(data).hexdigest();out['sha256']=sha
        out['checksum_status']='verified' if expected and expected=={sha} else ('not_recorded' if not expected else 'mismatch')
        text='';pages=0;bounded=False;method=''
        if data.startswith(b'%PDF'):
            import pymupdf
            with pymupdf.open(stream=data,filetype='pdf') as pdf:
                pages=len(pdf); bounded=pages>1000
                if pdf.needs_pass:
                    out['status']='encrypted'; return out
                chunks=[]
                for i in range(min(pages,1000)):
                    chunks.append(pdf[i].get_text('text'))
                    if sum(map(len,chunks))>4_000_000:
                        bounded=True;break
                text='\n'.join(chunks);out['pages_read']=len(chunks);method='pdf_embedded_text'
        elif data.startswith(b'PK'):
            with zipfile.ZipFile(p) as z:
                members=[n for n in z.namelist() if n.startswith('word/') and n.endswith('.xml') and re.search(r'(document|header\d*|footer\d*|footnotes|endnotes)\.xml$',n)]
                if not members:
                    out['status']='unsupported_archive';return out
                if sum(z.getinfo(n).file_size for n in members)>50_000_000:
                    out['status']='expanded_size_limit';return out
                text='\n'.join(' '.join(t.itertext()) for n in members for t in ET.fromstring(z.read(n)).iter() if t.tag.endswith('}t'))
                method='word_xml'
        elif data.startswith(bytes.fromhex('d0cf11e0')):
            from scripts.osc.extract_osc_corpus import extract_doc_file
            status,text,_,pages=extract_doc_file(p);method=status
        else:
            out['status']='unsupported_format';return out
        out.update(pages=pages,method=method,char_count=len(text),references=refs(text))
        out['status']='bounded_text' if bounded else ('text_extracted' if len(text.strip())>=30 else 'needs_ocr_or_manual_review')
    except Exception as exc:
        out['status']='extraction_error';out['error_type']=type(exc).__name__
    return out

def extract_cached(item, cache_dir):
    key=hashlib.sha256((item[0] or 'unresolved').encode()).hexdigest()
    cache=pathlib.Path(cache_dir)/(key+'.json')
    if cache.exists():
        saved=json.loads(cache.read_text(encoding='utf-8'))
        if set(saved.get('expected_checksums',[]))==item[1]:return saved
    result=extract_one(item)
    cache.write_text(json.dumps(result,ensure_ascii=False),encoding='utf-8')
    return result

def read_lines(path):
    with path.open(encoding='utf-8') as h:
        for line in h:
            yield json.loads(line)

def write_lines(path, rows):
    with path.open('w',encoding='utf-8',newline='\n') as h:
        for row in rows: h.write(json.dumps(row,ensure_ascii=False)+'\n')

def main():
    parser=argparse.ArgumentParser();parser.add_argument('--dir',type=pathlib.Path,required=True);parser.add_argument('--workers',type=int,default=4);parser.add_argument('--reuse',action='store_true');parser.add_argument('--ocr-journal',type=pathlib.Path);args=parser.parse_args()
    folder=args.dir; apps={a['id']:a for a in read_lines(folder/'applications.jsonl')}; docs=list(read_lines(folder/'documents.jsonl'))
    unique=collections.defaultdict(set)
    for d in docs:
        if d.get('checksum_sha256'):unique[d.get('absolute_path')].add(d['checksum_sha256'])
        else:unique[d.get('absolute_path')]
    extraction=folder/'attachment-content-review.jsonl'
    if args.reuse and extraction.exists():
        evidence=list(read_lines(extraction))
    else:
        evidence=[]
        cache=folder/'file-review-cache';cache.mkdir(exist_ok=True)
        with concurrent.futures.ProcessPoolExecutor(max_workers=args.workers) as pool:
            futures=[pool.submit(extract_cached,item,str(cache)) for item in unique.items()]
            for i, future in enumerate(concurrent.futures.as_completed(futures),1):
                evidence.append(future.result())
                if i%100==0:print(f'Attachments inspected: {i}/{len(unique)}',flush=True)
        evidence.sort(key=lambda r:r.get('absolute_path') or '')
        write_lines(extraction,evidence)
    if args.ocr_journal and args.ocr_journal.exists():
        canonical=lambda p: str(p or '').replace('\\','/').lower()
        ocr_by_path={canonical(r['absolute_path']):r for r in read_lines(args.ocr_journal)}
        for index,row in enumerate(evidence):
            ocr=ocr_by_path.get(canonical(row['absolute_path']))
            if ocr and ocr.get('sha256')==row.get('sha256') and ocr.get('status')=='ocr_text_extracted':
                evidence[index]=dict(ocr,absolute_path=row['absolute_path'],expected_checksums=row['expected_checksums'],checksum_status=row.get('checksum_status'))
        write_lines(extraction,evidence)
    for row in evidence:
        if row['status']=='unsupported_format' and pathlib.Path(row.get('absolute_path') or '').suffix.lower() in {'.jpg','.jpeg','.png','.tif','.tiff'}:
            row['status']='image_attachment_manual_review'
    write_lines(extraction,evidence)
    bypath={r['absolute_path']:r for r in evidence}; byapp=collections.defaultdict(list); usage=collections.Counter(d.get('absolute_path') for d in docs)
    content_usage=collections.Counter(d.get('checksum_sha256') for d in docs if d.get('checksum_sha256'))
    doc_review=[]
    for d in docs:
        e=bypath.get(d.get('absolute_path'),{'status':'unreviewed','references':{}})
        byapp[d['application_id']].append((d,e))
        doc_review.append({'document_id':d['id'],'application_id':d['application_id'],'status':e['status'],
            'checksum_status':checksum_semantics(d,e),'actual_byte_sha256':e.get('sha256'),
            'recorded_checksum':d.get('checksum_sha256'),'container_registrations':usage[d.get('absolute_path')],
            'content_registrations':content_usage[d.get('checksum_sha256')],
            'own_dossier_mentioned':bool(apps[d['application_id']].get('base_file_reference') in e['references']),
            'reference_count':len(e['references']), 'mentioned_dossiers':sorted(e['references']),
            'filename_reference_assertions':sorted(refs((d.get('original_name','')+' '+d.get('storage_path','')).replace('@','/'))), 'absolute_path':d.get('absolute_path')})
    write_lines(folder/'attachment-register-review.jsonl',doc_review)
    lots=collections.defaultdict(set); invalid=collections.Counter()
    for l in read_lines(folder/'lots.jsonl'):
        key=lot_key(l)
        if key:lots[l['application_id']].add(key)
        else:invalid[l['application_id']]+=1
    groups=collections.defaultdict(list)
    for appid, keys in lots.items():
        if not invalid[appid] and not apps[appid].get('canonical_application_id'):
            groups[tuple(sorted(keys))].append(appid)
    candidates=[]; memberships=collections.defaultdict(list)
    for keys, members in sorted(groups.items()):
        if len(members)<2:continue
        gid='SITE-'+hashlib.sha256(json.dumps(keys).encode()).hexdigest()[:16]
        cases=sorted({apps[a]['development_case_id'] for a in members if apps[a].get('development_case_id')})
        supporting=[]; stems={apps[a].get('base_file_reference') for a in members}-{None}
        for appid in members:
            memberships[appid].append(gid)
            for d,e in byapp[appid]:
                # Containers with multiple registrations or many file references cannot establish identity.
                if e.get('checksum_status')=='verified' and e['status']=='text_extracted' and usage[d.get('absolute_path')]==1 and content_usage[d.get('checksum_sha256')]==1:
                    matches=stems.intersection(e['references'])
                    if len(matches)>=2 and apps[appid].get('base_file_reference') in matches:
                        supporting.append({'document_id':d['id'],'application_id':appid,'sha256':e['sha256'],'dossier_mentions':sorted(matches)})
        candidates.append({'group_id':gid,'application_ids':sorted(members),'exact_lot_set':keys,'existing_cases':cases,
            'disposition':'existing_case_conflict_review' if len(cases)>1 else 'matching_lot_set_review',
            'attachment_cross_references':supporting,'identity_merged':False})
    write_lines(folder/'site-candidates.jsonl',candidates)
    with (folder/'site-group-review.csv').open('w',encoding='utf-8-sig',newline='') as handle:
        writer=csv.writer(handle)
        writer.writerow(['group','member_count','rujukan_fail_induk','indecs_references','departments','lot_identity_set','existing_case_count','disposition','attachment_cross_reference_count'])
        for group in sorted(candidates,key=lambda g:(g['disposition']!='existing_case_conflict_review',-len(g['application_ids']),g['group_id'])):
            members=[apps[a] for a in group['application_ids']]
            writer.writerow([group['group_id'],len(members),'; '.join(sorted({a.get('base_file_reference') or 'Belum direkodkan' for a in members})),
                '; '.join(a['application_reference'] for a in members),'; '.join(sorted({a['responsible_department_id'] for a in members})),
                json.dumps(group['exact_lot_set'],ensure_ascii=False),len(group['existing_cases']),group['disposition'],len(group['attachment_cross_references'])])

    bylot=collections.defaultdict(set)
    for appid, keys in lots.items():
        for key in keys:bylot[key].add(appid)
    overlap=[]
    for key,members in sorted(bylot.items()):
        signatures={tuple(sorted(lots[a])) for a in members}
        if len(members)>1 and len(signatures)>1:
            overlap.append({'lot_identity':key,'application_ids':sorted(members),'disposition':'overlapping_lot_sets_review','identity_merged':False})
    write_lines(folder/'overlapping-lot-review.jsonl',overlap)
    coordinates=collections.defaultdict(set)
    for site in read_lines(folder/'sites.jsonl'):
        try:
            lat,lon=float(site.get('latitude')),float(site.get('longitude'))
            if 5<=lat<=6 and 100<=lon<=101:coordinates[(round(lat,6),round(lon,6))].add(site['application_id'])
        except (ValueError,TypeError):pass
    coordinate_collisions=[{'coordinate':key,'application_ids':sorted(members),'disposition':'coordinate_alone_not_site_identity'} for key,members in sorted(coordinates.items()) if len(members)>1 and len({tuple(sorted(lots[a])) for a in members})>1]
    write_lines(folder/'coordinate-collision-review.jsonl',coordinate_collisions)
    known_stems={a.get('base_file_reference') for a in apps.values()}-{None}
    possible_misfiling=[]
    for row in doc_review:
        own=apps[row['application_id']].get('base_file_reference')
        mentioned=set(row['mentioned_dossiers']) & known_stems
        if own and row['checksum_status']=='verified' and row['container_registrations']==1 and row['content_registrations']==1 and mentioned and own not in mentioned:
            possible_misfiling.append(dict(row,disposition='attachment_association_review_not_reparented',expected_dossier=own))
    write_lines(folder/'attachment-association-review.jsonl',possible_misfiling)
    with (folder/'attachment-association-review.csv').open('w',encoding='utf-8-sig',newline='') as handle:
        writer=csv.writer(handle)
        writer.writerow(['rujukan_fail_induk','indecs_reference','document_id','mentioned_dossiers','source_path','extraction_status','disposition'])
        for row in sorted(possible_misfiling,key=lambda r:(r['expected_dossier'],r['document_id'])):
            writer.writerow([row['expected_dossier'],apps[row['application_id']]['application_reference'],row['document_id'],
                '; '.join(row['mentioned_dossiers']),row['absolute_path'],row['status'],row['disposition']])

    reference_gaps=[]
    for appid,app in apps.items():
        if app.get('base_file_reference'):continue
        reference_candidates=collections.defaultdict(list)
        for d,e in byapp[appid]:
            names=refs((d.get('original_name','')+' '+d.get('storage_path','')).replace('@','/'))
            for stem in names:reference_candidates[stem].append({'document_id':d['id'],'method':'filename_assertion','registered_sha256':d.get('checksum_sha256')})
            if usage[d.get('absolute_path')]==1 and content_usage[d.get('checksum_sha256')]==1:
                for stem in e['references']:reference_candidates[stem].append({'document_id':d['id'],'method':e.get('method'),'sha256':e.get('sha256')})
        reference_gaps.append({'application_id':appid,'indecs_reference':app['application_reference'],'raw_reference':app.get('external_reference'),
            'candidate_dossiers':dict(reference_candidates),'disposition':'missing_master_file_reference_review','identity_merged':False})
    write_lines(folder/'file-reference-review.jsonl',reference_gaps)
    with (folder/'file-reference-review.csv').open('w',encoding='utf-8-sig',newline='') as handle:
        writer=csv.writer(handle)
        writer.writerow(['indecs_reference','department','raw_reference','candidate_dossiers','disposition'])
        for row in reference_gaps:
            raw=str(row['raw_reference'] or '')
            if raw.startswith(('=','+','-','@')):raw="'"+raw
            writer.writerow([row['indecs_reference'],apps[row['application_id']]['responsible_department_id'],raw,
                '; '.join(sorted(row['candidate_dossiers'])),row['disposition']])



    with (folder/'application-site-review.csv').open('w',encoding='utf-8-sig',newline='') as h:
        writer=csv.writer(h);writer.writerow(['application_id','rujukan_fail_induk','indecs_reference','department','site_candidate_groups','valid_lot_count','invalid_lot_count','attachment_count','attachments_text_read','attachments_unavailable','attachments_needing_review','existing_development_case'])
        for a in apps.values():
            statuses=collections.Counter(e['status'] for _,e in byapp[a['id']])
            writer.writerow([a['id'],a.get('base_file_reference'),a['application_reference'],a['responsible_department_id'], ';'.join(memberships[a['id']]),len(lots[a['id']]),invalid[a['id']],len(byapp[a['id']]),statuses['text_extracted']+statuses['ocr_text_extracted'],statuses['missing']+statuses['unresolved_storage_root'],sum(n for status,n in statuses.items() if status not in ['text_extracted','ocr_text_extracted','missing','unresolved_storage_root']),a.get('development_case_id')])
    summary={'applications_reviewed':len(apps),'attachment_registrations_reviewed':len(docs),'distinct_resolved_paths':len(unique)-(None in unique),
        'application_attachment_statuses':dict(collections.Counter(r['status'] for r in doc_review)),
        'unique_file_statuses':dict(collections.Counter(e['status'] for e in evidence)),
        'checksum_statuses':dict(collections.Counter(r.get('checksum_status','not_available') for r in doc_review)),
        'missing_master_file_references':len(reference_gaps),'exact_lot_set_candidate_groups':len(candidates),'candidate_application_count':sum(bool(v) for v in memberships.values()),
        'overlapping_lot_groups':len(overlap),'coordinate_collision_groups':len(coordinate_collisions),'attachment_association_review_count':len(possible_misfiling),
        'case_conflict_groups':sum(len(g['existing_cases'])>1 for g in candidates),
        'groups_with_attachment_cross_references':sum(bool(g['attachment_cross_references']) for g in candidates),
        'database_mutations':0,'method':'exact cadastral tuple sets; attachment references are review evidence only; no geometric or identity inference'}
    (folder/'summary.json').write_text(json.dumps(summary,indent=2),encoding='utf-8');print(json.dumps(summary,indent=2),flush=True)
if __name__=='__main__':main()
