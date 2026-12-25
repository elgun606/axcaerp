<?php
/**
 * Telegram borc/ödəniş bildirişləri: yeni ödəniş və ya sürücü hərəkəti olanda admin söhbətinə qısa mesaj.
 * Cron (hər 5 dəqiqə): php cron_bildiris.php. İlk işə düşmədə yalnız "indiki son id" qeyd olunur, köhnə hərəkətlər göndərilmir.
 */
require_once __DIR__ . '/asist_lib.php';
require_once __DIR__ . '/tg_lib.php';

function bd_ensure(mysqli $c): void {
    $c->query("CREATE TABLE IF NOT EXISTS tg_bildiris_izi (src VARCHAR(40) PRIMARY KEY, son_id BIGINT NOT NULL DEFAULT 0, updated_at DATETIME NULL) DEFAULT CHARSET=utf8mb4");
}
function bd_get(mysqli $c, string $src): ?int {
    $r = d_one($c, "SELECT son_id FROM tg_bildiris_izi WHERE src='" . $c->real_escape_string($src) . "'");
    return $r ? (int)$r['son_id'] : null;
}
function bd_set(mysqli $c, string $src, int $id): void {
    $c->query("INSERT INTO tg_bildiris_izi (src, son_id, updated_at) VALUES ('" . $c->real_escape_string($src) . "', $id, NOW()) ON DUPLICATE KEY UPDATE son_id=$id, updated_at=NOW()");
}
/** Sifarişin qalıq borcu və müştərinin (eyni telefon) ümumi borcu. */
function bd_debt(mysqli $c, int $orderId): array {
    $o = d_one($c, "SELECT telefon FROM sifarisler WHERE id=$orderId") ?: [];
    $one = as_debt_sql($c, 1, "AND s.id=$orderId");
    $q = (float)($one[0]['qaliq'] ?? 0);
    $tel = preg_replace('/\D/', '', (string)($o['telefon'] ?? ''));
    $total = $q;
    if (strlen($tel) >= 9) {
        $like = $c->real_escape_string(substr($tel, -9));
        $rows = as_debt_sql($c, 200, "AND REPLACE(REPLACE(REPLACE(s.telefon,' ',''),'+',''),'-','') LIKE '%$like'");
        $total = array_sum(array_map(fn($r) => (float)$r['qaliq'], $rows));
    }
    return ['order' => $q, 'customer' => $total];
}
/** Yeni hərəkətlərin mesajları (siyahı). Hər çağırışda izi irəli çəkir. */
function bd_messages(mysqli $c): array {
    bd_ensure($c); $out = [];
    require_once __DIR__ . '/alis_lib.php'; $bu = (int)date('Ymd'); $gun = al_gec_gun($c);
    if ((int)date('G') >= 9 && $gun > 0 && (int)bd_get($c, 'anbar_gec') !== $bu) {   // gündə bir dəfə: gecikən alışlar və təsdiq gözləyənlər
        an_ensure($c); bd_set($c, 'anbar_gec', $bu); $L = d_rows($c, AL_SEL . "WHERE a.status='yolda' AND a.sened<>'' AND a.tarix<=DATE_SUB(CURDATE(), INTERVAL $gun DAY) ORDER BY a.tarix LIMIT 200");
        if ($L) $out[] = '⏰ Gecikən mallar: ' . count($L) . "\n" . implode("\n", array_map(fn($r) => '• ' . al_name($r) . ' — ' . an_fmt((float)$r['qaliq']) . ' ' . an_vahid((string)$r['vahid']) . ', ' . (trim((string)$r['tedarikci']) ?: 'təchizatçı yazılmayıb') . ', ' . date('d.m', strtotime((string)$r['tarix'])) . ' (' . al_gec($r, $gun) . ' gün)', array_slice($L, 0, 20))) . (count($L) > 20 ? "\n…" : '');
        if ($n = iz_say($c)) $out[] = "🔔 Anbarda $n əməliyyat təsdiqinizi gözləyir.";
    }
    $pc = st_pc($c);
    if ($pc['ok']) {
        $last = bd_get($c, 'odenis');
        if ($last === null) { bd_set($c, 'odenis', (int)(d_one($c, 'SELECT COALESCE(MAX(id),0) m FROM satis_odenisleri')['m'] ?? 0)); }
        else {
            foreach (d_rows($c, "SELECT p.id, p.satis_id, p.`" . $pc['am'] . "` AS mebleg FROM satis_odenisleri p WHERE p.satis_type='sifaris' AND p.id > $last ORDER BY p.id LIMIT 50") as $p) {
                $ord = d_one($c, 'SELECT sifaris_id, musteri_adi FROM sifarisler WHERE id=' . (int)$p['satis_id']) ?: [];
                $d = bd_debt($c, (int)$p['satis_id']);
                $out[] = 'Ödəniş: ' . ($ord['sifaris_id'] ?? $p['satis_id']) . ' (' . ($ord['musteri_adi'] ?? '') . ') — ' . as_money((float)$p['mebleg']) . " AZN.\nSifarişin qalığı: " . as_money($d['order']) . " AZN. Müştərinin ümumi borcu: " . as_money($d['customer']) . ' AZN.';
                $last = (int)$p['id'];
            }
            bd_set($c, 'odenis', $last);
        }
    }
    if (d_table($c, 'surucu_hesab')) {
        $last = bd_get($c, 'surucu');
        if ($last === null) { bd_set($c, 'surucu', (int)(d_one($c, 'SELECT COALESCE(MAX(id),0) m FROM surucu_hesab')['m'] ?? 0)); }
        else {
            $T = sc_types();
            foreach (d_rows($c, "SELECT h.id, h.surucu_id, h.nov, h.mebleg, s.ad FROM surucu_hesab h LEFT JOIN surucular s ON s.id=h.surucu_id WHERE h.silindi=0 AND h.id > $last ORDER BY h.id LIMIT 50") as $h) {
                $bal = sc_balances($c); [$tx] = sc_bal_text((float)($bal[(int)$h['surucu_id']]['bal'] ?? 0));
                $lbl = $T[(string)$h['nov']][0] ?? (string)$h['nov'];
                $out[] = 'Sürücü: ' . ($h['ad'] ?? '') . " — $lbl, " . as_money((float)$h['mebleg']) . " AZN.\nHazırkı: $tx";
                $last = (int)$h['id'];
            }
            bd_set($c, 'surucu', $last);
        }
    }
    return $out;
}
