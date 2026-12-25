<?php
declare(strict_types=1);
/**
 * inc/qr_lib.php - sexin QR kodları (anbar malından başqa hər şey; mal: anbar_qr_lib.php).
 *  S-12 sifariş · PL-34-2 / PM-34-2 kəsilən detal (laminant / MDF sətri 34, 2-ci ədəd) · K-5 paket · A-3 alət · Z-1 dəzgah
 *  Y-4 rəf (yer) · L-7 bütöv list · U-9 işçi kartı · R-2 rəng nümunəsi · N-6 sərgi nümunəsi · F-8 qaimə
 * Detalın mərhələsi köhnə kəsim/PVS cədvəlləri ilə birdir: sətrin bütün ədədləri oxunanda sətir, bütün sətirlər bitəndə tapşırıq bağlanır.
 */
require_once __DIR__ . '/dash_lib.php';
require_once __DIR__ . '/izn_lib.php';
require_once __DIR__ . '/orders_lib.php';
require_once __DIR__ . '/tasks_lib.php';
require_once __DIR__ . '/status_lib.php';

const QZ_RE = '(?:P[LM]-\d{1,9}-\d{1,4}|[SKAZYLURNF]-\d{1,9})';
/** ayar => [ad, [dəyər => izah], standart] */
const QZ_AYAR = [
    'qz_desme' => ['Detalın «deşmə» mərhələsi', ['0' => 'Yoxdur', '1' => 'Var, PVS-dən sonra oxudulur'], '0'],
    'qz_paket' => ['Bütün paketlər boşaldılarkən oxunmayıbsa', ['xeber' => 'Xəbərdarlıq et, «Çatdırıldı» açıq qalsın', 'blok' => '«Çatdırıldı» bağlı olsun'], 'xeber'],
    'qz_alet' => ['Aləti kim qaytara bilər', ['ozu' => 'Usta özü qaytarır', 'anbar' => 'Yalnız anbarçı və ya admin qəbul edir'], 'ozu'],
    'qz_alet_gun' => ['Alət neçə gündən sonra «gecikib» sayılsın', ['1' => '1 gün', '3' => '3 gün', '7' => '7 gün', '14' => '14 gün', '30' => '30 gün', '0' => 'Heç vaxt'], '7'],
    'qz_davam' => ['İşçi kartı ilə giriş-çıxışı kim yazır', ['admin' => 'Admin, anbarçı və ya sex monitoru kartı oxudur', 'ozu' => 'İşçi özü də öz telefonunda yaza bilər'], 'admin'],
    'qz_zem' => ['Zəmanət müddəti (etiketdə və müştəri səhifəsində)', ['0' => 'Yazılmasın', '6' => '6 ay', '12' => '12 ay', '18' => '18 ay', '24' => '24 ay', '36' => '36 ay', '60' => '60 ay'], '0'],
];
const QZ_ADIM = ['kesim' => ['Kəsim', 'Kəsildi'], 'pvs' => ['PVS', 'PVS vuruldu'], 'desme' => ['Deşmə', 'Deşildi'], 'yigim' => ['Yığım', 'Yığıldı']];
const QZ_ITKI = ['itib' => 'Tapılmır', 'zedeli' => 'Zədəlidir', 'sehv' => 'Səhv kəsilib'];

