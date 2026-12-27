<?php
/**
 * Hari raya yang sedang tayang, untuk halaman depan website (publik, tanpa data karyawan).
 *   raya.php          -> JSON kartu yang tayang sekarang (kosong bila tidak ada)
 *   raya.php?pdf=1    -> kartu PDF
 *   ...&bhs=en        -> versi bahasa Inggris (gambar hari-raya/en)
 *   ...&lihat=natal   -> pratinjau tema tertentu tanpa menunggu tanggalnya
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');
require __DIR__ . '/hariraya.php';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$r = rayaAktif(null, RAYA_HARI_WEBSITE)[0] ?? null; // bila berdekatan, hari raya terbaru yang tampil
$lihat = $_GET['lihat'] ?? '';
if (is_string($lihat) && isset(RAYA_TEMA[$lihat])) {
    $r = null; // jadwal terdekat tema ini
    for ($i = 0; $i < 800 && !$r; $i++) { $x = rayaPada(date('Y-m-d', strtotime("+$i day"))); if ($x && $x['tema'] === $lihat) $r = $x; }
    $r ??= rayaData($lihat, date('Y-m-d'));
}
$en = ($_GET['bhs'] ?? '') === 'en';
if ($r && $en) $r = rayaInggris($r);
if (isset($_GET['pdf'])) {
    if (!$r) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Tidak ada kartu ucapan yang sedang tayang.'); }
    try { $bin = rayaPdf($r); } catch (Throwable $e) { http_response_code(500); exit('Kartu belum tersedia.'); }
    header('Content-Type: application/pdf'); header('Content-Length: ' . strlen($bin));
    header('Content-Disposition: inline; filename="' . ($en ? 'Greeting Card' : 'Kartu Ucapan') . ' - ' . $r['judul'] . '.pdf"');
    echo $bin; exit;
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode($r ? ['aktif' => true] + $r : ['aktif' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
