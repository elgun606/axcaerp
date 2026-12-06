<?php
/** İş əmrləri üçün əlavə: avtomatik norma (tarixi vaxtdan), problem bildirişi/dayanma, usta kartı üçün sifariş təfərrüatı. */
require_once __DIR__ . '/orders_lib.php';
require_once __DIR__ . '/tasks_lib.php';
require_once __DIR__ . '/muqavile_lib.php';

function ie_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true; tk_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS is_emri_problem (id INT AUTO_INCREMENT PRIMARY KEY, tapshiriq_id INT NOT NULL, sifaris_id INT NOT NULL, user_id INT NOT NULL DEFAULT 0, novu VARCHAR(20) NOT NULL DEFAULT 'diger', qeyd TEXT, sekiller TEXT, status VARCHAR(8) NOT NULL DEFAULT 'acik', created_at DATETIME, hell_at DATETIME NULL, hell_by INT NULL, hell_qeyd TEXT, KEY t (tapshiriq_id), KEY s (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    /* geri qaytarma: status acik → yoxlama (əvvəlki masa yoxlayır) → duzelir (təsdiqləndi, düzəldilir) → hell | redd (qüsur yoxdur) */
    foreach (['hedef_id' => 'INT NULL', 'hedef_icraci' => 'INT NULL', 'hedef_bas' => 'DATETIME NULL', 'hedef_bit' => 'DATETIME NULL', 'yoxla_at' => 'DATETIME NULL', 'yoxla_by' => 'INT NULL', 'yoxla_qeyd' => 'TEXT NULL', 'ciddilik' => 'TINYINT NOT NULL DEFAULT 2', 'sehv' => 'TINYINT NULL', 'sehv_user' => 'INT NULL'] as $k => $def)
        if (!d_col($c, 'is_emri_problem', $k)) $c->query("ALTER TABLE is_emri_problem ADD COLUMN $k $def");
}
function ie_cidd(): array { return [1 => 'Yüngül', 2 => 'Orta', 3 => 'Ağır']; }
function ie_types(): array { return ['material' => 'Material çatmır / yoxdur', 'nasaz' => 'Avadanlıq nasazdır', 'olcu' => 'Ölçü / çertyoj səhvdir', 'defekt' => 'Əvvəlki mərhələdə qüsur (brak)', 'usta' => 'İşçi yoxdur / gecikir', 'diger' => 'Digər']; }

/** Eyni mərhələnin son 90 gündəki orta icra müddəti (saniyə). Ən azı 3 nümunə yoxsa 0. */
function ie_norm(mysqli $c, string $nov, string $ad): int {
    static $cache = []; $key = $nov . '|' . $ad; if (isset($cache[$key])) return $cache[$key];
    $w = $nov !== '' ? "nov='" . $c->real_escape_string($nov) . "'" : "ad='" . $c->real_escape_string($ad) . "'";
    $r = d_one($c, "SELECT COUNT(*) n, AVG(TIMESTAMPDIFF(SECOND, baslama, bitme)) a FROM sifaris_tapshiriq WHERE $w AND status='bitdi' AND baslama IS NOT NULL AND bitme IS NOT NULL AND TIMESTAMPDIFF(SECOND, baslama, bitme) BETWEEN 60 AND 172800 AND bitme > DATE_SUB(NOW(), INTERVAL 90 DAY)");
    return $cache[$key] = ($r && (int)$r['n'] >= 3) ? (int)round((float)$r['a']) : 0;
}
function ie_dur(int $sec): string { return o_dur($sec); }

/** Açıq (həll olunmamış) problem statusları. */
function ie_open_sts(): string { return "'acik','yoxlama','duzelir'"; }
/** Problemin vəziyyətini insan dilində yazır. */
function ie_state_text(array $p): string {
    $h = (string)($p['hedef_ad'] ?? '');
    return match ((string)$p['status']) {
        'yoxlama' => '⏪ «' . $h . '» mərhələsinə qaytarıldı: orada yoxlanılır',
        'duzelir' => '🔧 «' . $h . '» mərhələsində qüsur təsdiqləndi: düzəldilir',
        'redd' => '✖ «' . $h . '» mərhələsi qüsuru qəbul etmədi',
        'hell' => '✔ Həll olundu',
        default => '⚠️ Dayanıb',
    };
}

/** Açıq problemlər: tapshiriq_id (bildirən mərhələ) => [sətirlər]. */
function ie_open_problems(mysqli $c, array $taskIds = []): array {
    ie_ensure($c); $w = $taskIds ? ' AND p.tapshiriq_id IN (' . implode(',', array_map('intval', $taskIds)) . ')' : ''; $out = [];
    foreach (d_rows($c, "SELECT p.*, u.login AS uad, h.ad AS hedef_ad FROM is_emri_problem p LEFT JOIN users u ON u.id=p.user_id LEFT JOIN sifaris_tapshiriq h ON h.id=p.hedef_id WHERE p.status IN (" . ie_open_sts() . ")$w ORDER BY p.id DESC LIMIT 300") as $r) $out[(int)$r['tapshiriq_id']][] = $r;
    return $out;
}
/** Yoxlama gözləyən / düzəldilən qaytarmalar: hedef (geri qaytarılan) mərhələ id => [sətirlər]. */
function ie_review_for(mysqli $c, array $taskIds): array {
    ie_ensure($c); if (!$taskIds) return []; $out = [];
    foreach (d_rows($c, "SELECT p.*, u.login AS uad, c.ad AS src_ad, c.usta_ids AS src_usta, c.stansiya_id AS src_stn FROM is_emri_problem p LEFT JOIN users u ON u.id=p.user_id LEFT JOIN sifaris_tapshiriq c ON c.id=p.tapshiriq_id WHERE p.status IN ('yoxlama','duzelir') AND p.hedef_id IN (" . implode(',', array_map('intval', $taskIds)) . ') ORDER BY p.id DESC') as $r) $out[(int)$r['hedef_id']][] = $r;
    return $out;
}
/** Masa ekranı üçün: bu masaya və ya bu ustaya (səhv edən / təyin olunan) qaytarılmış açıq qüsurlar. */
function ie_reviews_for_desk(mysqli $c, int $sid, int $wid): array {
    ie_ensure($c); $cond = "h.stansiya_id=" . (int)$sid;
    if ($wid > 0) $cond .= " OR p.sehv_user=" . (int)$wid . " OR FIND_IN_SET(" . (int)$wid . ", REPLACE(h.usta_ids,' ',''))";
    return d_rows($c, "SELECT p.*, u.login AS uad, c.ad AS src_ad, h.ad AS hedef_ad, h.nov AS hedef_nov, h.status AS hedef_status, h.stansiya_id AS hedef_stn, s.sifaris_id AS kod, COALESCE(NULLIF(s.custom_product_name,''),'') AS pname
        FROM is_emri_problem p JOIN sifaris_tapshiriq h ON h.id=p.hedef_id LEFT JOIN sifaris_tapshiriq c ON c.id=p.tapshiriq_id LEFT JOIN users u ON u.id=p.user_id LEFT JOIN sifarisler s ON s.id=p.sifaris_id
        WHERE p.status IN ('yoxlama','duzelir') AND ($cond) ORDER BY p.id DESC LIMIT 30");
}
/** Bu masada hansı tapşırıqlar üzərində əməliyyata icazə var (öz masası + qaytarılmış qüsurlar). */
/** Bu mərhələdən əvvəl bitmiş, geri qaytarıla bilən mərhələlər (ən son bitən birinci). */
function ie_prev_candidates(mysqli $c, int $taskId): array {
    ie_ensure($c); $t = d_one($c, "SELECT sifaris_id FROM sifaris_tapshiriq WHERE id=$taskId"); if (!$t) return [];
    require_once __DIR__ . '/kenar_lib.php'; $oid = (int)$t['sifaris_id']; $out = [];
    foreach (d_rows($c, "SELECT id, ad, nov, bitme, stansiya_id FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND id<>$taskId AND status='bitdi' AND son=0 AND id NOT IN (SELECT hedef_id FROM is_emri_problem WHERE hedef_id IS NOT NULL AND status IN ('yoxlama','duzelir')) ORDER BY bitme DESC, id DESC LIMIT 8") as $r) {
        if (kn_event_of((string)$r['nov']) !== '') continue;
        $r['stn'] = (int)$r['stansiya_id'] > 0 ? st_name($c, (int)$r['stansiya_id']) : ''; $out[] = $r;
    }
    return $out;
}
function ie_admin_note(mysqli $c, string $title, string $body): void {
    if (!d_table($c, 'admin_notifications')) return;
    $nt = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('is_problem', ?, ?, 'is_emri_panel.php', 0)");
    if ($nt) { $nt->bind_param('ss', $title, $body); $nt->execute(); $nt->close(); }
}

/**
 * Problemi qeyd edir, tapşırığı dayandırır, adminlərə bildiriş göndərir.
 * $backTo > 0: bitmiş əvvəlki mərhələ geri qaytarılır (orada yoxlanılır), bu mərhələ gözləməyə keçir.
 */
function ie_problem_add(mysqli $c, int $taskId, int $uid, string $novu, string $qeyd, array $imgs, int $backTo = 0, int $cidd = 2): array {
    ie_ensure($c); $t = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE id=$taskId"); if (!$t) return [false, 'Tapşırıq tapılmadı.'];
    if (!isset(ie_cidd()[$cidd])) $cidd = 2;
    if (!isset(ie_types()[$novu])) $novu = 'diger'; $qeyd = mb_substr(trim($qeyd), 0, 2000);
    if (mb_strlen($qeyd) < 3 && $novu === 'diger') return [false, 'Problemi qısa yazın.'];
    $js = json_encode(array_values($imgs)); $oid = (int)$t['sifaris_id']; $P = null;
    if ($backTo > 0) {
        require_once __DIR__ . '/kenar_lib.php';
        if (!in_array($t['status'], ['aktiv', 'icrada'], true)) return [false, 'Geri qaytarmaq üçün bu mərhələ aktiv və ya icrada olmalıdır.'];
        if (mb_strlen($qeyd) < 3) return [false, 'Qüsuru qısa izah edin (nə səhvdir?).'];
        $P = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE id=$backTo AND sifaris_id=$oid AND status='bitdi' AND son=0");
        if (!$P || kn_event_of((string)$P['nov']) !== '') return [false, 'Seçilən əvvəlki mərhələ tapılmadı.'];
        if (d_one($c, "SELECT id FROM is_emri_problem WHERE status IN ('yoxlama','duzelir') AND (tapshiriq_id IN ($taskId,$backTo) OR hedef_id IN ($taskId,$backTo)) LIMIT 1")) return [false, 'Bu mərhələ artıq geri qaytarılıb və ya yoxlanılır.'];
    }
    $st = $c->prepare('INSERT INTO is_emri_problem (tapshiriq_id, sifaris_id, user_id, novu, qeyd, sekiller, created_at) VALUES (?,?,?,?,?,?,NOW())'); $st->bind_param('iiisss', $taskId, $oid, $uid, $novu, $qeyd, $js); $st->execute(); $pid = (int)$st->insert_id; $st->close();
    $kod = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$oid")['sifaris_id'] ?? $oid);
    if ($P) {
        $u = $c->prepare("UPDATE is_emri_problem SET status='yoxlama', hedef_id=?, hedef_bas=?, hedef_bit=?, hedef_icraci=?, ciddilik=?, sehv_user=? WHERE id=?");
        $ic = $P['icraci'] !== null ? (int)$P['icraci'] : null; $bs = $P['baslama']; $bt = $P['bitme'];
        $su = (int)($P['bitirdi_user'] ?: ($P['icraci'] ?: 0)); $su = $su > 0 ? $su : null;
        $u->bind_param('issiiii', $backTo, $bs, $bt, $ic, $cidd, $su, $pid); $u->execute(); $u->close();
        $c->query("UPDATE sifaris_tapshiriq SET status='aktiv', baslama=NULL, bitme=NULL, icraci=NULL, bitirdi_user=NULL WHERE id=$backTo AND status='bitdi'");
        $c->query("UPDATE sifaris_tapshiriq SET status='gozleyir', baslama=NULL, icraci=NULL WHERE id=$taskId");
        $kid = (int)$P['kateqoriya_id']; $sr = (int)$P['sira'];
        $c->query("UPDATE sifaris_tapshiriq SET status='gozleyir' WHERE sifaris_id=$oid AND id NOT IN ($backTo,$taskId) AND status='aktiv' AND (son=1 OR (kateqoriya_id=$kid AND (sira>$sr OR (sira=$sr AND id>$backTo))))");
        tk_notify($c, (string)$P['usta_ids'], '⏪ Qüsur bildirildi: ' . $P['ad'], "Sifariş $kod: «" . $t['ad'] . "» mərhələsi qüsur bildirdi (" . ie_types()[$novu] . ($qeyd !== '' ? ': ' . mb_substr($qeyd, 0, 160) : '') . '). Mərhələ geri qayıtdı: yoxlayın, qüsur doğrudursa düzəldin.', (string)$P['rollar'], (int)$P['stansiya_id']);
        tk_advance($c, $oid);
        ie_admin_note($c, '⏪ Geri qaytarıldı: ' . $t['ad'] . ' → ' . $P['ad'] . ' (sifariş ' . $kod . ')', ie_types()[$novu] . ($qeyd !== '' ? ': ' . mb_substr($qeyd, 0, 200) : ''));
        return [true, 'Qüsur bildirildi. «' . $P['ad'] . '» mərhələsi geri qaytarıldı və yoxlanılacaq, düzələndən sonra iş sizə qayıdacaq.'];
    }
    ie_admin_note($c, '⚠️ İş əmri problemi: ' . $t['ad'] . ' (sifariş ' . $kod . ')', ie_types()[$novu] . ($qeyd !== '' ? ': ' . mb_substr($qeyd, 0, 200) : ''));
    return [true, 'Problem bildirildi, idarəyə xəbər verildi.'];
}

/** Adi problemi (geri qaytarmasız) bağlayır. Geri qaytarılmışlar üçün ie_problem_review istifadə olunur. */
function ie_problem_resolve(mysqli $c, int $pid, int $uid, string $qeyd): bool {
    ie_ensure($c); $qeyd = mb_substr(trim($qeyd), 0, 1000);
    $st = $c->prepare("UPDATE is_emri_problem SET status='hell', hell_at=NOW(), hell_by=?, hell_qeyd=? WHERE id=? AND status IN ('acik','redd')"); $st->bind_param('isi', $uid, $qeyd, $pid); $st->execute(); $n = $st->affected_rows; $st->close(); return $n > 0;
}

/**
 * Geri qaytarılan (əvvəlki) mərhələnin yoxlaması.
 * tesdiq: qüsur doğrudur, düzəldilir. redd: qüsur yoxdur (mərhələ əvvəlki halına qayıdır, iş davam edir).
 */
function ie_problem_review(mysqli $c, int $pid, int $uid, string $decision, string $note, bool $isStaff): array {
    ie_ensure($c); $p = d_one($c, "SELECT * FROM is_emri_problem WHERE id=$pid AND status IN ('yoxlama','duzelir') AND hedef_id IS NOT NULL");
    if (!$p) return [false, 'Problem tapılmadı və ya artıq həll olunub.'];
    $hid = (int)$p['hedef_id']; $cid = (int)$p['tapshiriq_id']; $oid = (int)$p['sifaris_id'];
    $P = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE id=$hid"); $C = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE id=$cid");
    if (!$P || !$C) return [false, 'Mərhələ tapılmadı.'];
    if (!tk_can_act($c, $P, $uid, $isStaff)) return [false, 'Bu mərhələ sizə aid deyil.'];
    $note = mb_substr(trim($note), 0, 1000); $kod = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$oid")['sifaris_id'] ?? $oid);
    if ($decision === 'tesdiq') {
        if ($p['status'] !== 'yoxlama') return [false, 'Qüsur artıq təsdiqlənib.'];
        $st = $c->prepare("UPDATE is_emri_problem SET status='duzelir', sehv=1, yoxla_at=NOW(), yoxla_by=?, yoxla_qeyd=? WHERE id=? AND status='yoxlama'"); $st->bind_param('isi', $uid, $note, $pid); $st->execute(); $st->close();
        tk_notify($c, (string)$C['usta_ids'], 'Qüsur təsdiqləndi: ' . $P['ad'], "Sifariş $kod: «" . $P['ad'] . '» mərhələsi qüsuru təsdiqlədi və düzəldir. Düzələndən sonra iş sizə qayıdacaq.', (string)$C['rollar'], (int)$C['stansiya_id']);
        ie_admin_note($c, '🔧 Qüsur təsdiqləndi: ' . $P['ad'] . ' (sifariş ' . $kod . ')', 'Düzəldilir. Bildirən mərhələ: ' . $C['ad']);
        return [true, 'Qüsur təsdiqləndi. Düzəldin, sonra «Bitir» basın: iş avtomatik növbəti masaya qayıdacaq.'];
    }
    if ($decision === 'redd') {
        if (mb_strlen($note) < 3) return [false, 'Qüsur olmadığını izah edin (səbəbi yazın).'];
        $st = $c->prepare("UPDATE is_emri_problem SET status='redd', sehv=0, yoxla_at=NOW(), yoxla_by=?, yoxla_qeyd=? WHERE id=? AND status IN ('yoxlama','duzelir')"); $st->bind_param('isi', $uid, $note, $pid); $st->execute(); $n = $st->affected_rows; $st->close();
        if ($n < 1) return [false, 'Problem artıq həll olunub.'];
        if ($P['status'] !== 'bitdi') {
            $bs = $p['hedef_bas']; $bt = $p['hedef_bit'] ?: date('Y-m-d H:i:s'); $ic = $p['hedef_icraci'] !== null ? (int)$p['hedef_icraci'] : null;
            $u = $c->prepare("UPDATE sifaris_tapshiriq SET status='bitdi', baslama=?, bitme=?, icraci=?, bitirdi_user=? WHERE id=?"); $u->bind_param('ssiii', $bs, $bt, $ic, $ic, $hid); $u->execute(); $u->close();
        }
        tk_advance($c, $oid);
        tk_notify($c, (string)$C['usta_ids'], 'Qüsur rədd edildi: ' . $P['ad'], "Sifariş $kod: «" . $P['ad'] . "» mərhələsi qüsur görmədi: $note. İşə davam edə bilərsiniz.", (string)$C['rollar'], (int)$C['stansiya_id']);
        ie_admin_note($c, '✖ Qüsur rədd edildi: ' . $P['ad'] . ' (sifariş ' . $kod . ')', 'Səbəb: ' . mb_substr($note, 0, 200) . ' · Bildirən mərhələ: ' . $C['ad'] . '. Baxın, mübahisəlidirsə qərar verin.');
        return [true, 'Qüsur yoxdur qeydi yazıldı, mərhələ əvvəlki halına qayıtdı, iş növbəti masaya qaytarıldı.'];
    }
    return [false, 'Əməliyyat tanınmadı.'];
}
/** Admin: problemi səhv kimi say / saymа və ciddilik dərəcəsini dəyiş (bazadan silinmir). */
function ie_problem_flag(mysqli $c, int $pid, int $sehv, int $cidd): bool {
    ie_ensure($c); if (!isset(ie_cidd()[$cidd])) $cidd = 2; $sehv = $sehv ? 1 : 0;
    $st = $c->prepare('UPDATE is_emri_problem SET sehv=?, ciddilik=? WHERE id=? AND hedef_id IS NOT NULL'); $st->bind_param('iii', $sehv, $cidd, $pid); $st->execute(); $n = $st->affected_rows >= 0; $st->close(); return $n;
}
/** Usta üzrə göstəricilər. $days=0: bütün vaxt. */
function ie_worker_stats(mysqli $c, int $uid, int $days = 0): array {
    ie_ensure($c); $w = $days > 0 ? " AND created_at >= DATE_SUB(NOW(), INTERVAL " . (int)$days . " DAY)" : '';
    $wd = $days > 0 ? " AND bitme >= DATE_SUB(NOW(), INTERVAL " . (int)$days . " DAY)" : '';
    $done = (int)(d_one($c, "SELECT COUNT(*) n FROM sifaris_tapshiriq WHERE status='bitdi' AND (icraci=$uid OR bitirdi_user=$uid)$wd")['n'] ?? 0);
    $r = ['done' => $done, 'err' => 0, 'by' => [1 => 0, 2 => 0, 3 => 0], 'redd' => 0, 'rework' => 0, 'open' => 0, 'score' => 0];
    foreach (d_rows($c, "SELECT ciddilik, COUNT(*) n, SUM(CASE WHEN status='hell' AND hell_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, created_at, hell_at) ELSE 0 END) rw, SUM(status IN ('yoxlama','duzelir')) op FROM is_emri_problem WHERE sehv_user=$uid AND sehv=1$w GROUP BY ciddilik") as $x) {
        $k = (int)$x['ciddilik']; $r['by'][$k] = (int)$x['n']; $r['err'] += (int)$x['n']; $r['rework'] += (int)$x['rw']; $r['open'] += (int)$x['op']; $r['score'] += (int)$x['n'] * [1 => 1, 2 => 2, 3 => 4][$k];
    }
    $r['redd'] = (int)(d_one($c, "SELECT COUNT(*) n FROM is_emri_problem WHERE sehv_user=$uid AND sehv=0$w")['n'] ?? 0);
    $r['rate'] = $done > 0 ? round($r['err'] / $done * 100, 1) : 0;
    $r['level'] = $r['err'] === 0 ? ['Səhvsiz', '#16a34a'] : ($r['rate'] < 3 && $r['by'][3] === 0 ? ['Yaxşı', '#65a30d'] : ($r['rate'] < 8 ? ['Diqqət', '#d97706'] : ['Yüksək səhv', '#dc2626']));
    return $r;
}
function ie_stats_line(array $st): string {
    if ($st['err'] === 0) return '✔ səhvsiz';
    $p = []; foreach ([3 => 'ağır', 2 => 'orta', 1 => 'yüngül'] as $k => $l) if ($st['by'][$k] > 0) $p[] = $st['by'][$k] . ' ' . $l;
    return $st['err'] . ' səhv (' . implode(', ', $p) . ')';
}
function ie_save_images(string $field, int $max = 4): array {
    $out = []; if (empty($_FILES[$field]['name'])) return $out;
    $names = $_FILES[$field]['name']; $tmps = $_FILES[$field]['tmp_name']; $errs = $_FILES[$field]['error']; $sz = $_FILES[$field]['size'];
    if (!is_array($names)) { $names = [$names]; $tmps = [$tmps]; $errs = [$errs]; $sz = [$sz]; }
    $dir = __DIR__ . '/../uploads/problem/'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    foreach ($names as $i => $nm) {
        if (count($out) >= $max) break; if ($nm === '' || ($errs[$i] ?? 1) !== UPLOAD_ERR_OK || ($sz[$i] ?? 0) > 12 * 1048576) continue;
        $ext = strtolower(pathinfo((string)$nm, PATHINFO_EXTENSION)); if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || @getimagesize($tmps[$i]) === false) continue;
        $b = time() . '_' . bin2hex(random_bytes(4)) . '_' . $i; $o = $dir . $b . '.' . $ext; if (!move_uploaded_file($tmps[$i], $o)) continue; $f = $b . '.' . $ext;
        if (function_exists('o_webp') && o_webp($o, $dir . $b . '.webp')) { @unlink($o); $f = $b . '.webp'; }
        $out[] = $f;
    }
    return $out;
}

/** Usta kartı üçün: şəkillər, aksesuarlar, müştəri istəkləri, bizim istifadə. */
function ie_order_info(mysqli $c, int $oid): array {
    static $cache = []; if (isset($cache[$oid])) return $cache[$oid];
    $mq = d_table($c, 'sifaris_muqavile') ? mq_for_order($c, $oid) : [];
    return $cache[$oid] = ['imgs' => array_slice(mq_images($c, $oid), 0, 12), 'acc' => mq_accessories($c, $oid), 'istek' => trim((string)($mq['istek'] ?? '')), 'istifade' => trim((string)($mq['istifade'] ?? ''))];
}
