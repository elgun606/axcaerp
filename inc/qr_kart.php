<?php
declare(strict_types=1);
/** inc/qr_kart.php - oxudulan kodun kartı (HTML) və kartdakı düymələrin icrası. Səhifə: qr.php */
require_once __DIR__ . '/qr_lib.php';
require_once __DIR__ . '/isemri_lib.php';
require_once __DIR__ . '/usta_lib.php';
require_once __DIR__ . '/anbar_qr_lib.php';
require_once __DIR__ . '/detal_lib.php';

function qk_b(string $do, string $ad, array $v = [], string $cls = '', string $sual = ''): string { return '<button type="button" class="btn ' . $cls . '" data-do="' . $do . '" data-v="' . axca_h((string)json_encode($v ?: new stdClass, JSON_UNESCAPED_UNICODE)) . '"' . ($sual !== '' ? ' data-q="' . axca_h($sual) . '"' : '') . '>' . $ad . '</button>'; }
function qk_a(string $h, string $ad, string $cls = 'ghost'): string { return '<a class="btn ' . $cls . '" href="' . axca_h($h) . '">' . $ad . '</a>'; }
function qk_bas(string $kod, string $ust, string $ad, string $alt = ''): string { return '<small class="muted">' . axca_h($ust . ' · ' . $kod) . '</small><h2>' . axca_h($ad) . '</h2>' . ($alt !== '' ? '<div class="qa">' . $alt . '</div>' : ''); }
function qk_hal(string $t, string $c): string { return '<span class="qh ' . $c . '">' . axca_h($t) . '</span>'; }
function qk_tar(mysqli $c, string $w): string { $h = ''; foreach (qz_tarixce($c, $w) as $r) $h .= '<div class="qt"><span>' . axca_h((string)$r['metn']) . '</span><small>' . axca_h(qz_dt((string)$r['vaxt']) . ' · ' . iz_ad($c, (int)$r['user_id'])) . '</small></div>'; return $h === '' ? '' : '<details><summary>Tarixçə</summary>' . $h . '</details>'; }
function qk_isci(mysqli $c, string $name, string $bos): string { $h = '<select class="inp" name="' . $name . '"><option value="0">' . $bos . '</option>'; foreach (us_users($c) as $i => $n) $h .= '<option value="' . $i . '">' . axca_h($n) . '</option>'; return $h . '</select>'; }
function qk_gedis(array $g, string $ad): string { [$a, $b] = $g; if (!$b) return ''; $p = (int)round($a * 100 / $b); return '<div class="qg"><span>' . $ad . '</span><i><b style="width:' . $p . '%"></b></i><span>' . $a . '/' . $b . '</span></div>'; }

