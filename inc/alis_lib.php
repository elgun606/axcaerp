<?php
declare(strict_types=1);
/**
 * inc/alis_lib.php - alışın yolu: alış yazılır (yolda) → QR etiketlər çap olunur → mal gələndə skanla qəbul → anbar və ya ustanovka.
 *
 * anbar_alis: hər sətir bir mal. sened — alış (qaimə) nömrəsi, teyinat — 'anbar' | 'ust', sifaris_id — ustanovkanın sifarişi, etiket_at — etiket çap olunub.
 * anbar_qebul: hər qəbul ayrıca yazılır (kim, nə vaxt, neçə, hara) — səhv qəbul buradan geri alınır.
 * Ustanovka malı anbar qalığını artırmır: tarixçədə giriş və sifarişə çıxış yazılır, sifarişin material siyahısına düşür.
 */
require_once __DIR__ . '/anbar_lib.php';
require_once __DIR__ . '/izn_lib.php';

function al_no(): string { return 'A' . date('ymdHis') . random_int(100, 999); }

/** «1234 · Müştəri» və ya «1234» → sifarişin id-si; boşdursa 0, tapılmasa −1 */
function al_order(mysqli $c, string $t): int {
    $t = trim($t); if ($t === '') return 0; $k = trim(explode(' · ', $t)[0]); $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
    $r = d_one($c, "SELECT id FROM sifarisler WHERE sifaris_id='" . $c->real_escape_string($k) . "'$del ORDER BY id DESC LIMIT 1"); return $r ? (int)$r['id'] : -1;
}
/** Seçim siyahısı üçün son sifarişlər: ['1234 · Müştəri', …] */
function al_orders(mysqli $c): array {
    $w = (d_col($c, 'sifarisler', 'deleted_at') ? ' AND deleted_at IS NULL' : '') . (d_col($c, 'sifarisler', 'arxiv') ? ' AND arxiv=0' : '');
    return array_map(fn($r) => trim((string)$r['sifaris_id']) . (trim((string)$r['musteri_adi']) !== '' ? ' · ' . trim((string)$r['musteri_adi']) : ''), d_rows($c, "SELECT sifaris_id, musteri_adi FROM sifarisler WHERE COALESCE(sifaris_id,'')<>''$w ORDER BY id DESC LIMIT 400"));
}
/** Formadan gələn təyinat: [xəta|'', 'anbar'|'ust', sifariş id] */
function al_dest(mysqli $c, string $hara, string $sif): array {
    if ($hara !== 'ust') return ['', 'anbar', 0]; $o = al_order($c, $sif); return $o < 0 ? ['«' . trim($sif) . '» sifarişi tapılmadı. Siyahıdan seçin və ya boş saxlayın.', 'ust', 0] : ['', 'ust', $o];
}

/** Alışın bir sətri (yolda). «Sifariş verildi» qeydi varsa, o qeyd bu alışa keçir — mal iki dəfə yolda görünmür. */
function al_line(mysqli $c, string $sen, int $mid, float $q, float $f, string $ted, string $tarix, string $yer, int $oid, int $uid): int {
    $left = $q;
    foreach (d_rows($c, "SELECT id, miqdar, geldi FROM anbar_alis WHERE material_id=$mid AND status='yolda' AND sened='' ORDER BY id") as $o) {
        if ($left <= 0) break; $r = round((float)$o['miqdar'] - (float)$o['geldi'], 3); $t = min($r, $left); $left = round($left - $t, 3); $id = (int)$o['id'];
        if ($t < $r) $c->query("UPDATE anbar_alis SET miqdar=miqdar-$t WHERE id=$id"); else $c->query("UPDATE anbar_alis SET miqdar=geldi, status=IF(geldi>0,'alindi','legv'), qeyd='Alışa keçdi: $sen', closed_at=NOW() WHERE id=$id");
    }
    $u = $uid > 0 ? $uid : null; $o = $oid > 0 ? $oid : null;
    $st = $c->prepare("INSERT INTO anbar_alis (material_id, miqdar, geldi, status, qeyd, user_id, created_at, vahid_qiymet, tedarikci, tarix, sened, teyinat, sifaris_id) VALUES (?, ?, 0, 'yolda', 'Alış', ?, NOW(), ?, ?, ?, ?, ?, ?)");
    $st->bind_param('ididssssi', $mid, $q, $u, $f, $ted, $tarix, $sen, $yer, $o); $st->execute(); $id = (int)$st->insert_id; $st->close(); return $id;
}

