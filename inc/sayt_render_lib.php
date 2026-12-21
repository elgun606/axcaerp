<?php
declare(strict_types=1);
/**
 * inc/sayt_render_lib.php - axca.az satış saytının məhsul şəkilləri üçün AI interyer renderi.
 * Admin ERP-də şablonları işarələyir -> sayt 3D şəkli (axca.az/assets/thumbs) OpenAI şəkil redaktəsinə gedir ->
 * nəticə burada saxlanır (uploads/sayt) -> admin təsdiqləyəndə saytda kartın əsas şəkli olur.
 * Yalnız əl ilə vurulanlar render olunur; müştərinin dəyişiklikləri render olunmur.
 */
require_once __DIR__ . '/ai_render_lib.php';
require_once __DIR__ . '/dash_lib.php';

const SR_DIR = __DIR__ . '/../uploads/sayt';

function sr_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $ok = (bool)$c->query("CREATE TABLE IF NOT EXISTS sayt_render (
        id INT AUTO_INCREMENT PRIMARY KEY,
        k VARCHAR(64) NOT NULL,
        n VARCHAR(160) NOT NULL DEFAULT '',
        fayl VARCHAR(120) NOT NULL DEFAULT '',
        st VARCHAR(10) NOT NULL DEFAULT 'hazir',
        qapi VARCHAR(8) NOT NULL DEFAULT '',
        istek VARCHAR(400) NOT NULL DEFAULT '',
        model VARCHAR(64) NOT NULL DEFAULT '',
        kim VARCHAR(64) NOT NULL DEFAULT '',
        yaradildi DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY k_st (k, st)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // rəng variantları (c:ldsp-sonoma) üçün qapi sütunu genişlənir — bir dəfə
    if ($ok) { $L = d_one($c, "SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sayt_render' AND COLUMN_NAME='qapi'");
        if ($L && (int)$L['n'] < 40) $c->query("ALTER TABLE sayt_render MODIFY qapi VARCHAR(40) NOT NULL DEFAULT ''"); }
    return $ok;
}

/** Render variantı: 'bagli' (əsas rəng, qapılar bağlı), 'aciq' (qapılar açıq), 'studio' (təmiz fon, yalnız mebel — kartın əsas şəkli), 'c:<rəng>' (başqa rəngdə, qapılar bağlı) */
function sr_variant($v): string {
    if ($v === true || $v === '1' || $v === 'aciq') return 'aciq';
    if ($v === 'studio') return 'studio';
    if (is_string($v) && preg_match('/^c:[a-z0-9_-]{1,36}$/', $v)) return $v;
    return 'bagli';
}
function sr_vlabel(string $v): string { return $v === 'aciq' ? 'Qapılar açıq' : ($v === 'bagli' ? 'Qapılar bağlı' : ($v === 'studio' ? 'Təmiz fon' : 'Rəng: ' . substr($v, 2))); }

/** Saytın ünvanı (axca.az) */
function sr_site(): string { return rtrim(ar_cfg('SITE_URL', 'https://axca.az'), '/'); }

