<?php
/**
 * wa_lib.php - WhatsApp Business (Meta Cloud API) ilə avtomatik mesajlar.
 * Açarlar serverdəki config.local.php-də saxlanır (kodda/GitHub-da yox):
 *   'WA_TOKEN' => 'daimi sistem istifadəçi tokeni', 'WA_PHONE_ID' => 'Phone number ID',
 *   'WA_VERIFY_TOKEN' => 'webhook üçün özünüzün uydurduğunuz söz', 'WA_APP_SECRET' => 'App Secret (istəyə bağlı)',
 *   'WA_API_VERSION' => 'v21.0' (istəyə bağlı), 'WA_API_BASE' => test üçün (istəyə bağlı)
 * Müştəriyə ilk yazış yalnız Meta-da təsdiqlənmiş şablonla mümkündür. Şablon adı/dili/parametr sırası bazada (wa_sablon) saxlanır.
 * Heç bir hadisə üçün aktiv şablon yoxdursa, heç nə göndərilmir (təhlükəsiz).
 */
require_once __DIR__ . '/dash_lib.php';
require_once __DIR__ . '/muqavile_lib.php';

function wa_cfg(): array {
    static $c = null;
    if ($c !== null) return $c;
    $f = []; $p = dirname(__DIR__) . '/config.local.php';
    if (is_file($p)) { $t = include $p; if (is_array($t)) $f = $t; }
    $g = fn(string $k, string $def = '') => (string)($f[$k] ?? getenv('AXCA_' . $k) ?: $def);
    return $c = ['token' => $g('WA_TOKEN'), 'phone_id' => $g('WA_PHONE_ID'), 'verify' => $g('WA_VERIFY_TOKEN'), 'secret' => $g('WA_APP_SECRET'),
                 'ver' => $g('WA_API_VERSION', 'v21.0'), 'base' => rtrim($g('WA_API_BASE', 'https://graph.facebook.com'), '/')];
}
function wa_ready(): bool { $c = wa_cfg(); return $c['token'] !== '' && $c['phone_id'] !== ''; }

/** Hadisələr: açar => [ad, nə vaxt göndərilir, standart parametrlər, nümunə şablon mətni] */
function wa_events(): array {
    return [
        'qebul'    => ['Sifariş qəbul edildi', 'Sifariş yaranan kimi (izləmə və müqavilə linki ilə)', 'musteri,kod,link', "Salam {{1}}! Sifarişiniz (№ {{2}}) qəbul edildi. Gedişatı izləmək və müqaviləni imzalamaq üçün: {{3}}"],
        'imzalandi' => ['Müqavilə imzalandı', 'Müştəri müqaviləni imzalayanda', 'musteri,kod,hazir_tarix', "Təşəkkür edirik, {{1}}! Sifarişinizin (№ {{2}}) müqaviləsi imzalandı, istehsal başlayır. Təxmini hazır olma: {{3}}"],
        'imza_xatirlat' => ['İmza xatırlatması', 'Əl ilə düymə ilə (imza gözləyən sifarişlərdə)', 'musteri,kod,link', "Salam {{1}}! Sifarişinizin (№ {{2}}) müqaviləsi imzanızı gözləyir. İmzalamaq üçün: {{3}}"],
        'hazir'    => ['Sifariş hazırdır', 'İstehsal bitəndə, çatdırılmadan əvvəl', 'musteri,kod,qaliq', "Salam {{1}}! Sifarişiniz (№ {{2}}) hazırdır. Qalıq ödəniş: {{3}}. Çatdırılma üçün sizinlə əlaqə saxlanılacaq."],
        'yolda'    => ['Çatdırılmaya çıxdı', 'Çatdırılma başlayanda', 'musteri,kod', "Salam {{1}}! Sifarişiniz (№ {{2}}) çatdırılmaya çıxdı."],
        'teslim'   => ['Təhvil verildi', 'Hər şey bitəndə', 'musteri,kod', "Sifarişiniz (№ {{2}}) təhvil verildi, {{1}}. Bizi seçdiyiniz üçün təşəkkür edirik!"],
        'borc'     => ['Borc xatırlatması', 'Əl ilə düymə ilə (qalıq borcu olan sifarişlərdə)', 'musteri,kod,qaliq', "Salam {{1}}! Sifarişiniz (№ {{2}}) üzrə qalıq ödəniş {{3}} təşkil edir. Zəhmət olmasa ödənişi nəzərə alın."],
        'giris'    => ['Sayta giriş kodu', 'Müştəri axca.az-a telefon nömrəsi ilə girəndə. Meta-da «Authentication» növlü şablon («Copy code» düyməsi ilə) yaradın', 'kod', "{{1}} təsdiq kodunuzdur."],
    ];
}

/** Şablon parametrlərində istifadə olunan dəyişənlər */
function wa_vars_list(): array {
    return ['musteri' => 'Müştərinin adı', 'kod' => 'Sifariş kodu', 'link' => 'İzləmə və imza linki', 'mehsul' => 'Məhsul', 'mebleg' => 'Ümumi məbləğ',
            'avans' => 'Avans', 'qaliq' => 'Qalıq məbləğ', 'tarix' => 'Sifariş tarixi', 'hazir_tarix' => 'Təxmini hazır olma tarixi'];
}

