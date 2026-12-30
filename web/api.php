<?php
/**
 * API Absensi SK — dipasang di cPanel: public_html/absensi-sk/api.php
 * Menghubungkan aplikasi absensi langsung ke Notion HRIS (tanpa Make).
 *
 * Aksi (POST form): karyawan | login | riwayat | absen | izin | rekap | rekap_bulan | lembur_* (ajukan, batal, saya, list, putus, ringkasan)
 *   | cuti_* (saya, list, putus) | gaji | ganti_pin | profil | ubah_* (ajukan, list, putus) | info_* (list, tambah, hapus)
 * Kunci Notion disimpan di config.php (tidak bisa dibuka dari luar, lihat .htaccess).
 */

declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');

$CFG = require __DIR__ . '/config.php';
require __DIR__ . '/rekap_lembur.php';
require __DIR__ . '/hut.php';
require __DIR__ . '/hariraya.php';

/* ---------- Unduh file (lampiran pengumuman, rekap Excel): GET api.php?f=<id>&s=<tanda tangan> ---------- */
function fileSig(string $id): string { global $CFG; return substr(hash_hmac('sha256', $id, (string)$CFG['notion_token'] . '|sk-file'), 0, 24); }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['f'])) {
    $id = (string)$_GET['f'];
    $meta = preg_match('/^[a-z0-9_-]{6,60}$/', $id) && hash_equals(fileSig($id), (string)($_GET['s'] ?? '')) ? json_decode((string)@file_get_contents(__DIR__ . "/data/files/$id.json"), true) : null;
    $path = __DIR__ . "/data/files/$id.bin";
    if (!is_array($meta) || !is_file($path) || (!empty($meta['exp']) && $meta['exp'] < time())) {
        http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'File tidak ditemukan atau tautan sudah kedaluwarsa.'; exit;
    }
    $inline = preg_match('#^(application/pdf|image/)#', $meta['mime'] ?? '');
    header('Content-Type: ' . ($meta['mime'] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    $fn = preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string)($meta['name'] ?? 'file'));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $fn . '"; filename*=UTF-8\'\'' . rawurlencode((string)($meta['name'] ?? 'file')));
    readfile($path); exit;
}
/** Simpan file ke data/files; kembalikan id. $ttl detik (0 = permanen). */
function simpanFile(string $bin, string $name, string $mime, int $ttl = 0, string $prefix = 'f'): string {
    $dir = __DIR__ . '/data/files';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    foreach (glob("$dir/*.json") ?: [] as $j) { $m = json_decode((string)@file_get_contents($j), true); if (!empty($m['exp']) && $m['exp'] < time()) { @unlink($j); @unlink(substr($j, 0, -5) . '.bin'); } }
    $id = $prefix . '_' . bin2hex(random_bytes(8));
    if (@file_put_contents("$dir/$id.bin", $bin) === false) throw new RuntimeException('Gagal menyimpan file di server.');
    file_put_contents("$dir/$id.json", json_encode(['name' => $name, 'mime' => $mime, 'size' => strlen($bin), 'exp' => $ttl ? time() + $ttl : 0, 'at' => date('Y-m-d H:i')]));
    return $id;
}
function hapusFile(string $id): void { if (preg_match('/^[a-z0-9_-]{6,60}$/', $id)) { @unlink(__DIR__ . "/data/files/$id.bin"); @unlink(__DIR__ . "/data/files/$id.json"); } }
function fileUrl(string $id): string { return 'api.php?f=' . $id . '&s=' . fileSig($id); }

// Hanya web absensi sendiri dan APK (salinan bawaan APK = origin "null") yang boleh memanggil API dari browser.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ['https://suryakamangta.co.id', 'https://www.suryakamangta.co.id', 'null'], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

const NOTION_VERSION = '2025-09-03';
const DS_KARYAWAN = 'ff1a2b01-5d22-8337-a0d9-87310d3db010';
const DS_ABSENSI  = '17ea2b01-5d22-823c-9fe5-0795550e1237';
const DS_CUTI     = '5b1a2b01-5d22-82ff-838c-872b34bdae2e';
const DS_PAYROLL  = '745a2b01-5d22-8378-b8cd-0750adb4c012';
/** Susunan slip gaji mengikuti kolom teks "Rp ..." di database Payroll HRIS. */
const SLIP_LAYOUT = [
    'pendapatan' => ['Upah Pokok', 'Tunjangan Tetap', 'Tunjangan Transport', 'Lembur & Pendapatan Lain'],
    'jml_pendapatan' => ['JUMLAH PENDAPATAN'],
    'potongan' => ['BPJS JHT 2%', 'BPJS Jaminan Pensiun 1%', 'BPJS Kesehatan 1%', 'Pajak PPh 21', 'Potongan Ketidakhadiran', 'Potongan Lain-lain'],
    'jml_potongan' => ['JUMLAH POTONGAN'],
    'total' => ['GAJI BERSIH DITERIMA'],
    'info' => ['Hari Kerja Periode', 'Hari Hadir', 'Hari Alpha', 'Total Jam Lembur', 'Status PTKP', 'Tanggal Pembayaran', 'Nomor Slip'],
];
const JENIS_CUTI = ['Izin', 'Sakit (Surat Dokter)', 'Cuti Tahunan', 'Cuti Sakit', 'Cuti Menikah', 'Cuti Melahirkan', 'Cuti Istri Melahirkan', 'Cuti Duka', 'Cuti Tanpa Gaji'];
const CUTI_PEREMPUAN = ['Cuti Melahirkan'];
const CUTI_LAKI = ['Cuti Istri Melahirkan'];
const LOKASI_KERJA = ['Head Office', 'Operation Office', 'WFH', 'Lapangan', 'Di Luar Kantor'];
/** Tanggal merah / cuti bersama (dihitung lembur Weekend). Tambahkan di sini bila perlu. */
const LIBUR = [
    // SKB 3 Menteri 2026 (libur nasional + cuti bersama). 15 Mei dihitung hari kerja (½ hari).
    '2026-01-01', '2026-01-16', '2026-02-16', '2026-02-17', '2026-03-18', '2026-03-19', '2026-03-20', '2026-03-23', '2026-03-24',
    '2026-04-03', '2026-05-01', '2026-05-14', '2026-05-27', '2026-05-28', '2026-06-01', '2026-06-16', '2026-08-17', '2026-08-25',
    '2026-12-24', '2026-12-25',
    // SKB 3 Menteri 2027 (libur nasional + cuti bersama), yang jatuh Sabtu/Minggu tidak perlu ditulis.
    '2027-01-01', '2027-01-05', '2027-02-05', '2027-03-08', '2027-03-09', '2027-03-10', '2027-03-11', '2027-03-12', '2027-03-15',
    '2027-03-25', '2027-03-26', '2027-05-06', '2027-05-17', '2027-05-18', '2027-05-19', '2027-05-20', '2027-06-01', '2027-08-17',
    '2027-12-24',
];
const TIPE_LEMBUR = ['Sore', 'Malam', 'Weekend', 'Lembur'];
const BLN_ID = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 200): void { out(['ok' => false, 'msg' => $msg], $code); }
function p(string $k, string $def = ''): string { return trim((string)($_POST[$k] ?? $def)); }
function clean(string $s, int $max = 200): string {
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $s)), 0, $max);
}
function nid(string $id): string { return strtolower(str_replace('-', '', $id)); }

/* ---------------- Notion ---------------- */
function notion(string $method, string $path, ?array $body = null): array {
    global $CFG;
    $base = $CFG['notion_base'] ?? 'https://api.notion.com';
    $headers = [
        'Authorization: Bearer ' . $CFG['notion_token'],
        'Notion-Version: ' . NOTION_VERSION,
        'Content-Type: application/json',
    ];
    // Aman diulang bila gagal di tengah jalan: baca halaman & query. Tulis hanya diulang untuk 429 (belum diproses Notion).
    $idempotent = $method === 'GET' || str_ends_with($path, '/query');
    $maxTry = 4;
    for ($try = 1; ; $try++) {
        $ch = curl_init($base . $path);
        $retryAfter = 0;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$retryAfter) {
                if (stripos($h, 'Retry-After:') === 0) $retryAfter = (float)trim(substr($h, 12));
                return strlen($h);
            },
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        $busy = $code === 429 || ($idempotent && ($res === false || in_array($code, [500, 502, 503, 504], true)));
        if ($busy && $try < $maxTry) {
            // Tunggu sesuai Retry-After (maks 4 dtk), atau 0,5 / 1 / 2 dtk + acak kecil.
            $wait = $retryAfter > 0 ? min($retryAfter, 4.0) : 0.5 * (2 ** ($try - 1));
            usleep((int)(($wait + mt_rand(0, 300) / 1000) * 1e6));
            continue;
        }
        break;
    }
    if ($res === false) throw new RuntimeException('Tidak bisa terhubung ke Notion: ' . $err);
    $j = json_decode($res, true) ?: [];
    if ($code === 429) throw new NotionBusy('Server sedang sibuk karena banyak yang absen bersamaan. Tunggu beberapa detik, lalu coba lagi.');
    if ($code >= 400) {
        if ($code === 404) throw new NotFound($j['message'] ?? 'not found');
        throw new RuntimeException('Notion ' . $code . ': ' . ($j['message'] ?? $res));
    }
    // Data karyawan berubah lewat aplikasi -> buang cache-nya.
    if ($method === 'PATCH' && preg_match('#^/v1/pages/([0-9a-fA-F-]{32,36})$#', $path, $m)) cacheDropPage($m[1]);
    if (isset($j['results']) && is_array($j['results'])) foreach ($j['results'] as &$pg) normLembur($pg);
    elseif (($j['object'] ?? '') === 'page') normLembur($j);
    unset($pg);
    return $j;
}
/**
 * Persetujuan lembur langsung di Notion (centang "Disetujui Direktur", mis. proses mundur) dibaca sama dengan ACC dari aplikasi:
 * Status Lembur -> Disetujui, Tipe dari formula "Jenis Lembur", Nominal dari formula "Nominal Lembur Disetujui".
 * Hanya mengubah data yang dibaca aplikasi, tidak menulis ke Notion.
 */
function normLembur(array &$pg): void {
    if (!isset($pg['properties']['Disetujui Direktur']) || !chk($pg, 'Disetujui Direktur')) return;
    $st = sel($pg, 'Status Lembur');
    if ($st !== '' && $st !== 'Diajukan') return;
    $P = &$pg['properties'];
    $P['Status Lembur'] = ['type' => 'select', 'select' => ['name' => 'Disetujui']];
    if (sel($pg, 'Tipe Lembur') === '') {
        $jl = trim((string)($P['Jenis Lembur']['formula']['string'] ?? ''));
        if ($jl !== '') $P['Tipe Lembur'] = ['type' => 'select', 'select' => ['name' => $jl]];
    }
    if (($P['Nominal Lembur']['number'] ?? null) === null) {
        $nd = $P['Nominal Lembur Disetujui']['formula']['number'] ?? null;
        if (!$nd) {
            // Formula Notion bernilai 0 (mis. karyawan Lembur Flat / tarif Malam kosong): hitung dari tarif karyawan.
            $own = $P['Karyawan']['relation'][0]['id'] ?? '';
            if ($own !== '') try {
                $tr = tarifLembur($own, $P['Tanggal']['date']['start'] ?? date('Y-m-d'), txt($pg, 'Jam Keluar'), sel($pg, 'Tipe Lembur') ?: 'auto');
                if ($tr['t'] !== null) { $nd = $tr['t'] + $tr['m']; $P['Tipe Lembur'] = ['type' => 'select', 'select' => ['name' => $tr['tipe']]]; }
            } catch (Throwable $e) { /* biarkan kosong */ }
        }
        if ($nd !== null) $P['Nominal Lembur'] = ['type' => 'number', 'number' => $nd];
    }
    if (($P['Transport Lembur']['number'] ?? null) === null && ($own = $P['Karyawan']['relation'][0]['id'] ?? '') !== '') {
        // Rincian transport / uang makan dari tarif karyawan (untuk ringkasan aplikasi).
        try {
            $tr = tarifLembur($own, $P['Tanggal']['date']['start'] ?? date('Y-m-d'), txt($pg, 'Jam Keluar'), sel($pg, 'Tipe Lembur') ?: 'auto');
            if ($tr['t'] !== null && abs(($tr['t'] + $tr['m']) - (float)($P['Nominal Lembur']['number'] ?? 0)) < 1) {
                $P['Transport Lembur'] = ['type' => 'number', 'number' => $tr['t']];
                $P['Makan Lembur'] = ['type' => 'number', 'number' => $tr['m']];
            }
        } catch (Throwable $e) {}
    }
    if (txt($pg, 'Approval Lembur') === '') $P['Approval Lembur'] = ['type' => 'rich_text', 'rich_text' => [['plain_text' => 'Disetujui Direktur (di Notion)']]];
}

/* ---------------- Cache singkat (mengurangi panggilan ke Notion) ---------------- */
const CACHE_KARYAWAN_DTK = 300; // daftar nama di layar login
const CACHE_AKUN_DTK = 60;      // data akun untuk cek PIN tiap aksi
function cacheFile(string $key): string {
    $dir = __DIR__ . '/data/cache';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir . '/' . preg_replace('/[^a-z0-9_]/', '', strtolower($key)) . '.json';
}
function cacheGet(string $key, int $ttl) {
    $f = cacheFile($key);
    if (!is_file($f) || time() - (int)@filemtime($f) > $ttl) return null;
    $d = json_decode((string)@file_get_contents($f), true);
    return is_array($d) ? $d : null;
}
function cachePut(string $key, array $data): void {
    $f = cacheFile($key);
    $tmp = $f . '.tmp' . getmypid();
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false) @rename($tmp, $f);
}
function cacheDropPage(string $id): void {
    $f = cacheFile('pg_' . nid($id));
    if (is_file($f)) { @unlink($f); @unlink(cacheFile('karyawan')); }
}
class NotFound extends RuntimeException {}
class NotionBusy extends RuntimeException {}

function query(string $ds, array $body): array {
    $all = [];
    $cursor = null;
    do {
        if ($cursor) $body['start_cursor'] = $cursor;
        $r = notion('POST', "/v1/data_sources/$ds/query", $body);
        $all = array_merge($all, $r['results'] ?? []);
        $cursor = ($r['has_more'] ?? false) ? ($r['next_cursor'] ?? null) : null;
    } while ($cursor && count($all) < 500);
    return $all;
}

function txt(array $page, string $prop): string {
    $p = $page['properties'][$prop] ?? null;
    if (!$p) return '';
    $arr = $p['title'] ?? $p['rich_text'] ?? [];
    return trim(implode('', array_map(fn($t) => $t['plain_text'] ?? '', $arr)));
}
function rt(string $s): array { return ['rich_text' => [['text' => ['content' => mb_substr($s, 0, 1900)]]]]; }
function num(array $page, string $prop) {
    $p = $page['properties'][$prop] ?? null;
    if (!$p) return null;
    if (($p['type'] ?? '') === 'formula') return $p['formula']['number'] ?? null;
    return $p['number'] ?? null;
}
function sel(array $page, string $prop): string { return $page['properties'][$prop]['select']['name'] ?? ''; }
function chk(array $page, string $prop): bool { return (bool)($page['properties'][$prop]['checkbox'] ?? false); }

/* ---------------- Keamanan PIN (kunci 15 menit setelah 5x salah) ---------------- */
function lockFile(string $id): string {
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir . '/pin_' . preg_replace('/[^a-f0-9]/', '', nid($id)) . '.json';
}
function pinLocked(string $id): bool {
    $f = lockFile($id);
    if (!is_file($f)) return false;
    $d = json_decode((string)@file_get_contents($f), true) ?: [];
    return ($d['until'] ?? 0) > time();
}
function pinFail(string $id): void {
    $f = lockFile($id);
    $d = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
    $n = ($d['n'] ?? 0) + 1;
    $d = ['n' => $n, 'until' => $n >= 5 ? time() + 900 : 0];
    if ($n >= 5) $d['n'] = 0;
    @file_put_contents($f, json_encode($d));
}
function pinOk(string $id): void { @unlink(lockFile($id)); }