/** Saytdakı şablonlar (axca.az/api/katalog.php, 1 saat keş). */
function sr_catalog(bool $fresh = false): array {
    if (!is_dir(SR_DIR)) @mkdir(SR_DIR, 0755, true);
    $f = SR_DIR . '/.katalog.cache';
    $c = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if ($fresh || !is_array($c) || time() - (int)($c['at'] ?? 0) > 3600) {
        $ch = curl_init(sr_site() . '/api/katalog.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6]);
        $r = curl_exec($ch); curl_close($ch);
        $j = json_decode((string)$r, true);
        if (is_array($j) && !empty($j['models'])) { $c = ['at' => time(), 'models' => $j['models']]; @file_put_contents($f, json_encode($c, JSON_UNESCAPED_UNICODE), LOCK_EX); }
    }
    return is_array($c) ? (array)($c['models'] ?? []) : [];
}

/** Kateqoriyaya görə otaq və rəflərə qoyulacaq əşyalar */
function sr_scene(string $g): array {
    $m = [
        'wardrobe'  => ['a modern bright bedroom', 'neatly folded clothes, shirts and coats on hangers, a few shoe boxes and woven storage baskets'],
        'wardrobeM' => ['a modern bright bedroom', 'neatly folded clothes, shirts and coats on hangers, a few shoe boxes and woven storage baskets'],
        'kupeM'     => ['a modern bright bedroom', 'neatly folded clothes, shirts and coats on hangers, a few shoe boxes and woven storage baskets'],
        'wardroom'  => ['an elegant walk-in closet', 'hanging shirts, jackets and dresses, folded sweaters, handbags, shoes in rows and storage boxes'],
        'kitchen'   => ['a bright modern kitchen', 'plates, glasses, glass jars with pasta and spices, cookbooks and a small herb plant'],
        'hall'      => ['a stylish entrance hallway', 'pairs of shoes, a coat and a bag on hooks, an umbrella, a small plant and a decorative tray with keys'],
        'living'    => ['a cosy modern living room', 'books of different sizes, decorative vases, small plants, framed photos and storage boxes'],
        'storage'   => ['a cosy modern living room', 'books of different sizes, decorative vases, small plants, framed photos and storage boxes'],
        'metal'     => ['a modern loft-style living room with a concrete-look wall', 'books, plants in pots, ceramic vases, candles and a few decorative objects'],
        'desk'      => ['a calm home office', 'a closed laptop, a desk lamp, books, folders, a pen holder and a small plant'],
        'books'     => ['a cosy home library corner with a reading armchair', 'many books of different sizes and colours standing and stacked, a few small plants, ceramic vases, framed photos and bookends'],
        'bedroom'   => ['a cosy modern bedroom', 'a table lamp, a couple of books, a small plant and an alarm clock'],
        'trumo'     => ['an elegant bedroom', 'perfume bottles, a jewellery box, makeup brushes in a cup, cosmetics and a small flower vase'],
        'bath'      => ['a clean modern bathroom with tiles', 'rolled towels, soap dispensers, toiletry bottles, a small plant and woven baskets'],
        'laundry'   => ['a bright laundry room', 'a washing machine and dryer where the cabinet has space for them, detergent bottles, folded towels and laundry baskets'],
        'shop'      => ['a bright modern retail store', 'neatly displayed products, boxes and goods on the shelves like a real shop'],
        'balcony'   => ['a tidy enclosed balcony', 'household items, cleaning supplies, storage boxes and a plant'],
    ];
    return $m[$g] ?? ['a modern bright home interior', 'books, small plants, vases and decorative storage boxes'];
}

function sr_prompt(array $mod, string $istek, string $v = ''): string {
    [$room, $acc] = sr_scene((string)($mod['g'] ?? ''));
    if ($v === 'studio') $p = 'Turn this 3D render of a furniture product into a high-end photorealistic studio product photograph for a furniture shop catalogue. '
       . 'Product: ' . mb_substr((string)($mod['n'] ?? ''), 0, 80) . ' (' . mb_substr((string)($mod['d'] ?? ''), 0, 120) . '). '
       . 'Keep the furniture EXACTLY as in the image: the same shape, proportions, viewing angle, number and position of doors, drawers, shelves, partitions, rods and handles, the same colours and wood decor. Do not add, remove, resize or move any part of the furniture. '
       . 'Show ONLY the furniture itself, standing alone on a plain seamless studio background of a soft warm light grey-beige colour (#efebe4), the floor and the wall the same colour with no visible horizon line. '
       . 'No room, no walls with details, no windows, no plants, no decor, no rugs, no people, no objects on or inside the furniture, no text. '
       . 'Remove any measurement lines, labels, outlines or human silhouette. '
       . 'Soft even studio lighting, a subtle natural contact shadow under the furniture, true-to-life materials, real wood grain and matte or gloss surfaces, crisp edges, sharp focus. '
       . 'Square composition with the whole furniture fully visible and centred, the same framing as the input image.';
    else $p = 'Turn this 3D render of a furniture product into a high-end photorealistic interior photograph for a furniture shop catalogue. '
       . 'Product: ' . mb_substr((string)($mod['n'] ?? ''), 0, 80) . ' (' . mb_substr((string)($mod['d'] ?? ''), 0, 120) . '). '
       . 'Keep the furniture EXACTLY as in the image: the same shape, proportions, number and position of doors, drawers, shelves, partitions, rods and handles, the same colours and wood decor. Do not add, remove, resize or move any part of the furniture. '
       . 'Place it naturally in ' . $room . ' with matching walls, floor and skirting, like a real lived-in home. '
       . 'Style the open shelves and visible compartments with ' . $acc . ', neatly arranged, in realistic scale, not overfilled. '
       . 'Remove any measurement lines, labels or human silhouette. '
       . 'Soft natural daylight from a window, realistic soft shadows, true-to-life materials and textures, interior design magazine quality, sharp focus. '
       . 'Square composition with the whole furniture fully visible and centred.';
    $istek = trim($istek);
    return $p . ($istek !== '' ? ' Additional wish: ' . mb_substr($istek, 0, 400) : '');
}

/** Saytdan variantın 3D şəklini götürür (açıq: __open, rəng: __<rəng>), PNG base64 qaytarır. */
function sr_source(string $k, string $v): array {
    $n = $v === 'aciq' ? $k . '__open' : (($v === 'bagli' || $v === 'studio') ? $k : $k . '__' . substr($v, 2));
    $ch = curl_init(sr_site() . '/assets/thumbs/' . rawurlencode($n) . '.webp');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 6]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($r === false || $code !== 200 || strlen((string)$r) < 1000) return [null, ($v === 'bagli' || $v === 'studio') ? 'Saytda bu şablonun 3D şəkli tapılmadı.' : 'Saytda bu variantın 3D şəkli yoxdur (' . sr_vlabel($v) . ').'];
    $im = @imagecreatefromstring((string)$r);
    if (!$im) return [null, 'Serverdə webp şəkil oxunmadı (PHP GD webp dəstəyi yoxdur).'];
    ob_start(); imagepng($im); $png = (string)ob_get_clean(); imagedestroy($im);
    return [base64_encode($png), ''];
}

