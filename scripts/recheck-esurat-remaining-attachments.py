"""Read the fixed missing-reference cohort's original attachments; never mutate sources."""
import concurrent.futures, importlib.util, json, pathlib, sys

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
spec = importlib.util.spec_from_file_location('review', ROOT/'scripts/review-application-sites.py')
review = importlib.util.module_from_spec(spec)
spec.loader.exec_module(review)


def extract(path):
    # Keep full native text for paper-local evidence, rather than truncated excerpts.
    review.refs = lambda text: {'full_text': text}
    result = review.extract_one((path, set()))
    result['text'] = result.pop('references', {}).get('full_text', '')
    return result


def ocr(row):
    spec = importlib.util.spec_from_file_location('ocr_review', ROOT/'scripts/review-site-attachment-ocr.py')
    module = importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    module.review.refs = lambda text: {'full_text':text}
    result = module.ocr(row)
    result['text'] = result.pop('references',{}).get('full_text','')
    return result


if __name__ == '__main__':
    folder = ROOT/(sys.argv[1] if len(sys.argv)>1 else 'output/esurat-remaining-2026-11-27')
    docs = [json.loads(line) for line in (folder/'selected-documents.jsonl').open(encoding='utf-8')]
    paths = sorted({d['absolute_path'] for d in docs if d.get('absolute_path')})
    journal = folder/'attachment-fulltext.jsonl'
    if '--ocr' in sys.argv:
        native=[json.loads(line) for line in journal.open(encoding='utf-8')]
        ocr_path=folder/'attachment-ocr-fulltext.jsonl'
        previous={r['absolute_path']:r for r in map(json.loads,ocr_path.open(encoding='utf-8'))} if ocr_path.exists() else {}
        todo=[r for r in native if r['status']=='needs_ocr_or_manual_review' and r['absolute_path'] not in previous]
        with concurrent.futures.ProcessPoolExecutor(max_workers=4) as pool, ocr_path.open('a',encoding='utf-8') as h:
            for i,result in enumerate(pool.map(ocr,todo),1):
                h.write(json.dumps(result,ensure_ascii=False)+'\n');h.flush()
                print(f'Scanned attachment checks {i}/{len(todo)}',flush=True)
        sys.exit(0)
    done = {json.loads(line)['absolute_path'] for line in journal.open(encoding='utf-8')} if journal.exists() else set()
    todo = [p for p in paths if p not in done]
    with concurrent.futures.ProcessPoolExecutor(max_workers=4) as pool, journal.open('a',encoding='utf-8') as h:
        for i, result in enumerate(pool.map(extract, todo), 1):
            h.write(json.dumps(result,ensure_ascii=False)+'\n');h.flush()
            if i%50==0: print(f'Native attachment checks {i}/{len(todo)}',flush=True)
