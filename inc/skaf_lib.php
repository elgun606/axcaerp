<?php
declare(strict_types=1);
/**
 * inc/skaf_lib.php - Şkaf Cızım (ölçü və eskiz tətbiqi) ilə əlaqə.
 * Hər sifarişin ölçü vəziyyəti, ölçü tarixi, tətbiqdəki layihə (JSON), xülasə, qiymət və PDF-lər burada saxlanır.
 * Köhnə "sifarisler" cədvəlinə toxunulmur: hər şey ayrıca cədvəllərdədir (skaf_olcu, skaf_fayllar).
 */
require_once __DIR__ . '/dash_lib.php';

const SK_STATUSES = [
    'gozleyir'    => ['Ölçüyə gediləcək', '#f0ad4e'],
    'olculur'     => ['Ölçülür / eskiz', '#3b82f6'],
    'hazir'       => ['Eskiz hazırdır', '#16a34a'],
    'tesdiq'      => ['Müştəri təsdiqlədi', '#0f766e'],
    'lazim_deyil' => ['Ölçü lazım deyil', '#9ca3af'],
];
const SK_FILE_KINDS = ['shop' => 'Kəsim (sex üçün)', 'asm' => 'Yığım təlimatı', 'offer' => 'Müştəri təklifi'];
const SK_MAX_PROJECT = 4000000;   // layihə JSON-u ən çox ~4 MB
const SK_MAX_FILE = 15000000;     // PDF ən çox 15 MB