function wa_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $a = $c->query("CREATE TABLE IF NOT EXISTS wa_sablon (
        hadise VARCHAR(30) PRIMARY KEY, sablon VARCHAR(120) NOT NULL DEFAULT '', dil VARCHAR(12) NOT NULL DEFAULT 'az',
        parametrler VARCHAR(255) NOT NULL DEFAULT '', aktiv TINYINT NOT NULL DEFAULT 0, updated_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS wa_mesaj (
        id INT AUTO_INCREMENT PRIMARY KEY, sifaris_id INT NOT NULL DEFAULT 0, hadise VARCHAR(30) NOT NULL, telefon VARCHAR(30) NOT NULL DEFAULT '',
        sablon VARCHAR(120) NOT NULL DEFAULT '', status VARCHAR(12) NOT NULL DEFAULT 'novbede', wa_id VARCHAR(120) NULL, xeta VARCHAR(500) NULL,
        melumat TEXT NULL, cehd INT NOT NULL DEFAULT 0, created_at DATETIME NULL, sent_at DATETIME NULL, updated_at DATETIME NULL,
        KEY so (sifaris_id), KEY wid (wa_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ok = (bool)($a && $b);
}

/** Hadisələrin cədvəl sətirləri (əksik olanlar standart ilə doldurulur) */
function wa_templates(mysqli $c): array {
    wa_ensure($c);
    $out = [];
    foreach (wa_events() as $k => $e) $out[$k] = ['hadise' => $k, 'sablon' => '', 'dil' => 'az', 'parametrler' => $e[2], 'aktiv' => 0];
    foreach (d_rows($c, 'SELECT * FROM wa_sablon') as $r) if (isset($out[$r['hadise']])) $out[$r['hadise']] = $r;
    return $out;
}

function wa_order_vars(mysqli $c, array $o): array {
    $v = mq_vars($c, $o, ''); // {musteri},{sifaris_kod},{mehsul},{mebleg},{avans},{qaliq},{tarix},{hazir_tarix}
    $code = (string)($o['sifaris_id'] ?? $o['id']);
    $link = function_exists('o_track_url') ? o_track_url((int)$o['id'], $code) : '';
    $name = trim((string)($o['musteri_adi'] ?? ''));
    return ['musteri' => $name !== '' ? $name : 'Hörmətli müştəri', 'kod' => $code, 'link' => $link, 'mehsul' => $v['{mehsul}'], 'mebleg' => $v['{mebleg}'],
            'avans' => $v['{avans}'], 'qaliq' => $v['{qaliq}'], 'tarix' => $v['{tarix}'], 'hazir_tarix' => $v['{hazir_tarix}']];
}

/** Meta Cloud API-yə şablon mesajı. [ok, wa_id|xəta] */
function wa_api_send(string $phone, string $template, string $lang, array $params, string $otp = ''): array {
    $cfg = wa_cfg();
    if (!wa_ready()) return [false, 'WhatsApp açarları (WA_TOKEN, WA_PHONE_ID) serverdə təyin olunmayıb.'];
    $tpl = ['name' => $template, 'language' => ['code' => $lang]];
    if ($params) $tpl['components'] = [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => mb_substr(preg_replace('/\s+/u', ' ', (string)$p), 0, 900)], array_values($params))]];
    if ($otp !== '') $tpl['components'][] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $otp]]];   // giriş kodu şablonunun «Copy code» düyməsi
    $body = json_encode(['messaging_product' => 'whatsapp', 'to' => $phone, 'type' => 'template', 'template' => $tpl], JSON_UNESCAPED_UNICODE);
    $ch = curl_init($cfg['base'] . '/' . $cfg['ver'] . '/' . rawurlencode($cfg['phone_id']) . '/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['token'], 'Content-Type: application/json']]);
    $res = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($res === false) return [false, 'Bağlantı xətası: ' . $err];
    $j = json_decode((string)$res, true);
    if ($code >= 200 && $code < 300 && !empty($j['messages'][0]['id'])) return [true, (string)$j['messages'][0]['id']];
    $m = $j['error']['message'] ?? mb_substr((string)$res, 0, 300);
    return [false, 'Meta xətası (' . $code . '): ' . $m];
}

/** Sətri göndərməyə cəhd et (wa_mesaj.id). */
function wa_deliver(mysqli $c, int $mid): array {
    $m = d_one($c, "SELECT * FROM wa_mesaj WHERE id=$mid");
    if (!$m) return [false, 'Mesaj tapılmadı.'];
    $x = json_decode((string)$m['melumat'], true) ?: [];
    [$ok, $r] = wa_api_send((string)$m['telefon'], (string)$m['sablon'], (string)($x['dil'] ?? 'az'), (array)($x['params'] ?? []));
    $st = $c->prepare($ok ? "UPDATE wa_mesaj SET status='gonderildi', wa_id=?, xeta=NULL, cehd=cehd+1, sent_at=NOW(), updated_at=NOW() WHERE id=?" : "UPDATE wa_mesaj SET status='xeta', xeta=?, cehd=cehd+1, updated_at=NOW() WHERE id=?");
    if ($st) { $st->bind_param('si', $r, $mid); $st->execute(); $st->close(); }
    return [$ok, $r];
}

