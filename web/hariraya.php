<?php
/**
 * Ucapan hari raya & hari besar otomatis (aplikasi Absensi SK + halaman depan website).
 * Tayang RAYA_HARI hari di aplikasi dan RAYA_HARI_WEBSITE hari di website, mulai jam RAYA_JAM WIB pada hari H. Gambar kartu: folder hari-raya/<tema>.jpg.
 *
 * TIAP AKHIR TAHUN: tambahkan tanggal tahun berikutnya di RAYA_TANGGAL sesuai SKB 3 Menteri.
 * Pengecualian: Natal tayang 25 Des sampai diganti kartu Tahun Baru (1 Jan 01:00), di aplikasi dan website.
 * Hari bertanggal tetap (RAYA_TETAP) jalan sendiri setiap tahun.
 * Idulfitri/Iduladha: bila hasil sidang isbat berbeda, ubah tanggalnya di RAYA_TANGGAL.
 */
declare(strict_types=1);

const RAYA_JAM = 1;    // tayang mulai 01:00 WIB
const RAYA_HARI = 2;   // lama tayang di aplikasi (hari)
const RAYA_HARI_WEBSITE = 3; // lama tayang di halaman depan website (hari)
const RAYA_BULAN = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

/** Hari bertanggal tetap: bulan-tanggal => tema */
const RAYA_TETAP = ['01-01' => 'tahunbaru', '05-01' => 'buruh', '06-01' => 'pancasila', '08-17' => 'kemerdekaan', '12-25' => 'natal'];

/** Hari yang tanggalnya berubah tiap tahun: tanggal => [tema, keterangan di kartu]. Sumber 2027: SKB 3 Menteri, 15 Sep 2026. */
const RAYA_TANGGAL = [
    '2027-01-05' => ['isramikraj', '27 Rajab 1448 H'],
    '2027-02-06' => ['imlek', 'Tahun 2578 Kongzili'],
    '2027-03-08' => ['nyepi', 'Tahun Baru Saka 1949'],
    '2027-03-10' => ['idulfitri', '1 Syawal 1448 H'],
    '2027-03-26' => ['wafat', ''],
    '2027-03-28' => ['paskah', ''],
    '2027-05-06' => ['kenaikan', ''],
    '2027-05-17' => ['iduladha', '10 Zulhijah 1448 H'],
    '2027-05-20' => ['waisak', '2571 BE'],
    '2027-06-06' => ['muharram', '1 Muharam 1449 H'],
    '2027-08-15' => ['maulid', '12 Rabiulawal 1449 H'],
    '2027-12-26' => ['isramikraj', '27 Rajab 1449 H'],
];