function sk_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $a = $c->query("CREATE TABLE IF NOT EXISTS skaf_olcu (
        sifaris_id INT NOT NULL PRIMARY KEY,
        olcu_status VARCHAR(20) NOT NULL DEFAULT 'gozleyir',
        olcu_tarix DATETIME NULL,
        olcu_usta VARCHAR(80) NULL,
        qeyd VARCHAR(500) NULL,
        project MEDIUMTEXT NULL,
        summary TEXT NULL,
        qiymet DECIMAL(12,2) NULL,
        rev INT NOT NULL DEFAULT 0,
        updated_at DATETIME NULL,
        updated_by VARCHAR(80) NULL,
        KEY idx_status (olcu_status), KEY idx_tarix (olcu_tarix)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS skaf_fayllar (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sifaris_id INT NOT NULL,
        novu VARCHAR(20) NOT NULL,
        fayl VARCHAR(190) NOT NULL,
        ad VARCHAR(190) NOT NULL,
        olcu INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_order (sifaris_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ok = ($a && $b);
}

/** Konfiqurasiyadan dəyər (config.local.php). */
function sk_cfg(string $k, string $def = ''): string {
    static $cfg = null;
    if ($cfg === null) { $f = __DIR__ . '/../config.local.php'; $t = is_file($f) ? include $f : []; $cfg = is_array($t) ? $t : []; }
    $v = $cfg[$k] ?? getenv('AXCA_' . $k);
    return is_string($v) ? $v : $def;
}
function sk_app_url(): string { return rtrim(sk_cfg('SKAF_APP_URL', 'https://skaf-sex.web.app'), '/'); }

function sk_status_title(string $s): string { return SK_STATUSES[$s][0] ?? $s; }
function sk_pill(string $s): string {
    $t = SK_STATUSES[$s] ?? [$s, '#9ca3af'];
    return '<span class="pill" style="background:' . $t[1] . ';color:#fff">' . htmlspecialchars($t[0], ENT_QUOTES, 'UTF-8') . '</span>';
}

/** Sifarişin ölçü məlumatı (sətir yoxdursa standart). */
function sk_get(mysqli $c, int $id, bool $withProject = false): array {
    $def = ['sifaris_id' => $id, 'olcu_status' => 'gozleyir', 'olcu_tarix' => null, 'olcu_usta' => '', 'qeyd' => '', 'summary' => null, 'qiymet' => null, 'rev' => 0, 'updated_at' => null, 'updated_by' => '', 'exists' => false];
    if (!sk_ensure($c) || $id <= 0) return $def;
    $cols = 'sifaris_id, olcu_status, olcu_tarix, olcu_usta, qeyd, summary, qiymet, rev, updated_at, updated_by' . ($withProject ? ', project' : '');
    $r = d_one($c, "SELECT $cols FROM skaf_olcu WHERE sifaris_id=$id LIMIT 1");
    if (!$r) return $def;
    $r['exists'] = true;
    $r['summary'] = $r['summary'] ? json_decode((string)$r['summary'], true) : null;
    return $r;
}

/** Yalnız verilən sahələri yazır (yoxdursa sətir yaradılır). Qaytarır: yeni rev. */
function sk_set(mysqli $c, int $id, array $f, string $by): int {
    if (!sk_ensure($c) || $id <= 0) return 0;
    $c->query("INSERT IGNORE INTO skaf_olcu (sifaris_id) VALUES ($id)");
    $sets = []; $types = ''; $vals = [];
    if (array_key_exists('olcu_status', $f) && isset(SK_STATUSES[$f['olcu_status']])) { $sets[] = 'olcu_status=?'; $types .= 's'; $vals[] = $f['olcu_status']; }
    if (array_key_exists('olcu_tarix', $f)) {
        $d = trim((string)$f['olcu_tarix']);
        if ($d === '') $sets[] = 'olcu_tarix=NULL';
        elseif (($ts = strtotime($d)) !== false) { $sets[] = 'olcu_tarix=?'; $types .= 's'; $vals[] = date('Y-m-d H:i:s', $ts); }
    }
    foreach (['olcu_usta' => 80, 'qeyd' => 500] as $k => $max) if (array_key_exists($k, $f)) { $sets[] = "$k=?"; $types .= 's'; $vals[] = mb_substr(trim((string)$f[$k]), 0, $max); }
    if (array_key_exists('project', $f)) { $sets[] = 'project=?'; $types .= 's'; $vals[] = (string)$f['project']; $sets[] = 'rev=rev+1'; }
    if (array_key_exists('summary', $f)) { $sets[] = 'summary=?'; $types .= 's'; $vals[] = json_encode($f['summary'], JSON_UNESCAPED_UNICODE); }
    if (array_key_exists('qiymet', $f)) { $q = $f['qiymet']; if ($q === null || $q === '') $sets[] = 'qiymet=NULL'; else { $sets[] = 'qiymet=?'; $types .= 'd'; $vals[] = round((float)$q, 2); } }
    $sets[] = 'updated_at=NOW()'; $sets[] = 'updated_by=?'; $types .= 's'; $vals[] = mb_substr($by, 0, 80);
    $st = $c->prepare('UPDATE skaf_olcu SET ' . implode(', ', $sets) . " WHERE sifaris_id=$id");
    if (!$st) return 0;
    if ($types !== '') $st->bind_param($types, ...$vals);
    $st->execute(); $st->close();
    $r = d_one($c, "SELECT rev FROM skaf_olcu WHERE sifaris_id=$id");
    return (int)($r['rev'] ?? 0);
}

/** Sifariş (sifarisler cədvəlindən) - tətbiq üçün lazım olan sahələr. */
function sk_order_row(mysqli $c, int $id): array {
    $o = d_one($c, "SELECT * FROM sifarisler WHERE id=$id LIMIT 1");
    if (!$o) return [];
    if (!empty($o['deleted_at'])) return [];
    return sk_order_pub($c, $o);
}
function sk_order_pub(mysqli $c, array $o): array {
    static $stMap = null;
    if ($stMap === null) $stMap = function_exists('o_status_map') ? o_status_map($c) : [];
    $slug = strtolower((string)($o['status_slug'] ?? ''));
    $title = (string)($o['custom_product_name'] ?? '');
    return [
        'id' => (int)$o['id'], 'code' => (string)($o['sifaris_id'] ?? $o['id']),
        'musteri' => (string)($o['musteri_adi'] ?? ''), 'telefon' => (string)($o['telefon'] ?? ''), 'unvan' => (string)($o['unvan'] ?? ''),
        'tarix' => (string)($o['tarix'] ?? ''), 'mehsul' => $title, 'aciqlama' => (string)($o['aciqlama'] ?? ''),
        'en' => (float)($o['en'] ?? 0), 'hundurluk' => (float)($o['hundurluk'] ?? 0), 'derinlik' => (float)($o['derinlik'] ?? 0),
        'qiymet' => (float)($o['qiymet'] ?? 0), 'status' => $stMap[$slug]['title'] ?? $slug, 'tip' => (string)($o['order_type'] ?? ''),
    ];
}

/** Tətbiq üçün siyahı: $f = 'olcu' (ölçüyə gediləcək və ölçülənlər) və ya 'all'. */
function sk_queue(mysqli $c, string $f = 'olcu', string $q = '', int $limit = 80): array {
    if (!sk_ensure($c)) return [];
    $w = '1=1';
    if (d_col($c, 'sifarisler', 'deleted_at')) $w .= ' AND s.deleted_at IS NULL';
    if (d_col($c, 'sifarisler', 'arxiv')) $w .= ' AND COALESCE(s.arxiv,0)=0';
    if ($f === 'olcu') {
        $w .= " AND COALESCE(k.olcu_status,'gozleyir') IN ('gozleyir','olculur')";
        if (d_col($c, 'sifarisler', 'order_type')) $w .= " AND (s.order_type='custom' OR k.sifaris_id IS NOT NULL)";
    }
    if ($q !== '') {
        $e = $c->real_escape_string($q);
        $w .= " AND (s.sifaris_id LIKE '%$e%' OR s.musteri_adi LIKE '%$e%' OR s.telefon LIKE '%$e%' OR s.unvan LIKE '%$e%')";
    }
    $ord = d_col($c, 'sifarisler', 'created_at') ? 's.created_at DESC, s.id DESC' : 's.id DESC';
    $limit = max(1, min(200, $limit));
    $rows = d_rows($c, "SELECT s.*, k.olcu_status AS k_st, k.olcu_tarix AS k_tarix, k.olcu_usta AS k_usta, k.rev AS k_rev, k.updated_at AS k_upd, k.qiymet AS k_qiymet
                        FROM sifarisler s LEFT JOIN skaf_olcu k ON k.sifaris_id=s.id WHERE $w
                        ORDER BY (k.olcu_tarix IS NULL), k.olcu_tarix ASC, $ord LIMIT $limit");
    $out = [];
    foreach ($rows as $r) {
        $p = sk_order_pub($c, $r);
        $p['olcu_status'] = (string)($r['k_st'] ?? 'gozleyir') ?: 'gozleyir';
        $p['olcu_title'] = sk_status_title($p['olcu_status']);
        $p['olcu_tarix'] = (string)($r['k_tarix'] ?? '');
        $p['olcu_usta'] = (string)($r['k_usta'] ?? '');
        $p['rev'] = (int)($r['k_rev'] ?? 0);
        $p['eskiz_qiymet'] = $r['k_qiymet'] !== null ? (float)$r['k_qiymet'] : null;
        $p['updated_at'] = (string)($r['k_upd'] ?? '');
        $out[] = $p;
    }
    return $out;
}

/* ---------- fayllar (PDF) ---------- */
function sk_dir(): string {
    $d = __DIR__ . '/../uploads/skaf/';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    // birbaşa linklə açılmasın: yalnız skaf_fayl.php (giriş tələb edir) verir
    if (!is_file($d . '.htaccess')) @file_put_contents($d . '.htaccess', "Require all denied\nDeny from all\n");
    return $d;
}
function sk_files(mysqli $c, int $id): array {
    if (!sk_ensure($c)) return [];
    // hər növdən yalnız ən sonuncu
    return d_rows($c, "SELECT f.* FROM skaf_fayllar f JOIN (SELECT novu, MAX(id) AS mid FROM skaf_fayllar WHERE sifaris_id=$id GROUP BY novu) m ON m.mid=f.id ORDER BY f.novu");
}
/** $_FILES['file'] -> uploads/skaf. Qaytarır [ok, mesaj, id]. */
function sk_save_file(mysqli $c, int $id, string $kind, array $file): array {
    if (!isset(SK_FILE_KINDS[$kind])) return [false, 'Fayl növü tanınmadı', 0];
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) return [false, 'Fayl yüklənmədi (ölçü həddi?)', 0];
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > SK_MAX_FILE) return [false, 'Fayl çox böyükdür', 0];
    $tmp = (string)($file['tmp_name'] ?? '');
    $head = @file_get_contents($tmp, false, null, 0, 5);
    if ($head !== '%PDF-') return [false, 'Yalnız PDF qəbul olunur', 0];
    $name = $id . '_' . $kind . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
    $dst = sk_dir() . $name;
    $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dst) : @rename($tmp, $dst);
    if (!$moved) return [false, 'Fayl serverdə yazılmadı', 0];
    $orig = mb_substr(preg_replace('/[^\p{L}\p{N} ._-]/u', '', (string)($file['name'] ?? 'fayl.pdf')) ?: 'fayl.pdf', 0, 190);
    $st = $c->prepare('INSERT INTO skaf_fayllar (sifaris_id, novu, fayl, ad, olcu) VALUES (?,?,?,?,?)');
    $st->bind_param('isssi', $id, $kind, $name, $orig, $size); $st->execute(); $fid = (int)$st->insert_id; $st->close();
    // köhnə versiyalardan son 3-ü qalır
    $old = d_rows($c, "SELECT id, fayl FROM skaf_fayllar WHERE sifaris_id=$id AND novu='" . $c->real_escape_string($kind) . "' ORDER BY id DESC LIMIT 100 OFFSET 3");
    foreach ($old as $o) { @unlink(sk_dir() . basename((string)$o['fayl'])); $c->query('DELETE FROM skaf_fayllar WHERE id=' . (int)$o['id']); }
    return [true, 'Yükləndi', $fid];
}

/* ---------- API: açar və CORS ---------- */
function sk_api_key_ok(string $given): bool {
    $key = sk_cfg('SKAF_API_KEY');
    return strlen($key) >= 16 && $given !== '' && hash_equals($key, $given);
}
function sk_cors(): void {
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $allow = array_filter(array_map('trim', explode(',', sk_cfg('SKAF_ORIGINS', 'https://skaf-sex.web.app,https://skaf-sex.firebaseapp.com,null,file://'))));
    if ($origin !== '' && in_array($origin, $allow, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Headers: Content-Type, X-Skaf-Key');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Max-Age: 600');
        if (!empty($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_PRIVATE_NETWORK'])) header('Access-Control-Allow-Private-Network: true');
    }
}
