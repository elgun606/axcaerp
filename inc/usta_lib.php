<?php
declare(strict_types=1);
/**
 * inc/usta_lib.php - ustaların aksesuarı: anbar → usta (təhvil) → istifadə və ya geri → anbar.
 *
 * usta_teh: nov = ver (ustaya verildi) | qay (usta qaytarır) | ist (istifadə etdi); status = gozleyir | tesdiq | imtina.
 *  - ver: mal anbardan dərhal çıxır, usta telefonunda «Aldım» basır. hazir — qalıqdan yox, sifarişə əvvəl verilmiş və ya ustanovkaya birbaşa alınmış hissə (ikinci dəfə qalıqdan çıxmır).
 *  - qay: usta göndərir, anbar götürəndə qalıq artır və sifarişin sərfi azalır. sebeb = qaliq (yararlı) | zay (yararsız, qalığa qayıtmır).
 * Ustanın üzərindəki = ver − qay − ist.
 */
require_once __DIR__ . '/alis_lib.php';

function us_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true; an_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS usta_teh (id INT AUTO_INCREMENT PRIMARY KEY, nov VARCHAR(4) NOT NULL, usta_id INT NOT NULL, sifaris_id INT NOT NULL DEFAULT 0, material_id INT NOT NULL, miqdar DECIMAL(12,3) NOT NULL, hazir DECIMAL(12,3) NOT NULL DEFAULT 0, artim DECIMAL(12,3) NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'gozleyir', sebeb VARCHAR(6) NOT NULL DEFAULT '', qeyd VARCHAR(255) NOT NULL DEFAULT '', user_id INT NOT NULL DEFAULT 0, tarix DATETIME NOT NULL, tes_uid INT NULL, tes_at DATETIME NULL, KEY u (usta_id), KEY s (sifaris_id, material_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function us_users(mysqli $c): array { us_ensure($c); $n = []; foreach (d_rows($c, "SELECT usta_id, COUNT(*) n FROM usta_teh GROUP BY usta_id") as $r) $n[(int)$r['usta_id']] = (int)$r['n']; $o = []; foreach (d_rows($c, 'SELECT id FROM users') as $r) $o[(int)$r['id']] = iz_ad($c, (int)$r['id']); uksort($o, fn($a, $b) => [($n[$b] ?? 0) > 0, $o[$a]] <=> [($n[$a] ?? 0) > 0, $o[$b]]); return $o; }
const US_SUM = "SUM(CASE nov WHEN 'ver' THEN miqdar ELSE -miqdar END)";
/** Ustanın üzərindəki say (göndərilmiş, hələ götürülməmiş qaytarma da çıxılır) */
function us_bal(mysqli $c, int $u, int $o, int $m): float { return round((float)(d_one($c, 'SELECT COALESCE(' . US_SUM . ",0) q FROM usta_teh WHERE status<>'imtina' AND usta_id=$u AND sifaris_id=$o AND material_id=$m")['q'] ?? 0), 3); }
/** Anbardan artıq çıxıb, amma heç bir ustaya yazılmayıb: sifarişə verilmiş və ya ustanovka üçün birbaşa alınmış mal */
function us_hazir(mysqli $c, int $o, int $m): float {
    us_ensure($c);
    if ($o > 0) $v = (float)(d_one($c, "SELECT COALESCE(SUM(verilen),0) q FROM sifaris_aksesuar WHERE sifaris_id=$o AND material_id=$m")['q'] ?? 0) - (float)(d_one($c, "SELECT COALESCE(SUM(IF(nov='ver',miqdar,-miqdar)),0) q FROM usta_teh WHERE sifaris_id=$o AND material_id=$m AND ((nov='ver' AND status<>'imtina') OR (nov='qay' AND status='tesdiq' AND sebeb<>'zay'))")['q'] ?? 0);
    else $v = (float)(d_one($c, "SELECT COALESCE(SUM(miqdar),0) q FROM anbar_qebul WHERE teyinat='ust' AND COALESCE(sifaris_id,0)=0 AND material_id=$m AND geri_at IS NULL")['q'] ?? 0) - (float)(d_one($c, "SELECT COALESCE(SUM(hazir),0) q FROM usta_teh WHERE nov='ver' AND status<>'imtina' AND sifaris_id=0 AND material_id=$m")['q'] ?? 0);
    return max(0, round($v, 3));
}
function us_mat(mysqli $c, int $m): array { $r = d_one($c, "SELECT id, ad, olcu, vahid, stok_say FROM materiallar WHERE id=$m FOR UPDATE"); if (!$r) throw new RuntimeException('Material tapılmadı.'); return $r; }

/** Ustaya bir və ya bir neçə mal ver: $L = [[material id, say], …] */
function us_ver(mysqli $c, int $usta, int $oid, array $L, int $uid): array {
    us_ensure($c); $w = "usta_id=$usta AND nov='ver' AND tarix>DATE_SUB(NOW(), INTERVAL 20 MINUTE)"; $son = (bool)d_one($c, "SELECT id FROM usta_teh WHERE $w AND status='gozleyir' LIMIT 1");
    $r = al_tx($c, function () use ($c, $usta, $oid, $L, $uid) {
        if (!d_one($c, "SELECT id FROM users WHERE id=$usta")) throw new RuntimeException('Ustanı seçin.'); if ($oid > 0 && !d_one($c, "SELECT id FROM sifarisler WHERE id=$oid")) throw new RuntimeException('Sifariş tapılmadı.'); $n = 0; $s = '';
        usort($L, fn($a, $b) => (int)$a[0] <=> (int)$b[0]);
        foreach ($L as [$mid, $q]) { $q = round((float)$q, 3); if ($q <= 0) continue; $s = us_ver_1($c, $usta, $oid, (int)$mid, $q, $uid); $n++; }
        if (!$n) throw new RuntimeException('Heç bir say yazılmayıb.'); return $n === 1 ? $s : $n . ' mal ' . iz_ad($c, $usta) . ' adına yazıldı.';
    });
    if ($r[0] && !$son && $usta !== $uid) iz_bildir($c, [$usta], 'Sizə aksesuar verildi', 'Siyahını yoxlayıb «Aldım» basın.', 'usta_aksesuar.php'); return $r;
}
function us_ver_1(mysqli $c, int $usta, int $oid, int $mid, float $q, int $uid): string {
    $m = us_mat($c, $mid); $h = min($q, us_hazir($c, $oid, $mid)); $s = round($q - $h, 3); $art = 0.0; $ad = trim($m['ad'] . ' ' . $m['olcu']);
    if ($s > 0) {
        if ((float)$m['stok_say'] < $s - .0005) throw new RuntimeException($ad . ': anbarda ' . an_fmt((float)$m['stok_say']) . ' var' . ($h > 0 ? ', sifarişə ayrılan ' . an_fmt($h) : '') . '. ' . an_fmt($q) . ' vermək olmaz.');
        $c->query("UPDATE materiallar SET stok_say=GREATEST(0,stok_say-$s) WHERE id=$mid"); an_hist($c, $mid, 'istifade', $s, $oid ?: null, $uid, 'Ustaya verildi: ' . iz_ad($c, $usta)); if ($oid > 0) [, $art] = al_sif_ver($c, $oid, $mid, $s, 'Ustaya verilib');
    }
    $st = $usta === $uid ? 'tesdiq' : 'gozleyir';
    if (!$c->query("INSERT INTO usta_teh (nov, usta_id, sifaris_id, material_id, miqdar, hazir, artim, status, user_id, tarix, tes_uid, tes_at) VALUES ('ver', $usta, $oid, $mid, $q, $h, $art, '$st', $uid, NOW(), " . ($st === 'tesdiq' ? "$uid, NOW()" : 'NULL, NULL') . ')')) throw new RuntimeException('Təhvil yazılmadı.');
    return $ad . ': ' . an_fmt($q) . ' ' . an_vahid((string)$m['vahid']) . ' ' . iz_ad($c, $usta) . ' adına yazıldı.';
}
/** Təhvilin cavabı: $q — ustanın real aldığı say (0 = almadı). Fərq anbara qayıdır. */
function us_ver_cavab(mysqli $c, int $id, float $q, int $uid): array {
    us_ensure($c); $t0 = null;
    $r = al_tx($c, function () use ($c, $id, $q, $uid, &$t0) {
        $t = d_one($c, "SELECT * FROM usta_teh WHERE id=$id AND nov='ver' AND status='gozleyir' FOR UPDATE"); if (!$t) throw new RuntimeException('Bu təhvil artıq cavablanıb.'); $p = iz_perm($c, $uid);
        if ((int)$t['usta_id'] !== $uid && !$p['tesdiq'] && !((int)$t['user_id'] === $uid && $q <= 0)) throw new RuntimeException('Bu təhvil sizin adınıza deyil.');
        $mid = (int)$t['material_id']; $oid = (int)$t['sifaris_id']; $m = us_mat($c, $mid); $a = round((float)$t['miqdar'], 3); $q = round($q, 3); if ($q < 0 || $q > $a + .0005) throw new RuntimeException('Say verilən ' . an_fmt($a) . ' sayından çox ola bilməz.');
        $d = round($a - $q, 3); if ($d > us_bal($c, (int)$t['usta_id'], $oid, $mid) + .0005) throw new RuntimeException('Bu maldan artıq qaytarılıb və ya istifadə olunub.');
        $h = (float)$t['hazir']; $x = min($d, round($a - $h, 3)); $art = min((float)$t['artim'], $x);   // əvvəl qalıqdan çıxan hissə geri qayıdır
        if ($x > 0) { $c->query("UPDATE materiallar SET stok_say=stok_say+$x WHERE id=$mid"); an_hist($c, $mid, 'alinma', $x, $oid ?: null, $uid, 'Usta almadı: ' . iz_ad($c, (int)$t['usta_id'])); if ($oid > 0) al_sif_geri($c, $oid, $mid, $x, $art); }
        $h = round($h - ($d - $x), 3); $c->query("UPDATE usta_teh SET miqdar=" . ($q > 0 ? $q : $a) . ', hazir=' . ($q > 0 ? $h : (float)$t['hazir']) . ', artim=artim-' . ($q > 0 ? $art : 0) . ", status='" . ($q > 0 ? 'tesdiq' : 'imtina') . "', tes_uid=$uid, tes_at=NOW()" . ($d > 0 && $q > 0 ? ", qeyd='" . an_fmt($a) . ' verilmişdi, ' . an_fmt($q) . " alındı'" : '') . " WHERE id=$id"); $t0 = $t;
        return trim($m['ad'] . ' ' . $m['olcu']) . ': ' . ($q <= 0 ? 'təhvil ləğv olundu, mal anbara qayıtdı.' : ($d > 0 ? an_fmt($q) . ' alındı, ' . an_fmt($d) . ' anbara qayıtdı.' : 'alındı.'));
    });
    if ($r[0] && $t0 && (float)$t0['miqdar'] > $q + .0005 && (int)$t0['user_id'] !== $uid) iz_bildir($c, [(int)$t0['user_id']], 'Təhvildə fərq var', iz_ad($c, (int)$t0['usta_id']) . ' · ' . $r[1], 'usta_aksesuar.php'); return $r;
}
/** Ustanın gözləyən bütün təhvillərini qəbul et */
function us_hamisi_aldim(mysqli $c, int $uid): array { us_ensure($c); $n = 0; $e = ''; foreach (d_rows($c, "SELECT id, miqdar FROM usta_teh WHERE nov='ver' AND status='gozleyir' AND usta_id=$uid") as $r) { $x = us_ver_cavab($c, (int)$r['id'], (float)$r['miqdar'], $uid); $x[0] ? $n++ : $e = $x[1]; } return [$n > 0 && $e === '', $n . ' mal alındı.' . ($e !== '' ? ' ' . $e : '')]; }
/** Usta qaytarır ($birden — anbarçı malı elə indi götürür). */
function us_qay(mysqli $c, int $usta, int $oid, int $mid, float $q, string $seb, int $uid, bool $birden = false): array {
    us_ensure($c); $id = 0; $seb = $seb === 'zay' ? 'zay' : 'qaliq'; $q = round($q, 3);
    $r = al_tx($c, function () use ($c, $usta, $oid, $mid, $q, $seb, $uid, $birden, &$id) {
        $m = us_mat($c, $mid); $b = us_bal($c, $usta, $oid, $mid); if ($q <= 0) throw new RuntimeException('Qaytarılan sayı yazın.'); if ($q > $b + .0005) throw new RuntimeException(trim($m['ad'] . ' ' . $m['olcu']) . ': ustanın üzərində ' . an_fmt($b) . ' var.');
        $c->query("INSERT INTO usta_teh (nov, usta_id, sifaris_id, material_id, miqdar, sebeb, user_id, tarix) VALUES ('qay', $usta, $oid, $mid, $q, '$seb', $uid, NOW())"); $id = (int)$c->insert_id; if ($birden) return us_qay_1($c, $id, $q, $uid);
        return trim($m['ad'] . ' ' . $m['olcu']) . ': ' . an_fmt($q) . ' qaytarma anbara göndərildi. Anbar götürəndə adınızdan silinəcək.';
    });
    if ($r[0] && !$birden) { $w = []; foreach (d_rows($c, 'SELECT id FROM users') as $u) if (iz_perm($c, (int)$u['id'])['anbar']) $w[] = (int)$u['id']; iz_bildir($c, $w, 'Usta aksesuar qaytarır', iz_ad($c, $usta) . ' · ' . $r[1], 'usta_aksesuar.php'); } return $r;
}
/** Anbar qaytarılan malı götürür: $q — real gələn say (0 = götürülmədi, ustanın adında qalır). */
function us_qay_cavab(mysqli $c, int $id, float $q, int $uid): array { us_ensure($c); return al_tx($c, fn() => us_qay_1($c, $id, round($q, 3), $uid)); }
function us_qay_1(mysqli $c, int $id, float $q, int $uid): string {
    $t = d_one($c, "SELECT * FROM usta_teh WHERE id=$id AND nov='qay' AND status='gozleyir' FOR UPDATE"); if (!$t) throw new RuntimeException('Bu qaytarma artıq işlənib.'); $a = round((float)$t['miqdar'], 3); if ($q < 0 || $q > $a + .0005) throw new RuntimeException('Usta ' . an_fmt($a) . ' qaytarır, çox yazmaq olmaz.');
    $mid = (int)$t['material_id']; $oid = (int)$t['sifaris_id']; $m = us_mat($c, $mid); $u = iz_ad($c, (int)$t['usta_id']); $ad = trim($m['ad'] . ' ' . $m['olcu']);
    $c->query('UPDATE usta_teh SET miqdar=' . ($q > 0 ? $q : $a) . ", status='" . ($q > 0 ? 'tesdiq' : 'imtina') . "', tes_uid=$uid, tes_at=NOW()" . ($q > 0 && $q < $a ? ", qeyd='" . an_fmt($a) . ' göndərilmişdi, ' . an_fmt($q) . " gəldi'" : '') . " WHERE id=$id"); if ($q <= 0) return $ad . ': götürülmədi, ustanın adında qalır.';
    an_hist($c, $mid, 'alinma', $q, $oid ?: null, $uid, 'Ustadan qayıtdı: ' . $u . ($t['sebeb'] === 'zay' ? ' (yararsız)' : ''));
    if ($t['sebeb'] === 'zay') { an_hist($c, $mid, 'istifade', $q, $oid ?: null, $uid, 'Yararsız mal silindi'); return $ad . ': ' . an_fmt($q) . ' yararsız kimi yazıldı, qalığa əlavə olunmadı.'; }
    $c->query("UPDATE materiallar SET stok_say=stok_say+$q WHERE id=$mid"); if ($oid > 0) al_sif_geri($c, $oid, $mid, $q, $q);
    return $ad . ': ' . an_fmt($q) . ' anbara qayıtdı' . ($q < $a ? ', ' . an_fmt(round($a - $q, 3)) . ' ustanın adında qalır' : '') . '.';
}
/** İstifadə olundu: $mid=0 — sifarişdəki bütün qalan mallar */
function us_ist(mysqli $c, int $usta, int $oid, int $mid, float $q, int $uid): array {
    us_ensure($c); return al_tx($c, function () use ($c, $usta, $oid, $mid, $q, $uid) {
        $n = 0; foreach ($mid ? [['material_id' => $mid]] : d_rows($c, "SELECT DISTINCT material_id FROM usta_teh WHERE usta_id=$usta AND sifaris_id=$oid ORDER BY material_id") as $r) { $i = (int)$r['material_id']; us_mat($c, $i); $b = max(0, round(us_bal($c, $usta, $oid, $i) - (float)(d_one($c, "SELECT COALESCE(SUM(miqdar),0) q FROM usta_teh WHERE nov='ver' AND status='gozleyir' AND usta_id=$usta AND sifaris_id=$oid AND material_id=$i")['q'] ?? 0), 3)); $x = $mid ? round($q, 3) : $b; if ($mid && ($x <= 0 || $x > $b + .0005)) throw new RuntimeException('Ustanın aldığı və üzərində qalan say: ' . an_fmt($b) . '.'); if ($x <= 0) continue; $c->query("INSERT INTO usta_teh (nov, usta_id, sifaris_id, material_id, miqdar, status, user_id, tarix, tes_uid, tes_at) VALUES ('ist', $usta, $oid, $i, $x, 'tesdiq', $uid, NOW(), $uid, NOW())"); $n++; }
        if (!$n) throw new RuntimeException('Üzərində mal qalmayıb.'); return $n . ' mal istifadə olunmuş kimi yazıldı.';
    });
}
const US_SEL = 'SELECT t.*, m.ad, m.olcu, m.vahid, s.sifaris_id okod, s.musteri_adi omus FROM usta_teh t JOIN materiallar m ON m.id=t.material_id LEFT JOIN sifarisler s ON s.id=t.sifaris_id ';
/** Ustaların üzərindəki mallar: [usta => [sifariş id => [sətirlər]]]. Sətir: ver, qay, ist, gonder (yoldakı qaytarma), q (qalan) */
function us_uzerinde(mysqli $c, int $usta = 0, int $oid = 0): array {
    us_ensure($c); $w = ($usta ? " AND t.usta_id=$usta" : '') . ($oid ? " AND t.sifaris_id=$oid" : ''); $o = [];
    foreach (d_rows($c, "SELECT t.usta_id, t.sifaris_id, t.material_id, m.ad, m.olcu, m.vahid, s.sifaris_id okod, s.musteri_adi omus, SUM(IF(t.nov='ver',t.miqdar,0)) ver, SUM(IF(t.nov='qay' AND t.status='tesdiq',t.miqdar,0)) qay, SUM(IF(t.nov='qay' AND t.status='gozleyir',t.miqdar,0)) gonder, SUM(IF(t.nov='ist',t.miqdar,0)) ist, SUM(IF(t.nov='ver' AND t.status='gozleyir',t.miqdar,0)) gz, MIN(t.tarix) tarix FROM usta_teh t JOIN materiallar m ON m.id=t.material_id LEFT JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.status<>'imtina'$w GROUP BY t.usta_id, t.sifaris_id, t.material_id ORDER BY t.sifaris_id DESC, m.ad") as $r) { $r['q'] = round($r['ver'] - $r['qay'] - $r['gonder'] - $r['ist'], 3); if ($oid || $r['q'] > .0005 || $r['gonder'] > .0005) $o[(int)$r['usta_id']][(int)$r['sifaris_id']][] = $r; }
    return $o;
}
/** Sifarişin veriləcək malları: ['mid','ad','lazim','hazir','stok','teklif'] */
function us_sif_lines(mysqli $c, int $oid): array {
    us_ensure($c); $o = []; $M = "SELECT m.id, m.ad, m.olcu, m.vahid, m.stok_say, SUM(a.miqdar) lz, SUM(a.verilen) vr FROM sifaris_aksesuar a JOIN materiallar m ON m.id=a.material_id WHERE a.sifaris_id=$oid GROUP BY m.id ORDER BY m.ad";
    foreach (d_rows($c, $M) as $r) { $h = us_hazir($c, $oid, (int)$r['id']); $n = max(0, round($r['lz'] - $r['vr'], 3)); $o[] = ['mid' => (int)$r['id'], 'ad' => trim($r['ad'] . ' ' . $r['olcu']), 'v' => an_vahid((string)$r['vahid']), 'lazim' => (float)$r['lz'], 'hazir' => $h, 'stok' => (float)$r['stok_say'], 'teklif' => round($h + min($n, max(0, (float)$r['stok_say'])), 3), 'bitib' => $h + $n <= .0005]; }
    return $o;
}
function us_say(mysqli $c, int $uid = 0): int { us_ensure($c); return (int)(d_one($c, "SELECT COUNT(*) n FROM usta_teh WHERE status='gozleyir' AND " . ($uid ? "nov='ver' AND usta_id=$uid" : "nov='qay'"))['n'] ?? 0); }
