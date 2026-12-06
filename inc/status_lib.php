<?php
/**
 * inc/status_lib.php - sifariş statuslarının vahid qaydası.
 *
 * Qayda: sifarişin statusu HƏMİŞƏ "indi nə tələb olunur" deməkdir.
 *   yeni sifariş      -> Hesabat tələb olunur
 *   hesabat verildi   -> Kəsim tələb olunur   ("hesabat verildi" statusu istifadə olunmur)
 *   kəsim bitdi       -> (laminant) Kənar band tələb olunur / (MDF) Ön yığım tələb olunur
 *   ...
 *   son yığım bitdi   -> Çatdırılmaya hazır
 * Slug-lar köhnə sistemlə eynidir (orders.php filtrləri işləməyə davam edir); çatışmayanlar avtomatik yaradılır.
 */
require_once __DIR__ . '/dash_lib.php';
require_once __DIR__ . '/muqavile_lib.php';
require_once __DIR__ . '/station_lib.php';
require_once __DIR__ . '/kenar_lib.php';

/** slug => [başlıq, scope, nov(iş əmri addımı)] sıra ilə */
function ss_chain(): array {
    return [
        'muqavile' => [
            'muqavile_imza' => ['Müqavilə imzası gözlənilir', 'muqavile', ''],
        ],
        'laminant' => [
            'laminant_hesabat_teleb'      => ['Laminant hesabat tələb olunur', 'laminant', 'laminant_hesabat'],
            'laminant_kesim'              => ['Laminant kəsim tələb olunur', 'laminant', 'laminant_kesim'],
            'laminant_pvs'                => ['Laminant kənar band (PVS) tələb olunur', 'laminant', 'laminant_pvs'],
            'laminant_yigim'              => ['Laminant yığım tələb olunur', 'laminant', 'laminant_yigim'],
            'laminant_catdirilmaya_hazir' => ['Laminant çatdırılma tələb olunur', 'laminant', ''],
        ],
        'mdf' => [
            'mdf_hesabat_teleb'      => ['MDF hesabat tələb olunur', 'mdf', 'mdf_hesabat'],
            'mdf_kesim'              => ['MDF kəsim tələb olunur', 'mdf', 'mdf_kesim'],
            'mdf_on_yigim'           => ['MDF ön yığım (karkas) tələb olunur', 'mdf', 'mdf_on_yigim'],
            'mdf_on_cila'            => ['MDF ön cila tələb olunur', 'mdf', 'mdf_on_cila'],
            'mdf_astar_boya'         => ['MDF astar (ön boya) tələb olunur', 'mdf', 'mdf_astar_boya'],
            'mdf_son_cila'           => ['MDF son cila tələb olunur', 'mdf', 'mdf_son_cila'],
            'mdf_son_boya'           => ['MDF son boya tələb olunur', 'mdf', 'mdf_son_boya'],
            'mdf_son_yigim'          => ['MDF son yığım tələb olunur', 'mdf', 'mdf_son_yigim'],
            'mdf_catdirilmaya_hazir' => ['MDF çatdırılma tələb olunur', 'mdf', ''],
        ],
        'kenar' => [
            'cnc_hesabat_teleb'       => ['CNC hesabat tələb olunur', 'kenar', 'cnc_hesabat'],
            'suse_hesabat_teleb'      => ['Şüşə hesabat tələb olunur', 'kenar', 'suse_hesabat'],
            'membran_hesabat_teleb'   => ['Membran hesabat tələb olunur', 'kenar', 'membran_hesabat'],
            'shpon_hesabat_teleb'     => ['Şpon hesabat tələb olunur', 'kenar', 'shpon_hesabat'],
            'son_yigim_teleb'         => ['Son yığım tələb olunur', 'kenar', 'son_yigim'],
            'kenar_gozlenilir'        => ['Kənar iş gözlənilir', 'kenar', ''],
            'kenar_catdirilma_teleb'  => ['Çatdırılma tələb olunur', 'kenar', ''],
        ],
        'metal' => [
            'metal_hesabat_teleb'     => ['Metal hesabat tələb olunur', 'metal', 'metal_hesabat'],
            'metal_kesim'             => ['Metal kəsim tələb olunur', 'metal', 'metal_kesim'],
            'metal_on_cila'           => ['Metal ön cila tələb olunur', 'metal', 'metal_on_cila'],
            'metal_qaynaq'            => ['Metal qaynaq tələb olunur', 'metal', 'metal_qaynaq'],
            'metal_son_cila'          => ['Metal son cila tələb olunur', 'metal', 'metal_son_cila'],
            'metal_boya'              => ['Metal boya tələb olunur', 'metal', 'metal_boya'],
            'metal_son_yigim'         => ['Metal son yığım tələb olunur', 'metal', 'metal_son_yigim'],
            'metal_catdirilma_teleb'  => ['Metal çatdırılma tələb olunur', 'metal', ''],
        ],
    ];
}

