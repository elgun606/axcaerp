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
    // yığım təlimatının səhifələri (hər səhifə bir JPEG): usta ekranda səhifə-səhifə vərəqləyir
    $p = $c->query("CREATE TABLE IF NOT EXISTS skaf_sehifeler (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sifaris_id INT NOT NULL,
        dest VARCHAR(32) NOT NULL,
        no INT NOT NULL,
        cem INT NOT NULL,
        fayl VARCHAR(190) NOT NULL,
        olcu INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_page (sifaris_id, dest, no),
        KEY idx_order (sifaris_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ok = ($a && $b && $p);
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

/* ---------- yığım təlimatı: səhifə-səhifə (JPEG) ----------
   Tətbiq hər səhifəni ayrıca göndərir (dest — bu göndərişin adı, no/cem — neçənci / cəmi). Dəst tam gələndə
   həmin sifarişin köhnə dəstləri silinir; yarımçıq dəst göstərilmir (köhnəsi qalır). */
const SK_MAX_PAGE = 4000000;     // bir səhifə ən çox ~4 MB
const SK_MAX_PAGES = 300;
/** Qaytarır [ok, mesaj, tam?]. */
function sk_save_page(mysqli $c, int $id, string $dest, int $no, int $cem, array $file): array {
    if (!sk_ensure($c)) return [false, 'Cədvəl yaradılmadı', false];
    if (!preg_match('/^[a-z0-9]{8,32}$/', $dest)) return [false, 'Göndəriş adı səhvdir', false];
    if ($cem < 1 || $cem > SK_MAX_PAGES || $no < 1 || $no > $cem) return [false, 'Səhifə nömrəsi səhvdir', false];
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) return [false, 'Səhifə yüklənmədi (ölçü həddi?)', false];
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > SK_MAX_PAGE) return [false, 'Səhifə çox böyükdür', false];
    $tmp = (string)($file['tmp_name'] ?? '');
    if (@file_get_contents($tmp, false, null, 0, 3) !== "\xFF\xD8\xFF") return [false, 'Yalnız JPEG şəkil qəbul olunur', false];
    // eyni dəstdə başqa «cəmi» ola bilməz
    $dq = $c->real_escape_string($dest);
    $other = d_one($c, "SELECT cem FROM skaf_sehifeler WHERE sifaris_id=$id AND dest='$dq' LIMIT 1");
    if ($other && (int)$other['cem'] !== $cem) return [false, 'Səhifə sayı uyğun gəlmir', false];
    $name = $id . '_p_' . $dest . '_' . $no . '_' . bin2hex(random_bytes(3)) . '.jpg';
    $dst = sk_dir() . $name;
    $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dst) : @rename($tmp, $dst);
    if (!$moved) return [false, 'Səhifə serverdə yazılmadı', false];
    $old = d_one($c, "SELECT id, fayl FROM skaf_sehifeler WHERE sifaris_id=$id AND dest='$dq' AND no=$no LIMIT 1");
    if ($old) { @unlink(sk_dir() . basename((string)$old['fayl'])); $c->query('DELETE FROM skaf_sehifeler WHERE id=' . (int)$old['id']); }
    $st = $c->prepare('INSERT INTO skaf_sehifeler (sifaris_id, dest, no, cem, fayl, olcu) VALUES (?,?,?,?,?,?)');
    $st->bind_param('isiisi', $id, $dest, $no, $cem, $name, $size); $st->execute(); $st->close();
    $n = (int)(d_one($c, "SELECT COUNT(*) AS n FROM skaf_sehifeler WHERE sifaris_id=$id AND dest='$dq'")['n'] ?? 0);
    $full = $n === $cem;
    // tam dəst gəldi → köhnə dəstlər; yarımçıq qalmış köhnə göndərişlər (1 gündən köhnə) da silinir
    if ($full) $del = d_rows($c, "SELECT id, fayl FROM skaf_sehifeler WHERE sifaris_id=$id AND dest<>'$dq'");
    else $del = d_rows($c, "SELECT id, fayl FROM skaf_sehifeler WHERE sifaris_id=$id AND dest<>'$dq' AND created_at < NOW() - INTERVAL 1 DAY AND dest NOT IN (SELECT dest FROM (SELECT dest FROM skaf_sehifeler WHERE sifaris_id=$id GROUP BY dest HAVING COUNT(*)=MAX(cem)) z)");
    foreach ($del as $o) { @unlink(sk_dir() . basename((string)$o['fayl'])); $c->query('DELETE FROM skaf_sehifeler WHERE id=' . (int)$o['id']); }
    return [true, $full ? 'Bütün səhifələr yükləndi' : 'Səhifə yükləndi', $full];
}
/** Sifarişin son TAM dəstinin səhifələri (no sırası ilə). */
function sk_pages(mysqli $c, int $id): array {
    if (!sk_ensure($c)) return [];
    $d = d_one($c, "SELECT dest FROM skaf_sehifeler WHERE sifaris_id=$id GROUP BY dest HAVING COUNT(*)=MAX(cem) ORDER BY MAX(id) DESC LIMIT 1");
    if (!$d) return [];
    return d_rows($c, "SELECT id, no, cem, olcu, created_at FROM skaf_sehifeler WHERE sifaris_id=$id AND dest='" . $c->real_escape_string((string)$d['dest']) . "' ORDER BY no ASC");
}
/** Bir səhifəni göndərir (yoxlama çağıran tərəfdədir: sifariş uyğun gəlməlidir). */
function sk_page_out(mysqli $c, int $id, int $pid): void {
    $r = sk_ensure($c) ? d_one($c, "SELECT fayl FROM skaf_sehifeler WHERE id=$pid AND sifaris_id=$id LIMIT 1") : [];
    $path = $r ? sk_dir() . basename((string)$r['fayl']) : '';
    if (!$r || !is_file($path)) { http_response_code(404); echo 'Səhifə tapılmadı'; exit; }
    header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($path)); header('Cache-Control: private, max-age=86400');
    readfile($path); exit;
}

