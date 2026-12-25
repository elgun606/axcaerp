<?php
declare(strict_types=1);
/**
 * inc/detal_lib.php - Detal və qalıq anbarı.
 *  tip='detal' — hazır kəsilmiş detallar (məs. «41678 · Hazır rəf» → Polka 760×280, 12 ədəd). Kateqoriya = məhsul kodu + adı və ya sərbəst ad.
 *  tip='qaliq' — kəsimdən qalan lövhə parçaları (Q-0001…), hər biri 1 ədəd, QR etiketli. Şkaf Cızım tətbiqi ilə sinxron (skaf_api.php?a=stok).
 * Material mətnlə saxlanır (məs. «Ağ mat Embawood»), mat_id — Şkaf Cızımdakı materialın id-si (kəsimdə uyğunlaşdırma üçün).
 */
require_once __DIR__ . '/dash_lib.php';

function da_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true;
    $c->query("CREATE TABLE IF NOT EXISTS detal_anbar (
        id INT AUTO_INCREMENT PRIMARY KEY,
        kod VARCHAR(20) NOT NULL,
        tip VARCHAR(8) NOT NULL DEFAULT 'detal',
        kateqoriya VARCHAR(120) NOT NULL DEFAULT '',
        product_id INT NULL,
        ad VARCHAR(120) NOT NULL DEFAULT '',
        material VARCHAR(120) NOT NULL DEFAULT '',
        mat_id VARCHAR(60) NOT NULL DEFAULT '',
        qalinliq DECIMAL(5,1) NOT NULL DEFAULT 18,
        uzun INT NOT NULL DEFAULT 0,
        en INT NOT NULL DEFAULT 0,
        tekstura VARCHAR(1) NOT NULL DEFAULT '',
        say INT NOT NULL DEFAULT 1,
        yer VARCHAR(80) NOT NULL DEFAULT '',
        menbe VARCHAR(190) NOT NULL DEFAULT '',
        pid VARCHAR(64) NOT NULL DEFAULT '',
        pos VARCHAR(120) NOT NULL DEFAULT '',
        qeyd VARCHAR(255) NOT NULL DEFAULT '',
        status VARCHAR(8) NOT NULL DEFAULT 'var',
        created_at DATETIME NOT NULL,
        updated_at BIGINT NOT NULL DEFAULT 0,
        used_at DATETIME NULL,
        used_qeyd VARCHAR(190) NOT NULL DEFAULT '',
        used_pid VARCHAR(64) NOT NULL DEFAULT '',
        UNIQUE KEY kod (kod), KEY tip (tip, status), KEY mat (material)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!d_col($c, 'detal_anbar', 'used_pid')) $c->query("ALTER TABLE detal_anbar ADD COLUMN used_pid VARCHAR(64) NOT NULL DEFAULT ''");
    if (!d_col($c, 'detal_anbar', 'tekstura')) $c->query("ALTER TABLE detal_anbar ADD COLUMN tekstura VARCHAR(1) NOT NULL DEFAULT '' AFTER en");
    $c->query("CREATE TABLE IF NOT EXISTS detal_anbar_hist (id INT AUTO_INCREMENT PRIMARY KEY, detal_id INT NOT NULL, tarix DATETIME NOT NULL, miqdar INT NOT NULL, qeyd VARCHAR(190) NOT NULL DEFAULT '', user_id INT NULL, KEY d (detal_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Tekstura (damar) istiqaməti: L — uzun tərəf boyunca, W — qısa tərəf (en) boyunca, '' — teksturasız. */
const DA_TEX = ['' => 'Teksturasız', 'L' => '↔ uzun tərəf boyunca', 'W' => '↕ qısa tərəf (en) boyunca'];
/** «1»/«2» (yazılan 1-ci/2-ci ölçü boyunca) və ya L/W → L/W/'' */
function da_tex(string $g, float $a = 0, float $b = 0): string {
    $g = strtoupper(trim($g));
    if ($g === '1' || $g === '2') { if ($a <= 0 || $b <= 0) return ''; $along = $g === '1' ? $a : $b; $other = $g === '1' ? $b : $a; return $along >= $other ? 'L' : 'W'; }
    return in_array($g, ['L', 'W'], true) ? $g : '';
}
function da_tex_sign(array $r): string { $g = (string)($r['tekstura'] ?? ''); return $g === 'L' ? '↔' : ($g === 'W' ? '↕' : ''); }
const DA_TIP = ['detal' => 'Hazır detal', 'qaliq' => 'Qalıq (lövhə parçası)'];
const DA_ADLAR = ['Polka', 'Alt-üst', 'Yan', 'Arxa', 'Qapaq', 'Siyirmə üzü', 'Siyirmə yanı', 'Siyirmə dibi', 'Dəzgah', 'Plintus', 'Fasad', 'Rəf dayağı'];

function da_ms(): int { return (int)round(microtime(true) * 1000); }

/** Müqayisə üçün: «Ağ-Mat EMBAWOOD 18» → «agmatembawood18» */
function da_norm(string $s): string {
    $s = str_replace(["\u{0307}", 'İ', 'I', 'ı'], ['', 'i', 'i', 'i'], $s);
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, ['ə' => 'e', 'ö' => 'o', 'ü' => 'u', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'â' => 'a']);
    return preg_replace('/[^a-z0-9]+/', '', $s) ?? '';
}
/** Axtarış sözləri (2+ simvol, normallaşdırılmış). */
function da_words(string $s): array {
    $s = str_replace(["\u{0307}", 'İ', 'I', 'ı'], ['', 'i', 'i', 'i'], $s);
    $s = strtr(mb_strtolower($s, 'UTF-8'), ['ə' => 'e', 'ö' => 'o', 'ü' => 'u', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'â' => 'a']);
    return array_values(array_filter(preg_split('/[^a-z0-9]+/', $s) ?: [], fn($w) => strlen($w) >= 2));
}

