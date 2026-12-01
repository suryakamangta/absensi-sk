<?php
/**
 * Rekap Absen & Lembur per periode -> file Excel (.xlsx), format "CONTOH_OKT_2026_format_baru".
 * Dipakai api.php: aksi lembur_xlsx (unduh) dan lembur_notion (simpan ke database Notion "Payroll Lembur").
 * Tanpa library: file .xlsx (zip + XML) ditulis sendiri.
 */

declare(strict_types=1);

/* =====================================================================
 * 1. Penulis .xlsx minimal
 * ===================================================================== */
final class MiniXlsx
{
    private array $sheets = [];
    private array $fonts = ['<font><sz val="10"/><name val="Arial"/></font>'];
    private array $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>'];
    private array $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>'];
    private array $numFmts = [];
    private array $xfs = ['<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'];
    private array $xfKey = [];
    private array $dxfs = [];

    public static function col(int $c): string
    {
        $s = '';
        while ($c > 0) { $m = ($c - 1) % 26; $s = chr(65 + $m) . $s; $c = intdiv($c - 1, 26); }
        return $s;
    }
    public static function ref(int $c, int $r, bool $absC = false, bool $absR = false): string
    {
        return ($absC ? '$' : '') . self::col($c) . ($absR ? '$' : '') . $r;
    }
    private static function x(string $s): string { return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }

    public function sheet(string $name, bool $hidden = false): void
    {
        $this->sheets[$name] = ['cells' => [], 'merge' => [], 'cols' => [], 'rowH' => [], 'hideRow' => [], 'freeze' => null,
            'cf' => [], 'dv' => [], 'hidden' => $hidden, 'tab' => null];
    }
    /** Nilai: string | int | float | ['f' => rumus tanpa '=', 'v' => cache] | null. */
    public function set(string $sh, int $c, int $r, $v, array $st = []): void
    {
        $this->sheets[$sh]['cells'][$r][$c] = [$v, $this->style($st)];
    }
    public function merge(string $sh, int $c1, int $r1, int $c2, int $r2): void
    {
        $this->sheets[$sh]['merge'][] = self::ref($c1, $r1) . ':' . self::ref($c2, $r2);
    }
    public function width(string $sh, int $c, float $w): void { $this->sheets[$sh]['cols'][$c] = $w; }
    public function height(string $sh, int $r, float $h): void { $this->sheets[$sh]['rowH'][$r] = $h; }
    public function hideRow(string $sh, int $r): void { $this->sheets[$sh]['hideRow'][$r] = true; }
    public function freeze(string $sh, int $c, int $r): void { $this->sheets[$sh]['freeze'] = [$c, $r]; }
    public function tab(string $sh, string $rgb): void { $this->sheets[$sh]['tab'] = $rgb; }
    /** Format bersyarat: $dxf = ['fill' => 'RRGGBB', 'color' => 'RRGGBB', 'b' => true]. */
    public function cf(string $sh, string $range, string $formula, array $dxf): void
    {
        $this->sheets[$sh]['cf'][] = [$range, $formula, $this->dxf($dxf)];
    }
    public function listValidation(string $sh, string $ranges, array $items, string $prompt, string $err): void
    {
        $this->sheets[$sh]['dv'][] = [$ranges, $items, $prompt, $err];
    }