/** Bir şablonu render edir və «hazır» (təsdiq gözləyir) kimi saxlayır. */
/** $src: brauzerdə çəkilmiş yüksək ölçülü 3D şəkil (data URL, HD rejimlər); boşdursa saytın 640 px kataloq şəkli. $size: AI çıxışının ölçüsü. */
function sr_render(mysqli $c, string $k, $variant, string $istek, string $quality, string $model, string $who, string $src = '', string $size = '1024x1024'): array {
    $qapi = sr_variant($variant);
    if (!sr_ensure($c)) return ['ok' => false, 'msg' => 'Cədvəl yaradılmadı.'];
    $mod = null; foreach (sr_catalog() as $m) if (($m['k'] ?? '') === $k) { $mod = $m; break; }
    if (!$mod) foreach (sr_catalog(true) as $m) if (($m['k'] ?? '') === $k) { $mod = $m; break; }   // yeni şablon: kataloq yenilənir
    if (!$mod) return ['ok' => false, 'msg' => 'Şablon saytın kataloqunda tapılmadı.'];
    if ($src !== '') { $b64 = preg_replace('/^data:image\/(jpeg|png);base64,/', '', $src) ?? ''; if (strlen($b64) < 2000) return ['ok' => false, 'msg' => 'Yüksək ölçülü 3D şəkil gəlmədi.']; }
    else { [$b64, $err] = sr_source($k, $qapi); if ($b64 === null) return ['ok' => false, 'msg' => $err]; }
    $size = in_array($size, ['1024x1024', '1536x1536', '2048x2048'], true) ? $size : '1024x1024';
    $r = ar_image('openai', $b64, sr_prompt($mod, $istek, $qapi), $model, 0.7, $size, $quality);
    if (empty($r['ok'])) return ['ok' => false, 'msg' => (string)($r['msg'] ?? 'Render alınmadı.')];
    $raw = base64_decode((string)$r['image'], true);
    $im = $raw !== false ? @imagecreatefromstring($raw) : false;
    if (!$im) return ['ok' => false, 'msg' => 'OpenAI-dən gələn şəkil oxunmadı.'];
    if (!is_dir(SR_DIR)) @mkdir(SR_DIR, 0755, true);
    $fn = preg_replace('/[^A-Za-z0-9_-]/', '', $k) . '-' . date('ymdHis') . '-' . bin2hex(random_bytes(3)) . '.webp';
    $ok = function_exists('imagewebp') ? imagewebp($im, SR_DIR . '/' . $fn, 92) : false;
    if (!$ok) { $fn = substr($fn, 0, -5) . '.jpg'; $ok = imagejpeg($im, SR_DIR . '/' . $fn, 92); }
    imagedestroy($im);
    if (!$ok) return ['ok' => false, 'msg' => 'Şəkil serverdə yadda saxlanmadı (uploads/sayt yazıla bilmir).'];
    $e = fn($s) => $c->real_escape_string((string)$s);
    $c->query("INSERT INTO sayt_render (k, n, fayl, st, qapi, istek, model, kim) VALUES ('" . $e($k) . "', '" . $e(mb_substr((string)$mod['n'], 0, 160)) . "', '" . $e($fn) . "', 'hazir', '" . $e($qapi) . "', '" . $e(mb_substr($istek, 0, 400)) . "', '" . $e(mb_substr($model !== '' ? $model : ar_cfg('OPENAI_IMAGE_MODEL', 'default'), 0, 64)) . "', '" . $e(mb_substr($who, 0, 64)) . "')");
    return ['ok' => true, 'id' => (int)$c->insert_id];
}

