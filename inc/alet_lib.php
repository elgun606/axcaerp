<?php
declare(strict_types=1);
/**
 * inc/alet_lib.php - alətlərin hərəkəti (A-<id> etiketi, qr_obyekt nov='A').
 * alet_hereket: hər çıxış bir sətir — kim aparıb (user_id), hara (yer: ust — ustanovka | sex; sifaris_id), nə vaxt çıxıb (ver_at, ver_u — kim oxudub),
 * nə vaxt fabrikə gəlib (al_at, al_u). al_nov: fabrik — fabrikə qayıtdı | kecid — fabrikə gəlmədən başqasına və ya başqa ustanovkaya keçdi.
 * Açıq sətir (al_at IS NULL) = alət indi oradadır. qr_obyekt.user_id / vaxt həmişə açıq sətirlə eynidir.
 */
const TL_HAL = ['temir' => 'Təmirdədir', 'itib' => 'İtib'];

function tl_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true; qz_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS alet_hereket (id INT AUTO_INCREMENT PRIMARY KEY, alet_id INT NOT NULL, user_id INT NOT NULL, yer VARCHAR(4) NOT NULL DEFAULT 'sex', sifaris_id INT NOT NULL DEFAULT 0, ver_at DATETIME NOT NULL, ver_u INT NOT NULL DEFAULT 0, al_at DATETIME NULL, al_u INT NOT NULL DEFAULT 0, al_nov VARCHAR(8) NOT NULL DEFAULT '', KEY a (alet_id, al_at), KEY u (user_id, al_at), KEY s (sifaris_id), KEY v (ver_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // bu sistemdən əvvəl götürülmüş alətlər: açıq sətri yoxdursa yaradılır
    $c->query("INSERT INTO alet_hereket (alet_id, user_id, yer, ver_at, ver_u) SELECT o.id, o.user_id, 'sex', COALESCE(o.vaxt, NOW()), o.user_id FROM qr_obyekt o WHERE o.nov='A' AND o.user_id>0 AND NOT EXISTS (SELECT 1 FROM alet_hereket h WHERE h.alet_id=o.id AND h.al_at IS NULL)");
}
function tl_aciq(mysqli $c, int $id): array { tl_ensure($c); return d_one($c, "SELECT * FROM alet_hereket WHERE alet_id=$id AND al_at IS NULL ORDER BY id DESC LIMIT 1") ?: []; }
function tl_muddet(string $a, ?string $b = null): string { $s = max(0, ($b ? strtotime($b) : time()) - strtotime($a)); $g = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60); return $g ? $g . ' gün' . ($h ? ' ' . $h . ' saat' : '') : ($h ? $h . ' saat' . ($m ? ' ' . $m . ' dəq' : '') : max(1, $m) . ' dəq'); }
function tl_yer(mysqli $c, array $h): string { static $m = []; $o = (int)$h['sifaris_id']; if ($o) { $m[$o] = $m[$o] ?? (string)(d_one($c, "SELECT sifaris_id k FROM sifarisler WHERE id=$o")['k'] ?? $o); return 'Ustanovka, sifariş № ' . $m[$o]; } return $h['yer'] === 'ust' ? 'Ustanovka' : 'Sex'; }
/** Vaxtı keçib? Ustanovka və sex üçün ayrı müddət. */
function tl_gec(mysqli $c, array $h): bool { $g = (int)qz_ayar($c, $h['yer'] === 'ust' ? 'qz_alet_ust' : 'qz_alet_gun'); return $g > 0 && time() - strtotime($h['ver_at']) >= $g * 86400; }

