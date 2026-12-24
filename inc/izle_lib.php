<?php
declare(strict_types=1);
/**
 * izle_lib.php - sifarişin gedişatı (müştəri üçün): izle.php səhifəsi və axca.az saytının «Sifarişlərim» bölməsi eyni hesabı işlədir.
 *   iz_stages    — istehsal mərhələləri, faiz, ümumi hal
 *   web_track    — sayt üçün (skaf_api.php?a=webtrack): sifarişlərin qısa xülasəsi. Ad, telefon və ünvan QAYTARILMIR.
 */
function iz_stage_name(string $nov): string {
    static $map = [
        'metal_hesabat'=>'Metal hesabat','metal_kesim'=>'Metal kəsim','metal_on_cilalama'=>'Metal ön cila','metal_qaynaq'=>'Metal qaynaq','metal_son_cilalama'=>'Metal son cila','metal_boyama'=>'Metal boya',
        'laminant_hesabat'=>'Laminant hesabat','laminant_kesim'=>'Laminant kəsim','laminant_pvs'=>'Laminant kənar band','laminant_yigim'=>'Laminant yığım',
        'mdf_hesabat'=>'MDF hesabat','mdf_kesim'=>'MDF kəsim','mdf_kenar_band'=>'MDF kənar band','mdf_on_yigim'=>'MDF ön yığım','mdf_on_cila'=>'MDF ön cila','mdf_on_boya'=>'MDF ön boya','mdf_son_cila'=>'MDF son cila','mdf_son_boya'=>'MDF son boya','mdf_son_yigim'=>'MDF son yığım',
        'aksesuar'=>'Aksesuar hazırlığı','catdirilma'=>'Çatdırılma',
    ];
    return $map[$nov] ?? ucfirst(str_replace('_', ' ', $nov));
}

/** ['stages'=>[{nov,ad?,a,b,son?}], 'done', 'nst', 'started', 'last', 'statusTxt', 'statusKey', 'pct'] */
function iz_stages(mysqli $c, array $o): array {
    $oid = (int)$o['id'];
    /* istehsal mərhələləri: əvvəl yeni tapşırıqlar, yoxdursa köhnə is_emri məntiqi */
    $stages = []; $started = false; $last = (string)($o['tarix'] ?? '');
    $newTasks = d_table($c, 'sifaris_tapshiriq') ? d_rows($c, "SELECT ad, son, status, baslama, bitme, created_at FROM sifaris_tapshiriq WHERE sifaris_id=$oid ORDER BY son ASC, kateqoriya_id ASC, sira ASC, id ASC") : [];
    if ($newTasks) {
        foreach ($newTasks as $t) {
            $stages[] = ['nov' => '', 'ad' => $t['ad'], 'son' => (int)$t['son'], 'a' => $t['status'] === 'bitdi' || $t['status'] === 'icrada' ? ($t['baslama'] ?: $t['bitme']) : null, 'b' => $t['status'] === 'bitdi' ? ($t['bitme'] ?: $t['baslama']) : null];
            foreach (['baslama', 'bitme'] as $f) if ($t[$f] && $t[$f] > $last) $last = (string)$t[$f];
        }
    } elseif (d_table($c, 'is_emri') && d_table($c, 'hesabat_bolmeleri') && d_table($c, 'sifaris_hesabat_bolmeleri')) {
        $raw = [];
        $hasDet = d_table($c, 'is_emri_detallar') && d_col($c, 'is_emri_detallar', 'tamamlama_tarixi');
        $q = $hasDet
            ? "SELECT e.nov, MIN(e.tarix) AS a, MAX(d.tamamlama_tarixi) AS b FROM is_emri e LEFT JOIN is_emri_detallar d ON d.is_emri_id=e.id WHERE e.sifaris_id=$oid GROUP BY e.nov"
            : "SELECT e.nov, MIN(e.tarix) AS a, NULL AS b FROM is_emri e WHERE e.sifaris_id=$oid GROUP BY e.nov";
        foreach (d_rows($c, $q) as $r) { $raw[$r['nov']] = $r; if ($r['a'] > $last) $last = (string)$r['a']; if ($r['b'] > $last) $last = (string)$r['b']; }
        $active = array_column(d_rows($c, "SELECT h.slug FROM sifaris_hesabat_bolmeleri sh JOIN hesabat_bolmeleri h ON h.id=sh.bolme_id WHERE sh.sifaris_id=$oid"), 'slug');
        $all = ['metal' => ['metal_hesabat','metal_kesim','metal_on_cilalama','metal_qaynaq','metal_son_cilalama','metal_boyama'],
                'laminant' => ['laminant_hesabat','laminant_kesim','laminant_pvs','laminant_yigim'],
                'mdf' => ['mdf_hesabat','mdf_kesim','mdf_kenar_band','mdf_on_yigim','mdf_on_cila','mdf_on_boya','mdf_son_cila','mdf_son_boya','mdf_son_yigim']];
        foreach ($active as $sl) foreach ($all[$sl] ?? [] as $nov) {
            $a = $raw[$nov]['a'] ?? null; $b = $raw[$nov]['b'] ?? null;
            if (substr($nov, -8) === '_hesabat') { $k = $sl . '_kesim'; if (!$a && isset($raw[$k])) { $a = $raw[$k]['a']; $b = $b ?: $raw[$k]['a']; } }
            $stages[] = ['nov' => $nov, 'a' => $a, 'b' => $b];
        }
        foreach (['aksesuar', 'catdirilma'] as $x) if (isset($raw[$x])) $stages[] = ['nov' => $x, 'a' => $raw[$x]['a'], 'b' => $raw[$x]['b']];
    }
    $done = 0;
    foreach ($stages as $s2) { if ($s2['b']) $done++; if ($s2['a']) $started = true; }
    $nst = count($stages);
    $statusTxt = 'Qəbul edildi'; $statusKey = 'wait';
    if ($nst) {
        if ($done === $nst) { $statusTxt = 'Hazırdır'; $statusKey = 'done'; }
        elseif ($started) { $statusTxt = 'İstehsalda'; $statusKey = 'prog'; }
    }
    $pct = $nst ? (int)round($done / $nst * 100) : 0;
    return compact('stages', 'done', 'nst', 'started', 'last', 'statusTxt', 'statusKey', 'pct');
}