/** Növbəti kod: Q-0001 (qalıq), D-0001 (detal). */
function da_next_kod(mysqli $c, string $tip): string {
    da_ensure($c); $p = $tip === 'qaliq' ? 'Q-' : 'D-';
    $r = d_one($c, "SELECT MAX(CAST(SUBSTRING(kod, 3) AS UNSIGNED)) n FROM detal_anbar WHERE kod LIKE '$p%'");
    $z = d_one($c, "SHOW TABLES LIKE 'anbar_silinen'") ? d_one($c, "SELECT MAX(CAST(SUBSTRING_INDEX(SUBSTRING(ad, 3), ' ', 1) AS UNSIGNED)) n FROM anbar_silinen WHERE nov='D' AND ad LIKE '$p%'") : [];   // silinmiş kod təkrar verilmir: köhnə etiket başqa taxtanı göstərməsin
    return $p . str_pad((string)(max((int)($r['n'] ?? 0), (int)($z['n'] ?? 0)) + 1), 4, '0', STR_PAD_LEFT);
}

function da_hist(mysqli $c, int $id, int $q, string $qeyd, int $uid): void {
    $st = $c->prepare('INSERT INTO detal_anbar_hist (detal_id, tarix, miqdar, qeyd, user_id) VALUES (?, NOW(), ?, ?, ?)'); if (!$st) return;
    $u = $uid > 0 ? $uid : null; $qeyd = mb_substr($qeyd, 0, 190); $st->bind_param('iisi', $id, $q, $qeyd, $u); $st->execute(); $st->close();
}

