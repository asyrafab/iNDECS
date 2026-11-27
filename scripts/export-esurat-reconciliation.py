import getpass,json,pathlib,sys,hashlib,datetime
ROOT=pathlib.Path(__file__).resolve().parents[1];sys.path.insert(0,str(ROOT/'output/source-access-runtime'))
import oracledb
folder=ROOT/(sys.argv[1] if len(sys.argv)>1 else 'output/esurat-reconciliation-2026-11-27')
folder.mkdir(parents=True,exist_ok=True)
credentials=json.loads(getpass.getpass('Oracle credentials (hidden): '))
tables=['FILE_INFO','KATEGORI_FAIL','MEETING_FAIL','MEETING','MEETING_OLD','SURAT_FAIL','SURAT','KELOMPOK','KELOMPOK_SURAT','JABATAN']
manifest={'transaction':'READ ONLY','tables':{}}
with oracledb.connect(user=credentials['user'],password=credentials['password'],dsn=oracledb.makedsn(credentials['host'],credentials['port'],service_name=credentials['service']),tcp_connect_timeout=10) as con:
    con.call_timeout=60000;c=con.cursor();c.arraysize=2000;c.execute('SET TRANSACTION READ ONLY')
    placeholders=','.join(':'+str(i+1) for i in range(len(tables)))
    c.execute('SELECT table_name,column_name,data_type FROM user_tab_columns WHERE table_name IN ('+placeholders+') ORDER BY table_name,column_id',tables)
    schema=c.fetchall();(folder/'oracle-schema.json').write_text(json.dumps(schema,indent=2),encoding='utf-8')
    c.execute("SELECT c.table_name, cc.column_name, p.table_name, pc.column_name FROM user_constraints c JOIN user_cons_columns cc ON c.constraint_name=cc.constraint_name JOIN user_constraints p ON p.constraint_name=c.r_constraint_name JOIN user_cons_columns pc ON pc.constraint_name=p.constraint_name AND pc.position=cc.position WHERE c.constraint_type='R' AND c.table_name IN ("+placeholders+')',tables)
    (folder/'oracle-foreign-keys.json').write_text(json.dumps(c.fetchall(),indent=2),encoding='utf-8')
    allowed={'ID','FILE_ID','ID_FAIL','NO_FAIL','KELOMPOK_ID','SURAT_ID','MEETING_ID','NAMA','RUJUKAN','NO_RUJUKAN','TAJUK','KETERANGAN_FAIL','NOTA_FAIL','NFAIL','DOKUMEN','KOD','KODJK','JABDAFTAR','JABATAN_ID','IDJAB','KATEGORI_ID','ID_KATEGORI','ID_KELOMPOK','JENIS','TARIKH','TARIKH_SURAT','BILMES','BILKK','IDMES','CREATED_AT','UPDATED_AT','LOKASI'}
    for table in tables:
        columns=[n for t,n,d in schema if t==table and n in allowed]
        if not columns:continue
        c.execute('SELECT '+','.join('"'+n+'"' for n in columns)+' FROM "'+table+'"')
        count=0;digest=hashlib.sha256()
        with (folder/(table.lower()+'.jsonl')).open('w',encoding='utf-8',newline='\n') as h:
            while True:
                batch=c.fetchmany()
                if not batch:break
                for row in batch:
                    line=json.dumps(dict(zip(columns,row)),ensure_ascii=False,default=lambda x:x.isoformat() if isinstance(x,(datetime.date,datetime.datetime)) else str(x))+'\n'
                    h.write(line);digest.update(line.encode());count+=1
        manifest['tables'][table]={'rows':count,'columns':columns,'sha256':digest.hexdigest()}
        print(table+': '+str(count),flush=True)
    con.rollback()
credentials.clear();(folder/'oracle-manifest.json').write_text(json.dumps(manifest,indent=2),encoding='utf-8')
print('Read-only Oracle snapshot complete',flush=True)