/** Statusu dəyiş: aktiv (saytda göstər) / redd / sil. Şablonun hər qapı vəziyyəti üçün bir aktiv şəkli olur. */
function sr_set(mysqli $c, int $id, string $do): bool {
    if (!sr_ensure($c)) return false;
    $row = d_one($c, 'SELECT id, k, fayl, qapi FROM sayt_render WHERE id=' . $id);
    if (!$row) return false;
    if ($do === 'aktiv') { // hər şablonda qapılar bağlı və açıq üçün ayrıca bir aktiv şəkil
        $c->query("UPDATE sayt_render SET st='kohne' WHERE st='aktiv' AND k='" . $c->real_escape_string($row['k']) . "' AND qapi='" . $c->real_escape_string($row['qapi']) . "'");
        return (bool)$c->query("UPDATE sayt_render SET st='aktiv' WHERE id=$id");
    }
    if ($do === 'redd' || $do === 'gotur') return (bool)$c->query("UPDATE sayt_render SET st='" . ($do === 'redd' ? 'redd' : 'kohne') . "' WHERE id=$id");
    if ($do === 'sil') {
        $f = SR_DIR . '/' . basename((string)$row['fayl']); if ($row['fayl'] !== '' && is_file($f)) @unlink($f);
        return (bool)$c->query("DELETE FROM sayt_render WHERE id=$id");
    }
    return false;
}

/** Sayt üçün: aktiv renderlər [k => ['bagli' => yol, 'aciq' => yol, 'studio' => yol, 'c' => [rəng => yol]]] */
function sr_active(mysqli $c): array {
    if (!sr_ensure($c)) return [];
    $out = [];
    foreach (d_rows($c, "SELECT id, k, qapi FROM sayt_render WHERE st='aktiv' ORDER BY id") as $r) {
        $v = (string)$r['qapi']; $u = 'sayt_sekil.php?id=' . (int)$r['id'];
        if (strncmp($v, 'c:', 2) === 0) $out[(string)$r['k']]['c'][substr($v, 2)] = $u;
        else $out[(string)$r['k']][in_array($v, ['bagli', 'studio'], true) ? $v : 'aciq'] = $u;
    }
    // kartdakı kiçik şəkillərin sırası (o) və gizlədilənlər (h): açarlar — b (əsas), open (qapılar açıq), rəng id-si
    require_once __DIR__ . '/sayt_ayar_lib.php';
    foreach ((array)sa_get($c, 'sekil', []) as $k => $x) if (is_array($x) && (!empty($x['o']) || !empty($x['h']))) {
        $out[(string)$k]['o'] = array_values(array_map('strval', (array)($x['o'] ?? []))); $out[(string)$k]['h'] = array_values(array_map('strval', (array)($x['h'] ?? [])));
    }
    return $out;
}