/** tema => [judul, isi]. {th} = tahun, {hut} = HUT RI ke-. */
const RAYA_TEMA = [
    'tahunbaru'   => ['Selamat Tahun Baru {th}', 'Semoga tahun yang baru membawa kesehatan, kelancaran usaha, dan kebersamaan yang semakin erat.'],
    'isramikraj'  => ['Selamat Memperingati Isra Mikraj Nabi Muhammad SAW', 'Semoga peristiwa agung ini meneguhkan iman, menjaga salat, dan menuntun langkah kita.'],
    'imlek'       => ['Selamat Tahun Baru Imlek', 'Gong Xi Fa Cai. Semoga tahun ini dipenuhi kesehatan, kemakmuran, dan keharmonisan.'],
    'nyepi'       => ['Selamat Hari Suci Nyepi', 'Semoga keheningan Catur Brata Penyepian membawa kedamaian, kejernihan batin, dan keseimbangan bagi semesta.'],
    'idulfitri'   => ['Selamat Hari Raya Idul Fitri', 'Taqabbalallahu minna wa minkum. Minal aidin wal faizin, mohon maaf lahir dan batin.'],
    'wafat'       => ['Memperingati Wafat Yesus Kristus', 'Semoga kasih dan pengorbanan-Nya menguatkan iman, harapan, dan kepedulian kita kepada sesama.'],
    'paskah'      => ['Selamat Hari Raya Paskah', 'Semoga sukacita kebangkitan-Nya membawa harapan baru dan damai bagi kita semua.'],
    'buruh'       => ['Selamat Hari Buruh Internasional', 'Terima kasih atas kerja keras, ketekunan, dan dedikasi seluruh rekan PT. Surya Kamangta.'],
    'kenaikan'    => ['Selamat Memperingati Kenaikan Yesus Kristus', 'Semoga penyertaan-Nya senantiasa meneguhkan pengharapan dan menuntun setiap langkah kita.'],
    'iduladha'    => ['Selamat Hari Raya Idul Adha', 'Semoga ketulusan berkurban menumbuhkan keikhlasan, ketakwaan, dan kepedulian kepada sesama.'],
    'waisak'      => ['Selamat Hari Raya Waisak', 'Sabbe satta bhavantu sukhitatta. Semoga semua makhluk hidup berbahagia, damai, dan penuh welas asih.'],
    'pancasila'   => ['Selamat Hari Lahir Pancasila', 'Mari merawat persatuan, gotong royong, dan keadilan dalam bekerja serta berkarya untuk Indonesia.'],
    'muharram'    => ['Selamat Tahun Baru Islam', 'Semoga semangat hijrah menuntun kita menjadi pribadi yang lebih baik dalam ibadah dan pekerjaan.'],
    'maulid'      => ['Selamat Memperingati Maulid Nabi Muhammad SAW', 'Semoga kita senantiasa meneladani kejujuran, amanah, dan akhlak mulia Rasulullah SAW.'],
    'kemerdekaan' => ['Dirgahayu Republik Indonesia ke-{hut}', 'Merdeka! Mari mengisi kemerdekaan dengan kerja nyata, persatuan, dan semangat untuk terus maju.'],
    'natal'       => ['Selamat Hari Natal {th}', 'Semoga damai dan sukacita Natal memenuhi hati, keluarga, dan setiap langkah kita.'],
];
/** Versi bahasa Inggris (halaman EN website; gambar di hari-raya/en): tema => [judul, isi]. */
const RAYA_TEMA_EN = [
    'tahunbaru'   => ['Happy New Year {th}', 'May the new year bring good health, smooth business, and an even closer partnership.'],
    'isramikraj'  => ['Commemorating the Isra and Mi\'raj of Prophet Muhammad', 'May this blessed journey strengthen our faith and guide our every step.'],
    'imlek'       => ['Happy Lunar New Year', 'Gong Xi Fa Cai. Wishing you a year of good health, prosperity, and harmony.'],
    'nyepi'       => ['Happy Nyepi, Day of Silence', 'May the stillness of Nyepi bring peace, clarity of mind, and balance to the universe.'],
    'idulfitri'   => ['Happy Eid al-Fitr', 'Eid Mubarak. We sincerely ask for your forgiveness for any wrongdoings.'],
    'wafat'       => ['Commemorating Good Friday', 'May His love and sacrifice strengthen our faith, our hope, and our care for one another.'],
    'paskah'      => ['Happy Easter', 'May the joy of His resurrection bring new hope and peace to us all.'],
    'buruh'       => ['Happy International Labour Day', 'Thank you for the hard work, perseverance, and dedication of workers everywhere.'],
    'kenaikan'    => ['Commemorating the Ascension of Jesus Christ', 'May His presence always strengthen our hope and guide our every step.'],
    'iduladha'    => ['Happy Eid al-Adha', 'May the spirit of sacrifice nurture sincerity, devotion, and care for others.'],
    'waisak'      => ['Happy Vesak Day', 'Sabbe satta bhavantu sukhitatta. May all living beings be happy, peaceful, and full of compassion.'],
    'pancasila'   => ['Celebrating Pancasila Day', 'Let us uphold unity, cooperation, and justice in our work for Indonesia.'],
    'muharram'    => ['Happy Islamic New Year', 'May the spirit of Hijrah guide us to become better in worship and in our work.'],
    'maulid'      => ['Commemorating the Birth of Prophet Muhammad', 'May we always follow his example of honesty, trustworthiness, and noble character.'],
    'kemerdekaan' => ['Happy Indonesian Independence Day', 'Let us honour our freedom with real work, unity, and the drive to move forward.'],
    'natal'       => ['Merry Christmas {th}', 'May the peace and joy of Christmas fill your heart, your family, and your every step.'],
];
/** Istilah di keterangan kartu, Indonesia => Inggris. */
const RAYA_KET_EN = ['Rabiulawal' => 'Rabi al-Awwal', 'Zulhijah' => 'Dhu al-Hijjah', 'Muharam' => 'Muharram', 'Syawal' => 'Shawwal', ' H' => ' AH',
    'Tahun Baru Saka' => 'Saka New Year', 'Tahun 2' => 'Kongzili Year 2', ' Kongzili' => ''];