/** Ambil karyawan + cek PIN. Mengembalikan halaman Notion karyawan. */
function auth(): array {
    $id = p('id'); $pin = p('pin');
    if (!preg_match('/^[0-9a-fA-F-]{32,36}$/', $id)) fail('Akun tidak ditemukan.');
    if (!preg_match('/^\d{4,6}$/', $pin)) fail('PIN salah atau akun tidak aktif.');
    if (pinLocked($id)) fail('Terlalu banyak PIN salah. Coba lagi 15 menit lagi.');
    // Pakai cache 60 dtk hanya bila PIN & status cocok; selain itu selalu ambil data terbaru dari Notion
    // (agar PIN baru dari HRD atau karyawan yang dinonaktifkan langsung berlaku).
    $k = cacheGet('pg_' . nid($id), CACHE_AKUN_DTK);
    if ($k && hash_equals(txt($k, 'PIN Absen'), $pin) && chk($k, 'Aktif')) { pinOk($id); return $k; }
    try { $k = notion('GET', "/v1/pages/$id"); }
    catch (NotFound $e) { fail('Akun tidak ditemukan.'); }
    $parent = nid($k['parent']['data_source_id'] ?? '');
    if ($parent !== nid(DS_KARYAWAN) || ($k['in_trash'] ?? $k['archived'] ?? false)) fail('Akun tidak ditemukan.');
    $real = txt($k, 'PIN Absen');
    if ($real === '' || !hash_equals($real, $pin) || !chk($k, 'Aktif')) {
        pinFail($id);
        fail('PIN salah atau akun tidak aktif.');
    }
    pinOk($id);
    cachePut('pg_' . nid($id), $k);
    return $k;
}

function todayRow(string $karyawanId): ?array { return dayRow($karyawanId, date('Y-m-d')); }

function rowOut(array $x, bool $withKaryawan = false): array {
    $o = [
        't'  => $x['properties']['Tanggal']['date']['start'] ?? '',
        's'  => sel($x, 'Status Kehadiran'),
        'm'  => txt($x, 'Jam Masuk'),
        'k'  => txt($x, 'Jam Keluar'),
        'l'  => txt($x, 'Keterangan Lokasi'),
        'tl' => (string)(num($x, 'Terlambat (menit)') ?? ''),
        'lb' => (string)(num($x, 'Jam Lembur') ?? ''),
        'pid' => $x['id'],
        'st' => sel($x, 'Status Lembur'),
        'tp' => sel($x, 'Tipe Lembur'),
        'nm' => (string)(num($x, 'Nominal Lembur') ?? ''),
        'lt' => (string)(num($x, 'Transport Lembur') ?? ''),
        'lm' => (string)(num($x, 'Makan Lembur') ?? ''),
        'kl' => txt($x, 'Keterangan Lembur'),
        'ap' => txt($x, 'Approval Lembur'),
        'bl' => substr(sel($x, 'Bulan Lembur'), 0, 7), // periode pembayaran lembur (YYYY-MM)
    ];
    if ($withKaryawan) $o['id'] = $x['properties']['Karyawan']['relation'][0]['id'] ?? '';
    return $o;
}

/* ---------------- Lembur ---------------- */
/** Tipe lembur otomatis (pola rekap Excel): libur -> Weekend; pulang >= 20:00 atau < 05:00 -> Malam; selain itu Sore.
 *  Karyawan "Lembur Flat" (mis. Norma, Franky): hari kerja selalu "Lembur". */
function tipeOtomatis(string $tgl, string $jamKeluar, bool $flat = false): string {
    $dow = (int)date('N', strtotime($tgl));
    if ($dow >= 6 || in_array($tgl, LIBUR, true)) return 'Weekend';
    if ($flat) return 'Lembur';
    if (preg_match('/^(\d{1,2}):(\d{2})/', $jamKeluar, $m)) {
        $min = (int)$m[1] * 60 + (int)$m[2];
        if ($min >= 20 * 60 || $min < 5 * 60) return 'Malam';
    }
    return 'Sore';
}
/** Tipe + penggantian transport & makan lembur dari tarif karyawan. t/m = null jika tarif belum diisi. */
function tarifLembur(string $karyawanId, string $tgl, string $jamKeluar, string $pilih = 'auto'): array {
    static $pc = [];
    $k = $pc[nid($karyawanId)] ??= notion('GET', "/v1/pages/$karyawanId");
    $flat = chk($k, 'Lembur Flat');
    $auto = !in_array($pilih, TIPE_LEMBUR, true);
    $tp = $auto ? tipeOtomatis($tgl, $jamKeluar, $flat) : $pilih;
    if ($flat && in_array($tp, ['Sore', 'Malam'], true)) $tp = 'Lembur';
    if (!$flat && $tp === 'Lembur') $tp = tipeOtomatis($tgl, $jamKeluar, false);
    $kol = $tp === 'Lembur' ? 'Sore' : $tp;
    $t = num($k, "Lembur $kol Transport");
    $m = num($k, "Lembur $kol Uang Makan");
    if ($t === null && $kol === 'Malam') { $t = num($k, 'Lembur Sore Transport'); $m = num($k, 'Lembur Sore Uang Makan'); } // tarif Malam kosong -> tarif Sore
    return ['tipe' => $tp, 'auto' => $auto, 't' => $t === null ? null : (float)$t, 'm' => $t === null ? null : (float)($m ?? 0)];
}
function propsTarif(array $tr): array {
    if ($tr['t'] === null) return ['Tipe Lembur' => ['select' => ['name' => $tr['tipe']]]];
    return [
        'Tipe Lembur' => ['select' => ['name' => $tr['tipe']]],
        'Transport Lembur' => ['number' => $tr['t']],
        'Makan Lembur' => ['number' => $tr['m']],
        'Nominal Lembur' => ['number' => $tr['t'] + $tr['m']],
    ];
}
/** Periode rekap lembur (tanggal tutup buku tiap bulan):
 *  - s/d Sep 2026: hari kerja terakhir bulan itu (pola rekap Excel lama);
 *  - Okt 2026: cut-off 29 Okt (30-31 Okt masuk periode November);
 *  - mulai Nov 2026: satu bulan penuh, tanggal 1 s/d akhir bulan. */
function tutupBuku(int $y, int $mo): string {
    $akhir = strtotime(sprintf('%04d-%02d-01', $y, $mo) . ' +1 month -1 day');
    if ($y * 100 + $mo === 202610) return '2026-10-29';
    if ($y * 100 + $mo > 202610) return date('Y-m-d', $akhir);
    while ((int)date('N', $akhir) >= 6) $akhir -= 86400;
    return date('Y-m-d', $akhir);
}
function bulanLembur(string $tgl): string {
    $y = (int)substr($tgl, 0, 4); $mo = (int)substr($tgl, 5, 2);
    if ($tgl > tutupBuku($y, $mo)) { $mo++; if ($mo > 12) { $mo = 1; $y++; } }
    return sprintf('%04d-%02d %s', $y, $mo, BLN_ID[$mo]);
}
/** Pengajuan lembur masuk periode tanggal lemburnya (periode yang sudah final tidak bisa diajukan lagi, lihat lemburTglMin). */
function bulanLemburAjuan(string $tgl, string $today): string {
    return bulanLembur($tgl);
}
/** Tanggal awal periode lembur 'YYYY-MM' (sehari setelah tutup buku bulan sebelumnya). */
function periodeMulai(string $ym): string {
    $y = (int)substr($ym, 0, 4); $mo = (int)substr($ym, 5, 2);
    $py = $mo === 1 ? $y - 1 : $y; $pm = $mo === 1 ? 12 : $mo - 1;
    return date('Y-m-d', strtotime(tutupBuku($py, $pm) . ' +1 day'));
}
/** Periode 'YYYY-MM' sudah difinalisasi HRD (halaman Payroll Lembur berstatus Final / Dibayar)? Cache 5 menit. */
function periodeFinal(string $ym): bool {
    $c = cacheGet('final_' . $ym, 300);
    if ($c !== null) return !empty($c['f']);
    $f = false;
    try {
        $mo = (int)substr($ym, 5, 2);
        $judul = 'Payroll Lembur ' . RL_BULAN[$mo] . ' ' . substr($ym, 0, 4);
        $r = notion('POST', '/v1/data_sources/' . payrollLemburDs() . '/query', ['filter' => ['property' => 'Nama', 'title' => ['equals' => $judul]], 'page_size' => 1]);
        $f = in_array(sel($r['results'][0] ?? [], 'Status'), ['Final', 'Dibayar'], true);
    } catch (Throwable $e) { error_log('periodeFinal: ' . $e->getMessage()); }
    cachePut('final_' . $ym, ['f' => $f ? 1 : 0]);
    return $f;
}
/** Arsip lembur sebelum aplikasi (Jan–Sep 2026): diambil dari halaman Payroll Lembur bulan itu.
 *  Rincian per orang dibaca dari baris "Rincian per orang: Nama Nx Rp123.000; ..." di Catatan. */
function lemburArsip(string $ym): ?array {
    if ($ym >= substr(LEMBUR_MULAI, 0, 7)) return null;
    $c = cacheGet('arsip_' . $ym, 600);
    if ($c !== null) return $c['a'] ?: null;
    $a = null;
    try {
        $mo = (int)substr($ym, 5, 2);
        $judul = 'Payroll Lembur ' . RL_BULAN[$mo] . ' ' . substr($ym, 0, 4);
        $r = notion('POST', '/v1/data_sources/' . payrollLemburDs() . '/query', ['filter' => ['property' => 'Nama', 'title' => ['equals' => $judul]], 'page_size' => 1]);
        $x = $r['results'][0] ?? null;
        if ($x) {
            $cat = txt($x, 'Catatan'); $rows = [];
            if (preg_match('/Rincian per orang:\s*(.+)$/mu', $cat, $mm)) {
                foreach (explode(';', $mm[1]) as $it) {
                    if (preg_match('/^\s*(.+?)\s+(\d+)x\s+Rp\s*([\d.]+)/u', $it, $q)) $rows[] = ['nama' => $q[1], 'kali' => (int)$q[2], 'total' => (int)str_replace('.', '', $q[3])];
                }
            }
            usort($rows, fn($p, $q) => $q['total'] <=> $p['total'] ?: strcmp($p['nama'], $q['nama']));
            $d = $x['properties']['Periode']['date'] ?? [];
            $a = ['judul' => $judul, 'status' => sel($x, 'Status'), 'total' => (float)(num($x, 'Total Lembur') ?? 0), 'kali' => (int)(num($x, 'Jumlah Lembur (kali)') ?? 0),
                'mulai' => $d['start'] ?? '', 'akhir' => ($d['end'] ?? '') ?: ($d['start'] ?? ''), 'rows' => $rows,
                'catatan' => trim(preg_replace('/Rincian per orang:.*$/mu', '', $cat))];
        }
    } catch (Throwable $e) { error_log('lemburArsip: ' . $e->getMessage()); return null; }
    cachePut('arsip_' . $ym, ['a' => $a]);
    return $a;
}
const LEMBUR_MUNDUR_HARI = 40;
const LEMBUR_MULAI = '2026-10-30'; // sebelum ini periode lembur sudah tutup buku & dibayar
const LEMBUR_MAJU_HARI = 30;          // pengajuan di muka paling jauh 30 hari ke depan
const LEMBUR_LIBUR_H1 = '2026-12-01'; // mulai tgl ini lembur Sabtu/Minggu/tgl merah wajib diajukan paling lambat di hari yang sama
function hariLibur(string $tgl): bool { return (int)date('N', strtotime($tgl)) >= 6 || in_array($tgl, LIBUR, true); }
/** Lembur hari libur yang tanggalnya sudah lewat: wajib diajukan paling lambat di hari itu juga (boleh mendadak). */
function liburLewatH1(string $tgl, string $today): bool { return hariLibur($tgl) && $tgl >= LEMBUR_LIBUR_H1 && $tgl < $today; }
/** Pengecualian per karyawan (id Notion tanpa strip => tanggal mulai): lembur yang belum dibayar sebelum LEMBUR_MULAI. */
const LEMBUR_MULAI_KHUSUS = [
    '424a2b015d2281e0abccc30ada5163f2' => '2026-10-27', // William Jefry Soeparno: lembur 27 Okt belum dibayar
];
function lemburMulai(?string $kid = null): string { return LEMBUR_MULAI_KHUSUS[nid((string)$kid)] ?? LEMBUR_MULAI; }
/**
 * Tanggal paling awal yang masih boleh diajukan lembur: periode lembur = 1 bulan (tgl 1 s/d akhir bulan).
 * Periode bulan lalu masih bisa diajukan selama belum difinalisasi HRD (Payroll Lembur belum Final);
 * setelah Final, hanya periode berjalan. Tidak sebelum LEMBUR_MULAI (atau tanggal khusus karyawan).
 */
function lemburTglMin(?string $kid = null): string {
    $now = substr(bulanLembur(date('Y-m-d')), 0, 7);
    $y = (int)substr($now, 0, 4); $mo = (int)substr($now, 5, 2);
    $prev = sprintf('%04d-%02d', $mo === 1 ? $y - 1 : $y, $mo === 1 ? 12 : $mo - 1);
    $min = periodeFinal($prev) ? periodeMulai($now) : periodeMulai($prev);
    $lm = lemburMulai($kid);
    // Tanggal khusus (mis. Jefry) hanya berlaku selama periode pertama belum final.
    if ($lm < LEMBUR_MULAI) return periodeFinal(substr(bulanLembur(LEMBUR_MULAI), 0, 7)) ? max($min, LEMBUR_MULAI) : min($min, $lm);
    return max($min, $lm);
}
function menitJam(string $v): ?int {
    return preg_match('/^(\d{1,2}):(\d{2})/', $v, $m) ? (int)$m[1] * 60 + (int)$m[2] : null;
}
/** Hari yang berpotensi lembur tapi belum diajukan: masuk di hari libur, atau pulang jauh lewat jam pulang. */
function potensiLembur(array $row, bool $batas = true): ?array {
    global $CFG;
    $tgl = $row['properties']['Tanggal']['date']['start'] ?? '';
    if ($tgl === '' || sel($row, 'Status Lembur') !== '') return null;
    if ($batas && $tgl < lemburTglMin($row['properties']['Karyawan']['relation'][0]['id'] ?? null)) return null;
    if ($tgl === date('Y-m-d') && txt($row, 'Jam Keluar') === '') return null; // hari ini: tunggu absen pulang
    $m = txt($row, 'Jam Masuk'); $k = txt($row, 'Jam Keluar');
    $mm = menitJam($m); $mk = menitJam($k);
    $libur = (int)date('N', strtotime($tgl)) >= 6 || in_array($tgl, LIBUR, true);
    if ($libur) {
        if ($mm === null || ($batas && liburLewatH1($tgl, date('Y-m-d')))) return null; // wajib H-1: tidak bisa diajukan susulan
        $lebih = $mk === null ? null : (($mk - $mm + 1440) % 1440);
        $alasan = 'Masuk di hari libur';
    } else {
        if ($mk === null) return null;
        $pulang = menitJam((string)($CFG['jam_pulang'] ?? '16:30')) ?? 990;
        $lewat = $mk < 5 * 60 ? $mk + 1440 - $pulang : $mk - $pulang; // pulang lewat tengah malam
        if ($lewat < (int)($CFG['lembur_min_menit'] ?? 60)) return null;
        $lebih = $lewat;
        $alasan = 'Pulang ' . sprintf('%d jam %d menit', intdiv($lewat, 60), $lewat % 60) . ' setelah jam pulang';
    }
    return ['t' => $tgl, 'm' => $m, 'k' => $k, 'lebih' => $lebih, 'why' => $alasan, 'tp' => tipeOtomatis($tgl, $k), 'pid' => $row['id']];
}
/** Pengajuan lembur yang masih 'Diajukan' dan masuk periode rekap $d (tanggal dalam periode, atau susulan ber-Bulan Lembur periode ini). */
function lemburMenunggu(array $d): array {
    $nama = [];
    foreach (query(DS_KARYAWAN, ['page_size' => 100]) as $k) $nama[nid($k['id'])] = txt($k, 'Nama Lengkap');
    $rows = query(DS_ABSENSI, ['filter' => ['and' => [
        ['property' => 'Status Lembur', 'select' => ['equals' => 'Diajukan']],
        ['property' => 'Tanggal', 'date' => ['on_or_before' => $d['akhir']]],
    ]], 'page_size' => 100]);
    $out = [];
    foreach ($rows as $x) {
        $t = $x['properties']['Tanggal']['date']['start'] ?? '';
        $kid = nid($x['properties']['Karyawan']['relation'][0]['id'] ?? '');
        $khususOk = $d['mulai'] === LEMBUR_MULAI && isset(LEMBUR_MULAI_KHUSUS[$kid]) && $t >= LEMBUR_MULAI_KHUSUS[$kid];
        if (sel($x, 'Status Lembur') !== 'Diajukan' || $t === '' || $t > $d['akhir'] || ($t < $d['mulai'] && sel($x, 'Bulan Lembur') !== $d['label'] && !$khususOk)) continue;
        if (isset(REKAP_TANPA[$kid])) continue; // tidak masuk rekap, tidak menghalangi finalisasi
        $out[] = ['t' => $t, 'nama' => $nama[$kid] ?? preg_replace('/\s+-\s+\d{4}-\d{2}-\d{2}$/', '', txt($x, 'Judul')), 'kl' => txt($x, 'Keterangan Lembur')];
    }
    usort($out, fn($a, $b) => strcmp($a['t'], $b['t']) ?: strcmp($a['nama'], $b['nama']));
    return $out;
}
function lemburOut(array $x): array {
    $o = rowOut($x, true);
    $o['nama'] = preg_replace('/\s+-\s+\d{4}-\d{2}-\d{2}$/', '', txt($x, 'Judul'));
    return $o;
}
function rowAbsensi(string $pid): array {
    try { $row = notion('GET', "/v1/pages/$pid"); } catch (NotFound $e) { fail('Data lembur tidak ditemukan.'); }
    if (nid($row['parent']['data_source_id'] ?? '') !== nid(DS_ABSENSI)) fail('Data lembur tidak ditemukan.');
    return $row;
}
function dayRow(string $karyawanId, string $tgl): ?array {
    $r = notion('POST', '/v1/data_sources/' . DS_ABSENSI . '/query', [
        'filter' => ['and' => [
            ['property' => 'Karyawan', 'relation' => ['contains' => $karyawanId]],
            ['property' => 'Tanggal', 'date' => ['equals' => $tgl]],
        ]],
        'page_size' => 1,
    ]);
    return $r['results'][0] ?? null;
}
function pendingCount(): int {
    $r = notion('POST', '/v1/data_sources/' . DS_ABSENSI . '/query', [
        'filter' => ['property' => 'Status Lembur', 'select' => ['equals' => 'Diajukan']], 'page_size' => 100,
    ]);
    return count(array_filter($r['results'] ?? [], fn($x) => sel($x, 'Status Lembur') === 'Diajukan'));
}

