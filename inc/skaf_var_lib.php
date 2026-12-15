<?php
// Şkaf Cızım: konfiqurasiya, tətbiq ünvanı və eskiz variantları.
// Ayrı fayldır ki, müştəri səhifəsi (izle.php) bütün skaf_lib.php-ni yükləmədən variant linklərini göstərə bilsin
// (sikayet_lib.php ilə ad toqquşması olmasın). Lazım olan köməkçilər: d_one (db.php), o_track_secret (orders_lib.php).

function sk_cfg(string $k, string $def = ''): string {
    static $cfg = null;
    if ($cfg === null) { $f = __DIR__ . '/../config.local.php'; $t = is_file($f) ? include $f : []; $cfg = is_array($t) ? $t : []; }
    $v = $cfg[$k] ?? getenv('AXCA_' . $k);
    return is_string($v) ? $v : $def;
}
function sk_app_url(): string { return rtrim(sk_cfg('SKAF_APP_URL', 'https://skaf-sex.web.app'), '/'); }

/* ===== Eskiz variantları: hər sifariş üçün «Variant 1», «Variant 2» … — usta saxlayır, müştəri linklə yalnız baxır ===== */
const SK_MAX_VARIANTS = 30;
const SK_VAR_MAX_BYTES = 4000000;   // bir variantın JSON-u ən çox ~4 MB
function sk_var_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    return $ok = (bool)$c->query("CREATE TABLE IF NOT EXISTS skaf_variantlar (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sifaris_id INT NOT NULL,
        no INT NOT NULL,
        ad VARCHAR(80) NOT NULL DEFAULT '',
        project MEDIUMTEXT NOT NULL,
        settings MEDIUMTEXT NULL,
        olcu INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_by VARCHAR(80) NOT NULL DEFAULT '',
        UNIQUE KEY uq_var (sifaris_id, no),
        KEY idx_order (sifaris_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function sk_var_list(mysqli $c, int $oid): array {
    if (!sk_var_ensure($c) || $oid <= 0) return [];
    $out = []; $r = $c->query("SELECT no, ad, olcu, created_at, created_by FROM skaf_variantlar WHERE sifaris_id=$oid ORDER BY no");
    while ($r && ($x = $r->fetch_assoc())) $out[] = ['no' => (int)$x['no'], 'ad' => (string)$x['ad'] !== '' ? (string)$x['ad'] : 'Variant ' . (int)$x['no'], 'size' => (int)$x['olcu'], 'at' => (string)$x['created_at'], 'by' => (string)$x['created_by']];
    return $out;
}
function sk_var_get(mysqli $c, int $oid, int $no): ?array {
    if (!sk_var_ensure($c) || $oid <= 0 || $no <= 0) return null;
    $r = d_one($c, "SELECT no, ad, project, settings, created_at FROM skaf_variantlar WHERE sifaris_id=$oid AND no=$no LIMIT 1");
    return $r ?: null;
}
/** Yeni variant (nömrə: ən böyük + 1). Qaytarır: [ok, msg, no] */
function sk_var_add(mysqli $c, int $oid, string $project, ?string $settings, string $ad, string $by): array {
    if (!sk_var_ensure($c)) return [false, 'Cədvəl yaradılmadı', 0];
    if (strlen($project) > SK_VAR_MAX_BYTES || ($settings !== null && strlen($settings) > SK_VAR_MAX_BYTES)) return [false, 'Eskiz çox böyükdür', 0];
    $n = (int)(d_one($c, "SELECT COUNT(*) n FROM skaf_variantlar WHERE sifaris_id=$oid")['n'] ?? 0);
    if ($n >= SK_MAX_VARIANTS) return [false, 'Bir sifarişdə ən çox ' . SK_MAX_VARIANTS . ' variant ola bilər — köhnələrini silin', 0];
    for ($try = 0; $try < 3; $try++) {
        $no = (int)(d_one($c, "SELECT COALESCE(MAX(no),0)+1 n FROM skaf_variantlar WHERE sifaris_id=$oid")['n'] ?? 1);
        $st = $c->prepare('INSERT INTO skaf_variantlar (sifaris_id, no, ad, project, settings, olcu, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
        if (!$st) return [false, 'Saxlanmadı', 0];
        $ad1 = mb_substr(trim($ad), 0, 80); $sz = strlen($project); $by1 = mb_substr($by, 0, 80);
        $st->bind_param('iisssis', $oid, $no, $ad1, $project, $settings, $sz, $by1);
        $ok = @$st->execute(); $st->close();
        if ($ok) return [true, 'Variant ' . $no . ' saxlanıldı', $no];
    }
    return [false, 'Saxlanmadı', 0];
}
function sk_var_rename(mysqli $c, int $oid, int $no, string $ad): bool {
    if (!sk_var_ensure($c)) return false;
    $st = $c->prepare('UPDATE skaf_variantlar SET ad=? WHERE sifaris_id=? AND no=?'); if (!$st) return false;
    $ad1 = mb_substr(trim($ad), 0, 80); $st->bind_param('sii', $ad1, $oid, $no); $st->execute(); $n = $st->affected_rows; $st->close();
    return $n >= 0;
}
function sk_var_del(mysqli $c, int $oid, int $no): bool {
    if (!sk_var_ensure($c)) return false;
    return (bool)$c->query("DELETE FROM skaf_variantlar WHERE sifaris_id=$oid AND no=$no");
}
/** Müştəriyə gedən eskiz: qiymət, ödəniş, ERP və əlaqə məlumatı çıxarılır (yalnız müştərinin adı qalır). */
function sk_var_public_project(string $json): ?array {
    $p = json_decode($json, true); if (!is_array($p)) return null;
    foreach (['price', 'summary', 'erp', 'deal', 'pay', 'notes', 'history'] as $k) unset($p[$k]);
    $p['customer'] = ['name' => (string)($p['customer']['name'] ?? '')];
    return $p;
}
/** Görünüş ayarlarından qiymətlər çıxarılır (tətbiq onsuz da qiymətsiz göndərir — burada ikinci dəfə yoxlanır). */
function sk_var_public_settings(?array $s): ?array {
    if (!$s) return null;
    foreach (['hw', 'legPrices', 'metalPrices', 'handlePrices', 'laborPct', 'delivery', 'live', 'wtPrices', 'hwBrandP', 'erp'] as $k) unset($s[$k]);
    if (isset($s['edge']) && is_array($s['edge'])) unset($s['edge']['prices'], $s['edge']['pThin'], $s['edge']['pThick']);
    if (isset($s['materials']) && is_array($s['materials'])) foreach ($s['materials'] as &$m) if (is_array($m)) { $m['price'] = 0; $m['m2'] = 0; }
    unset($m);
    $s['shop'] = ['name' => (string)($s['shop']['name'] ?? '')];
    return $s;
}
/** Eskiz linkinin öz açarı: izləmə səhifəsinin (izle.php) açarından fərqlidir — müştəri 3D linki kiməsə göndərsə, ünvan/telefon görünmür. */
function sk_view_token(int $oid, string $code, bool $draft = false): string {
    return substr(hash_hmac('sha256', ($draft ? 'eskizd|' : 'eskiz|') . $oid . '|' . $code, o_track_secret()), 0, 16);
}
/** Müştərinin 3D baxış linki (Şkaf Cızım tətbiqi yalnız baxış rejimində): ERP-nin ünvanı linkin # hissəsindədir. */
/** $draft: işçi linki — saxlanmış variantlardan əlavə ustanın cari (yarımçıq) eskizini də göstərir; müştəriyə verilmir. */
function sk_view_url(int $oid, string $code, int $no = 0, bool $draft = false): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'axcaerp.com');
    if (!preg_match('/^[A-Za-z0-9.\-:]+$/', $host)) $host = 'axcaerp.com';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    $erp = 'https://' . $host . ($dir === '' || $dir === '.' ? '' : $dir);
    $e = rtrim(strtr(base64_encode($erp), '+/', '-_'), '=');
    return sk_app_url() . '/?bax=' . $oid . '&k=' . sk_view_token($oid, $code, $draft) . ($no > 0 ? '&v=' . $no : '') . '#e=' . $e;
}