/** Sifarişin sərfinə yaz: gözləyən tələbi bağlayır, çoxu və ya yenisi üçün siyahını artırır. Qaytarır [sətir id, artırılan say] */
function al_sif_ver(mysqli $c, int $oid, int $mid, float $q, string $qeyd): array {
    $l = d_one($c, "SELECT id, miqdar, verilen FROM sifaris_aksesuar WHERE sifaris_id=$oid AND material_id=$mid AND status='gozleyir' ORDER BY id LIMIT 1 FOR UPDATE");
    if ($l) { $id = (int)$l['id']; $art = max(0, round((float)$l['verilen'] + $q - (float)$l['miqdar'], 3)); $c->query("UPDATE sifaris_aksesuar SET verilen=verilen+$q, miqdar=miqdar+$art, status=IF(verilen>=miqdar-0.0005,'anbar','gozleyir') WHERE id=$id"); return [$id, (float)$art]; }
    $c->query("INSERT INTO sifaris_aksesuar (sifaris_id, material_id, miqdar, verilen, qeyd, status) VALUES ($oid, $mid, $q, $q, '" . $c->real_escape_string($qeyd) . "', 'anbar')"); return [(int)$c->insert_id, $q];
}
/** Sərfdən geri götür: verilən $q azalır, lazım olan say isə $art qədər (qalan hissə yenidən tələb olur). */
function al_sif_geri(mysqli $c, int $oid, int $mid, float $q, float $art): void {
    foreach (d_rows($c, "SELECT id, miqdar, verilen FROM sifaris_aksesuar WHERE sifaris_id=$oid AND material_id=$mid AND verilen>0 ORDER BY id DESC FOR UPDATE") as $l) {
        if ($q <= .0005) return; $id = (int)$l['id']; $t = min($q, round((float)$l['verilen'], 3)); $x = min($art, $t); $q = round($q - $t, 3); $art = round($art - $x, 3);
        if ((float)$l['miqdar'] - $x <= .0005) $c->query("DELETE FROM sifaris_aksesuar WHERE id=$id"); else $c->query("UPDATE sifaris_aksesuar SET miqdar=miqdar-$x, verilen=verilen-$t, status=IF(verilen>=miqdar-0.0005,'anbar','gozleyir') WHERE id=$id");
    }
}

/** Alışın pulunu fərqə görə düzəlt: qaimənin cəmi və ya xərcə/nisyəyə yazılmış məbləğ. $pul='qal' — toxunma. */
function al_pul(mysqli $c, array $a, float $d, string $pul = ''): string {
    $d = round($d, 2); if (abs($d) < .005 || $pul === 'qal') return ''; $z = fn($v) => number_format($v, 2, '.', ' ') . ' ₼';
    if ((int)$a['qaime_id'] > 0) { $c->query("UPDATE qaime SET cem=GREATEST(0,cem+($d)) WHERE id=" . (int)$a['qaime_id'] . ' AND cem IS NOT NULL'); return $c->affected_rows > 0 ? ' Qaimənin məbləği ' . ($d > 0 ? '+' : '−') . $z(abs($d)) . '.' : ''; }
    $x = (int)$a['xerc_id'] > 0 ? d_one($c, 'SELECT * FROM gunluk_xercler WHERE id=' . (int)$a['xerc_id'] . ' FOR UPDATE') : ((string)$a['sened'] !== '' && d_table($c, 'gunluk_xercler') ? d_one($c, "SELECT * FROM gunluk_xercler WHERE qeyd LIKE 'Anbar alışı " . $c->real_escape_string((string)$a['sened']) . "%' LIMIT 1 FOR UPDATE") : null); if (!$x) return '';
    $n = max(0, round((float)$x['mebleg'] + $d, 2)); $o = (float)($x['nisye_odenen'] ?? 0); $id = (int)$x['id'];
    if ($n < .005 && $o < .005) $c->query("DELETE FROM gunluk_xercler WHERE id=$id"); else $c->query("UPDATE gunluk_xercler SET mebleg=$n WHERE id=$id");
    return ((int)$x['is_nisye'] ? ' Nisyə borcu' : ' Xərc') . ': ' . $z((float)$x['mebleg']) . ' → ' . $z($n) . '.' . ((int)$x['is_nisye'] && $o > $n + .005 ? ' Artıq ödənilmiş ' . $z($o - $n) . ' təchizatçıdan geri alınmalıdır.' : '');
}

