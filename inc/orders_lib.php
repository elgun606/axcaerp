<?php
/**
 * inc/orders_lib.php - sifariş modulunun ortaq funksiyaları (köhnə sifaris_add.php-dən təmizlənib).
 * Köhnə baza strukturu ilə işləyir: sifarisler, order_statuses, sifaris_hesabat_bolmeleri, product_reservations və s.
 */
require_once __DIR__ . '/dash_lib.php';

/** Sifariş məbləği ifadəsi: qiymet * miqdar (köhnə hesabatlarla eyni qayda). */
function o_total_expr(mysqli $c, string $a = 's'): string {
    $q = "COALESCE($a.qiymet,0)";
    if (d_col($c, 'sifarisler', 'miqdar')) $q .= " * GREATEST(COALESCE($a.miqdar,1),1)";
    return "($q)";
}

/** Sifarişin avansı (köhnə sistemdə "satis" sütunu = ilkin ödəniş). */
function o_advance_expr(mysqli $c, string $a = 's'): string {
    return d_col($c, 'sifarisler', 'satis') ? "COALESCE($a.satis,0)" : "0";
}

/** Sifariş kodu: telefonun son 4 rəqəmi + (-01, -02 ...). */
function o_gen_code(mysqli $c, string $telefon): string {
    $digits = preg_replace('/\D/', '', $telefon);
    $base = substr($digits, -4);
    if ($base === '' || $base === false) $base = (string)random_int(1000, 9999);

    $like = $c->real_escape_string($base) . '%';
    $q = $c->query("SELECT sifaris_id FROM sifarisler WHERE sifaris_id LIKE '$like'
                    ORDER BY LENGTH(sifaris_id) DESC, sifaris_id DESC LIMIT 1");
    if ($q && ($r = $q->fetch_assoc())) {
        $last = (string)$r['sifaris_id'];
        if ($last === $base) return $base . '-01';
        $parts = explode('-', $last);
        if (isset($parts[1]) && ctype_digit($parts[1])) {
            return $base . '-' . str_pad((string)((int)$parts[1] + 1), 2, '0', STR_PAD_LEFT);
        }
        return $base . '-01';
    }
    return $base;
}

/** Şəkli WEBP-yə çevirir (ən çox $maxW eni). */
function o_webp(string $src, string $dst, int $maxW = 1600, int $quality = 75): bool {
    if (!function_exists('imagewebp') || !is_file($src)) return false;
    $info = @getimagesize($src);
    if (!$info) return false;
    switch ($info['mime'] ?? '') {
        case 'image/jpeg': $im = @imagecreatefromjpeg($src); break;
        case 'image/png':
            $im = @imagecreatefrompng($src);
            if ($im && function_exists('imagepalettetotruecolor')) imagepalettetotruecolor($im);
            if ($im) { imagealphablending($im, true); imagesavealpha($im, true); }
            break;
        case 'image/webp': $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false; break;
        default: return false;
    }
    if (!$im) return false;
    $w = imagesx($im); $h = imagesy($im);
    if ($w > $maxW) {
        $nw = $maxW; $nh = (int)round($h * $nw / $w);
        $r = imagecreatetruecolor($nw, $nh);
        imagealphablending($r, false); imagesavealpha($r, true);
        imagecopyresampled($r, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($im); $im = $r;
    }
    $ok = imagewebp($im, $dst, $quality);
    imagedestroy($im);
    return (bool)$ok;
}

/** $_FILES[$field] (çoxlu və ya tək) şəkillərini uploads/orders-ə yazıb sifaris_sekiller-ə əlavə edir. */
function o_save_images(mysqli $c, int $orderId, string $field, int $max = 5): int {
    if (empty($_FILES[$field]['name'])) return 0;
    $names = $_FILES[$field]['name']; $tmps = $_FILES[$field]['tmp_name']; $errs = $_FILES[$field]['error'];
    if (!is_array($names)) { $names = [$names]; $tmps = [$tmps]; $errs = [$errs]; }

    $dir = __DIR__ . '/../uploads/orders/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $saved = 0;
    foreach ($names as $i => $name) {
        if ($saved >= $max) break;
        if ($name === '' || ($errs[$i] ?? 1) !== UPLOAD_ERR_OK) continue;
        $ext = axca_safe_ext((string)$name, ['jpg', 'jpeg', 'png', 'webp', 'gif']);
        if ($ext === '') continue;
        $base = time() . '_' . bin2hex(random_bytes(3)) . '_' . $i;
        $orig = $dir . $base . '.' . $ext;
        if (!move_uploaded_file($tmps[$i], $orig)) continue;
        $final = $base . '.' . $ext;
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && o_webp($orig, $dir . $base . '.webp')) {
            @unlink($orig);
            $final = $base . '.webp';
        }
        $st = $c->prepare("INSERT INTO sifaris_sekiller (sifaris_id, sekil) VALUES (?, ?)");
        if ($st) { $st->bind_param('is', $orderId, $final); $st->execute(); $st->close(); $saved++; }
    }
    return $saved;
}

/* ================= Workflow status (köhnə məntiqlə eyni) ================= */

function wf_base_scope(string $s): string {
    $s = strtolower(trim($s));
    $s = trim(preg_replace('/[^a-z0-9_]/', '_', $s), '_');
    if ($s === '') return '';
    if ($s === 'pvs') return 'laminant';
    if (strpos($s, 'laminant') === 0 || strpos($s, 'laminat') === 0) return 'laminant';
    foreach (['mdf', 'metal', 'membran', 'cnc', 'shpon', 'aksesuar'] as $p) if (strpos($s, $p) === 0) return $p;
    if (strpos($s, 'suse') === 0 || strpos($s, 'guzgu') === 0) return 'suse';
    return $s;
}

/** Kateqoriya adlarından iş bölməsi (scope) çıxarır. */
function wf_scopes_from_names(array $namesLower): array {
    $out = [];
    foreach ($namesLower as $n) {
        if (strpos($n, 'laminant') !== false || strpos($n, 'laminat') !== false) $out[] = 'laminant';
        if (strpos($n, 'mdf') !== false) $out[] = 'mdf';
        if (strpos($n, 'metal') !== false) $out[] = 'metal';
        if (strpos($n, 'membran') !== false) $out[] = 'membran';
        if (strpos($n, 'cnc') !== false) $out[] = 'cnc';
        if (strpos($n, 'şüş') !== false || strpos($n, 'suse') !== false || strpos($n, 'güzg') !== false || strpos($n, 'guzg') !== false) $out[] = 'suse';
        if (strpos($n, 'shpon') !== false || strpos($n, 'şpon') !== false) $out[] = 'shpon';
    }
    return array_values(array_unique($out));
}

function wf_pick_first_status(mysqli $c, string $scope, bool $wantNew): array {
    $none = ['id' => 0, 'slug' => ''];
    if (!d_table($c, 'order_statuses')) return $none;
    $scope = wf_base_scope($scope);
    if ($scope === '') return $none;

    $ord = 'ORDER BY ' . (d_col($c, 'order_statuses', 'grp') ? 'COALESCE(grp,0) ASC, ' : '')
         . (d_col($c, 'order_statuses', 'rnk') ? 'COALESCE(rnk,0) ASC, ' : '') . 'id ASC';
    $st = $c->prepare("SELECT id, slug, title FROM order_statuses WHERE active=1 AND LOWER(scope)=LOWER(?) $ord");
    if (!$st) return $none;
    $st->bind_param('s', $scope);
    $st->execute();
    $res = $st->get_result();
    $first = $none;
    while ($r = $res->fetch_assoc()) {
        $slug = strtolower(trim((string)$r['slug']));
        $title = strtolower(trim((string)$r['title']));
        if ($first['slug'] === '' && $slug !== '') $first = ['id' => (int)$r['id'], 'slug' => $slug];
        $isNew = strpos($slug, 'yeni_') === 0 || strpos($title, 'yeni') === 0;
        if (($wantNew && $isNew) || (!$wantNew && !$isNew)) { $st->close(); return ['id' => (int)$r['id'], 'slug' => $slug]; }
    }
    $st->close();
    return $first;
}

/** Yeni sifarişin statusunu və bölmə statuslarını təyin edir. */
function wf_init_order_statuses(mysqli $c, int $orderId, array $scopes): void {
    if ($orderId <= 0) return;
    $tmp = [];
    foreach ($scopes as $s) { $b = wf_base_scope((string)$s); if ($b !== '') $tmp[$b] = true; }
    $scopes = array_keys($tmp);
    if (!$scopes) return;

    $slugCol = d_pick($c, 'sifarisler', ['status_slug', 'order_status_slug', 'status_key']);
    $idCol   = d_pick($c, 'sifarisler', ['order_status_id', 'status_id']);
    $legacy  = d_col($c, 'sifarisler', 'status') ? 'status' : '';

    $global = count($scopes) === 1 ? wf_pick_first_status($c, $scopes[0], true) : wf_pick_first_status($c, 'order', true);
    if ($global['id'] > 0) {
        $sets = []; $types = ''; $vals = [];
        if ($slugCol) { $sets[] = "`$slugCol`=?"; $types .= 's'; $vals[] = $global['slug']; }
        if ($idCol)   { $sets[] = "`$idCol`=?";   $types .= 'i'; $vals[] = (int)$global['id']; }
        if ($legacy)  { $sets[] = "`$legacy`=?";  $types .= 'i'; $vals[] = (int)$global['id']; }
        if ($sets) {
            $st = $c->prepare("UPDATE sifarisler SET " . implode(', ', $sets) . " WHERE id=? LIMIT 1");
            if ($st) { $types .= 'i'; $vals[] = $orderId; $st->bind_param($types, ...$vals); $st->execute(); $st->close(); }
        }
    }

    if (!d_table($c, 'sifaris_hesabat_bolmeleri') || !d_table($c, 'hesabat_bolmeleri')) return;
    $hasSlug = d_col($c, 'sifaris_hesabat_bolmeleri', 'status_slug');
    $hasId   = d_col($c, 'sifaris_hesabat_bolmeleri', 'status_id');
    $hasAt   = d_col($c, 'sifaris_hesabat_bolmeleri', 'status_updated_at');

    foreach ($scopes as $sc) {
        $bolme = 0;
        $sb = $c->prepare("SELECT id FROM hesabat_bolmeleri WHERE LOWER(slug)=LOWER(?) LIMIT 1");
        if ($sb) { $sb->bind_param('s', $sc); $sb->execute(); $r = $sb->get_result()->fetch_assoc(); if ($r) $bolme = (int)$r['id']; $sb->close(); }
        if ($bolme <= 0) continue;

        $new = wf_pick_first_status($c, $sc, true);
        $cols = ['sifaris_id', 'bolme_id']; $qs = ['?', '?']; $types = 'ii'; $bind = [$orderId, $bolme];
        if ($hasSlug) { $cols[] = 'status_slug'; $qs[] = '?'; $types .= 's'; $bind[] = $new['slug']; }
        if ($hasId)   { $cols[] = 'status_id';   $qs[] = '?'; $types .= 'i'; $bind[] = (int)$new['id']; }
        if ($hasAt)   { $cols[] = 'status_updated_at'; $qs[] = 'NOW()'; }
        $sql = "INSERT INTO sifaris_hesabat_bolmeleri (" . implode(',', $cols) . ") VALUES (" . implode(',', $qs) . ") ON DUPLICATE KEY UPDATE "
             . ($hasSlug ? 'status_slug=VALUES(status_slug), ' : '') . ($hasId ? 'status_id=VALUES(status_id), ' : '')
             . ($hasAt ? 'status_updated_at=NOW(), ' : '') . 'bolme_id=bolme_id';
        $si = $c->prepare($sql);
        if ($si) { $si->bind_param($types, ...$bind); $si->execute(); $si->close(); }
    }
}

function o_ensure_reservations(mysqli $c): bool {
    if (d_table($c, 'product_reservations')) return true;
    $c->query("CREATE TABLE IF NOT EXISTS product_reservations (
        id INT AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, product_id INT NOT NULL, anbar_id INT NOT NULL, qty INT NOT NULL,
        state ENUM('reserved','picked','delivered','cancelled') NOT NULL DEFAULT 'reserved',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_prod_anbar_state (product_id, anbar_id, state), KEY idx_order (order_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return d_table($c, 'product_reservations');
}

/** status adına görə id ("yeni iş", "çatdırılmaya hazır"). */
function o_status_id_like(mysqli $c, string $like, int $fallback = 0): int {
    if (!d_table($c, 'order_statuses')) return $fallback;
    $col = d_pick($c, 'order_statuses', ['ad', 'name', 'title']);
    if ($col === '') return $fallback;
    $l = '%' . $c->real_escape_string($like) . '%';
    $r = d_one($c, "SELECT id FROM order_statuses WHERE `$col` LIKE '$l' ORDER BY id ASC LIMIT 1");
    return (int)($r['id'] ?? $fallback);
}

/** Statusların slug => [title, bg] xəritəsi (JOIN əvəzinə - kodlaşma problemi olmasın). */
function o_status_map(mysqli $c): array {
    $out = [];
    if (!d_table($c, 'order_statuses')) return $out;
    $cols = 'slug' . (d_col($c, 'order_statuses', 'title') ? ', title' : '') . (d_col($c, 'order_statuses', 'bg') ? ', bg' : '')
          . (d_col($c, 'order_statuses', 'scope') ? ', scope' : '');
    $ord = d_col($c, 'order_statuses', 'grp') && d_col($c, 'order_statuses', 'rnk') ? 'ORDER BY COALESCE(grp,0), COALESCE(rnk,0), id' : 'ORDER BY id';
    foreach (d_rows($c, "SELECT $cols FROM order_statuses $ord") as $r) {
        $slug = strtolower(trim((string)$r['slug']));
        if ($slug === '') continue;
        $out[$slug] = ['title' => (string)($r['title'] ?? $slug), 'bg' => (string)($r['bg'] ?? ''), 'scope' => (string)($r['scope'] ?? '')];
    }
    return $out;
}

/** Statusu rəngli nişan (pill) kimi çıxarır. */
function o_pill(?string $slug, array $map, ?string $fallbackTitle = null): string {
    $slug = strtolower(trim((string)$slug));
    $title = $map[$slug]['title'] ?? ($fallbackTitle ?: $slug);
    if ($title === '') return '<span class="pill" style="background:var(--border);color:var(--text2)">—</span>';
    $bg = (string)($map[$slug]['bg'] ?? '');
    $style = preg_match('/^#[0-9a-fA-F]{6}$/', $bg) ? "background:$bg;color:" . d_contrast($bg) : 'background:var(--border);color:var(--text)';
    return '<span class="pill" style="' . $style . '">' . axca_h($title) . '</span>';
}

/** "1,5" və ya "1.5" -> float */
function o_float($v): float {
    return (float)str_replace([' ', ','], ['', '.'], trim((string)$v));
}

/* ================= Müştəri bildirişi və izləmə linki ================= */

/** İzləmə linki üçün gizli açar (config.local.php-də TRACK_SECRET, yoxdursa DB məlumatlarından). */
function o_track_secret(): string {
    static $s = null;
    if ($s !== null) return $s;
    $cfg = [];
    $f = dirname(__DIR__) . '/config.local.php';
    if (is_file($f)) { $t = include $f; if (is_array($t)) $cfg = $t; }
    $s = (string)($cfg['TRACK_SECRET'] ?? '');
    if ($s === '') $s = 'axca|' . ($cfg['DB_NAME'] ?? '') . '|' . ($cfg['DB_PASS'] ?? '') . '|' . ($cfg['DB_USER'] ?? '');
    return $s;
}

/** Sifariş üçün imzalı token (bazada yeni sütun tələb etmir). */
function o_track_token(int $id, string $code): string {
    return substr(hash_hmac('sha256', $id . '|' . $code, o_track_secret()), 0, 16);
}

function o_track_url(int $id, string $code): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'axcaerp.com');
    if (!preg_match('/^[A-Za-z0-9.\-:]+$/', $host)) $host = 'axcaerp.com';
    return 'https://' . $host . '/izle.php?i=' . $id . '&k=' . o_track_token($id, $code);
}

/** Telefonu beynəlxalq formata (rəqəmlər) çevirir: 0501234567 -> 994501234567 */
function o_phone_intl(string $raw): string {
    $p = preg_replace('/\D/', '', $raw);
    if ($p === '') return '';
    if (strpos($p, '994') === 0) return $p;
    if (strlen($p) === 10 && $p[0] === '0') return '994' . substr($p, 1);
    if (strlen($p) === 9) return '994' . $p;
    return $p;
}