/** Kodun kartı. Boş sətir — tapılmadı. */
function qk_kart(mysqli $c, array $U, string $kod): string {
    qz_ensure($c); $id = qz_id($kod); $u = $U['uid']; $rx = $U['staff'] || $U['anbar']; $f = $kod[0] === 'A' ? 'qk_alet' : ($kod[0] === 'B' ? '' : 'qk_' . strtolower($kod[0])); $h = function_exists($f) ? $f($c, $U, $id, $kod, $rx, $u) : ''; return $h === '' ? '' : '<section class="card qc" data-kod="' . $kod . '">' . $h . '</section>';
}
function qk_p(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    $p = qz_part($c, $kod); if (!$p) return ''; if (!qz_order_ok($c, $U, $p['oid'])) return qk_bas($kod, 'Detal', $p['ad']) . '<p>Bu sifariş sizə aid deyil.</p>'; $o = qz_order($c, $p['oid']); if (!$o) return ''; $m = $p['m']; $nx = qz_novbeti($c, $p);
    $h = qk_bas($kod, 'Sifariş № ' . $o['kod'], $p['ad'], '<b class="qo">' . $p['olcu'] . '</b> ' . axca_h($p['mat']) . ($p['band'] !== '' ? ' · ' . axca_h($p['band']) : ' · PVS yoxdur') . ($p['say'] > 1 ? ' · ' . $p['n'] . '-ci ədəd (' . $p['say'] . ')' : ''));
    $h .= '<div class="qs">'; foreach (qz_adimlar($c) as $a) { if ($a === 'pvs' && !$p['pvs']) continue; $ok = $p['st'][$a]; $h .= '<div class="' . ($ok ? 'ok' : ($a === $nx ? 'nx' : '')) . '"><b>' . ($ok ? '✓ ' : '') . QZ_ADIM[$a][0] . '</b><small>' . (!empty($m[$a . '_at']) ? axca_h(iz_ad($c, (int)$m[$a . '_u']) . ', ' . qz_dt($m[$a . '_at'])) : ($ok ? 'bitib' : 'gözləyir')) . '</small></div>'; } $h .= '</div>';
    if ($p['itki'] !== '') return $h . '<div class="qm r">' . QZ_ITKI[$p['itki']] . ' (' . axca_h(iz_ad($c, (int)$m['itki_u']) . ', ' . qz_dt($m['itki_at'])) . ')</div><div class="qb">' . qk_b('itki', '✓ Tapıldı və ya yenidən kəsildi: hazırdır', ['s' => ''], 'green w') . '</div>' . qk_tar($c, "kod='$kod'");
    if ($nx !== '') { $t = qz_adim_task($c, $p['oid'], $p['tip'], $nx); $h .= $t && !tk_can_act($c, $t, $u, $U['staff']) ? '<p class="muted">Növbəti iş: ' . QZ_ADIM[$nx][0] . '. Bu tapşırıq sizə aid deyil.</p>' : ($t && $t['status'] === 'gozleyir' ? '<p class="muted">«' . axca_h($t['ad']) . '» hələ açılmayıb: əvvəlki mərhələ bitməlidir.</p>' : '<div class="qb">' . qk_b('adim', '✓ ' . QZ_ADIM[$nx][1], ['a' => $nx], 'green w big') . '</div>'); }
    else $h .= '<div class="qm g">Bu detalın bütün işləri bitib.</div>';
    $son = ''; foreach (array_reverse(qz_adimlar($c)) as $a) if (!empty($m[$a . '_at'])) { $son = $a; break; }
    $h .= '<details><summary>Detal itib, zədəlidir və ya səhvdir</summary><div class="qb">'; foreach (QZ_ITKI as $k => $n) $h .= qk_b('itki', $n, ['s' => $k], 'ghost'); $h .= '</div></details>';
    return $h . '<div class="ql">' . qk_b('ac', 'Sifarişə bax', ['k' => 'S-' . $p['oid']], 'ghost') . ($son !== '' ? qk_b('geri', '↩ ' . QZ_ADIM[$son][0] . ' geri al', ['a' => $son], 'ghost', 'Səhv oxudulub? Bu qeyd silinsin?') : '') . ($U['kiosk'] ? '' : qk_a('qr_cap.php?k=' . $kod, '🏷 Etiket')) . '</div>' . qk_tar($c, "kod='$kod'");
}
function qk_s(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    $o = qz_order($c, $id); if (!$o) return ''; if (!qz_order_ok($c, $U, $id)) return qk_bas($kod, 'Sifariş', '№ ' . $o['kod']) . '<p>Bu sifariş sizə aid deyil.</p>'; tk_ensure($c); $n = fn($v) => rtrim(rtrim(number_format((float)$v, 1, '.', ''), '0'), '.');
    $sp = []; foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $k => $l) if ((float)($o[$k] ?? 0) > 0) $sp[] = $l . ' <b>' . $n($o[$k]) . '</b>'; $rg = []; foreach (QZ_SAHE as $k => $l) if (trim((string)($o[$k] ?? '')) !== '') $rg[] = $l . ': <b>' . axca_h(trim((string)$o[$k])) . '</b>';
    $h = qk_bas($kod, 'Sifariş', '№ ' . $o['kod'] . ($o['mehsul'] !== '' ? ' · ' . $o['mehsul'] : ''), ($sp ? implode(' · ', $sp) . ' sm' : '') . ($rg ? ($sp ? '<br>' : '') . implode('<br>', $rg) : '') . ($U['staff'] && trim((string)($o['musteri_adi'] ?? '')) !== '' ? '<br>Müştəri: ' . axca_h((string)$o['musteri_adi']) : ''));
    $P = qz_parts($c, $id); $lost = array_filter($P, fn($p) => $p['itki'] !== ''); if ($lost) { $h .= '<div class="qm r">Yenidən hazırlanmalı detal: ' . count($lost); foreach ($lost as $p) $h .= '<br><a href="#" data-k="' . $p['kod'] . '">' . axca_h($p['ad'] . ' ' . $p['olcu']) . '</a> (' . QZ_ITKI[$p['itki']] . ')'; $h .= '</div>'; }
    // mənim işim
    foreach (d_rows($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$id AND status IN ('aktiv','icrada') ORDER BY son, sira, id") as $t) if (!$U['kiosk'] && tk_can_act($c, $t, $u, $U['staff']) && ($s = st_task_screen((string)$t['nov']))) $h .= '<div class="qb">' . qk_a($s[0] . '?t=' . (int)$t['id'], axca_h($t['ad']) . ': ' . $s[1], $U['staff'] ? 'ghost w' : 'green w') . '</div>';
    $T = d_rows($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$id ORDER BY son, kateqoriya_id, sira, id"); $L = ['bitdi' => ['bitdi', 'ok'], 'icrada' => ['işlənir', 'nx'], 'aktiv' => ['başlaya bilər', 'nx'], 'gozleyir' => ['gözləyir', '']];
    if ($T) { $h .= '<h3>Mərhələlər</h3>'; foreach ($T as $t) { $l = $L[$t['status']] ?? ['', '']; $h .= '<div class="qt"><span>' . ($t['status'] === 'bitdi' ? '✓ ' : '') . axca_h((string)$t['ad']) . '</span>' . qk_hal($l[0], $l[1]) . '</div>'; } }
    if ($P) { $h .= '<h3>Detallar: ' . count($P) . '</h3>'; foreach (qz_adimlar($c) as $a) $h .= qk_gedis(qz_gedis($P, $a), QZ_ADIM[$a][0]);
        $h .= '<details><summary>Siyahı</summary>'; foreach ($P as $p) { $x = qz_novbeti($c, $p); $h .= '<div class="qt"><a href="#" data-k="' . $p['kod'] . '">' . axca_h($p['ad']) . ' <b>' . $p['olcu'] . '</b>' . ($p['say'] > 1 ? ' <small>' . $p['n'] . '/' . $p['say'] . '</small>' : '') . '</a>' . ($p['itki'] !== '' ? qk_hal(QZ_ITKI[$p['itki']], 'bad') : qk_hal($x === '' ? 'hazır' : QZ_ADIM[$x][0] . ' gözləyir', $x === '' ? 'ok' : '')) . '</div>'; } $h .= '</details>'; }
    $K = qz_paketler($c, $id); $h .= '<h3>Paketlər' . ($K ? ': ' . count($K) : '') . '</h3>'; foreach ($K as $k) $h .= '<div class="qt"><a href="#" data-k="K-' . $k['id'] . '">Paket ' . $k['no'] . ($k['ad'] !== '' ? ' · ' . axca_h((string)$k['ad']) : '') . '</a>' . qk_hal($k['bos_at'] ? 'boşaldılıb' : ($k['yuk_at'] ? 'yüklənib' : ($k['yer'] !== '' ? $k['yer'] : 'yüklənməyib')), $k['bos_at'] ? 'ok' : ($k['yuk_at'] ? 'nx' : '')) . '</div>';
    $h .= '<div class="qf"><label>Neçə paket olacaq<input class="inp" name="say" type="number" inputmode="numeric" min="0" max="200" value="' . (count($K) ?: '') . '"></label>' . qk_b('paketsay', 'Yaz', [], 'ghost') . ($K && !$U['kiosk'] ? qk_a('qr_cap.php?s=' . $id . '&n=paket', '🏷 Etiketlər') : '') . '</div>';
    $h .= qk_alet_sax($c, "h.sifaris_id=$id", 'Ustanovkadakı alətlər', true);
    $i = ie_order_info($c, $id); if ($i['imgs']) { $h .= '<h3>Çertyoj və şəkillər</h3><div class="qi">'; foreach ($i['imgs'] as $im) { $s = 'uploads/orders/' . rawurlencode($im); $h .= '<a href="' . $s . '" target="_blank" rel="noopener"><img src="' . $s . '" alt="Sifariş şəkli" loading="lazy"></a>'; } $h .= '</div>'; }
    if ($i['acc']) { $h .= '<h3>Aksesuar</h3>'; foreach ($i['acc'] as $a) $h .= '<div class="qt"><span>' . axca_h($a['ad'] . ($a['qeyd'] !== '' ? ' (' . $a['qeyd'] . ')' : '')) . '</span><b>' . (int)$a['miq'] . '</b></div>'; }
    foreach (['Qeyd' => $o['aciqlama'] ?? '', 'Müştəri istəyi' => $i['istek'], 'İstifadə olunacaq' => $i['istifade']] as $l => $v) if (trim((string)$v) !== '') $h .= '<h3>' . $l . '</h3><p style="white-space:pre-wrap;margin:0">' . axca_h(trim((string)$v)) . '</p>';
    if ($U['kiosk']) return $h; $l = ''; if ($U['staff']) { $l .= qk_a('sifaris_bax.php?id=' . $id, 'Sifarişi aç') . qk_a('is_vereqi.php?id=' . $id, 'İş vərəqi'); $mq = d_table($c, 'sifaris_muqavile') ? d_one($c, "SELECT token FROM sifaris_muqavile WHERE sifaris_id=$id ORDER BY id DESC LIMIT 1") : []; if ($mq) $l .= qk_a('muqavile.php?t=' . $mq['token'], 'Müqavilə') . qk_a('qr_cap.php?k=W-' . $id, '🏷 Zəmanət'); else $l .= qk_a('qr_cap.php?k=W-' . $id, '🏷 Zəmanət'); }
    return $h . '<div class="ql">' . $l . qk_a('qr_cap.php?s=' . $id . '&n=detal', '🏷 Detallar') . qk_a('qr_cap.php?k=S-' . $id, '🏷 Sifariş') . '</div>' . qk_tar($c, "sifaris_id=$id");
}
function qk_k(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    $k = d_one($c, "SELECT * FROM qr_paket WHERE id=$id"); $o = $k ? qz_order($c, (int)$k['sifaris_id']) : []; if (!$o) return ''; $oid = (int)$k['sifaris_id']; $H = qz_paket_hal($c, $oid); if (!qz_order_ok($c, $U, $oid)) return qk_bas($kod, 'Paket', 'Sifariş № ' . $o['kod']) . '<p>Bu sifariş sizə aid deyil.</p>';
    $h = qk_bas($kod, 'Sifariş № ' . $o['kod'], 'Paket ' . $k['no'] . '/' . $H['n'], axca_h($o['mehsul']) . (trim((string)($o['unvan'] ?? '')) !== '' ? '<br>📍 ' . axca_h((string)$o['unvan']) : '') . ($k['yer'] !== '' && !$k['yuk_at'] ? '<br>Yeri: <b>' . axca_h((string)$k['yer']) . '</b>' : ''));
    $h .= '<div class="qs"><div class="' . ($k['yuk_at'] ? 'ok' : 'nx') . '"><b>' . ($k['yuk_at'] ? '✓ ' : '') . 'Yükləmə</b><small>' . ($k['yuk_at'] ? axca_h(iz_ad($c, (int)$k['yuk_u']) . ', ' . qz_dt($k['yuk_at'])) : 'gözləyir') . '</small></div><div class="' . ($k['bos_at'] ? 'ok' : ($k['yuk_at'] ? 'nx' : '')) . '"><b>' . ($k['bos_at'] ? '✓ ' : '') . 'Boşaltma</b><small>' . ($k['bos_at'] ? axca_h(iz_ad($c, (int)$k['bos_u']) . ', ' . qz_dt($k['bos_at'])) : 'gözləyir') . '</small></div></div>';
    $h .= qk_gedis([$H['yuk'], $H['n']], 'Yüklənib') . qk_gedis([$H['bos'], $H['n']], 'Boşaldılıb'); $q = $k['yuk_at'] ? ($H['yuk'] < $H['n'] ? $H['yq'] : $H['bq']) : $H['yq']; if ($q) $h .= '<p class="muted">' . ($H['yuk'] < $H['n'] ? 'Yüklənməyib' : 'Boşaldılmayıb') . ': ' . implode(', ', $q) . '</p>';
    if (!$k['yuk_at'] && !$k['bos_at']) $h .= '<div class="qb">' . qk_b('paket', '🚚 Yükləndi', ['a' => 'yukle'], 'green w big') . '</div>'; elseif (!$k['bos_at']) $h .= '<div class="qb">' . qk_b('paket', '✓ Boşaldıldı', ['a' => 'bosalt'], 'green w big') . '</div>';
    $h .= '<details><summary>Paketin içi</summary><div class="qf"><label>Nə var<input class="inp" name="ad" maxlength="120" value="' . axca_h((string)$k['ad']) . '" placeholder="məs. qapılar, tutacaqlar"></label>' . qk_b('paketad', 'Yaz', [], 'ghost') . '</div></details>';
    return $h . '<div class="ql">' . qk_b('ac', 'Sifarişə bax', ['k' => 'S-' . $oid], 'ghost') . ($k['yuk_at'] || $k['bos_at'] ? qk_b('paketgeri', '↩ Geri al', [], 'ghost', 'Son qeyd silinsin?') : '') . ($U['kiosk'] ? '' : qk_a('qr_cap.php?k=' . $kod, '🏷 Etiket')) . '</div>' . qk_tar($c, "kod='$kod'");
}
function qk_a_gun(?string $v): int { return $v ? max(0, (int)floor((time() - strtotime($v)) / 86400)) : 0; }
function qk_alet(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    tl_ensure($c); $r = qz_ob($c, $id, 'A'); if (!$r) return ''; if (!$r['aktiv']) return qk_bas($kod, 'Alət', $r['ad']) . '<p>Siyahıdan çıxarılıb.</p>'; $w = (int)$r['user_id']; $q = $w ? tl_aciq($c, $id) : []; $st = (string)$r['status'];
    $h = qk_bas($kod, 'Alət', $r['ad'], axca_h((string)$r['qeyd'])); if ($st !== '') $h .= '<div class="qm r">' . (TL_HAL[$st] ?? '') . '</div>';
    if ($w && $q) $h .= '<div class="qm ' . (tl_gec($c, $q) ? 'r' : 'y') . '">Kimdədir: <b>' . axca_h(iz_ad($c, $w)) . '</b><br>' . axca_h(tl_yer($c, $q)) . '<br><small>Çıxıb: ' . qz_dt($q['ver_at']) . ', ' . tl_muddet((string)$q['ver_at']) . ' olub' . (tl_gec($c, $q) ? '. Gecikib' : '') . '</small></div>'; elseif ($st !== 'itib') $h .= '<div class="qm g">Fabrikdədir</div>';
    if ($w && ($rx || ($w === $u && qz_ayar($c, 'qz_alet') === 'ozu'))) $h .= '<div class="qb">' . qk_b('alet', '✓ Fabrikə qaytarıldı', ['a' => 'al'], 'green w big') . '</div>'; elseif ($w && $w === $u) $h .= '<p class="muted">Qaytaranda etiketi anbarçıya göstərin.</p>'; elseif (!$w && $st === 'itib' && $rx) $h .= '<div class="qb">' . qk_b('alethal', '✓ Tapıldı, fabrikdədir', ['s' => ''], 'green w') . '</div>';
    if ($st === 'temir') { if ($rx) $h .= '<div class="qb">' . qk_b('alethal', '✓ Düzəldi', ['s' => ''], 'green w') . '</div>'; }
    else { $f = '<div class="qf"><label>Hara gedir' . tl_yer_sec($c, $U, 'yer') . '</label></div>' . ($u ? '<div class="qb">' . qk_b('alet', $w === $u ? 'Yerini dəyiş' : ($w ? 'Mən götürürəm' : '✓ Mən aparıram'), ['a' => 'ver', 'kime' => $u], ($w ? 'ghost' : 'green big') . ' w', $w && $w !== $u ? 'Alət sizin üzərinizə keçsin?' : '') . '</div>' : '')
            . ($rx ? '<div class="qf"><label>Başqa işçiyə ver' . qk_isci($c, 'kime', 'Seçin') . '</label>' . qk_b('alet', 'Ver', ['a' => 'ver'], 'ghost') . '</div>' : ''); $h .= $w ? '<details><summary>Başqasına və ya başqa yerə keçir</summary>' . $f . '</details>' : $f; }
    if ($st === '' && ($rx || $w === $u)) $h .= '<details><summary>Zədəlidir və ya itib</summary><div class="qf"><label>Nə olub<input class="inp" name="qeyd" maxlength="150" placeholder="məs. batareyası tutmur"></label></div><div class="qb">' . qk_b('alethal', 'Zədəlidir, təmirə', ['s' => 'temir'], 'ghost') . qk_b('alethal', 'İtib', ['s' => 'itib'], 'danger', 'Alət «itib» yazılsın?') . '</div></details>';
    $L = tl_rows($c, "h.alet_id=$id", 8); if ($L) { $h .= '<h3>Hərəkəti</h3>'; foreach ($L as $x) $h .= tl_setir($c, $x); if ($rx && !$U['kiosk']) $h .= '<div class="ql">' . qk_a('aletler.php?b=h&al=' . $id, 'Bütün hərəkəti') . qk_a('qr_cap.php?k=' . $kod, '🏷 Etiket') . '</div>'; }
    return $h . qk_tar($c, "kod='$kod'");
}
/** Ustanın / sifarişin üzərindəki alətlər */
function qk_alet_sax(mysqli $c, string $w, string $bas, bool $kim): string { $L = tl_rows($c, "h.al_at IS NULL AND o.aktiv=1 AND $w", 100); if (!$L) return ''; $h = '<h3>' . $bas . ': ' . count($L) . '</h3>'; foreach ($L as $x) $h .= '<div class="qt"><a href="#" data-k="A-' . $x['alet_id'] . '">' . axca_h($x['ad']) . '</a><small>' . axca_h(($kim ? iz_ad($c, (int)$x['user_id']) : tl_yer($c, $x)) . ', ' . qz_dt($x['ver_at'])) . '</small>' . (tl_gec($c, $x) ? qk_hal('gecikib', 'bad') : '') . '</div>'; return $h; }
function qk_z(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    $r = qz_ob($c, $id, 'Z'); if (!$r || !$r['aktiv']) return ''; $n = $r['status'] === 'nasaz'; $h = qk_bas($kod, 'Dəzgah', $r['ad']) . '<div class="qm ' . ($n ? 'r' : 'g') . '">' . ($n ? 'Nasazdır: ' . axca_h((string)$r['qeyd']) . ' (' . qz_dt($r['vaxt']) . ')' : 'İşləyir') . '</div>';
    foreach (qz_dezgah_vaxt($r) as [$a, $d, $q]) $h .= '<div class="qt"><span>' . $a . ': ' . date('d.m.Y', strtotime($d)) . '</span>' . qk_hal($q > 0 ? $q . ' gün qalıb' : ($q === 0 ? 'bu gün' : -$q . ' gün gecikib'), $q > 7 ? 'ok' : ($q > 0 ? 'nx' : 'bad')) . '</div>';
    return $h . '<div class="qf"><label>Qeyd<input class="inp" name="m" maxlength="200" placeholder="nasazlıq və ya görülən iş"></label></div><div class="qb">' . ($n ? qk_b('dezgah', '✓ Düzəldi, işləyir', ['a' => 'duzeldi'], 'green w') : qk_b('dezgah', '⚠️ Nasazlıq bildir', ['a' => 'nasaz'], 'danger w')) . qk_b('dezgah', 'Servis edildi', ['a' => 'servis'], 'ghost') . qk_b('dezgah', 'Bıçaq dəyişildi', ['a' => 'bicaq'], 'ghost') . '</div>' . qk_tar($c, "kod='$kod'");
}
function qk_y(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    $r = qz_ob($c, $id, 'Y'); if (!$r || !$r['aktiv']) return ''; $L = qz_ref($c, (string)$r['ad']); $h = qk_bas($kod, 'Rəf', $r['ad'], axca_h((string)$r['qeyd'])) . '<h3>' . ($L ? 'Burada olmalıdır: ' . count($L) : 'Bu rəfə hələ mal yazılmayıb') . '</h3>';
    foreach ($L as [$k, $a, $s]) $h .= '<div class="qt">' . ($k[0] === 'K' ? '<a href="#" data-k="' . $k . '">' : ($rx ? '<a href="anbar_qr.php?k=' . axca_h($k) . '">' : '<span>')) . axca_h($a) . ($k[0] === 'K' || $rx ? '</a>' : '</span>') . '<b>' . axca_h($s) . '</b></div>';
    return $h . '<div class="qb">' . qk_b('rejim', '📥 Bu rəfə mal yığ', ['m' => 'yer', 'y' => $kod, 'ad' => $r['ad']], 'green w') . '</div><p class="muted">Düyməni basın, sonra qoyduğunuz hər malın və ya paketin etiketini oxudun.</p>' . ($U['anbar'] ? '<div class="ql">' . qk_a('anbar_qr.php', 'Sayım') . '</div>' : '');
}
function qk_l(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    $r = qz_ob($c, $id, 'L'); if (!$r || !$r['aktiv']) return ''; $o = $r['sifaris_id'] ? qz_order($c, (int)$r['sifaris_id']) : []; $h = qk_bas($kod, 'Bütöv list', $r['ad'], axca_h((string)$r['qeyd']));
    if ($r['status'] === 'anbar') return $h . '<div class="qm g">Anbardadır, istifadə olunmayıb</div><div class="qf"><label>Hansı sifariş üçün kəsilir<input class="inp" name="sif" list="alSif" placeholder="Kod və ya müştəri"></label></div><div class="qb">' . qk_b('list', '✓ Kəsimə ver', ['a' => 'ver'], 'green w') . '</div><p class="muted">Anbardakı saydan 1 list çıxılır və sifarişin sərfinə yazılır.</p>' . qk_tar($c, "kod='$kod'");
    $h .= '<div class="qm ' . ($r['status'] === 'kesim' ? 'y' : 'g') . '">' . ($r['status'] === 'kesim' ? 'Kəsimdədir' : 'İşlənib' . (!empty($r['d']['istifade']) ? ', ' . (int)$r['d']['istifade'] . '% istifadə olunub' : '')) . ($o ? ': sifariş № ' . axca_h($o['kod']) : '') . '<br><small>' . axca_h(iz_ad($c, (int)$r['user_id']) . ', ' . qz_dt($r['vaxt'])) . '</small></div>';
    if ($r['status'] === 'kesim') { $h .= '<h3>Qalıq qaldısa, ölçüsünü yazın (mm)</h3>'; for ($i = 1; $i <= 3; $i++) $h .= '<div class="q2"><input class="inp" name="uz' . $i . '" inputmode="numeric" placeholder="Uzunluq" aria-label="Qalıq ' . $i . ' uzunluq"><input class="inp" name="en' . $i . '" inputmode="numeric" placeholder="En" aria-label="Qalıq ' . $i . ' en"></div>'; $h .= '<div class="qb">' . qk_b('list', '✓ List işləndi', ['a' => 'bitdi'], 'green w') . qk_b('list', '↩ Kəsilmədi, anbara qaytar', ['a' => 'geri'], 'ghost w', 'List anbara qayıtsın?') . '</div>'; }
    elseif (!empty($r['d']['qaliq'])) $h .= '<div class="ql">' . ($rx && !$U['kiosk'] ? qk_a('anbar_etiket.php?k=' . implode(',', $r['d']['qaliq']), '🏷 Qalıq etiketi: ' . axca_h(implode(', ', $r['d']['qaliq']))) : 'Qalıq: ' . axca_h(implode(', ', $r['d']['qaliq']))) . '</div>'; return $h . qk_tar($c, "kod='$kod'");
}
function qk_u(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    if (!d_one($c, "SELECT id FROM users WHERE id=$id")) return ''; $me = $id === $u; $h = qk_bas($kod, 'İşçi', iz_ad($c, $id)); if (!$rx && !$me && !$U['kiosk']) return $h; $op = qz_isde($c, $id);
    $h .= '<div class="qm ' . ($op ? 'g' : 'y') . '">' . ($op ? 'İşdədir, giriş ' . qz_dt($op['giris_vaxti']) : 'Bu gün girişi açıq deyil') . '</div>'; if ($rx || $U['kiosk'] || qz_ayar($c, 'qz_davam') === 'ozu') $h .= '<div class="qb">' . ($op ? qk_b('davam', 'İşdən getdi', ['a' => 'out'], 'ghost w') : qk_b('davam', '✓ İşə gəldi', ['a' => 'in'], 'green w')) . '</div>'; if ($U['kiosk'] && !$me) return $h;
    if ($rx) $h .= '<div class="qb">' . qk_a('anbar_qr.php?r=usta&usta=' . $id, '📦 Aksesuar ver və ya götür', 'ghost w') . '</div>';
    $h .= qk_alet_sax($c, "h.user_id=$id", 'Üzərindəki alətlər', false);
    $n = 0; $x = ''; foreach (us_uzerinde($c, $id) as $S) foreach ($S as $L) foreach ($L as $r) { if ((float)$r['q'] <= 0) continue; $n++; $x .= '<div class="qt"><span>' . axca_h(al_name($r)) . ($r['okod'] ? ' <small>№ ' . axca_h((string)$r['okod']) . '</small>' : '') . '</span><b>' . an_fmt((float)$r['q']) . '</b></div>'; } if ($n) $h .= '<h3>Üzərindəki aksesuar</h3>' . $x; return $h . qk_tar($c, "kod='$kod'");
}
function qk_r(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    $r = qz_ob($c, $id, 'R'); if (!$r || !$r['aktiv']) return ''; $h = qk_bas($kod, 'Rəng nümunəsi', $r['ad'], axca_h((string)$r['qeyd'])); if ($U['staff']) { $h .= '<div class="qf"><label>Sifariş<input class="inp" name="sif" list="alSif" placeholder="Kod və ya müştəri"></label><label>Hara yazılsın<select class="inp" name="sahe">'; foreach (QZ_SAHE as $k => $l) if (d_col($c, 'sifarisler', $k)) $h .= '<option value="' . $k . '"' . ($k === ($r['d']['sahe'] ?? '') ? ' selected' : '') . '>' . $l . '</option>'; $h .= '</select></label></div><div class="qb">' . qk_b('reng', '✓ Sifarişə yaz', [], 'green w') . '</div>'; }
    return $h . (($r['d']['url'] ?? '') !== '' ? '<div class="ql">' . qk_a((string)$r['d']['url'], 'Səhifəsinə bax') . '</div>' : '') . qk_tar($c, "kod='$kod'");
}
function qk_n(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string { $r = qz_ob($c, $id, 'N'); if (!$r || !$r['aktiv']) return ''; return qk_bas($kod, 'Sərgi nümunəsi', $r['ad'], axca_h((string)$r['qeyd'])) . '<p class="muted">Müştəri oxudanda axca.az-dakı səhifə açılır.</p><div class="qb">' . qk_a((string)($r['d']['url'] ?? ''), 'Səhifəni aç', 'green w') . '</div>'; }
function qk_f(mysqli $c, array $U, int $id, string $kod, bool $rx, int $u): string {
    if (!$rx || !d_table($c, 'qaime')) return ''; $q = d_one($c, "SELECT * FROM qaime WHERE id=$id"); if (!$q) return ''; $h = qk_bas($kod, 'Qaimə', (string)$q['tedarikci'] ?: 'Təchizatçı yazılmayıb', ($q['qaime_tarix'] ? date('d.m.Y', strtotime($q['qaime_tarix'])) : '') . ($U['staff'] && $q['cem'] !== null ? ' · <b>' . number_format((float)$q['cem'], 2, '.', ' ') . ' ₼</b>' : ''));
    if ($U['staff'] && trim((string)$q['yol']) !== '') $h .= '<div class="qi"><a href="' . axca_h((string)$q['yol']) . '" target="_blank" rel="noopener"><img src="' . axca_h((string)$q['yol']) . '" alt="Qaimənin şəkli"></a></div>';
    $A = d_col($c, 'anbar_alis', 'qaime_id') ? d_rows($c, "SELECT a.*, m.ad, m.olcu, m.vahid FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.qaime_id=$id AND a.status<>'legv' ORDER BY a.id") : []; foreach ($A as $r) $h .= '<div class="qt"><span>' . axca_h(al_name($r)) . '</span>' . qk_hal(an_fmt((float)$r['geldi']) . '/' . an_fmt((float)$r['miqdar']) . ' gəlib', (float)$r['geldi'] >= (float)$r['miqdar'] ? 'ok' : 'nx') . '</div>';
    return $h . '<div class="ql">' . ($A && $A[0]['sened'] ? qk_a('anbar_alis.php?s=' . $A[0]['sened'], 'Alış sənədi') : '') . qk_a('qaime.php', 'Qaimələr') . '</div>';
}

/** Kartdakı düymə. [ok, mesaj] */
function qk_icra(mysqli $c, array $U, string $kod, string $do, array $f): array {
    $id = qz_id($kod); $a = (string)($f['a'] ?? ''); if ($U['uid'] <= 0 && !($U['kiosk'] && $do === 'davam')) return [false, 'Əvvəl monitorda PIN ilə daxil olun.'];
    switch ($do . $kod[0]) {
        case 'adimP': return qz_adim($c, $U, $kod, $a);
        case 'geriP': return qz_adim_geri($c, $U, $kod, $a);
        case 'itkiP': return qz_itki($c, $U, $kod, (string)($f['s'] ?? ''));
        case 'paketsayS': return qz_paket_say($c, $U, $id, (int)($f['say'] ?? -1));
        case 'paketK': return array_slice(qz_paket_skan($c, $U, $id, $a), 0, 2);
        case 'paketgeriK': return qz_paket_geri($c, $U, $id);
        case 'paketadK': $k = d_one($c, "SELECT * FROM qr_paket WHERE id=$id"); if (!$k || !qz_order_ok($c, $U, (int)$k['sifaris_id'])) return [false, 'Paket tapılmadı.']; $t = mb_substr(trim((string)($f['ad'] ?? '')), 0, 120); $st = $c->prepare('UPDATE qr_paket SET ad=? WHERE id=?'); $st->bind_param('si', $t, $id); $st->execute(); return [true, 'Yazıldı.'];
        case 'aletA': return qz_alet($c, $U, $id, $a, (int)($f['kime'] ?? 0), (string)($f['yer'] ?? ''));
        case 'alethalA': return tl_hal($c, $U, $id, (string)($f['s'] ?? ''), (string)($f['qeyd'] ?? ''));
        case 'dezgahZ': return qz_dezgah($c, $U, $id, $a, (string)($f['m'] ?? ''));
        case 'listL': return qz_list($c, $U, $id, $a, $f);
        case 'davamU': return qz_davam($c, $U, $id, $a);
        case 'rengR': return qz_reng($c, $U, $id, (string)($f['sif'] ?? ''), (string)($f['sahe'] ?? ''));
    }
    return [false, 'Əməliyyat tanınmadı.'];
}
/** Ardıcıl oxutma rejimi: kamera kodu görən kimi yazılır. [ok, mesaj, gediş HTML, qısa ad] */
function qk_skan(mysqli $c, array $U, string $m, string $kod, string $yer, array $f = []): array {
    if ($U['uid'] <= 0 && !($U['kiosk'] && $m === 'gir')) return [false, 'Əvvəl monitorda PIN ilə daxil olun.', '']; $n = $kod === '' ? '' : $kod[0];
    if (isset(QZ_ADIM[$m])) { if ($n !== 'P') return [false, 'Bu rejimdə detalın etiketini oxudun.', '']; $r = qz_adim($c, $U, $kod, $m); $p = qz_part($c, $kod); $g = ''; if ($p && qz_order_ok($c, $U, $p['oid'])) { $S = qz_parts($c, $p['oid']); $x = array_values(array_filter($S, fn($z) => !$z['st'][$m] && ($m !== 'pvs' || $z['pvs']))); $g = '<h3>Sifariş № ' . axca_h(qz_order($c, $p['oid'])['kod'] ?? '') . '</h3>' . qk_gedis(qz_gedis($S, $m), QZ_ADIM[$m][0]); foreach (array_slice($x, 0, 12) as $z) $g .= '<div class="qt"><span>' . axca_h($z['ad']) . ' <b>' . $z['olcu'] . '</b></span><small>' . ($z['itki'] !== '' ? QZ_ITKI[$z['itki']] : 'qalıb') . '</small></div>'; if (count($x) > 12) $g .= '<p class="muted">və daha ' . (count($x) - 12) . ' detal</p>'; } return [$r[0], $r[1], $g]; }
    if ($m === 'yukle' || $m === 'bosalt') { if ($n !== 'K') return [false, 'Bu rejimdə paketin etiketini oxudun.', '']; $r = qz_paket_skan($c, $U, qz_id($kod), $m); $g = ''; if ($r[2]) { $H = qz_paket_hal($c, $r[2]); $o = qz_order($c, $r[2]); $g = '<h3>Sifariş № ' . axca_h($o['kod'] ?? '') . '</h3>' . qk_gedis([$H[$m === 'yukle' ? 'yuk' : 'bos'], $H['n']], $m === 'yukle' ? 'Yüklənib' : 'Boşaldılıb'); } return [$r[0], $r[1], $g]; }
    if ($m === 'aletc' || $m === 'aletq') {
        if ($n !== 'A') return [false, 'Bu rejimdə alətin etiketini oxudun.', '']; $id = qz_id($kod); $rx = $U['staff'] || $U['anbar']; $w = (int)($f['kim'] ?? 0); if ($w <= 0 || !$rx) $w = $U['uid']; if ($m === 'aletq' && $rx) $w = (int)(qz_ob($c, $id, 'A')['user_id'] ?? 0) ?: $w;
        $r = $m === 'aletc' ? qz_alet($c, $U, $id, 'ver', $w, (string)($f['ay'] ?? '')) : qz_alet($c, $U, $id, 'al'); return [$r[0], $r[1], qk_alet_sax($c, "h.user_id=$w", iz_ad($c, $w) . ($m === 'aletc' ? ' aparır' : ' hələ qaytarmayıb'), false) ?: ($m === 'aletq' && $r[0] ? '<div class="qm g">' . axca_h(iz_ad($c, $w)) . ': bütün alətlər fabrikdədir ✓</div>' : '')];
    }
    if ($m === 'gir') return $n === 'U' ? array_merge(qz_davam($c, $U, qz_id($kod)), ['']) : [false, 'Bu rejimdə işçi kartını oxudun.', ''];
    if ($m === 'yer') { $r = qz_ref_qoy($c, $U, qz_id($yer), $kod); $o = qz_ob($c, qz_id($yer), 'Y'); $L = $o ? qz_ref($c, (string)$o['ad']) : []; $g = '<h3>Rəfdə: ' . count($L) . '</h3>'; foreach (array_slice($L, 0, 30) as $x) $g .= '<div class="qt"><span>' . axca_h($x[1]) . '</span><b>' . axca_h($x[2]) . '</b></div>'; return [$r[0], $r[1], $g]; }
    return [false, 'Rejim tanınmadı.', ''];
}