/** Bir sətrin qəbulu — əməliyyatın (transaction) içində çağırılır, xəta olsa istisna atır. */
function al_take(mysqli $c, int $id, float $q, string $yer, int $oid, int $uid): string {
    $a = d_one($c, "SELECT a.*, m.ad, m.vahid FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.id=$id FOR UPDATE"); if (!$a) throw new RuntimeException('Alış sətri tapılmadı.');
    $ad = (string)$a['ad']; if ($a['status'] !== 'yolda') throw new RuntimeException($ad . ': bu mal artıq qəbul olunub və ya ləğv edilib.');
    $rest = round((float)$a['miqdar'] - (float)$a['geldi'], 3); $q = round($q, 3);
    if ($q <= 0) throw new RuntimeException($ad . ': gələn sayı yazın.'); if ($q > $rest + .0005) throw new RuntimeException($ad . ': gözlənilən ' . an_fmt($rest) . ', siz ' . an_fmt($q) . ' yazdınız.');
    $c->query("UPDATE anbar_alis SET geldi=geldi+$q, status=IF(geldi>=miqdar-0.0005,'alindi','yolda'), closed_at=IF(geldi>=miqdar-0.0005,NOW(),NULL) WHERE id=$id AND status='yolda' AND geldi+$q<=miqdar+0.0005"); if ($c->affected_rows < 1) throw new RuntimeException('Mal bu an başqası tərəfindən qəbul olunub.');
    $mid = (int)$a['material_id']; $aks = 0; $art = 0.0; $ted = trim((string)$a['tedarikci']); $f = (float)$a['vahid_qiymet'];
    an_hist($c, $mid, 'alinma', $q, $yer === 'ust' && $oid > 0 ? $oid : null, $uid, 'Alış' . ($ted !== '' ? ': ' . $ted : '') . ($f > 0 ? ' · ' . an_fmt($q) . ' × ' . rtrim(rtrim(number_format($f, 4, '.', ''), '0'), '.') . ' ₼' : '') . ($yer === 'ust' ? ' · ustanovkaya' : ''));
    if ($yer !== 'ust') $c->query("UPDATE materiallar SET stok_say=stok_say+$q WHERE id=$mid");
    else {
        an_hist($c, $mid, 'istifade', $q, $oid > 0 ? $oid : null, $uid, 'Birbaşa ustanovkaya');
        if ($oid > 0) {
            [$aks, $art] = al_sif_ver($c, $oid, $mid, $q, 'Ustanovka üçün alınıb');
        }
    }
    $y = $yer === 'ust' ? 'ust' : 'anbar';
    if (!$c->query("INSERT INTO anbar_qebul (alis_id, material_id, miqdar, teyinat, sifaris_id, aks_id, artim, user_id, tarix) VALUES ($id, $mid, $q, '$y', " . ($y === 'ust' && $oid > 0 ? $oid : 'NULL') . ", $aks, $art, " . ($uid > 0 ? $uid : 'NULL') . ', NOW())')) throw new RuntimeException('Qəbul yazılmadı.');
    return $ad . ': ' . an_fmt($q) . ' ' . an_vahid((string)$a['vahid']) . ($y === 'ust' ? ' ustanovkaya verildi' : ' anbara daxil oldu') . ($q < $rest - .0005 ? ', ' . an_fmt(round($rest - $q, 3)) . ' hələ gözlənilir' : '') . '.';
}
function al_tx(mysqli $c, callable $f): array { require_once __DIR__ . '/usta_lib.php'; us_ensure($c); iz_ensure($c); $c->begin_transaction(); try { $m = $f(); $c->commit(); return [true, (string)$m]; } catch (Throwable $e) { $c->rollback(); return [false, $e->getMessage()]; } }
function al_receive(mysqli $c, int $id, float $q, string $yer, int $oid, int $uid, int $usta = 0, bool $artiq = false): array {
    $r = al_tx($c, function () use ($c, $id, $q, $yer, $oid, $uid, $artiq) {
        $x = ''; if ($artiq) { $a = d_one($c, "SELECT * FROM anbar_alis WHERE id=$id FOR UPDATE"); if (!$a || $a['status'] === 'legv' || $q <= 0) throw new RuntimeException('Alış sətri tapılmadı.'); $rest = $a['status'] === 'yolda' ? max(0, round((float)$a['miqdar'] - (float)$a['geldi'], 3)) : 0; if ($rest > 0) throw new RuntimeException('Əvvəl gözlənilən ' . an_fmt($rest) . ' ədədi qəbul edin.');
            $q = round($q, 3); $c->query("UPDATE anbar_alis SET miqdar=geldi+$q, status='yolda' WHERE id=$id"); $x = al_pul($c, $a, $q * (float)$a['vahid_qiymet']); al_xerc_say($c, $id); }
        return al_take($c, $id, $q, $yer, $oid, $uid) . ($artiq ? ' Artıq gələn mal alışa əlavə olundu.' : '') . $x;
    });
    if ($r[0] && $yer === 'ust' && $usta > 0) { require_once __DIR__ . '/usta_lib.php'; $m = (int)(d_one($c, "SELECT material_id m FROM anbar_alis WHERE id=$id")['m'] ?? 0); $v = us_ver($c, $usta, $oid, [[$m, $q]], $uid); $r[1] .= ' ' . ($v[0] ? 'Usta: ' . iz_ad($c, $usta) . '.' : 'Ustaya yazılmadı: ' . $v[1]); }
    return $r;
}
/** Qəbul səhifələri üçün: çox gəlibsə soruşur, icazə yoxdursa artıq hissə təsdiqə gedir. Qaytarır [ok, mesaj, artıq say (soruşmaq üçün)] */
function al_qebul(mysqli $c, int $id, float $q, string $yer, int $oid, int $usta, bool $artiq, int $uid): array {
    an_ensure($c); $a = d_one($c, "SELECT a.*, m.ad, m.olcu FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.id=$id"); if (!$a || $a['status'] !== 'yolda') return [false, 'Bu mal artıq qəbul olunub və ya ləğv edilib.', 0];
    $q = round($q, 3); $rest = round((float)$a['miqdar'] - (float)$a['geldi'], 3); $ex = round($q - $rest, 3); $ad = al_name($a); $d = ['id' => $id, 'yer' => $yer, 'oid' => $oid, 'usta' => $usta];
    if ($ex > .0005 && !$artiq) return [false, $ad . ': ' . an_fmt($rest) . ' gözlənilirdi, ' . an_fmt($q) . ' yazdınız. ' . an_fmt($ex) . ' artıq gəlib, yazılsın?', $ex];
    $r = iz_do($c, 'qebul', $d + ['q' => min($q, $rest)], 'Qəbul: ' . $ad . ', ' . an_fmt(min($q, $rest)) . ($yer === 'ust' ? ' (ustanovkaya)' : ' (anbara)'), $uid, (string)$a['sened']); if (!$r[0] || $ex <= .0005) return [$r[0], $r[1], 0];
    $x = iz_do($c, 'artiq', $d + ['q' => $ex], $ad . ': yazılandan ' . an_fmt($ex) . ' artıq gəlib', $uid, (string)$a['sened']); return [$x[0], $r[1] . ' ' . $x[1], 0];
}
/** Alışın sətrini düzəlt: say və qiymət. Pul fərqi xərcə/qaiməyə keçir. */
function al_edit(mysqli $c, int $id, float $q, float $f, string $pul = ''): array { return al_tx($c, fn() => al_edit_1($c, $id, $q, $f, $pul)); }
/** «Xərclər»dən yazılmış malın sayı düzəldi: gözlənilirsə alış, artıq anbardadırsa qalıq da fərqə görə dəyişir. */
function al_xerc_edit(mysqli $c, int $id, float $q, float $f, int $uid): array {
    return al_tx($c, function () use ($c, $id, $q, $f, $uid) {
        $a = d_one($c, "SELECT * FROM anbar_alis WHERE id=$id FOR UPDATE"); $g = (float)$a['geldi']; $d = round($q - $g, 3); $m = (int)$a['material_id'];
        if ($a['status'] === 'alindi' && $d < -.0005) {
            $x = -$d; $c->query("UPDATE materiallar SET stok_say=stok_say-$x WHERE id=$m AND stok_say>=$x"); if ($c->affected_rows < 1) throw new RuntimeException('bu maldan artıq istifadə olunub, qalıq azaldılmadı.'); an_hist($c, $m, 'istifade', $x, null, $uid, 'Xərc düzəlişi');
            $c->query("UPDATE anbar_alis SET geldi=$q WHERE id=$id"); foreach (d_rows($c, "SELECT id, miqdar FROM anbar_qebul WHERE alis_id=$id AND geri_at IS NULL ORDER BY id DESC") as $e) { if ($x <= .0005) break; $t = min($x, (float)$e['miqdar']); $x = round($x - $t, 3); $c->query('UPDATE anbar_qebul SET ' . ($t >= (float)$e['miqdar'] - .0005 ? 'geri_at=NOW()' : "miqdar=miqdar-$t") . ' WHERE id=' . (int)$e['id']); }
        }
        $r = al_edit_1($c, $id, $q, $f, 'qal'); return $a['status'] === 'alindi' && $d > .0005 ? al_take($c, $id, $d, 'anbar', 0, $uid) : $r;
    });
}
function al_edit_1(mysqli $c, int $id, float $q, float $f, string $pul): string {
    $a = d_one($c, "SELECT a.*, m.ad, m.olcu FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.id=$id AND a.status<>'legv' FOR UPDATE"); if (!$a) throw new RuntimeException('Alış sətri tapılmadı.'); $q = round($q, 3); $f = round($f, 4); $g = (float)$a['geldi'];
        if ($q <= 0 || $f < 0) throw new RuntimeException('Sayı və qiyməti düzgün yazın.'); if ($q < $g - .0005) throw new RuntimeException('Artıq ' . an_fmt($g) . ' qəbul olunub. Əvvəl qəbulu geri alın, sonra sayı azaldın.');
        $x = al_pul($c, $a, round($q * $f, 2) - round((float)$a['miqdar'] * (float)$a['vahid_qiymet'], 2), $pul); $s = $g >= $q - .0005 ? 'alindi' : 'yolda';
        $c->query("UPDATE anbar_alis SET miqdar=$q, vahid_qiymet=$f, status='$s', closed_at=" . ($s === 'alindi' ? 'COALESCE(closed_at,NOW())' : 'NULL') . ((float)$a['miqdar'] != $q ? ', etiket_at=NULL' : '') . " WHERE id=$id"); if ($f > 0) $c->query("UPDATE materiallar SET vahid_qiymet=$f WHERE id=" . (int)$a['material_id']);
        al_xerc_say($c, $id); return al_name($a) . ': ' . an_fmt($q) . ' × ' . rtrim(rtrim(number_format($f, 4, '.', ''), '0'), '.') . ' ₼ yazıldı.' . $x;
}
/** Xərclərdən yazılmış sətrin sayını xərcin öz sətrində də yenilə */
function al_xerc_say(mysqli $c, int $id): void { if (d_table($c, 'gunluk_xercler') && d_col($c, 'gunluk_xercler', 'miqdar')) $c->query("UPDATE gunluk_xercler g JOIN anbar_alis a ON a.xerc_id=g.id SET g.miqdar=a.miqdar WHERE a.id=$id AND a.qeyd LIKE 'Xərc%' AND a.status<>'legv'"); }
/** Alışın qalan bütün mallarını yazıldığı yerə qəbul et */
function al_receive_all(mysqli $c, string $sen, int $uid): array {
    return al_tx($c, function () use ($c, $sen, $uid) {
        $L = d_rows($c, "SELECT id, miqdar-geldi r, teyinat, sifaris_id FROM anbar_alis WHERE sened='" . $c->real_escape_string($sen) . "' AND status='yolda' ORDER BY id"); if (!$L) throw new RuntimeException('Gözlənilən mal qalmayıb.'); $n = ['anbar' => 0, 'ust' => 0];
        foreach ($L as $r) { al_take($c, (int)$r['id'], (float)$r['r'], (string)$r['teyinat'], (int)$r['sifaris_id'], $uid); $n[$r['teyinat'] === 'ust' ? 'ust' : 'anbar']++; }
        return implode(', ', array_filter([$n['anbar'] ? $n['anbar'] . ' mal anbara daxil oldu' : '', $n['ust'] ? $n['ust'] . ' mal ustanovkaya verildi' : ''])) . '.';
    });
}
/** Səhv qəbulu geri al: mal yenidən «gözlənilir» olur. */
function al_undo(mysqli $c, int $qid, int $uid): array {
    return al_tx($c, function () use ($c, $qid, $uid) {
        $e = d_one($c, "SELECT * FROM anbar_qebul WHERE id=$qid AND geri_at IS NULL FOR UPDATE"); if (!$e) throw new RuntimeException('Bu qəbul artıq geri alınıb.');
        $mid = (int)$e['material_id']; $q = round((float)$e['miqdar'], 3); $oid = (int)$e['sifaris_id']; $a = (int)$e['alis_id'];
        if (!d_one($c, "SELECT id FROM anbar_alis WHERE id=$a FOR UPDATE")) throw new RuntimeException('Alış sətri tapılmadı.');
        if ($e['teyinat'] === 'ust') { require_once __DIR__ . '/usta_lib.php'; if (us_hazir($c, $oid, $mid) < $q - .0005) throw new RuntimeException('Bu mal artıq ustaya verilib. Əvvəl ustadan geri götürün.'); }
        if ($e['teyinat'] !== 'ust') { $c->query("UPDATE materiallar SET stok_say=stok_say-$q WHERE id=$mid AND stok_say>=$q"); if ($c->affected_rows < 1) throw new RuntimeException('Bu mal artıq istifadə olunub: anbarda ' . an_fmt((float)(d_one($c, "SELECT stok_say s FROM materiallar WHERE id=$mid")['s'] ?? 0)) . ' qalıb.'); }
        else {
            an_hist($c, $mid, 'alinma', $q, $oid ?: null, $uid, 'Ustanovkadan geri alındı');
            if ($oid > 0) al_sif_geri($c, $oid, $mid, $q, (float)$e['artim']);
        }
        an_hist($c, $mid, 'istifade', $q, $oid ?: null, $uid, 'Qəbul geri alındı');
        $c->query("UPDATE anbar_alis SET geldi=GREATEST(0,geldi-$q), status='yolda', closed_at=NULL WHERE id=$a"); $c->query("UPDATE anbar_qebul SET geri_at=NOW() WHERE id=$qid"); return 'Qəbul geri alındı, mal yenidən gözlənilir.';
    });
}
/** Qalan hissə gəlməyəcək: heç gəlməyibsə ləğv, bir hissəsi gəlibsə alış gələn sayla bağlanır, qalanın pulu xərcdən/borcdan çıxır. */
function al_close_1(mysqli $c, int $id, string $pul): string {
    $a = d_one($c, "SELECT * FROM anbar_alis WHERE id=$id FOR UPDATE"); if (!$a || $a['status'] !== 'yolda') throw new RuntimeException('Bu sətir artıq bağlanıb.'); $g = (float)$a['geldi']; $q = (float)$a['miqdar']; $f = (float)$a['vahid_qiymet'];
    $x = al_pul($c, $a, round($g * $f, 2) - round($q * $f, 2), $pul); $c->query("UPDATE anbar_alis SET " . ($g > 0 ? "miqdar=geldi, status='alindi', qeyd=CONCAT(LEFT(qeyd,150),' · " . an_fmt($q) . " alınmışdı')" : "status='legv'") . ", closed_at=NOW() WHERE id=$id"); if ($g > 0) al_xerc_say($c, $id); return $x;
}
function al_close(mysqli $c, int $id, string $pul = ''): array { return al_tx($c, fn() => 'Qalan hissə gözlənilmir.' . al_close_1($c, $id, $pul)); }
/** Bütün alışı ləğv et: gəlməyənlər ləğv olunur, qəbul olunanlar qalır. */
function al_cancel(mysqli $c, string $sen, string $pul = ''): array {
    return al_tx($c, function () use ($c, $sen, $pul) { $e = $c->real_escape_string($sen); $L = $sen === '' ? [] : d_rows($c, "SELECT id FROM anbar_alis WHERE sened='$e' AND status='yolda' ORDER BY id"); if (!$L) throw new RuntimeException('Ləğv ediləcək gözlənilən mal yoxdur.'); $x = ''; foreach ($L as $r) $x = al_close_1($c, (int)$r['id'], $pul) ?: $x;
        $n = (int)d_one($c, "SELECT COUNT(*) n FROM anbar_alis WHERE sened='$e' AND geldi>0")['n']; return count($L) . ' gözlənilən mal ləğv olundu.' . ($n ? ' Qəbul olunmuş ' . $n . ' mal anbarda qalır, səhvdirsə «Geri al» edin.' : '') . $x; });
}
/** Son 7 gündə eyni malları və eyni sayları olan başqa alış (təkrar yazılma). $M: [material id => say]. Tək mal tez-tez eyni sayda alınır, ona görə yalnız eyni təchizatçı və yaxın tarix təkrar sayılır. Qaytarır sened və ya ''. */
function al_oxsar(mysqli $c, array $M, string $tarix, string $sen = '', string $ted = ''): string {
    if (!$M) return ''; ksort($M); $bir = count($M) === 1; $n = fn($x) => mb_strtolower(trim((string)$x), 'UTF-8'); $t = $c->real_escape_string($tarix); $D = []; foreach (d_rows($c, "SELECT sened, material_id m, SUM(miqdar) q, MAX(tedarikci) ted, MAX(tarix) tarix FROM anbar_alis WHERE sened<>'' AND sened<>'" . $c->real_escape_string($sen) . "' AND status<>'legv' AND tarix BETWEEN DATE_SUB('$t', INTERVAL 7 DAY) AND DATE_ADD('$t', INTERVAL 7 DAY) GROUP BY sened, material_id ORDER BY material_id") as $r) if (!$bir || (($n($r['ted']) === $n($ted) || $n($r['ted']) === '' || $n($ted) === '') && abs(strtotime((string)$r['tarix']) - strtotime($tarix)) <= 2 * 86400 + 7200)) $D[$r['sened']][(int)$r['m']] = round((float)$r['q'], 3);
    foreach ($D as $s => $x) if (array_keys($x) === array_keys($M) && !array_filter($x, fn($q, $m) => abs($q - $M[$m]) > .0005, ARRAY_FILTER_USE_BOTH)) return (string)$s; return '';
}
/** Gecikən sətir: alınandan bəri ayardakı gündən çox keçib (standart 3, 0 = söndürülüb). */
function al_gec_gun(mysqli $c): int { return (int)iz_ayar($c, 'gec_gun', '3'); }
function al_gec(array $r, int $gun): int { $d = $r['status'] === 'yolda' && $gun > 0 ? (int)floor((strtotime(date('Y-m-d')) - strtotime(substr((string)($r['tarix'] ?: $r['created_at']), 0, 10))) / 86400) : 0; return $d >= $gun && $gun > 0 ? $d : 0; }