/** Köhnə bazada eyni mənalı alternativ slug-lar */
function ss_aliases(string $slug): array {
    return ['laminant_pvs' => ['pvs', 'laminant_pvs_teleb_olunur', 'laminant_pvs_gozlenilir']][$slug] ?? [];
}

function ss_def(string $slug): ?array {
    foreach (ss_chain() as $grp) if (isset($grp[$slug])) return $grp[$slug];
    return null;
}

/** Statusu slug ilə tap; yoxdursa (və qaydada varsa) yarat. Qaytarır ['id'=>, 'slug'=>] və ya []. */
function ss_get(mysqli $c, string $slug, bool $create = true): array {
    if (!d_table($c, 'order_statuses') || !d_col($c, 'order_statuses', 'slug')) return [];
    $e = $c->real_escape_string($slug);
    $in = "'" . implode("','", array_map([$c, 'real_escape_string'], array_merge([$slug], ss_aliases($slug)))) . "'";
    $r = d_one($c, "SELECT id, slug FROM order_statuses WHERE slug IN ($in) ORDER BY FIELD(slug,$in) LIMIT 1");
    if ($r) return ['id' => (int)$r['id'], 'slug' => (string)$r['slug']];
    $def = ss_def($slug);
    if (!$create || !$def) return [];
    $cols = ['slug']; $vals = ["'$e'"];
    foreach (['title', 'ad', 'name'] as $tc) if (d_col($c, 'order_statuses', $tc)) { $cols[] = $tc; $vals[] = "'" . $c->real_escape_string($def[0]) . "'"; break; }
    if (d_col($c, 'order_statuses', 'scope')) { $cols[] = 'scope'; $vals[] = "'" . $c->real_escape_string($def[1]) . "'"; }
    if (d_col($c, 'order_statuses', 'active')) { $cols[] = 'active'; $vals[] = '1'; }
    if (d_col($c, 'order_statuses', 'bg')) { $cols[] = 'bg'; $vals[] = "'#6c757d'"; }
    if (!$c->query('INSERT INTO order_statuses (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ')') || $c->insert_id <= 0) return [];
    return ['id' => (int)$c->insert_id, 'slug' => $slug];
}

/** Sifarişin statusunu yaz (status_slug, status_id, status_updated_at). */
function ss_set(mysqli $c, int $oid, string $slug): bool {
    if ($oid <= 0 || $slug === '' || !d_col($c, 'sifarisler', 'status_slug')) return false;
    $row = ss_get($c, $slug, true);
    $set = "status_slug='" . $c->real_escape_string($slug) . "'";
    if ($row && d_col($c, 'sifarisler', 'status_id')) $set .= ', status_id=' . (int)$row['id'];
    if (d_col($c, 'sifarisler', 'status_updated_at')) $set .= ', status_updated_at=NOW()';
    return (bool)$c->query("UPDATE sifarisler SET $set WHERE id=$oid");
}

/** Yeni sifariş: ilk status "<scope> hesabat tələb olunur". */
function ss_init_order(mysqli $c, int $oid, array $scopes): void {
    foreach ($scopes as $s) {
        $b = function_exists('wf_base_scope') ? wf_base_scope((string)$s) : (string)$s;
        if (in_array($b, ['laminant', 'mdf', 'metal', 'cnc', 'suse', 'membran', 'shpon'], true)) { ss_set($c, $oid, $b . '_hesabat_teleb'); return; }
    }
}

/**
 * Standart adları tətbiq et: mövcud statusların başlığı "… tələb olunur" formasına salınır, çatışanlar yaradılır.
 * Qaytarır: [yenilənən say, yaradılan say]
 */
function ss_normalize(mysqli $c): array {
    if (!d_table($c, 'order_statuses')) return [0, 0];
    $tc = d_pick($c, 'order_statuses', ['title', 'ad', 'name']);
    $upd = 0; $new = 0;
    foreach (ss_chain() as $grp) foreach ($grp as $slug => $def) {
        $had = ss_get($c, $slug, false);
        if (!$had) { if (ss_get($c, $slug, true)) $new++; continue; }
        if ($tc !== '') { $c->query("UPDATE order_statuses SET `$tc`='" . $c->real_escape_string($def[0]) . "'" . (d_col($c, 'order_statuses', 'active') ? ', active=1' : '') . ' WHERE id=' . (int)$had['id'] . " AND `$tc`<>'" . $c->real_escape_string($def[0]) . "'"); $upd += max(0, $c->affected_rows); }
    }
    return [$upd, $new];
}

/** İş əmri addımı (nov) -> "bu addım tələb olunur" statusu */
function ss_slug_for_nov(string $nov): string {
    if (($kt = kn_type_of($nov)) !== '') return $kt . '_hesabat_teleb';
    if ($nov === 'son_yigim') return 'son_yigim_teleb';
    if (str_ends_with($nov, '_hesabat')) { $t = substr($nov, 0, -8); return in_array($t, ['laminant', 'mdf', 'metal'], true) ? $t . '_hesabat_teleb' : ''; }
    if (in_array($nov, ['metal_kesim', 'metal_on_cila', 'metal_qaynaq', 'metal_son_cila', 'metal_son_yigim'], true)) return $nov;
    if ($nov === 'metal_boya' || $nov === 'metal_toz_boya') return 'metal_boya';
    if ($nov === 'laminant_kesim' || $nov === 'mdf_kesim') return $nov;
    if ($nov === 'laminant_pvs') return 'laminant_pvs';
    if ($nov === 'laminant_yigim') return 'laminant_yigim';
    if ($nov === 'mdf_yigim' || $nov === 'mdf_on_yigim') return 'mdf_on_yigim';
    if ($nov === 'mdf_son_yigim') return 'mdf_son_yigim';
    if (function_exists('st_paint_stage') && ($p = st_paint_stage($nov)) && $p['mat'] === 'mdf')
        return ['mdf_on_cila' => 'mdf_on_cila', 'mdf_astar' => 'mdf_astar_boya', 'mdf_son_cila' => 'mdf_son_cila', 'mdf_son_boya' => 'mdf_son_boya'][$p['key']] ?? '';
    return '';
}

/**
 * Hər sifarişin iş əmrlərinə görə olmalı statusu hesabla. Qaytarır: [oid => [kod, köhnə slug, yeni slug]] (yalnız fərqlənənlər).
 * Yalnız çatdırılmamış və iş əmri olan sifarişlər.
 */
function ss_expected(mysqli $c, int $only = 0): array {
    if (!d_table($c, 'sifaris_tapshiriq') || !d_col($c, 'sifarisler', 'status_slug')) return [];
    $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
    $rows = d_rows($c, "SELECT t.sifaris_id, t.nov, t.status, t.sira, t.son, t.id, s.status_slug, " . (d_col($c, 'sifarisler', 'sifaris_id') ? 's.sifaris_id' : 's.id') . " AS kod
        FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE 1=1$del" . ($only > 0 ? " AND t.sifaris_id=$only" : '') . " ORDER BY t.sifaris_id, t.son, t.sira, t.id");
    $by = [];
    foreach ($rows as $r) $by[(int)$r['sifaris_id']][] = $r;
    $out = [];
    foreach ($by as $oid => $ts) {
        $cur = (string)$ts[0]['status_slug'];
        if (preg_match('/catdirildi|kuryer_qebul/', $cur)) continue; // çatdırılma gedişatı: toxunma
        if (function_exists('mq_blocked') && mq_blocked($c, (int)$oid)) { if ($cur !== 'muqavile_imza') $out[$oid] = [(string)$ts[0]['kod'], $cur, 'muqavile_imza']; continue; }
        $want = ''; $actives = [];
        foreach ($ts as $t) {
            if ((int)$t['son'] === 1 || $t['status'] === 'bitdi') continue;
            if (in_array($t['status'], ['aktiv', 'icrada'], true)) { $sl = ss_slug_for_nov((string)$t['nov']); if ($sl !== '') { $actives[] = $sl; if ($want === '') $want = $sl; } }
        }
        /* eyni anda bir neçə şey tələb olunursa, cari status onlardan biridirsə toxunma */
        foreach ($actives as $sl) if ($sl === $cur || in_array($cur, ss_aliases($sl), true)) { $want = $cur; break; }
        if ($want === '') {
            $open = array_filter($ts, fn($t) => (int)$t['son'] !== 1 && $t['status'] !== 'bitdi');
            $fin = array_filter($ts, fn($t) => (int)$t['son'] === 1);
            $kenarWait = d_table($c, 'kenar_is') && d_one($c, 'SELECT id FROM kenar_is WHERE sifaris_id=' . (int)$oid . " AND status NOT IN ('qebul','legv') LIMIT 1");
            if (!$open && $fin && !$kenarWait && !array_filter($fin, fn($t) => $t['status'] === 'bitdi')) {
                // bütün istehsal addımları bitib, çatdırılma gözləyir
                $isMdf = (bool)array_filter($ts, fn($t) => str_starts_with((string)$t['nov'], 'mdf_'));
                $isLam = (bool)array_filter($ts, fn($t) => str_starts_with((string)$t['nov'], 'laminant_'));
                $isMet = (bool)array_filter($ts, fn($t) => str_starts_with((string)$t['nov'], 'metal_'));
                $want = $isMet ? 'metal_catdirilma_teleb' : ($isMdf && !$isLam ? 'mdf_catdirilmaya_hazir' : ($isLam && !$isMdf ? 'laminant_catdirilmaya_hazir' : (array_filter($ts, fn($t) => kn_type_of((string)$t['nov']) !== '') ? 'kenar_catdirilma_teleb' : '')));
            }
        }
        if ($want === '' && d_table($c, 'kenar_is') && d_one($c, 'SELECT id FROM kenar_is WHERE sifaris_id=' . (int)$oid . " AND status NOT IN ('qebul','legv') LIMIT 1")) $want = 'kenar_gozlenilir';
        if ($want !== '' && $want !== $cur && !in_array($cur, ss_aliases($want), true)) $out[$oid] = [(string)$ts[0]['kod'], $cur, $want];
    }
    return $out;
}

/** Standart adları bir dəfə avtomatik tətbiq et (sonra statuslar.php-dən əl ilə təkrarlamaq olar). */
function ss_auto_once(mysqli $c): void {
    if (!function_exists('st_ensure') || !st_ensure($c)) return;
    if (d_one($c, "SELECT v FROM stansiya_ayar WHERE k='status_norm_v2'")) return;
    ss_normalize($c);
    $c->query("INSERT INTO stansiya_ayar (k, v) VALUES ('status_norm_v2', '1') ON DUPLICATE KEY UPDATE v='1'");
}

/** Bir sifarişin statusunu iş əmrlərinə görə düzəlt (metal zənciri üçün hər mərhələ bitəndə çağırılır). */
function ss_sync_order(mysqli $c, int $oid): void {
    $x = ss_expected($c, $oid);
    if (isset($x[$oid])) ss_set($c, $oid, $x[$oid][2]);
}


/**
 * Sifarişdə İNDİ eyni anda tələb olunan bütün addımlar (hər kateqoriya zənciri paralel gedir).
 * Qaytarır: [oid => [[slug, başlıq], ...]]. Məs. Metal kəsim + Laminant kəsim + CNC hesabat.
 */
function ss_open_steps(mysqli $c, array $oids): array {
    $oids = array_values(array_unique(array_filter(array_map('intval', $oids))));
    if (!$oids || !d_table($c, 'sifaris_tapshiriq')) return [];
    $in = implode(',', $oids); $out = [];
    $finalAct = [];
    foreach (d_rows($c, "SELECT sifaris_id, nov, ad, status, son FROM sifaris_tapshiriq WHERE sifaris_id IN ($in) AND status IN ('aktiv','icrada') ORDER BY son, sira, id") as $t) {
        $oid = (int)$t['sifaris_id'];
        if ((int)$t['son'] === 1) { $finalAct[$oid] = true; continue; }
        $sl = ss_slug_for_nov((string)$t['nov']);
        if ($sl === '' && kn_event_of((string)$t['nov']) === 'fabrik') { $out[$oid]['ev_' . $t['nov']] = ['ev_' . $t['nov'], (string)$t['ad']]; continue; }
        if ($sl === '') continue;
        $d = ss_def($sl); $ttl = $d ? $d[0] : $sl;
        if (($kt = kn_type_of((string)$t['nov'])) !== '') $ttl = kn_label($c, 'hesabat', kn_type_names()[$kt] ?? 'Kənar', $kt);
        elseif ($sl === 'son_yigim_teleb') $ttl = kn_label($c, 'yigim');
        $out[$oid][$sl] = [$sl, $ttl];
    }
    /* kənar sifarişlər: hesabat verilib, təchizatçıdan gözlənilir */
    $hasEv = [];
    foreach (d_rows($c, "SELECT DISTINCT sifaris_id, nov FROM sifaris_tapshiriq WHERE sifaris_id IN ($in)") as $t) if (kn_event_of((string)$t['nov']) !== '') $hasEv[(int)$t['sifaris_id']] = true;
    if (d_table($c, 'kenar_is')) {
        $lbl = kn_type_names();
        foreach (d_rows($c, "SELECT sifaris_id, tip, status FROM kenar_is WHERE sifaris_id IN ($in) AND status NOT IN ('qebul','legv') ORDER BY id") as $k) {
            $n = $lbl[$k['tip']] ?? 'Kənar'; $oid = (int)$k['sifaris_id'];
            $t = kn_label($c, (string)$k['status'], $n, (string)$k['tip']);
            $out[$oid]['kn_' . $k['tip']] = ['kn_' . $k['tip'], $t];
        }
    }
    /* son yığım / yığım / fabrikdədir mərhələsi açılıbsa, kənar işin köhnə mərhələ yazıları göstərilmir */
    foreach ($out as $oid => $items) {
        if (isset($items['son_yigim_teleb']) || isset($items['laminant_yigim']) || isset($items['mdf_son_yigim']) || array_filter(array_keys($items), fn($k) => str_starts_with((string)$k, 'ev_')))
            foreach (array_keys($items) as $key) if (str_starts_with((string)$key, 'kn_')) unset($out[$oid][$key]);
    }
    /* çatdırılma yalnız kənar iş fabrikə gəlibsə və başqa açıq addım yoxdursa göstərilir */
    foreach ($finalAct as $oid => $_) {
        $wait = !empty($out[$oid]) || (d_table($c, 'kenar_is') && d_one($c, "SELECT id FROM kenar_is WHERE sifaris_id=$oid AND status NOT IN ('qebul','legv') LIMIT 1"));
        if (!$wait) $out[$oid]['catdirilma'] = ['catdirilma', 'Çatdırılma tələb olunur'];
    }
    return array_map('array_values', $out);
}

/** Pill-lər göstərilsin? (2+ addım və ya kənar iş mərhələsi) */
function ss_use_pills(array $steps): bool {
    if (count($steps) >= 2) return true;
    return $steps && (str_starts_with((string)$steps[0][0], 'kn_') || str_starts_with((string)$steps[0][0], 'ev_'));
}

/** Bir sifarişin açıq addımlarını pill kimi göstər (yalnız 2 və daha çox olanda əlavə pill-lər). */
function ss_open_pills(array $steps, string $primarySlug = ''): string {
    if (!ss_use_pills($steps)) return '';
    $h = '';
    foreach ($steps as $st) $h .= '<span class="pill" style="background:#fff4e0;color:#8a4b00;border:1px solid #f2d27a;font-weight:600;white-space:normal">' . htmlspecialchars((string)$st[1], ENT_QUOTES, 'UTF-8') . '</span> ';
    return '<div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:4px" title="Eyni anda tələb olunur">' . $h . '</div>';
}