const RAYA_TINTA_GELAP = ['paskah' => '#2C2250', 'kemerdekaan' => '#8E0D18']; // kartu berlatar terang

/** Data satu hari raya pada tanggal Y-m-d; null bila bukan hari raya. */
function rayaPada(string $tgl): ?array {
    [$tema, $ket] = RAYA_TANGGAL[$tgl] ?? [RAYA_TETAP[substr($tgl, 5)] ?? '', ''];
    return $tema === '' ? null : rayaData($tema, $tgl, $ket);
}
function rayaData(string $tema, string $tgl, string $ket = ''): array {
    $th = (int)substr($tgl, 0, 4);
    $isi = fn(string $s) => strtr($s, ['{th}' => (string)$th, '{hut}' => (string)($th - 1945)]);
    if ($tema === 'kemerdekaan') $ket = 'HUT RI ke-' . ($th - 1945);
    $hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'][(int)date('w', strtotime($tgl))];
    $tglTxt = $hari . ', ' . (int)substr($tgl, 8, 2) . ' ' . RAYA_BULAN[(int)substr($tgl, 5, 2)] . ' ' . $th;
    return ['tema' => $tema, 'tgl' => $tgl, 'judul' => $isi(RAYA_TEMA[$tema][0]), 'isi' => $isi(RAYA_TEMA[$tema][1]),
        'besar' => $ket !== '' ? $ket : $tglTxt, 'kecil' => $ket !== '' ? $tglTxt : '', 'tinta' => RAYA_TINTA_GELAP[$tema] ?? '#FFFFFF',
        'sampai' => date('Y-m-d', strtotime($tgl . ' +' . (RAYA_HARI - 1) . ' day'))];
}
/** Terjemahkan data kartu ke bahasa Inggris. */
function rayaInggris(array $r): array {
    $t = strtotime($r['tgl']); $n = (int)date('Y', $t) - 1945;
    [$j, $i] = RAYA_TEMA_EN[$r['tema']]; $tglTxt = date('l, j F Y', $t);
    $ket = $r['kecil'] === '' ? '' : ($r['tema'] === 'kemerdekaan'
        ? $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th')) . ' Anniversary' : strtr($r['besar'], RAYA_KET_EN));
    return ['judul' => strtr($j, ['{th}' => date('Y', $t)]), 'isi' => $i, 'besar' => $ket ?: $tglTxt, 'kecil' => $ket ? $tglTxt : '', 'en' => true] + $r;
}
/** Hari raya yang sedang tayang sekarang, terbaru lebih dulu. Pengecualian: Natal tayang sampai diganti kartu Tahun Baru. */
function rayaAktif(?int $now = null, int $hari = RAYA_HARI): array {
    $now ??= time(); $o = []; $jam = sprintf(' %02d:00', RAYA_JAM);
    for ($i = 0; $i < $hari; $i++) {
        $tgl = date('Y-m-d', strtotime(date('Y-m-d', $now) . " -$i day"));
        $r = rayaPada($tgl);
        if ($r && $r['tema'] !== 'natal' && $now >= strtotime($tgl . $jam)) $o[] = ['sampai' => date('Y-m-d', strtotime($tgl . ' +' . ($hari - 1) . ' day'))] + $r;
    }
    $th = (int)date('Y', $now) - (date('n', $now) === '1' ? 1 : 0); $ganti = ($th + 1) . '-01-01';
    if ($now >= strtotime("$th-12-25$jam") && $now < strtotime($ganti . $jam)) $o[] = ['sampai' => $ganti] + rayaPada("$th-12-25");
    return $o;
}

/** Pasang pengumuman hari raya yang sedang tayang (dipanggil info_list di api.php). Tiap hari raya dipasang sekali; bila dihapus HRD tidak muncul lagi. */
function rayaCek(): void {
    $aktif = rayaAktif(); if (!$aktif) return;
    $done = jget('raya_done.json', []);
    if (!array_filter($aktif, fn($r) => !in_array($r['tgl'], $done, true))) return;
    $fp = @fopen(dataPath('hut.lock'), 'c'); if ($fp && !flock($fp, LOCK_EX | LOCK_NB)) { fclose($fp); return; } // kunci sama dengan hutCek
    try {
        $done = jget('raya_done.json', []); $all = jget('pengumuman.json');
        foreach (array_reverse($aktif) as $r) {
            if (in_array($r['tgl'], $done, true)) continue;
            if ($r['tema'] === 'tahunbaru') { // kartu Tahun Baru menggantikan kartu Natal
                $all = array_values(array_filter($all, fn($x) => ($x['raya']['tema'] ?? '') !== 'natal'));
            }
            $fname = 'Kartu Ucapan - ' . $r['judul'] . '.pdf'; $bin = rayaPdf($r);
            $fid = simpanFile($bin, $fname, 'application/pdf', 30 * 86400, 'raya');
            $all[] = ['id' => bin2hex(random_bytes(6)), 'key' => 'raya-' . $r['tgl'], 'judul' => $r['judul'], 'isi' => $r['isi'],
                'sampai' => $r['sampai'], 'oleh' => 'PT. Surya Kamangta', 'at' => $r['tgl'] . sprintf(' %02d:00', RAYA_JAM),
                'raya' => ['tema' => $r['tema'], 'besar' => $r['besar'], 'kecil' => $r['kecil'], 'tinta' => $r['tinta']],
                'lamp' => ['fid' => $fid, 'nama' => $fname, 'size' => strlen($bin), 'ext' => 'pdf']];
            $done[] = $r['tgl'];
        }
        jput('pengumuman.json', array_slice($all, -100));
        jput('raya_done.json', array_slice($done, -40));
    } catch (Throwable $ex) {
        error_log('rayaCek: ' . $ex->getMessage());
    } finally { if ($fp) { flock($fp, LOCK_UN); fclose($fp); } }
}

/** Kartu ucapan PDF A5 lanskap (½ A4): gambar tema + baris tanggal, tanpa library. */
function rayaPdf(array $r): string {
    $img = @file_get_contents(__DIR__ . '/hari-raya/' . (empty($r['en']) ? '' : 'en/') . $r['tema'] . '.jpg');
    if ($img === false) throw new RuntimeException('Gambar kartu ' . $r['tema'] . '.jpg tidak ada di folder hari-raya.');
    [$iw, $ih] = getimagesizefromstring($img);
    $W = 595.28; $H = 419.53;
    $esc = fn(string $s) => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string)@iconv('UTF-8', 'Windows-1252//TRANSLIT', $s));
    $rgb = fn(string $h) => sprintf('%.3f %.3f %.3f', hexdec(substr($h, 1, 2)) / 255, hexdec(substr($h, 3, 2)) / 255, hexdec(substr($h, 5, 2)) / 255);
    $bayang = isset(RAYA_TINTA_GELAP[$r['tema']]) ? '#FFFFFF' : '#000000';
    $s = $W / 800; $yB = $H - ($r['kecil'] !== '' ? 512 : 526) * $s; $yK = $H - 537 * $s; // baris besar: tahun Hijriah / HUT ke- / tanggal
    $t = fn(string $col, float $dx, float $dy) => sprintf("%s rg BT /F1 %.2f Tf %.2f %.2f Td (%s) Tj ET BT /F1 %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $rgb($col),
        26 * $s, 53 * $s + $dx, $yB + $dy, $esc($r['besar']), 17 * $s, 54 * $s + $dx, $yK + $dy, $esc($r['kecil']));
    $c = "q $W 0 0 $H 0 0 cm /Im1 Do Q\n/G1 gs\n" . $t($bayang, 0.4, -1.3) . $t($bayang, 0, -0.7) . "/G0 gs\n" . $t($r['tinta'], 0, 0);
    $obj = [1 => '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $W $H] /Resources << /Font << /F1 5 0 R >> /XObject << /Im1 6 0 R >> /ExtGState << /G0 << /ca 1 >> /G1 << /ca 0.45 >> >> >> /Contents 4 0 R >>",
        '<< /Length ' . strlen($c) . " >>\nstream\n$c\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        "<< /Type /XObject /Subtype /Image /Width $iw /Height $ih /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($img) . " >>\nstream\n$img\nendstream",
        '<< /Title (' . $esc($r['judul']) . ') /Author (PT. Surya Kamangta) >>'];
    $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $xref = '';
    foreach ($obj as $i => $o) { $xref .= sprintf("%010d 00000 n \n", strlen($out)); $out .= "$i 0 obj\n$o\nendobj\n"; }
    return $out . "xref\n0 8\n0000000000 65535 f \n$xref" . "trailer\n<< /Size 8 /Root 1 0 R /Info 7 0 R >>\nstartxref\n" . strlen($out) . "\n%%EOF";
}
