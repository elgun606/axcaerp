<?php
declare(strict_types=1);
/**
 * web_lib.php - axca.az satış saytı ilə əlaqə (skaf_api.php çağırır; açar: X-Skaf-Key = SKAF_API_KEY).
 *   web_cfg   — saytın qiymət hesabı üçün Şkaf Cızım ayarları (buluddakı «settings» sənədi)
 *   web_order — saytdan sifariş: ERP-də sifariş + Telegram mesajı (ERP linki ilə)
 *   web_pay   — kart ödənişi təsdiqləndi: satış ödənişi yazılır + Telegram
 */

/** ERP-nin öz ünvanı (Telegram mesajındakı link üçün): config ERP_URL, yoxdursa sorğunun ünvanı */
function web_erp_url(): string {
    $u = rtrim(sk_cfg('ERP_URL'), '/');
    if ($u !== '') return $u;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !preg_match('/^[A-Za-z0-9.:-]+$/', $host)) return '';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return 'https://' . $host . $dir;
}

/** Telegram admin söhbətinə mesaj (tg_lib.php yüklənmir: sikayet_lib ilə sk_ensure adı toqquşur) */
function web_tg(string $text): bool {
    $token = sk_cfg('TG_BOT_TOKEN'); $chat = sk_cfg('WEB_TG_CHAT_ID') ?: sk_cfg('TG_ADMIN_CHAT_ID');
    if ($token === '' || $chat === '' || !function_exists('curl_init')) return false;
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_POSTFIELDS => ['chat_id' => $chat, 'text' => mb_substr($text, 0, 4000), 'disable_web_page_preview' => 'true']]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($r === false || $code !== 200) { error_log('web_tg HTTP ' . $code); return false; }
    return true;
}

function web_money(float $v): string { return number_format($v, 2, '.', ' ') . ' ₼'; }

function web_cfg(mysqli $c): array {
    require_once __DIR__ . '/skaf_cloud_lib.php';
    if (!skc_ensure($c)) return ['ok' => false, 'msg' => 'Bulud cədvəli yoxdur', 'http' => 500];
    $r = d_one($c, "SELECT data, updated FROM skaf_bulud WHERE doc='settings' AND deleted=0");
    $data = $r && $r['data'] !== null ? json_decode((string)$r['data'], true) : null;
    // «Saytda qiymət = maya + marja» (Maya: məhsullar səhifəsi): saytın qiymət ayarlarına əlavə olunur
    if (is_array($data)) { require_once __DIR__ . '/maya_mehsul_lib.php'; $mw = mm_web($c); if ($mw) { $data['web'] = (is_array($data['web'] ?? null) ? $data['web'] : []); $data['web']['maya'] = $mw; } }
    // Endirimlər (Sayt: endirimlər səhifəsi)
    if (is_array($data)) { require_once __DIR__ . '/endirim_lib.php'; $data['web'] = (is_array($data['web'] ?? null) ? $data['web'] : []); $data['web']['endirim'] = en_web($c); }
    return ['ok' => true, 'settings' => is_array($data) ? $data : null, 'updated' => $r ? (int)$r['updated'] : 0];
}

function web_order(mysqli $c, string $raw): array {
    $in = json_decode($raw, true);
    if (!is_array($in)) return ['ok' => false, 'msg' => 'JSON oxunmadı', 'http' => 400];
    $pay = ($in['pay'] ?? '') === 'kart' ? 'kart' : 'nagd';
    $qeyd = mb_substr(trim((string)($in['qeyd'] ?? '')), 0, 500);
    $olcu = mb_substr(trim((string)($in['olcu'] ?? '')), 0, 60);
    $r = sk_create_order($c, $in, ['aciqlama' => 'axca.az saytından sifariş' . ($pay === 'kart' ? ' (kartla ödəniş seçilib)' : ''), 'who' => 'axca.az', 'by' => 'axca.az · saytdan sifariş']);
    if (!$r['ok']) return $r;
    if ($qeyd !== '') sk_set($c, (int)$r['id'], ['qeyd' => 'Müştərinin qeydi (sayt): ' . $qeyd], 'axca.az');
    $link = web_erp_url();
    $lines = [
        '🛒 Yeni sifariş — axca.az saytı',
        'Kod: ' . $r['code'],
        'Müştəri: ' . $r['musteri'],
        'Telefon: ' . $r['telefon'],
    ];
    if ($r['unvan'] !== '') $lines[] = 'Ünvan: ' . $r['unvan'];
    $lines[] = 'Məhsul: ' . $r['title'] . ($olcu !== '' ? ' (' . $olcu . ')' : '');
    $lines[] = 'Qiymət (saytda hesablanıb): ' . web_money((float)$r['qiymet']);
    $lines[] = 'Ödəniş: ' . ($pay === 'kart' ? 'Kartla — ödəniş gözlənilir' : 'Nağd / razılaşma ilə');
    if ($qeyd !== '') $lines[] = 'Qeyd: ' . $qeyd;
    if ($link !== '') $lines[] = 'ERP: ' . $link . '/sifaris_bax.php?id=' . (int)$r['id'];
    $tg = web_tg(implode("\n", $lines));
    return ['ok' => true, 'id' => (int)$r['id'], 'code' => $r['code'], 'k' => o_track_token((int)$r['id'], (string)$r['code']), 'tg' => $tg];
}

function web_pay(mysqli $c, string $raw): array {
    $in = json_decode($raw, true);
    if (!is_array($in)) return ['ok' => false, 'msg' => 'JSON oxunmadı', 'http' => 400];
    $id = (int)($in['id'] ?? 0); $amt = round((float)($in['amount'] ?? 0), 2);
    $txn = mb_substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string)($in['txn'] ?? '')), 0, 80);
    if ($id <= 0 || $amt <= 0 || $txn === '') return ['ok' => false, 'msg' => 'id, amount, txn lazımdır', 'http' => 400];
    $o = d_one($c, "SELECT id, sifaris_id, musteri_adi, telefon FROM sifarisler WHERE id=$id");
    if (!$o) return ['ok' => false, 'msg' => 'Sifariş tapılmadı', 'http' => 404];
    require_once __DIR__ . '/satis_lib.php';
    $qeyd = 'axca.az kart ödənişi · ' . $txn;
    // eyni əməliyyat iki dəfə yazılmasın (bank bildirişi təkrar gələ bilər)
    if (d_table($c, 'satis_odenisleri') && d_col($c, 'satis_odenisleri', 'qeyd')) {
        $st = $c->prepare("SELECT id FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=? AND qeyd=? LIMIT 1");
        if ($st) { $st->bind_param('is', $id, $qeyd); $st->execute(); $dup = $st->get_result()->fetch_assoc(); $st->close(); if ($dup) return ['ok' => true, 'dup' => true]; }
    }
    [$ok, $msg] = st_pay_add($c, 'sifaris', $id, date('Y-m-d H:i:s'), $amt, 'Kart', $qeyd, 0);
    if (!$ok) return ['ok' => false, 'msg' => $msg, 'http' => 500];
    $link = web_erp_url();
    web_tg(implode("\n", array_filter([
        '✅ Kartla ödənildi — axca.az',
        'Kod: ' . (string)($o['sifaris_id'] ?? $id),
        'Müştəri: ' . (string)($o['musteri_adi'] ?? '') . ' · ' . (string)($o['telefon'] ?? ''),
        'Məbləğ: ' . web_money($amt),
        'Əməliyyat: ' . $txn,
        $link !== '' ? 'ERP: ' . $link . '/sifaris_bax.php?id=' . $id : '',
    ])));
    return ['ok' => true];
}