    private function dxf(array $d): int
    {
        $x = '<dxf>';
        if (!empty($d['color']) || !empty($d['b'])) {
            $x .= '<font>' . (!empty($d['b']) ? '<b/>' : '') . (!empty($d['color']) ? '<color rgb="FF' . $d['color'] . '"/>' : '') . '</font>';
        }
        if (!empty($d['fill'])) $x .= '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $d['fill'] . '"/><bgColor rgb="FF' . $d['fill'] . '"/></patternFill></fill>';
        $x .= '</dxf>';
        $i = array_search($x, $this->dxfs, true);
        if ($i === false) { $this->dxfs[] = $x; $i = count($this->dxfs) - 1; }
        return $i;
    }
    private function idx(array &$list, string $xml): int
    {
        $i = array_search($xml, $list, true);
        if ($i === false) { $list[] = $xml; $i = count($list) - 1; }
        return $i;
    }
    /** Gaya: b, i, sz, color, fill, nf (format angka), ha, va, wrap, border. */
    private function style(array $st): int
    {
        if (!$st) return 0;
        ksort($st);
        $key = json_encode($st);
        if (isset($this->xfKey[$key])) return $this->xfKey[$key];
        $font = '<font>' . (!empty($st['b']) ? '<b/>' : '') . (!empty($st['i']) ? '<i/>' : '') . '<sz val="' . ($st['sz'] ?? 10) . '"/>'
            . (!empty($st['color']) ? '<color rgb="FF' . $st['color'] . '"/>' : '') . '<name val="Arial"/></font>';
        $fontId = $this->idx($this->fonts, $font);
        $fillId = 0;
        if (!empty($st['fill'])) $fillId = $this->idx($this->fills, '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $st['fill'] . '"/><bgColor indexed="64"/></patternFill></fill>');
        $borderId = 0;
        if (!empty($st['border'])) {
            $s = '<left style="thin"><color rgb="FFBFBFBF"/></left><right style="thin"><color rgb="FFBFBFBF"/></right><top style="thin"><color rgb="FFBFBFBF"/></top><bottom style="thin"><color rgb="FFBFBFBF"/></bottom>';
            $borderId = $this->idx($this->borders, '<border>' . $s . '<diagonal/></border>');
        }
        $nf = 0;
        if (!empty($st['nf'])) {
            $builtin = ['0' => 1, '#,##0' => 3, '0%' => 9];
            if (isset($builtin[$st['nf']])) $nf = $builtin[$st['nf']];
            else {
                $i = array_search($st['nf'], $this->numFmts, true);
                if ($i === false) { $this->numFmts[] = $st['nf']; $i = count($this->numFmts) - 1; }
                $nf = 164 + $i;
            }
        }
        $al = '';
        if (!empty($st['ha']) || !empty($st['va']) || !empty($st['wrap'])) {
            $al = '<alignment' . (!empty($st['ha']) ? ' horizontal="' . $st['ha'] . '"' : '') . ' vertical="' . ($st['va'] ?? 'center') . '"'
                . (!empty($st['wrap']) ? ' wrapText="1"' : '') . '/>';
        }
        $xf = '<xf numFmtId="' . $nf . '" fontId="' . $fontId . '" fillId="' . $fillId . '" borderId="' . $borderId . '" xfId="0"'
            . ($nf ? ' applyNumberFormat="1"' : '') . ($fontId ? ' applyFont="1"' : '') . ($fillId ? ' applyFill="1"' : '') . ($borderId ? ' applyBorder="1"' : '')
            . ($al ? ' applyAlignment="1">' . $al . '</xf>' : '/>');
        $this->xfs[] = $xf;
        return $this->xfKey[$key] = count($this->xfs) - 1;
    }

    private function sheetXml(array $s): string
    {
        $o = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        if ($s['tab']) $o .= '<sheetPr><tabColor rgb="FF' . $s['tab'] . '"/></sheetPr>';
        $o .= '<sheetViews><sheetView workbookViewId="0" zoomScale="90">';
        if ($s['freeze']) {
            [$c, $r] = $s['freeze'];
            $o .= '<pane' . ($c > 1 ? ' xSplit="' . ($c - 1) . '"' : '') . ($r > 1 ? ' ySplit="' . ($r - 1) . '"' : '')
                . ' topLeftCell="' . self::ref($c, $r) . '" activePane="' . ($c > 1 && $r > 1 ? 'bottomRight' : ($r > 1 ? 'bottomLeft' : 'topRight')) . '" state="frozen"/>';
        }
        $o .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="13.2"/>';
        if ($s['cols']) {
            ksort($s['cols']);
            $o .= '<cols>';
            foreach ($s['cols'] as $c => $w) $o .= '<col min="' . $c . '" max="' . $c . '" width="' . $w . '" customWidth="1"/>';
            $o .= '</cols>';
        }
        $o .= '<sheetData>';
        $rows = array_keys($s['cells'] + $s['rowH'] + $s['hideRow']);
        sort($rows);
        foreach ($rows as $r) {
            $o .= '<row r="' . $r . '"' . (isset($s['rowH'][$r]) ? ' ht="' . $s['rowH'][$r] . '" customHeight="1"' : '') . (isset($s['hideRow'][$r]) ? ' hidden="1"' : '') . '>';
            $cells = $s['cells'][$r] ?? [];
            ksort($cells);
            foreach ($cells as $c => [$v, $st]) {
                $a = ' r="' . self::ref($c, $r) . '"' . ($st ? ' s="' . $st . '"' : '');
                if (is_array($v)) {
                    $cv = $v['v'] ?? null;
                    if (is_string($cv)) $o .= '<c' . $a . ' t="str"><f>' . self::x($v['f']) . '</f><v>' . self::x($cv) . '</v></c>';
                    elseif ($cv !== null) $o .= '<c' . $a . '><f>' . self::x($v['f']) . '</f><v>' . (+$cv) . '</v></c>';
                    else $o .= '<c' . $a . '><f>' . self::x($v['f']) . '</f></c>';
                } elseif (is_int($v) || is_float($v)) $o .= '<c' . $a . '><v>' . $v . '</v></c>';
                elseif ($v === null || $v === '') $o .= '<c' . $a . '/>';
                else $o .= '<c' . $a . ' t="inlineStr"><is><t xml:space="preserve">' . self::x((string)$v) . '</t></is></c>';
            }
            $o .= '</row>';
        }
        $o .= '</sheetData>';
        if ($s['merge']) {
            $o .= '<mergeCells count="' . count($s['merge']) . '">';
            foreach ($s['merge'] as $m) $o .= '<mergeCell ref="' . $m . '"/>';
            $o .= '</mergeCells>';
        }
        $prio = 1;
        foreach ($s['cf'] as [$range, $f, $dxf]) {
            $o .= '<conditionalFormatting sqref="' . $range . '"><cfRule type="expression" dxfId="' . $dxf . '" priority="' . ($prio++) . '"><formula>' . self::x($f) . '</formula></cfRule></conditionalFormatting>';
        }
        if ($s['dv']) {
            $o .= '<dataValidations count="' . count($s['dv']) . '">';
            foreach ($s['dv'] as [$ranges, $items, $prompt, $err]) {
                $o .= '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1" errorTitle="Isian lembur" error="' . self::x($err)
                    . '" promptTitle="Lembur?" prompt="' . self::x($prompt) . '" sqref="' . $ranges . '"><formula1>"' . self::x(implode(',', $items)) . '"</formula1></dataValidation>';
            }
            $o .= '</dataValidations>';
        }
        $o .= '<pageMargins left="0.3" right="0.3" top="0.4" bottom="0.4" header="0.2" footer="0.2"/>'
            . '<pageSetup paperSize="9" orientation="landscape" fitToHeight="0"/></worksheet>';
        return $o;
    }

    public function build(): string
    {
        $files = [];
        $names = array_keys($this->sheets);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView activeTab="0"/></bookViews><sheets>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($names as $i => $n) {
            $id = $i + 1;
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $id . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wb .= '<sheet name="' . self::x($n) . '" sheetId="' . $id . '"' . ($this->sheets[$n]['hidden'] ? ' state="hidden"' : '') . ' r:id="rId' . $id . '"/>';
            $rels .= '<Relationship Id="rId' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $id . '.xml"/>';
            $files['xl/worksheets/sheet' . $id . '.xml'] = $this->sheetXml($this->sheets[$n]);
        }
        $ct .= '</Types>';
        $wb .= '</sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>';
        $rels .= '<Relationship Id="rId' . (count($names) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
        $nf = '';
        if ($this->numFmts) {
            $nf = '<numFmts count="' . count($this->numFmts) . '">';
            foreach ($this->numFmts as $i => $f) $nf .= '<numFmt numFmtId="' . (164 + $i) . '" formatCode="' . self::x($f) . '"/>';
            $nf .= '</numFmts>';
        }
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $nf
            . '<fonts count="' . count($this->fonts) . '">' . implode('', $this->fonts) . '</fonts>'
            . '<fills count="' . count($this->fills) . '">' . implode('', $this->fills) . '</fills>'
            . '<borders count="' . count($this->borders) . '">' . implode('', $this->borders) . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . implode('', $this->xfs) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="' . count($this->dxfs) . '">' . implode('', $this->dxfs) . '</dxfs></styleSheet>';
        $files = ['[Content_Types].xml' => $ct,
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $wb, 'xl/_rels/workbook.xml.rels' => $rels, 'xl/styles.xml' => $styles] + $files;
        return self::zip($files);
    }

    /** Zip sederhana (deflate) tanpa ekstensi ZipArchive. */
    public static function zip(array $files): string
    {
        $data = ''; $cd = ''; $n = 0;
        [$dt, $dd] = self::dosTime();
        foreach ($files as $name => $content) {
            $crc = crc32($content);
            $z = gzdeflate($content, 6);
            $hdr = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, $dt, $dd, $crc, strlen($z), strlen($content), strlen($name), 0);
            $off = strlen($data);
            $data .= $hdr . $name . $z;
            $cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, $dt, $dd, $crc, strlen($z), strlen($content), strlen($name), 0, 0, 0, 0, 0, $off) . $name;
            $n++;
        }
        return $data . $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($cd), strlen($data), 0);
    }
    private static function dosTime(): array
    {
        $t = getdate();
        return [($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2), (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday']];
    }
}

/* =====================================================================
 * 2. Data rekap satu periode lembur
 * ===================================================================== */
const RL_HARI = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
const RL_BULAN = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

/** Karyawan yang absennya tidak dimasukkan ke Excel rekap lembur (id Notion tanpa strip). */
const REKAP_TANPA = [
    '424a2b015d228176aa2cfcc68010bdbf' => 'Dermawanta',
    '424a2b015d22819fab22ef6211c7b5c8' => 'Ronald J. M. Dethan',
];
function rlQueryAll(string $ds, array $body, int $max = 3000): array
{
    $all = []; $cursor = null;
    do {
        if ($cursor) $body['start_cursor'] = $cursor;
        $r = notion('POST', "/v1/data_sources/$ds/query", $body);
        $all = array_merge($all, $r['results'] ?? []);
        $cursor = ($r['has_more'] ?? false) ? ($r['next_cursor'] ?? null) : null;
    } while ($cursor && count($all) < $max);
    return $all;
}
function rlTime(string $v): ?float
{
    return preg_match('/^(\d{1,2}):(\d{2})/', $v, $m) ? ((int)$m[1] * 60 + (int)$m[2]) / 1440 : null;
}
function rlSerial(string $ymd): int { return (int)round((strtotime($ymd . ' 00:00:00 UTC') - strtotime('1899-12-30 00:00:00 UTC')) / 86400); }

/** Kumpulkan data periode 'YYYY-MM' dari Notion. */
function rekapLemburData(string $bln): array
{
    global $CFG;
    if (!preg_match('/^(\d{4})-(\d{2})$/', $bln, $mm)) throw new RuntimeException('Bulan tidak valid.');
    $y = (int)$mm[1]; $mo = (int)$mm[2];
    $py = $mo === 1 ? $y - 1 : $y; $pm = $mo === 1 ? 12 : $mo - 1;
    $mulai = date('Y-m-d', strtotime(tutupBuku($py, $pm) . ' +1 day'));
    $akhir = tutupBuku($y, $mo);
    $label = sprintf('%04d-%02d %s', $y, $mo, BLN_ID[$mo]);
    // Pengecualian (LEMBUR_MULAI_KHUSUS, mis. Jefry dari 27 Okt): di periode pertama kolom tanggal dimulai dari tanggal khusus
    // agar lembur yang belum dibayar tampil sebagai kolom biasa (karyawan lain dibiarkan kosong di tanggal tsb).
    $khususMulai = [];
    if ($mulai === LEMBUR_MULAI) foreach (LEMBUR_MULAI_KHUSUS as $kidK => $tglK) if ($tglK < $mulai) $khususMulai[$kidK] = $tglK;
    $gridMulai = $khususMulai ? min(min($khususMulai), $mulai) : $mulai;
    $hari = [];
    for ($t = strtotime($gridMulai); $t <= strtotime($akhir); $t += 86400) $hari[] = date('Y-m-d', $t);

    $kar = rlQueryAll(DS_KARYAWAN, ['filter' => ['property' => 'Aktif', 'checkbox' => ['equals' => true]],
        'sorts' => [['property' => 'Nama Lengkap', 'direction' => 'ascending']], 'page_size' => 100]);
    $emp = [];
    foreach ($kar as $k) {
        if (chk($k, 'Approver Lembur')) continue; // Direktur tidak absen
        if (isset(REKAP_TANPA[nid($k['id'])])) continue; // tidak dimasukkan ke Excel rekap (permintaan HRD)
        $pang = txt($k, 'Nama Panggilan');
        $full = txt($k, 'Nama Lengkap');
        $nm = mb_strtoupper($pang !== '' ? $pang : (explode(' ', $full)[0] ?? $full));
        $tarif = [];
        foreach (['Sore', 'Malam', 'Weekend'] as $kol) $tarif[$kol] = [(float)(num($k, "Lembur $kol Transport") ?? 0), (float)(num($k, "Lembur $kol Uang Makan") ?? 0)];
        // Tarif Malam kosong (mis. karyawan Lembur Flat) -> pakai tarif Sore agar tidak terhitung Rp 0.
        if (array_sum($tarif['Malam']) == 0) $tarif['Malam'] = $tarif['Sore'];
        $emp[nid($k['id'])] = ['nama' => $nm, 'full' => $full, 'flat' => chk($k, 'Lembur Flat'), 'tarif' => $tarif, 'hari' => [], 'susulan' => 0.0, 'susulanList' => []];
    }
    // Nama panggilan dobel -> tambahkan inisial nama belakang agar rumus tarif (cari nama) tetap tepat.
    $cnt = array_count_values(array_column($emp, 'nama'));
    foreach ($emp as &$e) if ($cnt[$e['nama']] > 1) { $p = explode(' ', $e['full']); $e['nama'] .= ' ' . mb_strtoupper(mb_substr(end($p), 0, 1)); }
    unset($e);

    $abs = rlQueryAll(DS_ABSENSI, ['filter' => ['and' => [
        ['property' => 'Tanggal', 'date' => ['on_or_after' => $gridMulai]],
        ['property' => 'Tanggal', 'date' => ['on_or_before' => $akhir]],
    ]], 'page_size' => 100]);
    // Lembur susulan: diajukan terlambat, tanggalnya sebelum periode tapi masuk Bulan Lembur periode ini.
    $sus = rlQueryAll(DS_ABSENSI, ['filter' => ['and' => [
        ['property' => 'Bulan Lembur', 'select' => ['equals' => $label]],
        ['property' => 'Tanggal', 'date' => ['before' => $mulai]],
    ]], 'page_size' => 100]);
    $lok = ['Lapangan' => 'LAP', 'WFH' => 'WFH', 'Di Luar Kantor' => 'LUAR', 'Operation Office' => 'OPS'];
    foreach ($abs as $x) {
        $id = nid($x['properties']['Karyawan']['relation'][0]['id'] ?? '');
        $t = $x['properties']['Tanggal']['date']['start'] ?? '';
        if (!isset($emp[$id]) || $t > $akhir) continue;
        if ($t < $mulai && !(isset($khususMulai[$id]) && $t >= $khususMulai[$id])) continue; // tanggal sebelum periode hanya untuk karyawan khusus
        $m = txt($x, 'Jam Masuk'); $k = txt($x, 'Jam Keluar');
        $st = sel($x, 'Status Lembur'); $tp = sel($x, 'Tipe Lembur');
        $ket = [];
        $sk = sel($x, 'Status Kehadiran');
        if ($sk !== '' && $sk !== 'Hadir') $ket[] = mb_strtoupper($sk);
        if (isset($lok[sel($x, 'Lokasi Kerja')])) $ket[] = $lok[sel($x, 'Lokasi Kerja')];
        $lb = ''; $pot = 0;
        if ($st === 'Disetujui' && $m === '' && $k === '' && $t >= date('Y-m-d')) {
            $pot = 1; $ket[] = 'ACC BLM ABSEN'; // disetujui di muka, harinya belum lewat: cek dulu sebelum dibayar
        } elseif ($st === 'Disetujui') {
            // Sudah lewat & di-ACC Direktur meski tanpa absen (mis. OT lapangan dicatat di Notion): tetap dihitung.
            if ($m === '' && $k === '') $ket[] = 'ACC TNP ABSEN';
            if ($tp === '' || $tp === 'Lembur') $tp = $tp === 'Lembur' ? 'Sore' : tipeOtomatis($t, $k, $emp[$id]['flat']);
            if ($tp === 'Lembur' || ($emp[$id]['flat'] && $tp === 'Malam')) $tp = 'Sore'; // Lembur Flat: hari kerja selalu tarif Sore
            $lb = ['Sore' => 'S', 'Malam' => 'M', 'Weekend' => 'W'][$tp] ?? 'S';
        } elseif ($st === 'Ditolak' || $st === 'Tidak Mengajukan') $lb = 'X';
        elseif ($st === 'Diajukan') { $pot = 1; $ket[] = 'ACC?'; }
        elseif (potensiLembur($x, false)) $pot = 1;
        $emp[$id]['hari'][$t] = ['m' => $m, 'k' => $k, 'lb' => $lb, 'pot' => $pot, 'ket' => $ket, 'alasan' => txt($x, 'Keterangan Lembur')];
    }
    $sudah = [];
    foreach ($sus as $x) {
        if (isset($sudah[$x['id']])) continue; $sudah[$x['id']] = 1;
        $id = nid($x['properties']['Karyawan']['relation'][0]['id'] ?? '');
        $tx = $x['properties']['Tanggal']['date']['start'] ?? '';
        if (!isset($emp[$id]) || sel($x, 'Status Lembur') !== 'Disetujui' || $tx === '' || $tx >= $mulai || sel($x, 'Bulan Lembur') !== $label) continue;
        if (isset($khususMulai[$id]) && $tx >= $khususMulai[$id]) continue; // sudah tampil di kolom tanggalnya
        $emp[$id]['susulan'] += (float)(num($x, 'Nominal Lembur') ?? 0);
        $emp[$id]['susulanList'][] = date('j/n', strtotime($x['properties']['Tanggal']['date']['start'] ?? 'now'));
    }
    // Cuti / izin / sakit yang disetujui.
    $cuti = rlQueryAll(DS_CUTI, ['filter' => ['and' => [
        ['property' => 'Status Approval', 'select' => ['equals' => 'Disetujui']],
        ['property' => 'Tanggal Cuti', 'date' => ['on_or_before' => $akhir]],
    ]], 'page_size' => 100]);
    foreach ($cuti as $c) {
        $id = nid($c['properties']['Karyawan']['relation'][0]['id'] ?? '');
        if (!isset($emp[$id])) continue;
        $a = $c['properties']['Tanggal Cuti']['date']['start'] ?? ''; $b = $c['properties']['Tanggal Cuti']['date']['end'] ?? '' ?: $a;
        if ($a === '' || $b < $mulai) continue;
        $j = sel($c, 'Jenis Cuti');
        $code = stripos($j, 'sakit') !== false ? 'SAKIT' : ($j === 'Izin' ? 'IZIN' : 'CUTI');
        foreach ($hari as $t) {
            if ($t < $a || $t > $b) continue;
            if ($t < $mulai && !(isset($khususMulai[$id]) && $t >= $khususMulai[$id])) continue;
            $emp[$id]['hari'][$t] ??= ['m' => '', 'k' => '', 'lb' => '', 'pot' => 0, 'ket' => [], 'alasan' => ''];
            if (!in_array($code, $emp[$id]['hari'][$t]['ket'], true)) array_unshift($emp[$id]['hari'][$t]['ket'], $code);
            $emp[$id]['hari'][$t]['cuti'] = 1;
        }
    }
    $libur = array_values(array_filter(LIBUR, fn($d) => $d >= $mulai && $d <= $akhir));
    return ['bulan' => $bln, 'label' => $label, 'judul' => RL_BULAN[$mo] . ' ' . $y, 'mulai' => $mulai, 'akhir' => $akhir, 'hari' => $hari,
        'libur' => LIBUR, 'liburPeriode' => $libur, 'emp' => array_values($emp),
        'jamMasuk' => (int)($CFG['jam_masuk_menit'] ?? 480), 'jamPulang' => (string)($CFG['jam_pulang'] ?? '16:30'),
        'minLembur' => (int)($CFG['lembur_min_menit'] ?? 60), 'dibuat' => date('Y-m-d H:i')];
}

/** Hitung ringkasan (sama dengan rumus di Excel) untuk properti Notion & tampilan aplikasi. */
function rekapLemburRingkas(array $d): array
{
    $tot = 0.0; $n = ['S' => 0, 'M' => 0, 'W' => 0]; $belum = 0; $tunggu = 0; $per = [];
    foreach ($d['emp'] as $e) {
        $c = ['S' => 0, 'M' => 0, 'W' => 0]; $b = 0; $w = 0;
        foreach ($e['hari'] as $h) {
            if (isset($c[$h['lb']])) $c[$h['lb']]++;
            if ($h['pot'] && $h['lb'] === '') { $b++; if (in_array('ACC?', $h['ket'], true)) $w++; }
        }
        $rp = $c['S'] * array_sum($e['tarif']['Sore']) + $c['M'] * array_sum($e['tarif']['Malam']) + $c['W'] * array_sum($e['tarif']['Weekend']) + $e['susulan'];
        foreach ($c as $kk => $v) $n[$kk] += $v;
        $tot += $rp; $belum += $b; $tunggu += $w;
        $per[] = ['nama' => $e['nama'], 'S' => $c['S'], 'M' => $c['M'], 'W' => $c['W'], 'susulan' => $e['susulan'], 'total' => $rp, 'belum' => $b];
    }
    return ['total' => $tot, 'kali' => array_sum($n), 'n' => $n, 'belum' => $belum, 'tunggu' => $tunggu, 'per' => $per];
}

/* =====================================================================
 * 3. Susun workbook (format sama dengan CONTOH_OKT_2026_format_baru)
 * ===================================================================== */
function rekapLemburXlsx(array $d): string
{
    $X = new MiniXlsx();
    $A = 'Absen & Lembur'; $P = 'Pengaturan'; $Q = 'Perlu Dicek'; $C = 'Cara Pakai';
    $X->sheet($A); $X->sheet($Q); $X->sheet($P); $X->sheet($C);
    $X->tab($A, '12305A'); $X->tab($Q, 'C0392B'); $X->tab($P, 'F1C232');
    $ref = fn(int $c, int $r, bool $ac = false, bool $ar = false) => MiniXlsx::ref($c, $r, $ac, $ar);
    $AQ = "'Absen & Lembur'!";

    $ORANYE = 'F8CBAD'; $HIJAU = 'C6EFCE'; $BIRU = 'BDD7EE'; $BIRUTUA = '1F4E79'; $KUNING = 'FFF2CC'; $MERAH = 'FF9999'; $NAVY = '12305A'; $ABU = 'F2F2F2'; $INPUT = 'FFFDE7';
    $h = $d['hari']; $nH = count($h);
    $c0 = 4; $cL = $c0 + $nH - 1; $sc = $cL + 2;
    $colSum = ['sx' => $sc, 'srp' => $sc + 1, 'mx' => $sc + 2, 'mrp' => $sc + 3, 'wx' => $sc + 4, 'wrp' => $sc + 5, 'sus' => $sc + 6, 'tot' => $sc + 7, 'belum' => $sc + 8, 'telat' => $sc + 9, 'anom' => $sc + 10];
    $liburSet = array_flip($d['libur']);
    $isLibur = fn(string $t) => (int)date('N', strtotime($t)) >= 6 || isset($liburSet[$t]);
    $jm = $d['jamMasuk'] / 1440;

    /* ---------- Pengaturan ---------- */
    $X->width($P, 1, 2); $X->width($P, 2, 44); foreach (range(3, 8) as $c) $X->width($P, $c, 13); $X->width($P, 9, 40); $X->width($P, 10, 3); $X->width($P, 11, 13); $X->width($P, 12, 40);
    $X->set($P, 2, 1, 'PENGATURAN — sel berlatar kuning muda boleh diubah', ['b' => true, 'sz' => 12, 'color' => $NAVY]);
    $inp = ['fill' => $INPUT, 'border' => true, 'ha' => 'center'];
    $X->set($P, 2, 2, 'Periode mulai'); $X->set($P, 3, 2, rlSerial($d['hari'][0]), $inp + ['nf' => 'dd mmm yyyy']); // kolom tanggal pertama (bisa lebih awal untuk karyawan khusus)
    $X->set($P, 2, 3, 'Periode akhir (tutup buku)'); $X->set($P, 3, 3, rlSerial($d['akhir']), $inp + ['nf' => 'dd mmm yyyy']);
    $pul = rlTime($d['jamPulang']) ?? 990 / 1440;
    $X->set($P, 2, 4, "Tandai 'potensi lembur' jika pulang ≥"); $X->set($P, 3, 4, $pul + $d['minLembur'] / 1440, $inp + ['nf' => 'hh:mm']);
    $X->set($P, 4, 4, '← jam pulang ' . $d['jamPulang'] . ' + ' . $d['minLembur'] . ' menit (dipakai saat file dibuat)', ['i' => true, 'color' => '7F7F7F']);
    $X->set($P, 2, 5, 'Tarif malam jika pulang ≥'); $X->set($P, 3, 5, 20 / 24, $inp + ['nf' => 'hh:mm']);
    $X->set($P, 2, 6, 'Pulang lewat tengah malam: jam pulang sebelum'); $X->set($P, 3, 6, 5 / 24, $inp + ['nf' => 'hh:mm']);
    $X->set($P, 2, 8, 'Jam masuk kerja (lewat dari ini = telat, merah)'); $X->set($P, 3, 8, $jm, $inp + ['nf' => 'hh:mm']);
    $X->set($P, 2, 10, 'TARIF LEMBUR PER KARYAWAN (per kali lembur) — dari Notion Karyawan', ['b' => true, 'color' => $NAVY]);
    $X->set($P, 11, 10, 'TANGGAL MERAH / LIBUR NASIONAL', ['b' => true, 'color' => $NAVY]);
    $hd = ['b' => true, 'fill' => $ABU, 'border' => true, 'ha' => 'center', 'wrap' => true];
    foreach (['Nama', "Sore 16:30–20:00\nUpah", "Sore\nUang Makan", "Malam 20:00–00:00\nUpah", "Malam\nUang Makan", "Weekend/Tgl Merah\nUpah", "Weekend\nUang Makan", 'Keterangan'] as $i => $t) $X->set($P, 2 + $i, 11, $t, $hd);
    $X->set($P, 11, 11, 'Tanggal', $hd); $X->set($P, 12, 11, 'Keterangan', $hd);
    $X->height($P, 11, 30);
    $tr = 12;
    foreach ($d['emp'] as $e) {
        $X->set($P, 2, $tr, $e['nama'], ['border' => true]);
        $vals = [$e['tarif']['Sore'][0], $e['tarif']['Sore'][1], $e['tarif']['Malam'][0], $e['tarif']['Malam'][1], $e['tarif']['Weekend'][0], $e['tarif']['Weekend'][1]];
        foreach ($vals as $i => $v) $X->set($P, 3 + $i, $tr, $v, ['fill' => $INPUT, 'border' => true, 'nf' => '#,##0']);
        $ket = $e['full'] . ($e['flat'] ? ' · Lembur flat (hari kerja pakai tarif Sore)' : '');
        if (!array_sum($vals)) $ket .= ' · TARIF BELUM DIISI di Notion';
        $X->set($P, 9, $tr, $ket, ['border' => true, 'color' => array_sum($vals) ? '000000' : 'C00000']);
        $tr++;
    }
    $tLast = max(60, $tr + 10);
    $lr = 12;
    foreach ($d['libur'] as $lb) { $X->set($P, 11, $lr, rlSerial($lb), $inp + ['nf' => 'dd mmm yyyy']); $X->set($P, 12, $lr, 'Libur kantor (dari aplikasi)', ['border' => true]); $lr++; }
    $X->set($P, 11, $lr + 1, 'Tanggal libur sudah ditandai oranye di sheet utama saat file dibuat. Ubah libur di aplikasi (api.php LIBUR), lalu unduh ulang.', ['i' => true, 'color' => '7F7F7F']);
    $tarif = fn(string $colU, string $colM, int $r) => "IFERROR(INDEX(Pengaturan!\$$colU\$12:\$$colU\$$tLast,MATCH(\$B$r,Pengaturan!\$B\$12:\$B\$$tLast,0))+INDEX(Pengaturan!\$$colM\$12:\$$colM\$$tLast,MATCH(\$B$r,Pengaturan!\$B\$12:\$B\$$tLast,0)),0)";

    /* ---------- Absen & Lembur ---------- */
    $X->width($A, 1, 4); $X->width($A, 2, 12); $X->width($A, 3, 10);
    for ($c = $c0; $c <= $cL; $c++) $X->width($A, $c, 6.6);
    $X->width($A, $cL + 1, 1.5);
    foreach ($colSum as $k => $c) $X->width($A, $c, in_array($k, ['sx', 'mx', 'wx'], true) ? 5 : (in_array($k, ['belum', 'telat', 'anom'], true) ? 8 : 12));
    $X->set($A, 1, 1, 'REKAP ABSENSI & LEMBUR ' . mb_strtoupper($d['judul']) . ' — dari aplikasi Absensi SK', ['b' => true, 'sz' => 13, 'color' => $NAVY]);
    $X->set($A, 1, 2, ['f' => '"Periode: "&TEXT(Pengaturan!$C$2,"dd mmm yyyy")&" s/d "&TEXT(Pengaturan!$C$3,"dd mmm yyyy")&"   ·   dibuat ' . date('d/m/Y H:i', strtotime($d['dibuat'])) . ' dari data aplikasi' . ($d['hari'][0] < $d['mulai'] ? ' · kolom ' . date('d/m', strtotime($d['hari'][0])) . '–' . date('d/m', strtotime($d['mulai'] . ' -1 day')) . ' khusus lembur belum dibayar (Jefry)' : '') . '"',
        'v' => 'Periode: ' . date('d M Y', strtotime($d['mulai'])) . ' s/d ' . date('d M Y', strtotime($d['akhir'])) . '   ·   dibuat ' . date('d/m/Y H:i', strtotime($d['dibuat'])) . ' dari data aplikasi'], ['i' => true]);
    // Legenda baris 3
    $leg = [[$ORANYE, 'Weekend / tgl merah'], [$BIRU, 'Potensi lembur, belum dicek'], [$KUNING, 'Lembur (S/M/W)'], [$HIJAU, 'Cuti / izin / sakit'], [$MERAH, 'Absen tidak lengkap']];
    $lc = $c0;
    foreach ($leg as [$fill, $txt]) { $X->set($A, $lc, 3, '', ['fill' => $fill, 'border' => true]); $X->set($A, $lc + 1, 3, $txt, ['sz' => 9]); $lc += 6; }
    $X->set($A, $lc, 3, '08:15', ['color' => 'C00000', 'b' => true, 'ha' => 'center', 'border' => true]); $X->set($A, $lc + 1, 3, 'Telat', ['sz' => 9]);

    $X->set($A, 1, 4, 'No', $hd); $X->set($A, 2, 4, 'Nama', $hd); $X->set($A, 3, 4, '', $hd);
    $X->merge($A, 1, 4, 1, 5); $X->merge($A, 2, 4, 2, 5); $X->merge($A, 3, 4, 3, 5);
    // Baris 6 (tersembunyi): B6 = tgl file dibuat, C6 = jam masuk (dipakai format bersyarat), D6.. = 1 jika hari libur
    $X->set($A, 2, 6, rlSerial(substr($d['dibuat'], 0, 10)), ['nf' => 'dd/mm/yyyy']);
    $X->set($A, 3, 6, ['f' => 'Pengaturan!$C$8', 'v' => $jm], ['nf' => 'hh:mm']);
    $X->hideRow($A, 6);
    foreach ($h as $i => $t) {
        $c = $c0 + $i; $lib = $isLibur($t);
        $st = $hd + ($lib ? ['fill' => $ORANYE] : []);
        $X->set($A, $c, 4, ['f' => "IF(Pengaturan!\$C\$2+$i<=Pengaturan!\$C\$3,Pengaturan!\$C\$2+$i,\"\")", 'v' => rlSerial($t)], $st + ['nf' => 'd/m']);
        $X->set($A, $c, 5, RL_HARI[(int)date('w', strtotime($t))], $st);
        $X->set($A, $c, 6, $lib ? 1 : 0);
    }
    $sh = ['b' => true, 'fill' => $NAVY, 'color' => 'FFFFFF', 'ha' => 'center', 'wrap' => true, 'border' => true];
    $grp = [['sx', "SORE\nRp sesuai tarif"], ['mx', "MALAM\n≥ 20:00"], ['wx', "WEEKEND /\nTGL MERAH"]];
    foreach ($grp as [$k, $t]) {
        $X->set($A, $colSum[$k], 4, $t, $sh); $X->set($A, $colSum[$k] + 1, 4, '', $sh); $X->merge($A, $colSum[$k], 4, $colSum[$k] + 1, 4);
        $X->set($A, $colSum[$k], 5, 'X', $sh); $X->set($A, $colSum[$k] + 1, 5, 'Total', $sh);
    }
    foreach (['sus' => "SUSULAN\n(Rp)", 'tot' => "TOTAL\nHITUNGAN", 'belum' => "BELUM\nDICEK", 'telat' => "TELAT\n(x)", 'anom' => "ABSEN TDK\nLENGKAP (x)"] as $k => $t) {
        $X->set($A, $colSum[$k], 4, $t, $sh); $X->set($A, $colSum[$k], 5, '', $sh); $X->merge($A, $colSum[$k], 4, $colSum[$k], 5);
    }
    $X->height($A, 4, 30);

    $r = 7; $no = 1; $lbRanges = []; $totRefs = []; $perlu = []; $dibuatSerial = rlSerial(substr($d['dibuat'], 0, 10));
    $Ld = MiniXlsx::col($c0); $Le = MiniXlsx::col($cL);
    foreach ($d['emp'] as $e) {
        [$rK, $rM, $rP, $rL, $rF] = [$r, $r + 1, $r + 2, $r + 3, $r + 4];
        $X->set($A, 1, $rK, $no, ['ha' => 'center', 'va' => 'center', 'border' => true]); $X->merge($A, 1, $rK, 1, $rF);
        $X->set($A, 2, $rK, $e['nama'], ['b' => true, 'va' => 'center', 'border' => true, 'wrap' => true]); $X->merge($A, 2, $rK, 2, $rF);
        foreach ([$rK => 'Keterangan', $rM => 'Masuk', $rP => 'Pulang', $rL => 'Lembur ✓'] as $rr => $t) $X->set($A, 3, $rr, $t, ['border' => true, 'sz' => 9, 'b' => $rr === $rL]);
        $X->hideRow($A, $rF);
        $cnt = ['S' => 0, 'M' => 0, 'W' => 0]; $belum = 0; $telat = 0; $anom = 0; $potList = []; $tungguList = []; $anomList = [];
        foreach ($h as $i => $t) {
            $c = $c0 + $i; $lib = $isLibur($t);
            $x = $e['hari'][$t] ?? ['m' => '', 'k' => '', 'lb' => '', 'pot' => 0, 'ket' => [], 'alasan' => ''];
            $base = ['border' => true, 'ha' => 'center', 'nf' => 'hh:mm'];
            $fill = !empty($x['cuti']) ? ['fill' => $HIJAU] : ($lib ? ['fill' => $ORANYE] : []);
            $X->set($A, $c, $rK, implode(' ', $x['ket']), ['border' => true, 'ha' => 'center', 'sz' => 7, 'wrap' => true] + $fill);
            $m = rlTime($x['m']); $k = rlTime($x['k']);
            $X->set($A, $c, $rM, $m ?? '', $base + $fill);
            $X->set($A, $c, $rP, $k ?? '', $base + $fill);
            $X->set($A, $c, $rL, $x['lb'], ['border' => true, 'ha' => 'center', 'b' => true] + ($lib ? ['fill' => $ORANYE] : []));
            $X->set($A, $c, $rF, $x['pot']);
            if (isset($cnt[$x['lb']])) $cnt[$x['lb']]++;
            $tgl = date('j/n', strtotime($t));
            if ($x['pot'] && $x['lb'] === '') {
                $belum++;
                if (in_array('ACC?', $x['ket'], true)) $tungguList[] = $tgl . ($x['alasan'] !== '' ? ' (' . mb_substr($x['alasan'], 0, 40) . ')' : '');
                else $potList[] = $tgl . ($lib ? ' (libur' . ($x['m'] ? ' ' . $x['m'] . '–' . ($x['k'] ?: '?') : '') . ')' : ' pulang ' . $x['k']);
            }
            if (!$lib && $m !== null && $m > $jm + 1e-9) $telat++;
            if (rlSerial($t) < $dibuatSerial && (($m === null) !== ($k === null))) { $anom++; $anomList[] = $tgl . ($m === null ? ' tdk ada jam masuk' : ' tdk ada jam pulang'); }
        }
        // Rumus ringkasan per orang
        $rngL = "$Ld$rL:$Le$rL"; $rngF = "$Ld$rF:$Le$rF"; $rngM = "$Ld$rM:$Le$rM"; $rngP = "$Ld$rP:$Le$rP";
        $sumSt = ['border' => true, 'ha' => 'center', 'va' => 'center'];
        $rpSt = ['border' => true, 'nf' => '#,##0', 'va' => 'center'];
        $trS = array_sum($e['tarif']['Sore']); $trM = array_sum($e['tarif']['Malam']); $trW = array_sum($e['tarif']['Weekend']);
        $X->set($A, $colSum['sx'], $rK, ['f' => "COUNTIF($rngL,\"S\")", 'v' => $cnt['S']], $sumSt);
        $X->set($A, $colSum['srp'], $rK, ['f' => $ref($colSum['sx'], $rK) . '*' . $tarif('C', 'D', $rK), 'v' => $cnt['S'] * $trS], $rpSt);
        $X->set($A, $colSum['mx'], $rK, ['f' => "COUNTIF($rngL,\"M\")", 'v' => $cnt['M']], $sumSt);
        $X->set($A, $colSum['mrp'], $rK, ['f' => $ref($colSum['mx'], $rK) . '*' . $tarif('E', 'F', $rK), 'v' => $cnt['M'] * $trM], $rpSt);
        $X->set($A, $colSum['wx'], $rK, ['f' => "COUNTIF($rngL,\"W\")", 'v' => $cnt['W']], $sumSt);
        $X->set($A, $colSum['wrp'], $rK, ['f' => $ref($colSum['wx'], $rK) . '*' . $tarif('G', 'H', $rK), 'v' => $cnt['W'] * $trW], $rpSt);
        $X->set($A, $colSum['sus'], $rK, $e['susulan'] ?: 0, $rpSt);
        $tot = $cnt['S'] * $trS + $cnt['M'] * $trM + $cnt['W'] * $trW + $e['susulan'];
        $X->set($A, $colSum['tot'], $rK, ['f' => $ref($colSum['srp'], $rK) . '+' . $ref($colSum['mrp'], $rK) . '+' . $ref($colSum['wrp'], $rK) . '+' . $ref($colSum['sus'], $rK), 'v' => $tot], $rpSt + ['b' => true, 'fill' => $KUNING]);
        $X->set($A, $colSum['belum'], $rK, ['f' => "SUMPRODUCT(($rngF=1)*($rngL=\"\"))", 'v' => $belum], $sumSt + ['b' => true]);
        $X->set($A, $colSum['telat'], $rK, ['f' => "SUMPRODUCT(ISNUMBER($rngM)*($rngM>\$C\$6+0.0000001)*($Ld\$6:$Le\$6=0))", 'v' => $telat], $sumSt);
        $X->set($A, $colSum['anom'], $rK, ['f' => "SUMPRODUCT(($Ld\$4:$Le\$4<\$B\$6)*(ISNUMBER($rngM)<>ISNUMBER($rngP)))", 'v' => $anom], $sumSt);
        foreach ($colSum as $c) { for ($rr = $rM; $rr <= $rF; $rr++) $X->set($A, $c, $rr, '', ['border' => true]); $X->merge($A, $c, $rK, $c, $rF); }
        // Format bersyarat
        $X->cf($A, "$rngM $rngP", "AND(ISNUMBER($Ld\$4),$Ld\$4<\$B\$6,ISNUMBER($Ld\$$rM)<>ISNUMBER($Ld\$$rP))", ['fill' => $MERAH]);
        $X->cf($A, $rngM, "AND($Ld\$6=0,ISNUMBER($Ld$rM),$Ld$rM>\$C\$6+0.0000001)", ['color' => 'C00000', 'b' => true]);
        $X->cf($A, $rngL, "OR($Ld$rL=\"S\",$Ld$rL=\"M\",$Ld$rL=\"W\")", ['fill' => $KUNING]);
        $X->cf($A, $rngL, "AND($Ld$rF=1,$Ld$rL=\"\")", ['fill' => $BIRUTUA]);
        $X->cf($A, $rngP, "AND($Ld$rF=1,$Ld$rL=\"\")", ['fill' => $BIRU]);
        $lbRanges[] = $rngL;
        $totRefs[] = $rK;
        $perlu[] = ['nama' => $e['nama'], 'r' => $rK, 'belum' => $belum, 'pot' => $potList, 'tunggu' => $tungguList, 'anom' => $anom, 'anomList' => $anomList, 'telat' => $telat,
            'sus' => $e['susulanList']];
        $r += 5; $no++;
    }
    $X->listValidation($A, implode(' ', $lbRanges), ['S', 'M', 'W', 'X'], "S = Sore, M = Malam, W = Weekend\nX = sudah dicek, tidak lembur\nKosong = belum dicek", 'Pilih S, M, W, X, atau kosongkan.');
    // Total keseluruhan
    $rt = $r + 1;
    $X->set($A, $colSum['sx'], $rt, 'TOTAL KESELURUHAN LEMBUR YANG HARUS DIBAYAR', ['b' => true, 'ha' => 'right', 'wrap' => true]);
    $X->merge($A, $colSum['sx'], $rt, $colSum['sus'], $rt);
    $X->height($A, $rt, 30);
    $ring = rekapLemburRingkas($d);
    foreach (['tot' => $ring['total'], 'belum' => $ring['belum'], 'telat' => array_sum(array_column($perlu, 'telat')), 'anom' => array_sum(array_column($perlu, 'anom'))] as $k => $v) {
        $cl = MiniXlsx::col($colSum[$k]);
        $f = implode('+', array_map(fn($rr) => $cl . $rr, $totRefs)) ?: '0';
        $X->set($A, $colSum[$k], $rt, ['f' => $f, 'v' => $v], ['b' => true, 'border' => true, 'ha' => 'center', 'va' => 'center'] + ($k === 'tot' ? ['nf' => '#,##0', 'fill' => $KUNING, 'sz' => 11] : []));
    }
    $X->set($A, $c0, $rt, 'BELUM DICEK = hari biru (pulang ≥ batas / masuk hari libur / pengajuan menunggu ACC) yang belum diisi S/M/W/X — harus 0 sebelum final. Kode keterangan: CUTI/IZIN/SAKIT, ACC? = menunggu Pak Richard, ACC BLM ABSEN = disetujui di muka (harinya belum lewat), ACC TNP ABSEN = disetujui Direktur tanpa absen (tetap dihitung), LAP/WFH/LUAR/OPS = lokasi kerja.', ['sz' => 8, 'i' => true, 'wrap' => true]);
    $X->merge($A, $c0, $rt, $cL, $rt + 1);
    $X->freeze($A, 4, 6);

    /* ---------- Perlu Dicek ---------- */
    $X->width($Q, 1, 5); $X->width($Q, 2, 14); $X->width($Q, 3, 9); $X->width($Q, 4, 60); $X->width($Q, 5, 45); $X->width($Q, 6, 10); $X->width($Q, 7, 45);
    $X->set($Q, 1, 1, 'DAFTAR YANG PERLU DICEK SEBELUM FINAL', ['b' => true, 'sz' => 13, 'color' => 'C00000']);
    $X->set($Q, 1, 2, 'Periode ' . date('d M Y', strtotime($d['mulai'])) . ' s/d ' . date('d M Y', strtotime($d['akhir'])) . ' · daftar tanggal sesuai data saat file dibuat; angka kolom C & F ikut berubah saat sheet utama dikoreksi.', ['i' => true]);
    foreach (['No', 'Nama', "Belum\ndicek (x)", 'Potensi lembur belum diajukan — tanyakan: lembur atau tidak?', 'Menunggu persetujuan Pak Richard', "Absen tdk\nlengkap (x)", 'Tanggal absen tidak lengkap — tanyakan jam yang benar'] as $i => $t) $X->set($Q, 1 + $i, 4, $t, $hd);
    $X->height($Q, 4, 30);
    $qr = 5;
    foreach ($perlu as $i => $p) {
        $X->set($Q, 1, $qr, $i + 1, ['border' => true, 'ha' => 'center', 'va' => 'top']);
        $X->set($Q, 2, $qr, $p['nama'], ['border' => true, 'b' => true, 'va' => 'top']);
        $X->set($Q, 3, $qr, ['f' => $AQ . MiniXlsx::col($colSum['belum']) . $p['r'], 'v' => $p['belum']], ['border' => true, 'ha' => 'center', 'va' => 'top', 'b' => true]);
        $X->set($Q, 4, $qr, implode(',  ', $p['pot']), ['border' => true, 'wrap' => true, 'va' => 'top']);
        $X->set($Q, 5, $qr, implode(',  ', $p['tunggu']), ['border' => true, 'wrap' => true, 'va' => 'top']);
        $X->set($Q, 6, $qr, ['f' => $AQ . MiniXlsx::col($colSum['anom']) . $p['r'], 'v' => $p['anom']], ['border' => true, 'ha' => 'center', 'va' => 'top']);
        $X->set($Q, 7, $qr, implode(',  ', $p['anomList']), ['border' => true, 'wrap' => true, 'va' => 'top']);
        $qr++;
    }
    $X->set($Q, 2, $qr, 'TOTAL', ['b' => true]);
    $X->set($Q, 3, $qr, ['f' => 'SUM(C5:C' . ($qr - 1) . ')', 'v' => $ring['belum']], ['b' => true, 'ha' => 'center']);
    $X->set($Q, 6, $qr, ['f' => 'SUM(F5:F' . ($qr - 1) . ')', 'v' => array_sum(array_column($perlu, 'anom'))], ['b' => true, 'ha' => 'center']);
    $sus = array_filter($perlu, fn($p) => $p['sus']);
    if ($sus) {
        $X->set($Q, 1, $qr + 2, 'Lembur susulan (tanggal sebelum periode, diajukan terlambat, sudah disetujui — sudah dihitung di kolom SUSULAN):', ['b' => true]);
        $sr = $qr + 3;
        foreach ($sus as $p) { $X->set($Q, 2, $sr, $p['nama']); $X->set($Q, 4, $sr, implode(', ', $p['sus'])); $sr++; }
    }
    $X->freeze($Q, 1, 5);

    /* ---------- Cara Pakai ---------- */
    $X->width($C, 1, 2); $X->width($C, 2, 140);
    $lines = [
        ['CARA PAKAI — REKAP ABSEN & LEMBUR (dari aplikasi)', ['b' => true, 'sz' => 13, 'color' => $NAVY]],
        ['', []],
        ['1. File ini dibuat otomatis dari aplikasi Absensi SK (jam masuk/pulang dari absen aplikasi, lembur dari persetujuan Pak Richard). Tidak perlu tempel data mesin.', []],
        ['2. Baris Lembur ✓ sudah terisi dari aplikasi: S = Sore, M = Malam, W = Weekend/tgl merah (lembur disetujui), X = ditolak / tidak mengajukan.', []],
        ['3. BIRU = potensi lembur yang belum diputuskan: pulang ≥ batas di Pengaturan, masuk di hari libur, atau pengajuan masih menunggu Pak Richard (kode ACC?).', []],
        ['    Tanyakan ke karyawan, lalu pilih S / M / W (lembur) atau X (tidak lembur) di baris Lembur ✓ — warna biru hilang, total ikut berubah.', []],
        ['4. MERAH = absen tidak lengkap (ada jam masuk tanpa jam pulang, atau sebaliknya). Ketik jam yang benar langsung di sel Masuk/Pulang (format 17:45).', []],
        ['    Angka jam masuk merah tebal = telat (lewat jam masuk di Pengaturan, hari kerja saja). HIJAU = cuti/izin/sakit yang disetujui. ORANYE = weekend/tgl merah.', []],
        ['5. Tarif per karyawan ada di sheet Pengaturan (diambil dari Notion Karyawan: kolom Lembur Sore/Malam/Weekend Transport + Uang Makan). Bisa dikoreksi langsung di sini.', []],
        ['6. Kolom SUSULAN = lembur tanggal periode sebelumnya yang baru diajukan & disetujui di periode ini (nominal dari Notion).', []],
        ['7. Kolom BELUM DICEK harus 0 sebelum rekap dikirim ke Pak Richard / dibayar. Sheet Perlu Dicek merangkum tanggal yang harus ditanyakan.', []],
        ['8. Koreksi di file ini TIDAK otomatis kembali ke aplikasi. Jika ada perubahan lembur, sebaiknya juga diubah di aplikasi/Notion agar data tetap sama.', []],
        ['9. File yang sudah dikoreksi bisa diunggah ulang ke halaman Payroll Lembur di Notion (kolom File Rekap), lalu ubah Status menjadi Final.', []],
    ];
    foreach ($lines as $i => [$t, $st]) $X->set($C, 2, $i + 1, $t, $st + ['wrap' => true]);

    return $X->build();
}