/* ---------------- Data lokal (pengumuman, permintaan ubah data, cache) di folder data/ ---------------- */
function dataPath(string $name): string {
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir . '/' . $name;
}
function jget(string $name, $def = []) {
    $f = dataPath($name);
    if (!is_file($f)) return $def;
    $d = json_decode((string)@file_get_contents($f), true);
    return $d === null ? $def : $d;
}
function jput(string $name, $data): void {
    $f = dataPath($name);
    $tmp = $f . '.tmp' . getmypid();
    @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    @rename($tmp, $f);
}

/** Skema data source Notion (nama & tipe kolom), disimpan 6 jam. */
function dsSchema(string $ds): array {
    $key = 'schema_' . preg_replace('/[^a-f0-9]/', '', nid($ds)) . '.json';
    $c = jget($key, null);
    if (is_array($c) && ($c['at'] ?? 0) > time() - 21600) return $c['props'];
    $r = notion('GET', "/v1/data_sources/$ds");
    $props = [];
    foreach (($r['properties'] ?? []) as $name => $p) {
        $props[$name] = ['type' => $p['type'] ?? '', 'rel' => $p['relation']['data_source_id'] ?? ''];
        if (($p['type'] ?? '') === 'select' || ($p['type'] ?? '') === 'status') {
            $props[$name]['opts'] = array_map(fn($o) => $o['name'] ?? '', $p[$p['type']]['options'] ?? []);
        }
    }
    jput($key, ['at' => time(), 'title' => implode('', array_map(fn($t) => $t['plain_text'] ?? '', $r['title'] ?? [])), 'props' => $props]);
    return $props;
}

/** Nilai kolom Notion apa pun sebagai teks yang bisa dibaca. */
function anyVal(array $p): string {
    $t = $p['type'] ?? '';
    $v = $p[$t] ?? null;
    switch ($t) {
        case 'title': case 'rich_text': return trim(implode('', array_map(fn($x) => $x['plain_text'] ?? '', $v ?? [])));
        case 'number': return $v === null ? '' : (string)$v;
        case 'select': case 'status': return $v['name'] ?? '';
        case 'multi_select': return implode(', ', array_map(fn($x) => $x['name'] ?? '', $v ?? []));
        case 'date': return $v ? (($v['start'] ?? '') . (!empty($v['end']) ? ' s/d ' . $v['end'] : '')) : '';
        case 'email': case 'phone_number': case 'url': return (string)($v ?? '');
        case 'checkbox': return $v ? 'Ya' : 'Tidak';
        case 'formula':
            $ft = $v['type'] ?? '';
            if ($ft === 'date') return $v['date']['start'] ?? '';
            if ($ft === 'boolean') return !empty($v['boolean']) ? 'Ya' : 'Tidak';
            return $v[$ft] === null ? '' : (string)$v[$ft];
        case 'rollup':
            $rt = $v['type'] ?? '';
            if ($rt === 'number') return $v['number'] === null ? '' : (string)$v['number'];
            if ($rt === 'date') return $v['date']['start'] ?? '';
            if ($rt === 'array') return implode(', ', array_filter(array_map(fn($x) => anyVal($x), $v['array'] ?? [])));
            return '';
        case 'unique_id': return ($v['prefix'] ?? '') . (($v['prefix'] ?? '') !== '' ? '-' : '') . ($v['number'] ?? '');
        case 'created_time': case 'last_edited_time': return substr((string)$v, 0, 10);
        default: return '';
    }
}
/** Angka dari kolom number / formula / rollup, atau null. */
function anyNum(array $p) {
    $t = $p['type'] ?? '';
    if ($t === 'number') return $p['number'];
    if ($t === 'formula' && ($p['formula']['type'] ?? '') === 'number') return $p['formula']['number'];
    if ($t === 'rollup' && ($p['rollup']['type'] ?? '') === 'number') return $p['rollup']['number'];
    return null;
}