function qz_ayar(mysqli $c, string $k): string { $v = iz_ayar($c, $k, QZ_AYAR[$k][2]); return isset(QZ_AYAR[$k][1][$v]) ? $v : QZ_AYAR[$k][2]; }
function qz_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true; iz_ensure($c); if ($c->query("SHOW TABLES LIKE 'qr_hadise'")?->num_rows) return; $e = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $c->query("CREATE TABLE IF NOT EXISTS qr_detal (id INT AUTO_INCREMENT PRIMARY KEY, tip CHAR(1) NOT NULL, detal_id INT NOT NULL, n INT NOT NULL, kesim_at DATETIME NULL, kesim_u INT NULL, pvs_at DATETIME NULL, pvs_u INT NULL, desme_at DATETIME NULL, desme_u INT NULL, yigim_at DATETIME NULL, yigim_u INT NULL, itki VARCHAR(10) NOT NULL DEFAULT '', itki_at DATETIME NULL, itki_u INT NULL, UNIQUE KEY d (tip, detal_id, n), KEY i (itki))$e");
    $c->query("CREATE TABLE IF NOT EXISTS qr_paket (id INT AUTO_INCREMENT PRIMARY KEY, sifaris_id INT NOT NULL, no INT NOT NULL, ad VARCHAR(120) NOT NULL DEFAULT '', yer VARCHAR(80) NOT NULL DEFAULT '', yuk_at DATETIME NULL, yuk_u INT NULL, bos_at DATETIME NULL, bos_u INT NULL, created_at DATETIME NOT NULL, KEY s (sifaris_id))$e");
    $c->query("CREATE TABLE IF NOT EXISTS qr_obyekt (id INT AUTO_INCREMENT PRIMARY KEY, nov CHAR(1) NOT NULL, ad VARCHAR(120) NOT NULL, qeyd VARCHAR(255) NOT NULL DEFAULT '', data TEXT NULL, status VARCHAR(12) NOT NULL DEFAULT '', user_id INT NULL, sifaris_id INT NULL, material_id INT NULL, vaxt DATETIME NULL, son1 DATE NULL, son2 DATE NULL, aktiv TINYINT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, KEY n (nov, aktiv))$e");
    $c->query("CREATE TABLE IF NOT EXISTS qr_hadise (id INT AUTO_INCREMENT PRIMARY KEY, kod VARCHAR(30) NOT NULL, sifaris_id INT NOT NULL DEFAULT 0, user_id INT NOT NULL DEFAULT 0, metn VARCHAR(255) NOT NULL, vaxt DATETIME NOT NULL, KEY k (kod), KEY s (sifaris_id))$e");
}
function qz_log(mysqli $c, string $kod, string $metn, int $uid, int $oid = 0): void { $metn = mb_substr($metn, 0, 255); $st = $c->prepare('INSERT INTO qr_hadise (kod, sifaris_id, user_id, metn, vaxt) VALUES (?, ?, ?, ?, NOW())'); $st->bind_param('siis', $kod, $oid, $uid, $metn); $st->execute(); $st->close(); }
function qz_tarixce(mysqli $c, string $w, int $n = 8): array { return d_rows($c, "SELECT * FROM qr_hadise WHERE $w ORDER BY id DESC LIMIT $n"); }
function qz_kod(string $s): string { return preg_match('~(?:^|[?&]k=|\s)(' . QZ_RE . ')(?=$|[#&\s])~i', trim($s), $m) ? strtoupper($m[1]) : ''; }
function qz_id(string $kod): int { return (int)(explode('-', $kod)[1] ?? 0); }
function qz_dt(?string $s): string { return $s ? date('d.m H:i', strtotime($s)) : ''; }
function qz_host(): string { return 'https://' . (preg_replace('/[^A-Za-z0-9.:\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?: 'axcaerp.com'); }
function qz_tg(string $t): void { try { require_once __DIR__ . '/tg_lib.php'; $g = tg_cfg(); if ($g['token'] !== '' && $g['chat'] !== '') tg_send($g['chat'], $t); } catch (Throwable $e) { error_log('qz_tg: ' . $e->getMessage()); } }
/** Oxudan şəxs. kiosk — sex monitoru (admin hüququ vermir). */
function qz_user(mysqli $c, int $uid, int $kiosk = 0): array { $p = iz_perm($c, $uid); return ['uid' => $uid, 'staff' => !$kiosk && $p['admin'], 'anbar' => !$kiosk && $p['anbar'], 'kiosk' => $kiosk]; }

/* ---------- sifariş ---------- */
function qz_order(mysqli $c, int $oid): array {
    $o = d_one($c, "SELECT * FROM sifarisler WHERE id=$oid"); if (!$o || !empty($o['deleted_at'])) return [];
    $ad = trim((string)($o['custom_product_name'] ?? '')); if ($ad === '' && (int)($o['product_id'] ?? 0) > 0 && d_table($c, 'products')) $ad = (string)(d_one($c, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'])['ad'] ?? '');
    $o['kod'] = trim((string)($o['sifaris_id'] ?? '')) ?: (string)$oid; $o['mehsul'] = $ad; return $o;
}
function qz_surucu(mysqli $c, int $uid): int { return $uid > 0 && d_table($c, 'surucular') ? (int)(d_one($c, "SELECT id FROM surucular WHERE user_id=$uid AND aktiv=1")['id'] ?? 0) : 0; }
/** Bu şəxs bu sifarişlə işləyir: admin, anbar, bu sifarişdə tapşırığı olan usta, sürücü */
function qz_order_ok(mysqli $c, array $U, int $oid): bool {
    if ($U['staff'] || $U['anbar']) return true; if ($U['uid'] <= 0) return false; if (qz_surucu($c, $U['uid'])) return true; tk_ensure($c);
    foreach (d_rows($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$oid") as $t) if (tk_can_act($c, $t, $U['uid'], false)) return true; return false;
}

/* ---------- kəsilən detal ---------- */
function qz_tip(string $t): array { return $t === 'M' ? ['mdf', 'mdf_kesim_baslik', 'mdf_kesim_detallar', 'mdf_novu', 'MDF'] : ['laminant', 'laminant_kesim_baslik', 'laminant_kesim_detallar', 'laminant_novu', 'Laminant']; }
function qz_tip_var(mysqli $c, string $t): bool { [, $B, $D] = qz_tip($t); if (!d_table($c, $B) || !d_table($c, $D)) return false; if (!d_col($c, $D, 'pvs_status')) $c->query("ALTER TABLE `$D` ADD COLUMN pvs_status VARCHAR(20) NULL DEFAULT 'pending'"); return true; }
/** band kodu: 100 + qısa*10 + uzun (köhnə panellə eyni) */
function qz_band_enc($raw): int {
    if (is_array($raw)) { $q = (!empty($raw['q1']) ? 1 : 0) + (!empty($raw['q2']) ? 1 : 0); $u = (!empty($raw['u1']) ? 1 : 0) + (!empty($raw['u2']) ? 1 : 0); return 100 + $q * 10 + $u; }
    return ($raw === true || $raw === 1 || $raw === '1' || $raw === 'on' || $raw === 'true') ? 1 : 0;
}
function qz_band(int $v): string { if ($v === 1) return 'PVS var'; if ($v >= 100) $v -= 100; if ($v <= 0) return ''; $q = intdiv($v, 10); $u = $v % 10; return 'PVS: ' . implode(' + ', array_filter([$u ? $u . ' uzun' : '', $q ? $q . ' qısa' : ''])); }
/** Hesabatdan kəsim siyahısına köçürmə (hər hesabat bir dəfə). Kəsim ekranı və etiket çapı eyni qaydanı işlədir. */
function qz_import(mysqli $c, int $oid, string $t): void {
    [$type, $TB, $TD, $MC] = qz_tip($t); if (!d_table($c, $TB) || !d_table($c, $TD) || !d_table($c, 'hesabatlar') || !d_table($c, 'hesabat_bolmeleri') || !d_col($c, $TB, 'hesabat_id')) return;
    $sl = $type === 'laminant' ? "'laminant','laminat'" : "'mdf'"; $reng = null;
    foreach (d_rows($c, "SELECT h.id AS rep_id, h.data_json, h.user_id, h.qeyd FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=$oid AND b.slug IN ($sl)") as $h) {
        $rep = (int)$h['rep_id']; if (d_one($c, "SELECT id FROM $TB WHERE hesabat_id=$rep LIMIT 1")) continue;
        $items = json_decode((string)$h['data_json'], true); if (!is_array($items) || !$items) continue;
        if ($reng === null) $reng = $type === 'laminant' ? (string)(d_one($c, "SELECT * FROM sifarisler WHERE id=$oid")['laminant_rengi'] ?? '') : '';
        $uid = (int)$h['user_id']; $hq = (string)$h['qeyd']; $b = $c->prepare("INSERT INTO $TB (sifaris_id, usta_id, qeyd, hesabat_id) VALUES (?,?,?,?)"); if (!$b) continue;
        $b->bind_param('iisi', $oid, $uid, $hq, $rep); $b->execute(); $bid = (int)$c->insert_id; $b->close();
        $d = $c->prepare("INSERT INTO $TD (baslik_id, $MC, en_mm, uzun_mm, miqdar, kenar_band, qeyd) VALUES (?,?,?,?,?,?,?)"); if (!$d) continue;
        foreach ($items as $it) {
            $nov = (string)($it[$type . '_ad'] ?? $it['novu'] ?? $reng); $en = (int)($it['en'] ?? 0); $uz = (int)($it['uzun'] ?? $it['uzunluq'] ?? 0); $mq = max(1, (int)($it['miqdar'] ?? 1));
            $bc = qz_band_enc($it['band'] ?? $it['kenar_band'] ?? 0); $q = (string)($it['qeyd'] ?? ''); $d->bind_param('isiiiis', $bid, $nov, $en, $uz, $mq, $bc, $q); $d->execute();
        }
        $d->close();
    }
}
/** Etiket üçün: kəsim siyahısı yoxdursa və hesabat hazırdırsa köçür. Hesabat tapşırığı bitməyibsə toxunma — hələ dəyişə bilər. */
function qz_hazirla(mysqli $c, int $oid): void {
    tk_ensure($c); foreach (['L', 'M'] as $t) { $nov = qz_tip($t)[0] . '_hesabat'; $x = d_one($c, "SELECT status FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND nov='$nov' ORDER BY id DESC LIMIT 1"); if (!$x || $x['status'] === 'bitdi') qz_import($c, $oid, $t); }
}
/** Sifarişin bütün detalları, hər ədəd ayrıca: ['kod','ad','olcu','mat','band','say','n','st'=>[mərhələ=>bool],'itki','no'] */
function qz_parts(mysqli $c, int $oid, string $tip = '', int $did = 0): array {
    qz_ensure($c); $o = []; $no = 0; $bitib = [];
    foreach (d_table($c, 'sifaris_tapshiriq') ? d_rows($c, "SELECT nov, status FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND nov LIKE '%yigim' AND status='bitdi'") : [] as $t) $bitib[$t['nov']] = 1;
    foreach (['L', 'M'] as $t) {
        if (($tip !== '' && $t !== $tip) || !qz_tip_var($c, $t)) continue; [$ty, $TB, $TD, $MC, $tn] = qz_tip($t); $W = $did ? " AND d.id=$did" : '';
        $M = []; foreach (d_rows($c, "SELECT q.* FROM qr_detal q JOIN $TD d ON d.id=q.detal_id JOIN $TB b ON b.id=d.baslik_id WHERE q.tip='$t' AND b.sifaris_id=$oid$W") as $m) $M[$m['detal_id'] . '-' . $m['n']] = $m;
        foreach (d_rows($c, "SELECT d.*, d.$MC AS material FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE b.sifaris_id=$oid$W ORDER BY d.id") as $r) {
            $no++; $say = max(1, (int)$r['miqdar']); $bd = (int)$r['kenar_band']; $kv = ($r['status'] ?? '') === 'done'; $pv = ($r['pvs_status'] ?? '') === 'done'; $lazim = $bd > 0 && $bd !== 100;
            for ($n = 1; $n <= $say; $n++) { $m = $M[$r['id'] . '-' . $n] ?? []; $o[] = ['kod' => "P$t-{$r['id']}-$n", 'tip' => $t, 'did' => (int)$r['id'], 'oid' => $oid, 'no' => $no, 'n' => $n, 'say' => $say, 'ad' => trim((string)$r['qeyd']) ?: 'Detal ' . $no, 'olcu' => (int)$r['uzun_mm'] . '×' . (int)$r['en_mm'], 'mat' => trim((string)$r['material']) ?: $tn, 'band' => qz_band($bd), 'pvs' => $lazim, 'm' => $m, 'itki' => (string)($m['itki'] ?? ''),
                'st' => ['kesim' => $kv || !empty($m['kesim_at']), 'pvs' => !$lazim || $pv || !empty($m['pvs_at']), 'desme' => !empty($m['desme_at']), 'yigim' => !empty($m['yigim_at']) || isset($bitib[$ty . '_yigim']) || isset($bitib[$ty . '_on_yigim'])]]; }
        }
    }
    return $o;
}
function qz_part(mysqli $c, string $kod): array {
    if (!preg_match('/^P([LM])-(\d+)-(\d+)$/', $kod, $m) || !qz_tip_var($c, $m[1])) return []; [, $TB, $TD] = qz_tip($m[1]); $did = (int)$m[2];
    $oid = (int)(d_one($c, "SELECT b.sifaris_id o FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE d.id=$did")['o'] ?? 0); if (!$oid) return [];
    foreach (qz_parts($c, $oid, $m[1], $did) as $p) if ($p['n'] === (int)$m[3]) return $p; return [];
}
function qz_adimlar(mysqli $c): array { $a = array_keys(QZ_ADIM); return qz_ayar($c, 'qz_desme') === '1' ? $a : array_values(array_diff($a, ['desme'])); }
/** Detalın növbəti mərhələsi ('' — hamısı bitib) */
function qz_novbeti(mysqli $c, array $p): string { foreach (qz_adimlar($c) as $a) if (!$p['st'][$a]) return $a; return ''; }
function qz_adim_task(mysqli $c, int $oid, string $tip, string $adim): array {
    $ty = qz_tip($tip)[0]; $n = ['kesim' => ["{$ty}_kesim"], 'pvs' => ["{$ty}_pvs"], 'yigim' => $ty === 'mdf' ? ['mdf_on_yigim', 'mdf_yigim'] : ['laminant_yigim']][$adim] ?? []; if (!$n) return [];
    tk_ensure($c); return d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND nov IN ('" . implode("','", $n) . "') ORDER BY FIELD(status,'icrada','aktiv','gozleyir','bitdi'), id LIMIT 1") ?: [];
}
/** Mərhələ üzrə gediş: [oxunan, cəmi] */
function qz_gedis(array $parts, string $adim, string $tip = ''): array { $a = $b = 0; foreach ($parts as $p) { if (($tip !== '' && $p['tip'] !== $tip) || ($adim === 'pvs' && !$p['pvs'])) continue; $b++; if ($p['st'][$adim]) $a++; } return [$a, $b]; }
/** Detalı mərhələyə yaz. [ok, mesaj] */
function qz_adim(mysqli $c, array $U, string $kod, string $adim): array {
    $p = qz_part($c, $kod); if (!$p) return [false, 'Bu detal tapılmadı. Hesabat dəyişibsə, etiketi yenidən çap edin.']; if (!in_array($adim, qz_adimlar($c), true)) return [false, 'Bu mərhələ söndürülüb.'];
    $tip = $p['tip']; $did = $p['did']; $n = $p['n']; $oid = $p['oid']; $ad = $p['ad'] . ' ' . $p['olcu'] . ($p['say'] > 1 ? " ({$n}/{$p['say']})" : ''); [$ty, $TB, $TD, , $tn] = qz_tip($tip); $u = $U['uid'];
    if ($p['itki'] !== '') return [false, $ad . ': «' . QZ_ITKI[$p['itki']] . '» yazılıb. Əvvəl detalın səhifəsində «Hazırdır» basın.'];
    if ($adim === 'pvs' && !$p['pvs']) return [false, $ad . ': bu detala PVS vurulmur.'];
    if ($p['st'][$adim]) { $m = $p['m']; return [false, $ad . ': artıq yazılıb' . (!empty($m[$adim . '_at']) ? ' (' . iz_ad($c, (int)$m[$adim . '_u']) . ', ' . qz_dt($m[$adim . '_at']) . ')' : '') . '.']; }
    foreach (qz_adimlar($c) as $a) { if ($a === $adim) break; if (!$p['st'][$a]) return [false, $ad . ': əvvəl «' . QZ_ADIM[$a][0] . '» yazılmalıdır.']; }
    $t = qz_adim_task($c, $oid, $tip, $adim);
    if ($t) {
        if (!tk_can_act($c, $t, $u, $U['staff'])) return [false, '«' . $t['ad'] . '» tapşırığı sizə aid deyil.'];
        if ($t['status'] === 'gozleyir') return [false, '«' . $t['ad'] . '» hələ açılmayıb: əvvəlki mərhələ bitməlidir.']; if ($t['status'] === 'bitdi') return [false, '«' . $t['ad'] . '» artıq bitib.'];
        if ($t['status'] === 'aktiv') { [$ok, $m] = tk_action($c, (int)$t['id'], 'start', $u, $U['staff']); if (!$ok) return [false, $m]; }
    } elseif (!qz_order_ok($c, $U, $oid)) return [false, 'Bu sifariş sizə aid deyil.'];
    $c->query("INSERT INTO qr_detal (tip, detal_id, n, {$adim}_at, {$adim}_u) VALUES ('$tip', $did, $n, NOW(), $u) ON DUPLICATE KEY UPDATE {$adim}_at=NOW(), {$adim}_u=$u"); qz_log($c, $kod, QZ_ADIM[$adim][1], $u, $oid);
    $msg = $ad . ': ' . mb_strtolower(QZ_ADIM[$adim][1], 'UTF-8') . '.'; if ($adim === 'desme') return [true, $msg]; $S = qz_parts($c, $oid, $tip);
    if ($adim === 'yigim') { [$a, $b] = qz_gedis($S, 'yigim'); return [true, $msg . ($a >= $b ? ' Bütün detallar yerindədir, yığımı bitirə bilərsiniz.' : '')]; }
    $col = $adim === 'kesim' ? 'status' : 'pvs_status'; $qal = 0; foreach ($S as $x) if ($x['did'] === $did && !$x['st'][$adim]) $qal++; if (!$qal) $c->query("UPDATE $TD SET $col='done' WHERE id=$did");
    [$a, $b] = qz_gedis($S, $adim); if ($a < $b) return [true, $msg]; if (array_filter($S, fn($x) => $x['itki'] !== '')) return [true, $msg . ' Hamısı oxundu, amma itmiş və ya zədəli detal var: mərhələ açıq qalır.'];
    return [true, $msg . ' ' . qz_bitir($c, $oid, $tip, $adim, $t, $u)];
}
/** Kəsim və ya PVS-in bütün detalları oxundu: kesim.php / pvs.php-dəki kimi status və tapşırıq bağlanır. */
function qz_bitir(mysqli $c, int $oid, string $tip, string $adim, array $t, int $u): string {
    [$ty, , , , $tn] = qz_tip($tip); if (!$t || !in_array($t['status'], ['aktiv', 'icrada'], true)) return $tn . ' ' . QZ_ADIM[$adim][0] . ' tamamlandı.';
    ss_set($c, $oid, $adim === 'kesim' ? ($ty === 'mdf' ? 'mdf_on_yigim' : 'laminant_pvs') : ($ty === 'mdf' ? 'mdf_on_yigim' : 'laminant_yigim'));
    [$ok, $m] = tk_action($c, (int)$t['id'], 'finish', $u, true); return $ok ? $tn . ' ' . QZ_ADIM[$adim][0] . ' tamamlandı, tapşırıq bitdi.' : $m;
}
/** Səhv oxudulmuş mərhələni geri al (tapşırıq bitməyibsə). */
function qz_adim_geri(mysqli $c, array $U, string $kod, string $adim): array {
    $p = qz_part($c, $kod); if (!$p || !isset(QZ_ADIM[$adim]) || empty($p['m'][$adim . '_at'])) return [false, 'Geri alınacaq qeyd yoxdur.']; $t = qz_adim_task($c, $p['oid'], $p['tip'], $adim);
    if ($t && !tk_can_act($c, $t, $U['uid'], $U['staff'])) return [false, 'Bu tapşırıq sizə aid deyil.']; if (!$t && !qz_order_ok($c, $U, $p['oid'])) return [false, 'Bu sifariş sizə aid deyil.']; if ($t && $t['status'] === 'bitdi') return [false, '«' . $t['ad'] . '» bitib, geri alınmır.'];
    $k = array_keys(QZ_ADIM); foreach (array_slice($k, array_search($adim, $k, true) + 1) as $x) if (!empty($p['m'][$x . '_at'])) return [false, 'Əvvəl «' . QZ_ADIM[$x][0] . '» geri alınmalıdır.'];
    [, , $TD] = qz_tip($p['tip']); $did = $p['did'];
    if ($adim === 'kesim' || $adim === 'pvs') { $col = $adim === 'kesim' ? 'status' : 'pvs_status'; if (d_one($c, "SELECT id FROM $TD WHERE id=$did AND $col='done'")) { for ($i = 1; $i <= $p['say']; $i++) $c->query("INSERT INTO qr_detal (tip, detal_id, n, {$adim}_at, {$adim}_u) VALUES ('{$p['tip']}', $did, $i, NOW(), {$U['uid']}) ON DUPLICATE KEY UPDATE {$adim}_at=COALESCE({$adim}_at, NOW())"); $c->query("UPDATE $TD SET $col='pending' WHERE id=$did"); } }
    $c->query("UPDATE qr_detal SET {$adim}_at=NULL, {$adim}_u=NULL WHERE tip='{$p['tip']}' AND detal_id=$did AND n={$p['n']}"); qz_log($c, $kod, QZ_ADIM[$adim][0] . ' geri alındı', $U['uid'], $p['oid']); return [true, QZ_ADIM[$adim][0] . ' geri alındı.'];
}
/** Kəsim/PVS ekranında sətir geri alınanda ədədlərin qeydi də silinir. */
function qz_setir_geri(mysqli $c, string $type, int $did, string $adim): void { qz_ensure($c); $t = $type === 'mdf' ? 'M' : 'L'; $c->query("UPDATE qr_detal SET {$adim}_at=NULL, {$adim}_u=NULL WHERE tip='$t' AND detal_id=$did"); }
function qz_itki(mysqli $c, array $U, string $kod, string $s): array {
    $p = qz_part($c, $kod); if (!$p) return [false, 'Detal tapılmadı.']; if (!qz_order_ok($c, $U, $p['oid'])) return [false, 'Bu sifariş sizə aid deyil.']; $o = qz_order($c, $p['oid']); $u = $U['uid']; $ad = $p['ad'] . ' ' . $p['olcu'] . ', ' . $p['mat'];
    if ($s === '') { if ($p['itki'] === '') return [false, 'Bu detal onsuz da qaydasındadır.']; $c->query("UPDATE qr_detal SET itki='', itki_at=NULL, itki_u=NULL WHERE tip='{$p['tip']}' AND detal_id={$p['did']} AND n={$p['n']}"); qz_log($c, $kod, 'Detal hazırdır', $u, $p['oid']);
        $m = ''; foreach (['kesim', 'pvs'] as $a) { $S = qz_parts($c, $p['oid'], $p['tip']); [$x, $y] = qz_gedis($S, $a); $t = qz_adim_task($c, $p['oid'], $p['tip'], $a); if ($y && $x >= $y && ($t['status'] ?? '') === 'icrada' && !array_filter($S, fn($z) => $z['itki'] !== '')) $m = ' ' . qz_bitir($c, $p['oid'], $p['tip'], $a, $t, $u); } return [true, 'Detal yenidən işdədir.' . $m]; }
    if (!isset(QZ_ITKI[$s])) return [false, 'Səbəbi seçin.']; $c->query("INSERT INTO qr_detal (tip, detal_id, n, itki, itki_at, itki_u) VALUES ('{$p['tip']}', {$p['did']}, {$p['n']}, '$s', NOW(), $u) ON DUPLICATE KEY UPDATE itki='$s', itki_at=NOW(), itki_u=$u");
    qz_log($c, $kod, QZ_ITKI[$s], $u, $p['oid']); qz_tg('⚠️ Detal: ' . QZ_ITKI[$s] . "\nSifariş " . ($o['kod'] ?? '') . ': ' . $ad . "\n" . iz_ad($c, $u)); return [true, 'Yazıldı. Detal «yenidən kəsilməli» siyahısına düşdü.'];
}
/** Yenidən kəsilməli detallar (bütün sifarişlər və ya biri): qr_detal sətirləri + kod */
function qz_itkiler(mysqli $c, int $oid = 0): array {
    if (!d_table($c, 'qr_detal')) return []; $o = [];
    foreach (d_rows($c, "SELECT * FROM qr_detal WHERE itki<>'' ORDER BY itki_at DESC LIMIT 100") as $r) { $p = qz_part($c, "P{$r['tip']}-{$r['detal_id']}-{$r['n']}"); if (!$p || ($oid && $p['oid'] !== $oid)) continue; $s = qz_order($c, $p['oid']); if (!$s) continue; $p['skod'] = $s['kod']; $o[] = $p; } return $o;
}

/* ---------- paket ---------- */
function qz_paketler(mysqli $c, int $oid): array { return d_table($c, 'qr_paket') ? d_rows($c, "SELECT * FROM qr_paket WHERE sifaris_id=$oid ORDER BY no") : []; }
/** ['n' => cəmi, 'yuk' => yüklənən, 'bos' => boşaldılan, 'yq' => yüklənməyən nömrələr, 'bq' => boşaldılmayan nömrələr] */
function qz_paket_hal(mysqli $c, int $oid): array { $h = ['n' => 0, 'yuk' => 0, 'bos' => 0, 'yq' => [], 'bq' => []]; foreach (qz_paketler($c, $oid) as $k) { $h['n']++; if ($k['yuk_at']) $h['yuk']++; else $h['yq'][] = (int)$k['no']; if ($k['bos_at']) $h['bos']++; else $h['bq'][] = (int)$k['no']; } return $h; }
/** Çatdırılma siyahısı üçün qısa yazı (HTML) */
function qz_paket_yazi(mysqli $c, int $oid, bool $yolda): string {
    $h = qz_paket_hal($c, $oid); if (!$h['n']) return ''; $t = "{$h['yuk']}/{$h['n']} yüklənib" . ($yolda ? ", {$h['bos']}/{$h['n']} boşaldılıb" : ''); $q = $h['yq'] ?: ($yolda ? $h['bq'] : []);
    return '<div class="meta" style="font-size:13px;font-weight:700;color:' . ($q ? '#b45309' : 'var(--good)') . '">📦 Paket: ' . $t . ($q ? '. Oxunmayıb: ' . implode(', ', $q) : ' ✓') . '</div>';
}
function qz_paket_say(mysqli $c, array $U, int $oid, int $n): array {
    qz_ensure($c); if (!qz_order_ok($c, $U, $oid) || !qz_order($c, $oid)) return [false, 'Bu sifariş sizə aid deyil.']; if ($n < 0 || $n > 200) return [false, 'Paket sayı 0–200 arası olmalıdır.']; $P = qz_paketler($c, $oid); $v = count($P);
    if ($n < $v) { foreach (array_slice($P, $n) as $k) if ($k['yuk_at'] || $k['bos_at']) return [false, 'Paket ' . $k['no'] . ' artıq oxunub, sayı azaltmaq olmur.']; $c->query("DELETE FROM qr_paket WHERE sifaris_id=$oid AND no>$n"); }
    for ($i = $v + 1; $i <= $n; $i++) $c->query("INSERT INTO qr_paket (sifaris_id, no, created_at) VALUES ($oid, $i, NOW())"); if ($n !== $v) qz_log($c, "S-$oid", "Paket sayı: $n", $U['uid'], $oid);
    return [true, $n ? "Paket sayı: $n." . ($v && $n !== $v ? ' Etiketdə «/' . $n . '» yazılır, köhnələri də yenidən çap edin.' : '') : 'Paketlər silindi.'];
}
function qz_paket_skan(mysqli $c, array $U, int $id, string $m): array {
    qz_ensure($c); $k = d_one($c, "SELECT * FROM qr_paket WHERE id=$id"); if (!$k) return [false, 'Paket tapılmadı.', 0]; $oid = (int)$k['sifaris_id']; $o = qz_order($c, $oid); if (!$o) return [false, 'Sifariş tapılmadı.', 0]; $u = $U['uid'];
    if (!qz_order_ok($c, $U, $oid)) return [false, 'Bu sifariş sizə aid deyil.', $oid]; $d = qz_surucu($c, $u);
    if ($d && !$U['staff'] && !$U['anbar'] && ($r = d_one($c, "SELECT l.surucu_id, s.ad FROM catdirilma_setir l JOIN surucular s ON s.id=l.surucu_id WHERE l.sifaris_id=$oid AND l.status='yolda' LIMIT 1")) && (int)$r['surucu_id'] !== $d) return [false, 'Dayanın: sifariş ' . $o['kod'] . ' sizin deyil, ' . $r['ad'] . ' aparır.', $oid];
    $ad = 'Sifariş ' . $o['kod'] . ', paket ' . $k['no']; $son = 0; $col = $m === 'bosalt' ? 'bos' : 'yuk'; if ($k[$col . '_at']) return [false, $ad . ': artıq ' . ($col === 'yuk' ? 'yüklənib' : 'boşaldılıb') . ' (' . qz_dt($k[$col . '_at']) . ').', $oid];
    if ($col === 'yuk' && $k['bos_at']) return [false, $ad . ' artıq müştəridə boşaldılıb.', $oid];
    $x = ''; if ($col === 'bos' && !$k['yuk_at']) { $c->query("UPDATE qr_paket SET yuk_at=NOW(), yuk_u=$u WHERE id=$id"); $x = ' (yüklənəndə oxunmamışdı)'; }
    $c->query("UPDATE qr_paket SET {$col}_at=NOW(), {$col}_u=$u WHERE id=$id"); qz_log($c, "K-$id", $col === 'yuk' ? 'Yükləndi' : 'Boşaldıldı', $u, $oid); $h = qz_paket_hal($c, $oid); $q = $h[$col === 'yuk' ? 'yq' : 'bq'];
    return [true, $ad . ($col === 'yuk' ? ' yükləndi' : ' boşaldıldı') . $x . '. ' . ($q ? 'Qalıb: ' . implode(', ', $q) . '.' : 'Bütün paketlər tamdır ✓'), $oid];
}
function qz_paket_geri(mysqli $c, array $U, int $id): array { $k = d_one($c, "SELECT * FROM qr_paket WHERE id=$id"); if (!$k || !qz_order_ok($c, $U, (int)$k['sifaris_id'])) return [false, 'Paket tapılmadı.']; $col = $k['bos_at'] ? 'bos' : ($k['yuk_at'] ? 'yuk' : ''); if ($col === '') return [false, 'Geri alınacaq qeyd yoxdur.']; $c->query("UPDATE qr_paket SET {$col}_at=NULL, {$col}_u=NULL WHERE id=$id"); qz_log($c, "K-$id", ($col === 'yuk' ? 'Yükləmə' : 'Boşaltma') . ' geri alındı', $U['uid'], (int)$k['sifaris_id']); return [true, 'Geri alındı.']; }
/** Sifariş qayıtdı: paketlər yenidən yüklənməlidir. */
function qz_paket_sifir(mysqli $c, int $oid): void { if (d_table($c, 'qr_paket')) $c->query("UPDATE qr_paket SET yuk_at=NULL, yuk_u=NULL, bos_at=NULL, bos_u=NULL WHERE sifaris_id=$oid"); }

/* ---------- alət, dəzgah, rəf, list, nümunə ---------- */
const QZ_NOV = ['A' => 'Alət', 'Z' => 'Dəzgah', 'Y' => 'Rəf', 'L' => 'Bütöv list', 'R' => 'Rəng nümunəsi', 'N' => 'Sərgi nümunəsi'];
function qz_ob(mysqli $c, int $id, string $nov): array { qz_ensure($c); $r = d_one($c, "SELECT * FROM qr_obyekt WHERE id=$id AND nov='" . $c->real_escape_string($nov) . "'"); if ($r) $r['d'] = (array)json_decode((string)$r['data'], true); return $r ?: []; }
function qz_obs(mysqli $c, string $nov, string $w = ''): array { qz_ensure($c); $o = d_rows($c, "SELECT * FROM qr_obyekt WHERE nov='$nov' AND aktiv=1$w ORDER BY ad, id"); foreach ($o as &$r) $r['d'] = (array)json_decode((string)$r['data'], true); return $o; }
function qz_url(string $u): string { $u = trim($u); if ($u === '') return ''; if (!preg_match('~^https?://~i', $u)) $u = 'https://' . $u; return filter_var($u, FILTER_VALIDATE_URL) && strlen($u) <= 400 ? $u : '!'; }
/** Əlavə et və ya düzəlt ($id > 0). [ok, mesaj, id] */
function qz_ob_yaz(mysqli $c, string $nov, int $id, array $f, int $uid): array {
    qz_ensure($c); if (!isset(QZ_NOV[$nov])) return [false, 'Növ tanınmadı.', 0]; $ad = mb_substr(trim((string)($f['ad'] ?? '')), 0, $nov === 'Y' ? 80 : 120); $q = mb_substr(trim((string)($f['qeyd'] ?? '')), 0, 255); $d = []; $mid = 0;
    if ($nov === 'L') { $mid = (int)($f['material_id'] ?? 0); $m = d_one($c, "SELECT ad, olcu FROM materiallar WHERE id=$mid"); if (!$m) return [false, 'Materialı siyahıdan seçin.', 0]; $ad = trim($m['ad'] . ' ' . $m['olcu']); }
    if ($ad === '') return [false, 'Adını yazın.', 0];
    if ($nov === 'Z') { $d = ['servis' => max(0, (int)($f['servis'] ?? 0)), 'bicaq' => max(0, (int)($f['bicaq'] ?? 0))]; }
    if ($nov === 'R' || $nov === 'N') { $u = qz_url((string)($f['url'] ?? '')); if ($u === '!') return [false, 'Link düzgün deyil. axca.az-dakı səhifəni açıb ünvanını köçürün.', 0]; if ($nov === 'N' && $u === '') return [false, 'axca.az-dakı səhifənin linkini yazın.', 0]; $d = ['url' => $u]; if ($nov === 'R') $d['sahe'] = in_array($f['sahe'] ?? '', ['laminant_rengi', 'mdf_rengi', 'metal_rengi'], true) ? $f['sahe'] : 'laminant_rengi'; }
    if ($nov !== 'L' && d_one($c, "SELECT id FROM qr_obyekt WHERE nov='$nov' AND aktiv=1 AND id<>$id AND ad='" . $c->real_escape_string($ad) . "'")) return [false, '«' . $ad . '» artıq var.', 0];
    $j = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $say = $id || !in_array($nov, ['L', 'A'], true) ? 1 : max(1, min(100, (int)($f['say'] ?? 1))); $ids = [];
    if ($id) { $e = qz_ob($c, $id, $nov); if (!$e) return [false, 'Tapılmadı.', 0]; $st = $c->prepare('UPDATE qr_obyekt SET ad=?, qeyd=?, data=? WHERE id=?'); $st->bind_param('sssi', $ad, $q, $j, $id); $st->execute(); $st->close();
        if ($nov === 'Y' && $e['ad'] !== $ad) foreach (['materiallar', 'detal_anbar', 'qr_paket'] as $t) if (d_col($c, $t, 'yer')) { $st = $c->prepare("UPDATE $t SET yer=? WHERE yer=?"); $st->bind_param('ss', $ad, $e['ad']); $st->execute(); $st->close(); } return [true, 'Yadda saxlanıldı.', $id]; }
    $s = ['Z' => 'isleyir', 'L' => 'anbar'][$nov] ?? ''; $st = $c->prepare("INSERT INTO qr_obyekt (nov, ad, qeyd, data, status, material_id, son1, son2, created_at) VALUES (?, ?, ?, ?, ?, NULLIF(?,0), IF('$nov'='Z',CURDATE(),NULL), IF('$nov'='Z',CURDATE(),NULL), NOW())");
    for ($i = 1; $i <= $say; $i++) { $a = $nov === 'A' && $say > 1 ? $ad . ' ' . $i : $ad; $st->bind_param('sssssi', $nov, $a, $q, $j, $s, $mid); $st->execute(); $ids[] = (int)$st->insert_id; } $st->close();
    return [true, QZ_NOV[$nov] . ' əlavə olundu' . ($say > 1 ? ': ' . $say . ' ədəd' : '') . '. Etiketini çap edin.', $ids[0], implode(',', array_map(fn($x) => $nov . '-' . $x, $ids))];
}
function qz_ob_sil(mysqli $c, int $id, string $nov): array { $r = qz_ob($c, $id, $nov); if (!$r) return [false, 'Tapılmadı.']; if ($nov === 'A' && $r['user_id']) return [false, 'Alət ' . iz_ad($c, (int)$r['user_id']) . ' adlı işçidədir. Əvvəl qaytarılsın.']; if ($nov === 'L' && $r['status'] === 'kesim') return [false, 'List kəsimdədir. Əvvəl bitirin və ya geri qaytarın.']; $c->query("UPDATE qr_obyekt SET aktiv=0 WHERE id=$id"); return [true, 'Siyahıdan çıxarıldı.']; }

function qz_alet(mysqli $c, array $U, int $id, string $a, int $kime = 0): array {
    $r = qz_ob($c, $id, 'A'); if (!$r || !$r['aktiv']) return [false, 'Alət tapılmadı.']; $h = (int)$r['user_id']; $u = $U['uid']; $rx = $U['staff'] || $U['anbar'];
    if ($a === 'ver') { if (!$kime) return [false, 'İşçini seçin.']; if ($kime !== $u && !$rx) return [false, 'Başqasına yalnız anbarçı və ya admin verir.']; if (!d_one($c, "SELECT id FROM users WHERE id=$kime")) return [false, 'İşçi tapılmadı.']; if ($h === $kime) return [false, 'Alət onsuz da ' . iz_ad($c, $h) . ' adlı işçidədir.'];
        $c->query("UPDATE qr_obyekt SET user_id=$kime, vaxt=NOW() WHERE id=$id"); qz_log($c, "A-$id", ($h ? iz_ad($c, $h) . ' → ' : '') . iz_ad($c, $kime) . ' götürdü', $u); return [true, $r['ad'] . ': ' . iz_ad($c, $kime) . ' götürdü.']; }
    if (!$h) return [false, 'Alət onsuz da yerindədir.']; if (!$rx && (qz_ayar($c, 'qz_alet') === 'anbar' || $h !== $u)) return [false, $h !== $u ? 'Bu alət ' . iz_ad($c, $h) . ' adlı işçidədir, onu özü qaytarmalıdır.' : 'Aləti anbarçı qəbul etməlidir: etiketi ona göstərin.'];
    $c->query("UPDATE qr_obyekt SET user_id=NULL, vaxt=NULL WHERE id=$id"); qz_log($c, "A-$id", iz_ad($c, $h) . ' qaytardı', $u); return [true, $r['ad'] . ' qaytarıldı.'];
}
/** Dəzgahın növbəti tarixləri: [['Servis', 'Y-m-d', günə qalan], ...] */
function qz_dezgah_vaxt(array $r): array { $o = []; foreach ([['Servis', 'servis', 'son1'], ['Bıçaq dəyişmə', 'bicaq', 'son2']] as [$n, $k, $s]) { $g = (int)($r['d'][$k] ?? 0); if ($g > 0 && $r[$s]) { $t = strtotime($r[$s] . " +$g days"); $o[] = [$n, date('Y-m-d', $t), (int)floor(($t - strtotime('today')) / 86400)]; } } return $o; }
function qz_dezgah(mysqli $c, array $U, int $id, string $a, string $m): array {
    $r = qz_ob($c, $id, 'Z'); if (!$r || !$r['aktiv']) return [false, 'Dəzgah tapılmadı.']; $u = $U['uid']; $m = mb_substr(trim($m), 0, 200); $k = "Z-$id";
    if ($a === 'servis' || $a === 'bicaq') { $c->query('UPDATE qr_obyekt SET ' . ($a === 'servis' ? 'son1' : 'son2') . "=CURDATE() WHERE id=$id"); qz_log($c, $k, ($a === 'servis' ? 'Servis edildi' : 'Bıçaq dəyişildi') . ($m !== '' ? ': ' . $m : ''), $u); return [true, 'Yazıldı.']; }
    if ($a === 'nasaz') { if ($m === '') return [false, 'Nasazlığı qısa yazın.']; $st = $c->prepare("UPDATE qr_obyekt SET status='nasaz', qeyd=?, vaxt=NOW() WHERE id=?"); $st->bind_param('si', $m, $id); $st->execute(); $st->close(); qz_log($c, $k, 'Nasazlıq: ' . $m, $u); qz_tg('🛠 Dəzgah nasazdır: ' . $r['ad'] . "\n" . $m . "\n" . iz_ad($c, $u)); return [true, 'Nasazlıq bildirildi.']; }
    if ($r['status'] !== 'nasaz') return [false, 'Dəzgah onsuz da işləyir.']; $c->query("UPDATE qr_obyekt SET status='isleyir', qeyd='', vaxt=NULL WHERE id=$id"); qz_log($c, $k, 'Düzəldi' . ($m !== '' ? ': ' . $m : ''), $u); return [true, 'Dəzgah yenidən işləyir.'];
}
/** Rəfdə olanlar: [['kod','ad','say','url'], ...] */
function qz_ref(mysqli $c, string $ad): array {
    $o = []; $e = $c->real_escape_string($ad);
    if (d_col($c, 'materiallar', 'yer')) foreach (d_rows($c, "SELECT id, ad, olcu, vahid, stok_say FROM materiallar WHERE yer='$e' ORDER BY ad") as $r) $o[] = ['M-' . $r['id'], trim($r['ad'] . ' ' . $r['olcu']), rtrim(rtrim(number_format((float)$r['stok_say'], 3, '.', ''), '0'), '.') . ' ' . an_vahid((string)$r['vahid'])];
    if (d_table($c, 'detal_anbar')) foreach (d_rows($c, "SELECT * FROM detal_anbar WHERE yer='$e' AND status='var' ORDER BY kod") as $r) $o[] = [(string)$r['kod'], ($r['tip'] === 'qaliq' ? 'Qalıq' : $r['ad']) . ' · ' . $r['material'] . ' ' . da_size($r), max(1, (int)$r['say']) . ' ədəd'];
    foreach (d_rows($c, "SELECT k.id, k.no, k.sifaris_id FROM qr_paket k WHERE k.yer='$e' AND k.yuk_at IS NULL ORDER BY k.sifaris_id, k.no") as $r) $o[] = ['K-' . $r['id'], 'Paket ' . $r['no'] . ', sifariş ' . (qz_order($c, (int)$r['sifaris_id'])['kod'] ?? ''), '1 ədəd'];
    return $o;
}
function qz_ref_qoy(mysqli $c, array $U, int $yid, string $kod): array {
    require_once __DIR__ . '/anbar_qr_lib.php'; require_once __DIR__ . '/detal_lib.php'; $r = qz_ob($c, $yid, 'Y'); if (!$r || !$r['aktiv']) return [false, 'Əvvəl rəfin QR kodunu oxudun.']; $y = (string)$r['ad'];
    if ($kod !== '' && $kod[0] === 'K') { $id = qz_id($kod); $k = d_one($c, "SELECT * FROM qr_paket WHERE id=$id"); if (!$k || !qz_order_ok($c, $U, (int)$k['sifaris_id'])) return [false, 'Paket tapılmadı.']; $st = $c->prepare('UPDATE qr_paket SET yer=? WHERE id=?'); $st->bind_param('si', $y, $id); $st->execute(); $st->close(); qz_log($c, $kod, 'Yeri: ' . $y, $U['uid'], (int)$k['sifaris_id']); return [true, 'Paket ' . $k['no'] . ' → ' . $y]; }
    if (!$U['staff'] && !$U['anbar']) return [false, 'Malın yerini anbarçı yazır.']; $it = an_item($c, an_kod($kod)); if (!$it) return [false, 'Bu rejimdə malın və ya paketin etiketini oxudun.'];
    if ($it['tip'] === 'M') { an_q_ensure($c); $st = $c->prepare('UPDATE materiallar SET yer=? WHERE id=?'); $st->bind_param('si', $y, $it['id']); $st->execute(); $st->close(); } else da_set($c, $it['id'], 'yer', $y); return [true, trim($it['ad'] . ' ' . $it['olcu']) . ' → ' . $y];
}
/** Bütöv list: kəsimə ver / geri qaytar / bitdi (qalıqlarla). */
function qz_list(mysqli $c, array $U, int $id, string $a, array $f): array {
    require_once __DIR__ . '/usta_lib.php'; require_once __DIR__ . '/anbar_qr_lib.php'; require_once __DIR__ . '/detal_lib.php'; $r = qz_ob($c, $id, 'L'); if (!$r || !$r['aktiv']) return [false, 'List tapılmadı.']; $u = $U['uid']; $mid = (int)$r['material_id']; $rx = $U['staff'] || $U['anbar'];
    if ($a === 'ver') {
        if ($r['status'] !== 'anbar') return [false, 'Bu list artıq kəsimə verilib.']; $oid = al_order($c, (string)($f['sif'] ?? '')); if ($oid < 0) return [false, 'Sifariş tapılmadı. Siyahıdan seçin.']; if (!$oid) return [false, 'Hansı sifarişə gedir? Sifarişi seçin.'];
        if (!$rx) { $ok = false; foreach (['L', 'M'] as $t) { $k = qz_adim_task($c, $oid, $t, 'kesim'); if ($k && tk_can_act($c, $k, $u, false)) $ok = true; } if (!$ok) return [false, 'Bu sifarişin kəsimi sizə aid deyil.']; } $o = qz_order($c, $oid);
        return al_tx($c, function () use ($c, $id, $mid, $oid, $o, $u) { $c->query("UPDATE qr_obyekt SET status='kesim', sifaris_id=$oid, user_id=$u, vaxt=NOW() WHERE id=$id AND status='anbar'"); if ($c->affected_rows < 1) throw new RuntimeException('Bu list artıq kəsimə verilib.');
            [$ok, $m] = an_adjust($c, $mid, 'cixis', 1, 'List L-' . $id . ' kəsimə: sifariş ' . $o['kod'], $u); if (!$ok) throw new RuntimeException($m); [, $art] = al_sif_ver($c, $oid, $mid, 1, 'List L-' . $id); $c->query("UPDATE qr_obyekt SET data='" . $c->real_escape_string((string)json_encode(['art' => $art])) . "' WHERE id=$id"); qz_log($c, "L-$id", 'Kəsimə verildi: sifariş ' . $o['kod'], $u, $oid); return 'List kəsimə yazıldı. ' . $m; });
    }
    if ($r['status'] !== 'kesim') return [false, $r['status'] === 'bitdi' ? 'Bu list artıq işlənib.' : 'List anbardadır.']; if (!$rx && (int)$r['user_id'] !== $u) return [false, 'Bu listi ' . iz_ad($c, (int)$r['user_id']) . ' götürüb.']; $oid = (int)$r['sifaris_id'];
    if ($a === 'geri') return al_tx($c, function () use ($c, $id, $mid, $oid, $u, $r) { $c->query("UPDATE qr_obyekt SET status='anbar', sifaris_id=NULL, user_id=NULL, vaxt=NULL WHERE id=$id AND status='kesim'"); if ($c->affected_rows < 1) throw new RuntimeException('Artıq geri qaytarılıb.'); [$ok, $m] = an_adjust($c, $mid, 'giris', 1, 'List L-' . $id . ' kəsimdən qayıtdı', $u); if (!$ok) throw new RuntimeException($m); al_sif_geri($c, $oid, $mid, 1, (float)($r['d']['art'] ?? 1)); qz_log($c, "L-$id", 'Anbara qayıtdı', $u, $oid); return 'List anbara qayıtdı. ' . $m; });
    $Q = []; $sah = 0; $mt = d_one($c, "SELECT * FROM materiallar WHERE id=$mid"); preg_match('/(\d{3,4})\s*[x×*]\s*(\d{3,4})(?:\s*[x×*]\s*(\d{1,2}(?:[.,]\d)?))?/ui', $r['ad'], $z); $lw = (int)($z[1] ?? 0); $lh = (int)($z[2] ?? 0);
    for ($i = 1; $i <= 3; $i++) { $x = (int)($f["uz$i"] ?? 0); $y = (int)($f["en$i"] ?? 0); if (!$x && !$y) continue; if ($x <= 0 || $y <= 0) return [false, "Qalıq $i: uzunluğu və eni yazın."]; if ($lw && (max($x, $y) > max($lw, $lh) || min($x, $y) > min($lw, $lh))) return [false, "Qalıq $i listdən böyükdür."]; $Q[] = [$x, $y]; $sah += $x * $y; }
    if ($lw && $sah > $lw * $lh) return [false, 'Qalıqların cəmi listdən böyükdür.']; $c->query("UPDATE qr_obyekt SET status='bitdi' WHERE id=$id AND status='kesim'"); if ($c->affected_rows < 1) return [false, 'Bu list artıq işlənib.']; $K = [];
    foreach ($Q as [$x, $y]) { $w = da_add($c, ['tip' => 'qaliq', 'uzun' => $x, 'en' => $y, 'material' => (string)($mt['ad'] ?? $r['ad']), 'qalinliq' => isset($z[3]) ? str_replace(',', '.', $z[3]) : 18], $u); if ($w[0]) $K[] = (string)(d_one($c, 'SELECT kod FROM detal_anbar WHERE id=' . (int)$w[2])['kod'] ?? ''); }
    $f1 = $lw ? (int)round(100 - $sah * 100 / ($lw * $lh)) : 0; $c->query("UPDATE qr_obyekt SET data='" . $c->real_escape_string((string)json_encode(['istifade' => $f1, 'qaliq' => array_values(array_filter($K))])) . "' WHERE id=$id");
    qz_log($c, "L-$id", 'İşləndi' . ($lw ? ', ' . $f1 . '% istifadə' : '') . ($K ? ', qalıq: ' . implode(', ', $K) : ''), $u, $oid); return [true, 'List işləndi' . ($lw ? ': ' . $f1 . '% istifadə olundu' : '') . '.' . ($K ? ' Qalıq anbara yazıldı: ' . implode(', ', $K) . '. Etiketini çap edin.' : '')];
}

/* ---------- işçi kartı ---------- */
function qz_isde(mysqli $c, int $w): array { return d_table($c, 'isci_giris_cixis') ? (d_one($c, "SELECT * FROM isci_giris_cixis WHERE user_id=$w AND cixis_vaxti IS NULL AND giris_vaxti>=DATE_SUB(NOW(), INTERVAL 18 HOUR) ORDER BY id DESC LIMIT 1") ?: []) : []; }
/** Giriş-çıxış. $a: in | out | '' (özü seç) */
function qz_davam(mysqli $c, array $U, int $w, string $a = ''): array {
    require_once __DIR__ . '/maas_lib.php'; mz_ensure($c); if ($w <= 0 || !d_one($c, "SELECT id FROM users WHERE id=$w")) return [false, 'İşçi tapılmadı.']; $u = $U['uid'];
    if (!$U['staff'] && !$U['anbar'] && !$U['kiosk'] && !($w === $u && qz_ayar($c, 'qz_davam') === 'ozu')) return [false, 'Giriş-çıxışı admin, anbarçı və ya sex monitoru kartı oxudub yazır.'];
    $op = qz_isde($c, $w); $ad = iz_ad($c, $w); if ($a === '') $a = $op ? 'out' : 'in'; $s = d_one($c, "SELECT GREATEST(COALESCE(giris_vaxti,'2000-01-01'), COALESCE(cixis_vaxti,'2000-01-01')) t, NOW() n FROM isci_giris_cixis WHERE user_id=$w ORDER BY id DESC LIMIT 1");
    if ($s && strtotime($s['n']) - strtotime($s['t']) < 120) return [false, $ad . ': indicə yazılıb (' . date('H:i', strtotime($s['t'])) . ').'];
    if ($a === 'in') { if ($op) return [false, $ad . ' artıq işdədir (' . qz_dt($op['giris_vaxti']) . ').']; $c->query("INSERT INTO isci_giris_cixis (user_id, giris_vaxti, kaynak) VALUES ($w, NOW(), 'qr')"); }
    else { if (!$op) return [false, $ad . ': açıq giriş yoxdur.']; $c->query("UPDATE isci_giris_cixis SET cixis_vaxti=NOW(), kaynak='qr' WHERE id=" . (int)$op['id']); }
    qz_log($c, "U-$w", $a === 'in' ? 'İşə gəldi' : 'İşdən getdi', $u); return [true, $ad . ($a === 'in' ? ': işə gəldi, ' : ': işdən getdi, ') . date('H:i') . '.'];
}

/* ---------- rəng → sifariş ---------- */
const QZ_SAHE = ['laminant_rengi' => 'Laminant rəngi', 'mdf_rengi' => 'MDF rəngi', 'metal_rengi' => 'Metal rəngi'];
function qz_reng(mysqli $c, array $U, int $id, string $sif, string $sahe): array {
    require_once __DIR__ . '/alis_lib.php'; if (!$U['staff']) return [false, 'Rəngi sifarişə yalnız admin yazır.']; $r = qz_ob($c, $id, 'R'); if (!$r) return [false, 'Nümunə tapılmadı.']; $oid = al_order($c, $sif); if ($oid <= 0) return [false, 'Sifarişi siyahıdan seçin.'];
    if (!isset(QZ_SAHE[$sahe]) || !d_col($c, 'sifarisler', $sahe)) return [false, 'Bu sahə sifarişdə yoxdur.']; $o = qz_order($c, $oid); $e = trim((string)($o[$sahe] ?? '')); $ad = (string)$r['ad'];
    $st = $c->prepare("UPDATE sifarisler SET $sahe=? WHERE id=?"); $st->bind_param('si', $ad, $oid); if (!$st->execute()) return [false, 'Yazılmadı: ' . $st->error]; $st->close(); qz_log($c, "R-$id", QZ_SAHE[$sahe] . ': ' . ($e !== '' ? $e . ' → ' : '') . $ad, $U['uid'], $oid); return [true, 'Sifariş ' . $o['kod'] . ', ' . QZ_SAHE[$sahe] . ': ' . $ad . ($e !== '' && $e !== $ad ? ' (əvvəl: ' . $e . ')' : '') . '.'];
}

/* ---------- zəmanət ---------- */
function qz_zem_token(int $id, string $kod): string { return substr(hash_hmac('sha256', 'zem|' . $id . '|' . $kod, o_track_secret()), 0, 16); }
function qz_zem_url(array $o): string { return qz_host() . '/zemanet.php?i=' . (int)$o['id'] . '&k=' . qz_zem_token((int)$o['id'], (string)$o['kod']); }
function qz_catdi(mysqli $c, int $oid): string { $t = d_table($c, 'catdirilma_setir') ? (string)(d_one($c, "SELECT bitme_vaxti t FROM catdirilma_setir WHERE sifaris_id=$oid AND status='catdi' ORDER BY id DESC LIMIT 1")['t'] ?? '') : ''; if ($t !== '' || !d_table($c, 'sifaris_tapshiriq')) return $t; $r = d_one($c, "SELECT COUNT(*) n, SUM(status<>'bitdi') o, MAX(bitme) t FROM sifaris_tapshiriq WHERE sifaris_id=$oid"); return $r && (int)$r['n'] > 0 && !(int)$r['o'] ? (string)$r['t'] : ''; }

/** Etiket: ['kod','url','ust','bas','ad','z'=>[sətirlər]] və ya null. W-<sifariş> — müştəri üçün zəmanət etiketi. */
function qz_etiket(mysqli $c, array $U, string $kod): ?array {
    qz_ensure($c); $id = qz_id($kod); $rx = $U['staff'] || $U['anbar']; $url = qz_host() . '/qr.php?k=' . $kod; $B = fn($ust, $bas, $ad, $z) => ['kod' => $kod, 'url' => $url, 'ust' => (string)$ust, 'bas' => (string)$bas, 'ad' => (string)$ad, 'z' => array_values(array_filter(array_map('strval', $z)))];
    switch ($kod[0]) {
        case 'P': $p = qz_part($c, $kod); if (!$p || !qz_order_ok($c, $U, $p['oid'])) return null; $o = qz_order($c, $p['oid']); return $o ? $B('№ ' . $o['kod'], $p['olcu'], $p['ad'], [$p['mat'], $p['band'] ?: 'PVS yoxdur', $p['say'] > 1 ? $p['n'] . '/' . $p['say'] . ' ədəd' : '']) : null;
        case 'S': $o = qz_order($c, $id); if (!$o || !qz_order_ok($c, $U, $id)) return null; return $B('Sifariş', '№ ' . $o['kod'], $o['mehsul'], ['Çertyoj, ölçü və mərhələ üçün oxudun']);
        case 'K': $k = d_one($c, "SELECT * FROM qr_paket WHERE id=$id"); $o = $k ? qz_order($c, (int)$k['sifaris_id']) : []; if (!$o || !qz_order_ok($c, $U, (int)$k['sifaris_id'])) return null; return $B('Sifariş ' . $o['kod'], 'Paket ' . $k['no'] . '/' . count(qz_paketler($c, (int)$k['sifaris_id'])), $o['mehsul'], [$k['ad'], trim((string)($o['unvan'] ?? ''))]);
        case 'W': $o = qz_order($c, $id); if (!$o || !$U['staff']) return null; $a = (int)qz_ayar($c, 'qz_zem'); $x = $B('axca.az', $a ? 'Zəmanət ' . $a . ' ay' : 'Sifariş ' . $o['kod'], $o['mehsul'], [$a ? 'Sifariş ' . $o['kod'] : '', 'Problem olsa, oxudub bizə yazın']); $x['url'] = qz_zem_url($o); $x['gizli'] = 1; return $x;
        case 'U': if (!$rx || !($w = d_one($c, "SELECT id, rol FROM users WHERE id=$id"))) return null; return $B('İşçi kartı', iz_ad($c, $id), (string)$w['rol'], ['AXCA']);
        case 'F': if (!$rx || !d_table($c, 'qaime')) return null; $q = d_one($c, "SELECT * FROM qaime WHERE id=$id"); return $q ? $B('Qaimə', $q['qaime_tarix'] ? date('d.m.Y', strtotime($q['qaime_tarix'])) : 'F-' . $id, (string)$q['tedarikci'], []) : null;
    }
    if (!$rx) return null; $r = qz_ob($c, $id, $kod[0]); if (!$r || !$r['aktiv']) return null; $n = $kod[0];
    return $B(QZ_NOV[$n], $n === 'Y' ? $r['ad'] : '', $n === 'Y' ? '' : $r['ad'], $n === 'N' ? ['Qiyməti, rəngləri və ölçüləri üçün oxudun'] : ($n === 'R' ? ['Bəyəndinizsə, bu kodu menecerə göstərin'] : ($n === 'Z' ? ['Nasazlıq varsa, oxudub yazın'] : ($n === 'L' ? [$r['qeyd']] : [$r['qeyd']]))));
}
/** Menyudakı qırmızı say: itmiş detal + nasaz dəzgah + vaxtı keçmiş servis */
function qz_say(mysqli $c): int { if (!d_table($c, 'qr_detal')) return 0; $n = count(qz_itkiler($c)); foreach (qz_obs($c, 'Z') as $z) { if ($z['status'] === 'nasaz') $n++; foreach (qz_dezgah_vaxt($z) as $v) if ($v[2] <= 0) $n++; } return $n; }
