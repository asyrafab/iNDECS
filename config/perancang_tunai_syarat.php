<?php

declare(strict_types=1);

/**
 * Standard PKM approval conditions ('Tunai Syarat') provided by Jabatan Perancang Bandar MBSP
 * during Bengkel URS iNDECS (`05 Ulasan Teknikal Syarat dan Keputusan/`):
 *  - Tunai Syarat - AI pindaan.docx
 *  - Tunai Syarat - tukarguna kepada hotel.docx
 *  - Tunai Syarat- Tadika Taska Pusat Jagaan TTPJ.doc
 */
return [
    'classifications' => [
        'kediaman_berstrata' => 'Pembangunan Kediaman Berstrata / Bertingkat',
        'kediaman_tidak_berstrata' => 'Pembangunan Kediaman Tidak Berstrata',
        'perniagaan_berstrata' => 'Pembangunan Perniagaan Berstrata / Bertingkat',
        'perniagaan_tidak_berstrata' => 'Pembangunan Perniagaan Tidak Berstrata',
        'industri_berstrata' => 'Pembangunan Industri Berstrata / Bertingkat',
        'industri_tidak_berstrata' => 'Pembangunan Industri Tidak Berstrata',
        'tukarguna_hotel' => 'Tukarguna kepada Hotel / Hotel Bajet',
        'tadika_taska_pusat_jagaan' => 'Tadika / Taska / Pusat Jagaan (TTPJ)',
    ],
    'clauses' => [
        [
            'code' => 'TS-001',
            'topic' => 'ULASAN-ULASAN JABATAN TEKNIKAL',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Pihak tuan dikehendaki menunai dan mencatatkan semua syarat-syarat jabatan teknikal, seperti yang dirujuk oleh Urusetia Pusat Setempat (OSC), di atas pelan susunatur.
Sesalinan ulasan jabatan tersebut perlulah disertakan kepada MBSP.',
        ],
        [
            'code' => 'TS-002',
            'topic' => 'KEPERLUAN MERUJUK UNTUK MENDAPAT NASIHAT MPFN DI BAWAH SUB SEKSYEN 22(2A) AKTA 172',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Permohonan ini perlu dirujuk kepada Majlis Perancangan Fizikal Negara (MPFN) memandangkan permohonan ini melibatkan cadangan pembangunan suatu perbandaran baharu bagi penduduk yang melebihi sepuluh ribu, atau meliputi suatu kawasan yang lebih daripada satu ratus hektar,(247 ekar) atau kedua-duanya.
Permohonan ini perlu dirujuk kepada Majlis Perancangan Fizikal Negara (MPFN) memandangkan permohonan ini melibatkan cadangan pembinaan infrastruktur atau kemudahan utama seperti berikut;
kerja-kerja infrastruktur negara seperti lapangan terbang, pelabuhan, landasan keretapi dan lebuhraya;
Kerja Kemudahan Negara seperi Pembinaan Empangan, sistem janakuasa utama dan tapak pembuangan sisa toksid.',
        ],
        [
            'code' => 'TS-003',
            'topic' => 'KAWASAN LAPANG',
            'classifications' => ['kediaman_tidak_berstrata'],
            'text' => 'Pembangunan kediaman secara hakmilik berasingan
Pihak pemaju dikehendaki menyediakan Kawasan Lapang sekurang-kurangnya 10% daripada keseluruhan kawasan pembangunan ini. Sila catatkan di atas pelan tapak tersebut akan diserahkan secara percuma kepada Kerajaan Negeri dan dibina mengikut fasa pembangunan.',
        ],
        [
            'code' => 'TS-004',
            'topic' => 'KAWASAN LAPANG',
            'classifications' => ['kediaman_berstrata'],
            'text' => 'Pembangunan kediaman secara hakmilik strata (landed 1 hingga 3 tingkat)
Pihak pemaju dikehendaki menyediakan kawasan lapang sekurang-kurangnya 10% daripada keseluruhan kawasan pembangunan ini.  Sila catatkan tapak kawasan lapang tersebut akan dijadikan harta bersama (Common Properties) dan dipindahmilik kepada Perbadanan Pengurusan.',
        ],
        [
            'code' => 'TS-005',
            'topic' => 'KAWASAN LAPANG',
            'classifications' => ['kediaman_berstrata'],
            'text' => 'Pembangunan kediaman secara hakmilik strata bertingkat(4 tingkat dan ke atas)
Pihak pemaju dikehendaki menyediakan kawasan lapang 4 mp bagi setiap individu atau 10% daripada keluasan kasar lot pembangunan  (Yang mana lebih tinggi). Sila catatkan tapak kawasan lapang tersebut akan dijadikan harta bersama (Common Properties) dan dipindahmilik kepada Perbadanan Pengurusan.
Penyediaan taman/kawasan lapang di atas bangunan boleh diambilkira sebanyak 70% bagi tujuan pengiraan kawasan lapang mengikut piawaian 4mp bagi setiap individu dan ianya mestilah dibuat secara terbuka manakala 30% lagi perlu disediakan secara fizikal di atas tanah. Kadar Penghunian bagi Negeri Pulau Pinang ialah 3.9 orang/unit(sumber: Keputusan JKPN Bil.5/2015 pada 20.04.2015 disahkan pada 29.05.2015)
Daripada 70% kawasan lapang di atas bangunan, 50% maksima kawasan lapang dibenarkan di podium berbumbung dan terbuka manakala 50% maksima kawasan lapang dibenarkan terbuka tanpa bumbung.
Ketinggian di antara podium dan tingkat atas bangunan (floor to floor) adalah 4.5 meter minima.
Hanya 30% daripada keluasan grasscrete untuk laluan bomba boleh dikira bagi penyediaan kawasan lapang.',
        ],
        [
            'code' => 'TS-006',
            'topic' => 'KAWASAN LAPANG',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Pembangunan kediaman yang melibatkan kedua-dua jenis hakmilik iaitu berstrata dan bukan strata
Bagi pembangunan kediaman yang melibatkan jenis hakmilik strata dan berasingan, pihak pemaju dikehendaki menyediakan kawasan lapang mengikut keperluan di setiap pecahan plot-plot pembangunan strata dan bukan strata yang dicadangkan. Sila catatkan tapak kawasan lapang yang disediakan di dalam plot pembangunan hakmilik berasingan akan diserah percuma kepada kerajaan Negeri dalam fasa pertama sebelum borang F (Perakuan Siap dan Pematuhan) dikeluarkan oleh PSP (Principal Submitting Person) manakala kawasan lapang yang disediakan di dalam plot pembangunan hakmilik yang berstrata akan dijadikan harta bersama (Common Properties) dan dipindahmilik kepada Perbadanan Pengurusan.
Sila tunjukkan dengan jelas di atas pelan, lokasi tapak untuk menempatkan alat permainan kanak-kanak di atas kawasan lapang tersebut dan aras tanah yang dicadangkan hendaklah sama aras dengan jalan.
Lokasi kawasan lapang hendaklah disediakan secara berpusat dan tidak disediakan di belakang unit-unit kediaman atau di kawasan yang tidak dapat digunapakai sepenuhnya untuk aktiviti penduduk.
Rekabentuk susun atur kawasan lapang perlu mewujudkan pengawasan semula jadi, tidak terpencil serta menggalakkan ruang pandangan dari pelbagai sudut.
Penyediaan kawasan hijau kecil (incidental) adalah perlu dielakkan dan rekabentuk tapak perlu menerapkan prinsip ‘Crime Prevention Through Environmental Design’ (CPTED).
Gili-gili (Walkway) berukuran 5 kaki perlu diperuntukkan di antara kawasan lapang dengan cadangan bangunan/kediaman bagi memisahkan kedua-dua komponen tersebut.
Tapak untuk kawasan lapang hendaklah disediakan berasingan daripada kolam tadahan/takungan yang berkedalaman lebih daripada   1 ½ kaki (450mm) (Wet Pond) dari aras jalan.
Kedalaman maksima untuk kolam tadahan kering (Dry Pond) di atas kawasan lapang yang dibenarkan adalah 1 ½ kaki (450mm) daripada aras jalan.
Saiz minima kawasan lapang adalah 0.25 ekar bagi pembangunan landed dengan bukaan minima 70 kaki dan bukaan minima 20 kaki bagi tanah lapang yang berbentuk linear.
Sila tunjukkan cara pengiraan kawasan lapang dalam bentuk jadual di atas pelan.',
        ],
        [
            'code' => 'TS-007',
            'topic' => 'KEMUDAHAN MASYARAKAT',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Kemudahan masyarakat yang perlu disediakan adalah kemudahan kawasan lapang mengikut kiraan 4mp bagi seorang dengan kadar isi rumah 3.9.
Peruntukan kawasan lapang adalah 30% di atas tanah dan 70% di atas bangunan.
Daripada 70% kawasan lapang di atas bangunan boleh dibenarkan hanya 50% maksima kawasan lapang di podium yang berbumbung dan terbuka manakala 50% adalah terbuka tanpa bumbung.
Ketinggian di antara podium dan tingkat atas bangunan (floor to floor) adalah 4.5 meter minima.
Hanya 30% daripada keluasan grasscrete untuk laluan bomba boleh dikira bagi penyediaan kawasan lapang.',
        ],
        [
            'code' => 'TS-008',
            'topic' => 'DEWAN ORANG RAMAI/ PUSAT KOMMUNITI',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Pembangunan kediaman secara hakmilik berasingan
Pihak pemaju dikehendaki menyediakan ______ tapak dewan orang ramai dan membina bangunannyaserta dipagar. Sila catatkan tapak dan bangunan tersebut akan dipindahmilik kepada MBSP dengan bayaran namaan RM 1.00mengikut fasa pembangunan sebelum borang F (Perakuan Siap dan Pematuhan) dikeluarkan oleh PSP (Principal Submitting Person)',
        ],
        [
            'code' => 'TS-009',
            'topic' => 'DEWAN ORANG RAMAI/ PUSAT KOMMUNITI',
            'classifications' => ['kediaman_berstrata'],
            'text' => 'Pembangunan kediaman bertingkat hakmilik berstrata
Pemaju dikehendaki menyediakan ______ unit untuk pusat komuniti /dewan orang ramai secara berasingan atau di tingkat bawah rumah pangsa/apartment  bagi setiap plot yang dicadangkan. Sila catatkan pusat komuniti/dewan orang ramai tersebut akan dijadikan harta bersama (Common Properties) dan dipindahmilik kepada perbadanan pengurusan.',
        ],
        [
            'code' => 'TS-010',
            'topic' => 'DEWAN ORANG RAMAI/ PUSAT KOMMUNITI',
            'classifications' => ['kediaman_berstrata'],
            'text' => 'Pembangunan kediaman secara landed strata
Pemaju dikehendaki menyediakan tapak dan bangunan pusat komuniti /dewan orang ramai. Sila catatkan pusat komuniti/dewan orang ramai tersebut akan dijadikan harta bersama (Common Properties) dan dipindahmilik kepada perbadanan pengurusan.
Ukuran minima tapak dan bangunan pusat komuniti adalah seperti berikut:-
Tapak/Bangunan Dewan Tidak Dibenarkan Dicadangkan Bersebelahan Dengan Surau.
Bagi pemajuan hakmilik berasingan pemaju dikehendaki menyediakan Tempat Letak Kereta untuk setiap 500 kp atau  minima 2 petak.',
        ],
        [
            'code' => 'TS-011',
            'topic' => 'GERAI PENJAJA',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Bagi pembangunan melibatkan 999 unit kediaman/ komersil dan ke bawah
Pemaju dikehendaki menyediakan geraipenjaja dengan membina gerai dengan keluasan lantai 10 kaki x 12 kaki setiap unit mengikut keperluan penyediaan pusat penjaja seperti berikut;
Syarat-syarat am penjaja
Lokasi pusat penjaja yang disediakan hendaklah dicadangkan di jalan utama.
Tempat letak kenderaan 1.2 petak untuk setiap unit.
Pemaju perlu menyediakan sebuah pusat pungutan sampah mengikut spesifikasi Jabatan Perkhidmatan Perbandaran MBSP untuk pasar awam / pusat penjaja yang disediakan.
Semua pembinaan pusat penjaja dan pasar awam hendaklah mengambil kira akses kepada OKU, TLK OKU dan tandas OKU.
Lokasi ruang niaga hendaklah terletak di jalan utama atau di lokasi yang strategik.
Bagi kediaman Berstrata – pusat penjaja / pasar awam perlu dibina di luar plot kawasan pemajuan berstrata tersebut.
Pihak perunding dikehendaki menunjukkan lakaran kasar susunatur gerai di atas tapak penjaja/pasar awam mengikut Garis Panduan Rekabentuk Dan Piawaian Spesifikasi Kompleks Gerai Penjaja Dan Pusat Pengumpulan Sampah Milik Majlis Bandaraya Seberang Perai dan spefikasi yang ditetapkan oleh MBSP termasuk Tempat Letak Kereta, tandas, ruang makan dan sebagainya.
Syarat dan keperluan untuk penyediaan kompleks gerai penjaja dan bilangan unit gerai penjaja, adalah tertakluk kepada ulasan daripada Jabatan Perlesenan MBSP.
Cadangan susunatur tapak gerai hendaklah dipersetujui oleh Jabatan Bangunan dan Jabatan Pelesenan.',
        ],
        [
            'code' => 'TS-012',
            'topic' => 'PASAR AWAM',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Bagi pembangunan melibatkan 1000 unit kediaman/ komersil dan ke atas
Pihak pemaju dikehendaki menyediakan pasar awam dengan 75 unit gerai bagi 1000 unit kediaman/ komersil yang pertama dan tambahan 25 unit gerai bagi setiap tambahan 500 unit rumah/komersil.',
        ],
        [
            'code' => 'TS-013',
            'topic' => 'TADIKA',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Bagi Skim Kediaman Jenis Landed
Pemaju dikehendaki dikehendaki menyediakan __xxx__ (tadika / taska / pusat jagaan  kanak-kanak) dan ditandakan dengan jelas di atas pelan mengikut nisbah seperti berikut;
Keluasan ruang lantai minima unit tadika/ taska/ pusat jagaankanak-kanak hendaklah tidak kurang daripada 900 kaki persegi setiap unit.
Lokasi tapak tadika/ taska/ pusat jagaan kanak-kanak hendaklah bersebelahan dengan kawasan lapang.',
        ],
        [
            'code' => 'TS-014',
            'topic' => 'TADIKA',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Bagi Skim Kediaman Jenis Berbilang Bertingkat
Bagi skim kediaman jenis berbilang tingkat, pemaju dikehendaki menyediakan tapak dan bangunan tadika berasingan tetapi jaraknya berhampiran dengan unit kediaman. Tadika tersebut hendaklah dipindah milik kepada Perbadanan Pengurusan.
Atau
Menyediakan 1 unit tadika di tingkat bawah dengan keluasan minima 900kp. Sila tandakan unit tersebut dengan jelas di atas pelan. Unit tersebut hendaklah dipindah milik kepada Perbadanan Pengurusan.',
        ],
        [
            'code' => 'TS-015',
            'topic' => 'SEKOLAH',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Sekiranya jumlah unit kediaman yang dicadangkan oleh pemaju berjumlah 1,250 unit dan ke atas maka pihak pemaju dikehendaki memperuntukkan (set aside) dan diserahkan tapak yang direzabkan untuk sekolah kepada kerajaan negeri. Keluasan tapak adalah tertakluk kepada ulasan Jabatan Pendidikan Negeri Pulau Pinang.
Sebarang rayuan untuk tidak menyediakan tapak sekolah secara fizikal hendaklah mendapat pertimbangan dan kelulusan Jawatankuasa Perancang Negeri.
Penyerahan tapak sekolah yang disediakan hendaklah diserahkan kepada Kerajaan Negeri Secara Percuma.',
        ],
        [
            'code' => 'TS-016',
            'topic' => 'SURAU',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Keperluan penyediaan surau (kawasan kediaman bertanah)
Bilangan surau
Keluasan surau bertanah
NOTA:
Luas tapak termasuk jalan masuk, tempat letak kenderaan.
Luas Bangunan Termasuk Ruang Solat Lelaki, Perempuan (Tidak Termasuk Ruang Wuduk, Setor Dan Tandas).
Ukuran minima bukaan tapak surau ialah 50 kaki.
Orientasi bangunan surau mestilah menghadap kiblat dengan merujuk Jabatan Mufti Negeri Pulau Pinang.
Jika pembinaan surau melebihi daripada satu di dalam satu kawasan maka boleh disatukan bagi mendapatkan saiz tapak dan bangunan yang lebih luas.
Surau yang telah lengkap dan siap dibina perlu diserahkan kepada MAINPP.
Kadar kiraan sumbangan surau boleh dirujuk di bab tawaran sumbangan.
Bagi pemajuan berstrata surau perlu di sediakan secara berasingan dan diluar skim kediaman berstrata serta mempunyai laluan masuk berasingan.',
        ],
        [
            'code' => 'TS-017',
            'topic' => 'SURAU',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Keperluan penyediaan surau (kawasan kediaman bertingkat)
Bilangan surau
Nota:
Luas bangunan termasuk ruang solat lelaki perempuan (tidak termasuk ruang wuduk, setor dan tandas).
Keluasan surau di atas hanya terpakai bagi kediaman bertingkat bersaiz 1000 kaki persegi ke atas.
Surau harus disediakan berasingan daripada bangunan dan tidak dibenarkan di dalam bangunan, tingkat atas dan tempat letak kenderaan (kecuali dengan kebenaran MAINPP).
Orientasi bangunan surau mestilah mengadap kiblat dengan merujuk jabatan Mufti Negeri Pulau Pinang.
Surau wajib disediakan bagi perumahan kos rendah, sederhana rendah dan rumah mampu milik.
Surau yang disediakan harus dipecah bahagi (subdivide).
Surau yang telah lengkap dan siap dibina perlu diserahkan kepada MAINPP.
Jika pembangunan yang melebihi 3 ekar harus menyediakan tapak dan bangunan surau seperti jadual di perkara 5.2 (b).',
        ],
        [
            'code' => 'TS-018',
            'topic' => 'SURAU',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Keluasan surau rumah mampu milik kos sederhana rendah & kos rendah bersaiz kurang 1000 kaki persegi ke bawah adalah seperti yang ditunjukkan jadual dibawah.
Nota:
Luas Bangunan Termasuk Ruang Solat Lelaki, Perempuan (Tidak Termasuk Ruang Wuduk, Setor Dan Tandas)
Bagi pembangunan 31 unit kediaman kebawah, pihak pemaju tertakluk kepada bayaran sumbangan kewangan bagi menggantikan tapak surau mengikut perkiraan 0.39mps bagi setiap unit kediaman. Walaubagaimanapun, penyediaan surau tertakluk kepada ulasan terkini pihak MAINPP.',
        ],
        [
            'code' => 'TS-019',
            'topic' => 'MASJID',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Kawasan Kediaman Bertanah atau Bertingkat
1 tapak masjid perlu disediakan bagi pembangunan yang melebihi 1,269 unit rumah.
Keluasan tanah bagi tapak masjid adalah 3 ekar minima bagi kawasan Seberang Perai.
Zon penampan yang disediakan perlu berseuaian dengan guna tanah persekitaran.
Jalan boleh diambil kira sebagai zon penampan dan sekurang-kurangnya jalan berkelebaran 40 kaki ke atas dengan mengambil kira lokasi perletakan bangunan masjid supaya tidak berdekatan dengan bangunan/tapak ibadat agama lain sedia ada di persekitaran ataupun dalam pemajuan yang sama.
Pembangunan seperti pejabat kerajaan, perumahan kos rendah, sederhana rendah, kawasan lapang, sekolah, klinik dan seumpamanya boleh diambil kira sebagai zon penampan.
Walaubagaimanapun, penyediaan masjid tertakluk kepada ulasan terkini pihak MAINPP.',
        ],
        [
            'code' => 'TS-020',
            'topic' => 'MASJID',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata'],
            'text' => 'Pembangunan Yang Melibatkan Kompleks Komersial Dan Hotel
Pemaju dikehendaki menyediakan sebuah ruang solat / surau untuk pekerja / pengunjung beragama Islam di dalam kompleks perniagaan / hotel minima 900 kp dicadangkan dan ditunjukkan di atas pelan. Lokasi perletakan ruang solat tersebut hendaklah bersesuaian serta tidak terpencil. (tertakluk kepada ulasan MAINPP).',
        ],
        [
            'code' => 'TS-021',
            'topic' => 'TAPAK RUMAH IBADAT BUKAN ISLAM (RIBI)',
            'classifications' => ['kediaman_tidak_berstrata'],
            'text' => 'Pembangunan yang melibatkan kediaman hakmilik berasingan
Pihak pemaju dikehendaki menyedikan tapak RIBI berukuran 0.1 mp bagi setiap individu atau 0.39 mp. bagi setiap unit kediaman. Sila catatkan di atas pelan, tapak tersebut akan diturap, disediakan longkang dan dipagar serta dipindah milik kepada MBSP dengan bayaran namaan RM1.00 serentak dengan fasa pertama.',
        ],
        [
            'code' => 'TS-022',
            'topic' => 'TAPAK RUMAH IBADAT BUKAN ISLAM (RIBI)',
            'classifications' => ['perniagaan_berstrata'],
            'text' => 'Pembangunan yang melibatkan kediaman hakmilik strata
Pihak pemaju dikehendaki menyedikan tapak RIBI berukuran 0.1 mp bagi setiap individu atau 0.39 mp. bagi setiap unit kediaman. Sila catatkan di atas pelan, tapak tersebut akan diturap, disediakan longkang dan dipagar serta dipindah milik kepada Perbadanan Pengurusan.
Tapak RIBI yang disediakan di dalam plot kediaman berstrata  tidak dibenarkan dicadang dibawah atau di dalam bangunan.
Sekiranya pemaju mengemukakan rayuan untuk mengecualikan penyediaan tapak RIBI secara fizikal maka ianya perlu disertakan dengan lokasi sediada tapak ribi yang terdekat.',
        ],
        [
            'code' => 'TS-023',
            'topic' => 'TEMPAT LETAK KENDERAAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Pihak pemaju dikehendaki menyediakan dan membina tempat letak kereta / motosikal / lori secukupnya secara fizikal. Lokasi tempat letak motosikal hendaklah diagihkan secara menyeluruh di dalam kawasan pembangunan.
Sila tunjukkan petak-petak tersebut di atas pelan lantai cadangan setiap tingkat dan nomborkannya.
Pihak Pemaju dikehendaki menyediakan ruang penanaman bagi setiap lima (5) petak tempat letak kereta pada ukuran minium 1.5m lebar x 5.0 m panjang bagi tempat letak kereta 90 darjah. Bagi tempat letak kereta parallel pada ukuran 1.5m lebar x 2.5 m panjang. (Syarat ini tertakluk kepada ulasan Jabatan Landskap).',
        ],
        [
            'code' => 'TS-024',
            'topic' => 'TEMPAT LETAK KENDERAAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Bagi Cadangan Pembangunan Bertingkat / Bercampur
Sila tandakan di atas pelan untuk membezakan petak-petak letak kereta yang dicadangkan untuk perniagaan, hotel, kediaman, pelawat dan sebagainya.
Sila sertakan cara perkiraan tempat letak kenderaan dalam bentuk jadual di atas pelan mengikut kaedah kiraan seperti berikut:
Piawaian Tempat Letak Kereta Perniagaan',
        ],
        [
            'code' => 'TS-025',
            'topic' => 'TEMPAT LETAK KENDERAAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Piawaian Tempat Letak Kereta Kediaman',
        ],
        [
            'code' => 'TS-026',
            'topic' => 'TEMPAT LETAK KENDERAAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Tempat letak kereta OKU
Keperluan tempat letak kereta bagi golongan kurang upaya untuk semua jenis pembangunan adalah seperti berikut: -
Tempat letak kereta untuk OKU hendaklah disediakan berhampiran dengan “lift” bagi pembangunan bertingkat atau paling hampir dengan “ramp” yang akan disediakan untuk ke premis/bangunan yang dicadangkan.
Tempat letak kereta bagi golongan kurang upaya hendaklah disediakan di kawasan yang paling dekat dengan laluan keluar masuk ke dalam bangunan.
Ruang diantara tempat letak kereta OKU dengan laluan keluar masuk perlu mempunyai keleberan yang mencukupi, termasuk penggunaan kerusi roda.
Keluasan tempat letak kereta OKU untuk di garaj atau tempat khas adalah 7.3 meter panjang dan 4.5 meter lebar.
Ramp juga harus disediakan di laluan yang mempunyai perubahan ketinggian. Tahap kecerunan yang dibenarkan adalah kurang daripada 8.3 peratus. Sila tunjukkan di atas pelan kedudukan ramp yang dicadangkan.
Kelebaran minimum ramp hendaklah 1.0 meter dan panjang maksimum adalah 10.0 meter.
Keluasan petak OKU yang sesuai adalah 5400 mm panjang dan 3600 mm lebar, termasuk ‘transfer area’ dan dibezakan dari petak umum menggunakan tanda, simbol dan warna. Simbol dan garis sempadan warna putih di atas latar belakang warna biru (Biru Seamaster Neptune 9331 : Kod 9300H)
Tempat Letak Kereta Wanita/ Warga Emas
Wanita berseorangan / warga emas 7% daripada keseluruhan jumlah TLK.
Wanita mengandung / bersama kanak-kanak 7% daripada keseluruhan TLK.
Perletakan TLK wanita/ wanita mengandung perlulah terletak paling hampir dengan lobi lif atau pintu masuk bangunan dan berhubung dengan  laluan OKU.
Keutamaan penyediaan TLK tersebut adalah aras bawah (ground floor) dan diikuti dengan tingkat seterusnya tidak terletak di laluan cul de sac.
Simbol mestilah disediakan di kawasan letak kereta samada diluar atau dalam bangunan dan dapat dilihat dengan jelas apabila memasuki kawasan tempat letak kereta tersebut.
Tanda arah menunjukkabn ke ruang TLK berkenaan perlu disediakan mengikut piawaian Universal Design. (Mestilah ditunjukkan dengan jelas arah dan ditandakan pada dinding/ tiang dan petak kereta).
Pemandu wanita berseorangan/ warga emas/ wanita mengandung 2.5m x 5m (8’ x 16’) minimum.
Wanita bersama kanak-kanak 3.6m x 5.4m (12’ x 18’) minimum.
Dua petak TLK yang berkongsi transfer area hendaklah mempunyai lebar 6.3m.
Penyediaan TLK wanita berseorangan/ warga emas/ wanita mengandung/ wanita bersama kanak-kanak adalah terpakai di bangunan komersial (bangunan kompleks berstrata/hotel), terminal pengangkutan, institusi awam (hospital) dan kawasan rekreasi.',
        ],
        [
            'code' => 'TS-027',
            'topic' => 'TEMPAT LETAK KENDERAAN',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Bagi tempat letak kenderaan berpusat, pihak pemaju dikehendaki pindahmilik tapak tersebut kepada MBSP dengan bayaran namaan RM1.00. (Sila catatkan di atas pelan)
Ukuran Laluan Tempat Letak Kereta Berpusat
Laluan untuk satu hala  -  20 kaki
Laluan untuk 2 hala - 24 kaki
(Sila tunjukkan arah laluan trafik )
CPTED:  Pihak pemaju dikehendaki memastikan bangunan menghadap ke arah tempat letak kereta berpusat. Tempat letak kereta berpusat tidak dibenarkan untuk disediakan di bahagian belakang bangunan dan tempat yang tersorok.
Untuk tempat letak kereta bagi kedai/industri berkembar dan kedai/industri sesebuah, pemaju perlu menyediakan laluan masuk selebar 20 kaki.
Bagicadangan perniagaan dan industri jenis berkembar, yang mencadangkan laluan dalaman berkelebaran 20 kaki, cadangan tempat letak kereta tidak dibenarkan disisi dan disebelah belakang bangunan tersebut.
Bagi tempat letak kenderaan di `basement\' atau di dalam bangunan bertingkat, pihak pemaju dikehendaki menyatakan/tunjukkan dengan jelas dan terperinci petak-petak tempat letak kenderaan dalam pelan lantai setiap tingkat yang dicadangkan.
Bagi skim pembangunan bercampur (mix development) pemaju dikehendaki menyatakan/ menunjukkan dengan jelas di atas pelan tempat letak kereta untuk unit kediaman,  komersil dan tempat letak kereta pelawat serta membezakannya.
Tempat letak kenderaan yang dicadangkan di atas rezab jalan utama dan lorong belakang/sisi adalah tidak dibenarkan kecuali satu rezab tempat letak kereta berasingan disediakan. Tapak tersebut hendaklah diserahkan dengan percuma kepada Kerajaan Negeri.
Petak tempat letak kenderaan yang berdekatan dengan pili bomba hendaklah mempunyai jarak 10 kaki dari kedudukan pili bomba tersebut.',
        ],
        [
            'code' => 'TS-028',
            'topic' => 'TEMPAT LETAK KENDERAAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Syarat Penyediaan EVCB bagi Pembangunan Baharu
Semua pembangunan baharu di kawasan MBSP adalah disyaratkan penyediaan EVCB semasa di peringkat permohonan Kebenaran Merancang tertakluk kepada jenis pembangunan seperti berikut :
Penyediaan EVCB bagi pembangunan selain yang dinyatakan di atas adalah tertakluk kepada cadangan pemaju. Sebarang pertambahan bilangan EVCB melebihi keperluan minimum adalah dibenarkan dan digalakkan.
Sekurang-kurangnya 50% daripada keperluan penyediaan bilangan EVCB hendaklah dipasang peranti jenis arus terus (direct current - DC). Lokasi EVCB dan jenis peranti hendaklah dinyatakan dengan jelas di atas pelan Kebenaran Merancang.
Penyediaan EVCB adalah tambahan daripada keperluan TLK pembangunan dan tidak boleh diambil kira sebagai sebahagian daripada jumlah keseluruhan TLK biasa dalam pembangunan berkenaan.
EVCB di pembangunan bukan strata hendaklah diserahkan kepada MBSP mengikut spesifikasi ditetapkan oleh Jabatan Kejuruteraan manakala EVCB di pembangunan strata hendaklah dijadikan harta bersama dan disertakan perjanjian pengoperasian dengan Badan Pengurusan Bersama (JMB).
Bagi penyediaan kemudahan EVCB yang perlu diserahkan kepada Majlis, pemaju hendaklah memastikan penyediaan kemudahan utiliti elektrik termasuk pendawaian dan kabel dari sumber bekalan utama hingga ke lokasi TLK yang dicadangkan dilaksanakan terlebih dahulu.
Pihak pemaju hendaklah menyediakan kemudahan sambungan (plug point) atau terminal bekalan kuasa di lokasi tersebut bagi tujuan pemasangan peranti pengecasan kenderaan elektrik (Electric Vehicle Charge Point – EVCP) oleh pihak Charge Point Operator (CPO) sebelum Sijil Perakuan Siap dan Pematuhan (CCC) dikeluarkan.
Saiz minimum adalah sama seperti TLK bukan EV dan tertakluk kepada garis panduan dan piawaian tempat letak kenderaan MBSP yang berkuatkuasa.
Sekiranya EVCB dibina berhampiran parit atau longkang sama ada terbuka mahupun tertutup, hendaklah dipastikan kawasan berhampiran lurang penyelenggaraan mestilah bebas daripada sebarang halangan bagi membolehkan jentera menjalankan kerja-kerja pembersihan dan penyelenggaraan pada masa hadapan.
Mengikut Garis Panduan EVCB di Kawasan MBSP yang diluluskan JPN Bil. 3/2026 pada 31 Mac 2026',
        ],
        [
            'code' => 'TS-029',
            'topic' => 'RUMAH KOS RENDAH (RMM A) DAN KOS SEDERHANA RENDAH (RMM B)',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Pihak pemaju adalah dikehendaki untuk memperuntukkan kuota pembinaan RMM  pada kadar minima 30% tambahan kepada jumlah unit perumahan yang dicadangkan untuk setiap pembangunan yang melebihi 150 unit.
Unit-unit RMM hendaklah dijual kepada senarai pembeli daripada Bahagian Perumahan Negeri dengan jualan setiap unit berdasarkan harga yang ditentukan oleh Pihak Berkuasa Negeri.
Pematuhan penyediaan Rumah Kos Rendah (RMM A) dan Kos Sederhana Rendah (RMM B)
Pematuhan RMM C boleh dipatuhi juga dengan menggunakan kuota RMM C dari pemajuan RMM 100% dari unit kawalan Kerajaan Negeri. Bagi unit pasaran terbuka penggunaan kuota adalah tidak dibenarkan.',
        ],
        [
            'code' => 'TS-030',
            'topic' => 'PENGALIRAN AIR TERAKHIR',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Sila tunjukkan dengan jelas arah aliran air pemaritan hingga ke tempat pengeluaran air yang terakhir untuk projek tersebut di atas pelan susunatur.
Sila catatkan persetujuan dan tandatangan dari tuan tanah di atas pelan sekiranya cadangan parit melibatkan lot-lot persendirian.',
        ],
        [
            'code' => 'TS-031',
            'topic' => '“GATED COMMUNITY” (PEMBANGUNAN BERSTRATA) BAGI PERUMAHAN / PERNIAGAAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata'],
            'text' => 'Sila catatkan tajuk permohonan dengan jelas, jenis hakmilik strata bagi pembangunan yang dicadangkan.
Keluasan Maksima setiap skim pembangunan strata bertanah (landed) mestilah tidak melebihi 10 hektar (200-500 unit kediaman setiap skim)
Keluasan Minima setiap skim pembangunan mestilah tidak kurang daripada 1 ekar bagi kediaman bertingkat dan 1 hektar (2.471 ekar) bagi kediaman “landed”. (*Masih tertakluk pada kawalan pembangunan sekitar.)
Pihak pemaju dikehendaki menunjukkan dengan jelas di atas pelan garisan  sempadan plot hakmilik strata yang dicadangkan dan mencatatkan di sempadan plot tersebut akan dibina tembok/dipagar/pemisah.
Cadangan jalan di dalam kawasan berstrata hendaklah diwarnakan dengan warna “grey” dan diselenggara oleh Perbadanan Pengurusan.
Jalan/laluan dalaman skim berstrata;
Pihak pemaju dikehendaki menyediakan bangunan pejabat pengurusan untuk kegunaan Perbadanan Pengurusan (MC). Sila catatkan di atas pelan bangunan pejabat dan tapak tersebut akan diserah kepada Perbadanan Pengurusan.
Sila sediakan laluan belakang “walk way” atau laluan utiliti atau ruang lanskap (Jogging Track) sekurang-kurangnya 4 meter di bahagian belakang unit kediaman termasuk yang bersempadan dengan lot berjiran dan dijadikan harta bersama serta dipindahmilik kepada Perbadanan Pengurusan bagi rumah “Town House”/rumah teres “landed strata” yang dicadangkan. Sekiranya dicadangkan sebagai ruang lanskap/jogging track ianya boleh diambilkira di dalam pengiraan kawasan lapang.
Bagi cadangan kediaman jenis teres, berkembar dan sesebuah sila sediakan anjakan sekurang-kurangnya 2 meter di bahagian belakang dan tepi antara unit kediaman dan sempadan plot cadangan.
Sila tunjukkan pelan keratan rentas, pandangan sisi, pandangan hadapan dan pelan lantai setiap tingkat bangunan yang dicadangkan bagi kediaman jenis bertingkat.
Sila tunjukkan dengan jelas kedudukan pondok pengawal dan arah  laluan keluar masuk. Anjakan pondok pengawal dengan jalan utama/garisan sempadan adalah 2 meter dan anjakan dari jalan dalaman adalah tertakluk kepada kesesuaian.
Saiz pondok pengawal hendaklah sekurang-kurangnya berukuran 1.8 meter x 2.4 meter. (Kemudahan tandas perlu disediakan jika tiada tandas berdekatan pondok pengawal).
Rekabentuk laluan keluar masuk perlu mempunyai ciri-ciri keselamatan melalui penyediaan “road hump” dan pemasangan cctv.
Pemasangan “boom gate” di pintu masuk adalah tidak dibenarkan jika ia melibatkan jalanraya awam.
Jarak minima “Boom Gate” dari pintu laluan keluar masuk adalah 50 kaki.
Pihak pemaju perlu menyediakan sekurang-kurangnya 2 pintu laluan seperti berikut: -
Pintu pertama digunakan sebagai laluan keluar masuk utama.
Pintu kedua digunakan sebagai laluan keluar masuk yang akan dibuka ketika kecemasan.
Sila tunjukkan dengan jelas bilangan tempat letak kenderaan di dalam pelan lantai setiap tingkat bangunan yang dicadangkan bagi kediaman jenis bertingkat.
Sila tunjukkan “Foot Print” Bangunan yang dicadangkan dengan jelas di atas pelan.
Untuk kediaman jenis zero lot banglo/ rumah sesebuah/ rumah berkembar / rumah teres (HAKMILIK STRATA) pihak pemaju dikehendaki menyediakan anjakan hadapan 6 meter (20 kaki), anjakan sisi dan belakang 2 meter.
Untuk kediaman rumah teres (HAKMILIK STRATA) pihak pemaju dikehendaki menyediakan anjakan hadapan 6 meter (20 kaki), anjakan sisi dan belakang 2 meter.',
        ],
        [
            'code' => 'TS-032',
            'topic' => 'STESYEN MINYAK',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata'],
            'text' => 'Hendaklah dibina dalam jarak yang bersesuaian dengan persimpangan, selekoh puncak bukit dan lain-lain halangan.
Tidak dibenarkan dibina dalam kawasan taman perumahan tetap sediada, kawasan rekreasi dan padang awam.
Tidak dibenarkan dibina di rezab jalan yang mempunyai rezab kurang 50 kaki (15.2m) .
Tidak boleh dibina bertentangan dengan stesyen sediada KECUALI terdapat pembahagi jalan (Median) yang memisahkan laluan.
Tidak dibenarkan dibina bertentangan pembukaan pemisah jalan (break in central median strip).
Hendaklah dibina sekurang-kurangnya 150 meter dari persimpangan Jalan Persekutuan.
Luas tapak kasar bagi stesyen minyak adalah 1.5 hingga 2.0 ekar dan luas tapak bersih tidak termasuk jalan susur atau pelebaran jalan adalah 0.57 ekar.
Ukur lebar minima bahagian hadapan stesyen adalah 200 kaki (61 meter).
Semua struktur hendaklah dibina sekurang-kurangnya 20 kaki (6.1 meter) dari garisan sempadan bersama.
mematuhi garisan bangunan 30 meter dari bangunan kediaman bagi tangki bawah tanah. Sila tunjukkan dengan jelas di atas pelan jarak ukuran pam minyak/tangki simpanan minyak dengan bangunan garisan sempadan kediaman terdekat.
Lebar laluan sirkulasi dalaman tidak kurang daripada 20 kaki (6.1 meter) dan hanya laluan dalaman sehala sahaja dibenarkan (Diwarnakan dengan warna ‘Grey’).
Pam Diesel hendaklah dibina 20 kaki dari sempadan jalan susur.
Tembok konkrit setinggi 10 kaki (3 meter) perlu dibina di sepanjang sempadan stesyen minyak dan dicatatkan di atas pelan.
Mematuhi syarat dan garispanduan daripada Jabatan Alam Sekitar.
Permohonan ini tertakluk kepada Garispanduan Perancangan Stesyen Minyak Di Negeri Pulau Pinang 2020.',
        ],
        [
            'code' => 'TS-033',
            'topic' => 'KAWASAN TADAHAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Tapak untuk kawasan tadahan basah hendaklah dipagar dan diserahkan dengan percuma kepada Pihak Berkuasa Negeri.
Kelulusan daripada JPS hendaklah diperolehi terlebih dahulu mengenai saiz dan kesesuaian tapak yang dicadangkan.
Tapak kolam tadahan/takungan basah (Wet Pond) hendaklah disediakan berasingan daripada kawasan lapang.
Sekiranya kolam tadahan kering (Dry Pond) disediakan di dalam kawasan lapang maka kedalaman maksima yang dibenarkan hanyalah 1½kaki (450mm) dari aras jalan dan tapak untuk perletakan alat permainan hendaklah dicadangkan sama aras dengan jalan.
Kolam takungan yang dicadangkan dibawah tanah (Underground Detention  Pond) yang melibatkan tapak yang akan diserah kepada kerajaan atau MBSP adalah tidak dibenarkan kecuali di dalam kawasan hakmilik strata yang akan diselenggara oleh Perbadanan Pengurusan atau dibawah hakmilik pemaju.',
        ],
        [
            'code' => 'TS-034',
            'topic' => 'TAPAK MENARA TELEKOMUNIKASI',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Penyediaan tapak menara telekomunikasi hendaklah disediakantertakluk kepada ulasan pihak SKMM dan tapak tersebut hendaklah diserah secara percuma kepada Kerajaan Negeri.',
        ],
        [
            'code' => 'TS-035',
            'topic' => 'PANGSAPURI PERKHIDMATAN (SERVICE APARTMENT)',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata'],
            'text' => 'Pembangunan pangsapuri perkhidmatan hanya dibenarkan di kawasan sempadan pertumbuhan bandar (UGB) dan zon pembangunan berorientasikan transit (TOD) berdasarkan Draf Rancangan Tempatan Seberang Perai.
Pembangunan pangsapuri perkhidmatan hendaklah mengaplikasikan konsep “Green Building”.
Kadar bayaran pemajuan yang melebihi plot ratio 2:1 akan dikenakan caj peningkatan infrastruktur.
Kemudahan masyarakat yang perlu disediakan adalah kemudahan kawasan lapang mengikut kiraan 4mp bagi seorang individu dengan kadar isi rumah 3.9orang/ unit.
Permohonan bagi tujuan pemajuan pangsapuri perkhidmatan dibawah hakmilik strata adalah dikenakan syarat penyediaan 30% Rumah Kos Sederhana Rendah (RMM Jenis B / LMC) bagi pemajuan melebihi 150 unit.
Permohonan bagi penyediaan RMM Jenis B / LMC yang disyaratkan hendaklah dikemukakan serentak dengan permohonan pangsapuri perkhidmatan.
Semua unit rumah RMM Jenis B / LMC tersebut hendaklah dibina serentak dalam fasa pertama pemajuan pangsapuri perkhidmatan.
Kiraan tempat letak kenderaan
Tempat Letak Kereta (TLK)
2 petak bagi setiap unit pangsapuri perkhidmatan
Tambahan 20% petak untuk pelawat
1 petak bagi setiap 500 kaki persegi untuk perniagaan retail
Lif hendaklah disediakan di setiap tingkat TLK
TLK Orang Kelainan Upaya (TLK OKU)
2% daripada jumlah TLK atau tidak melebihi maksimum 5 petak
Diletakkan berdekatan dengan lif dan ramp
Disediakan kemudahan ramp dan railing
Rekabentuk hendaklah dirujuk kepada Garispanduan Perancangan Rekabentuk Sejagat yang telah disahkan oleh Majlis Penuh pada 23 November 2011
Tempat Letak Motosikal (TLM)
1 petak bagi setiap unit pangsapuri perkhidmatan
Petak Pengecasan Kenderaan Elektrik (EVCB) - mengikut Garis Panduan EVCB di Kawasan MBSP yang diluluskan  JPN Bil. 3/2026 pada 31 Mac 2026
Tempat Letak Bas
Minimum 1 petak dengan ukuran 3 meter lebar x 12 meter panjang
Pihak pemaju boleh membayar sumbangan jika gagal menyediakan  TLK 5% kurang daripada keperluan syarat yang ditetapkan. Manakala bagi yang tidak dapat menyediakan lebih daripada 5% daripada yang disyaratkan perlu menyediakan secara fizikal.
Pemajuan ini hendaklah mematuhi garis panduan perancangan dan pembangunan pangsapuri perkhidmatan di kawasan Majlis Bandaraya Seberang Perai (2024).',
        ],
        [
            'code' => 'TS-036',
            'topic' => 'SOHO',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata'],
            'text' => 'Hanya dibenarkan di zon komersial/perdagangan.
Kawasan pemakaian: -
Butterworth (Seksyen 1-4)
Bukit Mertajam (Seksyen 1-6)
Batu Kawan (Pusat Kejiraan 4)
Pembangunan pangsapuri perkhidmatan hendaklah mengaplikasikan konsep “Green Building”
Ruang lantai minima 450kp dan maksima 900kp
Anjakan bangunan dari sempadan gunasama adalah seperti berikut: -
4 tingkat dan kebawah= 10 kaki
5 tingkat = 15 kaki
6 tingkat ke atas = 20 kaki
Antara banguan dengan bangunan (di atas tanah)
Jarak antara bangunan dan bangunan minima 40 kaki
Antara bangunan dengan bangunan ( di atas podium)
4 tingkat dan kebawah= 20 kaki
5 tingkat = 30 kaki
6 tingkat ke atas = 40 kaki
Kadar bayaran pemajuan
Bagi ruang lantai yang melebihi nisbah plot ratio yang dibenarkan 2:1 adalah RM 5.25 sekaki persegi. (pegiraan nisbah plot berdasarkan GFA)
Tempat letak kenderaan
Keperluan tempat letak kereta ianya dikira berdasarkan nisbah 1 unit soho kepada 2 unit TLK
Tempat letak motosikal 20% daripada jumlah TLK
TLK OKU 2% daripada jumlah TLK
Kemudahan sokongan SOHO
Surau minima 40’x40’ – ruang berasingan bagi lelaki 20’x20’ bagi perempuan 20’x20’ serta lengkap dengan tempat mengambil air sembahyang dengan tandas.
Pejabat pengurusan bangunan
Kemudahan tempat pembungan sampah
Perimeter planting (digalakkan)
Minimum (10’) disekeliling kawasan pembangunan (tidak termasuk anjakan bangunan). Penyediaan laluan pejalan kaki/basikal minimum (7’) dan kotak tanaman (3’)
Keperluan perumahan kos rendah / kos sederhana rendah
Pembangunan SOHO yang melebihi 100 unit keatas perlu menyediakan 30% rumah kos rendah / kos sederhana rendah.
Kawalan harga - 25% penetapan kawalan harga unit SOHO
Ditunjukkan diperingkat kebenaran merancang
25% daripada keseluruhan cadangan unit SOHO hendaklah dijual mengikut agihan harga yang ditetapkan seperti dibawah :',
        ],
        [
            'code' => 'TS-037',
            'topic' => 'RUMAH MAMPU MILIK 100% (RMM C1, C2, C3)',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Nota : Untuk pembinaan 100% Rumah MutiaraKu (RMKu C1, RMKu C2 dan RMKu C3) perlu dirujuk kepada Garis Panduan Rumah Mutiaraku Negeri Pulau Pinang yang diluluskan oleh SPC Bil 10/2024 pada 19 November 2024 dan disahkan pada SPC Bil 10/2024 (sambungan) pada 9 Disember 2024',
        ],
        [
            'code' => 'TS-038',
            'topic' => 'CADANGAN GARIS PANDUAN DAN PELAKSANAAN PENYEDIAAN LALUAN BASIKAL DI KAWASAN MAJLIS BANDARAYA SEBERANG PERAI',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Penyediaan laluan basikal diketegori berdasarkan kelebaran jalan seperti berikut:-
Semua  pemajuan  baru  disediakan dengan  laluan  basikal  Kategori  1,  2  dan 3 mengikut kelebaran rezab jalan yang menghadap pembangunan berkenaan. Pemajuan melibatkan jalan 40 kaki adalah dikecualikan daripada penyediaan laluan basikal.
Setiap kategori jalan perlu menyediakan laluan basikal di kedua - dua belah jalan.Laluan basikal hendaklah sekurang kurangnya 2.0 meter lebar bagi menjamin keselesaan.
Jika lorong basikal Kategori 1, 2 atau 3 tidak dapat disambung kerana bahagian-bahagian bersebelahan pemajuan masih tidak dibangunkan lagi, maka rezab bertar mestilah disediakan oleh pemaju untuk membolehkan laluan diwujudkan untuk kemajuan masa hadapan.
Petak dan rak basikal perlu disediakan bagi kawasan pembangunan komersial, pusat-pusat membeli belah, tempat tumpuan pelancong, kawasan riadah,institusi-institusi pendidikan serta hub-hub dan terminal pengangkutan awam. Penyedian ini mestilah mempertimbangkan faktor – faktor berikut :-
Mudah dilihat – lokasi petak / rak mestilah mudah dilihat pengguna basikal disamping dapat mengelakkan kecurian dan vandalisme.
Keselamatan – Pengawasan dan pencahayaan yang mencukupi.
Pelindungan Cuaca – Menyediakan tempat basikal yang berbumbung sekiranya bersesuaian.
‘Adequate Clearence’- lokasi rak mestilah tidak menghalang apa – apa laluan seperti laluan pejalan kaki, pili bomba pintu atau sebagainya
Penyediaan petak basikal adalah 20% tambahan daripada keseluruhan tempat letak motosikal dengan minima ukuran petak adalah 2’x6’.
Papan tanda dan garisan jalan untuk laluan basikal diadakan mengikut piawaian yang digunapakai oleh MBSP (Kejuruteraan).
Bagi menyediakan perancangan laluan basikal yang komprehensif. Antara aspek – aspek utama yang perlu diambilkira adalah :-
Bagi kawasan pusat kejiranan atau pusat tumpuan orang ramai atau kawasan berkepadatan tinggi, laluan basikal hendaklah lebih luas.
Sepanjang laluan basikal perlu dilandskap dengan pokok-­‐pokok yang boleh memberikan teduhan kepada pengguna untuk tujuankeselesaan.
aluan basikal hendaklah dirancang secara jaringan berterusan (continous). Ini termasuk meminimumkan potongan kerb bagi mengurangkan gangguan kepada penunggang basikal.
Laluan basikal hendaklah menghubungkandiantara tempat-tempat tumpuan. Ia hendaklah merupakan laluan yang jelas, selesa dan terus ke pusat kejiranan atau ke tempat perhentian transit.
Laluan basikal yang utama perlu bersempadan dengan bahagian hadapan skim / taman perumahan, tamanawam, plaza atau lain - lain kegunaankomersil.
Laluan basikal boleh diasingkan daripada jalan utama dengan tanaman pokok jalan, berbendul, median dan jaluran dengan tujuan meningkatkan ciri-ciri keselamatan.
Semua rekabentuk dan elemen sokongan laluan basikal hendaklah mengambil kira dan mematuhi rekabentuk sejagat (Universal Design).',
        ],
        [
            'code' => 'TS-039',
            'topic' => 'ZON PEMISAH',
            'classifications' => ['industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Zon pemisah bagi industridengan kawasan perumahan kediaman (bangunan ke bangunan)hendaklah mengikut garispanduan yang ditetapkan oleh Jabatan Alam Sekitar.
Sila tunjukkan dengan jelas di atas pelan jarak bangunan kediaman/kedai/perniagaan sediada dengan bangunan kilang yang dicadangkan.
Sila nyatakan dengan jelas di atas pelan jenis aktiviti industri yang dicadangkan',
        ],
        [
            'code' => 'TS-040',
            'topic' => 'PENGESAHAN JURUTERA PERUNDING',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Sekiranya pemaju mencadangkan logi pengolahan kumbahan di atas tapak pembangunan maka syarat ini perlu dicatatkan :
Jurutera Perunding dikehendaki mengesahkan tapak cadangan loji pembetungan najis adalah mengikut syarat kelulusan JPP. Sila catatkan tapak untuk tangki najis/ loji rawatan kumbahan hendaklah diserahkan percuma kepada Kerajaan dan akan diwartakan di bawah Seksyen 62, Kanun Tanah Negara 1965
ATAU
Sekiranya pemaju mencadangkan penyambungan sistem pembetungan dengan loji sediada berhampiran tapak maka syarat ini perlu dicatatkan :
Jurutera Perunding dikehendaki mengesahkan cadangan penyambungan pembetungan najis ke logi kumbahan sediada adalah mengikut syarat kelulusan JPP dan dapat menampung penduduk setara bagi pembangunan ini.
Jurutera Perunding dikehendaki mengesahkan tapak kawasan tadahan/takungan adalah  mengikut syarat kelulusan JPS / Jabatan Kejuruteraan MBSP.
Jurutera Perunding dikehendaki mengesahkan di atas pelan bahawa batu asas konkrit tetulang (Reinforced Concrete Foundation) adalah kuat dan kukuh untuk cadangan tambahan ___xxx___ tingkat lagi kepada bangunan yang sedia ada.
Jurutera Perunding dikehendaki mengesahkan cadangan pembangunan ini tidak akan mengganggu sistem pengaliran air disekeliling kawasan tersebut dan akan bertanggungjawab terhadap semua masalah yang wujud semasa dan selepas pemajuan ini dilaksanakan.
Jurutera Perunding dikehendaki mengesahkan di atas pelan bahawa batu asas konkrit tetulang (Reinforced Concrete Foundation) adalah kuat dan kukuh untuk menampung beban bagi cadangan TUKARGUNA KEDAI/PEJABAT kepada HOTEL/RUMAH TUMPANGAN yang dikemukakan.
Jurutera perunding dikehendaki mengesahkan perbezaan aras kolam tadahan kering “Dry Pond” dengan aras jalan adalah 450 mm (1 ½ kaki)  sahaja.',
        ],
        [
            'code' => 'TS-041',
            'topic' => 'PENGESAHAN JURUKUR',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Jurukur berlesen dikehendaki mengesahkan paras tanah bagi pembangunan ini akan ditambun sekurang-kurangnya ke paras ‘S.O.D. 2.130 meter atau Mengikut syarat Jabatan Kejuruteraan MBSP  di atas pelan susunatur.
Jurukur berlesen dikehendaki mengesahkan keluasan tapak cadangan bagi pembangunan ini.
Jurukur berlesen dikehendaki mengesahkan jumlah pokok yang berukurlilit 0.8 meter atau lebih yang terdapat di atas tapak cadangan.
Jurukur berlesen dikehendaki mengesahkan perbezaan aras kolam tadahan kering “Dry Pond” dengan aras jalan adalah tidal melebihi 450 mm (1 ½ kaki).',
        ],
        [
            'code' => 'TS-042',
            'topic' => 'PERAKUAN PEMAJU',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Memperakui membayar caruman pemaritan berdasarkan kadar RM50,000.00 seekar atau tertakluk kepada ulasan Jabatan KejuruteraanMBSPsebelum mengemukakan G17 di peringkat CCC.
Pemaju bertanggungjawab memastikan tapak cadangan pembangunan ini ditambun sekurang-kurangnya ‘S.O.D 2.130 meter atau mengikut syarat Jabatan Kejuruteraan MBSP di atas pelan. Paras tanah tersebut hendaklah disahkan oleh Jurukur berlesen selepas kerja tanah selesai dijalankan.
Pemaju bertanggungjawab memastikan cadangan pembangunan ini tidak mengganggu sistem pengaliran air di sekeliling kawasan tersebut.
Pihak pemaju bertanggungjawab sepenuhnya terhadap keselamatan orang ramai, harta benda dan juga bangunan-bangunan yang bersempadan semasa kerja-kerja pembinaan dijalankan.
Pihak pemaju dikehendaki membeli insuran untuk menjamin keselamatan orang ramai, harta benda dan juga bangunan-bangunan yang bersempadan sebelum kerja-kerja pembinaan di jalankan.
Bagi cadangan pembangunan Rumah Zero Lot Banglo, Pihak pemaju/tuanpunya bangunan tidak akan membuka apa-apa tingkap atau lubang berhawa dingin dikedua-dua bahagian dinding bangunan bersempadan dengan lot _____xxx_____ di masa hadapan.
Memperakui merobohkan semua binaan tanpa kebenaran seperti yang ditunjukkan di atas pelan dan menunaikan semua syarat kelulusan pelan susunatur.
Pihak pemaju bertanggungjawab sepenuhnya untuk menyelesaikan apa-apa masalah berkaitan binaan tanpa kebenaran di atas tapak cadangan atau setinggan sebelum pembinaan dimulakan.
Pihak pemaju dikehendaki mengambil gambar bangunan-bangunan sediada yang bersempadan dengan tapak cadangan sebelum dan selepas pembangunan dijalankan untuk dijadikan bukti sekiranya berlaku kerosakan terhadap bangunan sediada yang terdapat di sekitar tapak pembangunan.
Pihak pemaju mengesahkan bahawa tidak akan melaksanakan atau terlibat dengan cadangan atau sebarang skim yang membenarkan pemaju perumahan untuk memberi pinjaman perumahan kepada bakal pembeli unit kediaman bagi pemajuan yang dikemukakan ini. Sekiranya saya didapati melanggar prosedur ini. Pihak MBSP berhak untuk menarik balik atau membatalkan permohonan atau kelulusan Kebenaran Merancang yang telah diberikan.',
        ],
        [
            'code' => 'TS-043',
            'topic' => 'NAMA TAMAN / JALAN / BANGUNAN / TEMPAT AWAM',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Pihak pemaju dikehendaki mengemukakan permohonanPenamaan Nama Taman, Jalan, Bangunan dan Tempat Awam bagi skim pembangunan tersebut selepas kelulusan Kebenaran Merancang C1 diberikan.
Semua cadangan nama hendaklah mematuhi kaedah Penamaan Nama Taman, Jalan, Bangunan dan Tempat Awam di Kawasan MBSP 2020.',
        ],
        [
            'code' => 'TS-044',
            'topic' => 'REZAB KERAJAAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Semua rezab Kerajaan yang terlibat dengan cadangan pembangunan ini hendaklah mendapat kelulusan daripada Pihak Berkuasa Negeri.
Penggunaan rezab kerajaan tersebut juga adalah tertakluk dibawah pekeliling PTG bil. 2/2022',
        ],
        [
            'code' => 'TS-045',
            'topic' => 'UBAH SYARAT TANAH / KAWASAN WARTA BUKIT / WARTA TALI AIR DAN LAIN-LAIN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Syarat Untuk Pkm Yang Dikemukakan Serentak Dengan 204(D) KTN.
Permohonan Penyerahan dan Pemberimilikan Semula Tanah (Sek.204D) hendaklah diluluskan oleh Pihak Berkuasa Negeri dan bayaran premium hendaklah dijelaskan sepenuhnya oleh pemaju sebelum Sijil Kebenaran Mula Kerja (C.O.W) kerjatanah dikeluarkan atau C.O.W Kerja Bangunan dikeluarkan.
Kelulusan penuh berkaitan permohonan 204D adalah tertakluk kelulusan Pihak Berkuasa Negeri dan sekiranya Pihak Berkuasa Negeri menolak maka kelulusan MBSP secara keseluruhanya akan terbatal.
Syarat Untuk Pkm Yang Dikemukakan Serentak Dengan 124a  KTN.
Permohonan Pecah Sempadan Tanah (Sek.124A) hendaklah diluluskan oleh Pihak Berkuasa Negeri dan bayaran premium hendaklah dijelaskan sepenuhnya oleh pemaju sebelum Sijil Kebenaran Mula Kerja (C.O.W) kerjatanah dikeluarkan atau C.O.W Kerja Bangunan dikeluarkan.
Kelulusan penuh berkaitan permohonan 124A adalah tertakluk kelulusan Pihak Berkuasa Negeri dan sekiranya Pihak Berkuasa Negeri menolak maka kelulusan MBSP secara keseluruhanya akan terbatal.
Syarat Untuk Pkm Yang Disokong Oleh Pejabat Daerah & Tanah (PTD) Dengan Syarat Pemaju Perlu Dapatkan Kelulusan PBN Untuk :
Keluarkan Warta Tanah Bukit
Keluarkan Warta Tali Air
Keluarkan Enakmen Air
Keluarkan Warta Padi
Dan Lain-Lain
Permohonan Pengeluaran Warta TanahBukit / Warta Taliair / Enakmen Air / Warta Padi / dll hendaklah diluluskan oleh Pihak Berkuasa Negeri dan bayaran premium hendaklah dijelaskan sepenuhnya oleh pemaju sebelum Sijil Kebenaran Mula Kerja (C.O.W) kerjatanah dikeluarkan atau C.O.W Kerja Bangunan dikeluarkan.
Kelulusan penuh berkaitan permohonan Pengeluaran Warta TanahBukit / warta taliair / enakmen air / warta padi / dll adalah tertakluk kelulusan Pihak Berkuasa Negeri dan sekiranya Pihak Berkuasa Negeri menolak maka kelulusan MBSP secara keseluruhanya akan terbatal.',
        ],
        [
            'code' => 'TS-046',
            'topic' => 'SETINGGAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Sila nyatakan jumlah setinggan yang terdapat di atas tapak cadangan dan cara penyelesaian penempatan semula setinggan oleh pemaju dengan mengemukakan salinan surat perjanjian atau surat persetujuan kedua-dua pihak.
Pihak pemaju dikehendaki menyelesaikan masalah berkaitan dengan setinggan di atas tapak cadangan sebelum pembangunan dijalankan.',
        ],
        [
            'code' => 'TS-047',
            'topic' => 'CADANGAN FASA PEMBANGUNAN',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Pihak pemaju dikehendaki menentukan cadangan fasa pembangunan bagi pemajuan ini di atas pelan dan dinyatakan secara jelas di dalam tajuk permohonan.
Sila pastikan kemudahan awam yang utama hendaklah dicadangkan dalam fasa 1 pembangunan.
Cadangan bilangan fasa pembangunan adalah bermula dengan nombor digit iaitu1,2,3 dan seterusnya tidak boleh mempunyai huruf/ abjad iaitu 1A,1B,1C.
Pemaju juga dikehendaki menunjukkan pelan fasa pembangunan di atas pelan susunatur.',
        ],
        [
            'code' => 'TS-048',
            'topic' => 'CRIME PREVENTION THROUGH ENVIRONMENTAL DESIGN - CPTED',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Reka Bentuk Susun Atur
Setiap unit kejiranan perlu mempunyai jarak berjalan kaki 400 meter dari pusat kejiranan
Susun atur hendaklah mengelakkan ruang terpinggir, terasing dan terperangkap.
Jalan mati hendaklah lurus dan tidak melebihi 75 meter.
Mengelakkan kemudahan awam seperti taman permainan kanak kanak, tandas awam dan depoh sampah di lokasi yang terpencil.
Reka bentuk susun atur perlu mewujudkan
Pengawasan semulajadi.
Menggalakkan ruang pandangan dari pelbagai sudut.
Bangunan perlu menghadap tempat letak kenderaan berpusat.
Kedudukan tandas awam, surau dan lain-lain ruang kegunaan awam mestilah dirancang secara bersepadu dan bersekali dalam bangunan serta tidak terpencil dan mudah dilihat.
Akses
Selekoh tajam dan kecerunan yang mendadak perlu dielakkan.
Tidak boleh mewujudkan selekoh tajam.
Perlu ada anjakan tidak kurang dari 20 kaki bagi selekoh yang bercerun.
Bagi pembangunan sedia ada, peralatan keselamatan perlu disediakan seperti cermin keselamatan, papan tanda lalu lintas dan lain-lain.
Tanaman landskap yang melindungi pandangan di selekoh tajam perlu dicantas.
Sistem jaringan jalan raya perlu mempunyai ruang pandangan yang jelas.
Pengubahsuaian di bahagian belakang rumah tidak dibenarkan sehingga ke sempadan lot.
Laluan utiliti selebar 5 kaki di hadapan bangunan.
Panjang deretan rumahteres hendaklah tidak melebihi 16 unit dan dipisahkan dengan lorong sisi 20 kaki.
Reka bentuk kawasan perumahan strata perlu menyediakan dua jalan keluar dan masuk. Pintu pertama digunakan sebagai laluan keluar masuk utama dan pintu kedua digunakan sebagai laluan keluar masuk yang dibuka semasa berlaku kecemasan (rujuk Garis Panduan Perancangan Gated Community and Guarded Neighbourhood)
Bagi skim perumahan bukan strata, hanya dua jalan keluar masuk digalakkan.
Reka bentuk kaki lima deretan kedai dilebarkan kepada 10 kaki untuk pejalan kaki. Kawasan pejalan kaki mestilah rata dan tidak bertangga.
Menggalakkan laluan sehala di kawasan perniagaan.
Menggalakkan zon berprofil tinggi (aktiviti bank, pengurup wang, kedai emas, kedai beroperasi 24 jam)
Tempat Letak Kenderaan
Tempat letak kenderaan berpusat perlu menghadap bangunan atau lain-lain aktiviti yang menjadi tumpuan orang awam.
Tempat letak kenderaan perlu mempunyai pencahayaan yang baik.
Tempat letak motosikal perlu disediakan di kawasan yang mudah dilihat, laluan tumpuan utama dan tidak tersorok. Tempat letak motosikal berkunci digalakkan.',
        ],
        [
            'code' => 'TS-049',
            'topic' => 'CAJ PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Caj Peningkatan Nilai Tanah (Perlingkungan Semula)
Sekiranya pembangunan yang dicadangkan mempunyai kelulusan perlingkungan semula, ianya adalah tertakluk kepada caj peningkatan infrastruktur yang akan ditentukan.',
        ],
        [
            'code' => 'TS-050',
            'topic' => 'CAJ PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Caj Peningkatan Infrastruktur Bagi Peningkatan Nisbah Plot (Perniagaan Dan Perindustrian)
Pembangunan Perniagaan di Zon Perniagaan
Nisbah plot yang melebihi 1:2 akan dikenakan caj peningkatan  infrastruktur.
Kadar bayaran caj peningkatan infrastruktur di kawasan perniagaan adalah RM 8.00 / kaki persegi.
Pemaju dikehendaki membayar caj peningkatan infrastruktur tersebut sebelum Borang C1 dilepaskan.
Pembangunan Perindustrian di Zon Industri
Nisbah plot yang melebihi 1:1 akan dikenakan caj peningkatan  infrastruktur.
Kadar bayaran caj peningkatan infrastruktur di kawasan industri adalah RM 10.00 / kaki persegi.
Pemaju dikehendaki membayar caj peningkatan infrastruktur tersebut sebelum Borang C1 dilepaskan.',
        ],
        [
            'code' => 'TS-051',
            'topic' => 'CAJ PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Caj Peningkatan Infrastruktur Bagi Peningkatan Densiti (Perumahan)
Pembangunan Perumahan di Zon Perumahan
Densiti terkini di Seberang Perai adalah mengikut Draf Rancangan Tempatan Seberang Perai 2030 (DRTSP2030)
Nota : DRTSP2030 diluluskan Majlis Penuh ke-552 (6/2020) pada 25.06.2020 dan diluluskan Jawatankuasa Perancang Negeri (JPN) Bil. 3/2021 pada 16.03.2021 dan disahkan pada 25.03.2021 atau sebarang pindaan selepas itu.
Kadar bayaran caj peningkatan infrastruktur di kawasan perumahan adalah RM 6.00 / kaki persegi.
Majlis akan mengunakan ruang lantai setara sebagai saiz perumahan selesa atau  EFA (Equivalent Floor Area).
Pemaju dikehendaki membayar caj peningkatan infrastruktur tersebut sebelum Borang C1 dilepaskan.',
        ],
        [
            'code' => 'TS-052',
            'topic' => 'CAJ PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata'],
            'text' => 'Caj Peningkatan Infrastruktur Bagi Keluasan Ruang Lantai Kediaman Melebihi Ruang Lantai Setara
Keluasan ruang lantai kediaman yang melebihi ruang lantai setara yang ditetapkan akan dikenakan caj peningkatan infrastruktur mengikut kadar kediaman iaitu RM 6.00 / kaki persegi seperti berikut: -
Pemaju dikehendaki membayar caj peningkatan infrastruktur tersebut sebelum Borang C1 dilepaskan.',
        ],
        [
            'code' => 'TS-053',
            'topic' => 'CAJ PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Caj Peningkatan Infrastruktur Bagi Cadangan Aktiviti Perniagaan Di Zon Perumahan Dan Zon Perindustrian
Caj Peningkatan Infrastruktur Bagi Cadangan Aktiviti Perniagaan Di Zon Perumahan
Dibenarkan cadangan aktiviti perniagaan di zon perumahan dan setiap ruang lantai perniagaan dikenakan caj peningkatan infrastruktur mengikut kadar perniagaan iaitu RM 8.00 / kaki persegi berdasarkan syarat-syarat berikut :
Pemaju dikehendaki membayar caj peningkatan infrastruktur tersebut sebelum Borang C1 dilepaskan.',
        ],
        [
            'code' => 'TS-054',
            'topic' => 'CAJ PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Caj Peningkatan Infrastruktur Bagi Cadangan Aktiviti Perniagaan Di Zon Industri
Dibenarkan cadangan aktiviti perniagaan di zon perindustrian tertakluk kepada Jadual Kelas Kegunaan Tanah dan Bangunan Draf Rancangan Tempatan Seberang Perai 2030 (DRTSP 2030) dan setiap ruang lantai           perniagaan dikenakan caj peningkatan infrastruktur mengikut kadar perniagaan iaitu RM 8.00 / kaki persegi.
Had maksima keluasan perniagaan yang dibenarkan di zon industri adalah 40% daripada keluasan tapak cadangan. Nisbah plot hendaklah tidak melebihi 1:2.
Dibenarkan 100% cadangan aktiviti perniagaan bagi lot / tapak cadangan dengan keluasan 0.5 ekar dan ke bawah atau keluasan hampir sama (tertakluk kepada pertimbangan Jawatankuasa OSC) yang terletak berhadapan jalan utama (minimum jalan 50 kaki ke atas) dalam Kawasan Keutamaan Pembangunan 1 dan 2 (KKP 1 / KKP 2).
Perniagaan yang dibenarkan dalam zon industri ini boleh diambilkira sebagai zon penampan dengan kawasan perumahan atau lain-lain pembangunan yang memerlukan penyediaan zon penampan.
Pemaju dikehendaki membayar caj peningkatan infrastruktur tersebut sebelum Borang C1 dilepaskan.',
        ],
        [
            'code' => 'TS-055',
            'topic' => 'TENAGA BOLEH BAHARU',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Bangunan Milik Kerajaan Negeri dan Pihak Berkuasa Tempatan (PBT)
Semua bangunan baharu milik Kerajaan Negeri dan Pihak Berkuasa Tempatan yang memenuhi kriteria Pihak Berkuasa Pembangunan Tenaga Lestari (SEDA)  perlu memperoleh sekurang-kurangnya 5% daripada jumlah tenaga yang dihasilkan daripada Tenaga Boleh Baharu (TBB).
Semua bangunan sedia ada milik Kerajaan Negeri dan Pihak Berkuasa Tempatan harus berusaha mendapatkan 5% daripada jumlah tenaga yang dihasilkan daripada TBB.
Bangunan Perniagaan dan Perindustrian Baharu
Semua bangunan baharu ”stand-alone” perniagaan dan perindustrian perlu memperoleh sebahagian tenaga yang dihasilkan daripada TBB mengikut kumpulan berikut: -
Kumpulan 1 (pengguna voltan rendah) – Penjanaan TBB sekurang-kurangnya 25% dari penggunaan ATAU 75% pemasangan solar atas bumbung;
Kumpulan 2 (pengguna voltan sederhana) – Penjanaan TBB sekurang-kurangnya 5% dari penggunaan ATAU 75% pemasangan solar atas bumbung; dan
Kumpulan 3 (pengguna voltan tinggi) – Penjanaan TBB sekurang-kurangnya 2% dari penggunaan ATAU 75% pemasangan solar atas bumbung.
Bangunan Perniagaan Dan Perindustrian Yang Sedia Ada
Digalakkan pemasangan TBB di bangunan perniagaan dan perindustrian yang sedia ada.',
        ],
        [
            'code' => 'TS-056',
            'topic' => 'AM',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Semua tanah yang berwarna kuning atau rezab jalan dan lorong dalam pembangunan ini hendaklah dibina dan dibersihkan dari segala halangan dan struktur binaan sebelum diserahkan dengan percuma kepada Kerajaan.
Kemudahan awam dan semua struktur binaan yang dirosakkan atau yang perlu dipindahkan semasa kerja pembinaan dijalankan hendaklah diuruskan mengikut kehendak MBSP/JKR atas perbelanjaan pihak pemaju sendiri.
Pokok-pokok sedia ada (tidak mengira saiz) yang terdapat di atas bahu jalan/rezab jalan yang terlibat denganpelebaran jalan, tidak boleh ditebang tanpa mendapat kebenaran bertulis daripada MBSP terlebih dahulu.
Jika didapati pembangunan ini melibatkan 2 lot atau lebih dan terdapat cadangan bangunan terletak di atas 2 lot maka pemaju perlu mengemukakan pelan cantuman dan pecahan sempadan secara serentak atau penyerahan dan Pemberian milik semula tanah jika tidak bertentangan dengan Kanun Tanah Negara.
Pemaju dikehendaki membina parit konkrit utama tepi jalan berhadapan dengan lot-lot cadangan pembangunan serta memperbaiki dan menaikkan taraf parit konkrit/tanah yang sedia ada sehingga ke tempat pengeluaran air terakhir untuk projek tersebut sebelum memulakan kerja tanah.
Potongan selekoh 20 kaki hendaklah diadakan di semua persimpangan jalan dan potongan selekoh 7 kaki 6 inci untuk persimpangan lorong sisi/ belakang.
Ukuran minima lorong belakang dan lorong sisi yang dibenarkan untuk rumah teres adalah 20 kaki.
7 kaki ‘verandah way\' hendaklah disediakan di tingkat bawah bagi setiap blok perniagaan dan 10 kaki untuk industri teres. Sila tunjukkan dengan jelas di atas pelan.
Semua pelot dan bangunan yang dicadangkan itu hendaklah menunjukkan ukuran, tingkatnya dan jumlah bilangan unit bagi setiap jenis cadangan kemajuan hendaklah juga disenaraikan.
Sila tunjukkan dengan jelas dan terperinci semua cadangan yang dicadangkan dalam bentuk pelan bangunan kasar bagi setiap tingkat yang dicadangkan dan memberi satu salinan senarai luas lantai bagi setiap cadangan yang terlibat.',
        ],
        [
            'code' => 'TS-057',
            'topic' => 'AM',
            'classifications' => ['perniagaan_berstrata', 'perniagaan_tidak_berstrata'],
            'text' => 'Garisan anjakan bangunan adalah seperti berikut :
Perniagaan',
        ],
        [
            'code' => 'TS-058',
            'topic' => 'AM',
            'classifications' => ['industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Kediaman',
        ],
        [
            'code' => 'TS-059',
            'topic' => 'AM',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Anjakan Dari Lebuhraya
Anjakan minima 13 meter daripada tepi laluan utama lebuh raya ke bangunan atau anjakan minima 20 kaki daripada sempadan lebuh raya. (rujukan Garis Panduan Piawaian Perniagaan di kawasan MBSP).
Anjakan lingkungan(radius) Dari Pylon TNB
Sekiranya cadangan pembangunan berhampiran daripada Pylon TNB, anjakan lingkungan (radius)yang diperlukan adalah 66 kaki daripada struktur pylon.
Cadangan Jalan
Ukuran minima bagi cadangan jalan di kawasanperniagaan adalah 50 kaki. Cadangan tempat letak kereta jenis “side parking” sahaja yang dibenarkan di atas rezab jalan 50 kaki.
Pemaju dibenarkan mencadangkan jalan 40 kaki bagi kawasan perniagaan sekiranya rezab tempat letak kereta disediakan secara berasingan dengan rezab jalan iaitu 40 kaki rezab jalan + 16 kaki untuk rezab tempat letak kereta.
Cadangan “cul de sac” minima berukuran 50 kaki X 50 Kaki hendaklah disediakan dipenghujung jalan sekiranya cadangan jalan tersebut merupakan jalan mati.',
        ],
        [
            'code' => 'TS-060',
            'topic' => 'AM',
            'classifications' => ['kediaman_berstrata', 'kediaman_tidak_berstrata', 'perniagaan_berstrata', 'perniagaan_tidak_berstrata', 'industri_berstrata', 'industri_tidak_berstrata'],
            'text' => 'Pihak konsultan dikehendaki menyediakan ruang kosong sekurang-kurangnya40 cm di atas pelan untuk kegunaan jabatan.
Pemaju dikehendaki memastikan dan menyelaras cadangan jalan dan parit supaya boleh disambungkan dengan pembangunan-pembangunan yang bersempadan dengannya.
Pembangunan kompleks komersil dengan nisbah plot 3 (3:1) dan ke atas, pemaju digalakkan melaksanakan 15% sumber tenaga boleh diperbaharui dalam pembangunan tersebut.
Pembangunan komersial melebihi 5000 meter persegi, pemaju digalakkanuntuk mendapatkan 15% penggunaan tenaga elektrik dari tenaga solar atau sumber tenaga boleh diperbaharui lain atau sekurang-kurangnya mempunyai perancangan jelas untuk mengurangkan penggunaan tenaga 3 % setahun.
Pihak tuan dikehendaki untuk menyatakan nilai pembangunan kasar (Gross Development Value) bagi setiap jenis pembangunan dengan perincian bilangan unit dan harga jualan sepertimana yang dimohon dalam Pelan Kebenaran Merancang.
Pihak pemaju dikehendaki menyediakan laluan sekurang-kurangnya berukuran 20 kaki kepada lot berjiran untuk lot ___xx___ dan laluan tersebut hendaklah diserah secara percuma kepada kerajaan.
Pihak pemaju dikehendaki meminda pelan susunatur mengikut pelan lakaran yang oleh jabatan.',
        ],
        [
            'code' => 'TS-061',
            'topic' => 'ULASAN-ULASAN JABATAN TEKNIKAL',
            'classifications' => ['tukarguna_hotel'],
            'text' => 'Pihak tuan dikehendaki menunai dan mencatatkan semua syarat-syarat jabatan teknikal, seperti yang dirujuk oleh Urusetia Pusat Setempat (OSC), di atas pelan susunatur.
Sesalinan surat jabatan tersebut perlulah disertakan kepada MBSP.',
        ],
        [
            'code' => 'TS-062',
            'topic' => 'TEMPAT LETAK KENDERAAN',
            'classifications' => ['tukarguna_hotel'],
            'text' => 'Pihak pemaju dikehendaki menyediakan dan membina tempat letak kereta / motosikal / lori secukupnya secara fizikal. Lokasi tempat letak motosikal hendaklah diagihkan secara menyeluruh di dlam kawasan pembangunan.
Sila tunjukkan petak-petak tersebut di atas pelan lantai cadangan setiap tingkat dan nomborkannya.
Hotel/ Hotel Bajet (tukarguna) :
Bil. Bilik : Keperluan TLK
1 hingga 100 bilik tidur : 1 TLK bagi setiap 4 bilik tidur
101 hingga 200 bilik tidur : 1 TLK bagi setiap 6 bilik tidur
201 hingga 400 bilik tidur : 1 TLK bagi setiap 8 bilik tidur
401 bilik tidur dan seterusnya : 1 TLK bagi setiap 12 bilik tidur
1 petak tempat letak bas untuk setiap hotel
(Pengecualian diberikan kepada bangunan kedai/pejabat teres sediada yang ditukarguna kepada hotel bajet).
Tempat letak kereta OKU :
Keperluan tempat letak kereta bagi golongan kurang upaya untuk semua jenis pembangunan adalah seperti berikut :
Jumlah Tempat Letak Kereta Biasa Yang Disediakan : Keperluan Tempat Letak Kereta OKU
1 - 25 petak : 1 petak
26 – 50 petak : 2 petak
51 – 75 petak : 3 petak
76 – 100 petak : 4 petak
101 – 150 petak : 5 petak
151 petak ke atas : Maksima 5 petak
Tempat letak kereta untuk OKU hendaklah disediakan berhampiran dengan “lift” bagi pembangunan bertingkat atau paling hampir dengan “ramp” yang akan disediakan untuk ke premis/ bangunan yang dicadangkan.
Tempat letak kereta bagi golongan kurang upaya hendaklah disediakan di kawasan yang paling dekat dengan laluan keluar masuk ke dalam bangunan.
Ruang diantara tempat letak kereta OKU dengan laluan keluar masuk perlu mempunyai keleberan yang mencukupi, termasuk penggunaan kerusi roda.
Keluasan  tempat letak kereta OKU untuk di garaj atau tempat khas adalah 7.3 meter panjang dan 4.5 meter lebar.
Ramp juga harus disediakan di laluan yang mempunyai perubahan ketinggian. Tahap kecerunan yang dibenarkan adalah kurang daripada 8.3 peratus.Sila tunjukkan di atas pelan kedudukan ramp yang dicadangkan.
Keluasan petak OKU yang sesuai adalah 5400 mm panjang dan 3600 mm lebar, termasuk ‘transfer area’ dan dibezakan dari petak umum menggunakan tanda, simbol dan warna. Simbol dan garis sempadan warna putih di atas latar belakang warna biru (Biru Seamaster Neptune 9331 : Kod 9300H).',
        ],
        [
            'code' => 'TS-063',
            'topic' => 'TUKARGUNA KEDAI PEJABAT KEPADA HOTEL BAJET',
            'classifications' => ['tukarguna_hotel'],
            'text' => 'Bilangan unit minima yang dibenarkan untuk pembangunan bajet hotel adalah 2 unit bagi lot-lot pertengahan dan seunit bagi lot tepi.
Pihak pemaju tidak dibenarkan membina tambahan tingkat kepada bangunan sedia ada bagi unit-unit pertengahan dan tambahan 1 tingkat dibenarkan bagi unit-unit tepi.
Pihak pemaju tidak dibenarkan membina tambahan ruang lantai yang menjejaskan anjakan bangunan mengikut Undang-Undang Kecil Bangunan Seragam.
Sekiranya pemaju mencadangkan tambahan tangga kecemasan untuk mematuhi kehendak BOMBA ianya hendaklah dibina di dalam tanah pemaju sendiri dan bukanya  dibina di atas tanah kerajaan (Rezab jalan/lorong belakang).
Sebarang binaan tambahan atau pindaan dalaman terhadap bangunan tersebut hendaklah mendapat kelulusan pelan pindaan bangunan daripada MBSP terlebih dahulu.
Pihak pemaju dikehendaki menyediakan jadual pengiraan tempat letak kenderaan yang menunjukkan perbezaan antara keperluan tempat letak kereta mengikut ruang lantai perniagaan sediada bagi premis yang dicadangkan dan keperluan tempat letak kenderaan mengikut jumlah bilik hotel di dalam premis yang dicadangkan. Sekiranya perbezaan antara bilangan tempat letak kereta sedia ada mengikut luas lantai perniagaan dan keperluan tempat letak kereta mengikut jumlah bilik hotel menunjukkan kekurangan, pemaju dikehendaki membayar sumbangan bagi bilangan unit TLK yang tidak dapat disediakan mengikut harga nilaian Jabatan Penilaian MBSP.
Sila catatkan di atas pelan, semua petak tempat letak kenderaan di hadapan dan di belakang bangunan yang dipohon ini akan dicat semula mengikut spesifikasi Jabatan Kejuruteraan MBSP.
Sebarang penambahan tingkat adalah tertakluk kepada pembayaran caj peningkatan infrastruktur sebanyak RM 8.00 bagi setiap kaki persegi.',
        ],
        [
            'code' => 'TS-064',
            'topic' => 'PENGESAHAN JURUTERA PERUNDING',
            'classifications' => ['tukarguna_hotel'],
            'text' => 'Jurutera Perunding dikehendaki mengesahkan di atas pelan bahawa batu asas konkrit tetulang (Reinforced Concrete Foundation) adalah kuat dan kukuh untuk menampung beban bagi cadangan TUKARGUNA KEDAI PEJABAT kepada HOTEL BAJET/RUMAH TUMPANGAN yang dikemukakan.',
        ],
        [
            'code' => 'TS-065',
            'topic' => 'RAYUAN',
            'classifications' => ['tukarguna_hotel'],
            'text' => 'Sebarang rayuan akan dibentangkan untuk pertimbangan jawatankuasa setelah pihak tuan menunaikan semua syarat-syarat yang diperlukan dengan sepenuhnya.',
        ],
        [
            'code' => 'TS-066',
            'topic' => 'CAJ PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['tukarguna_hotel'],
            'text' => 'Sebarang penambahan tingkat adalah tertakluk kepada pembayaran caj peningkatan infrastruktur sebanyak RM8.00 bagi setiap kaki persegi. Sila tunjukkan jadual pengiraan.',
        ],
        [
            'code' => 'TS-067',
            'topic' => 'AM',
            'classifications' => ['tukarguna_hotel'],
            'text' => 'Semua pelot dan bangunan yang dicadangkan itu hendaklah menunjukkan ukuran, tingkatnya dan jumlah bilangan unit bagi setiap jenis cadangan kemajuan hendaklah juga disenaraikan.
Sila tunjukkan dengan jelas dan terperinci semua cadangan yang dicadangkan dalam bentuk pelan bangunan kasar bagi setiap tingkat yang dicadangkan dan memberi satu salinan senarai luas lantai bagi setiap cadangan yang terlibat.
Pihak konsultan dikehendaki menyediakan ruang kosong lebih kurang 10 inci di atas pelan untuk kegunaan jabatan.',
        ],
        [
            'code' => 'TS-068',
            'topic' => 'ULASAN-ULASAN JABATAN TEKNIKAL',
            'classifications' => ['tadika_taska_pusat_jagaan'],
            'text' => 'Pihak tuan dikehendaki menunai dan mencatatkan semua syarat-syarat jabatan teknikal, seperti yang dirujuk oleh Urusetia Pusat Setempat (OSC), di atas pelan susunatur.
Sesalinan surat jabatan tersebut perlulah disertakan kepada MBSP.',
        ],
        [
            'code' => 'TS-069',
            'topic' => 'TUKAR GUNA KEDIAMAN KEPADA TASKA / TADIKA/ PUSAT JAGAAN KANAK-KANAK (HARIAN) :',
            'classifications' => ['tadika_taska_pusat_jagaan'],
            'text' => 'Pihak pemaju tidak dibenarkan membina tambahan tingkat kepada bangunan sedia ada.
Pihak pemaju perlu memastikan lokasi rumah tidak terletak di jalan mati / Cul-de sac.
Bagi perumahan bertingkat hanya dibenarkan di tingkat bawah sahaja tertakluk kepada kebenaran JMB/MC.
Pihak pemaju tidak dibenarkan membina tambahan ruang lantai yang menjejaskan anjakan bangunan mengikut Undang-undang Kecil dan Bangunan Seragam.
Bagi pemajuan Pusat Jagaan Kanak-Kanak, pihak pemaju perlu mengesahkan bahawa aktiviti yang dijalankan merupakan pusat jagaan kanak-kanak harian atau berkediaman.
Sekiranya pemaju mencadangkan tambahan tangga kecemasan untuk mematuhi kehendak BOMBA ianya hendaklah dibina di dalam tanah pemaju sendiri dan bukanya dibina di atas tanah kerajaan (Rezab jalan/lorong belakang).
Sebarang binaan tambahan atau pindaan dalaman terhadap bangunan tersebut hendaklah mendapat kelulusan pelan pindaan bangunan daripada MBSP.
Sekiranya terdapat binaan tambahan atau pindaan dalaman terhadap bangunan tersebut hendaklah ditunjukkan pada pelan susunatur dan dinyatakan keluasan dalam kaki persegi.
Dibenarkan  9 unit  Tadika/ Taska/ Pusat Jagaan iaitu 3 unit untuk Taska, 3 unit untuk Tadika dan 3 unit Pusat Jagaan yang berada dalam radius 250 meter dari tadika/ taska/ pusat jagaan kanak-kanak yang dipohon. Lingkungan jarak 250 meter tidak terpakai sekiranya pembangunan tersebut dipisahkan oleh sungai dan jalan raya 100 kaki.
Permohonan Tukar Guna Kediaman kepada Tadika/ Taska/ Pusat Jagaan Kanak-Kanak) adalah tertakluk kepada Caj Peningkatan Infrastruktur sebanyak RM 3.75 per kaki persegi.',
        ],
        [
            'code' => 'TS-070',
            'topic' => 'PERAKUAN PEMAJU :',
            'classifications' => ['tadika_taska_pusat_jagaan'],
            'text' => 'Cadangan ini adalah untuk tukarguna bangunan ini daripada kediaman kepada TASKA / TADIKA / PUSAT JAGAAN KANAK-KANAK (HARIAN) sahaja.
Pihak pemaju memperakui tidak akan membina tambahan tingkat kepada bangunan sedia ada.
Pihak pemaju memperakui akan mengemukakan pelan pindaan bangunan kepada Jabatan Bangunan MBSP sekiranya terdapat binaan tambahan atau pindaan dalaman terhadap bangunan tersebut untuk pertimbangan.
Pihak pemaju memperakui tidak akan menyebabkan kacau ganggu bunyi bising dan kesesakan lalulintas di kawasan persekitaran skim perumahan tersebut.
Pihak pemaju memperakui akan memohon lesen perniagaan kepada Jabatan Pelesenan MBSP untuk pertimbangan.',
        ],
        [
            'code' => 'TS-071',
            'topic' => 'RAYUAN',
            'classifications' => ['tadika_taska_pusat_jagaan'],
            'text' => 'Sebarang rayuan akan dibentangkan untuk pertimbangan Jawatankuasa setelah pihak tuan menunaikan semua syarat-syarat yang diperlukan dengan sepenuhnya.',
        ],
        [
            'code' => 'TS-072',
            'topic' => 'CAJ SUMBANGAN PENINGKATAN INFRASTRUKTUR',
            'classifications' => ['tadika_taska_pusat_jagaan'],
            'text' => 'Permohonan tukar guna kediaman kepada pusat jagaan kanak-kanak adalah tertakluk kepada caj pemajuan yang akan dikenakan.
Permohonan tukar guna kediaman kepada Taska/ Tadika/ Pusat Jagaan Kanak- Kanak adalah tertakluk kepada Caj Peningkatan Infrastruktur sebanyak RM 3.75 per kaki persegi.',
        ],
        [
            'code' => 'TS-073',
            'topic' => 'AM',
            'classifications' => ['tadika_taska_pusat_jagaan'],
            'text' => 'Pihak perunding dikehendaki menyediakan ruang kosong lebih kurang 10 inci di atas pelan untuk kegunaan jabatan.',
        ],
        [
            'code' => 'TS-074',
            'topic' => 'LAIN-LAIN',
            'classifications' => ['tadika_taska_pusat_jagaan'],
            'text' => 'Pelan lantai dan pelan diagramatik perlu lebih besar dan jelas.
Berdasarkan keputusan Majlis Mesyuarat Kerajaan Negeri (MMKN) Bil. 6/2026 bertarikh 4 Mac 2026 berkaitan cadangan pemberian insentif oleh Kerajaan Negeri dalam usaha memudahcara pengusaha Taska, Tadika dan Pusat Jagaan (TTPJ) untuk mendapatkan perakuan pendaftaran serta pengemaskinian panduan pendaftaran TTPJ Negeri Pulau Pinang, permohonan PKM Tukarguna kepada aktiviti TTPJ dalam tempoh 1 Mac 2026 hingga 28 Februari 2027 yang tidak tertakluk kepada senarai pengecualian Kebenaran Merancang adalah layak diberikan diskaun sebanyak 50% bagi bayaran caj peningkatan infrastruktur dan pengecualian denda fi kerja-kerja telah dijalankan.',
        ],
    ],
];
