<?php
/**
 * Telegram bot: yalnız bir admin söhbəti (TG_ADMIN_CHAT_ID) qəbul olunur. Mesajlar Asistentə (as_chat) gedir.
 * Qısayollar mətni AI üçün tam təlimata çevirir. Açarlar config.local.php-də: TG_BOT_TOKEN, TG_WEBHOOK_SECRET, TG_ADMIN_CHAT_ID, TG_USER_ID.
 */
require_once __DIR__ . '/asist_lib.php';
require_once __DIR__ . '/qaime_lib.php';

/**
 * Admin Telegram-dan qaimə şəkli göndərəndə: şəkli yükləyir, oxuyur və qaiməni qeyd edir.
 * TG_QAIME_OCR=false olsa AI oxuma söndürülür (xərc yoxdur), admin qaiməni saytdan əl ilə yazır.
 */
function tg_qaime_foto(mysqli $c, string $by, array $photos, ?int &$qid = null): string {
    $cfg = tg_cfg(); if ($cfg['token'] === '') return 'Bot qurulmayıb.';
    if (!tg_qaime_ocr_on()) return 'Qaimə şəkli AI ilə oxunmur (TG_QAIME_OCR=false). Qaiməni saytdan əl ilə daxil edin.';
    $fid = (string)(end($photos)['file_id'] ?? ''); if ($fid === '') return 'Şəkil tapılmadı.';

    $ch = curl_init('https://api.telegram.org/bot' . $cfg['token'] . '/getFile?file_id=' . rawurlencode($fid));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
    $j = json_decode((string)curl_exec($ch), true); curl_close($ch);
    $fp = (string)($j['result']['file_path'] ?? ''); if ($fp === '') return 'Şəkil Telegram-dan alınmadı.';

    $ch = curl_init('https://api.telegram.org/file/bot' . $cfg['token'] . '/' . $fp);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 8]);
    $raw = curl_exec($ch); curl_close($ch);
    if (!is_string($raw) || $raw === '' || strlen($raw) > 8 * 1048576) return 'Şəkil yüklənmədi (8 MB-a qədər olmalıdır).';

    $root = dirname(__DIR__) . '/uploads/qaime/'; if (!is_dir($root)) @mkdir($root, 0775, true);
    if (!is_file($root . '.htaccess')) @file_put_contents($root . '.htaccess', "Require all denied\nDeny from all\n");
    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
    $im = @imagecreatefromstring($raw);
    if (!$im || !imagejpeg($im, $root . $name, 90)) return 'Şəkil saxlanılmadı.';
    imagedestroy($im);

    $res = qm_extract($root . $name, 'image/jpeg');
    if (!$res['ok']) return (string)$res['msg'];
    $r = qm_process($c, $cfg['uid'], $res['data'], 'uploads/qaime/' . $name, $by);
    $qid = (int)($r['qid'] ?? 0);
    if (!empty($r['dup'])) return 'Bu qaimə artıq yüklənib (#' . (int)$r['dup'] . '). Təkrar qeyd olunmadı.';
    if (empty($r['ok'])) return 'Qaimə qeyd olunmadı.';
    $m2 = fn($v) => number_format((float)$v, 2, '.', ' ');
    $tot = 0.0; $lines = [];
    foreach ((array)($r['sat'] ?? []) as $s) {
        $cemS = $s['cem'] ?? null; if ($cemS !== null) $tot += (float)$cemS;
        $mq = rtrim(rtrim(number_format((float)$s['miqdar'], 3, '.', ''), '0'), '.');
        $lines[] = '• ' . $s['ad'] . ($s['olcu'] !== '' ? ' (' . $s['olcu'] . ')' : '') . ' — ' . $mq . ' ' . ($s['vahid'] ?: 'ədəd')
            . ' · 1 ədəd: ' . ($s['vahid_qiymet'] !== null ? $m2($s['vahid_qiymet']) : '—') . ' AZN · cəmi: ' . ($cemS !== null ? $m2($cemS) : '—') . ' AZN';
    }
    $cemTot = $r['cem'] !== null ? (float)$r['cem'] : $tot;
    $odText = ($r['odenis'] ?? '') === 'odenildi' ? 'ÖDƏNİLİB (' . $m2($r['odenis_mebleg']) . ' AZN)' : 'ÖDƏNİLMƏYİB';
    $txt = 'Qaimə qeyd olundu' . ((string)$r['tedarikci'] !== '' ? ': ' . $r['tedarikci'] : '') . "\n"
         . ($lines ? implode("\n", $lines) . "\n" : '')
         . 'Cəmi: ' . $m2($cemTot) . ' AZN' . "\nÖdəniş: " . $odText;
    if (!empty($r['notes'])) $txt .= "\nDiqqət: " . implode('; ', $r['notes']);
    return $txt . "\nMallar yoldadır: gələndə QR ilə qəbul edin. Etiketlər «Etiket çapı» səhifəsindədir.\nAdmin imzası gözləyir.";
}