const AL_SEL = "SELECT a.*, m.ad, m.olcu, m.vahid, s.sifaris_id okod, s.musteri_adi omus, (a.miqdar-a.geldi) qaliq FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id LEFT JOIN sifarisler s ON s.id=a.sifaris_id ";
/** Alışlar sənəd üzrə: [sened => sətirlər]. $w — SQL şərti (yalnız koddan). */
function al_docs(mysqli $c, string $w, int $lim = 500): array { an_ensure($c); $o = []; foreach (d_rows($c, AL_SEL . "WHERE $w ORDER BY a.id DESC LIMIT $lim") as $r) $o[(string)$r['sened']][] = $r; return array_map('array_reverse', $o); }
function al_name(array $r): string { return trim($r['ad'] . ' ' . ($r['olcu'] ?? '')); }
function al_title(array $L): string { $r = $L[0]; return (string)$r['sened'] === '' ? 'Alınmalılar siyahısından verilmiş sifarişlər' : (trim((string)$r['tedarikci']) ?: 'Təchizatçı yazılmayıb'); }
function al_yer(array $r): string { return $r['teyinat'] === 'ust' ? 'Ustanovka' . (trim((string)($r['okod'] ?? '')) !== '' ? ' · ' . $r['okod'] : '') : 'Anbar'; }
/** Etiketi hələ çap olunmamış sətirlərin sayı (menyuda nişan) */
function al_etiket_n(mysqli $c): int { an_ensure($c); return (int)(d_one($c, "SELECT COUNT(*) n FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.etiket_at IS NULL AND a.sened<>'' AND a.status<>'legv'")['n'] ?? 0); }
/** Skan üçün: gözlənilən mallar, sadə massiv */
function al_js(array $r): array { return ['id' => (int)$r['id'], 'kod' => 'M-' . (int)$r['material_id'], 'n' => al_name($r), 'q' => round((float)$r['qaliq'], 3), 'v' => an_vahid((string)$r['vahid']), 'ted' => (string)$r['tedarikci'], 't' => $r['tarix'] ? date('d.m', strtotime((string)$r['tarix'])) : '', 's' => (string)$r['sened'], 'gec' => al_gec($r, $GLOBALS['al_gun'] ??= al_gec_gun($GLOBALS['conn'])), 'yer' => $r['teyinat'] === 'ust' ? 'ust' : 'anbar', 'sif' => trim((string)($r['okod'] ?? '')) !== '' ? $r['okod'] . (trim((string)$r['omus']) !== '' ? ' · ' . $r['omus'] : '') : '']; }