/** Şkaf Cızımın materialları (ERP-dəki ayarlar sənədindən): [[id, name, t]] */
function da_skaf_mats(mysqli $c): array {
    $r = d_one($c, "SELECT data FROM skaf_bulud WHERE doc='settings' AND deleted=0 LIMIT 1");
    if (!$r) return [];
    $s = json_decode((string)$r['data'], true); $o = [];
    foreach ((array)($s['materials'] ?? []) as $m) {
        if (!is_array($m) || !empty($m['glass']) || trim((string)($m['name'] ?? '')) === '') continue;
        $o[] = ['id' => (string)($m['id'] ?? ''), 'name' => trim((string)$m['name']), 't' => (float)($m['t'] ?? 18)];
    }
    return $o;
}
/** Material seçimi üçün siyahı: Şkaf Cızım materialları + anbarda olan adlar. [norm => ['name','id','t']] */
function da_mat_list(mysqli $c): array {
    da_ensure($c); $o = [];
    try { foreach (da_skaf_mats($c) as $m) $o[da_norm($m['name'])] = $m; } catch (Throwable $e) { /* skaf_bulud cədvəli yoxdur */ }
    foreach (d_rows($c, "SELECT material, MAX(mat_id) mid, MAX(qalinliq) t FROM detal_anbar WHERE material<>'' GROUP BY material") as $r) {
        $k = da_norm((string)$r['material']); if (!isset($o[$k])) $o[$k] = ['id' => (string)$r['mid'], 'name' => (string)$r['material'], 't' => (float)$r['t']];
    }
    uasort($o, fn($a, $b) => strcmp($a['name'], $b['name'])); return $o;
}
/** Kateqoriya təklifləri: hazır məhsullar («kod · ad») + mövcud kateqoriyalar. */
function da_cat_list(mysqli $c): array {
    da_ensure($c); $o = [];
    try {
        $arx = d_col($c, 'products', 'arxiv') ? ' WHERE arxiv=0' : '';
        foreach (d_rows($c, "SELECT id, ad, kod FROM products$arx ORDER BY ad LIMIT 400") as $p) { $n = trim(((string)($p['kod'] ?? '') !== '' ? $p['kod'] . ' · ' : '') . $p['ad']); if ($n !== '') $o[$n] = (int)$p['id']; }
    } catch (Throwable $e) { /* products cədvəli yoxdur */ }
    foreach (d_rows($c, "SELECT DISTINCT kateqoriya FROM detal_anbar WHERE kateqoriya<>'' ORDER BY kateqoriya") as $r) if (!isset($o[$r['kateqoriya']])) $o[(string)$r['kateqoriya']] = 0;
    return $o;
}

/** Yeni detal/qalıq. $f: tip, kateqoriya, ad, material, mat_id, qalinliq, uzun, en, say, yer, qeyd, menbe, kod?, pid?, pos?. Qaytarır [ok, mesaj, id]. */
function da_add(mysqli $c, array $f, int $uid): array {
    da_ensure($c);
    $tip = ($f['tip'] ?? '') === 'qaliq' ? 'qaliq' : 'detal';
    $L = (int)round((float)($f['uzun'] ?? 0)); $W = (int)round((float)($f['en'] ?? 0));
    if ($L <= 0 || $W <= 0) return [false, 'Ölçünü (uzunluq × en) yazın.', 0];
    $g = da_tex((string)($f['tekstura'] ?? ''), $L, $W);   // «1»/«2» yazılan ölçüyə görə — dəyişdirmədən əvvəl
    if ($W > $L) [$L, $W] = [$W, $L];
    $mat = mb_substr(trim((string)($f['material'] ?? '')), 0, 120); if ($mat === '') return [false, 'Materialı (rəngi) yazın.', 0];
    $kat = mb_substr(trim((string)($f['kateqoriya'] ?? '')), 0, 120); $ad = mb_substr(trim((string)($f['ad'] ?? '')), 0, 120);
    if ($tip === 'detal' && $ad === '') return [false, 'Detalın adını yazın (məs. Polka, Alt-üst).', 0];
    if ($tip === 'qaliq') { $ad = $ad !== '' ? $ad : 'Qalıq'; }
    $say = $tip === 'qaliq' ? 1 : max(1, (int)($f['say'] ?? 1));
    $t = (float)($f['qalinliq'] ?? 18); if ($t <= 0 || $t > 100) $t = 18;
    $mid = mb_substr(trim((string)($f['mat_id'] ?? '')), 0, 60);
    $ml = da_mat_list($c); $mk = $ml[da_norm($mat)] ?? null;
    if ($mk) { $mat = $mk['name']; if ($mid === '') $mid = (string)$mk['id']; }   // eyni materialın yazılışı bir cür olsun
    $pidp = 0; if ($kat !== '') { $cl = da_cat_list($c); $pidp = (int)($cl[$kat] ?? 0); }
    // eyni hazır detal (kateqoriya, ad, material, ölçü) artıq varsa — yeni sətir yox, sayı artır
    if ($tip === 'detal' && trim((string)($f['kod'] ?? '')) === '') {
        $st = $c->prepare("SELECT id, kod FROM detal_anbar WHERE tip='detal' AND kateqoriya=? AND ad=? AND material=? AND uzun=? AND en=? AND tekstura=? AND ABS(qalinliq-?)<0.05 ORDER BY status='var' DESC, id LIMIT 1");
        $st->bind_param('sssiisd', $kat, $ad, $mat, $L, $W, $g, $t); $st->execute(); $ex = $st->get_result()->fetch_assoc(); $st->close();
        if ($ex) { $r = da_move($c, (int)$ex['id'], $say, 'Giriş' . ($f['qeyd'] ?? '' ? ': ' . $f['qeyd'] : ''), $uid); return [$r[0], $ex['kod'] . ' (+' . $say . ') anbara yazıldı.', (int)$ex['id']]; }
    }
    $kod = strtoupper(trim((string)($f['kod'] ?? '')));
    if ($kod === '' || !preg_match('/^[QD]-\d{1,8}$/', $kod)) $kod = da_next_kod($c, $tip);
    elseif (d_one($c, "SELECT id FROM detal_anbar WHERE kod='" . $c->real_escape_string($kod) . "'")) return [false, $kod . ' artıq var.', 0];
    $yer = mb_substr(trim((string)($f['yer'] ?? '')), 0, 80); $qeyd = mb_substr(trim((string)($f['qeyd'] ?? '')), 0, 255);
    $menbe = mb_substr(trim((string)($f['menbe'] ?? '')), 0, 190); $pid = mb_substr((string)($f['pid'] ?? ''), 0, 64); $pos = mb_substr((string)($f['pos'] ?? ''), 0, 120);
    $now = da_ms(); $pp = $pidp > 0 ? $pidp : null;
    $st = $c->prepare("INSERT INTO detal_anbar (kod, tip, kateqoriya, product_id, ad, material, mat_id, qalinliq, uzun, en, tekstura, say, yer, menbe, pid, pos, qeyd, status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'var',NOW(),?)");
    if (!$st) return [false, 'Saxlanmadı: ' . $c->error, 0];
    $st->bind_param('sssisssdiisisssssi', $kod, $tip, $kat, $pp, $ad, $mat, $mid, $t, $L, $W, $g, $say, $yer, $menbe, $pid, $pos, $qeyd, $now);
    $ok = $st->execute(); $id = (int)$st->insert_id; $st->close();
    if (!$ok) return [false, 'Saxlanmadı.', 0];
    da_hist($c, $id, $say, 'Anbara yazıldı' . ($menbe !== '' ? ': ' . $menbe : ''), $uid);
    return [true, $kod . ' anbara yazıldı.', $id];
}