/** Telegram API çağırışı (sendMessage, answerCallbackQuery və s.). Qaytarır: cavab massivi və ya null. */
function tg_api(string $method, array $params): ?array {
    $cfg = tg_cfg(); if ($cfg['token'] === '') return null;
    $ch = curl_init('https://api.telegram.org/bot' . $cfg['token'] . '/' . $method);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_POSTFIELDS => $params]);
    $r = curl_exec($ch); curl_close($ch);
    $j = is_string($r) ? json_decode($r, true) : null;
    return is_array($j) ? $j : null;
}

/** Düymələri olan mesaj göndərir. $rows = [[['text'=>..,'callback_data'=>..], ...], ...] */
function tg_send_kb(string $chatId, string $text, array $rows): void {
    tg_api('sendMessage', ['chat_id' => $chatId, 'text' => mb_substr($text, 0, 4000), 'disable_web_page_preview' => 'true',
        'reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)]);
}

/** Qaimə kartı: tez təsdiq və rədd düymələri ilə admin söhbətinə göndərilir. */
function tg_qaime_karti(mysqli $c, string $chatId, int $qid): void {
    qm_ensure($c);
    $r = d_one($c, 'SELECT tedarikci, cem, qaime_tarix FROM qaime WHERE id = ' . (int)$qid);
    if (!$r) return;
    $txt = "🧾 Qaimə #$qid\n" . ((string)$r['tedarikci'] !== '' ? $r['tedarikci'] : 'Təchizatçı tapılmadı') . "\n"
         . 'Cəmi: ' . number_format((float)$r['cem'], 2, '.', ' ') . ' AZN'
         . "\nAnbara yazıldı. Təsdiq edin və ya rədd edin.";
    tg_send_kb($chatId, $txt, [[
        ['text' => '✅ Təsdiqlə', 'callback_data' => 'qt:' . $qid],
        ['text' => '❌ Rədd et', 'callback_data' => 'qr:' . $qid],
    ]]);
}

/** Düymə basılanda (callback_query). Yalnız admin söhbətindən qəbul olunur. */
function tg_callback(mysqli $c, array $cq, string $adminChat): void {
    $cbId = (string)($cq['id'] ?? '');
    $chat = (string)($cq['message']['chat']['id'] ?? '');
    $data = (string)($cq['data'] ?? '');
    if ($chat !== $adminChat || !preg_match('/^(qt|qr):(\d+)$/', $data, $m)) { if ($cbId !== '') tg_api('answerCallbackQuery', ['callback_query_id' => $cbId]); return; }
    $qid = (int)$m[2];
    $msgId = (int)($cq['message']['message_id'] ?? 0);
    if ($m[1] === 'qt') { $ok = qm_sign($c, $qid, 'telegram-admin'); $res = $ok ? "✅ Qaimə #$qid təsdiqləndi." : "Qaimə #$qid artıq işlənib və ya tapılmadı."; }
    else { $ok = qm_reject($c, $qid, 'telegram-admin'); $res = $ok ? "❌ Qaimə #$qid rədd edildi. Gözlənilən malları ləğv olundu, artıq qəbul edilənlər anbarda qalır." : "Qaimə #$qid artıq işlənib və ya tapılmadı."; }
    if ($cbId !== '') tg_api('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => mb_substr($res, 0, 180)]);
    if ($msgId > 0) tg_api('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $msgId, 'reply_markup' => json_encode(['inline_keyboard' => []])]);
    tg_send($chat, $res);
}

/** AI ilə qaimə oxumaq açıqdır? Varsayılan: bəli. config.local.php-də TG_QAIME_OCR=false yazsanız söndürülür. */
function tg_qaime_ocr_on(): bool {
    $f = []; $p = dirname(__DIR__) . '/config.local.php';
    if (is_file($p)) { $t = include $p; if (is_array($t)) $f = $t; }
    $v = $f['TG_QAIME_OCR'] ?? getenv('AXCA_TG_QAIME_OCR');
    if ($v === false || $v === null || $v === '') return true;
    return !in_array(strtolower((string)$v), ['0', 'false', 'off', 'no'], true);
}

function tg_cfg(): array {
    static $c = null; if ($c !== null) return $c;
    $f = []; $p = dirname(__DIR__) . '/config.local.php';
    if (is_file($p)) { $t = include $p; if (is_array($t)) $f = $t; }
    $g = fn(string $k, string $def = '') => (string)($f[$k] ?? getenv('AXCA_' . $k) ?: $def);
    return $c = ['token' => $g('TG_BOT_TOKEN'), 'secret' => $g('TG_WEBHOOK_SECRET'), 'chat' => $g('TG_ADMIN_CHAT_ID'), 'uid' => (int)$g('TG_USER_ID', '0')];
}

/** Telegram-a mətn göndərir (plain text, 4000 simvola qədər). */
function tg_send(string $chatId, string $text): bool {
    $cfg = tg_cfg(); if ($cfg['token'] === '') return false;
    $text = mb_substr($text, 0, 4000);
    $ch = curl_init('https://api.telegram.org/bot' . $cfg['token'] . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_POSTFIELDS => ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => 'true']]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($r === false || $code !== 200) { error_log('tg_send HTTP ' . $code); return false; }
    return true;
}

/** Qısayollar: komanda => [təsvir, AI-yə göndərilən təlimat ({arg} yerinə ilk arqument qoyulur)]. */
function tg_shortcuts(): array {
    return [
        '/bugun'   => ['Bu günün qısa xülasəsi', 'Bu gün nə olub? Qısa xülasə ver: satış, təhvil, ödənişlər, gecikən işlər.'],
        '/borc'    => ['Borclu müştəri və sürücülər', 'Borcu olan müştəriləri və sürücüləri göstər, ən böyük borcdan başla.'],
        '/sifaris' => ['Sifariş haqqında məlumat: /sifaris KOD', 'Sifariş {arg} haqqında tam məlumat ver: status, məbləğ, ödəniş, qalıq borc.'],
        '/odenis'  => ['Ödəniş yaz: /odenis KOD MƏBLƏĞ', 'Sifariş {arg} üçün ödəniş yaz (son arqument məbləğdir, AZN). Əvvəl sifarişi yoxla, sonra yaz.'],
        '/xerc'    => ['Xərc yaz: /xerc MƏBLƏĞ TİP', 'Xərc yaz: {arg}. Məbləğ və tipi mesajdan çıxar, uyğun tipi tap.'],
        '/tapsiriq' => ['Tapşırıq ver: /tapsiriq MƏTN', 'Bu tapşırığı yarat və uyğun işçiyə ver: {arg}'],
        '/geri'    => ['Son əməliyyatı geri al', 'Son əməliyyatımı geri al (asist_log üzrə ən son geri alına bilən əməliyyat).'],
        '/yardim'  => ['Bu siyahı', null],
        '/ekran'   => ['Sex ekranına elan: /ekran MƏTN', null],
        '/band'    => ['Kənar band: /band MƏTN (sex ekranında qalır, işçi gedəndə toxunub silinir)', null],
        '/imza'    => ['Qaiməni imzala: /imza ID', null],
        '/imzalar' => ['İmzalanmalı qaimələrin siyahısı', null],
        '/temiz'   => ['Söhbət tarixçəsini təmizlə', null],
    ];
}

/** Mesajı emal edir: [cavab mətni]. */
function tg_handle(mysqli $c, int $uid, string $text): string {
    $text = trim($text);
    if ($text === '') return 'Mətn yazın. Qısayollar üçün /yardim.';
    $sc = tg_shortcuts();
    if ($text[0] === '/') {
        $parts = preg_split('/\s+/', $text, 2); $cmd = mb_strtolower(explode('@', $parts[0])[0]); $arg = trim($parts[1] ?? '');
        if ($cmd === '/yardim' || $cmd === '/start') {
            $out = "Qısayollar:\n"; foreach ($sc as $k => [$d]) $out .= "$k — $d\n";
            return $out . "\nQalan mesajları adi dildə yazın, məsələn: «Gülər 50 AZN verdi».";
        }
        if ($cmd === '/band') {
            if ($arg === '') return 'Format: /band MƏTN (məs: /band İsmixan kənar band köməyə get).';
            return sx_announce($c, $uid, $arg, 'band') > 0 ? 'Kənar band sex ekranına göndərildi: ' . mb_substr($arg, 0, 100) : 'Göndərilmədi.';
        }
        if ($cmd === '/ekran') {
            if ($arg === '') return 'Format: /ekran MƏTN (sex ekranında kart və səslə elan olunacaq).';
            return sx_announce($c, $uid, $arg) > 0 ? 'Sex ekranına göndərildi: ' . mb_substr($arg, 0, 100) : 'Göndərilmədi.';
        }
        if ($cmd === '/imza') {
            if ($arg === '' || !ctype_digit($arg)) return 'Format: /imza QAİMƏ_ID (siyahı üçün /imzalar).';
            return qm_sign($c, (int)$arg, 'telegram-admin') ? "Qaimə #$arg imzalandı." : "Qaimə #$arg tapılmadı və ya artıq imzalanıb.";
        }
        if ($cmd === '/imzalar') {
            qm_ensure($c);
            $rows = d_rows($c, 'SELECT id, tedarikci, cem FROM qaime WHERE imza_at IS NULL AND redd_at IS NULL ORDER BY id ASC LIMIT 30');
            if (!$rows) return 'İmzalanmalı qaimə yoxdur.';
            $out = "İmzalanmalı qaimələr (" . count($rows) . "):\n";
            foreach ($rows as $r) $out .= '#' . $r['id'] . ' — ' . ((string)$r['tedarikci'] !== '' ? $r['tedarikci'] : '—') . ' — ' . number_format((float)$r['cem'], 2, '.', ' ') . " AZN\n";
            return $out . "\nTəsdiq üçün: /imza ID";
        }
        if ($cmd === '/temiz') { $c->query("DELETE FROM asist_msg WHERE user_id=$uid"); return 'Söhbət təmizləndi.'; }
        if (isset($sc[$cmd])) {
            $tpl = $sc[$cmd][1];
            if (strpos($tpl, '{arg}') !== false) {
                if ($arg === '') return 'Format: ' . $sc[$cmd][0];
                $tpl = str_replace('{arg}', $arg, $tpl);
            }
            $r = as_chat($c, $uid, $tpl);
            return (string)($r['reply'] ?? 'Cavab alınmadı.');
        }
        return 'Belə qısayol yoxdur. /yardim yazın.';
    }
    $r = as_chat($c, $uid, $text);
    return (string)($r['reply'] ?? 'Cavab alınmadı.');
}