/** Seçim siyahısı: ['ust' => gedən sifarişlər, 'son' => qalan açıq sifarişlər, 'std' => standart seçim]. Müştəri adı yalnız adminə görünür. */
function tl_yerler(mysqli $c, array $U): array {
    $del = (d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '') . (d_col($c, 'sifarisler', 'arxiv') ? ' AND s.arxiv=0' : ''); $a = []; $b = []; $men = []; tk_ensure($c);
    $ad = function (int $id) use ($c, $U): string { $o = qz_order($c, $id); return $o ? '№ ' . $o['kod'] . ($o['mehsul'] !== '' ? ' · ' . $o['mehsul'] : '') . ($U['staff'] && trim((string)($o['musteri_adi'] ?? '')) !== '' ? ' · ' . trim((string)$o['musteri_adi']) : '') : ''; };
    if (d_table($c, 'catdirilma_setir')) { $d = qz_surucu($c, $U['uid']); foreach (d_rows($c, "SELECT l.sifaris_id i, l.surucu_id d FROM catdirilma_setir l JOIN sifarisler s ON s.id=l.sifaris_id WHERE l.status='yolda'$del ORDER BY l.id DESC LIMIT 60") as $r) { $a[(int)$r['i']] = 1; if ($d && (int)$r['d'] === $d) $men[] = (int)$r['i']; } }
    foreach (d_rows($c, "SELECT t.* FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE (t.nov LIKE '%catdirilma%' OR t.nov LIKE '%qurasdirma%' OR t.nov LIKE '%ustanovka%') AND t.status IN ('aktiv','icrada')$del ORDER BY t.id DESC LIMIT 60") as $t) { $a[(int)$t['sifaris_id']] = 1; if ($U['uid'] > 0 && tk_can_act($c, $t, $U['uid'], false)) $men[] = (int)$t['sifaris_id']; }
    foreach (d_rows($c, "SELECT s.id FROM sifarisler s WHERE 1$del ORDER BY s.id DESC LIMIT 80") as $r) if (!isset($a[(int)$r['id']])) $b[(int)$r['id']] = 1;
    $men = array_values(array_unique($men)); foreach ([&$a, &$b] as &$L) foreach ($L as $i => $_) { $x = $ad($i); if ($x === '') unset($L[$i]); else $L[$i] = $x; } unset($L);
    $son = $U['uid'] > 0 ? tl_son($c, $U['uid']) : ''; $std = $son !== '' && ($son === 'sex' || $son === 'ust' || isset($a[(int)$son]) || isset($b[(int)$son])) ? $son : (count($men) === 1 ? (string)$men[0] : 'ust');
    if ($std === 'ust' && qz_ayar($c, 'qz_alet_sif') === 'mecbur') $std = ''; return ['ust' => $a, 'son' => $b, 'std' => $std];
}
/** Son 3 saatda hara aparırdı: eyni yükləmədə yeri hər dəfə seçməsin */
function tl_son(mysqli $c, int $u): string { tl_ensure($c); $r = d_one($c, "SELECT yer, sifaris_id FROM alet_hereket WHERE user_id=$u AND al_at IS NULL AND ver_at>DATE_SUB(NOW(), INTERVAL 3 HOUR) ORDER BY id DESC LIMIT 1"); return $r ? ((int)$r['sifaris_id'] ? (string)$r['sifaris_id'] : (string)$r['yer']) : ''; }
function tl_yer_sec(mysqli $c, array $U, string $name, string $id = ''): string {
    $Y = tl_yerler($c, $U); $o = fn($v, $l) => '<option value="' . $v . '"' . ((string)$v === $Y['std'] ? ' selected' : '') . '>' . axca_h($l) . '</option>'; $m = qz_ayar($c, 'qz_alet_sif') === 'mecbur';
    $h = '<select class="inp" name="' . $name . '"' . ($id !== '' ? ' id="' . $id . '"' : '') . '>' . ($m ? '<option value="">Sifarişi seçin</option>' : $o('ust', 'Ustanovka, sifarişsiz')) . $o('sex', 'Ustanovka deyil, sexdə işlədilir');
    foreach (['ust' => 'Ustanovkaya gedən sifarişlər', 'son' => 'Digər açıq sifarişlər'] as $k => $l) if ($Y[$k]) { $h .= '<optgroup label="' . $l . '">'; foreach ($Y[$k] as $i => $n) $h .= $o($i, $n); $h .= '</optgroup>'; } return $h . '</select>';
}
/** Formadan gələn yer: [xəta, yer, sifariş id] */
function tl_yer_oxu(mysqli $c, string $v): array {
    if ($v === 'sex') return ['', 'sex', 0]; if (ctype_digit($v) && (int)$v > 0) return qz_order($c, (int)$v) ? ['', 'ust', (int)$v] : ['Sifariş tapılmadı.', '', 0];
    return qz_ayar($c, 'qz_alet_sif') === 'mecbur' ? ['Hansı sifarişə gedir? Sifarişi seçin.', '', 0] : ['', 'ust', 0];
}