/** Say dəyiş: $d > 0 giriş, $d < 0 istifadə (0-a düşəndə status=bitdi). Qalıq üçün d=-1 istifadə, +1 qaytar. */
function da_move(mysqli $c, int $id, int $d, string $qeyd, int $uid): array {
    da_ensure($c); $r = d_one($c, "SELECT * FROM detal_anbar WHERE id=$id"); if (!$r || $d === 0) return [false, 'Tapılmadı.'];
    if ($r['tip'] === 'qaliq') {
        if ($d < 0 && $r['status'] !== 'var') return [false, $r['kod'] . ' artıq istifadə olunub.'];
        if ($d > 0 && $r['status'] === 'var') return [false, $r['kod'] . ' artıq anbardadır.'];
        $st = $d < 0 ? 'bitdi' : 'var'; $now = da_ms(); $uq = mb_substr($qeyd, 0, 190);
        $s = $c->prepare("UPDATE detal_anbar SET status=?, used_at=" . ($d < 0 ? 'NOW()' : 'NULL') . ", used_qeyd=?, used_pid='', updated_at=? WHERE id=?");
        $uq2 = $d < 0 ? $uq : ''; $s->bind_param('ssii', $st, $uq2, $now, $id); $s->execute(); $s->close();
        da_hist($c, $id, $d < 0 ? -1 : 1, $qeyd !== '' ? $qeyd : ($d < 0 ? 'İstifadə olundu' : 'Anbara qaytarıldı'), $uid);
        return [true, $r['kod'] . ($d < 0 ? ' anbardan çıxarıldı.' : ' anbara qaytarıldı.')];
    }
    $cur = $r['status'] === 'var' ? (int)$r['say'] : 0; $new = $cur + $d;
    if ($new < 0) return [false, 'Anbarda yalnız ' . $cur . ' ədəd var.'];
    $now = da_ms(); $st = $new > 0 ? 'var' : 'bitdi';
    $c->query("UPDATE detal_anbar SET say=$new, status='$st', used_at=" . ($new > 0 ? 'NULL' : 'NOW()') . ", updated_at=$now WHERE id=$id");
    da_hist($c, $id, $d, $qeyd !== '' ? $qeyd : ($d < 0 ? 'İstifadə olundu' : 'Giriş'), $uid);
    return [true, $r['kod'] . ': ' . $cur . ' → ' . $new . ' ədəd'];
}

