"""Synthetic cases for the read-only crosswalk classifier; no database access."""
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('crosswalk', Path(__file__).resolve().parents[2] / 'scripts/analyse-application-crosswalk.py')
crosswalk = importlib.util.module_from_spec(spec)
spec.loader.exec_module(crosswalk)


def app(key, paper=1, kind='PKM', native=False):
    return dict(id=key, type=kind, legacy_mjkp_id=paper if kind=='PKM' else None,
                legacy_pmn_id=paper if kind!='PKM' else None, payload_native_key=str(paper) if paper is not None else None,
                source_reference=' File / 1 ', source_title_hash='same', source_year='2020', source_month='1',
                source_category='OSC', native_registration_evidence=native, legacy_import_evidence=paper is not None)


def source(key=1, master='PMH-A', kind='PKM', linked=True):
    system,dataset=crosswalk.NAMESPACES['PKM' if kind=='PKM' else 'BUILDING']
    return dict(source_record_id=key,batch_id=1,native_key=str(key),payload_native_key=str(key),
                source_system_code=system,dataset=dataset,source_reference='FILE / 1',source_title_hash='same',
                source_year='2020',source_month='1',source_category='OSC',source_link_id=key,
                link_state='CONFIRMED' if linked else None,master_id=master if linked else None,
                entity_type='PMH' if linked else None,midr_application_type=kind if linked else None,
                lifecycle_state='AKTIF' if linked else None,replaced_by=None,verification_state='BELUM_DISEMAK')


def run(apps, sources):
    return crosswalk.analyse(dict(applications=apps,source_evidence=sources,master_applications=[]))


class CrosswalkReviewTest(unittest.TestCase):
    def test_two_distinct_papers_in_one_pmh_are_both_conflicts(self):
        summary,rows,_,groups=run([app('A',1),app('B',2)],[source(1),source(2)])
        self.assertEqual({'CARDINALITY_CONFLICT':2},summary['outcome_counts'])
        self.assertEqual(1,len(groups))

    def test_repeated_batch_evidence_does_not_create_false_cardinality(self):
        duplicate=source(1)
        duplicate.update(source_record_id=99,batch_id=2)
        summary,rows,paths,_=run([app('A')],[source(),duplicate])
        self.assertEqual('EXACT_CANDIDATE',rows[0]['outcome'])
        self.assertEqual(2,len(paths))

    def test_one_native_key_linked_to_two_pmhs_is_conflict(self):
        second=source(master='PMH-B')
        second.update(source_record_id=99)
        _,rows,_,_=run([app('A')],[source(),second])
        self.assertEqual('CARDINALITY_CONFLICT',rows[0]['outcome'])

    def test_present_unlinked_paper_is_not_a_coverage_gap(self):
        _,rows,_,_=run([app('A')],[source(linked=False)])
        self.assertEqual('INSUFFICIENT_EVIDENCE',rows[0]['outcome'])

    def test_type_conflict_precedes_exact_key(self):
        a=app('A',1,'PBS')
        _,rows,_,_=run([a],[source(kind='PB')])
        self.assertEqual('TYPE_OR_LINEAGE_CONFLICT',rows[0]['outcome'])

    def test_title_variance_is_flagged_without_assuming_different_identity(self):
        a=app('A')
        a['source_title_hash']='changed'
        _,rows,_,_=run([a],[source()])
        self.assertEqual('EXACT_CANDIDATE',rows[0]['outcome'])
        self.assertIn('SOURCE_TITLE_VARIANCE',rows[0]['flags'])

    def test_reference_disagreement_blocks_exact_candidate(self):
        a=app('A')
        a['source_reference']='OTHER'
        _,rows,_,_=run([a],[source()])
        self.assertEqual('TYPE_OR_LINEAGE_CONFLICT',rows[0]['outcome'])

    def test_missing_proven_import_has_coverage_outcome(self):
        _,rows,paths,_=run([app('A')],[])
        self.assertEqual('SOURCE_COVERAGE_GAP',rows[0]['outcome'])
        self.assertEqual(1,len(paths))

    def test_native_requires_explicit_registration_evidence(self):
        a=app('A',None,native=True)
        b=app('B',None)
        _,rows,_,_=run([a,b],[])
        self.assertEqual(['NATIVE_AWAITING_REGISTRATION','INSUFFICIENT_EVIDENCE'],[r['outcome'] for r in rows])

    def test_retired_identity_requires_review(self):
        s=source()
        s['lifecycle_state']='BERSARA'
        _,rows,_,_=run([app('A')],[s])
        self.assertEqual('TYPE_OR_LINEAGE_CONFLICT',rows[0]['outcome'])


if __name__=='__main__':
    unittest.main()