/** Koreksi absen diputuskan HRD (Akses Rekap Absen, bukan Direktur). Koreksi milik HRD sendiri diputuskan Direktur. */
const KOREKSI_PANTAU = ['ronald']; // selain HRD & Direktur: boleh melihat riwayat koreksi (tanpa menyetujui)
function pantauKoreksi(array $k): bool { if (isDir($k) || (isHrd($k) && !isDir($k))) return true; $n = mb_strtolower(txt($k, 'Nama Lengkap')); foreach (KOREKSI_PANTAU as $x) if (str_contains($n, $x)) return true; return false; }
const DS_KOREKSI = '446a2b01-5d22-81d5-bb34-000bc9d985ea'; // Notion: HRIS SK / Koreksi Absen (log semua pengajuan)
/** Catat / perbarui pengajuan koreksi di database Notion "Koreksi Absen". Gagal tidak menghentikan proses. */
function logKoreksiNotion(array $r): string {
    try {
        $props = ['Status' => ['select' => ['name' => $r['st']]], 'Diputuskan Oleh' => rt($r['oleh'] ?? ''), 'Catatan HRD' => rt($r['catatan'] ?? '')];
        if (!empty($r['putus_at'])) $props['Diputuskan Pada'] = ['date' => ['start' => str_replace(' ', 'T', $r['putus_at']) . ':00+07:00']];
        if (!empty($r['npid'])) { notion('PATCH', '/v1/pages/' . $r['npid'], ['properties' => $props]); return $r['npid']; }
        $props += [
            'Judul' => ['title' => [['text' => ['content' => "{$r['nama']} - {$r['tgl']} - " . ($r['jenis'] === 'masuk' ? 'Datang' : 'Pulang')]]]],
            'Karyawan' => ['relation' => [['id' => $r['kid']]]],
            'Tanggal' => ['date' => ['start' => $r['tgl']]],
            'Jenis' => ['select' => ['name' => $r['jenis'] === 'masuk' ? 'Absen Datang' : 'Absen Pulang']],
            'Jam Koreksi' => rt($r['jam']), 'Jam Tercatat' => rt($r['lama'] ?: '-'), 'Alasan' => rt($r['alasan']),
            'Diajukan Pada' => ['date' => ['start' => str_replace(' ', 'T', $r['at']) . ':00+07:00']],
        ];
        $x = notion('POST', '/v1/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => DS_KOREKSI], 'properties' => $props]);
        return (string)($x['id'] ?? '');
    } catch (Throwable $e) { error_log('logKoreksiNotion: ' . $e->getMessage()); return (string)($r['npid'] ?? ''); }
}
function bolehPutusKoreksi(array $k, string $kid, array $r): bool {
    if (nid($r['kid']) === nid($kid)) return false;
    if (isHrd($k) && !isDir($k)) return true;
    return false; // koreksi milik HRD sendiri diubah langsung di Notion
}
function isHrd(array $k): bool { return chk($k, 'Akses Rekap Absen'); }
function isDir(array $k): bool { return chk($k, 'Approver Lembur'); }

/* ---------------- Cuti ---------------- */
/** Hari kerja (Sen–Jum, bukan tanggal merah) dalam rentang tanggal. */
function hariKerja(string $a, string $b): int {
    $n = 0;
    for ($d = strtotime($a), $e = strtotime($b); $d <= $e; $d += 86400) {
        if ((int)date('N', $d) <= 5 && !in_array(date('Y-m-d', $d), LIBUR, true)) $n++;
    }
    return $n;
}
function cutiOut(array $x): array {
    $d = $x['properties']['Tanggal Cuti']['date'] ?? [];
    $a = $d['start'] ?? ''; $b = $d['end'] ?? '' ?: $a;
    return [
        'pid' => $x['id'],
        'id' => $x['properties']['Karyawan']['relation'][0]['id'] ?? '',
        'nama' => preg_replace('/\s+-\s+.*$/', '', txt($x, 'Judul')),
        'jenis' => sel($x, 'Jenis Cuti'),
        'st' => sel($x, 'Status Approval'),
        'mulai' => $a, 'selesai' => $b,
        'hari' => $a !== '' ? hariKerja($a, $b) : 0,
        'alasan' => txt($x, 'Alasan'),
        'lamp' => !empty($x['properties']['Lampiran']['files']) ? 1 : 0,
    ];
}
/**
 * Cuti tahunan: periode 1 Jan – 31 Des, jatah 12 hari kerja.
 * Sisa yang tidak diambil boleh dibawa ke tahun berikutnya maksimal 4 hari (tidak bisa diuangkan).
 * Kolom "Jatah Cuti <tahun>" (angka) di Karyawan, bila diisi, mengganti jatah bawaan tahun itu.
 * Yang mengurangi jatah:
 *  - pengajuan "Cuti Tahunan" yang disetujui (database Cuti);
 *  - "Izin" yang disetujui (izin = mendadak, cuti = direncanakan; keduanya memotong jatah), serta hari berstatus
 *    Cuti/Izin di rekap Absensi (arsip mesin finger & input HRD). Cuti duka/kedukaan dan Sakit tidak mengurangi.
 * Dihitung per hari kerja (tanggal merah/cuti bersama & Sabtu–Minggu tidak dihitung, ½ hari kerja = 0,5); tanggal yang sama tidak dihitung dua kali.
 */
const CUTI_MULAI_TAHUN = 2026;
const CUTI_JATAH = 12;
const CUTI_CARRY_MAX = 4;
const CUTI_IZIN_POTONG_SAMPAI = 9999;   // Izin (mendadak) selalu memotong jatah cuti tahunan
const HARI_SETENGAH = ['2026-05-15'];   // ½ hari kerja
function jatahCuti(array $k, int $y): int {
    $v = num($k, "Jatah Cuti $y");
    if ($v !== null) return (int)$v;
    return CUTI_JATAH;
}
/** Hari kerja cuti tahunan per tahun (rentang yang melewati pergantian tahun dipecah). */
function hariPerTahun(string $a, string $b): array {
    $out = [];
    for ($y = (int)substr($a, 0, 4); $y <= (int)substr($b, 0, 4); $y++) {
        $s = max($a, "$y-01-01"); $e = min($b, "$y-12-31");
        $out[$y] = hariKerja($s, $e);
    }
    return $out;
}
/** Daftar tanggal hari kerja => bobot (1 atau 0,5) dalam rentang. */
function hariKerjaList(string $a, string $b): array {
    $o = [];
    for ($d = strtotime($a), $e = strtotime($b); $d <= $e; $d += 86400) {
        $t = date('Y-m-d', $d);
        if ((int)date('N', $d) <= 5 && !in_array($t, LIBUR, true)) $o[$t] = in_array($t, HARI_SETENGAH, true) ? 0.5 : 1;
    }
    return $o;
}
/**
 * Pemakaian cuti per karyawan: [karyawanId(tanpa -)][tahun] => ['pakai' => hari, 'tunggu' => hari].
 * $kid null = semua karyawan (untuk HRD).
 */
function pemakaianCuti(?string $kid): array {
    $rel = $kid ? [['property' => 'Karyawan', 'relation' => ['contains' => $kid]]] : [];
    $cuti = query(DS_CUTI, ['filter' => ['and' => array_merge($rel, [
        ['or' => [['property' => 'Jenis Cuti', 'select' => ['equals' => 'Cuti Tahunan']], ['property' => 'Jenis Cuti', 'select' => ['equals' => 'Izin']]]],
        ['property' => 'Tanggal Cuti', 'date' => ['on_or_after' => CUTI_MULAI_TAHUN . '-01-01']],
    ])], 'page_size' => 100]);
    $abs = query(DS_ABSENSI, ['filter' => ['and' => array_merge($rel, [
        ['or' => [['property' => 'Status Kehadiran', 'select' => ['equals' => 'Cuti']], ['property' => 'Status Kehadiran', 'select' => ['equals' => 'Izin']]]],
        ['property' => 'Tanggal', 'date' => ['on_or_after' => CUTI_MULAI_TAHUN . '-01-01']],
        ['property' => 'Tanggal', 'date' => ['on_or_before' => CUTI_IZIN_POTONG_SAMPAI . '-12-31']],
    ])], 'page_size' => 100]);
    $hari = []; $tunggu = [];
    foreach ($cuti as $x) {
        $c = cutiOut($x); $id = nid($c['id']);
        if ($c['mulai'] === '' || $id === '') continue;
        foreach (hariKerjaList($c['mulai'], $c['selesai']) as $t => $w) {
            $y = (int)substr($t, 0, 4);
            if ($c['jenis'] === 'Izin' && $y > CUTI_IZIN_POTONG_SAMPAI) continue;
            if ($c['st'] === 'Disetujui') $hari[$id][$y][$t] = $w;
            elseif ($c['st'] === 'Diajukan' || $c['st'] === '') $tunggu[$id][$y] = ($tunggu[$id][$y] ?? 0) + $w;
        }
    }
    foreach ($abs as $x) {
        $id = nid($x['properties']['Karyawan']['relation'][0]['id'] ?? ''); $t = $x['properties']['Tanggal']['date']['start'] ?? '';
        if ($id === '' || $t === '' || preg_match('/duka/i', txt($x, 'Catatan') . ' ' . txt($x, 'Keterangan Lokasi'))) continue;
        $t = substr($t, 0, 10);
        foreach (hariKerjaList($t, $t) as $tt => $w) $hari[$id][(int)substr($tt, 0, 4)][$tt] = $w;
    }
    $out = [];
    foreach ($hari as $id => $ys) foreach ($ys as $y => $ds) $out[$id][$y]['pakai'] = array_sum($ds);
    foreach ($tunggu as $id => $ys) foreach ($ys as $y => $n) $out[$id][$y]['tunggu'] = $n;
    return $out;
}
function saldoDari(array $k, array $pk, int $th): array {
    $carry = 0;
    for ($y = CUTI_MULAI_TAHUN; $y < $th; $y++) {
        $sisaY = jatahCuti($k, $y) + $carry - ($pk[$y]['pakai'] ?? 0);
        $carry = min(CUTI_CARRY_MAX, max(0, $sisaY));
    }
    $jatah = jatahCuti($k, $th);
    $used = $pk[$th]['pakai'] ?? 0;
    $sisa = max(0, $jatah + $carry - $used);
    return ['tahun' => $th, 'jatah' => $jatah, 'carry' => $carry, 'terpakai' => $used, 'menunggu' => $pk[$th]['tunggu'] ?? 0,
        'sisa' => $sisa, 'carry_max' => CUTI_CARRY_MAX, 'carry_depan' => min(CUTI_CARRY_MAX, $sisa)];
}
/** Izin/cuti yang sudah DISETUJUI pada rentang tanggal: [karyawanId(tanpa -)][tanggal] => jenis. */
/** Kelompok jenis: Izin / Sakit / Cuti. */
function jenisKey(string $j): string { return stripos($j, 'sakit') !== false && stripos($j, 'cuti') === false ? 'nSakit' : (stripos($j, 'cuti') !== false ? 'nCuti' : 'nIzin'); }
function cutiPadaTanggal(string $a, string $b): array {
    $o = [];
    try {
        $rows = query(DS_CUTI, ['filter' => ['and' => [
            ['property' => 'Status Approval', 'select' => ['equals' => 'Disetujui']],
            ['property' => 'Tanggal Cuti', 'date' => ['on_or_before' => $b]],
            ['property' => 'Tanggal Cuti', 'date' => ['on_or_after' => date('Y-m-d', strtotime("$a -90 days"))]],
        ]], 'page_size' => 100]);
        foreach ($rows as $x) {
            $c = cutiOut($x); $id = nid($c['id']);
            if ($id === '' || $c['mulai'] === '') continue;
            for ($d = strtotime(max($a, $c['mulai'])), $e = strtotime(min($b, $c['selesai'])); $d <= $e; $d += 86400) $o[$id][date('Y-m-d', $d)] = $c['jenis'];
        }
    } catch (Throwable $e) { error_log('cutiPadaTanggal: ' . $e->getMessage()); }
    return $o;
}
/** Tulis sisa cuti tahun berjalan ke kolom "Sisa Cuti Tahunan" di Karyawan (hanya bila berubah). */
function syncSisaCuti(array $e, array $sd): void {
    if (num($e, 'Sisa Cuti Tahunan') !== null && abs((float)num($e, 'Sisa Cuti Tahunan') - (float)$sd['sisa']) < 0.01) return;
    try { notion('PATCH', '/v1/pages/' . $e['id'], ['properties' => ['Sisa Cuti Tahunan' => ['number' => $sd['sisa']]]]); }
    catch (Throwable $ex) { error_log('syncSisaCuti: ' . $ex->getMessage()); }
}
function saldoCuti(array $k, ?int $th = null): array {
    $th = $th ?? (int)date('Y');
    $pk = pemakaianCuti($k['id'])[nid($k['id'])] ?? [];
    return saldoDari($k, $pk, $th);
}

/* ---------------- Payroll Lembur (rekap Excel per periode) ---------------- */
/** Data source database "Payroll Lembur". Dibuat otomatis (sekali) di halaman yang sama dengan database Payroll. */
function payrollLemburDs(): string {
    global $CFG;
    if (!empty($CFG['ds_payroll_lembur'])) return $CFG['ds_payroll_lembur'];
    $c = jget('payroll_lembur.json', null);
    if (is_array($c) && !empty($c['ds'])) {
        try { notion('GET', '/v1/data_sources/' . $c['ds']); return $c['ds']; } catch (NotFound $e) { /* dihapus di Notion: buat ulang */ }
    }
    $ds = notion('GET', '/v1/data_sources/' . DS_PAYROLL);
    $parent = $ds['database_parent'] ?? null;
    if (!$parent) {
        $dbId = $ds['parent']['database_id'] ?? '';
        $db = $dbId ? notion('GET', '/v1/databases/' . $dbId) : [];
        $parent = $db['parent'] ?? null;
    }
    if (($parent['type'] ?? '') !== 'page_id') throw new RuntimeException('Database Payroll tidak berada di dalam halaman Notion; isi config ds_payroll_lembur secara manual.');
    $db = notion('POST', '/v1/databases', [
        'parent' => ['type' => 'page_id', 'page_id' => $parent['page_id']],
        'title' => [['type' => 'text', 'text' => ['content' => 'Payroll Lembur']]],
        'icon' => ['type' => 'emoji', 'emoji' => '🕘'],
        'initial_data_source' => ['properties' => [
            'Nama' => ['title' => (object)[]],
            'Periode' => ['date' => (object)[]],
            'Status' => ['select' => ['options' => [['name' => 'Draft', 'color' => 'yellow'], ['name' => 'Final', 'color' => 'green'], ['name' => 'Dibayar', 'color' => 'blue']]]],
            'Total Lembur' => ['number' => ['format' => 'number_with_commas']],
            'Jumlah Lembur (kali)' => ['number' => ['format' => 'number']],
            'Belum Dicek' => ['number' => ['format' => 'number']],
            'Menunggu ACC' => ['number' => ['format' => 'number']],
            'File Rekap' => ['files' => (object)[]],
            'Diperbarui' => ['rich_text' => (object)[]],
            'Catatan' => ['rich_text' => (object)[]],
        ]],
    ]);
    $dsId = $db['data_sources'][0]['id'] ?? '';
    if ($dsId === '') throw new RuntimeException('Gagal membuat database Payroll Lembur di Notion.');
    jput('payroll_lembur.json', ['db' => $db['id'], 'ds' => $dsId, 'at' => date('Y-m-d H:i')]);
    return $dsId;
}

/* ---------------- Lokasi kerja (titik absen) ---------------- */
/** Titik absen bawaan bila database Lokasi Kerja belum ada / belum terbaca. */
const LOKASI_DEFAULT = [['name' => 'Head Office', 'lat' => -6.1153294, 'lng' => 106.8857221, 'r' => 50]];
/**
 * Database "Lokasi Kerja" di halaman HRIS (induk yang sama dengan database Karyawan); dibuat otomatis bila belum ada,
 * berisi Head Office + contoh lokasi baru (koordinat diisi HRD/admin di Notion).
 */
function lokasiDs(): string {
    global $CFG;
    if (!empty($CFG['ds_lokasi'])) return $CFG['ds_lokasi'];
    $c = jget('lokasi_kerja.json', null);
    if (is_array($c) && !empty($c['ds'])) {
        try { notion('GET', '/v1/data_sources/' . $c['ds']); return $c['ds']; } catch (NotFound $e) { /* dihapus: buat ulang */ }
    }
    $ds = notion('GET', '/v1/data_sources/' . DS_KARYAWAN);
    $parent = $ds['database_parent'] ?? null;
    if (!$parent) {
        $dbId = $ds['parent']['database_id'] ?? '';
        $db = $dbId ? notion('GET', '/v1/databases/' . $dbId) : [];
        $parent = $db['parent'] ?? null;
    }
    if (($parent['type'] ?? '') !== 'page_id') throw new RuntimeException('Database Karyawan tidak berada di halaman HRIS; isi config ds_lokasi manual.');
    $db = notion('POST', '/v1/databases', [
        'parent' => ['type' => 'page_id', 'page_id' => $parent['page_id']],
        'title' => [['type' => 'text', 'text' => ['content' => 'Lokasi Kerja']]],
        'icon' => ['type' => 'emoji', 'emoji' => '📍'],
        'initial_data_source' => ['properties' => [
            'Nama Lokasi' => ['title' => (object)[]],
            'Aktif' => ['checkbox' => (object)[]],
            'Koordinat' => ['rich_text' => (object)[]],
            'Radius (meter)' => ['number' => ['format' => 'number']],
            'Semua Karyawan' => ['checkbox' => (object)[]],
            'Karyawan' => ['relation' => ['data_source_id' => DS_KARYAWAN, 'type' => 'single_property', 'single_property' => (object)[]]],
            'Keterangan' => ['rich_text' => (object)[]],
        ]],
    ]);
    $dsId = $db['data_sources'][0]['id'] ?? '';
    if ($dsId === '') throw new RuntimeException('Gagal membuat database Lokasi Kerja di Notion.');
    $ho = LOKASI_DEFAULT[0];
    $contoh = [
        [$ho['name'], true, $ho['lat'] . ', ' . $ho['lng'], $ho['r'], true, 'Kantor pusat — berlaku untuk semua karyawan.'],
        ['Rumah Pak Richard', false, '', 100, false, 'Contoh: driver yang langsung jemput. Isi Koordinat, pilih Karyawan (driver), lalu centang Aktif.'],
        ['Pelabuhan Tanjung Priok', false, '', 300, false, 'Contoh: tim yang langsung ke pelabuhan. Isi Koordinat, pilih Karyawan, lalu centang Aktif.'],
    ];
    foreach ($contoh as [$n, $akt, $ko, $r, $semua, $ket]) {
        notion('POST', '/v1/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => $dsId], 'properties' => [
            'Nama Lokasi' => ['title' => [['text' => ['content' => $n]]]],
            'Aktif' => ['checkbox' => $akt], 'Koordinat' => rt($ko), 'Radius (meter)' => ['number' => $r],
            'Semua Karyawan' => ['checkbox' => $semua], 'Keterangan' => rt($ket),
        ]]);
    }
    jput('lokasi_kerja.json', ['db' => $db['id'], 'ds' => $dsId, 'at' => date('Y-m-d H:i')]);
    return $dsId;
}
/** "lat, lng" (salin dari Google Maps) atau link Google Maps -> [lat, lng] */
function parseKoordinat(string $s): ?array {
    if (!preg_match('/(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/', $s, $m)) return null;
    $lat = (float)$m[1]; $lng = (float)$m[2];
    return (abs($lat) <= 90 && abs($lng) <= 180) ? [$lat, $lng] : null;
}
/** Semua lokasi aktif (cache 5 menit). */
function lokasiSemua(): array {
    $c = cacheGet('lokasi_kerja', 300);
    if ($c !== null) return $c;
    try {
        $rows = query(lokasiDs(), ['page_size' => 100]);
    } catch (Throwable $e) { error_log('lokasi kerja: ' . $e->getMessage()); return LOKASI_DEFAULT; }
    $out = [];
    foreach ($rows as $x) {
        if (!chk($x, 'Aktif')) continue;
        $nm = txt($x, 'Nama Lokasi'); $ko = parseKoordinat(txt($x, 'Koordinat'));
        if ($nm === '' || !$ko) continue;
        $out[] = ['name' => clean($nm, 60), 'lat' => $ko[0], 'lng' => $ko[1], 'r' => max(20, (int)(num($x, 'Radius (meter)') ?? 100)),
            'semua' => chk($x, 'Semua Karyawan') ? 1 : 0, 'k' => array_map(fn($r) => nid($r['id']), $x['properties']['Karyawan']['relation'] ?? [])];
    }
    if (!$out) $out = LOKASI_DEFAULT;
    cachePut('lokasi_kerja', $out);
    return $out;
}
/** Titik absen yang boleh dipakai karyawan ini. */
function lokasiKaryawan(string $kid): array {
    $me = nid($kid); $out = [];
    foreach (lokasiSemua() as $l) {
        if (!isset($l['semua']) || $l['semua'] || in_array($me, $l['k'] ?? [], true)) $out[] = ['name' => $l['name'], 'lat' => $l['lat'], 'lng' => $l['lng'], 'r' => $l['r']];
    }
    return $out ?: array_map(fn($l) => ['name' => $l['name'], 'lat' => $l['lat'], 'lng' => $l['lng'], 'r' => $l['r']], LOKASI_DEFAULT);
}

/* ---------------- Payroll / slip gaji ---------------- */
/** Cari database Payroll di Notion (atau pakai config 'ds_payroll'). Harus punya relasi ke Karyawan. */
function dsPayroll(): array {
    global $CFG;
    $c = jget('payroll_ds.json', null);
    $want = !empty($CFG['ds_payroll']) ? $CFG['ds_payroll'] : DS_PAYROLL;
    if ($want !== '') {
        foreach (dsSchema($want) as $name => $s) {
            if ($s['type'] === 'relation' && nid($s['rel']) === nid(DS_KARYAWAN)) return ['id' => $want, 'rel' => $name, 'title' => 'Payroll'];
        }
        throw new RuntimeException('Database Payroll (config ds_payroll) tidak punya relasi ke Karyawan.');
    }
    if (is_array($c) && !empty($c['id']) && ($c['at'] ?? 0) > time() - 86400) return $c;
    $best = null;
    foreach (['Payroll', 'Payslip', 'Gaji'] as $q) {
        $r = notion('POST', '/v1/search', ['query' => $q, 'filter' => ['property' => 'object', 'value' => 'data_source'], 'page_size' => 20]);
        foreach (($r['results'] ?? []) as $ds) {
            $title = implode('', array_map(fn($t) => $t['plain_text'] ?? '', $ds['title'] ?? []));
            if (!preg_match('/payroll|payslip|slip|gaji/i', $title)) continue;
            $rel = '';
            foreach (($ds['properties'] ?? []) as $name => $p) {
                if (($p['type'] ?? '') === 'relation' && nid($p['relation']['data_source_id'] ?? '') === nid(DS_KARYAWAN)) { $rel = $name; break; }
            }
            if ($rel === '') continue;
            $score = preg_match('/^payroll$/i', trim($title)) ? 3 : (preg_match('/payroll/i', $title) ? 2 : 1);
            if (!$best || $score > $best['score']) $best = ['id' => $ds['id'], 'title' => $title, 'rel' => $rel, 'score' => $score];
        }
        if ($best && $best['score'] >= 2) break;
    }
    if (!$best) throw new RuntimeException('Database Payroll belum terhubung ke aplikasi. Hubungkan halaman Payroll ke integrasi Notion (••• → Connections).');
    $best['at'] = time();
    jput('payroll_ds.json', $best);
    return $best;
}
/** Kelompok baris slip: potongan / total / pendapatan / info. */
function slipGrup(string $name, ?float $v): string {
    if (preg_match('/take\s*home|thp|gaji\s*bersih|total\s*(gaji|diterima|dibayar)|netto|diterima|total$/i', $name)) return 'total';
    if (preg_match('/potong|pph|pinjam|kasbon|denda|cicil|iuran/i', $name)) return 'potongan';
    if (preg_match('/bpjs|jht|jaminan|\bjp\b|kesehatan/i', $name) && !preg_match('/tunjangan/i', $name)) return 'potongan';
    if ($v !== null && abs($v) < 1000) return 'info';
    if (preg_match('/hari|jam|menit|kali|jumlah\s*(hari|lembur)|%|persen|rate|tarif|npwp|ptkp/i', $name)) return 'info';
    return 'pendapatan';
}

