<?php
declare(strict_types=1);
/**
 * skaf_cloud_lib.php - Şkaf Cızım layihələrinin serverdə saxlanması (bütün cihazlar eyni layihələri görür).
 * Sənəd: id = 'settings' və ya 'p_<layihə id>'; data — JSON; updated — tətbiqin dəyişiklik vaxtı (ms);
 * seq — serverdə yazılma anı (mikrosaniyə), cihazlar «bundan sonra dəyişənləri» soruşur.
 * Qayda: daha yeni «updated» qalib gəlir (köhnə yazı rədd olunur, cihaz serverdəkini götürür).
 */

const SKC_MAX_DOC = 4000000;

function skc_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $ok = (bool)$c->query("CREATE TABLE IF NOT EXISTS skaf_bulud (
        doc VARCHAR(80) NOT NULL PRIMARY KEY,
        data MEDIUMTEXT NULL,
        updated BIGINT NOT NULL DEFAULT 0,
        deleted TINYINT NOT NULL DEFAULT 0,
        seq BIGINT NOT NULL DEFAULT 0,
        cihaz VARCHAR(60) NULL,
        saved_at DATETIME NULL,
        KEY idx_seq (seq)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ok;
}

function skc_seq(): int { return (int)round(microtime(true) * 1000000); }

function skc_doc_ok(string $id): bool { return $id === 'settings' || (bool)preg_match('/^p_[A-Za-z0-9_-]{1,60}$/', $id); }

/** $since-dən sonra yazılan sənədlər (0 — hamısı). Silinənlər məlumatsız. */
function skc_list(mysqli $c, int $since): array {
    if (!skc_ensure($c)) return [];
    // eyni anda yazılan sənəd qaçmasın: 5 saniyə üst-üstə düşmə (cihaz «updated» ilə müqayisə edir — təkrar zərərsizdir)
    $from = $since > 0 ? $since - 5000000 : 0;
    $st = $c->prepare('SELECT doc, data, updated, deleted, seq FROM skaf_bulud WHERE seq > ? ORDER BY seq');
    $st->bind_param('i', $from); $st->execute();
    $res = $st->get_result(); $out = [];
    while ($r = $res->fetch_assoc()) {
        $d = ['id' => $r['doc'], 'updated' => (int)$r['updated'], 'deleted' => (bool)$r['deleted'], 'seq' => (int)$r['seq']];
        if (!$r['deleted'] && $r['data'] !== null) $d['data'] = json_decode((string)$r['data'], true);
        $out[] = $d;
    }
    $st->close();
    return $out;
}

/** Sənədləri yaz: yalnız serverdəkindən yeni olanlar. Qaytarır: [yazılanlar, rədd olunanlar, səhvlər]. */
function skc_put(mysqli $c, array $docs, string $dev): array {
    $ok = []; $old = []; $bad = [];
    if (!skc_ensure($c)) return [$ok, $old, ['db']];
    $dev = mb_substr(trim($dev), 0, 60);
    foreach ($docs as $d) {
        if (!is_array($d)) continue;
        $id = (string)($d['id'] ?? ''); $upd = (int)($d['updated'] ?? 0); $del = !empty($d['deleted']);
        if (!skc_doc_ok($id) || $upd <= 0) { $bad[] = $id; continue; }
        $json = null;
        if (!$del) {
            if (!isset($d['data']) || !is_array($d['data'])) { $bad[] = $id; continue; }
            $json = json_encode($d['data'], JSON_UNESCAPED_UNICODE);
            if ($json === false || strlen($json) > SKC_MAX_DOC) { $bad[] = $id; continue; }
        }
        $c->begin_transaction();
        $st = $c->prepare('SELECT updated FROM skaf_bulud WHERE doc = ? FOR UPDATE');
        $st->bind_param('s', $id); $st->execute(); $cur = $st->get_result()->fetch_assoc(); $st->close();
        if ($cur && (int)$cur['updated'] >= $upd) { $c->commit(); $old[] = $id; continue; }
        $seq = skc_seq(); $dl = $del ? 1 : 0;
        $st = $c->prepare('INSERT INTO skaf_bulud (doc, data, updated, deleted, seq, cihaz, saved_at) VALUES (?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE data = VALUES(data), updated = VALUES(updated), deleted = VALUES(deleted), seq = VALUES(seq), cihaz = VALUES(cihaz), saved_at = NOW()');
        $st->bind_param('ssiiis', $id, $json, $upd, $dl, $seq, $dev);
        $w = $st->execute(); $st->close();
        if ($w) { $c->commit(); $ok[] = $id; } else { $c->rollback(); $bad[] = $id; }
    }
    return [$ok, $old, $bad];
}