function da_delete(mysqli $c, int $id): bool { da_ensure($c); $c->query("DELETE FROM detal_anbar WHERE id=$id"); $ok = $c->affected_rows > 0; $c->query("DELETE FROM detal_anbar_hist WHERE detal_id=$id"); return $ok; }

/** Sahəni dəyiş (cədvəldən). */
function da_set(mysqli $c, int $id, string $f, string $v): array {
    da_ensure($c); $map = ['kateqoriya' => 120, 'ad' => 120, 'material' => 120, 'yer' => 80, 'qeyd' => 255];
    if (isset($map[$f])) {
        $v = mb_substr(trim($v), 0, $map[$f]); if ($f === 'material' && $v === '') return [false, 'Material boş ola bilməz.'];
        $now = da_ms(); $st = $c->prepare("UPDATE detal_anbar SET $f=?, updated_at=? WHERE id=?"); $st->bind_param('sii', $v, $now, $id); $st->execute(); $st->close();
        if ($f === 'material') { $ml = da_mat_list($c); $mid = (string)($ml[da_norm($v)]['id'] ?? ''); $st = $c->prepare('UPDATE detal_anbar SET mat_id=? WHERE id=?'); $st->bind_param('si', $mid, $id); $st->execute(); $st->close(); }
        if ($f === 'kateqoriya') { $cl = da_cat_list($c); $pp = (int)($cl[$v] ?? 0); $c->query('UPDATE detal_anbar SET product_id=' . ($pp > 0 ? $pp : 'NULL') . " WHERE id=$id"); }
        return [true, 'OK'];
    }
    if ($f === 'olcu') {
        if (!preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*[x×*х]\s*(\d+(?:[.,]\d+)?)(?:\s*[x×*х]\s*(\d+(?:[.,]\d+)?))?\s*$/u', $v, $m)) return [false, 'Ölçünü «760×280» və ya «760×280×18» kimi yazın.'];
        $L = (int)round((float)str_replace(',', '.', $m[1])); $W = (int)round((float)str_replace(',', '.', $m[2])); if ($W > $L) [$L, $W] = [$W, $L];
        $t = isset($m[3]) && $m[3] !== '' ? (float)str_replace(',', '.', $m[3]) : null; $now = da_ms();
        $c->query("UPDATE detal_anbar SET uzun=$L, en=$W" . ($t ? ', qalinliq=' . $t : '') . ", updated_at=$now WHERE id=$id"); return [true, 'OK'];
    }
    if ($f === 'tekstura') { $g = da_tex($v); $now = da_ms(); $st = $c->prepare('UPDATE detal_anbar SET tekstura=?, updated_at=? WHERE id=?'); $st->bind_param('sii', $g, $now, $id); $st->execute(); $st->close(); return [true, 'OK']; }
    if ($f === 'say') { $r = d_one($c, "SELECT say, status FROM detal_anbar WHERE id=$id AND tip='detal'"); if (!$r) return [false, 'Tapılmadı.']; $cur = $r['status'] === 'var' ? (int)$r['say'] : 0; $n = (int)$v; if ($n < 0) return [false, 'Say mənfi ola bilməz.']; return $n === $cur ? [true, 'OK'] : da_move($c, $id, $n - $cur, 'Sayım', 0); }
    return [false, 'Tanınmadı.'];
}

/**
 * Siyahı. $o: q (sərbəst axtarış: material, ad, kateqoriya, kod, ölçü), tip, mat (material adı), kat, min_l, min_w, hamisi (istifadə olunanlar da).
 * Ölçü axtarışı: «600×300» — bu ölçüdə və ya daha böyük (qalıqlar üçün sığırsa); «600» — uzunluğu/eni 600 olan.
 */
function da_list(mysqli $c, array $o = []): array {
    da_ensure($c); $w = [];
    if (empty($o['hamisi'])) $w[] = "status='var'";
    if (!empty($o['tip']) && isset(DA_TIP[$o['tip']])) $w[] = "tip='" . $o['tip'] . "'";
    if (!empty($o['kat'])) $w[] = "kateqoriya='" . $c->real_escape_string((string)$o['kat']) . "'";
    $rows = d_rows($c, 'SELECT * FROM detal_anbar' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY tip, kateqoriya, ad, material, uzun DESC, en DESC, id');
    $mat = trim((string)($o['mat'] ?? '')); $mn = da_norm($mat);
    $q = trim((string)($o['q'] ?? '')); $minL = (int)($o['min_l'] ?? 0); $minW = (int)($o['min_w'] ?? 0); $exact = [];
    if ($q !== '' && preg_match('/(\d{2,4})\s*[x×*х]\s*(\d{2,4})/u', $q, $m)) { $a = (int)$m[1]; $b = (int)$m[2]; $minL = max($minL, max($a, $b)); $minW = max($minW, min($a, $b)); $q = trim(str_replace($m[0], ' ', $q)); }
    elseif ($q !== '' && preg_match('/(?<![\d-])([1-9]\d{2,3})(?!\d)/', $q, $m)) { $exact[] = (int)$m[1]; $q = trim(preg_replace('/(?<![\d-])' . $m[1] . '(?!\d)/', ' ', $q, 1) ?? $q); }
    $words = da_words($q);
    // sual sözləri axtarışa düşmür; «detal»/«qalıq» növü seçir
    $stop = ['hansi', 'hansilar', 'olcude', 'olcu', 'olculu', 'olcusu', 'var', 'varmi', 'mi', 'mu', 'ne', 'nece', 'neqeder', 'qeder', 'anbarda', 'anbar', 'bizde', 'goster', 'de', 'da', 've', 'ile', 'olan', 'reng', 'rengde', 'rengli', 'mm', 'sm', 'eded', 'nedir', 'hazir', 'kesilmis'];
    $wantD = (bool)array_intersect($words, ['detal', 'detallar', 'detali', 'detallari']); $wantQ = (bool)array_intersect($words, ['qaliq', 'qaliqlar', 'qaliqi', 'qaliqlari', 'artiq']);
    $words = array_values(array_filter($words, fn($w) => !in_array($w, $stop, true) && !in_array($w, ['detal', 'detallar', 'detali', 'detallari', 'qaliq', 'qaliqlar', 'qaliqi', 'qaliqlari', 'artiq'], true)));
    $tipQ = $wantD !== $wantQ ? ($wantD ? 'detal' : 'qaliq') : '';
    $out = [];
    foreach ($rows as $r) {
        $r['uzun'] = (int)$r['uzun']; $r['en'] = (int)$r['en']; $r['say'] = (int)$r['say'];
        if ($mn !== '' && strpos(da_norm((string)$r['material']), $mn) === false) continue;
        if ($minL > 0 && ($r['uzun'] < $minL || $r['en'] < $minW)) continue;
        if ($tipQ !== '' && $r['tip'] !== $tipQ) continue;
        if ($exact && !in_array($r['uzun'], $exact, true) && !in_array($r['en'], $exact, true) && strpos($r['kod'] . ' ' . $r['kateqoriya'] . ' ' . $r['ad'] . ' ' . $r['qeyd'], (string)$exact[0]) === false) continue;
        if ($words) {
            $hay = implode(' ', da_words($r['kod'] . ' ' . $r['kateqoriya'] . ' ' . $r['ad'] . ' ' . $r['material'] . ' ' . $r['yer'] . ' ' . $r['menbe'] . ' ' . $r['qeyd'] . ' ' . DA_TIP[$r['tip']] . ' ' . ($r['tip'] === 'qaliq' ? 'qaliq qaliqlar' : 'detal detallar')));
            $hayN = da_norm($hay); $ok = true;
            foreach ($words as $wd) { if (strpos($hay, $wd) === false && strpos($hayN, $wd) === false) { if (strlen($wd) >= 4 && strpos($hayN, substr($wd, 0, -1)) !== false) continue; $ok = false; break; } }
            if (!$ok) continue;
        }
        $out[] = $r;
    }
    return $out;
}

/** Qruplaşdırma: detallar kateqoriya üzrə, qalıqlar material üzrə. [['tip','ad','rows','say','m2']] */
function da_groups(array $rows): array {
    $g = [];
    foreach ($rows as $r) {
        $key = $r['tip'] === 'qaliq' ? 'q|' . $r['material'] : 'd|' . ($r['kateqoriya'] !== '' ? $r['kateqoriya'] : 'Kateqoriyasız');
        if (!isset($g[$key])) $g[$key] = ['tip' => $r['tip'], 'ad' => $r['tip'] === 'qaliq' ? $r['material'] : ($r['kateqoriya'] !== '' ? $r['kateqoriya'] : 'Kateqoriyasız'), 'rows' => [], 'say' => 0, 'm2' => 0.0];
        $n = $r['status'] === 'var' ? max(1, (int)$r['say']) : 0;
        $g[$key]['rows'][] = $r; $g[$key]['say'] += $n; $g[$key]['m2'] += $n * $r['uzun'] * $r['en'] / 1e6;
    }
    uasort($g, fn($a, $b) => [$a['tip'] === 'qaliq' ? 1 : 0, $a['ad']] <=> [$b['tip'] === 'qaliq' ? 1 : 0, $b['ad']]);
    return array_values($g);
}

function da_size(array $r): string { return $r['uzun'] . '×' . $r['en'] . '×' . rtrim(rtrim(number_format((float)$r['qalinliq'], 1, '.', ''), '0'), '.'); }
/** «tekstura 600 boyunca ↔» */
function da_tex_text(array $r): string { $g = (string)($r['tekstura'] ?? ''); return $g === '' ? '' : 'tekstura ' . ($g === 'L' ? $r['uzun'] : $r['en']) . ' boyunca ' . da_tex_sign($r); }

/** Asistent üçün mətn: material/ölçü/ad üzrə axtarış, kateqoriyalara bölünmüş. */
function da_text(mysqli $c, string $q, string $tip = ''): string {
    $rows = da_list($c, ['q' => $q, 'tip' => $tip]);
    if (!$rows) {
        $all = da_list($c, []); if (!$all) return 'Detal və qalıq anbarı boşdur. [Detal anbarı](detal_anbar.php) səhifəsindən əlavə edin.';
        $mats = array_unique(array_map(fn($r) => $r['material'], $all));
        return '«' . $q . '» üzrə anbarda heç nə tapılmadı. Anbarda olan materiallar: ' . implode(', ', array_slice($mats, 0, 15)) . '.';
    }
    $out = []; $tot = 0; $lim = 70;
    foreach (da_groups($rows) as $g) {
        $out[] = ($g['tip'] === 'qaliq' ? 'QALIQLAR — ' : '') . $g['ad'] . ' (' . $g['say'] . ' əd.' . ($g['tip'] === 'qaliq' ? ', ' . number_format($g['m2'], 2) . ' m²' : '') . '):';
        foreach ($g['rows'] as $r) {
            if ($lim-- <= 0) break 2;
            $tot++;
            $out[] = '• ' . ($r['tip'] === 'qaliq' ? $r['kod'] . ' ' : $r['ad'] . ' — ') . da_size($r) . ' mm' . (($tx = da_tex_text($r)) !== '' ? ' (' . $tx . ')' : '') . ', ' . $r['material'] . ($r['tip'] === 'detal' ? ' — ' . $r['say'] . ' əd.' : '') . ($r['yer'] !== '' ? ' (yer: ' . $r['yer'] . ')' : '') . ($r['tip'] === 'qaliq' && $r['menbe'] !== '' ? ' — ' . $r['menbe'] : '');
        }
    }
    if ($lim <= 0) $out[] = '… siyahı uzundur, qalanı [Detal anbarı](detal_anbar.php?q=' . rawurlencode($q) . ') səhifəsində.';
    $out[] = 'Səhifə: [Detal anbarı](detal_anbar.php?q=' . rawurlencode($q) . ')';
    return implode("\n", $out);
}

/* ---------- Şkaf Cızım ilə sinxron ---------- */
/** Tətbiq üçün sətir. */
function da_api_row(array $r): array {
    return ['id' => (string)$r['kod'], 'kind' => (string)$r['tip'], 'cat' => (string)$r['kateqoriya'], 'name' => (string)$r['ad'], 'matName' => (string)$r['material'], 'mat' => (string)$r['mat_id'],
        't' => (float)$r['qalinliq'], 'L' => (int)$r['uzun'], 'W' => (int)$r['en'], 'g' => (string)($r['tekstura'] ?? ''), 'qty' => (int)$r['say'], 'yer' => (string)$r['yer'], 'src' => (string)$r['menbe'], 'pid' => (string)$r['pid'], 'pos' => (string)$r['pos'],
        'date' => substr((string)$r['created_at'], 0, 10), 'used' => $r['status'] === 'var' ? '' : (substr((string)($r['used_at'] ?? ''), 0, 10) ?: date('Y-m-d')), 'usedBy' => $r['status'] === 'var' ? '' : (string)($r['used_pid'] ?? ''), 'upd' => (int)$r['updated_at']];
}
/** Bütün anbar (istifadə olunanlar son 120 gün). */
function da_api_all(mysqli $c): array {
    da_ensure($c);
    return array_map('da_api_row', d_rows($c, "SELECT * FROM detal_anbar WHERE status='var' OR used_at > NOW() - INTERVAL 120 DAY ORDER BY id"));
}
/**
 * Tətbiqdən gələn dəyişikliklər: [{id:'Q-0012', kind, matName, mat, t, L, W, qty?, src, pid, pos, date, used?, del?, upd}]
 * Daha yeni «upd» qalib gəlir. Yeni kod — yaradılır. Qaytarır [yazılan, keçilən].
 */
function da_api_put(mysqli $c, array $items, int $uid = 0): array {
    da_ensure($c); $ok = 0; $skip = 0;
    foreach ($items as $it) {
        if (!is_array($it)) { $skip++; continue; }
        $kod = strtoupper(trim((string)($it['id'] ?? ''))); if (!preg_match('/^[QD]-\d{1,8}$/', $kod)) { $skip++; continue; }
        $upd = min((int)($it['upd'] ?? 0) ?: da_ms(), da_ms() + 60000); $e = $c->real_escape_string($kod);
        $cur = d_one($c, "SELECT * FROM detal_anbar WHERE kod='$e'");
        if ($cur && (int)$cur['updated_at'] >= $upd) { $skip++; continue; }
        if (!empty($it['del'])) { if ($cur) { da_delete($c, (int)$cur['id']); $ok++; } continue; }
        if (!$cur) {
            [$w] = da_add($c, ['kod' => $kod, 'tip' => ($it['kind'] ?? '') === 'detal' ? 'detal' : 'qaliq', 'kateqoriya' => (string)($it['cat'] ?? ''), 'ad' => (string)($it['name'] ?? ''), 'material' => (string)($it['matName'] ?? ''), 'mat_id' => (string)($it['mat'] ?? ''),
                'qalinliq' => $it['t'] ?? 18, 'uzun' => $it['L'] ?? 0, 'en' => $it['W'] ?? 0, 'tekstura' => da_tex((string)($it['g'] ?? '')), 'say' => $it['qty'] ?? 1, 'menbe' => (string)($it['src'] ?? ''), 'pid' => (string)($it['pid'] ?? ''), 'pos' => (string)($it['pos'] ?? '')], $uid);
            if (!$w) { $skip++; continue; }
            $cur = d_one($c, "SELECT * FROM detal_anbar WHERE kod='$e'");
        }
        $id = (int)$cur['id']; $used = trim((string)($it['used'] ?? '')) !== '';
        if ($cur['tip'] === 'qaliq' && $used !== ($cur['status'] !== 'var')) da_move($c, $id, $used ? -1 : 1, $used ? 'İstifadə olundu (Şkaf Cızım)' : 'Qaytarıldı (Şkaf Cızım)', $uid);
        $ub = $used ? mb_substr((string)($it['usedBy'] ?? ''), 0, 64) : ''; $st = $c->prepare('UPDATE detal_anbar SET used_pid=? WHERE id=?'); $st->bind_param('si', $ub, $id); $st->execute(); $st->close();
        if (array_key_exists('g', $it)) { $g = da_tex((string)$it['g']); if ($g !== (string)$cur['tekstura']) { $st = $c->prepare('UPDATE detal_anbar SET tekstura=? WHERE id=?'); $st->bind_param('si', $g, $id); $st->execute(); $st->close(); } }
        if ($cur['tip'] === 'detal' && isset($it['qty'])) { $n = max(0, (int)$it['qty']); $have = $cur['status'] === 'var' ? (int)$cur['say'] : 0; if ($n !== $have) da_move($c, $id, $n - $have, 'Şkaf Cızım', $uid); }
        $c->query("UPDATE detal_anbar SET updated_at=$upd WHERE id=$id"); $ok++;
    }
    return [$ok, $skip];
}
