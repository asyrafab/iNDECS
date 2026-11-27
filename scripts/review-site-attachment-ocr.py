"""Read scanned attachment pages locally; OCR assertions never change application identity."""
import concurrent.futures, hashlib, importlib.util, json, os, pathlib, subprocess, sys
spec=importlib.util.spec_from_file_location('site_review',pathlib.Path(__file__).with_name('review-application-sites.py'))
review=importlib.util.module_from_spec(spec);spec.loader.exec_module(review)

def ocr(row):
    import pymupdf
    out=dict(row);out['method']='local_tesseract_msa_eng';out['references']={};text=[]
    env=dict(os.environ,OMP_THREAD_LIMIT='1')
    try:
        if hashlib.sha256(pathlib.Path(row['absolute_path']).read_bytes()).hexdigest() != row.get('sha256'):
            out['status']='changed_since_native_review'; return out
        with pymupdf.open(row['absolute_path']) as pdf:
            for i in range(len(pdf)):
                pix=pdf[i].get_pixmap(dpi=150,alpha=False)
                if pix.width*pix.height>25_000_000:
                    out['status']='ocr_render_limit';break
                result=subprocess.run([r'C:\Program Files\Tesseract-OCR\tesseract.exe','stdin','stdout','-l','msa+eng','--psm','3'],input=pix.tobytes('png'),stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,timeout=40,env=env)
                if result.returncode:
                    out['status']='ocr_tool_failure';break
                text.append(result.stdout.decode('utf-8',errors='replace'))
            else:
                out['status']='ocr_text_extracted' if len(''.join(text).strip())>=30 else 'ocr_empty_manual_review'
        combined='\n'.join(text);out['pages_read']=len(text);out['char_count']=len(combined);out['references']=review.refs(combined)
    except Exception as exc:
        out['status']='ocr_error_manual_review';out['error_type']=type(exc).__name__
    return out

def main():
    folder=pathlib.Path(sys.argv[1]);src=folder/'attachment-content-review.jsonl';journal=folder/'ocr-review.jsonl'
    rows=list(review.read_lines(src));previous={r['absolute_path']:r for r in review.read_lines(journal)} if journal.exists() else {}
    todo=[r for r in rows if r['status']=='needs_ocr_or_manual_review' and r['absolute_path'] not in previous]
    print('Scanned files queued:',len(todo),flush=True)
    with concurrent.futures.ProcessPoolExecutor(max_workers=6) as pool, journal.open('a',encoding='utf-8') as h:
        futures=[pool.submit(ocr,row) for row in todo]
        for i,f in enumerate(concurrent.futures.as_completed(futures),1):
            result=f.result();previous[result['absolute_path']]=result;h.write(json.dumps(result,ensure_ascii=False)+'\n');h.flush()
            if i%20==0:print(f'OCR completed {i}/{len(todo)}',flush=True)
    review.write_lines(src,[previous.get(r['absolute_path'],r) for r in rows])
    print('All queued OCR attempts completed',flush=True)
if __name__=='__main__':main()
