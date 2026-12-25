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
            $l = d_one($c, "SELECT id, miqdar, verilen FROM sifaris_aksesuar WHERE sifaris_id=$oid AND material_id=$mid AND status='gozleyir' ORDER BY id LIMIT 1 FOR UPDATE");
            if ($l) { $aks = (int)$l['id']; $art = max(0, round((float)$l['verilen'] + $q - (float)$l['miqdar'], 3)); $c->query("UPDATE sifaris_aksesuar SET verilen=verilen+$q, miqdar=miqdar+$art, status=IF(verilen>=miqdar-0.0005,'anbar','gozleyir') WHERE id=$aks"); }
            else { $art = $q; $c->query("INSERT INTO sifaris_aksesuar (sifaris_id, material_id, miqdar, verilen, qeyd, status) VALUES ($oid, $mid, $q, $q, 'Ustanovka üçün alınıb', 'anbar')"); $aks = (int)$c->insert_id; }
        }
    }
    $y = $yer === 'ust' ? 'ust' : 'anbar';
    if (!$c->query("INSERT INTO anbar_qebul (alis_id, material_id, miqdar, teyinat, sifaris_id, aks_id, artim, user_id, tarix) VALUES ($id, $mid, $q, '$y', " . ($y === 'ust' && $oid > 0 ? $oid : 'NULL') . ", $aks, $art, " . ($uid > 0 ? $uid : 'NULL') . ', NOW())')) throw new RuntimeException('Qəbul yazılmadı.');
    return $ad . ': ' . an_fmt($q) . ' ' . an_vahid((string)$a['vahid']) . ($y === 'ust' ? ' ustanovkaya verildi' : ' anbara daxil oldu') . ($q < $rest - .0005 ? ', ' . an_fmt(round($rest - $q, 3)) . ' hələ gözlənilir' : '') . '.';
}
function al_tx(mysqli $c, callable $f): array { an_ensure($c); $c->begin_transaction(); try { $m = $f(); $c->commit(); return [true, (string)$m]; } catch (Throwable $e) { $c->rollback(); return [false, $e->getMessage()]; } }
function al_receive(mysqli $c, int $id, float $q, string $yer, int $oid, int $uid): array { return al_tx($c, fn() => al_take($c, $id, $q, $yer, $oid, $uid)); }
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
        if ($e['teyinat'] !== 'ust') { $c->query("UPDATE materiallar SET stok_say=stok_say-$q WHERE id=$mid AND stok_say>=$q"); if ($c->affected_rows < 1) throw new RuntimeException('Bu mal artıq istifadə olunub: anbarda ' . an_fmt((float)(d_one($c, "SELECT stok_say s FROM materiallar WHERE id=$mid")['s'] ?? 0)) . ' qalıb.'); }
        else {
            an_hist($c, $mid, 'alinma', $q, $oid ?: null, $uid, 'Ustanovkadan geri alındı');
            if ($k = (int)$e['aks_id']) { $t = round((float)$e['artim'], 3); $c->query("UPDATE sifaris_aksesuar SET verilen=GREATEST(0,verilen-$q), miqdar=GREATEST(0,miqdar-$t), status=IF(verilen>=miqdar-0.0005,'anbar','gozleyir') WHERE id=$k"); $c->query("DELETE FROM sifaris_aksesuar WHERE id=$k AND miqdar<=0.0005"); }
        }
        an_hist($c, $mid, 'istifade', $q, $oid ?: null, $uid, 'Qəbul geri alındı');
        $c->query("UPDATE anbar_alis SET geldi=GREATEST(0,geldi-$q), status='yolda', closed_at=NULL WHERE id=$a"); $c->query("UPDATE anbar_qebul SET geri_at=NOW() WHERE id=$qid"); return 'Qəbul geri alındı, mal yenidən gözlənilir.';
    });
}
/** Qalan hissə gəlməyəcək: heç gəlməyibsə ləğv, bir hissəsi gəlibsə alış gələn sayla bağlanır. */
function al_close(mysqli $c, int $id): array { an_ensure($c); $c->query("UPDATE anbar_alis SET status=IF(geldi>0,'alindi','legv'), closed_at=NOW() WHERE id=$id AND status='yolda'"); return $c->affected_rows > 0 ? [true, 'Qalan hissə gözlənilmir.'] : [false, 'Bu sətir artıq bağlanıb.']; }