/* ---------------- Aksi ---------------- */
try {
    if (empty($CFG['notion_token']) || str_starts_with($CFG['notion_token'], 'ISI_')) fail('Server belum dikonfigurasi (token Notion kosong).');
    $action = p('action');

    if ($action === 'karyawan') {
        $list = cacheGet('karyawan', CACHE_KARYAWAN_DTK);
        if ($list !== null) out(['ok' => true, 'data' => $list]);
        $rows = query(DS_KARYAWAN, [
            'filter' => ['property' => 'Aktif', 'checkbox' => ['equals' => true]],
            'sorts' => [['property' => 'Nama Lengkap', 'direction' => 'ascending']],
            'page_size' => 100,
        ]);
        // 'x' = 1 untuk Direktur/Approver Lembur: tidak wajib absen, tidak dihitung "belum absen" di monitor.
        $list = array_map(fn($k) => ['id' => $k['id'], 'n' => txt($k, 'Nama Lengkap'), 'j' => txt($k, 'Jabatan'), 'x' => chk($k, 'Approver Lembur') ? 1 : 0], $rows);
        cachePut('karyawan', $list);
        out(['ok' => true, 'data' => $list]);
    }

    $k = auth();
    $kid = $k['id'];
    $nama = txt($k, 'Nama Lengkap');
    $now = date('H:i');
    $today = date('Y-m-d');

    switch ($action) {
        case 'login':
        case 'riwayat':
            $r = notion('POST', '/v1/data_sources/' . DS_ABSENSI . '/query', [
                'filter' => ['property' => 'Karyawan', 'relation' => ['contains' => $kid]],
                'sorts' => [['property' => 'Tanggal', 'direction' => 'descending']],
                'page_size' => 40,
            ]);
            out([
                'ok' => true, 'id' => $kid, 'nama' => $nama, 'jabatan' => txt($k, 'Jabatan'), 'jk' => sel($k, 'Jenis Kelamin'),
                'rekap' => (chk($k, 'Akses Rekap Absen') || chk($k, 'Approver Lembur')) ? 1 : 0,
                'appr' => chk($k, 'Approver Lembur') ? 1 : 0,
                'hrd' => chk($k, 'Akses Rekap Absen') ? 1 : 0,
                'lview' => (chk($k, 'Approver Lembur') || chk($k, 'Akses Rekap Absen')) ? 1 : 0,
                'pending' => (chk($k, 'Approver Lembur') || chk($k, 'Akses Rekap Absen')) ? pendingCount() : 0,
                'today' => $today, 'now' => $now, 'libur' => LIBUR, 'lokasi' => lokasiKaryawan($kid),
                'rows' => array_map('rowOut', $r['results'] ?? []),
            ]);

        case 'absen':
            // Direktur (Approver Lembur) tidak absen; aplikasinya hanya untuk monitor & persetujuan lembur.
            if (chk($k, 'Approver Lembur')) fail('Akun Direktur tidak perlu absen. Gunakan menu Monitor dan Lembur.');
            $tipe = p('tipe');
            if (!in_array($tipe, ['masuk', 'pulang'], true)) fail('Tipe absen tidak dikenal.');
            $lat = (float)p('lat'); $lng = (float)p('lng');
            if (!$lat || !$lng) fail('Lokasi tidak terkirim. Coba lagi.');
            $lkBoleh = array_merge(LOKASI_KERJA, array_column(lokasiKaryawan($kid), 'name'));
            $lk = in_array(p('lk'), $lkBoleh, true) ? p('lk') : 'Di Luar Kantor';
            $lok = clean(p('lok'), 60);
            $jarak = (int)p('jarak');
            $ket = clean(p('ket'), 150);
            $map = 'https://www.google.com/maps?q=' . round($lat, 7) . ',' . round($lng, 7);
            $log = trim("$now " . strtoupper($tipe) . " $lok ({$jarak}m) $ket");

            $row = todayRow($kid);
            if (!$row) {
                $props = [
                    'Judul' => ['title' => [['text' => ['content' => "$nama - $today"]]]],
                    'Tanggal' => ['date' => ['start' => $today]],
                    'Karyawan' => ['relation' => [['id' => $kid]]],
                    'Status Kehadiran' => ['select' => ['name' => 'Hadir']],
                    'Lokasi Kerja' => ['select' => ['name' => $lk]],
                    'Keterangan Lokasi' => rt($lok),
                    'Log Absen' => rt($log),
                ];
                if ($tipe === 'masuk') {
                    $mins = (int)date('G') * 60 + (int)date('i');
                    $dow = (int)date('w');
                    $late = ($dow === 0 || $dow === 6) ? 0 : max(0, $mins - (int)($CFG['jam_masuk_menit'] ?? 480));
                    $props['Jam Masuk'] = rt($now);
                    $props['Lokasi Masuk'] = ['url' => $map];
                    $props['Terlambat (menit)'] = ['number' => $late];
                } else {
                    $props['Jam Keluar'] = rt($now);
                    $props['Lokasi Pulang'] = ['url' => $map];
                }
                notion('POST', '/v1/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => DS_ABSENSI], 'properties' => $props]);
                $msg = $tipe === 'masuk' ? "Absen MASUK tercatat pukul $now" : "Absen PULANG tercatat pukul $now (absen masuk hari ini tidak ditemukan)";
            } else {
                $old = txt($row, 'Log Absen');
                $props = ['Log Absen' => rt(($old !== '' ? "$old | " : '') . $log)];
                if ($tipe === 'masuk') {
                    if (txt($row, 'Jam Masuk') === '') {
                        $mins = (int)date('G') * 60 + (int)date('i');
                        $dow = (int)date('w');
                        $props['Jam Masuk'] = rt($now);
                        $props['Lokasi Masuk'] = ['url' => $map];
                        $props['Terlambat (menit)'] = ['number' => ($dow === 0 || $dow === 6) ? 0 : max(0, $mins - (int)($CFG['jam_masuk_menit'] ?? 480))];
                        if (sel($row, 'Lokasi Kerja') === '') $props['Lokasi Kerja'] = ['select' => ['name' => $lk]];
                        if (sel($row, 'Status Kehadiran') === '') $props['Status Kehadiran'] = ['select' => ['name' => 'Hadir']];
                        if (txt($row, 'Keterangan Lokasi') === '') $props['Keterangan Lokasi'] = rt($lok);
                        $msg = "Absen MASUK tercatat pukul $now";
                    } else {
                        $msg = "Absen MASUK ulang tercatat pukul $now";
                    }
                } else {
                    $props['Jam Keluar'] = rt($now);
                    $props['Lokasi Pulang'] = ['url' => $map];
                    if (sel($row, 'Status Kehadiran') === '') $props['Status Kehadiran'] = ['select' => ['name' => 'Hadir']];
                    if ($lk === 'Di Luar Kantor' && txt($row, 'Keterangan Lokasi') !== 'DI LUAR RADIUS KANTOR') {
                        $props['Keterangan Lokasi'] = rt(txt($row, 'Keterangan Lokasi') . ' / pulang: DI LUAR RADIUS KANTOR');
                    }
                    $msg = "Absen PULANG tercatat pukul $now";
                    if (sel($row, 'Status Lembur') === 'Disetujui' && str_contains(txt($row, 'Approval Lembur'), 'tipe otomatis')) {
                        $props += propsTarif(tarifLembur($kid, $today, $now));
                    }
                }
                notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => $props]);
            }
            out(['ok' => true, 'jam' => $now, 'msg' => $msg]);

        case 'izin':
            $jenis = p('jenis');
            if (!in_array($jenis, JENIS_CUTI, true)) fail('Jenis izin tidak dikenal.');
            // Cuti khusus perempuan (mis. Cuti Melahirkan) tidak bisa diajukan karyawan laki-laki.
            if (in_array($jenis, CUTI_PEREMPUAN, true) && sel($k, 'Jenis Kelamin') === 'Laki-laki') fail("$jenis hanya untuk karyawan perempuan.");
            if (in_array($jenis, CUTI_LAKI, true) && sel($k, 'Jenis Kelamin') === 'Perempuan') fail("$jenis hanya untuk karyawan laki-laki.");
            $mulai = p('mulai');
            $selesai = trim(p('selesai'), "\" ");
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $mulai)) fail('Tanggal mulai tidak valid.');
            if ($selesai !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selesai) || $selesai < $mulai)) fail('Tanggal selesai tidak valid.');
            $alasan = clean(p('alasan'), 300);
            if ($jenis === 'Cuti Tahunan') {
                foreach (hariPerTahun($mulai, $selesai !== '' ? $selesai : $mulai) as $y => $n) {
                    if ($n === 0) continue;
                    $sd = saldoCuti($k, $y);
                    $bisa = $sd['sisa'] - $sd['menunggu'];
                    if ($n > $bisa) fail("Sisa cuti tahunan $y tidak cukup: diajukan $n hari kerja, tersedia " . max(0, $bisa) . ' hari' . ($sd['menunggu'] ? " ({$sd['menunggu']} hari masih menunggu persetujuan)" : '') . '. Hubungi HRD bila perlu.');
                }
            }
            $props = [
                'Judul' => ['title' => [['text' => ['content' => "$nama - $jenis $mulai"]]]],
                'Karyawan' => ['relation' => [['id' => $kid]]],
                'Jenis Cuti' => ['select' => ['name' => $jenis]],
                'Status Approval' => ['select' => ['name' => 'Diajukan']],
                'Tanggal Cuti' => ['date' => ['start' => $mulai, 'end' => ($selesai !== '' && $selesai !== $mulai) ? $selesai : null]],
                'Alasan' => rt($alasan),
            ];
            $fdata = $_POST['fdata'] ?? '';
            if ($fdata !== '') {
                $bin = base64_decode($fdata, true);
                if ($bin === false || strlen($bin) > 5 * 1024 * 1024) fail('Lampiran rusak atau terlalu besar (maks 5 MB).');
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->buffer($bin) ?: 'application/octet-stream';
                if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) fail('Lampiran harus foto (JPG/PNG) atau PDF.');
                $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$mime];
                $fname = date('Ymd-His') . '_' . preg_replace('/[^A-Za-z0-9]+/', '_', $nama) . '.' . $ext;
                $fileId = notionUpload($bin, $fname, $mime);
                $props['Lampiran'] = ['files' => [['type' => 'file_upload', 'file_upload' => ['id' => $fileId], 'name' => $fname]]];
            }
            notion('POST', '/v1/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => DS_CUTI], 'properties' => $props]);
            out(['ok' => true, 'msg' => "Pengajuan $jenis terkirim, menunggu persetujuan."]);

        case 'lembur_ajukan':
            $tgl = p('tgl', $today);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) fail('Tanggal tidak valid.');
            if ($tgl > date('Y-m-d', strtotime('+' . LEMBUR_MAJU_HARI . ' days'))) fail('Pengajuan lembur di muka maksimal ' . LEMBUR_MAJU_HARI . ' hari ke depan.');
            if (liburLewatH1($tgl, $today)) fail('Lembur hari Sabtu/Minggu/tanggal merah wajib diajukan paling lambat di hari yang sama (tidak bisa susulan). Hubungi HRD bila terlewat.');
            if ($tgl < lemburTglMin($kid)) fail('Lembur hanya bisa diajukan mulai tanggal ' . date('d/m/Y', strtotime(lemburTglMin($kid))) . '. Periode bulan sebelumnya sudah difinalisasi HRD (lembur dihitung per bulan, tgl 1 s/d akhir bulan).');
            $alasan = clean(p('alasan'), 300);
            if (mb_strlen($alasan) < 5) fail('Tulis alasan / pekerjaan lembur (min. 5 huruf).');
            $rencana = p('rencana');
            if ($rencana !== '' && preg_match('/^\d{2}:\d{2}$/', $rencana)) $alasan .= " (rencana selesai $rencana)";
            $props = [
                'Status Lembur' => ['select' => ['name' => 'Diajukan']],
                'Keterangan Lembur' => rt($alasan),
                'Approval Lembur' => rt('Diajukan ' . date('d/m H:i') . ', menunggu persetujuan'),
                'Tipe Lembur' => ['select' => null],
                'Nominal Lembur' => ['number' => null],
                'Transport Lembur' => ['number' => null],
                'Makan Lembur' => ['number' => null],
                'Bulan Lembur' => ['select' => ['name' => bulanLemburAjuan($tgl, $today)]],
            ];
            $row = dayRow($kid, $tgl);
            if ($row) {
                if (sel($row, 'Status Lembur') === 'Disetujui') fail('Lembur tanggal ini sudah disetujui.');
                if (sel($row, 'Status Lembur') === 'Ditolak') fail('Lembur tanggal ini sudah ditolak Pak Richard.');
                notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => $props]);
            } else {
                unset($props['Tipe Lembur'], $props['Nominal Lembur'], $props['Transport Lembur'], $props['Makan Lembur']);
                $props += [
                    'Judul' => ['title' => [['text' => ['content' => "$nama - $tgl"]]]],
                    'Tanggal' => ['date' => ['start' => $tgl]],
                    'Karyawan' => ['relation' => [['id' => $kid]]],
                ];
                // Hari ini / hari depan: status kehadiran diisi saat absen masuk (agar tidak terhitung hadir bila batal masuk).
                if ($tgl < $today) $props['Status Kehadiran'] = ['select' => ['name' => 'Hadir']];
                notion('POST', '/v1/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => DS_ABSENSI], 'properties' => $props]);
            }
            out(['ok' => true, 'msg' => $tgl > $today ? 'Pengajuan lembur ' . date('d/m', strtotime($tgl)) . ' terkirim (di muka), menunggu persetujuan. Jangan lupa absen masuk & pulang di hari itu.' : 'Pengajuan lembur terkirim ke atasan, menunggu persetujuan.']);

        case 'lembur_potensi':
            if (chk($k, 'Approver Lembur')) out(['ok' => true, 'rows' => []]);
            $r = notion('POST', '/v1/data_sources/' . DS_ABSENSI . '/query', [
                'filter' => ['and' => [
                    ['property' => 'Karyawan', 'relation' => ['contains' => $kid]],
                    ['property' => 'Tanggal', 'date' => ['on_or_after' => lemburTglMin($kid)]],
                ]],
                'sorts' => [['property' => 'Tanggal', 'direction' => 'descending']],
                'page_size' => 100,
            ]);
            $pot = array_values(array_filter(array_map('potensiLembur', $r['results'] ?? [])));
            usort($pot, fn($a, $b) => strcmp($b['t'], $a['t']));
            out(['ok' => true, 'hari' => LEMBUR_MUNDUR_HARI, 'mulai' => lemburTglMin($kid), 'maju' => date('Y-m-d', strtotime('+' . LEMBUR_MAJU_HARI . ' days')),
                'libur' => LIBUR, 'h1' => LEMBUR_LIBUR_H1, 'rows' => $pot]);

        case 'lembur_saya':
            $r = notion('POST', '/v1/data_sources/' . DS_ABSENSI . '/query', [
                'filter' => ['and' => [
                    ['property' => 'Karyawan', 'relation' => ['contains' => $kid]],
                    ['or' => [
                        ['property' => 'Status Lembur', 'select' => ['is_not_empty' => true]],
                        ['property' => 'Disetujui Direktur', 'checkbox' => ['equals' => true]],
                    ]],
                ]],
                'sorts' => [['property' => 'Tanggal', 'direction' => 'descending']],
                'page_size' => 100,
            ]);
            out(['ok' => true, 'today' => $today, 'rows' => array_map('rowOut', $r['results'] ?? [])]);

        case 'lembur_batal':
            // Karyawan membatalkan pengajuan lemburnya sendiri selama belum diputuskan Direktur.
            $row = rowAbsensi(p('row'));
            $owner = $row['properties']['Karyawan']['relation'][0]['id'] ?? '';
            if (nid($owner) !== nid($kid)) fail('Pengajuan lembur ini bukan milik Anda.');
            if (sel($row, 'Status Lembur') !== 'Diajukan' || chk($row, 'Disetujui Direktur')) fail('Pengajuan ini sudah diputuskan Direktur, tidak bisa dibatalkan.');
            $tglRow = $row['properties']['Tanggal']['date']['start'] ?? $today;
            if (txt($row, 'Jam Masuk') === '' && txt($row, 'Jam Keluar') === '' && txt($row, 'Log Absen') === '') {
                // Baris dibuat hanya untuk pengajuan lembur (tanpa absen): hapus agar tidak tercatat hadir.
                notion('PATCH', '/v1/pages/' . $row['id'], ['in_trash' => true]);
            } else {
                notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => [
                    'Status Lembur' => ['select' => null],
                    'Keterangan Lembur' => rt(''),
                    'Bulan Lembur' => ['select' => null],
                    'Approval Lembur' => rt('Pengajuan dibatalkan oleh ' . $nama . ', ' . date('d/m/Y H:i') . ' via App'),
                ]]);
            }
            out(['ok' => true, 'msg' => 'Pengajuan lembur tanggal ' . date('d/m/Y', strtotime($tglRow)) . ' dibatalkan.']);

        case 'lembur_list':
            // Approver Lembur (Pak Richard) bisa menyetujui; Akses Rekap Absen (HRD) hanya melihat.
            if (!chk($k, 'Approver Lembur') && !chk($k, 'Akses Rekap Absen')) fail('Anda tidak punya akses melihat lembur.');
            $pend = query(DS_ABSENSI, [
                'filter' => ['property' => 'Status Lembur', 'select' => ['equals' => 'Diajukan']],
                'sorts' => [['property' => 'Tanggal', 'direction' => 'ascending']], 'page_size' => 100,
            ]);
            // Riwayat keputusan per bulan kalender (tgl 1 s/d akhir bulan). Param 'rbulan' = YYYY-MM, default bulan ini.
            $rb = preg_match('/^\d{4}-\d{2}$/', p('rbulan')) ? p('rbulan') : date('Y-m');
            $rwA = $rb . '-01'; $rwB = date('Y-m-t', strtotime($rwA));
            $done = query(DS_ABSENSI, [
                'filter' => ['and' => [
                    ['or' => [
                        ['property' => 'Status Lembur', 'select' => ['equals' => 'Disetujui']],
                        ['property' => 'Status Lembur', 'select' => ['equals' => 'Ditolak']],
                        ['property' => 'Disetujui Direktur', 'checkbox' => ['equals' => true]],
                    ]],
                    ['property' => 'Tanggal', 'date' => ['on_or_after' => $rwA]],
                    ['property' => 'Tanggal', 'date' => ['on_or_before' => $rwB]],
                ]],
                'sorts' => [['property' => 'Tanggal', 'direction' => 'descending']], 'page_size' => 100,
            ]);
            $pend = array_values(array_filter($pend, fn($x) => sel($x, 'Status Lembur') === 'Diajukan')); // yang sudah dicentang di Notion tidak menunggu lagi
            out(['ok' => true, 'me' => $kid, 'appr' => chk($k, 'Approver Lembur') ? 1 : 0, 'pending' => array_map('lemburOut', $pend), 'rbulan' => $rb, 'rmulai' => $rwA, 'rakhir' => $rwB,
                'done' => array_map('lemburOut', array_values(array_filter($done, fn($x) => in_array(sel($x, 'Status Lembur'), ['Disetujui', 'Ditolak'], true))))]);

        case 'lembur_putus':
            if (!chk($k, 'Approver Lembur')) fail('Anda tidak punya akses persetujuan lembur.');
            $row = rowAbsensi(p('row'));
            $owner = $row['properties']['Karyawan']['relation'][0]['id'] ?? '';
            if ($owner === '') fail('Data lembur tidak punya karyawan.');
            if (nid($owner) === nid($kid)) fail('Lembur Anda sendiri harus disetujui approver lain.');
            $keputusan = p('keputusan');
            $catatan = clean(p('catatan'), 150);
            $tglRow = $row['properties']['Tanggal']['date']['start'] ?? $today;
            $stamp = date('d/m/Y H:i');
            // Pertahankan Bulan Lembur dari pengajuan (lembur susulan masuk periode saat diajukan, bukan periode tanggalnya).
            $blnRow = sel($row, 'Bulan Lembur') ?: bulanLemburAjuan($tglRow, $today);
            if ($keputusan === 'tolak') {
                notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => [
                    'Status Lembur' => ['select' => ['name' => 'Ditolak']],
                    'Nominal Lembur' => ['number' => 0],
                    'Transport Lembur' => ['number' => 0],
                    'Makan Lembur' => ['number' => 0],
                    'Bulan Lembur' => ['select' => ['name' => $blnRow]],
                    'Approval Lembur' => rt("Ditolak oleh $nama, $stamp via App" . ($catatan !== '' ? " | $catatan" : '')),
                ]]);
                out(['ok' => true, 'msg' => 'Lembur ditolak.']);
            }
            if ($keputusan !== 'setuju') fail('Keputusan tidak dikenal.');
            $tr = tarifLembur($owner, $tglRow, txt($row, 'Jam Keluar'), p('tipe', 'auto'));
            $props = propsTarif($tr) + [
                'Status Lembur' => ['select' => ['name' => 'Disetujui']],
                'Bulan Lembur' => ['select' => ['name' => $blnRow]],
                'Approval Lembur' => rt("Disetujui oleh $nama, $stamp via App" . ($tr['auto'] ? ' · tipe otomatis' : '') . ($catatan !== '' ? " | $catatan" : '')),
            ];
            notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => $props]);
            $rp = $tr['t'] !== null ? ' Rp ' . number_format($tr['t'] + $tr['m'], 0, ',', '.') . ' (transport ' . number_format($tr['t'], 0, ',', '.') . ' + makan ' . number_format($tr['m'], 0, ',', '.') . ')' : ' (tarif lembur karyawan ini belum diisi di HRIS)';
            out(['ok' => true, 'msg' => "Lembur disetujui: {$tr['tipe']}$rp."]);

        case 'lembur_ringkasan':
            if (!chk($k, 'Approver Lembur') && !chk($k, 'Akses Rekap Absen')) fail('Anda tidak punya akses melihat lembur.');
            $bln = p('bulan', substr(bulanLembur($today), 0, 7));
            if (!preg_match('/^(\d{4})-(\d{2})$/', $bln, $mm)) fail('Bulan tidak valid.');
            $label = sprintf('%s %s', $bln, BLN_ID[(int)$mm[2]]);
            // Bulan sebelum aplikasi (arsip Excel): belum ada opsi "Bulan Lembur", baca dari Payroll Lembur.
            $rows = $bln < substr(LEMBUR_MULAI, 0, 7) ? [] : query(DS_ABSENSI, ['filter' => ['property' => 'Bulan Lembur', 'select' => ['equals' => $label]], 'page_size' => 100]);
            if ($bln < substr(LEMBUR_MULAI, 0, 7)) {
                $ar = lemburArsip($bln);
                if (!$ar) out(['ok' => true, 'arsip' => true, 'bulan' => $bln, 'label' => $label, 'mulai' => "$bln-01", 'akhir' => date('Y-m-t', strtotime("$bln-01")), 'total' => 0, 'kali' => 0, 'status' => 'tidak ada data', 'catatan' => 'Belum ada rekap lembur untuk bulan ini.', 'rows' => []]);
            }
            if (!$rows && ($ar = $ar ?? lemburArsip($bln))) {
                out(['ok' => true, 'arsip' => true, 'bulan' => $bln, 'label' => $label, 'mulai' => $ar['mulai'], 'akhir' => $ar['akhir'], 'total' => $ar['total'], 'kali' => $ar['kali'], 'status' => $ar['status'], 'catatan' => $ar['catatan'], 'rows' => $ar['rows']]);
            }
            // ACC lewat centang "Disetujui Direktur" di Notion (tanpa Bulan Lembur): ikut periode tanggalnya.
            $y0 = (int)$mm[1]; $m0 = (int)$mm[2]; $py0 = $m0 === 1 ? $y0 - 1 : $y0; $pm0 = $m0 === 1 ? 12 : $m0 - 1;
            $ada = array_flip(array_column($rows, 'id'));
            foreach (query(DS_ABSENSI, ['filter' => ['and' => [
                ['property' => 'Disetujui Direktur', 'checkbox' => ['equals' => true]],
                ['property' => 'Tanggal', 'date' => ['on_or_after' => date('Y-m-d', strtotime(tutupBuku($py0, $pm0) . ' +1 day'))]],
                ['property' => 'Tanggal', 'date' => ['on_or_before' => tutupBuku($y0, $m0)]],
            ]], 'page_size' => 100]) as $x) {
                if (!isset($ada[$x['id']]) && sel($x, 'Bulan Lembur') === '') { $rows[] = $x; $ada[$x['id']] = 1; }
            }
            $per = [];
            foreach ($rows as $x) {
                $st = sel($x, 'Status Lembur');
                $nm = lemburOut($x)['nama'];
                $per[$nm] ??= ['nama' => $nm, 'Sore' => 0, 'Malam' => 0, 'Weekend' => 0, 'Lembur' => 0, 'transport' => 0, 'makan' => 0, 'total' => 0, 'diajukan' => 0, 'ditolak' => 0, 'est' => 0];
                if ($st === 'Disetujui') {
                    $tp = sel($x, 'Tipe Lembur');
                    if ($tp === 'Lembur' || $tp === '') $tp = 'Sore'; // Lembur Flat dibayar tarif Sore (sama seperti Excel rekap)
                    if (isset($per[$nm][$tp])) $per[$nm][$tp]++;
                    $per[$nm]['transport'] += (float)(num($x, 'Transport Lembur') ?? 0);
                    $per[$nm]['makan'] += (float)(num($x, 'Makan Lembur') ?? 0);
                    $per[$nm]['total'] += (float)(num($x, 'Nominal Lembur') ?? 0);
                } elseif ($st === 'Diajukan') {
                    $per[$nm]['diajukan']++;
                    // Proyeksi: perkiraan nominal bila disetujui (tipe otomatis dari tanggal & jam pulang).
                    $own = $x['properties']['Karyawan']['relation'][0]['id'] ?? '';
                    if ($own !== '') { try { $tr = tarifLembur($own, $x['properties']['Tanggal']['date']['start'] ?? $today, txt($x, 'Jam Keluar')); $per[$nm]['est'] += (float)($tr['t'] ?? 0) + (float)($tr['m'] ?? 0); } catch (Throwable $e) {} }
                }
                elseif ($st === 'Ditolak') $per[$nm]['ditolak']++;
            }
            $per = array_values($per);
            usort($per, fn($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['nama'], $b['nama']));
            $y = (int)$mm[1]; $mo = (int)$mm[2]; $py = $mo === 1 ? $y - 1 : $y; $pm = $mo === 1 ? 12 : $mo - 1;
            $mulai = date('Y-m-d', strtotime(tutupBuku($py, $pm) . ' +1 day'));
            foreach ($rows as $x) { $d = $x['properties']['Tanggal']['date']['start'] ?? ''; if ($d !== '' && $d < $mulai) $mulai = $d; }
            out(['ok' => true, 'bulan' => $bln, 'label' => $label, 'mulai' => $mulai, 'akhir' => tutupBuku($y, $mo), 'rows' => $per]);

        case 'lembur_xlsx':
        case 'lembur_notion':
            // Finalisasi (Simpan ke Notion) diblokir selama masih ada pengajuan lembur periode ini yang belum diputuskan Direktur.
            if (!isHrd($k) && !isDir($k)) fail('Khusus HRD / Direktur.');
            $bln = p('bulan', substr(bulanLembur($today), 0, 7));
            $d = rekapLemburData($bln);
            $ring = rekapLemburRingkas($d);
            $bin = rekapLemburXlsx($d);
            $fname = 'Rekap Lembur ' . $d['judul'] . ' (' . date('d-m-Y', strtotime($d['mulai'])) . ' sd ' . date('d-m-Y', strtotime($d['akhir'])) . ').xlsx';
            $xmime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            $tl = lemburMenunggu($d);
            $info = ['ok' => true, 'judul' => $d['judul'], 'mulai' => $d['mulai'], 'akhir' => $d['akhir'], 'total' => $ring['total'], 'kali' => $ring['kali'],
                'belum' => $ring['belum'], 'tunggu' => count($tl), 'tunggu_list' => $tl, 'nama' => $fname];
            if ($action === 'lembur_notion' && $tl) {
                out(['ok' => false, 'blokir' => 1, 'tunggu_list' => $tl, 'judul' => $d['judul'],
                    'msg' => 'Finalisasi belum bisa diproses: masih ada ' . count($tl) . ' pengajuan lembur periode ' . $d['judul'] . ' yang belum di-approve / ditolak Pak Richard. Tanyakan ke Pak Richard dulu, lalu ulangi Simpan ke Notion.']);
            }
            if ($action === 'lembur_xlsx') {
                $fid = simpanFile($bin, $fname, $xmime, 1800, 'rekap');
                out($info + ['url' => fileUrl($fid)]);
            }
            $pl = payrollLemburDs();
            $judul = 'Payroll Lembur ' . $d['judul'];
            $ex = notion('POST', '/v1/data_sources/' . $pl . '/query', ['filter' => ['property' => 'Nama', 'title' => ['equals' => $judul]], 'page_size' => 1]);
            $old = $ex['results'][0] ?? null;
            if ($old && sel($old, 'Status') === 'Final') fail("$judul sudah berstatus Final di Notion. Ubah Status ke Draft dulu bila ingin diperbarui.");
            $up = notionUpload($bin, $fname, $xmime);
            $props = [
                'Nama' => ['title' => [['text' => ['content' => $judul]]]],
                'Periode' => ['date' => ['start' => $d['mulai'], 'end' => $d['akhir']]],
                'Total Lembur' => ['number' => round($ring['total'])],
                'Jumlah Lembur (kali)' => ['number' => $ring['kali']],
                'Belum Dicek' => ['number' => $ring['belum']],
                'Menunggu ACC' => ['number' => $ring['tunggu']],
                'File Rekap' => ['files' => [['type' => 'file_upload', 'file_upload' => ['id' => $up], 'name' => $fname]]],
                'Diperbarui' => rt('Dari aplikasi oleh ' . $nama . ', ' . date('d/m/Y H:i')),
            ];
            if ($old) { notion('PATCH', '/v1/pages/' . $old['id'], ['properties' => $props]); $page = $old; }
            else { $props['Status'] = ['select' => ['name' => 'Draft']]; $page = notion('POST', '/v1/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => $pl], 'properties' => $props]); }
            out($info + ['notion' => $page['url'] ?? ('https://www.notion.so/' . str_replace('-', '', $page['id'])), 'baru' => $old ? 0 : 1,
                'msg' => ($old ? 'Diperbarui: ' : 'Tersimpan: ') . $judul . ' (Draft) di Notion.']);

        case 'rekap':
            if (!chk($k, 'Akses Rekap Absen') && !chk($k, 'Approver Lembur')) fail('Anda tidak punya akses rekap.');
            $tgl = p('tgl', $today);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) $tgl = $today;
            $rows = query(DS_ABSENSI, ['filter' => ['property' => 'Tanggal', 'date' => ['equals' => $tgl]], 'page_size' => 100]);
            out(['ok' => true, 'tgl' => $tgl, 'rows' => array_map(fn($x) => rowOut($x, true), $rows), 'cuti' => cutiPadaTanggal($tgl, $tgl)]);

        /* ---------- Cuti: saldo, pengajuan saya, persetujuan ---------- */
        case 'cuti_saya':
            $rows = notion('POST', '/v1/data_sources/' . DS_CUTI . '/query', [
                'filter' => ['property' => 'Karyawan', 'relation' => ['contains' => $kid]],
                'sorts' => [['property' => 'Tanggal Cuti', 'direction' => 'descending']],
                'page_size' => 30,
            ]);
            $sd = isDir($k) ? null : saldoCuti($k); if ($sd) syncSisaCuti($k, $sd);
            // Riwayat izin/sakit/cuti tahun berjalan: rekap absen (Status Kehadiran) + pengajuan yang disetujui.
            $th = (int)date('Y'); $riw = [];
            try {
                $abs = query(DS_ABSENSI, ['filter' => ['and' => [
                    ['property' => 'Karyawan', 'relation' => ['contains' => $kid]],
                    ['or' => [['property' => 'Status Kehadiran', 'select' => ['equals' => 'Cuti']], ['property' => 'Status Kehadiran', 'select' => ['equals' => 'Izin']], ['property' => 'Status Kehadiran', 'select' => ['equals' => 'Sakit']]]],
                    ['property' => 'Tanggal', 'date' => ['on_or_after' => "$th-01-01"]],
                    ['property' => 'Tanggal', 'date' => ['on_or_before' => "$th-12-31"]],
                ]], 'page_size' => 100]);
                foreach ($abs as $x) {
                    $t = substr($x['properties']['Tanggal']['date']['start'] ?? '', 0, 10); if ($t === '') continue;
                    $cat = txt($x, 'Catatan'); $j = sel($x, 'Status Kehadiran');
                    if (preg_match('/duka/i', $cat)) $j = 'Cuti Duka';
                    $riw[$t] = ['t' => $t, 'jenis' => $j, 'ket' => trim(preg_replace('/\s*\(mesin finger\)|Hari libur;?\s*/i', '', $cat))];
                }
                foreach ($rows['results'] ?? [] as $x) {
                    $c = cutiOut($x); if ($c['st'] !== 'Disetujui' || $c['mulai'] === '') continue;
                    foreach (hariKerjaList($c['mulai'], $c['selesai']) as $t => $w) if ((int)substr($t, 0, 4) === $th) $riw[$t] = ['t' => $t, 'jenis' => $c['jenis'], 'ket' => $c['alasan']];
                }
            } catch (Throwable $e) { error_log('riwayat cuti: ' . $e->getMessage()); }
            ksort($riw);
            out(['ok' => true, 'saldo' => $sd, 'rows' => array_map('cutiOut', $rows['results'] ?? []), 'riwayat' => array_values($riw), 'tahunRiwayat' => $th]);

        case 'cuti_batal':
            try { $row = notion('GET', '/v1/pages/' . p('row')); } catch (NotFound $e) { fail('Pengajuan tidak ditemukan.'); }
            if (nid($row['parent']['data_source_id'] ?? '') !== nid(DS_CUTI)) fail('Pengajuan tidak ditemukan.');
            $c = cutiOut($row);
            if (nid($c['id']) !== nid($kid)) fail('Pengajuan ini bukan milik Anda.');
            if ($c['st'] !== 'Diajukan' && $c['st'] !== '') fail('Pengajuan sudah diputuskan, hubungi HRD.');
            notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => ['Status Approval' => ['select' => ['name' => 'Dibatalkan']]]]);
            out(['ok' => true, 'msg' => "Pengajuan {$c['jenis']} dibatalkan."]);

        case 'cuti_list':
            if (!isHrd($k) && !isDir($k)) fail('Anda tidak punya akses persetujuan cuti.');
            $pend = query(DS_CUTI, ['filter' => ['property' => 'Status Approval', 'select' => ['equals' => 'Diajukan']],
                'sorts' => [['property' => 'Tanggal Cuti', 'direction' => 'ascending']], 'page_size' => 100]);
            $done = notion('POST', '/v1/data_sources/' . DS_CUTI . '/query', [
                'filter' => ['and' => [
                    ['or' => [
                        ['property' => 'Status Approval', 'select' => ['equals' => 'Disetujui']],
                        ['property' => 'Status Approval', 'select' => ['equals' => 'Ditolak']],
                    ]],
                    ['timestamp' => 'last_edited_time', 'last_edited_time' => ['on_or_after' => date('Y-m-d', strtotime('-30 days'))]],
                ]],
                'sorts' => [['timestamp' => 'last_edited_time', 'direction' => 'descending']], 'page_size' => 40,
            ]);
            $saldo = [];
            try {
                $pk = pemakaianCuti(null); $th = (int)date('Y');
                foreach (query(DS_KARYAWAN, ['filter' => ['property' => 'Aktif', 'checkbox' => ['equals' => true]], 'page_size' => 100]) as $e) {
                    if (chk($e, 'Approver Lembur')) continue; // Direktur
                    $nm = txt($e, 'Nama Lengkap') ?: txt($e, 'Nama'); if ($nm === '') continue;
                    $sd = saldoDari($e, $pk[nid($e['id'])] ?? [], $th);
                    syncSisaCuti($e, $sd);
                    $saldo[] = ['nama' => $nm] + $sd;
                }
                usort($saldo, fn($a, $b) => strcmp($a['nama'], $b['nama']));
            } catch (Throwable $e) { error_log('saldo semua: ' . $e->getMessage()); }
            out(['ok' => true, 'me' => $kid, 'pending' => array_map('cutiOut', $pend), 'done' => array_map('cutiOut', $done['results'] ?? []), 'saldo' => $saldo]);

        case 'cuti_putus':
            if (!isHrd($k) && !isDir($k)) fail('Anda tidak punya akses persetujuan cuti.');
            try { $row = notion('GET', '/v1/pages/' . p('row')); } catch (NotFound $e) { fail('Pengajuan cuti tidak ditemukan.'); }
            if (nid($row['parent']['data_source_id'] ?? '') !== nid(DS_CUTI)) fail('Pengajuan cuti tidak ditemukan.');
            $c = cutiOut($row);
            if (nid($c['id']) === nid($kid)) fail('Cuti Anda sendiri harus disetujui orang lain.');
            if ($c['st'] !== 'Diajukan' && $c['st'] !== '') fail('Pengajuan ini sudah diputuskan (' . $c['st'] . ').');
            $kep = p('keputusan');
            if (!in_array($kep, ['setuju', 'tolak'], true)) fail('Keputusan tidak dikenal.');
            $st = $kep === 'setuju' ? 'Disetujui' : 'Ditolak';
            $catatan = clean(p('catatan'), 150);
            $props = ['Status Approval' => ['select' => ['name' => $st]]];
            $sch = dsSchema(DS_CUTI);
            $note = "$st oleh $nama, " . date('d/m/Y H:i') . ' via App' . ($catatan !== '' ? " | $catatan" : '');
            if (($sch['Disetujui Oleh']['type'] ?? '') === 'rich_text') {
                $props['Disetujui Oleh'] = rt("$nama, " . date('d/m/Y H:i') . ' via App');
                if ($catatan !== '' && ($sch['Catatan Atasan']['type'] ?? '') === 'rich_text') $props['Catatan Atasan'] = rt($catatan);
            } else {
                foreach (['Catatan Approval', 'Catatan Atasan', 'Catatan'] as $nm) {
                    if (($sch[$nm]['type'] ?? '') === 'rich_text') { $props[$nm] = rt($note); break; }
                }
            }
            notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => $props]);
            if ($st === 'Disetujui') { try { $e = notion('GET', '/v1/pages/' . $c['id']); syncSisaCuti($e, saldoCuti($e)); } catch (Throwable $ex) { error_log('sync sisa: ' . $ex->getMessage()); } }
            out(['ok' => true, 'msg' => "{$c['jenis']} {$c['nama']} $st."]);

        /* ---------- Slip gaji (wajib ketik ulang PIN) ---------- */
        case 'gaji':
            if (!hash_equals(txt($k, 'PIN Absen'), p('pin2'))) { pinFail($kid); fail('PIN salah.'); }
            $pd = dsPayroll();
            $sch = dsSchema($pd['id']);
            $rows = query($pd['id'], ['filter' => ['property' => $pd['rel'], 'relation' => ['contains' => $kid]], 'page_size' => 100]);
            $slip = [];
            $pakaiLayout = isset($sch['GAJI BERSIH DITERIMA']);
            foreach ($rows as $x) {
                if ($pakaiLayout) {
                    $P = $x['properties'];
                    $st = anyVal($P['Status Pembayaran'] ?? []);
                    if (!in_array($st, ['Final', 'Dibayar'], true)) continue;
                    $items = [];
                    foreach (SLIP_LAYOUT as $g => $cols) foreach ($cols as $c) {
                        if (!isset($P[$c])) continue;
                        $vt = anyVal($P[$c]);
                        if ($vt === '' || (in_array($g, ['pendapatan', 'potongan'], true) && preg_match('/^Rp\s*0$/', $vt))) continue;
                        $items[] = ['n' => $c, 'g' => $g, 'vt' => $vt, 'v' => anyNum($P[$c])];
                    }
                    $tgl = substr(anyVal($P['Akhir Periode'] ?? []), -10) ?: (substr(anyVal($P['Tanggal Dibayar'] ?? []), 0, 10) ?: substr($x['created_time'] ?? '', 0, 10));
                    $slip[] = ['label' => anyVal($P['Periode Gaji'] ?? []) ?: anyVal($P['Slip Payroll'] ?? []), 'tgl' => $tgl, 'status' => $st, 'items' => $items,
                        'files' => [], 'catatan' => anyVal($P['Keterangan Slip'] ?? [])];
                    continue;
                }
                $label = ''; $tgl = ''; $status = ''; $items = []; $files = [];
                foreach ($x['properties'] as $name => $pp) {
                    $t = $pp['type'] ?? '';
                    if ($t === 'title') { $label = anyVal($pp); continue; }
                    if ($t === 'date' && $tgl === '') { $tgl = $pp['date']['start'] ?? ''; continue; }
                    if (($t === 'select' || $t === 'status') && preg_match('/status/i', $name)) { $status = anyVal($pp); continue; }
                    if ($t === 'select' && preg_match('/periode|bulan/i', $name) && anyVal($pp) !== '') { $label = anyVal($pp) . ($label !== '' ? " · $label" : ''); continue; }
                    if ($t === 'files') {
                        foreach (($pp['files'] ?? []) as $f) { $u = $f['file']['url'] ?? $f['external']['url'] ?? ''; if ($u !== '') $files[] = ['n' => $f['name'] ?? 'Slip', 'u' => $u]; }
                        continue;
                    }
                    $v = anyNum($pp);
                    if ($v === null || (float)$v == 0.0) continue;
                    $items[] = ['n' => $name, 'v' => (float)$v, 'g' => slipGrup($name, (float)$v)];
                }
                if (preg_match('/draft|konsep|belum/i', $status)) continue;
                if ($tgl === '') $tgl = substr($x['created_time'] ?? '', 0, 10);
                usort($items, fn($a, $b) => strcmp($a['g'], $b['g']) ?: strnatcasecmp($a['n'], $b['n']));
                $slip[] = ['label' => $label, 'tgl' => $tgl, 'status' => $status, 'items' => $items, 'files' => $files];
            }
            usort($slip, fn($a, $b) => strcmp($b['tgl'], $a['tgl']));
            out(['ok' => true, 'nama' => $nama, 'jabatan' => txt($k, 'Jabatan'), 'sumber' => $pd['title'] ?? 'Payroll', 'rows' => array_slice($slip, 0, 24)]);

        case 'ganti_pin':
            $baru = p('baru');
            if (!preg_match('/^\d{6}$/', $baru)) fail('PIN baru harus 6 digit angka.');
            if (preg_match('/^(\d)\1{5}$/', $baru) || in_array($baru, ['123456', '654321', '012345'], true)) fail('PIN terlalu mudah ditebak. Pilih angka lain.');
            if ($baru === p('pin')) fail('PIN baru sama dengan PIN lama.');
            $tipe = dsSchema(DS_KARYAWAN)['PIN Absen']['type'] ?? 'rich_text';
            notion('PATCH', "/v1/pages/$kid", ['properties' => ['PIN Absen' => $tipe === 'title' ? ['title' => [['text' => ['content' => $baru]]]] : rt($baru)]]);
            out(['ok' => true, 'msg' => 'PIN berhasil diganti. Gunakan PIN baru saat login berikutnya.']);

        /* ---------- Profil karyawan & permintaan ubah data ---------- */
        case 'profil':
            $sch = dsSchema(DS_KARYAWAN);
            $fields = [];
            foreach ($sch as $name => $s) {
                if (!profilTampil($name, $s['type'])) continue;
                $fields[] = ['n' => $name, 'v' => isset($k['properties'][$name]) ? anyVal($k['properties'][$name]) : '', 't' => $s['type'],
                    'e' => profilBisaUbah($name, $s['type']) ? 1 : 0, 'o' => $s['opts'] ?? []];
            }
            usort($fields, fn($a, $b) => profilUrut($a['n']) <=> profilUrut($b['n']) ?: strnatcasecmp($a['n'], $b['n']));
            $req = array_values(array_filter(jget('ubah_data.json'), fn($r) => nid($r['kid']) === nid($kid)));
            out(['ok' => true, 'fields' => $fields, 'req' => array_slice(array_reverse($req), 0, 10), 'saldo' => isDir($k) ? null : saldoCuti($k)]);

        /* ---------- Koreksi absen (lupa absen datang / lupa absen pulang), disetujui HRD (Vania) ---------- */
        case 'koreksi_ajukan':
            if (isDir($k)) fail('Akun Direktur tidak perlu absen.');
            $tgl = p('tgl'); $jenis = p('jenis'); $jam = p('jam'); $alasan = clean(p('alasan'), 200);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl) || $tgl > $today) fail('Tanggal tidak valid (tidak boleh tanggal yang akan datang).');
            if ($tgl < date('Y-m-d', strtotime('-31 days'))) fail('Koreksi hanya bisa diajukan maksimal 31 hari ke belakang. Hubungi HRD.');
            if (!in_array($jenis, ['masuk', 'pulang'], true)) fail('Pilih jenis koreksi.');
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jam)) fail('Jam tidak valid (format JJ:MM).');
            if ($tgl === $today && $jam > date('H:i')) fail('Jam koreksi tidak boleh melewati jam sekarang.');
            if (mb_strlen($alasan) < 5) fail('Tulis alasan koreksi (mis. lupa absen karena langsung rapat).');
            $all = jget('koreksi_absen.json');
            foreach ($all as $r) if (nid($r['kid']) === nid($kid) && $r['tgl'] === $tgl && $r['jenis'] === $jenis && $r['st'] === 'Diajukan') fail('Koreksi untuk tanggal & jenis ini masih menunggu HRD.');
            $row = dayRow($kid, $tgl);
            $lama = $row ? txt($row, $jenis === 'masuk' ? 'Jam Masuk' : 'Jam Keluar') : '';
            $baru = ['id' => bin2hex(random_bytes(6)), 'kid' => $kid, 'nama' => $nama, 'tgl' => $tgl, 'jenis' => $jenis, 'jam' => $jam, 'lama' => $lama,
                'alasan' => $alasan, 'st' => 'Diajukan', 'at' => date('Y-m-d H:i'), 'oleh' => '', 'putus_at' => '', 'catatan' => ''];
            $baru['npid'] = logKoreksiNotion($baru);
            $all[] = $baru;
            jput('koreksi_absen.json', array_slice($all, -1000));
            out(['ok' => true, 'msg' => 'Pengajuan koreksi absen terkirim ke HRD.']);

        case 'koreksi_saya':
            $mine = array_values(array_filter(jget('koreksi_absen.json'), fn($r) => nid($r['kid']) === nid($kid)));
            $boleh = (isHrd($k) && !isDir($k)) || isDir($k);
            $pend = 0;
            if ($boleh) foreach (jget('koreksi_absen.json') as $r) if ($r['st'] === 'Diajukan' && bolehPutusKoreksi($k, $kid, $r)) $pend++;
            $thn = date('Y'); $jml = count(array_filter($mine, fn($r) => $r['st'] === 'Disetujui' && str_starts_with($r['tgl'], $thn)));
            out(['ok' => true, 'jumlah' => $jml, 'tahun' => $thn, 'rows' => array_slice(array_reverse($mine), 0, 20), 'approver' => (isHrd($k) && !isDir($k)) ? 1 : 0, 'pending' => $pend]);

        case 'koreksi_list':
            $all = jget('koreksi_absen.json');
            if (!pantauKoreksi($k)) out(['ok' => true, 'boleh' => 0, 'pending' => [], 'done' => []]);
            $pend = array_values(array_map(function ($r) use ($k, $kid) { $r['aksi'] = bolehPutusKoreksi($k, $kid, $r) ? 1 : 0; return $r; }, array_filter($all, fn($r) => $r['st'] === 'Diajukan')));
            $done = array_slice(array_reverse(array_values(array_filter($all, fn($r) => $r['st'] !== 'Diajukan'))), 0, 50);
            $thn = date('Y'); $per = [];
            foreach ($all as $r) if ($r['st'] === 'Disetujui' && str_starts_with($r['tgl'], $thn)) { $per[$r['nama']] ??= ['nama' => $r['nama'], 'masuk' => 0, 'pulang' => 0]; $per[$r['nama']][$r['jenis']]++; }
            usort($per, fn($a, $b) => ($b['masuk'] + $b['pulang']) <=> ($a['masuk'] + $a['pulang']) ?: strcmp($a['nama'], $b['nama']));
            out(['ok' => true, 'boleh' => 1, 'pending' => $pend, 'done' => $done, 'rekap' => array_values($per), 'tahun' => $thn, 'approver' => (isHrd($k) && !isDir($k)) ? 1 : 0]);

        case 'koreksi_putus':
            $all = jget('koreksi_absen.json'); $i = null;
            foreach ($all as $j => $r) if ($r['id'] === p('rid')) $i = $j;
            if ($i === null) fail('Pengajuan tidak ditemukan.');
            $r = $all[$i];
            if ($r['st'] !== 'Diajukan') fail('Pengajuan ini sudah diputuskan.');
            if (!bolehPutusKoreksi($k, $kid, $r)) fail('Koreksi absen hanya bisa disetujui HRD.');
            $cat = clean(p('catatan'), 150);
            if (p('keputusan') === 'setuju') {
                $row = dayRow($r['kid'], $r['tgl']);
                $logK = date('Y-m-d H:i') . " KOREKSI " . strtoupper($r['jenis']) . " {$r['jam']} disetujui $nama: {$r['alasan']}";
                $props = [];
                if ($r['jenis'] === 'masuk') {
                    [$hh, $mm] = array_map('intval', explode(':', $r['jam']));
                    $libur = (int)date('N', strtotime($r['tgl'])) >= 6 || in_array($r['tgl'], LIBUR, true);
                    $props['Jam Masuk'] = rt($r['jam']);
                    $props['Terlambat (menit)'] = ['number' => $libur ? 0 : max(0, $hh * 60 + $mm - (int)($CFG['jam_masuk_menit'] ?? 480))];
                } else $props['Jam Keluar'] = rt($r['jam']);
                if ($row) {
                    $old = txt($row, 'Log Absen');
                    $props['Log Absen'] = rt(($old !== '' ? "$old | " : '') . $logK);
                    if (sel($row, 'Status Kehadiran') === '') $props['Status Kehadiran'] = ['select' => ['name' => 'Hadir']];
                    notion('PATCH', '/v1/pages/' . $row['id'], ['properties' => $props]);
                } else {
                    $props += [
                        'Judul' => ['title' => [['text' => ['content' => "{$r['nama']} - {$r['tgl']}"]]]],
                        'Tanggal' => ['date' => ['start' => $r['tgl']]],
                        'Karyawan' => ['relation' => [['id' => $r['kid']]]],
                        'Status Kehadiran' => ['select' => ['name' => 'Hadir']],
                        'Keterangan Lokasi' => rt('Koreksi absen (disetujui HRD)'),
                        'Log Absen' => rt($logK),
                    ];
                    notion('POST', '/v1/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => DS_ABSENSI], 'properties' => $props]);
                }
                $all[$i]['st'] = 'Disetujui';
            } else $all[$i]['st'] = 'Ditolak';
            $all[$i]['oleh'] = $nama; $all[$i]['putus_at'] = date('Y-m-d H:i'); $all[$i]['catatan'] = $cat;
            $all[$i]['npid'] = logKoreksiNotion($all[$i]);
            jput('koreksi_absen.json', $all);
            out(['ok' => true, 'msg' => "Koreksi absen {$r['nama']} " . strtolower($all[$i]['st']) . '.']);

        case 'ubah_ajukan':
            $field = p('field'); $nilai = clean(p('nilai'), 300); $alasan = clean(p('alasan'), 200);
            $sch = dsSchema(DS_KARYAWAN);
            if (!isset($sch[$field]) || !profilTampil($field, $sch[$field]['type']) || !profilBisaUbah($field, $sch[$field]['type'])) fail('Data ini tidak bisa diubah lewat aplikasi. Hubungi HRD.');
            if ($nilai === '') fail('Isi data yang baru.');
            $err = cekNilai($sch[$field], $nilai); if ($err) fail($err);
            $all = jget('ubah_data.json');
            foreach ($all as $r) if (nid($r['kid']) === nid($kid) && $r['field'] === $field && $r['st'] === 'Diajukan') fail('Permintaan untuk data ini masih menunggu HRD.');
            $lama = isset($k['properties'][$field]) ? anyVal($k['properties'][$field]) : '';
            $all[] = ['id' => bin2hex(random_bytes(6)), 'kid' => $kid, 'nama' => $nama, 'field' => $field, 'lama' => $lama, 'baru' => $nilai,
                'alasan' => $alasan, 'st' => 'Diajukan', 'at' => date('Y-m-d H:i'), 'oleh' => '', 'putus_at' => ''];
            jput('ubah_data.json', array_slice($all, -500));
            out(['ok' => true, 'msg' => "Permintaan ubah \"$field\" terkirim ke HRD."]);

        case 'ubah_list':
            if (!isHrd($k) && !isDir($k)) fail('Khusus HRD.');
            $all = jget('ubah_data.json');
            $pend = array_values(array_filter($all, fn($r) => $r['st'] === 'Diajukan'));
            $done = array_slice(array_reverse(array_values(array_filter($all, fn($r) => $r['st'] !== 'Diajukan'))), 0, 15);
            // Pengingat: kolom tanggal kontrak / masa berlaku di database Karyawan yang habis <= 60 hari lagi.
            $sch = dsSchema(DS_KARYAWAN);
            $kol = array_keys(array_filter($sch, fn($s, $n) => in_array($s['type'], ['date', 'formula'], true) && preg_match('/kontrak|berakhir|habis|berlaku|expired|masa/i', $n), ARRAY_FILTER_USE_BOTH));
            $ingat = [];
            if ($kol) {
                $ks = query(DS_KARYAWAN, ['filter' => ['property' => 'Aktif', 'checkbox' => ['equals' => true]], 'page_size' => 100]);
                $batas = date('Y-m-d', strtotime('+60 days'));
                foreach ($ks as $x) foreach ($kol as $c) {
                    $v = substr(anyVal($x['properties'][$c] ?? []), -10);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && $v <= $batas && $v >= date('Y-m-d', strtotime('-30 days'))) {
                        $ingat[] = ['nama' => txt($x, 'Nama Lengkap'), 'kol' => $c, 'tgl' => $v, 'lewat' => $v < $today ? 1 : 0];
                    }
                }
                usort($ingat, fn($a, $b) => strcmp($a['tgl'], $b['tgl']));
            }
            out(['ok' => true, 'pending' => $pend, 'done' => $done, 'ingat' => $ingat, 'kolom' => $kol]);

        case 'ubah_putus':
            if (!isHrd($k) && !isDir($k)) fail('Khusus HRD.');
            $all = jget('ubah_data.json'); $i = null;
            foreach ($all as $j => $r) if ($r['id'] === p('rid')) $i = $j;
            if ($i === null) fail('Permintaan tidak ditemukan.');
            $r = $all[$i];
            if ($r['st'] !== 'Diajukan') fail('Permintaan ini sudah diputuskan.');
            if (nid($r['kid']) === nid($kid)) fail('Permintaan Anda sendiri harus diputuskan HRD lain.');
            if (p('keputusan') === 'setuju') {
                $sch = dsSchema(DS_KARYAWAN);
                if (!isset($sch[$r['field']])) fail('Kolom "' . $r['field'] . '" sudah tidak ada di Notion.');
                notion('PATCH', '/v1/pages/' . $r['kid'], ['properties' => [$r['field'] => nilaiNotion($sch[$r['field']]['type'], $r['baru'])]]);
                $all[$i]['st'] = 'Disetujui';
            } else $all[$i]['st'] = 'Ditolak';
            $all[$i]['oleh'] = $nama; $all[$i]['putus_at'] = date('Y-m-d H:i');
            jput('ubah_data.json', $all);
            out(['ok' => true, 'msg' => "Permintaan {$r['nama']} ({$r['field']}) " . strtolower($all[$i]['st']) . '.']);

        /* ---------- Pengumuman HRD ---------- */
        case 'info_list':
            hutCek(); // pengumuman ulang tahun otomatis (sekali per hari mulai 01:00)
            rayaCek(); // ucapan hari raya otomatis (mulai 01:00, tayang 2 hari)
            $all = array_values(array_filter(jget('pengumuman.json'), fn($x) => ($x['sampai'] ?? '') === '' || $x['sampai'] >= $today));
            // Urutan: kartu hari raya, kartu ulang tahun, lalu pengumuman buatan HRD; masing-masing terbaru di atas.
            $urut = fn($x) => !empty($x['raya']) ? 0 : (str_starts_with($x['key'] ?? '', 'hut-') ? 1 : 2);
            usort($all, fn($a, $b) => [$urut($a), $b['at']] <=> [$urut($b), $a['at']]);
            $all = array_map(function ($x) { if (!empty($x['lamp']['fid'])) $x['lamp']['url'] = fileUrl($x['lamp']['fid']); unset($x['lamp']['fid']); return $x; }, array_slice($all, 0, 10));
            out(['ok' => true, 'rows' => $all, 'boleh' => (isHrd($k) || isDir($k)) ? 1 : 0]);

        case 'info_tambah':
            if (!isHrd($k) && !isDir($k)) fail('Khusus HRD / Direktur.');
            $judul = clean(p('judul'), 80); $isi = trim(mb_substr(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', p('isi')), 0, 1000));
            $sampai = p('sampai');
            if (mb_strlen($judul) < 3) fail('Isi judul pengumuman.');
            if ($sampai !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) fail('Tanggal tampil sampai tidak valid.');
            $lamp = null;
            $fdata = $_POST['fdata'] ?? '';
            if ($fdata !== '') {
                $bin = base64_decode($fdata, true);
                if ($bin === false || $bin === '') fail('Lampiran rusak, coba pilih ulang filenya.');
                if (strlen($bin) > 8 * 1024 * 1024) fail('Lampiran maksimal 8 MB.');
                $fname = mb_substr(trim(preg_replace('#[\\\\/:*?"<>|\x00-\x1F]+#u', '_', p('fname'))), 0, 90) ?: 'lampiran';
                $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
                $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bin) ?: 'application/octet-stream';
                $ok = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
                    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel'];
                if (!isset($ok[$ext])) fail('Lampiran harus PDF, foto (JPG/PNG), Word, Excel, atau PowerPoint.');
                $isOffice = in_array($ext, ['docx', 'xlsx', 'pptx'], true) ? in_array($mime, ['application/zip', $ok[$ext], 'application/octet-stream'], true)
                    : (in_array($ext, ['doc', 'xls'], true) ? in_array($mime, ['application/x-ole-storage', 'application/CDFV2', $ok[$ext], 'application/octet-stream', 'application/vnd.ms-office'], true) : $mime === $ok[$ext]);
                if (!$isOffice) fail('Isi file tidak sesuai dengan jenisnya (.' . $ext . ').');
                $fid = simpanFile($bin, $fname, $ok[$ext], 0, 'info');
                $lamp = ['fid' => $fid, 'nama' => $fname, 'size' => strlen($bin), 'ext' => $ext];
            }
            $all = jget('pengumuman.json');
            $all[] = ['id' => bin2hex(random_bytes(6)), 'judul' => $judul, 'isi' => $isi, 'sampai' => $sampai, 'oleh' => $nama, 'at' => date('Y-m-d H:i'), 'lamp' => $lamp];
            jput('pengumuman.json', array_slice($all, -100));
            out(['ok' => true, 'msg' => 'Pengumuman dipasang.']);

        case 'info_hapus':
            if (!isHrd($k) && !isDir($k)) fail('Khusus HRD / Direktur.');
            $all = jget('pengumuman.json');
            foreach ($all as $x) if ($x['id'] === p('iid') && !empty($x['lamp']['fid'])) hapusFile($x['lamp']['fid']);
            jput('pengumuman.json', array_values(array_filter($all, fn($x) => $x['id'] !== p('iid'))));
            out(['ok' => true, 'msg' => 'Pengumuman dihapus.']);

        /* ---------- Rekap bulanan (Direktur & HRD) ---------- */
        case 'rekap_bulan':
            if (!isHrd($k) && !isDir($k)) fail('Anda tidak punya akses rekap.');
            $bln = p('bulan', substr($today, 0, 7));
            if (!preg_match('/^\d{4}-\d{2}$/', $bln)) fail('Bulan tidak valid.');
            $a = "$bln-01"; $b = date('Y-m-t', strtotime($a));
            $hk = $a > $today ? 0 : hariKerja($a, min($b, $today));
            $rows = query(DS_ABSENSI, ['filter' => ['and' => [
                ['property' => 'Tanggal', 'date' => ['on_or_after' => $a]],
                ['property' => 'Tanggal', 'date' => ['on_or_before' => $b]],
            ]], 'page_size' => 100]);
            $per = []; $adaTgl = [];
            foreach ($rows as $x) {
                $o = rowOut($x, true); $id = nid($o['id']); if ($id === '') continue;
                $per[$id] ??= ['id' => $o['id'], 'hadir' => 0, 'telat' => 0, 'mTelat' => 0, 'luar' => 0, 'tanpaPulang' => 0, 'izin' => 0, 'nIzin' => 0, 'nCuti' => 0, 'nSakit' => 0, 'lembur' => 0, 'nLembur' => 0, 'menit' => 0];
                $q = &$per[$id];
                if ($o['m'] !== '') {
                    $q['hadir']++;
                    if ((int)$o['tl'] > 0) { $q['telat']++; $q['mTelat'] += (int)$o['tl']; }
                    if (stripos($o['l'], 'LUAR') !== false) $q['luar']++;
                    if ($o['k'] === '' && $o['t'] < $today) $q['tanpaPulang']++;
                    if ($o['k'] !== '' && preg_match('/^(\d{1,2}):(\d{2})/', $o['m'], $m1) && preg_match('/^(\d{1,2}):(\d{2})/', $o['k'], $m2)) {
                        $d = ($m2[1] * 60 + $m2[2]) - ($m1[1] * 60 + $m1[2]); if ($d < 0) $d += 1440; $q['menit'] += $d;
                    }
                } elseif ($o['s'] !== '' && $o['s'] !== 'Hadir') { $q['izin']++; $q[jenisKey($o['s'])]++; $adaTgl[$id][substr($o['t'], 0, 10)] = 1; }
                if ($o['m'] !== '') $adaTgl[$id][substr($o['t'], 0, 10)] = 1;
                if ($o['st'] === 'Disetujui') { $q['lembur']++; $q['nLembur'] += (float)($o['nm'] !== '' ? $o['nm'] : 0); }
                unset($q);
            }
            // Izin/cuti/sakit yang DISETUJUI di database Cuti pada hari tanpa absen: ikut dihitung.
            foreach (cutiPadaTanggal($a, min($b, $today)) as $id => $ds) {
                foreach ($ds as $t => $j) {
                    if (isset($adaTgl[$id][$t]) || !hariKerjaList($t, $t)) continue;
                    $per[$id] ??= ['id' => $id, 'hadir' => 0, 'telat' => 0, 'mTelat' => 0, 'luar' => 0, 'tanpaPulang' => 0, 'izin' => 0, 'nIzin' => 0, 'nCuti' => 0, 'nSakit' => 0, 'lembur' => 0, 'nLembur' => 0, 'menit' => 0];
                    $per[$id]['izin']++; $per[$id][jenisKey($j)]++;
                }
            }
            $ar = lemburArsip($bln);
            out(['ok' => true, 'bulan' => $bln, 'mulai' => $a, 'akhir' => $b, 'hariKerja' => $hk, 'rows' => array_values($per),
                'lemburArsip' => $ar ? ['total' => $ar['total'], 'kali' => $ar['kali'], 'rows' => $ar['rows']] : null]);

        default:
            fail('Aksi tidak dikenal.');
    }
} catch (NotionBusy $e) {
    error_log('[absensi-sk] 429 ' . p('action'));
    fail($e->getMessage());
} catch (Throwable $e) {
    error_log('[absensi-sk] ' . $e->getMessage());
    fail('Server sedang bermasalah, coba lagi. (' . mb_substr($e->getMessage(), 0, 120) . ')');
}

