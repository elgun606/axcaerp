<?php
declare(strict_types=1);
/**
 * inc/anbar_qr_lib.php - anbarın ortaq hissələri: bölmə menyusu, alış (say + qiymət → anbar), QR kodlar, sayım, hazır aksesuar siyahısı.
 * QR-ın içi: https://<erp>/anbar_qr.php?k=M-12 (material) və ya ?k=Q-0012 (qalıq) — telefonun öz kamerası da açır.
 */
require_once __DIR__ . '/anbar_lib.php';
require_once __DIR__ . '/detal_lib.php';
require_once __DIR__ . '/alis_lib.php';

const AN_VAHID = ['eded' => 'ədəd', 'metr' => 'metr', 'list' => 'list', 'cut' => 'cüt', 'dest' => 'dəst', 'qutu' => 'qutu', 'kq' => 'kq', 'litr' => 'litr', 'm2' => 'm²'];
function an_vahid(string $v): string { return AN_VAHID[$v] ?? ($v !== '' ? $v : 'ədəd'); }
function an_pul(float $v): string { return number_format($v, 2, '.', ' '); }
/** Bir ədədin qiyməti: 1.20, amma şurup kimi ucuz mallarda 0.015 */
function an_qiy(float $v): string { return (string)preg_replace('/(\.\d\d\d*?)0+$/', '$1', number_format($v, 4, '.', ' ')); }

/** Hazır aksesuar siyahısı: [kateqoriya => [[ad, ölçü, vahid], …]] — istifadəçi lazım olanları işarələyib əlavə edir (qalıq 0). */
const AN_HAZIR = [
    'Petlələr' => [['Petlə nakladnoy', '35 mm', 'eded'], ['Petlə yarım-nakladnoy', '35 mm', 'eded'], ['Petlə vkladnoy', '35 mm', 'eded'], ['Petlə damperli nakladnoy', '35 mm', 'eded'], ['Petlə şüşə qapı üçün', '26 mm', 'eded'], ['Bas-aç (push) mexanizmi', '', 'eded']],
    'Relslər' => [['Şarikli rels', '300 mm', 'cut'], ['Şarikli rels', '350 mm', 'cut'], ['Şarikli rels', '400 mm', 'cut'], ['Şarikli rels', '450 mm', 'cut'], ['Şarikli rels', '500 mm', 'cut'], ['Gizli rels damperli', '450 mm', 'cut'], ['Gizli rels damperli', '500 mm', 'cut'], ['Kupe relsi (üst-alt)', '', 'metr'], ['Kupe çarx dəsti', '', 'dest']],
    'Tutacaqlar' => [['Tutacaq', '96 mm', 'eded'], ['Tutacaq', '128 mm', 'eded'], ['Tutacaq', '160 mm', 'eded'], ['Tutacaq', '192 mm', 'eded'], ['Tutacaq düymə', '', 'eded'], ['Qola profil L', '4.1 m', 'eded'], ['Qola profil C', '4.1 m', 'eded']],
    'Ayaq və plintus' => [['Mətbəx ayağı', '100 mm', 'eded'], ['Mebel ayağı', '', 'eded'], ['Sokol (plintus)', '100 mm', 'metr'], ['Sokol klipsi', '', 'eded'], ['Təkər', '', 'eded']],
    'Bərkidici' => [['Konfirmat', '7×50', 'eded'], ['Minifiks dəsti', '', 'dest'], ['Şkant', '8×30', 'eded'], ['Şurup', '3.5×16', 'eded'], ['Şurup', '4×30', 'eded'], ['Künc bərkidici', '', 'eded'], ['Üst modul asqısı', '', 'eded'], ['Rəf dayağı', '', 'eded']],
    'Qaldırıcı mexanizmlər' => [['Qazlift', '80 N', 'eded'], ['Qazlift', '100 N', 'eded'], ['Qaldırıcı HK', '', 'dest']],
    'Şkaf içi aksesuar' => [['Asılqan borusu', '3 m', 'eded'], ['Boru tutucusu', '', 'eded'], ['Qaşıq qabı', '', 'eded'], ['Boşqab quruducu', '', 'eded'], ['Səbət (çəkilən)', '', 'eded'], ['LED lent', '5 m', 'eded'], ['LED blok', '', 'eded']],
    'Kromka' => [['Kromka PVC ağ', '0.4×22', 'metr'], ['Kromka PVC ağ', '1×22', 'metr'], ['Kromka PVC ağ', '2×22', 'metr']],
    'Listlər' => [['LDSP ağ', '2800×2070×18', 'list'], ['MDF', '2800×2070×18', 'list'], ['HDF arxalıq ağ', '2800×2070×3', 'list']],
    'Yapışqan və silikon' => [['Kontakt yapışqan', '', 'litr'], ['Silikon', '280 ml', 'eded'], ['Kromka yapışqanı', '', 'kq']],
];