/* ---------- Kəsim hesabatı: tətbiqdən hesabat.php ilə eyni formatda ---------- */
// hesabatlar.data_json formatı (hesabat.php ilə eyni): laminant: {laminant_id, laminant_ad, en, uzunluq, miqdar, qeyd, lovhe_en, lovhe_uz, band{q1,q2,u1,u2}}
//                                                     mdf:      {mdf_id, mdf_ad, en, uzunluq, miqdar, qeyd, lovhe_en, lovhe_uz}
function sk_hes_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    return $ok = (bool)$c->query("CREATE TABLE IF NOT EXISTS skaf_hesabat (
        hesabat_id INT NOT NULL PRIMARY KEY, sifaris_id INT NOT NULL, nov VARCHAR(20) NOT NULL,
        tesdiq TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_o (sifaris_id, nov)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function sk_hes_items(mysqli $c, string $type, array $raw, int $bw, int $bh): array {
    static $mats = null;
    if ($mats === null) { $mats = []; if (d_table($c, 'materiallar')) foreach (d_rows($c, 'SELECT id, ad FROM materiallar') as $m) $mats[mb_strtolower(trim((string)$m['ad']))] = (int)$m['id']; }
    $items = [];
    foreach (array_slice($raw, 0, 400) as $r) {
        if (!is_array($r)) continue;
        $en = (int)($r['en'] ?? 0); $uz = (int)($r['uz'] ?? 0); $mq = (int)($r['mq'] ?? 1);
        if ($en < 1 || $uz < 1 || $en > 6000 || $uz > 6000 || $mq < 1 || $mq > 999) continue;
        $mad = mb_substr(trim((string)($r['mad'] ?? '')), 0, 120); $q = mb_substr(trim((string)($r['q'] ?? '')), 0, 200);
        $mid = $mats[mb_strtolower($mad)] ?? 0;
        $it = ['en' => $en, 'uzunluq' => $uz, 'miqdar' => $mq, 'qeyd' => $q, 'lovhe_en' => $bw, 'lovhe_uz' => $bh];
        if ($type === 'laminant') { $b = is_array($r['b'] ?? null) ? $r['b'] : []; $it = ['laminant_id' => $mid, 'laminant_ad' => $mad] + $it + ['band' => ['q1' => !empty($b['q1']), 'q2' => !empty($b['q2']), 'u1' => !empty($b['u1']), 'u2' => !empty($b['u2'])]]; }
        else $it = ['mdf_id' => $mid, 'mdf_ad' => $mad] + $it;
        $items[] = $it;
    }
    return $items;
}
/** Bu sifarişin bu növ üzrə hesabatları: [tətbiqdən gələnlər, əl ilə verilənlər, kəsimə köçürülüb?] */
function sk_hes_state(mysqli $c, int $oid, string $type): array {
    $out = ['app' => [], 'manual' => 0, 'kesim' => false];
    if (!d_table($c, 'hesabatlar') || !d_table($c, 'hesabat_bolmeleri') || !sk_hes_ensure($c)) return $out;
    $sl = $type === 'laminant' ? "'laminant','laminat'" : "'mdf'";
    $TB = $type . '_kesim_baslik';
    foreach (d_rows($c, "SELECT h.id, h.data_json, k.hesabat_id AS app, k.tesdiq FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id LEFT JOIN skaf_hesabat k ON k.hesabat_id=h.id WHERE h.sifaris_id=$oid AND b.slug IN ($sl) ORDER BY h.id") as $h) {
        if ($h['app'] !== null) $out['app'][] = ['id' => (int)$h['id'], 'tesdiq' => (int)$h['tesdiq'], 'n' => array_sum(array_map(fn($i) => (int)($i['miqdar'] ?? 0), (array)json_decode((string)$h['data_json'], true)))];
        else $out['manual']++;
        if (d_table($c, $TB) && d_col($c, $TB, 'hesabat_id') && d_one($c, "SELECT id FROM $TB WHERE hesabat_id=" . (int)$h['id'] . ' LIMIT 1')) $out['kesim'] = true;
    }
    return $out;
}
/** Hesabat tapşırığını hesabat.php-dəki kimi bitirir (status → kəsim, növbəti addım açılır). */
function sk_hes_finish_task(mysqli $c, int $oid, string $type, int $actor): string {
    if (!function_exists('tk_action')) require_once __DIR__ . '/tasks_lib.php';
    if (!function_exists('ss_set')) require_once __DIR__ . '/status_lib.php';
    if (!d_table($c, 'sifaris_tapshiriq')) return 'yox';
    $t = d_one($c, "SELECT id, status FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND nov='" . $c->real_escape_string($type . '_hesabat') . "' ORDER BY id DESC LIMIT 1");
    if (!$t) return 'yox';
    if ($t['status'] === 'bitdi') return 'bitdi';
    if ($t['status'] === 'gozleyir') return 'gozleyir';
    ss_set($c, $oid, $type . '_kesim');
    if ($t['status'] === 'aktiv') tk_action($c, (int)$t['id'], 'start', $actor, true);
    [$ok] = tk_action($c, (int)$t['id'], 'finish', $actor, true);
    if ($ok) $c->query('UPDATE skaf_hesabat SET tesdiq=1 WHERE sifaris_id=' . $oid . " AND nov='" . $c->real_escape_string($type) . "'");
    return $ok ? 'bitirildi' : 'aktiv';
}
/** Tətbiqdən hesabat: [ok, mesaj, info]. Əl ilə hesabat varsa və ya kəsim başlayıbsa dəyişmir. */
function sk_hes_submit(mysqli $c, int $oid, string $type, array $raw, int $bw, int $bh, string $by): array {
    $typeAd = $type === 'mdf' ? 'MDF' : 'Laminant';
    if (!in_array($type, ['laminant', 'mdf'], true)) return [false, 'Növ tanınmadı', []];
    if (!d_table($c, 'hesabatlar') || !d_table($c, 'hesabat_bolmeleri') || !sk_hes_ensure($c)) return [false, 'Hesabat cədvəlləri bazada tapılmadı', []];
    $bw = max(100, min(6000, $bw)); $bh = max(100, min(6000, $bh));
    $items = sk_hes_items($c, $type, $raw, $bw, $bh);
    if (!$items) return [false, $typeAd . ': düzgün parça yoxdur', []];
    $st = sk_hes_state($c, $oid, $type);
    if ($st['kesim']) return [false, $typeAd . ': kəsim artıq başlayıb — hesabat dəyişdirilmir (kəsim ustası ilə danışın)', []];
    if ($st['manual'] > 0) return [false, $typeAd . ': bu sifarişə hesabat artıq əl ilə verilib — təkrar göndərilmədi', []];
    $json = json_encode($items, JSON_UNESCAPED_UNICODE); $qeyd = mb_substr('Şkaf Cızım' . ($by !== '' ? ' · ' . $by : ''), 0, 1000);
    $actor = (int)sk_cfg('SKAF_USER_ID', '0');
    if ($st['app']) {   // əvvəl tətbiqdən göndərilib, kəsim başlamayıb: yenilənir
        $hid = $st['app'][count($st['app']) - 1]['id'];
        $u = $c->prepare('UPDATE hesabatlar SET data_json=?, qeyd=? WHERE id=?'); $u->bind_param('ssi', $json, $qeyd, $hid); $u->execute(); $u->close();
        foreach (array_slice($st['app'], 0, -1) as $old) { $c->query('DELETE FROM hesabatlar WHERE id=' . (int)$old['id']); $c->query('DELETE FROM skaf_hesabat WHERE hesabat_id=' . (int)$old['id']); }
        $new = false;
    } else {
        $bq = d_one($c, "SELECT id FROM hesabat_bolmeleri WHERE slug='" . ($type === 'laminant' ? 'laminant' : 'mdf') . "' OR slug='" . ($type === 'laminant' ? 'laminat' : 'mdf') . "' LIMIT 1");
        if (!$bq) { $c->query("INSERT INTO hesabat_bolmeleri (ad, slug, aktiv) VALUES ('" . $c->real_escape_string($typeAd) . "', '$type', 1)"); $bolme = (int)$c->insert_id; }
        else $bolme = (int)$bq['id'];
        $ins = $c->prepare('INSERT INTO hesabatlar (sifaris_id, bolme_id, user_id, data_json, qeyd) VALUES (?,?,?,?,?)');
        if (!$ins || !$bolme) return [false, $typeAd . ': hesabat yazıla bilmədi', []];
        $ins->bind_param('iiiss', $oid, $bolme, $actor, $json, $qeyd);
        if (!$ins->execute()) return [false, $typeAd . ': hesabat yazıla bilmədi', []];
        $hid = (int)$ins->insert_id; $ins->close();
        $c->query("INSERT INTO skaf_hesabat (hesabat_id, sifaris_id, nov) VALUES ($hid, $oid, '" . $c->real_escape_string($type) . "')");
        $new = true;
    }
    $task = sk_hes_finish_task($c, $oid, $type, $actor);
    $n = array_sum(array_column($items, 'miqdar'));
    $tmsg = ['bitirildi' => 'tapşırıq bitdi, kəsim açıldı', 'bitdi' => 'hesabat tapşırığı artıq bitib', 'gozleyir' => 'hesabat tapşırığının sırası hələ çatmayıb — çatanda ERP-də bir kliklə təsdiqlənir', 'yox' => 'sifarişdə hesabat tapşırığı yoxdur', 'aktiv' => 'tapşırıq bitirilmədi — ERP-də təsdiqləyin'][$task] ?? $task;
    return [true, $typeAd . ' hesabatı ' . ($new ? 'göndərildi' : 'yeniləndi') . ': ' . count($items) . ' sıra, ' . $n . ' parça — ' . $tmsg, ['hesabat_id' => $hid, 'rows' => count($items), 'parts' => $n, 'task' => $task]];
}

/* ---------- Yerində razılaşma: qiymət, endirim, avans, müqavilə və imza (ERP-nin öz müqavilə məntiqi ilə) ---------- */
function sk_deal_ensure(mysqli $c): void {
    static $done = false; if ($done) return; $done = true;
    foreach ([['endirim', 'DECIMAL(12,2) NULL'], ['avans', 'DECIMAL(12,2) NULL'], ['avans_pay', 'INT NULL'], ['avans_method', 'VARCHAR(40) NULL']] as [$col, $def]) {
        $q = $c->query("SHOW COLUMNS FROM skaf_olcu LIKE '$col'");
        if ($q && $q->num_rows === 0) $c->query("ALTER TABLE skaf_olcu ADD COLUMN `$col` $def");
    }
}
function sk_pay_cols(mysqli $c): ?array {
    if (!d_table($c, 'satis_odenisleri') || !d_col($c, 'satis_odenisleri', 'satis_type') || !d_col($c, 'satis_odenisleri', 'satis_id')) return null;
    $dt = d_pick($c, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']); $am = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount']);
    return $dt !== '' && $am !== '' ? ['dt' => $dt, 'am' => $am, 'del' => d_col($c, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : ''] : null;
}
/** Sifarişin ödənişləri (avans + sonrakı ödənişlər) */
function sk_paid(mysqli $c, int $oid): float {
    $o = d_one($c, "SELECT * FROM sifarisler WHERE id=$oid"); if (!$o) return 0.0;
    $sum = (float)($o['satis'] ?? 0); $P = sk_pay_cols($c);
    if ($P) $sum += (float)(d_one($c, "SELECT COALESCE(SUM(`{$P['am']}`),0) AS s FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$oid{$P['del']}")['s'] ?? 0);
    return $sum;
}
function sk_deal_info(mysqli $c, int $oid): array {
    require_once __DIR__ . '/muqavile_lib.php'; sk_deal_ensure($c);
    $o = d_one($c, "SELECT * FROM sifarisler WHERE id=$oid"); if (!$o) return [];
    $mq = d_col($c, 'sifarisler', 'miqdar') ? max(1, (int)($o['miqdar'] ?? 1)) : 1;
    $total = round((float)($o['qiymet'] ?? 0) * $mq, 2); $paid = round(sk_paid($c, $oid), 2);
    $m = mq_ensure($c) ? mq_for_order($c, $oid) : [];
    $k = d_one($c, "SELECT endirim, avans, avans_method FROM skaf_olcu WHERE sifaris_id=$oid") ?: [];
    $eta = function_exists('o_eta_get') ? o_eta_get($c, $oid) : [];
    $code = (string)($o['sifaris_id'] ?? $oid);
    return ['id' => $oid, 'code' => $code, 'musteri' => (string)($o['musteri_adi'] ?? ''), 'telefon' => (string)($o['telefon'] ?? ''), 'miqdar' => $mq,
        'total' => $total, 'paid' => $paid, 'left' => round(max(0, $total - $paid), 2), 'endirim' => (float)($k['endirim'] ?? 0), 'avans' => (float)($k['avans'] ?? 0), 'avans_method' => (string)($k['avans_method'] ?? ''),
        'eta' => (string)($eta['date'] ?? ''), 'contract' => $m ? ['status' => (string)$m['status'], 'signed_at' => (string)($m['signed_at'] ?? ''), 'imza_ad' => (string)($m['imza_ad'] ?? ''), 'text' => (string)$m['metn']] : null,
        'track' => function_exists('o_track_url') ? o_track_url($oid, $code) : '', 'wa_phone' => mq_phone((string)($o['telefon'] ?? ''))];
}
/** Qiyməti, endirimi, avansı, hazır olma tarixini yazır və müqaviləni ERP şablonundan hazırlayır. [ok, mesaj, info] */
function sk_deal_set(mysqli $c, int $oid, array $in, string $by): array {
    require_once __DIR__ . '/muqavile_lib.php'; sk_deal_ensure($c);
    $o = d_one($c, "SELECT * FROM sifarisler WHERE id=$oid"); if (!$o) return [false, 'Sifariş tapılmadı', []];
    $m = mq_ensure($c) ? mq_for_order($c, $oid) : [];
    if ($m && $m['status'] === 'imzalandi') return [false, 'Müqavilə artıq imzalanıb — qiymət və avans ERP-də dəyişdirilir', sk_deal_info($c, $oid)];
    $total = round((float)($in["total"] ?? 0), 2); $disc = round(max(0, (float)($in["endirim"] ?? 0)), 2); $adv = round(max(0, (float)($in["avans"] ?? 0)), 2);
    if (!($total > 0 && $total <= 10000000)) return [false, 'Məbləğ düzgün deyil', []];
    if ($adv > $total) return [false, 'Avans ümumi məbləğdən çox ola bilməz', []];
    $mq = d_col($c, 'sifarisler', 'miqdar') ? max(1, (int)($o['miqdar'] ?? 1)) : 1;
    if ($mq > 1) return [false, 'Sifarişin miqdarı ' . $mq . '-dir — qiyməti ERP-də yazın', []];
    $u = $c->prepare('UPDATE sifarisler SET qiymet=? WHERE id=?'); $u->bind_param('di', $total, $oid); $u->execute(); $u->close();
    $method = mb_substr(trim((string)($in['method'] ?? '')), 0, 40);
    $k = d_one($c, "SELECT avans_pay FROM skaf_olcu WHERE sifaris_id=$oid") ?: [];
    if (!$k) { $c->query("INSERT IGNORE INTO skaf_olcu (sifaris_id, updated_at) VALUES ($oid, NOW())"); }
    $payId = (int)($k['avans_pay'] ?? 0); $P = sk_pay_cols($c);
    // avans: tətbiqdən alınan avans bir ödəniş sətridir — təkrar göndərmə onu yeniləyir (ikiləşmir)
    if ($P) {
        if ($payId && !d_one($c, "SELECT id FROM satis_odenisleri WHERE id=$payId{$P['del']}")) $payId = 0;
        if ($adv > 0) {
            if ($payId) { $q = $c->prepare("UPDATE satis_odenisleri SET `{$P['am']}`=?" . (d_col($c, 'satis_odenisleri', 'method') ? ', method=?' : '') . " WHERE id=?");
                if (d_col($c, 'satis_odenisleri', 'method')) $q->bind_param('dsi', $adv, $method, $payId); else $q->bind_param('di', $adv, $payId); $q->execute(); $q->close(); }
            else { $cols = ['satis_type', 'satis_id', $P['dt'], $P['am']]; $qs = ['?', '?', 'NOW()', '?']; $types = 'sid'; $bind = ['sifaris', $oid, $adv];
                if (d_col($c, 'satis_odenisleri', 'method')) { $cols[] = 'method'; $qs[] = '?'; $types .= 's'; $bind[] = $method; }
                if (d_col($c, 'satis_odenisleri', 'qeyd')) { $cols[] = 'qeyd'; $qs[] = '?'; $types .= 's'; $bind[] = 'Avans — Şkaf Cızım (yerində)'; }
                $q = $c->prepare('INSERT INTO satis_odenisleri (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $qs) . ')'); $q->bind_param($types, ...$bind); $q->execute(); $payId = (int)$q->insert_id; $q->close(); }
        } elseif ($payId) { $c->query(d_col($c, 'satis_odenisleri', 'deleted_at') ? "UPDATE satis_odenisleri SET deleted_at=NOW() WHERE id=$payId" : "DELETE FROM satis_odenisleri WHERE id=$payId"); $payId = 0; }
    }
    $q = $c->prepare('UPDATE skaf_olcu SET endirim=?, avans=?, avans_pay=?, avans_method=?, qiymet=?, updated_at=NOW(), updated_by=? WHERE sifaris_id=?');
    $pid = $payId ?: null; $q->bind_param('ddisdsi', $disc, $adv, $pid, $method, $total, $by, $oid); $q->execute(); $q->close();
    $eta = trim((string)($in['eta'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $eta) && function_exists('o_eta_set')) o_eta_set($c, $oid, $eta, '', $by);
    mq_create($c, $oid, $by);
    return [true, 'Müqavilə hazırdır', sk_deal_info($c, $oid)];
}
/** Müştərinin yerində (planşetdə) imzası — ERP-nin onlayn imzası ilə eyni: istehsal açılır, WhatsApp bildirişi, admin bildirişi */
function sk_deal_sign(mysqli $c, int $oid, string $ad, string $png, string $ua): array {
    require_once __DIR__ . '/muqavile_lib.php';
    $m = mq_ensure($c) ? mq_for_order($c, $oid) : [];
    if (!$m) return [false, 'Əvvəlcə müqaviləni hazırlayın', []];
    [$ok, $msg] = mq_sign($c, $m, $ad, $png, (string)($_SERVER['REMOTE_ADDR'] ?? ''), 'Şkaf Cızım (yerində): ' . $ua);
    return [$ok, $msg, sk_deal_info($c, $oid)];
}
/** Müqavilənin «Sifarişin detalları» bölməsinə tətbiqdən gələn sətirlər: şkafların siyahısı və endirim */
function sk_contract_lines(mysqli $c, int $oid): array {
    if (!d_table($c, 'skaf_olcu')) return [];
    sk_deal_ensure($c);
    $k = d_one($c, "SELECT summary, endirim FROM skaf_olcu WHERE sifaris_id=$oid"); if (!$k) return [];
    $L = []; $sm = json_decode((string)($k['summary'] ?? ''), true);
    if (is_array($sm) && !empty($sm['list']) && is_array($sm['list'])) { $L[] = 'Eskiz (ölçülər mm, en × hündürlük × dərinlik):'; foreach (array_slice($sm['list'], 0, 30) as $ln) $L[] = '  - ' . mb_substr((string)$ln, 0, 120); }
    if ((float)($k['endirim'] ?? 0) > 0) $L[] = 'Endirim: ' . d_money((float)$k['endirim']) . ' (ümumi məbləğə daxildir)';
    return $L;
}

/* ---------- API: açar və CORS ---------- *//* ---------- API: açar və CORS ---------- */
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