/**
 * Sifariş üçün hadisə mesajı. Aktiv şablon yoxdursa və ya telefon yoxdursa heç nə etmir.
 * $once=true: eyni sifariş+hadisə üçün artıq göndərilib/növbədədirsə təkrar etmir.
 * Qaytarır: [göndərilib?, mesaj].
 */
function wa_notify(mysqli $c, int $oid, string $event, bool $once = true): array {
    if (!isset(wa_events()[$event]) || !wa_ensure($c)) return [false, 'Hadisə tanınmadı.'];
    $t = d_one($c, "SELECT * FROM wa_sablon WHERE hadise='" . $c->real_escape_string($event) . "'");
    if (!$t || !(int)$t['aktiv'] || trim((string)$t['sablon']) === '') return [false, 'Bu hadisə üçün aktiv şablon yoxdur.'];
    $o = d_one($c, "SELECT * FROM sifarisler WHERE id=$oid");
    if (!$o) return [false, 'Sifariş tapılmadı.'];
    $phone = mq_phone((string)($o['telefon'] ?? ''));
    if (strlen($phone) < 11) return [false, 'Müştərinin telefon nömrəsi düzgün deyil.'];
    if ($once && d_one($c, "SELECT id FROM wa_mesaj WHERE sifaris_id=$oid AND hadise='" . $c->real_escape_string($event) . "' AND status IN ('novbede','gonderildi','catdi','oxundu') LIMIT 1")) return [false, 'Bu mesaj artıq göndərilib.'];
    $vars = wa_order_vars($c, $o);
    $params = [];
    foreach (array_filter(array_map('trim', explode(',', (string)$t['parametrler']))) as $k) $params[] = $vars[$k] ?? '';
    $info = json_encode(['dil' => (string)$t['dil'], 'params' => $params], JSON_UNESCAPED_UNICODE);
    $st = $c->prepare("INSERT INTO wa_mesaj (sifaris_id, hadise, telefon, sablon, status, melumat, created_at, updated_at) VALUES (?,?,?,?, 'novbede', ?, NOW(), NOW())");
    if (!$st) return [false, 'Xəta: ' . $c->error];
    $sb = (string)$t['sablon'];
    $st->bind_param('issss', $oid, $event, $phone, $sb, $info); $st->execute(); $mid = (int)$st->insert_id; $st->close();
    return wa_deliver($c, $mid);
}

/**
 * Sifarişin vəziyyətinə görə avtomatik hadisələr (tk_advance-dən sonra çağırılır):
 * hazır (istehsal bitib), yolda (çatdırılma başlayıb), təhvil (hamısı bitib). Hər biri bir dəfə.
 */
function wa_auto_events(mysqli $c, int $oid): void {
    if (!d_table($c, 'wa_sablon') && !wa_ensure($c)) return;
    if (!d_one($c, "SELECT hadise FROM wa_sablon WHERE aktiv=1 AND hadise IN ('hazir','yolda','teslim') LIMIT 1")) return;
    $ts = d_rows($c, "SELECT son, status FROM sifaris_tapshiriq WHERE sifaris_id=$oid");
    if (!$ts) return;
    $nf = array_filter($ts, fn($t) => (int)$t['son'] !== 1); $fin = array_filter($ts, fn($t) => (int)$t['son'] === 1);
    $nfDone = !array_filter($nf, fn($t) => $t['status'] !== 'bitdi');
    $allDone = !array_filter($ts, fn($t) => $t['status'] !== 'bitdi');
    if ($allDone) { wa_notify($c, $oid, 'teslim'); return; }
    if ($fin && array_filter($fin, fn($t) => $t['status'] === 'icrada')) { wa_notify($c, $oid, 'yolda'); return; }
    if ($nfDone && $fin) wa_notify($c, $oid, 'hazir');
}

/** Meta webhook-dan gələn status (sent/delivered/read/failed) */
function wa_apply_status(mysqli $c, string $waId, string $status, string $err = ''): void {
    $map = ['sent' => 'gonderildi', 'delivered' => 'catdi', 'read' => 'oxundu', 'failed' => 'xeta'];
    if (!isset($map[$status]) || $waId === '') return;
    $new = $map[$status];
    $rank = ['novbede' => 0, 'xeta' => 0, 'gonderildi' => 1, 'catdi' => 2, 'oxundu' => 3];
    $cur = d_one($c, "SELECT status FROM wa_mesaj WHERE wa_id='" . $c->real_escape_string($waId) . "' LIMIT 1");
    if (!$cur || ($new !== 'xeta' && ($rank[$cur['status']] ?? 0) >= $rank[$new])) return;
    $st = $c->prepare("UPDATE wa_mesaj SET status=?, xeta=IF(?='', xeta, ?), updated_at=NOW() WHERE wa_id=?");
    if ($st) { $st->bind_param('ssss', $new, $err, $err, $waId); $st->execute(); $st->close(); }
}
