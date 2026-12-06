<?php
/** Reklamasiya / defekt müraciətləri: müştəri şəxsi hesabından şəkillə bildirir, işçilər həll edir. */
require_once __DIR__ . '/musteri_lib.php';
function sk_types(): array { return ['defekt' => 'Defektli / nasaz mal', 'zedeli' => 'Daşınmada zədə', 'catismir' => 'Çatışmayan hissə', 'olcu' => 'Ölçü / rəng uyğunsuzluğu', 'diger' => 'Digər']; }
function sk_statuses(): array { return ['yeni' => ['Yeni', '#c0392b'], 'baxilir' => ['Baxılır', '#d97706'], 'hell' => ['Həll edildi', '#16a34a'], 'redd' => ['Əsassız / rədd', '#64748b']]; }
function sk_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true;
    $c->query("CREATE TABLE IF NOT EXISTS sifaris_sikayet (id INT AUTO_INCREMENT PRIMARY KEY, sifaris_id INT NOT NULL, tel9 VARCHAR(20) NOT NULL, novu VARCHAR(20) NOT NULL DEFAULT 'defekt', aciqlama TEXT, sekiller TEXT, status VARCHAR(20) NOT NULL DEFAULT 'yeni', cavab TEXT, user_login VARCHAR(60) DEFAULT '', created_at DATETIME, updated_at DATETIME NULL, KEY(sifaris_id), KEY(tel9), KEY(status)) DEFAULT CHARSET=utf8mb4");
}
/** $_FILES[$field] şəkillərini uploads/sikayet-ə yazır, fayl adları massivi qaytarır. */
function sk_save_images(string $field, int $max = 5): array {
    $out = []; if (empty($_FILES[$field]['name'])) return $out;
    $names = $_FILES[$field]['name']; $tmps = $_FILES[$field]['tmp_name']; $errs = $_FILES[$field]['error']; $sizes = $_FILES[$field]['size'];
    if (!is_array($names)) { $names = [$names]; $tmps = [$tmps]; $errs = [$errs]; $sizes = [$sizes]; }
    $dir = __DIR__ . '/../uploads/sikayet/'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    foreach ($names as $i => $nm) {
        if (count($out) >= $max) break;
        if ($nm === '' || ($errs[$i] ?? 1) !== UPLOAD_ERR_OK || ($sizes[$i] ?? 0) > 12 * 1024 * 1024) continue;
        $ext = strtolower(pathinfo((string)$nm, PATHINFO_EXTENSION)); if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) continue;
        if (@getimagesize($tmps[$i]) === false) continue;
        $base = time() . '_' . bin2hex(random_bytes(4)) . '_' . $i; $orig = $dir . $base . '.' . $ext;
        if (!move_uploaded_file($tmps[$i], $orig)) continue;
        $fin = $base . '.' . $ext;
        if (function_exists('o_webp') && o_webp($orig, $dir . $base . '.webp')) { @unlink($orig); $fin = $base . '.webp'; }
        $out[] = $fin;
    }
    return $out;
}
function sk_add(mysqli $c, int $oid, string $tel9, string $novu, string $acq, array $imgs): int {
    sk_ensure($c); if (!isset(sk_types()[$novu])) $novu = 'diger';
    $acq = mb_substr(trim($acq), 0, 3000); $js = json_encode(array_values($imgs));
    $st = $c->prepare("INSERT INTO sifaris_sikayet (sifaris_id, tel9, novu, aciqlama, sekiller, created_at) VALUES (?,?,?,?,?,NOW())");
    $st->bind_param('issss', $oid, $tel9, $novu, $acq, $js); $st->execute(); $id = (int)$st->insert_id; $st->close();
    if (d_table($c, 'admin_notifications')) {
        $kod = (string)(d_one($c, 'SELECT sifaris_id FROM sifarisler WHERE id=' . $oid)['sifaris_id'] ?? $oid);
        $nt = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('sikayet', ?, ?, ?, 0)");
        if ($nt) { $t = '⚠️ Müştəri problemi: sifariş ' . $kod; $b = sk_types()[$novu] . ': ' . mb_substr($acq, 0, 250); $l = 'sikayetler.php?id=' . $id; $nt->bind_param('sss', $t, $b, $l); $nt->execute(); $nt->close(); }
    }
    return $id;
}
/** Sifariş çatdırılıb? (bütün tapşırıqlar bitib; çatdırılma sonuncu mərhələdir) */
function sk_delivered(mysqli $c, int $oid): bool {
    if (!d_table($c, 'sifaris_tapshiriq')) return false;
    $r = d_one($c, "SELECT COUNT(*) n, SUM(status<>'bitdi') o FROM sifaris_tapshiriq WHERE sifaris_id=" . (int)$oid);
    return $r && (int)$r['n'] > 0 && (int)$r['o'] === 0;
}
function sk_open_count(mysqli $c): int { sk_ensure($c); return (int)(d_one($c, "SELECT COUNT(*) n FROM sifaris_sikayet WHERE status IN ('yeni','baxilir')")['n'] ?? 0); }