function an_q_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true; an_ensure($c); da_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS anbar_sayim (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(120) NOT NULL DEFAULT '', basladi DATETIME NOT NULL, bitdi DATETIME NULL, status VARCHAR(8) NOT NULL DEFAULT 'aciq', user_id INT NULL, netice TEXT NULL, KEY s (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS anbar_sayim_setir (id INT AUTO_INCREMENT PRIMARY KEY, sayim_id INT NOT NULL, kod VARCHAR(20) NOT NULL, sistem DECIMAL(12,3) NOT NULL DEFAULT 0, sayilan DECIMAL(12,3) NOT NULL DEFAULT 0, tarix DATETIME NOT NULL, user_id INT NULL, UNIQUE KEY sk (sayim_id, kod)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (d_rows($c, "SHOW COLUMNS FROM materiallar WHERE Field IN ('vahid_qiymet','vahid')") as $r) {   // 0.015 ₼-lik mallar üçün 4 rəqəm; köhnə bazada vahid ENUM ola bilər
        if ($r['Field'] === 'vahid_qiymet' && preg_match('/^decimal\(\d+,([0-3])\)/i', (string)$r['Type'])) $c->query('ALTER TABLE materiallar MODIFY vahid_qiymet DECIMAL(12,4) NULL DEFAULT 0');
        if ($r['Field'] === 'vahid' && stripos((string)$r['Type'], 'enum') === 0) $c->query("ALTER TABLE materiallar MODIFY vahid VARCHAR(10) NULL DEFAULT 'eded'");
    }
    if (!d_col($c, 'materiallar', 'yer')) $c->query("ALTER TABLE materiallar ADD COLUMN yer VARCHAR(80) NOT NULL DEFAULT ''");
}

/** Anbarın bölmələri — bütün anbar səhifələrinin üstündə eyni menyu. */
function an_nav(string $on): void {
    $c = $GLOBALS['conn']; $p = iz_perm($c, (int)($_SESSION['user_id'] ?? 0)); require_once __DIR__ . '/usta_lib.php'; $n1 = $p['tesdiq'] ? iz_say($c) : 0; $n2 = us_say($c); $b = fn($n) => $n ? '<em>' . $n . '</em>' : '';
    $t = ['anbar' => ['anbar.php', 'bi-box-seam', 'Aksesuar və material'], 'detal' => ['detal_anbar.php', 'bi-layers', 'List qalığı və detal'], 'alis' => ['anbar_alis.php', 'bi-bag-plus', 'Alış'], 'qr' => ['anbar_qr.php', 'bi-qr-code-scan', 'QR oxut, qəbul'], 'usta' => ['usta_aksesuar.php', 'bi-person-gear', 'Ustalar' . $b($n2)], 'etiket' => ['anbar_etiket.php', 'bi-printer', 'Etiket çapı'], 'alinmali' => ['alinmalilar.php', 'bi-cart', 'Alınmalılar'], 'tesdiq' => ['anbar_tesdiq.php', 'bi-check2-square', 'Təsdiqlər' . $b($n1)]];
    if (!$p['admin']) unset($t['anbar'], $t['detal'], $t['alinmali']);
    echo '<style>.an-nav em{font-style:normal;background:#dc2626;color:#fff;border-radius:99px;padding:1px 7px;font-size:12px}</style>';
    echo '<style>.an-nav{display:flex;gap:6px;overflow-x:auto;padding:2px 0 10px;margin-bottom:6px;scrollbar-width:none}.an-nav::-webkit-scrollbar{display:none}.an-nav a{flex:0 0 auto;display:flex;align-items:center;gap:7px;padding:10px 14px;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--text);text-decoration:none;font-weight:600;font-size:14px}.an-nav a.on{background:var(--s1);border-color:var(--s1);color:#fff}</style><nav class="an-nav" aria-label="Anbar bölmələri">';
    foreach ($t as $k => [$h, $i, $l]) echo '<a href="' . $h . '"' . ($k === $on ? ' class="on" aria-current="page"' : '') . '><i class="bi ' . $i . '"></i>' . $l . '</a>';
    echo '</nav><script>(function(){var a=document.querySelector(".an-nav .on");if(a)a.parentNode.scrollLeft=a.offsetLeft-60})()</script>';
}

/** Yazılan/oxudulan mətndən kod: «M-12», «Q-0003», ERP linki və ya Şkaf Cızımın öz etiketi (#d=…). */
function an_kod(string $s): string {
    $s = trim($s);
    if (preg_match('~#d=([A-Za-z0-9_-]{4,2000})~', $s, $m)) { $j = json_decode((string)base64_decode(strtr($m[1], '-_', '+/')), true); if (is_array($j) && preg_match('/^[QD]-\d{1,8}$/', (string)($j['q'] ?? ''))) return (string)$j['q']; }
    if (preg_match('~(?:^|[?&]k=|\s)([MQD])-?(\d{1,8})(?=$|[#&\s])~i', $s, $m)) { $p = strtoupper($m[1]); return $p === 'M' ? 'M-' . (int)$m[2] : $p . '-' . str_pad((string)(int)$m[2], 4, '0', STR_PAD_LEFT); }
    return '';
}
/** Kod → göstəriləcək məlumat (JSON üçün) və ya null */
function an_item(mysqli $c, string $kod): ?array {
    if ($kod === '') return null; $p = $kod[0];
    if ($p === 'M') {
        $r = d_one($c, 'SELECT * FROM materiallar WHERE id=' . (int)substr($kod, 2)); if (!$r) return null;
        $kat = an_cats($c)[(int)($r[an_catcol($c)] ?? 0)] ?? ''; $q = round((float)$r['stok_say'], 3); $f = (float)$r['vahid_qiymet'];
        return ['kod' => 'M-' . (int)$r['id'], 'tip' => 'M', 'id' => (int)$r['id'], 'ad' => (string)$r['ad'], 'olcu' => (string)($r['olcu'] ?? ''), 'kat' => $kat, 'yer' => (string)($r['yer'] ?? ''), 'vahid' => an_vahid((string)$r['vahid']), 'say' => $q, 'qiymet' => $f, 'cem' => round(max(0, $q) * $f, 2), 'var' => true, 'limit' => (float)$r['limit_say']];
    }
    $r = d_one($c, "SELECT * FROM detal_anbar WHERE kod='" . $c->real_escape_string($kod) . "'"); if (!$r) return null;
    $live = $r['status'] === 'var';
    return ['kod' => (string)$r['kod'], 'tip' => $r['tip'] === 'qaliq' ? 'Q' : 'D', 'id' => (int)$r['id'], 'ad' => ($r['tip'] === 'qaliq' ? 'List qalığı' : (string)$r['ad']) . ' · ' . $r['material'], 'olcu' => da_size($r) . ' mm', 'kat' => (string)$r['kateqoriya'], 'yer' => (string)$r['yer'], 'vahid' => 'ədəd', 'say' => $live ? max(1, (int)$r['say']) : 0, 'qiymet' => 0, 'cem' => 0, 'var' => $live, 'limit' => 0, 'tex' => da_tex_text($r)];
}

/**
 * Alış: sətirlər «yolda» yazılır, qiymət yenilənir; mal gələndə skanla qəbul olunur ($h['indi'] — mal artıq buradadır, dərhal qəbul). Hamısı bir əməliyyatdır.
 * $rows: [['mid','ad','olcu','kat','vahid','q','qiymet'(vahid),'cem']]; $h: tedarikci, tarix, odenis ('' | nagd | nisye), due, hara ('anbar' | 'ust'), sif (sifariş kodu), indi
 * Qaytarır [ok, mesaj, sened, cəmi]
 */
function an_buy(mysqli $c, array $h, array $rows, int $uid): array {
    an_q_ensure($c); $ted = mb_substr(trim((string)($h['tedarikci'] ?? '')), 0, 120);
    $tarix = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($h['tarix'] ?? '')) ? (string)$h['tarix'] : date('Y-m-d');
    [$x, $yer, $oid] = al_dest($c, (string)($h['hara'] ?? ''), (string)($h['sif'] ?? '')); if ($x !== '') return [false, $x, '', 0]; $indi = !empty($h['indi']);
    $L = [];
    foreach (array_values($rows) as $i => $r) {
        $ad = trim((string)($r['ad'] ?? '')); $mid = (int)($r['mid'] ?? 0); $q = an_q($r['q'] ?? 0); $f = an_q($r['qiymet'] ?? 0); $cem = round((float)str_replace([' ', ','], ['', '.'], (string)($r['cem'] ?? '0')), 2);
        if ($mid <= 0 && $ad === '' && $q <= 0) continue;
        $n = $i + 1; if ($mid <= 0 && mb_strlen($ad) < 2) return [false, $n . '-ci sətir: malın adını yazın.', '', 0];
        if ($q <= 0) return [false, $n . '-ci sətir: sayı yazın.', '', 0];
        if ($f < 0 || $cem < 0) return [false, $n . '-ci sətir: qiymət mənfi ola bilməz.', '', 0];
        if ($cem <= 0) $cem = round($q * $f, 2); elseif ($f <= 0 || abs($q * $f - $cem) > .011) $f = round($cem / $q, 4);   // ümumi məbləğ üstündür
        $L[] = ['mid' => $mid, 'ad' => $ad, 'q' => $q, 'f' => $f, 'cem' => $cem] + $r;
    }
    if (!$L) return [false, 'Ən azı bir mal yazın.', '', 0];
    if (empty($h['tekrar'])) { $M = []; foreach ($L as $r) { $m = $r['mid'] ?: (int)an_tap($c, $r['ad'], (string)($r['olcu'] ?? '')); if (!$m) { $M = []; break; } $M[$m] = round(($M[$m] ?? 0) + $r['q'], 3); } if ($x = al_oxsar($c, $M, $tarix, '', (string)($h['tedarikci'] ?? ''))) return [false, 'Eyni mallar və saylarla alış artıq yazılıb. Təkrar deyilsə, aşağıda «Bu, başqa alışdır» işarələyib yenidən yazın.', '', 0, $x]; }
    $pay = (string)($h['odenis'] ?? ''); if ($pay !== '') { require_once __DIR__ . '/xerc_lib.php'; xr_ensure($c); }
    $sum = 0.0; $names = []; $sen = al_no();
    $c->begin_transaction();
    try {
        foreach ($L as $r) {
            $mid = $r['mid'];
            if ($mid <= 0) {   // yeni mal
                if (!($x = an_tap($c, $r['ad'], (string)($r['olcu'] ?? '')))) {   // eyni mal varsa yeni kod yaranmır, onun sayı artır
                    [$ok, $x] = an_add_material($c, $r['ad'], (int)($r['kat'] ?? 0), '', mb_substr(trim((string)($r['olcu'] ?? '')), 0, 80), (string)($r['vahid'] ?? 'eded'), 0, 0, 0, $uid);
                    if (!$ok) throw new RuntimeException((string)$x);
                }
                $mid = (int)$x;
            }
            $m = d_one($c, "SELECT ad FROM materiallar WHERE id=$mid"); if (!$m) throw new RuntimeException('Material tapılmadı.');
            if ($r['f'] > 0) $c->query('UPDATE materiallar SET vahid_qiymet=' . round($r['f'], 4) . " WHERE id=$mid");
            $id = al_line($c, $sen, $mid, $r['q'], $r['f'], $ted, $tarix, $yer, $oid, $uid); if ($indi) al_take($c, $id, $r['q'], $yer, $oid, $uid);
            $sum += $r['cem']; $names[] = $m['ad'];
        }
        if ($pay !== '' && $sum > 0) {
            [$ok, $x] = xr_add($c, ['tarix' => $tarix, 'mebleg' => $sum, 'tip' => 'Material', 'alt' => 'Anbar alışı', 'ad' => mb_substr(implode(', ', array_unique($names)), 0, 250), 'qeyd' => 'Anbar alışı ' . $sen . ($ted !== '' ? ' · ' . $ted : ''), 'is_nisye' => $pay === 'nisye' ? 1 : 0, 'nisye_supplier' => $ted, 'nisye_due' => (string)($h['due'] ?? '')], $uid);
            if (!$ok) throw new RuntimeException((string)$x); $c->query("UPDATE anbar_alis SET xerc_id=(SELECT MAX(id) FROM gunluk_xercler WHERE qeyd LIKE 'Anbar alışı $sen%') WHERE sened='$sen'");
        }
        $c->commit();
    } catch (Throwable $e) { $c->rollback(); return [false, 'Alış yazılmadı: ' . $e->getMessage(), '', 0]; }
    return [true, count($L) . ($indi ? ($yer === 'ust' ? ' mal ustanovkaya yazıldı' : ' mal anbara daxil oldu') : ' mal alışa yazıldı') . ', cəmi ' . an_pul($sum) . ' ₼.' . ($pay === 'nagd' ? ' Xərclərə yazıldı.' : ($pay === 'nisye' ? ' Xərclərə nisyə kimi yazıldı.' : '')), $sen, $sum];
}

/** Hazır siyahıdan seçilənləri əlavə et: ['kateqoriya|sıra', …]. Olanlar keçilir. */
function an_hazir_add(mysqli $c, array $sel, int $uid): array {
    $n = 0; $skip = 0;
    foreach ($sel as $s) { [$k, $i] = array_pad(explode('|', (string)$s, 2), 2, ''); $x = AN_HAZIR[$k][(int)$i] ?? null; if (!$x || $i === '') continue; an_add_material($c, $x[0], 0, $k, $x[1], $x[2], 0, 0, 0, $uid)[0] ? $n++ : $skip++; }
    return [$n > 0, $n . ' mal siyahıya əlavə olundu (qalıq 0).' . ($skip ? ' ' . $skip . '-i artıq var idi.' : '')];
}

/* ---------- Sayım ---------- */
function an_say_open(mysqli $c): array { an_q_ensure($c); return d_one($c, "SELECT * FROM anbar_sayim WHERE status='aciq' ORDER BY id DESC LIMIT 1"); }
function an_say_start(mysqli $c, int $uid): array {
    if ($o = an_say_open($c)) return $o; $u = $uid > 0 ? $uid : null; $ad = 'Sayım ' . date('d.m.Y');
    $st = $c->prepare('INSERT INTO anbar_sayim (ad, basladi, user_id) VALUES (?, NOW(), ?)'); $st->bind_param('si', $ad, $u); $st->execute(); $st->close(); return an_say_open($c);
}
/** Sayılan miqdarı yaz; $plus — əvvəl sayılanın üstünə (mal iki yerdədirsə). Qalıq hələ dəyişmir. */
function an_say_set(mysqli $c, int $sid, string $kod, float $q, bool $plus, int $uid): array {
    $it = an_item($c, $kod); if (!$it) return [false, 'Kod tapılmadı.']; if ($q < 0) return [false, 'Say mənfi ola bilməz.'];
    $kod = $it['kod']; $e = $c->real_escape_string($kod); $old = d_one($c, "SELECT * FROM anbar_sayim_setir WHERE sayim_id=$sid AND kod='$e'");
    if ($it['tip'] === 'Q') $q = $q > 0 ? 1 : 0; elseif ($it['tip'] === 'D') $q = round($q); if ($plus && $old && $it['tip'] !== 'Q') $q += (float)$old['sayilan'];
    $q = round($q, 3); $s = (float)$it['say']; $u = $uid > 0 ? $uid : null;
    $st = $c->prepare('INSERT INTO anbar_sayim_setir (sayim_id, kod, sistem, sayilan, tarix, user_id) VALUES (?,?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE sistem=VALUES(sistem), sayilan=VALUES(sayilan), tarix=NOW(), user_id=VALUES(user_id)');
    $st->bind_param('isddi', $sid, $kod, $s, $q, $u); $st->execute(); $st->close();
    return [true, $it['ad'] . ': ' . an_fmt($q) . ' ' . $it['vahid'] . ' sayıldı'];
}
/** Sayımın vəziyyəti: sayılanlar (fərqlə) və sayılmayanlar. */
function an_say_state(mysqli $c, int $sid): array {
    $done = []; $sum = 0.0; $seen = [];
    foreach (d_rows($c, "SELECT * FROM anbar_sayim_setir WHERE sayim_id=$sid ORDER BY tarix DESC, id DESC") as $r) {
        $it = an_item($c, (string)$r['kod']); if (!$it) continue; $seen[$it['kod']] = 1; $f = round((float)$r['sayilan'] - (float)$r['sistem'], 3); $sum += $f * $it['qiymet'];
        $done[] = ['kod' => $it['kod'], 'ad' => $it['ad'], 'olcu' => $it['olcu'], 'vahid' => $it['vahid'], 'sistem' => (float)$r['sistem'], 'sayilan' => (float)$r['sayilan'], 'ferq' => $f, 'pul' => round($f * $it['qiymet'], 2)];
    }
    $left = [];
    foreach (d_rows($c, 'SELECT id, ad, olcu, stok_say FROM materiallar WHERE stok_say>0 ORDER BY ad') as $m) if (!isset($seen['M-' . $m['id']])) $left[] = ['kod' => 'M-' . $m['id'], 'ad' => (string)$m['ad'], 'olcu' => (string)($m['olcu'] ?? ''), 'say' => (float)$m['stok_say']];
    foreach (d_rows($c, "SELECT * FROM detal_anbar WHERE status='var' ORDER BY kod") as $d) if (!isset($seen[$d['kod']])) $left[] = ['kod' => (string)$d['kod'], 'ad' => ($d['tip'] === 'qaliq' ? 'List qalığı' : $d['ad']) . ' · ' . $d['material'], 'olcu' => da_size($d), 'say' => (float)$d['say']];
    return ['done' => $done, 'left' => $left, 'pul' => round($sum, 2)];
}
/** Bitir: fərqlər qalığa tətbiq olunur (sayımdan sonra olan giriş-çıxış itmir). $miss — tapılmayan list qalıqları anbardan çıxarılsın. */
function an_move(mysqli $c, string $kod, int $d, float $q, int $uid): array {   // əl ilə giriş (+1) / çıxış (−1)
    $it = an_item($c, $kod); if (!$it) return [false, 'Tapılmadı.']; if ($q <= 0) return [false, 'Sayı yazın.']; if ($it['tip'] !== 'M' && floor($q) != $q) return [false, 'Detalın sayı tam rəqəm olmalıdır.'];
    return $it['tip'] === 'M' ? an_adjust($c, $it['id'], $d > 0 ? 'giris' : 'cixis', $q, $d > 0 ? 'QR ilə giriş' : 'QR ilə çıxış', $uid) : da_move($c, $it['id'], $d * ($it['tip'] === 'Q' ? 1 : (int)$q), $d > 0 ? 'QR ilə qaytarıldı' : 'QR ilə istifadə', $uid);
}
function an_say_finish(mysqli $c, int $sid, bool $miss, int $uid): array {
    $s = d_one($c, "SELECT * FROM anbar_sayim WHERE id=$sid AND status='aciq'"); if (!$s) return [false, 'Açıq sayım yoxdur.'];
    $st = an_say_state($c, $sid); if (!$st['done']) return [false, 'Hələ heç nə sayılmayıb.']; $n = 0; $gone = 0;
    $c->begin_transaction();
    try {
        $c->query("UPDATE anbar_sayim SET status='bitdi', bitdi=NOW() WHERE id=$sid AND status='aciq'"); if ($c->affected_rows < 1) throw new RuntimeException('Sayım artıq bitirilib.');
        foreach ($st['done'] as $d) {
            if (abs($d['ferq']) < .0005) continue; $it = an_item($c, $d['kod']); if (!$it) continue; $q = 'Sayım #' . $sid . ': sistem ' . an_fmt($d['sistem']) . ', sayıldı ' . an_fmt($d['sayilan']);
            if ($it['tip'] === 'M') an_adjust($c, $it['id'], 'sayim', max(0, $it['say'] + $d['ferq']), $q, $uid);
            else { $k = $it['tip'] === 'Q' ? ($d['ferq'] < 0 ? -1 : 1) : (int)max(-$it['say'], $d['ferq']); if ($k !== 0) da_move($c, $it['id'], $k, $q, $uid); }
            $n++;
        }
        if ($miss) foreach ($st['left'] as $d) if ($d['kod'][0] === 'Q') { $it = an_item($c, $d['kod']); if ($it && $it['var'] && da_move($c, $it['id'], -1, 'Sayım #' . $sid . ': tapılmadı', $uid)[0]) $gone++; }
        $j = json_encode(['say' => count($st['done']), 'duzelis' => $n, 'pul' => $st['pul'], 'itib' => $gone], JSON_UNESCAPED_UNICODE); $q = $c->prepare('UPDATE anbar_sayim SET netice=? WHERE id=?'); $q->bind_param('si', $j, $sid); $q->execute(); $q->close();
        $c->commit();
    } catch (Throwable $e) { $c->rollback(); return [false, $e->getMessage()]; }
    return [true, count($st['done']) . ' mal sayıldı, ' . $n . ' qalıq düzəldildi (' . ($st['pul'] >= 0 ? '+' : '−') . an_pul(abs($st['pul'])) . ' ₼).' . ($gone ? ' ' . $gone . ' list qalığı tapılmadı və anbardan çıxarıldı.' : '')];
}