/** Bir sifarişin sayt üçün xülasəsi. step: 1 ölçü və razılaşma, 2 istehsal, 3 hazırdır (çatdırılma gözləyir), 4 çatdırılıb */
function web_track_one(mysqli $c, array $o): array {
    $oid = (int)$o['id']; $code = (string)($o['sifaris_id'] ?? $oid); $g = iz_stages($c, $o);
    $step = 1;
    if ($g['nst']) {
        $rest = array_filter($g['stages'], fn($s) => !$s['b'] && empty($s['son']) && $s['nov'] !== 'catdirilma');
        if ($g['done'] === $g['nst']) $step = array_filter($g['stages'], fn($s) => !empty($s['son']) || $s['nov'] === 'catdirilma') ? 4 : 3;
        elseif ($g['started']) $step = $rest ? 2 : 3;
    }
    $miq = max(1, (int)($o['miqdar'] ?? 1)); $total = (float)($o['qiymet'] ?? 0) * $miq; $paid = (float)($o['satis'] ?? 0);
    if (d_table($c, 'satis_odenisleri') && d_col($c, 'satis_odenisleri', 'satis_type') && ($am = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount'])) !== '') {
        $del = d_col($c, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $paid += (float)(d_one($c, "SELECT SUM(`$am`) s FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$oid$del")['s'] ?? 0);
    }
    $eta = $step >= 3 ? [] : o_eta_public($c, $o);
    $mq = d_table($c, 'sifaris_muqavile') ? d_one($c, "SELECT status, token FROM sifaris_muqavile WHERE sifaris_id=$oid ORDER BY id DESC LIMIT 1") : null;
    $tel9 = substr(preg_replace('/\D/', '', (string)($o['telefon'] ?? '')), -9); $msg = 0;
    if ($tel9 !== '' && d_table($c, 'musteri_mesaj')) $msg = (int)(d_one($c, "SELECT COUNT(*) n FROM musteri_mesaj WHERE tel9='$tel9' AND sifaris_id=$oid AND kim IN ('biz','ai') AND oxundu=0")['n'] ?? 0);
    $url = o_track_url($oid, $code);
    return ['i' => $oid, 'k' => o_track_token($oid, $code), 'code' => $code, 'title' => (string)($o['custom_product_name'] ?? ''), 'date' => substr((string)($o['tarix'] ?? ''), 0, 10),
        'step' => $step, 'pct' => $g['pct'], 'done' => $g['done'], 'n' => $g['nst'], 'last' => substr((string)$g['last'], 0, 16),
        'stages' => array_map(fn($s) => ['ad' => !empty($s['ad']) ? (string)$s['ad'] : iz_stage_name((string)$s['nov']), 's' => $s['b'] ? 2 : ($s['a'] ? 1 : 0), 'd' => substr((string)($s['b'] ?: $s['a']), 0, 10)], $g['stages']),
        'eta' => $eta ? ['from' => (string)$eta['from'], 'to' => (string)$eta['to'], 'auto' => $eta['type'] === 'auto'] : null,
        'total' => round($total, 2), 'paid' => round($paid, 2), 'msg' => $msg, 'url' => $url,
        'muqavile' => $mq ? ['ok' => $mq['status'] === 'imzalandi', 'url' => preg_replace('~/izle\.php\?.*$~', '/muqavile.php?t=' . rawurlencode((string)$mq['token']), $url)] : null];
}
/** {items:[{i,k}]} — cihazda saxlanan sifarişlər (imzalı açarla) və ya {kod, tel} — kod və telefonla axtarış */
function web_track(mysqli $c, string $raw): array {
    $in = json_decode($raw, true);
    if (!is_array($in)) return ['ok' => false, 'msg' => 'JSON oxunmadı', 'http' => 400];
    $live = fn(array $r) => empty($r['deleted_at']);
    if (isset($in['kod'])) {
        $kod = trim((string)$in['kod']); $tel = substr(preg_replace('/\D/', '', (string)($in['tel'] ?? '')), -9);
        if ($kod === '' || strlen($tel) < 9) return ['ok' => false, 'msg' => 'Sifariş kodunu və telefon nömrəsini tam yazın', 'http' => 400];
        $st = $c->prepare('SELECT * FROM sifarisler WHERE sifaris_id = ? ORDER BY id DESC LIMIT 20'); $st->bind_param('s', $kod); $st->execute(); $res = $st->get_result();
        while ($r = $res->fetch_assoc()) if ($live($r) && substr(preg_replace('/\D/', '', (string)($r['telefon'] ?? '')), -9) === $tel) return ['ok' => true, 'orders' => [web_track_one($c, $r)]];
        return ['ok' => false, 'msg' => 'Bu kod və telefonla sifariş tapılmadı', 'http' => 404];
    }
    $out = []; $yox = [];
    foreach (array_slice((array)($in['items'] ?? []), 0, 20) as $x) {
        $i = is_array($x) ? (int)($x['i'] ?? 0) : 0; if ($i <= 0) continue;
        $r = d_one($c, "SELECT * FROM sifarisler WHERE id=$i LIMIT 1");
        if ($r && $live($r) && hash_equals(o_track_token($i, (string)($r['sifaris_id'] ?? $i)), (string)($x['k'] ?? ''))) $out[] = web_track_one($c, $r); else $yox[] = $i;
    }
    // tel9: sayt nömrəni WhatsApp kodu ilə təsdiqləyib (yalnız server açarı ilə çağırılır) — həmin nömrənin bütün sifarişləri
    $tel = (string)($in['tel9'] ?? '');
    if (preg_match('/^\d{9}$/', $tel)) {
        $have = array_column($out, 'i'); $l4 = substr($tel, -4);
        foreach (d_rows($c, "SELECT * FROM sifarisler WHERE telefon LIKE '%" . $l4[0] . '%' . $l4[1] . '%' . $l4[2] . '%' . $l4[3] . "%' ORDER BY id DESC LIMIT 5000") as $r) {
            if (count($out) >= 40) break;
            if ($live($r) && !in_array((int)$r['id'], $have, true) && substr(preg_replace('/\D/', '', (string)$r['telefon']), -9) === $tel) $out[] = web_track_one($c, $r);
        }
    }
    return ['ok' => true, 'orders' => $out, 'yox' => $yox];
}
/** Sayta giriş: kodu WhatsApp şablonu («giris» hadisəsi) ilə göndərir. Kodu sayt yaradır və yoxlayır, burada saxlanmır. */
function web_otp_ready(mysqli $c): bool { require_once __DIR__ . '/wa_lib.php'; $t = wa_ready() ? (wa_templates($c)['giris'] ?? null) : null; return $t && (int)$t['aktiv'] === 1 && $t['sablon'] !== ''; }
function web_otp(mysqli $c, string $raw): array {
    $in = json_decode($raw, true); $tel = (string)($in['tel'] ?? ''); $kod = (string)($in['kod'] ?? '');
    if (!preg_match('/^994\d{9}$/', $tel) || !preg_match('/^\d{6}$/', $kod)) return ['ok' => false, 'msg' => 'Nömrə səhvdir', 'http' => 400];
    if (!web_otp_ready($c)) return ['ok' => false, 'msg' => 'WhatsApp ilə giriş qurulmayıb', 'http' => 503];
    $t = wa_templates($c)['giris']; [$ok, $r] = wa_api_send($tel, (string)$t['sablon'], (string)$t['dil'], [$kod], $kod);
    if (!$ok) error_log('web_otp: ' . $r);
    return $ok ? ['ok' => true] : ['ok' => false, 'msg' => 'Kod göndərilmədi', 'http' => 502];
}