/** $a: ver — $kime aparır ($yer: sex | ust | sifariş id) · al — fabrikə qayıtdı */
function qz_alet(mysqli $c, array $U, int $id, string $a, int $kime = 0, string $yer = 'sex'): array {
    require_once __DIR__ . '/alis_lib.php'; tl_ensure($c); $u = $U['uid']; $rx = $U['staff'] || $U['anbar']; $evvel = 0; $ad = '';
    if ($a === 'ver') { if (!$kime) return [false, 'İşçini seçin.']; if ($kime !== $u && !$rx) return [false, 'Başqasına yalnız anbarçı və ya admin verir.']; if (!d_one($c, "SELECT id FROM users WHERE id=$kime")) return [false, 'İşçi tapılmadı.']; [$x, $y, $oid] = tl_yer_oxu($c, $yer); if ($x !== '') return [false, $x]; }
    $r = al_tx($c, function () use ($c, $id, $a, $kime, $u, $rx, &$y, &$oid, &$evvel, &$ad) {
        $r = d_one($c, "SELECT * FROM qr_obyekt WHERE id=$id AND nov='A' AND aktiv=1 FOR UPDATE"); if (!$r) throw new RuntimeException('Alət tapılmadı.'); $ad = (string)$r['ad']; $h = (int)$r['user_id']; $k = "A-$id"; $q = $h ? tl_aciq($c, $id) : [];
        $bagla = fn(string $n) => $c->query("UPDATE alet_hereket SET al_at=NOW(), al_u=$u, al_nov='$n' WHERE alet_id=$id AND al_at IS NULL");
        if ($a === 'ver') {
            if ($r['status'] === 'temir') throw new RuntimeException($ad . ' təmirdədir' . ($r['qeyd'] !== '' ? ' (' . $r['qeyd'] . ')' : '') . '. Əvvəl «Düzəldi» yazılmalıdır.'); $T = tl_yer($c, ['yer' => $y, 'sifaris_id' => $oid]);
            if ($h === $kime && $q && $q['yer'] === $y && (int)$q['sifaris_id'] === $oid) throw new RuntimeException($ad . ': onsuz da ' . iz_ad($c, $h) . ' adlı işçidədir (' . $T . ').');
            if ($h) $bagla('kecid'); $c->query("INSERT INTO alet_hereket (alet_id, user_id, yer, sifaris_id, ver_at, ver_u) VALUES ($id, $kime, '$y', $oid, NOW(), $u)"); $c->query("UPDATE qr_obyekt SET user_id=$kime, vaxt=NOW(), sifaris_id=NULLIF($oid,0), status='' WHERE id=$id");
            qz_log($c, $k, ($h && $h !== $kime ? iz_ad($c, $h) . ' → ' : '') . iz_ad($c, $kime) . ' götürdü: ' . $T, $u, $oid); $evvel = $h; return $ad . ': ' . iz_ad($c, $kime) . ' götürdü. ' . $T . ', ' . date('H:i') . '.';
        }
        if (!$h) { if ($r['status'] === 'itib') { $c->query("UPDATE qr_obyekt SET status='' WHERE id=$id"); qz_log($c, $k, 'Tapıldı, fabrikdədir', $u); return $ad . ' tapıldı, fabrikdədir.'; } throw new RuntimeException($ad . ': onsuz da fabrikdədir.'); }
        if (!$rx && (qz_ayar($c, 'qz_alet') === 'anbar' || $h !== $u)) throw new RuntimeException($h !== $u ? $ad . ': ' . iz_ad($c, $h) . ' adlı işçidədir, onu özü qaytarmalıdır.' : 'Aləti anbarçı qəbul etməlidir: etiketi ona göstərin.');
        $bagla('fabrik'); $c->query("UPDATE qr_obyekt SET user_id=NULL, vaxt=NULL, sifaris_id=NULL, status=IF(status='itib','',status) WHERE id=$id"); $t = $q ? tl_muddet((string)$q['ver_at']) : ''; qz_log($c, $k, iz_ad($c, $h) . ' qaytardı, fabrikdədir' . ($t !== '' ? ' (' . $t . ')' : ''), $u, (int)($q['sifaris_id'] ?? 0));
        return $ad . ' fabrikə qaytarıldı, ' . date('H:i') . '.' . ($t !== '' ? ' Çöldə olub: ' . $t . '.' : '');
    });
    if ($r[0] && $evvel && $evvel !== $kime && $evvel !== $u) iz_bildir($c, [$evvel], 'Alət sizin adınızdan silindi', $ad . ': ' . iz_ad($c, $kime) . ' götürdü.', 'qr.php?k=A-' . $id);
    elseif ($r[0] && $a === 'ver' && $kime !== $u) iz_bildir($c, [$kime], 'Sizə alət verildi', $r[1], 'qr.php?k=A-' . $id);
    return $r;
}
/** Vəziyyət: temir | itib | '' (düzəldi / tapıldı) */
function tl_hal(mysqli $c, array $U, int $id, string $s, string $qeyd): array {
    tl_ensure($c); $r = qz_ob($c, $id, 'A'); if (!$r || !$r['aktiv']) return [false, 'Alət tapılmadı.']; $rx = $U['staff'] || $U['anbar']; $u = $U['uid']; $qeyd = mb_substr(trim($qeyd), 0, 150);
    if (!$rx && (int)$r['user_id'] !== $u) return [false, 'Bunu aləti götürən işçi, anbarçı və ya admin yazır.'];
    if ($s === '') { if ($r['status'] === '') return [false, 'Alət onsuz da qaydasındadır.']; if (!$rx) return [false, 'Bunu anbarçı və ya admin yazır.']; $c->query("UPDATE qr_obyekt SET status='' WHERE id=$id"); qz_log($c, "A-$id", $r['status'] === 'temir' ? 'Düzəldi' : 'Tapıldı', $u); return [true, $r['ad'] . ': qaydasındadır.']; }
    if (!isset(TL_HAL[$s])) return [false, 'Səbəbi seçin.']; if ($s === 'temir' && $qeyd === '') return [false, 'Nə xarab olub? Qısa yazın.'];
    $c->query("UPDATE qr_obyekt SET status='$s' WHERE id=$id"); $m = ($s === 'temir' ? 'Zədəlidir' : 'İtib') . ($qeyd !== '' ? ': ' . $qeyd : ''); qz_log($c, "A-$id", $m, $u, (int)$r['sifaris_id']); qz_tg('🧰 Alət: ' . $r['ad'] . "\n" . $m . ($r['user_id'] ? "\nKimdə idi: " . iz_ad($c, (int)$r['user_id']) : '') . "\nYazan: " . iz_ad($c, $u)); return [true, $r['ad'] . ': yazıldı.'];
}
/** Sifariş çatdırıldı: aləti hələ orada olan ustalara xatırlat */
function tl_xatirlat(mysqli $c, int $oid): void { try { tl_ensure($c); $L = []; foreach (d_rows($c, "SELECT h.user_id, o.ad FROM alet_hereket h JOIN qr_obyekt o ON o.id=h.alet_id AND o.aktiv=1 WHERE h.sifaris_id=$oid AND h.al_at IS NULL") as $r) $L[(int)$r['user_id']][] = $r['ad']; foreach ($L as $u => $a) iz_bildir($c, [$u], 'Alətləri yığmağı unutmayın', 'Sizdədir: ' . implode(', ', $a) . '. Fabrikə qayıdanda etiketlərini oxudun.', 'qr.php?m=aletq'); } catch (Throwable $e) { error_log('tl_xatirlat: ' . $e->getMessage()); } }
/** Hərəkət sətirləri (alətin adı ilə). $w — SQL şərti (h = alet_hereket) */
function tl_rows(mysqli $c, string $w = '1', int $n = 300): array { tl_ensure($c); return d_rows($c, "SELECT h.*, o.ad, o.status hal, o.aktiv FROM alet_hereket h JOIN qr_obyekt o ON o.id=h.alet_id WHERE $w ORDER BY h.id DESC LIMIT $n"); }
/** Üzərimdəki alətlər; [cəmi, gecikən] */
function tl_men(mysqli $c, int $u): array { $L = tl_rows($c, "h.user_id=$u AND h.al_at IS NULL AND o.aktiv=1", 200); return [count($L), count(array_filter($L, fn($h) => tl_gec($c, $h)))]; }
/** Bir çıxışın mətni (HTML): kim, hara, çıxdı → gəldi */
function tl_setir(mysqli $c, array $h, bool $ad = false): string {
    $son = !$h['al_at'] ? '<b>hələ qayıtmayıb</b>' : ($h['al_nov'] === 'kecid' ? 'başqasına və ya başqa yerə keçdi ' : 'fabrikə gəldi ') . '<b>' . qz_dt($h['al_at']) . '</b>';
    return '<div class="tl"><div><b>' . axca_h($ad ? $h['ad'] : iz_ad($c, (int)$h['user_id'])) . '</b> <small>' . axca_h(tl_yer($c, $h)) . '</small></div><div>çıxdı <b>' . qz_dt($h['ver_at']) . '</b> → ' . $son . ' <small>(' . tl_muddet((string)$h['ver_at'], $h['al_at']) . ')</small></div>'
        . ((int)$h['ver_u'] !== (int)$h['user_id'] || ($h['al_at'] && (int)$h['al_u'] !== (int)$h['user_id']) ? '<small>' . axca_h(((int)$h['ver_u'] !== (int)$h['user_id'] ? 'Verən: ' . iz_ad($c, (int)$h['ver_u']) . '. ' : '') . ($h['al_at'] && (int)$h['al_u'] !== (int)$h['user_id'] ? 'Oxudan: ' . iz_ad($c, (int)$h['al_u']) . '.' : '')) . '</small>' : '') . '</div>';
}
