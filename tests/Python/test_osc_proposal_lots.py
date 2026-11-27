import unittest
from scripts.osc.extract_phase1_papers import extract_location_and_lots, declared_lot_tokens


class ProposalLotsTest(unittest.TestCase):
    def test_masthead_and_objector_lots_do_not_replace_the_development_site(self):
        text = '''PERMOHONAN KEBENARAN MERANCANG UNTUK PEMBANGUNAN
JABATAN PERANCANG BANDAR | PKM 2 BRIF J/K MENDENGAR BANTAHAN
No. Rujukan: MBSP/70/30-47/9
PERMOHONAN KEBENARAN MERANCANG UNTUK CADANGAN BANGUNAN INDUSTRI
DI ATAS LOT - LOT 2625 - 2629, JALAN MACHANG INDAH 1, MUKIM 17,
SEBERANG PERAI TENGAH, PULAU PINANG.
UNTUK TETUAN : PENWELL PLASTICS ENTERPRISE SDN. BHD.
1. Nama & Alamat
3. Objektif: Mendengar bantahan pemilik tanah Lot 2753.
'''
        result = extract_location_and_lots(text)
        self.assertEqual([f'Lot {n}' for n in range(2625,2630)], result['lots'])
        self.assertEqual('Mukim 17', result['mukim'])
        self.assertEqual('Seberang Perai Tengah', result['district'])
        self.assertNotIn('BRIF', result['title'])
        self.assertNotIn('2753', result['title'])

    def test_ranges_lists_and_temporary_identifiers_remain_distinct(self):
        self.assertEqual(['Lot 10','Lot 11','Lot 12','Lot 20'], declared_lot_tokens('LOT-LOT 10 - 12, 20'))
        self.assertEqual(['PT 10','PT 11','Plot 5'], declared_lot_tokens('PT 10-11, PLOT 5'))
        self.assertEqual(['Lot 10 - 9000'], declared_lot_tokens('LOT 10-9000'))
        self.assertEqual(['Lot 10 - 2'], declared_lot_tokens('LOT 10-2'))


if __name__ == '__main__': unittest.main()
