import importlib.util
import pathlib
import tempfile
import unittest
import hashlib

MODULE_PATH = pathlib.Path(__file__).resolve().parents[2] / 'scripts' / 'review-application-sites.py'
spec = importlib.util.spec_from_file_location('site_review', MODULE_PATH)
review = importlib.util.module_from_spec(spec)
spec.loader.exec_module(review)

class SiteReviewTest(unittest.TestCase):
    def test_file_references_preserve_separate_dossiers(self):
        found = review.refs('MPSP / 70 / 39–24 / 61 (16A); MBSP/40/20-45/118')
        self.assertEqual(set(found), {'MBSP/70/39-24/61','MBSP/40/20-45/118'})

    def test_unknown_locations_and_zero_lots_do_not_match(self):
        self.assertIsNone(review.lot_key({'district':'SPU','mukim':'Mukim 1','lot_number':'0'}))
        self.assertIsNone(review.lot_key({'district':'SPU','mukim':'','lot_number':'123'}))
        self.assertIsNone(review.lot_key({'district':'SPU','mukim':'Mukim 1','lot_number':'Unknown'}))

    def test_distinct_sections_and_lot_types_remain_distinct(self):
        base={'district':'SPU','mukim':'Mukim 01','lot_number':'123','lot_type':'LOT'}
        self.assertNotEqual(review.lot_key(base),review.lot_key(base|{'lot_type':'PT'}))
        self.assertNotEqual(review.lot_key(base),review.lot_key(base|{'section':'2'}))
        self.assertEqual(review.lot_key(base),review.lot_key(base|{'district':'Seberang Perai Utara','mukim':'Mukim 1'}))

    def test_legacy_metadata_fingerprints_are_not_misreported_as_corrupt_bytes(self):
        legacy={'storage_path':'mjkp://doc/source.pdf','verification_remarks':'Rujukan terus ke lokasi asal MJKP (doc/source.pdf).'}
        self.assertEqual(review.checksum_semantics(legacy,{'checksum_status':'mismatch'}),'legacy_metadata_fingerprint_not_byte_checksum')
        self.assertEqual(review.checksum_semantics({'storage_path':'osc-papers://source.pdf'},{'checksum_status':'mismatch'}),'mismatch')

    def test_missing_file_is_explicit_and_never_accepted_as_evidence(self):
        result=review.extract_one((None,set()))
        self.assertEqual(result['status'],'unresolved_storage_root')
        self.assertEqual(result['references'],{})

    def test_bytes_are_checked_and_pdf_references_are_extracted(self):
        import pymupdf
        with tempfile.TemporaryDirectory() as folder:
            path=pathlib.Path(folder)/'evidence.pdf'
            pdf=pymupdf.open();page=pdf.new_page();page.insert_text((50,50),'MBSP/70/39-24/61 - Cadangan pembangunan di Lot 123, Mukim 1.');pdf.save(path);pdf.close()
            sha=hashlib.sha256(path.read_bytes()).hexdigest()
            result=review.extract_one((str(path),{sha}))
            self.assertEqual(result['checksum_status'],'verified')
            self.assertEqual(result['status'],'text_extracted')
            self.assertIn('MBSP/70/39-24/61',result['references'])
            self.assertEqual(review.extract_one((str(path),{'0'*64}))['checksum_status'],'mismatch')

if __name__=='__main__':unittest.main()
