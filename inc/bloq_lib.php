<?php
/**
 * axca.az bloqu: yazılar saytın bazasındadır, ERP onları saytın api/blog.php-si ilə idarə edir (X-Skaf-Key = SKAF_API_KEY = saytdakı ERP_KEY).
 * AI ilə məqalə: Claude (AI_API_KEY) mövzu və açar sözə görə SEO məqaləsi yazır (JSON), redaktora doldurulur — dərc etməzdən əvvəl oxunur.
 */
require_once __DIR__ . '/sayt_render_lib.php';
require_once __DIR__ . '/chat_lib.php';

function bl_api(string $a, ?array $body = null, array $q = [], int $timeout = 30): array {
    $u = sr_site() . '/api/blog.php?' . http_build_query(array_merge(['a' => $a], $q));
    $ch = curl_init($u);
    $h = ['X-Skaf-Key: ' . ar_cfg('SKAF_API_KEY'), 'Accept: application/json'];
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8];
    if ($body !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); $h[] = 'Content-Type: application/json'; }
    $o[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $o);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$r, true);
    return is_array($j) ? $j : ['ok' => false, 'msg' => 'Sayt cavab vermədi (HTTP ' . $code . ')'];
}

/** AI ilə məqalə: $t = mövzu, $kw = əsas açar söz, $cat = kateqoriya id, $notes = əlavə qeyd. $ctx = ['cats' => [id => ad], 'posts' => [[title, url]]] */
function bl_ai(string $t, string $kw, string $cat, string $notes, array $ctx): array {
    $cfg = ai_cfg(); if ($cfg['key'] === '') return ['ok' => false, 'msg' => 'Serverdə AI açarı yoxdur (AI_API_KEY).'];
    $cats = ''; foreach ((array)($ctx['cats'] ?? []) as $id => $ad) $cats .= "- $ad: /kateqoriya/$id\n";
    $posts = ''; foreach (array_slice((array)($ctx['posts'] ?? []), 0, 30) as $p) $posts .= '- ' . $p[0] . ': ' . $p[1] . "\n";
    $sys = "Sən axca.az saytı üçün Azərbaycan dilində SEO məqalələri yazan redaktorsan. axca.az — Bakıda ölçüyə görə mebel (qarderob, kupe, mətbəx, dəhliz dolabı, komod, kitab rəfi, trümo və s.) istehsal edən Axça Mebel-in saytıdır: müştəri saytda ölçünü yazır, rəngi seçir, mebeli 3D-də görür və qiyməti dərhal öyrənir. Ölçü xidməti pulsuzdur, istehsal adətən 7–15 iş günü çəkir, gövdə 18 mm LDSP-dən, kənarlar PVC kromka ilə, ödəniş nağd və ya kartla.\n"
        . "Qaydalar:\n- Dil: təbii, səlis Azərbaycan dili (latın əlifbası, ə, ı, ö, ü, ğ, ş, ç hərfləri düzgün). Rus və türk sözlərindən qaçın.\n"
        . "- Oxucuya real fayda: konkret ölçülər, rəqəmlər, addımlar, siyahılar. Su, təkrarlar və boş reklam olmasın. Şirkət haqqında yalnız yuxarıdakı faktları işlət, qiymət rəqəmi uydurma.\n"
        . "- Əsas açar söz başlıqda, seo_title-da, seo_desc-də, ilk abzasda və bir H2-də təbii şəkildə keçsin; sinonimlərdən də istifadə et.\n"
        . "- body_html: yalnız <p>, <h2>, <h3>, <ul>, <ol>, <li>, <strong>, <em>, <a href>, <table>, <thead>, <tbody>, <tr>, <th>, <td>, <blockquote> teqləri. H1 yazma (başlıq ayrıca). 900–1400 söz, 5–8 H2 bölmə, sonda saytda dizayn etməyə çağıran qısa bölmə.\n"
        . "- 2–4 daxili link qoy: aşağıdakı kateqoriya ünvanlarından (mövzuya uyğun olanlar) və uyğun gələrsə mövcud yazılardan. Yalnız verilən ünvanları işlət, xarici link qoyma.\n"
        . "- seo_title: 45–60 simvol. seo_desc: 130–158 simvol, fayda və çağırış olsun. slug: latın hərfləri, tire ilə, 3–7 söz (ə→e, ı→i, ö→o, ü→u, ğ→g, ş→s, ç→c). excerpt: 1–2 cümlə. tags: 2–5 qısa teq. faq: mövzuya aid 3–5 sual-cavab (cavab 1–3 cümlə).\n"
        . "Kateqoriya səhifələri:\n" . $cats . ($posts !== '' ? "Mövcud bloq yazıları (təkrarlama, uyğun gələrsə link ver):\n" . $posts : '');
    $user = "Mövzu: " . mb_substr($t, 0, 300) . "\nƏsas açar söz: " . mb_substr($kw !== '' ? $kw : $t, 0, 120)
        . ($cat !== '' && isset($ctx['cats'][$cat]) ? "\nƏsas kateqoriya: " . $ctx['cats'][$cat] . " (/kateqoriya/$cat)" : '')
        . ($notes !== '' ? "\nƏlavə qeyd (məlumat kimi nəzərə al): " . mb_substr($notes, 0, 1500) : '');
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'seo_title', 'seo_desc', 'slug', 'excerpt', 'body_html', 'tags', 'faq'], 'properties' => [
        'title' => ['type' => 'string'], 'seo_title' => ['type' => 'string'], 'seo_desc' => ['type' => 'string'], 'slug' => ['type' => 'string'], 'excerpt' => ['type' => 'string'], 'body_html' => ['type' => 'string'],
        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        'faq' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['q', 'a'], 'properties' => ['q' => ['type' => 'string'], 'a' => ['type' => 'string']]]]]];
    $model = ar_cfg('AI_BLOG_MODEL', 'claude-opus-5-5');
    $body = json_encode(['model' => $model, 'max_tokens' => 12000, 'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]], 'fallbacks' => 'default',
        'system' => $sys, 'messages' => [['role' => 'user', 'content' => $user]]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    @set_time_limit(300);
    $ch = curl_init($cfg['base'] . '/v1/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 280, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $cfg['key'], 'anthropic-version: 2023-06-01', 'anthropic-beta: server-side-fallback-2026-07-01']]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$r, true);
    if ($r === false || $code < 200 || $code >= 300 || !is_array($j)) {
        error_log('bl_ai HTTP ' . $code . ' ' . substr((string)$r, 0, 300));
        $m = is_array($j) ? (string)($j['error']['message'] ?? '') : '';
        return ['ok' => false, 'msg' => 'Claude cavab vermədi' . ($code ? ' (HTTP ' . $code . ($m !== '' ? ': ' . mb_substr($m, 0, 160) : '') . ')' : ' (vaxt bitdi)') . '.'];
    }
    if (($j['stop_reason'] ?? '') === 'refusal') return ['ok' => false, 'msg' => 'Claude bu mövzuda yazmadı.'];
    if (($j['stop_reason'] ?? '') === 'max_tokens') return ['ok' => false, 'msg' => 'Məqalə çox uzun alındı — mövzunu daraldıb yenidən yoxlayın.'];
    $txt = ''; foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $txt .= (string)$b['text'];
    $o = json_decode($txt, true);
    if (!is_array($o) || empty($o['title']) || empty($o['body_html'])) return ['ok' => false, 'msg' => 'Claude-un cavabı oxunmadı.'];
    return ['ok' => true, 'post' => ['title' => (string)$o['title'], 'seo_title' => (string)$o['seo_title'], 'seo_desc' => (string)$o['seo_desc'], 'slug' => (string)$o['slug'],
        'excerpt' => (string)$o['excerpt'], 'body' => (string)$o['body_html'], 'tags' => implode(', ', array_map('strval', (array)$o['tags'])),
        'faq' => array_values(array_filter(array_map(fn($x) => ['q' => (string)($x['q'] ?? ''), 'a' => (string)($x['a'] ?? '')], (array)$o['faq']), fn($x) => $x['q'] !== '' && $x['a'] !== ''))]];
}