const AL_SEL = "SELECT a.*, m.ad, m.olcu, m.vahid, s.sifaris_id okod, s.musteri_adi omus, (a.miqdar-a.geldi) qaliq FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id LEFT JOIN sifarisler s ON s.id=a.sifaris_id ";
/** Alışlar sənəd üzrə: [sened => sətirlər]. $w — SQL şərti (yalnız koddan). */
function al_docs(mysqli $c, string $w, int $lim = 500): array { an_ensure($c); $o = []; foreach (d_rows($c, AL_SEL . "WHERE $w ORDER BY a.id DESC LIMIT $lim") as $r) $o[(string)$r['sened']][] = $r; return array_map('array_reverse', $o); }
function al_name(array $r): string { return trim($r['ad'] . ' ' . ($r['olcu'] ?? '')); }
function al_title(array $L): string { $r = $L[0]; return (string)$r['sened'] === '' ? 'Alınmalılar siyahısından verilmiş sifarişlər' : (trim((string)$r['tedarikci']) ?: 'Təchizatçı yazılmayıb'); }
function al_yer(array $r): string { return $r['teyinat'] === 'ust' ? 'Ustanovka' . (trim((string)($r['okod'] ?? '')) !== '' ? ' · ' . $r['okod'] : '') : 'Anbar'; }
/** Etiketi hələ çap olunmamış sətirlərin sayı (menyuda nişan) */
function al_etiket_n(mysqli $c): int { an_ensure($c); return (int)(d_one($c, "SELECT COUNT(*) n FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.etiket_at IS NULL AND a.sened<>'' AND a.status<>'legv'")['n'] ?? 0); }
/** Skan üçün: gözlənilən mallar, sadə massiv */
function al_js(array $r): array { return ['id' => (int)$r['id'], 'kod' => 'M-' . (int)$r['material_id'], 'n' => al_name($r), 'q' => round((float)$r['qaliq'], 3), 'v' => an_vahid((string)$r['vahid']), 'ted' => (string)$r['tedarikci'], 't' => $r['tarix'] ? date('d.m', strtotime((string)$r['tarix'])) : '', 's' => (string)$r['sened'], 'yer' => $r['teyinat'] === 'ust' ? 'ust' : 'anbar', 'sif' => trim((string)($r['okod'] ?? '')) !== '' ? $r['okod'] . (trim((string)$r['omus']) !== '' ? ' · ' . $r['omus'] : '') : '']; }

/** Formanın ortaq hissəsi: malın hazırkı yeri və hara gedəcəyi (alış və qaimə səhifələri). */
function al_form_hara(mysqli $c, array $h = []): void { $u = ($h['hara'] ?? '') === 'ust'; ?>
<label>Mal haradadır?<select class="inp" name="indi"><option value="">Yoldadır, gələndə qəbul olunacaq (standart)</option><option value="1"<?= ($h['indi'] ?? '') === '1' ? ' selected' : '' ?>>Artıq buradadır, dərhal qəbul et</option></select></label>
<label>Nə üçün alınıb?<select class="inp" name="hara" onchange="this.closest('form').querySelector('.al-sif').hidden=this.value!=='ust'"><option value="anbar">Anbar üçün (standart)</option><option value="ust"<?= $u ? ' selected' : '' ?>>Birbaşa ustanovka üçün</option></select></label>
<label class="al-sif"<?= $u ? '' : ' hidden' ?>>Hansı sifariş (boş ola bilər)<input class="inp" name="sif" list="alSif" value="<?= axca_h($h['sif'] ?? '') ?>" placeholder="Kod və ya müştəri"></label><style>.al-sif[hidden]{display:none!important}</style>
<?php al_sif_list($c); }
function al_sif_list(mysqli $c): void { echo '<datalist id="alSif">'; foreach (al_orders($c) as $o) echo '<option value="' . axca_h($o) . '">'; echo '</datalist>'; }