/** Formanın ortaq hissəsi: malın hazırkı yeri və hara gedəcəyi (alış və qaimə səhifələri). */
function al_form_hara(mysqli $c, array $h = []): void { $u = ($h['hara'] ?? '') === 'ust'; ?>
<label>Mal haradadır?<select class="inp" name="indi"><option value="">Yoldadır, gələndə qəbul olunacaq (standart)</option><option value="1"<?= ($h['indi'] ?? '') === '1' ? ' selected' : '' ?>>Artıq buradadır, dərhal qəbul et</option></select></label>
<label>Nə üçün alınıb?<select class="inp" name="hara" onchange="this.closest('form').querySelector('.al-sif').hidden=this.value!=='ust'"><option value="anbar">Anbar üçün (standart)</option><option value="ust"<?= $u ? ' selected' : '' ?>>Birbaşa ustanovka üçün</option></select></label>
<label class="al-sif"<?= $u ? '' : ' hidden' ?>>Hansı sifariş (boş ola bilər)<input class="inp" name="sif" list="alSif" value="<?= axca_h($h['sif'] ?? '') ?>" placeholder="Kod və ya müştəri"></label><style>.al-sif[hidden]{display:none!important}</style>
<?php al_sif_list($c); }
function al_sif_list(mysqli $c): void { echo '<datalist id="alSif">'; foreach (al_orders($c) as $o) echo '<option value="' . axca_h($o) . '">'; echo '</datalist>'; }
