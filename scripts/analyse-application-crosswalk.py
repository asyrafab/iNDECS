"""Analyse read-only evidence into private worksheets and an aggregate summary.

Does not connect to the database. Never confirms mappings or creates identities.
Usage: python scripts/analyse-application-crosswalk.py output/<private-run>/evidence.json
"""
import csv
import hashlib
import json
from collections import Counter, defaultdict
from pathlib import Path
import re
import sys

SCOPE = {'PKM', 'PB', 'PBK', 'PBS', 'PMT', 'TEL', 'PKT', 'PKP'}
NAMESPACES = {'PKM': ('PKM_MJKP', 'MJKP'), 'BUILDING': ('MPSP_BANGUNAN', 'PB_2024_parcel_associations')}


def norm(value):
    return re.sub(r'\s+', ' ', value or '').strip().upper()


def analyse(data):
    index = defaultdict(list)
    for r in data['source_evidence']:
        index[(r['source_system_code'], r['dataset'], r['native_key'])].append(r)
    applications = [a for a in data['applications'] if a['type'] in SCOPE]
    evidence = {}
    reverse = defaultdict(set)
    for a in applications:
        if a['legacy_mjkp_id'] is not None:
            namespace, native = NAMESPACES['PKM'], str(a['legacy_mjkp_id'])
        elif a['legacy_pmn_id'] is not None:
            namespace, native = NAMESPACES['BUILDING'], str(a['legacy_pmn_id'])
        else:
            namespace, native = None, None
        rows = index.get((*namespace, native), []) if namespace else []
        candidates = [r for r in rows if r['link_state'] == 'CONFIRMED' and r['master_id']]
        masters = {r['master_id'] for r in candidates}
        evidence[a['id']] = (namespace, native, rows, candidates, masters)
        for master in masters:
            reverse[master].add(a['id'])
    outcomes, worksheet = [], []
    for a in applications:
        namespace, native, rows, candidates, masters = evidence[a['id']]
        flags = set()
        if native is not None and a.get('payload_native_key') != native:
            flags.add('INDECS_PAYLOAD_KEY_CONFLICT')
        for r in rows:
            if r.get('payload_native_key') != native:
                flags.add('MIDR_PAYLOAD_KEY_CONFLICT')
            if norm(a.get('source_reference')) != norm(r.get('source_reference')):
                flags.add('SOURCE_REFERENCE_DIFFERENCE')
            if a.get('source_title_hash') != r.get('source_title_hash'):
                flags.add('SOURCE_TITLE_VARIANCE')
        for r in candidates:
            if r.get('entity_type') != 'PMH' or r.get('midr_application_type') != a['type']:
                flags.add('TYPE_CONFLICT')
            if r.get('lifecycle_state') != 'AKTIF' or r.get('replaced_by'):
                flags.add('LIFECYCLE_REVIEW')
        conflict_flags = flags - {'SOURCE_TITLE_VARIANCE'}
        cardinality = len(masters) > 1 or any(len(reverse[m]) > 1 for m in masters)
        if conflict_flags:
            outcome = 'TYPE_OR_LINEAGE_CONFLICT'
        elif cardinality:
            outcome = 'CARDINALITY_CONFLICT'
        elif len(masters) == 1:
            outcome = 'EXACT_CANDIDATE'
        elif namespace is None and a['native_registration_evidence'] and not a['legacy_import_evidence']:
            outcome = 'NATIVE_AWAITING_REGISTRATION'
        elif namespace is not None and not rows:
            outcome = 'SOURCE_COVERAGE_GAP'
        else:
            outcome = 'INSUFFICIENT_EVIDENCE'
        if cardinality:
            flags.add('CARDINALITY_CONFLICT')
        if rows and not candidates:
            flags.add('SOURCE_PRESENT_WITHOUT_CONFIRMED_PMH')
        base = dict(application_id=a['id'], application_type=a['type'], native_key=native,
                    source_system=namespace[0] if namespace else '', dataset=namespace[1] if namespace else '',
                    outcome=outcome, flags=';'.join(sorted(flags)), forward_candidate_count=len(masters),
                    reverse_application_count=max((len(reverse[m]) for m in masters), default=0))
        outcomes.append(base)
        for r in rows or [{}]:
            worksheet.append(dict(**base, source_record_id=r.get('source_record_id'), batch_id=r.get('batch_id'),
                                  source_link_id=r.get('source_link_id'), candidate_pmh_id=r.get('master_id'),
                                  link_state=r.get('link_state'), midr_type=r.get('midr_application_type'),
                                  midr_verification_state=r.get('verification_state'),
                                  review_decision='', reviewer='', reviewed_at=''))
    groups = []
    by_id = {a['id']: a for a in applications}
    for master, app_ids in sorted(reverse.items()):
        if len(app_ids) < 2:
            continue
        members = [by_id[i] for i in sorted(app_ids)]
        months = [(a.get('source_year'), a.get('source_month')) for a in members]
        known_months = [m for m in months if all(m)]
        groups.append(dict(candidate_pmh_id=master, application_ids=sorted(app_ids), size=len(app_ids),
                           types=sorted({a['type'] for a in members}),
                           distinct_source_title_hashes=len({a.get('source_title_hash') for a in members}),
                           distinct_categories=len({norm(a.get('source_category')) for a in members if norm(a.get('source_category'))}),
                           repeated_year_month=len(known_months) != len(set(known_months))))
    pkm = [a for a in applications if a['type'] == 'PKM']
    refs = defaultdict(list)
    for a in pkm:
        if norm(a.get('source_reference')):
            refs[norm(a['source_reference'])].append(a)
    matched_source_ids = {r['source_record_id'] for a in applications for r in evidence[a['id']][2]}
    source_only_pkm = [r for r in data['source_evidence'] if r['source_system_code'] == 'PKM_MJKP' and r['master_id'] is None]
    uncovered = [a for a in pkm if not evidence[a['id']][2]]
    existing_refs = {norm(r.get('source_reference')) for r in data['source_evidence'] if r['source_system_code']=='PKM_MJKP' and r['master_id']}
    summary = dict(
        scoped_applications=len(applications), excluded_application_types=dict(Counter(a['type'] for a in data['applications'] if a['type'] not in SCOPE)),
        scoped_types=dict(Counter(a['type'] for a in applications)),
        absent_requested_types=sorted({'PKT','PKP'}-{a['type'] for a in applications}),
        outcome_counts=dict(Counter(r['outcome'] for r in outcomes)),
        outcomes_by_type={t:dict(Counter(r['outcome'] for r in outcomes if r['application_type']==t)) for t in sorted(SCOPE) if any(a['type']==t for a in applications)},
        evidence_paths=sum(len(evidence[a['id']][2]) for a in applications),
        linked_candidate_paths=sum(len(evidence[a['id']][3]) for a in applications),
        distinct_candidate_pmhs=len(reverse),
        conflict_groups=len(groups), conflict_applications=sum(g['size'] for g in groups),
        conflict_group_sizes=dict(Counter(g['size'] for g in groups)),
        conflict_groups_with_title_variation=sum(g['distinct_source_title_hashes']>1 for g in groups),
        conflict_groups_with_category_variation=sum(g['distinct_categories']>1 for g in groups),
        conflict_groups_with_repeated_year_month=sum(g['repeated_year_month'] for g in groups),
        pkm_source_only_records=len(source_only_pkm),
        pkm_source_only_records_matched=sum(r['source_record_id'] in matched_source_ids for r in source_only_pkm),
        pkm_missing_source_records=len(uncovered),
        pkm_missing_source_records_sharing_known_reference=sum(norm(a.get('source_reference')) in existing_refs for a in uncovered if norm(a.get('source_reference'))),
        pkm_imported_records_without_reference=sum(not norm(a.get('source_reference')) for a in pkm),
        pkm_repeated_reference_groups=sum(len(v)>1 for v in refs.values()),
        pkm_records_in_repeated_reference_groups=sum(len(v) for v in refs.values() if len(v)>1),
        flags_by_type={t:dict(Counter(f for r in outcomes if r['application_type']==t for f in r['flags'].split(';') if f)) for t in sorted({a['type'] for a in applications})},
        unmatched_midr_source_records_by_system=dict(Counter(r['source_system_code'] for r in data['source_evidence'] if r['source_record_id'] not in matched_source_ids)),
        master_verification_states=dict(Counter(r['verification_state'] for r in data['master_applications'])),
        midr_source_link_states=dict(Counter(r['link_state'] or 'NO_LINK' for r in data['source_evidence'])),
        data_changed=False, uid_issued=False, mappings_confirmed=False,
    )
    assert sum(summary['outcome_counts'].values()) == len(applications)
    assert len({r['application_id'] for r in outcomes}) == len(applications)
    return summary, outcomes, worksheet, groups