/** Upload file ke Notion (single part) dan kembalikan file_upload id. */
function notionUpload(string $bin, string $fname, string $mime): string {
    global $CFG;
    $u = notion('POST', '/v1/file_uploads', ['mode' => 'single_part', 'filename' => $fname, 'content_type' => $mime]);
    $base = $CFG['notion_base'] ?? 'https://api.notion.com';
    $tmp = tempnam(sys_get_temp_dir(), 'skup');
    file_put_contents($tmp, $bin);
    $ch = curl_init($base . '/v1/file_uploads/' . $u['id'] . '/send');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $CFG['notion_token'], 'Notion-Version: ' . NOTION_VERSION],
        CURLOPT_POSTFIELDS => ['file' => new CURLFile($tmp, $mime, $fname)],
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    @unlink($tmp);
    if ($code >= 400 || $res === false) throw new RuntimeException('Upload lampiran gagal (' . $code . ')');
    return $u['id'];
}

/* ---------------- Profil: kolom yang tampil & yang boleh diminta ubah ---------------- */
function profilTampil(string $name, string $type): bool {
    if (in_array($type, ['relation', 'files', 'people', 'checkbox', 'button', 'created_by', 'last_edited_by', 'created_time', 'last_edited_time', 'verification', 'unique_id'], true)) return false;
    if (preg_match('/^(pin|lembur\s|hut\s)|pin absen|approver|akses|lembur flat|token|password|kategori ter|sisa cuti|jatah cuti|terpakai/i', $name)) return false;
    return true;
}
function profilBisaUbah(string $name, string $type): bool {
    if (!in_array($type, ['title', 'rich_text', 'number', 'select', 'date', 'email', 'phone_number', 'url'], true)) return false;
    return !preg_match('/jabatan|departemen|divisi|tanggal masuk|gaji|tunjangan|upah|status karyawan|kepegawaian|kontrak|jatah cuti|tarif|potongan|nominal|grade|golongan|nik karyawan|ptkp|penempatan|pola kerja|roster/i', $name);
}
function profilUrut(string $n): int {
    $o = ['Nama Lengkap', 'Nama Panggilan', 'NIK Karyawan', 'Jabatan', 'Status Kepegawaian', 'Tanggal Masuk', 'Tanggal Berakhir Kontrak', 'Penempatan Proyek/Site', 'Pola Kerja/Roster',
        'Jenis Kelamin', 'Tempat Lahir', 'Tanggal Lahir', 'NIK KTP', 'Status Perkawinan', 'Alamat KTP', 'Alamat Domisili', 'No. HP', 'Email',
        'Nama Kontak Darurat', 'Hubungan Kontak Darurat', 'No. Kontak Darurat', 'NPWP', 'Status PTKP', 'No. BPJS Kesehatan', 'No. BPJS Ketenagakerjaan', 'Bank', 'No. Rekening', 'Atas Nama Rekening'];
    $i = array_search($n, $o, true);
    return $i === false ? 99 : $i;
}
function cekNilai(array $s, string $v): string {
    switch ($s['type']) {
        case 'number': return is_numeric(str_replace(['.', ','], ['', '.'], $v)) ? '' : 'Isi dengan angka.';
        case 'date': return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? '' : 'Format tanggal tidak valid.';
        case 'email': return filter_var($v, FILTER_VALIDATE_EMAIL) ? '' : 'Format email tidak valid.';
        case 'url': return preg_match('#^https?://#i', $v) ? '' : 'Alamat harus diawali https://';
        case 'select': return in_array($v, $s['opts'] ?? [], true) ? '' : 'Pilih salah satu pilihan yang tersedia.';
        default: return '';
    }
}
function nilaiNotion(string $type, string $v): array {
    switch ($type) {
        case 'title': return ['title' => [['text' => ['content' => $v]]]];
        case 'number': return ['number' => (float)str_replace(['.', ','], ['', '.'], $v)];
        case 'select': return ['select' => ['name' => $v]];
        case 'date': return ['date' => ['start' => $v]];
        case 'email': return ['email' => $v];
        case 'phone_number': return ['phone_number' => $v];
        case 'url': return ['url' => $v];
        default: return rt($v);
    }
}
