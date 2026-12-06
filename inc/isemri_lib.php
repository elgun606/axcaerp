<?php
/** İş əmrləri üçün əlavə: avtomatik norma (tarixi vaxtdan), problem bildirişi/dayanma, usta kartı üçün sifariş təfərrüatı. */
require_once __DIR__ . '/tasks_lib.php';
require_once __DIR__ . '/muqavile_lib.php';

function ie_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true; tk_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS is_emri_problem (id INT AUTO_INCREMENT PRIMARY KEY, tapshiriq_id INT NOT NULL, sifaris_id INT NOT NULL, user_id INT NOT NULL DEFAULT 0, novu VARCHAR(20) NOT NULL DEFAULT 'diger', qeyd TEXT, sekiller TEXT, status VARCHAR(8) NOT NULL DEFAULT 'acik', created_at DATETIME, hell_at DATETIME NULL, hell_by INT NULL, hell_qeyd TEXT, KEY t (tapshiriq_id), KEY s (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function ie_types(): array { return ['material' => 'Material çatmır / yoxdur', 'nasaz' => 'Avadanlıq nasazdır', 'olcu' => 'Ölçü / çertyoj səhvdir', 'defekt' => 'Əvvəlki mərhələdə qüsur (brak)', 'usta' => 'İşçi yoxdur / gecikir', 'diger' => 'Digər']; }

/** Eyni mərhələnin son 90 gündəki orta icra müddəti (saniyə). Ən azı 3 nümunə yoxsa 0. */
function ie_norm(mysqli $c, string $nov, string $ad): int {
    static $cache = []; $key = $nov . '|' . $ad; if (isset($cache[$key])) return $cache[$key];
    $w = $nov !== '' ? "nov='" . $c->real_escape_string($nov) . "'" : "ad='" . $c->real_escape_string($ad) . "'";
    $r = d_one($c, "SELECT COUNT(*) n, AVG(TIMESTAMPDIFF(SECOND, baslama, bitme)) a FROM sifaris_tapshiriq WHERE $w AND status='bitdi' AND baslama IS NOT NULL AND bitme IS NOT NULL AND TIMESTAMPDIFF(SECOND, baslama, bitme) BETWEEN 60 AND 172800 AND bitme > DATE_SUB(NOW(), INTERVAL 90 DAY)");
    return $cache[$key] = ($r && (int)$r['n'] >= 3) ? (int)round((float)$r['a']) : 0;
}
function ie_dur(int $sec): string { if ($sec < 60) return $sec . ' san'; $m = intdiv($sec, 60); if ($m < 60) return $m . ' dəq'; $h = intdiv($m, 60); $m %= 60; if ($h < 48) return $h . ' saat' . ($m ? ' ' . $m . ' dəq' : ''); return intdiv($h, 24) . ' gün ' . ($h % 24) . ' saat'; }

/** Açıq problemlər: tapshiriq_id => [sətirlər]. */
function ie_open_problems(mysqli $c, array $taskIds = []): array {
    ie_ensure($c); $w = $taskIds ? ' AND tapshiriq_id IN (' . implode(',', array_map('intval', $taskIds)) . ')' : ''; $out = [];
    foreach (d_rows($c, "SELECT p.*, u.login AS uad FROM is_emri_problem p LEFT JOIN users u ON u.id=p.user_id WHERE p.status='acik'$w ORDER BY p.id DESC LIMIT 300") as $r) $out[(int)$r['tapshiriq_id']][] = $r;
    return $out;
}

/** Problemi qeyd edir, tapşırığı "dayanıb" işarələyir, adminlərə bildiriş göndərir. */
function ie_problem_add(mysqli $c, int $taskId, int $uid, string $novu, string $qeyd, array $imgs): array {
    ie_ensure($c); $t = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE id=$taskId"); if (!$t) return [false, 'Tapşırıq tapılmadı.'];
    if (!isset(ie_types()[$novu])) $novu = 'diger'; $qeyd = mb_substr(trim($qeyd), 0, 2000);
    if (mb_strlen($qeyd) < 3 && $novu === 'diger') return [false, 'Problemi qısa yazın.'];
    $js = json_encode(array_values($imgs)); $oid = (int)$t['sifaris_id'];
    $st = $c->prepare('INSERT INTO is_emri_problem (tapshiriq_id, sifaris_id, user_id, novu, qeyd, sekiller, created_at) VALUES (?,?,?,?,?,?,NOW())'); $st->bind_param('iiisss', $taskId, $oid, $uid, $novu, $qeyd, $js); $st->execute(); $st->close();
    if (d_table($c, 'admin_notifications')) {
        $kod = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$oid")['sifaris_id'] ?? $oid);
        $nt = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('is_problem', ?, ?, 'is_emri_panel.php', 0)");
        if ($nt) { $ti = '⚠️ İş əmri problemi: ' . $t['ad'] . ' (sifariş ' . $kod . ')'; $bo = ie_types()[$novu] . ($qeyd !== '' ? ': ' . mb_substr($qeyd, 0, 200) : ''); $nt->bind_param('ss', $ti, $bo); $nt->execute(); $nt->close(); }
    }
    return [true, 'Problem bildirildi, idarəyə xəbər verildi.'];
}
function ie_problem_resolve(mysqli $c, int $pid, int $uid, string $qeyd): bool {
    ie_ensure($c); $qeyd = mb_substr(trim($qeyd), 0, 1000);
    $st = $c->prepare("UPDATE is_emri_problem SET status='hell', hell_at=NOW(), hell_by=?, hell_qeyd=? WHERE id=? AND status='acik'"); $st->bind_param('isi', $uid, $qeyd, $pid); $st->execute(); $n = $st->affected_rows; $st->close(); return $n > 0;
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