def write_csv(path, rows):
    if not rows:
        return
    with path.open('w',encoding='utf-8',newline='') as f:
        w=csv.DictWriter(f,fieldnames=list(rows[0]))
        w.writeheader()
        w.writerows(rows)


def main():
    evidence_path=Path(sys.argv[1]).resolve()
    root=Path(__file__).resolve().parents[1]
    private=root/'output'
    if not evidence_path.is_relative_to(private):
        raise SystemExit('Evidence and populated worksheets must remain under ignored output/.')
    data=json.loads(evidence_path.read_text(encoding='utf-8-sig'))
    if data['transaction']['read_only']!='on' or data['transaction']['isolation']!='repeatable read':
        raise SystemExit('Read-only repeatable snapshot evidence required.')
    summary,outcomes,worksheet,groups=analyse(data)
    summary['evidence_sha256']=hashlib.sha256(evidence_path.read_bytes()).hexdigest()
    summary['contract_version']=data['contract_version']
    summary['review_date']=data['review_date']
    dest=evidence_path.parent
    write_csv(dest/'application-outcomes.csv',outcomes)
    write_csv(dest/'candidate-evidence.csv',worksheet)
    (dest/'conflict-groups.json').write_text(json.dumps(groups,indent=2)+'\n',encoding='utf-8')
    (dest/'summary.json').write_text(json.dumps(summary,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(summary,indent=2))


if __name__=='__main__':
    main()
