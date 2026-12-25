<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/isemri_lib.php';
require_once __DIR__ . '/inc/muqavile_lib.php';
require_once __DIR__ . '/inc/asist_lib.php';

$uid = (int)($_SESSION['user_id'] ?? 0);
$isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
$ready = tk_ensure($conn);
$mgr = tk_can_manage($conn, $uid, $isStaff); $GLOBALS['MGR'] = $mgr;
$all = $mgr && !empty($_GET['hamisi']); if ($ready) { tk_backfill_kenar($conn); mq_heal($conn); }
$msg = $_SESSION['tk_flash'] ?? null; unset($_SESSION['tk_flash']);

if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $msg = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    else {
        $act = (string)($_POST['act'] ?? ''); $tid = (int)($_POST['id'] ?? 0);
        if ($act === 'note_done') {
            as_ensure($conn); $nid = (int)($_POST['nid'] ?? 0); $nn = d_one($conn, "SELECT user_ids FROM asist_tapshiriq WHERE id=$nid AND status='acik'");
            if ($nn && ($isStaff || in_array($uid, array_map('intval', explode(',', (string)$nn['user_ids'])), true))) { $conn->query("UPDATE asist_tapshiriq SET status='bitdi', done_at=NOW(), done_by=$uid WHERE id=$nid"); $_SESSION['tk_flash'] = [true, 'Qeyd bitmiş kimi işarələndi.']; }
            else $_SESSION['tk_flash'] = [false, 'Bu qeyd sizə aid deyil.'];
        } elseif ($act === 'problem') {
            $tt = d_one($conn, "SELECT * FROM sifaris_tapshiriq WHERE id=$tid");
            $_SESSION['tk_flash'] = ($tt && tk_can_act($conn, $tt, $uid, $isStaff)) ? ie_problem_add($conn, $tid, $uid, (string)($_POST['novu'] ?? 'diger'), (string)($_POST['qeyd'] ?? ''), ie_save_images('sekil'), (int)($_POST['geri_id'] ?? 0), (int)($_POST['cidd'] ?? 2)) : [false, 'Bu tapşırıq sizə aid deyil.'];
        } elseif ($act === 'review') {
            $_SESSION['tk_flash'] = ie_problem_review($conn, (int)($_POST['pid'] ?? 0), $uid, (string)($_POST['qerar'] ?? ''), (string)($_POST['qeyd'] ?? ''), $isStaff);
        } elseif ($act === 'resolve' && $isStaff) {
            $_SESSION['tk_flash'] = ie_problem_resolve($conn, (int)($_POST['pid'] ?? 0), $uid, (string)($_POST['qeyd'] ?? '')) ? [true, 'Problem həll olundu.'] : [false, 'Problem tapılmadı.'];
        } else $_SESSION['tk_flash'] = tk_action($conn, $tid, $act, $uid, $isStaff, ['users' => (array)($_POST['users'] ?? []), 'user' => (int)($_POST['user'] ?? 0)]);
        header('Location: tapshiriqlar.php' . ($all ? '?hamisi=1' : '') . (($_GET['sifaris'] ?? '') !== '' ? ($all ? '&' : '?') . 'sifaris=' . (int)$_GET['sifaris'] : '')); exit;
    }
}

$users = tk_users($conn);
$where = $all ? '1=1' : tk_visible_sql($conn, $uid, 't');
$only = (int)($_GET['sifaris'] ?? 0); if ($only > 0) $where .= ' AND t.sifaris_id=' . $only;
$rolesAll = tk_all_roles($conn);
if (function_exists('o_prio_ensure')) o_prio_ensure($conn);
$rows = $ready ? d_rows($conn, "SELECT t.*, s.prioritet AS prio, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.en, s.derinlik, s.hundurluk, s.metal_rengi, s.laminant_rengi,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname
    FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id
    WHERE $where AND (t.status<>'bitdi' OR t.bitme >= DATE_SUB(NOW(), INTERVAL 7 DAY))
    ORDER BY FIELD(t.status,'icrada','aktiv','gozleyir','bitdi'), s.prioritet DESC, t.sifaris_id DESC, t.son ASC, t.sira ASC LIMIT 300") : [];

/* gözləyən tapşırığın nəyi gözlədiyini tap */
$prevName = function (array $t) use ($conn): string {
    $oid = (int)$t['sifaris_id'];
    if ((int)$t['son'] === 1) {
        $r = d_one($conn, "SELECT ad FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND son=0 AND status<>'bitdi' ORDER BY sira ASC LIMIT 1");
        if ($r) return $r['ad'] . ' və digər əmrlər';
        $r = d_one($conn, "SELECT ad FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND son=1 AND status<>'bitdi' AND sira<" . (int)$t['sira'] . ' ORDER BY sira DESC LIMIT 1');
        return $r['ad'] ?? '';
    }
    $r = d_one($conn, "SELECT ad FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND kateqoriya_id=" . (int)$t['kateqoriya_id'] . " AND son=0 AND status<>'bitdi' AND (sira<" . (int)$t['sira'] . ' OR (sira=' . (int)$t['sira'] . ' AND id<' . (int)$t['id'] . ')) ORDER BY sira ASC, id ASC LIMIT 1');
    return $r['ad'] ?? '';
};

ie_ensure($conn); $GLOBALS['TKP'] = ie_open_problems($conn, array_map(fn($r) => (int)$r['id'], $rows));
$GLOBALS['REV'] = ie_review_for($conn, array_map(fn($r) => (int)$r['id'], $rows));
$groups = ['work' => [], 'wait' => [], 'done' => []];
foreach ($rows as $r) $groups[in_array($r['status'], ['aktiv', 'icrada'], true) ? 'work' : ($r['status'] === 'bitdi' ? 'done' : 'wait')][] = $r;

function tk_card(array $t, array $users, bool $isStaff, bool $all, string $wait = '', array $rolesAll = [], int $uid = 0): void {
    [$lab, $bg, $fg] = tk_status_label((string)$t['status']);
    $specs = [];
    foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($t[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$t[$k], 1, '.', ''), '0'), '.');
    ?>
    <div class="card" style="margin-bottom:10px;<?= $t['status'] === 'gozleyir' ? 'opacity:.85;border-style:dashed' : '' ?>">
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <b style="font-size:16px"><?= axca_h($t['ad']) ?></b>
        <span class="pill" style="background:<?= $bg ?>;color:<?= $fg ?>"><?= axca_h($lab) ?></span>
        <span class="muted" style="margin-left:auto"><?= (int)($t['prio'] ?? 0) === 1 ? '<span class="pill" style="background:#c0392b;color:#fff">🔥 TƏCİLİ</span> ' : '' ?>Sifariş <?= $isStaff ? '<a href="sifaris_bax.php?id=' . (int)$t['sifaris_id'] . '">' . axca_h($t['kod']) . '</a>' : axca_h($t['kod']) ?></span>
      </div>
      <div style="margin-top:6px;font-size:14px">
        <?= axca_h($t['pname'] !== '' ? $t['pname'] : '—') ?>
        <?php if ($specs): ?> · <?= axca_h(implode(', ', $specs)) ?> sm<?php endif; ?>
        <?php if (!empty($t['metal_rengi'])): ?> · Metal: <?= axca_h($t['metal_rengi']) ?><?php endif; ?>
        <?php if (!empty($t['laminant_rengi'])): ?> · Laminant: <?= axca_h($t['laminant_rengi']) ?><?php endif; ?>
      </div>
      <?php if (trim((string)$t['aciqlama']) !== ''): ?><div class="notes" style="margin-top:8px;max-height:110px;overflow:auto"><?= nl2br(axca_h($t['aciqlama'])) ?></div><?php endif; ?>
      <div class="muted" style="font-size:12px;margin-top:6px">Kimlərə: <?= axca_h(tk_target_label($users, $rolesAll, (string)$t['usta_ids'], (string)$t['rollar'], (int)($t['stansiya_id'] ?? 0) > 0 ? st_name($GLOBALS['conn'], (int)$t['stansiya_id']) : '')) ?><?php if ((int)($t['icraci'] ?? 0) > 0): ?> · İcraçı: <b><?= axca_h($users[(int)$t['icraci']]['login'] ?? '—') ?></b><?= (int)$t['icraci'] === $uid ? ' (siz)' : '' ?><?php endif; ?></div>
      <?php $kmk = tk_komek($t); if ($kmk || ($GLOBALS['MGR'] && $t['status'] !== 'bitdi')): ?>
      <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
        <?php if ((int)($t['icraci'] ?? 0) > 0): ?><span class="pill" style="background:#e0efff;color:#1757ac">👤 <?= axca_h($users[(int)$t['icraci']]['login'] ?? '—') ?> (icraçı)</span><?php endif; ?>
        <?php foreach ($kmk as $ku): ?><span class="pill" style="background:#e8f7ee;color:#166534">🤝 <?= axca_h($users[$ku]['login'] ?? ('#' . $ku)) ?>
          <?php if ($GLOBALS['MGR'] && $t['status'] !== 'bitdi'): ?><form method="post" style="display:inline;margin:0" onsubmit="return confirm('Köməkçi çıxarılsın?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="act" value="komek_del"><input type="hidden" name="user" value="<?= $ku ?>"><button type="submit" style="background:none;border:0;cursor:pointer;color:#b91c1c;font-weight:700;padding:0 0 0 4px" title="Çıxar">×</button></form><?php endif; ?></span><?php endforeach; ?>
        <?php if ($GLOBALS['MGR'] && $t['status'] !== 'bitdi'): $pres = st_present_today($GLOBALS['conn']); $has = array_merge($kmk, array_map('intval', explode(',', (string)$t['icraci']))); ?>
        <details style="display:inline-block"><summary class="btn ghost" style="cursor:pointer;padding:4px 10px;font-size:13px;display:inline-block">＋ İşçi əlavə et</summary>
          <form method="post" style="margin-top:6px;padding:10px;border:1px solid var(--border);border-radius:10px;background:var(--surface);min-width:240px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="act" value="komek_add">
            <div class="muted" style="font-size:12px;margin-bottom:4px">Bu işə birlikdə baxacaq işçiləri seçin (🟢 bu gün işdədir)</div>
            <div class="chips" style="max-height:170px;overflow:auto"><?php $ord = $users; uksort($ord, fn($a, $b) => (isset($pres[$b]) <=> isset($pres[$a])) ?: strcasecmp($users[$a]['login'], $users[$b]['login'])); foreach ($ord as $uu => $ur): if (in_array($uu, $has, true)) continue; ?>
              <label class="chipcb"><input type="checkbox" name="users[]" value="<?= $uu ?>"><span><?= isset($pres[$uu]) ? '🟢 ' : '' ?><?= axca_h($ur['login']) ?></span></label><?php endforeach; ?></div>
            <button class="btn" type="submit" style="margin-top:8px">Əlavə et</button></form></details>
        <?php endif; ?>
      </div><?php endif; ?>
      <?php $inf = ie_order_info($GLOBALS['conn'], (int)$t['sifaris_id']); if ($inf['imgs'] || $inf['acc'] || $inf['istek'] !== '' || $inf['istifade'] !== ''): ?>
      <details style="margin-top:8px"><summary style="cursor:pointer;font-weight:700;font-size:14px">📋 Təfərrüatlar<?= $inf['imgs'] ? ' · ' . count($inf['imgs']) . ' şəkil' : '' ?><?= $inf['acc'] ? ' · ' . count($inf['acc']) . ' aksesuar' : '' ?></summary>
        <?php if ($inf['imgs']): ?><div style="display:flex;flex-wrap:wrap;gap:6px;margin:8px 0"><?php foreach ($inf['imgs'] as $im): $u = 'uploads/orders/' . rawurlencode($im); ?><a href="<?= axca_h($u) ?>" target="_blank" rel="noopener"><img src="<?= axca_h($u) ?>" alt="" loading="lazy" style="width:84px;height:84px;object-fit:cover;border-radius:8px;border:1px solid var(--border)"></a><?php endforeach; ?></div><?php endif; ?>
        <?php if ($inf['acc']): ?><div style="font-size:13px"><b>Aksesuar / material:</b><?php foreach ($inf['acc'] as $a): ?><br>• <?= axca_h($a['ad']) ?><?= $a['miq'] > 0 ? ' × ' . (int)$a['miq'] : '' ?><?= $a['qeyd'] !== '' ? ' (' . axca_h($a['qeyd']) . ')' : '' ?><?php endforeach; ?></div><?php endif; ?>
        <?php if ($inf['istek'] !== ''): ?><div style="font-size:13px;margin-top:6px"><b>Müştəri istəyi:</b> <?= nl2br(axca_h($inf['istek'])) ?></div><?php endif; ?>
        <?php if ($inf['istifade'] !== ''): ?><div style="font-size:13px;margin-top:6px"><b>İstifadə olunacaq:</b> <?= nl2br(axca_h($inf['istifade'])) ?></div><?php endif; ?>
      </details><?php endif; ?>
      <?php if (in_array($t['status'], ['icrada', 'bitdi'], true) && !empty($t['baslama'])):
        $nm = ie_norm($GLOBALS['conn'], (string)$t['nov'], (string)$t['ad']);
        if ($t['status'] === 'icrada'): $el = max(0, time() - (int)strtotime((string)$t['baslama'])); $late = $nm > 0 && $el > $nm * 1.5; ?>
        <div style="margin-top:8px;font-size:14px;<?= $late ? 'color:#c0392b;font-weight:700' : '' ?>">⏱ Başladı <?= axca_h(o_dt((string)$t['baslama'])) ?> · keçib: <span class="tkT" data-t0="<?= (int)strtotime((string)$t['baslama']) ?>"><?= axca_h(ie_dur($el)) ?></span><?= $nm > 0 ? ' · adətən ~' . axca_h(ie_dur($nm)) . ($late ? ' — <b>gecikir</b>' : '') : '' ?></div>
        <?php elseif (!empty($t['bitme'])): $du = (int)strtotime((string)$t['bitme']) - (int)strtotime((string)$t['baslama']); ?><div class="muted" style="font-size:12px;margin-top:6px">İcra müddəti: <?= axca_h(ie_dur(max(0, $du))) ?><?= $nm > 0 ? ' (adətən ~' . axca_h(ie_dur($nm)) . ')' : '' ?></div><?php endif; endif; ?>
      <?php foreach (($GLOBALS['TKP'][(int)$t['id']] ?? []) as $pr): $pim = json_decode((string)$pr['sekiller'], true) ?: []; ?>
        <div style="margin-top:8px;border:1px solid #f5b5b0;background:#fdecea;border-radius:10px;padding:8px 12px;font-size:14px"><b style="color:#c0392b"><?= axca_h(ie_state_text($pr)) ?> · <?= axca_h(ie_types()[$pr['novu']] ?? '') ?></b> <span class="muted" style="font-size:12px"><?= axca_h($pr['uad'] ?? '') ?> · <?= axca_h(substr((string)$pr['created_at'], 5, 11)) ?></span><?= trim((string)$pr['qeyd']) !== '' ? '<br>' . nl2br(axca_h($pr['qeyd'])) : '' ?>
          <?php if ($pim): ?><div style="display:flex;gap:6px;margin-top:6px"><?php foreach ($pim as $pi): $pu = 'uploads/problem/' . rawurlencode(basename((string)$pi)); ?><a href="<?= axca_h($pu) ?>" target="_blank" rel="noopener"><img src="<?= axca_h($pu) ?>" alt="" style="width:70px;height:70px;object-fit:cover;border-radius:8px"></a><?php endforeach; ?></div><?php endif; ?>
          <?php if (!empty($pr['yoxla_qeyd'])): ?><div style="font-size:13px;margin-top:4px"><b>Yoxlama qeydi:</b> <?= axca_h($pr['yoxla_qeyd']) ?></div><?php endif; ?>
          <?php if ($isStaff && in_array($pr['status'], ['acik', 'redd'], true)): ?><form method="post" style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="resolve"><input type="hidden" name="pid" value="<?= (int)$pr['id'] ?>"><input class="inp" name="qeyd" placeholder="Nə edildi?" style="flex:1;min-width:140px"><button class="btn green" type="submit">Həll olundu</button></form><?php endif; ?></div>
      <?php endforeach; ?>
      <?php foreach (($GLOBALS['REV'][(int)$t['id']] ?? []) as $rv): $rim = json_decode((string)$rv['sekiller'], true) ?: []; $chk = $rv['status'] === 'yoxlama'; ?>
        <div style="margin-top:8px;border:2px solid #c0392b;background:#fdecea;border-radius:10px;padding:10px 12px;font-size:14px">
          <b style="color:#c0392b"><?= $chk ? '⛔ Növbəti mərhələ qüsur bildirdi: yoxlayın' : '🔧 Qüsur təsdiqləndi: düzəldin' ?></b><br>
          «<?= axca_h($rv['src_ad'] ?? '') ?>» mərhələsi (<?= axca_h($rv['uad'] ?? '') ?>, <?= axca_h(o_dt((string)$rv['created_at'])) ?>): <b><?= axca_h(ie_types()[$rv['novu']] ?? '') ?></b><?= trim((string)$rv['qeyd']) !== '' ? ' — ' . nl2br(axca_h($rv['qeyd'])) : '' ?>
          <?php if ($rim): ?><div style="display:flex;gap:6px;margin-top:6px"><?php foreach ($rim as $pi): $pu = 'uploads/problem/' . rawurlencode(basename((string)$pi)); ?><a href="<?= axca_h($pu) ?>" target="_blank" rel="noopener"><img src="<?= axca_h($pu) ?>" alt="" style="width:70px;height:70px;object-fit:cover;border-radius:8px"></a><?php endforeach; ?></div><?php endif; ?>
          <?php if ($chk): ?>
          <div style="margin-top:8px;display:grid;gap:6px">
            <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="review"><input type="hidden" name="pid" value="<?= (int)$rv['id'] ?>"><input type="hidden" name="qerar" value="tesdiq"><button class="btn" style="background:#c0392b" type="submit">✔ Qüsur doğrudur: düzəldəcəm</button></form>
            <form method="post" style="display:flex;gap:6px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="review"><input type="hidden" name="pid" value="<?= (int)$rv['id'] ?>"><input type="hidden" name="qerar" value="redd"><input class="inp" name="qeyd" placeholder="Qüsur yoxdur: səbəb (məcburi)" style="flex:1;min-width:160px"><button class="btn ghost" type="submit">✖ Qüsur yoxdur</button></form>
          </div>
          <?php else: ?><div class="muted" style="font-size:13px;margin-top:6px">Düzəldib «Bitir» basın: iş avtomatik «<?= axca_h($rv['src_ad'] ?? '') ?>» mərhələsinə qayıdacaq.</div><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($t['status'] === 'gozleyir'): ?>
        <div style="margin-top:8px;font-size:13px;color:#b4500f"><i class="bi bi-hourglass-split"></i> Hələ başlamaq olmaz<?= $wait !== '' ? ': <b>' . axca_h($wait) . '</b> bitməlidir' : '' ?>. Növbə çatanda aktiv olacaq.</div>
      <?php endif; ?>
      <?php if ($t['status'] === 'bitdi'): ?><div class="muted" style="font-size:12px;margin-top:6px">Bitdi: <?= axca_h(o_dt((string)$t['bitme'])) ?><?= !empty($t['baslama']) ? ' · başladı ' . axca_h(o_dt((string)$t['baslama'])) : '' ?></div><?php endif; ?>
      <?php $inCheck = (bool)array_filter($GLOBALS['REV'][(int)$t['id']] ?? [], fn($x) => $x['status'] === 'yoxlama');
      if (in_array($t['status'], ['aktiv', 'icrada', 'gozleyir'], true)): ?>
      <?php if (!$inCheck): ?>
      <form method="post" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">
        <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
        <?php if ($t['status'] === 'aktiv'): ?><button class="btn" name="act" value="start" type="submit"><i class="bi bi-play-fill"></i> Başla</button><?php endif; ?>
        <?php if (in_array($t['status'], ['aktiv', 'icrada'], true) && ((int)($t['icraci'] ?? 0) === 0 || (int)$t['icraci'] === $uid || $isStaff || in_array($uid, tk_komek($t), true) || !empty($GLOBALS['MGR']))): ?><button class="btn green" name="act" value="finish" type="submit" onclick="return confirm('Tapşırıq bitdi?')"><i class="bi bi-check2-circle"></i> Bitir</button><?php endif; ?>
        <?php if ($t['status'] === 'gozleyir' && $isStaff): ?><button class="btn ghost" name="act" value="force" type="submit"><i class="bi bi-lightning"></i> Sıranı gözləmədən aktiv et</button><?php endif; ?>
      </form>
      <?php endif; ?>
      <details style="margin-top:8px"><summary style="cursor:pointer;font-size:13px;color:#c0392b">⚠️ Problem bildir</summary>
        <form method="post" enctype="multipart/form-data" style="margin-top:8px;display:grid;gap:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="act" value="problem">
          <select class="inp" name="novu" onchange="var s=this.form.geri_id;if(s&&this.value==='defekt'&&s.value==='0'&&s.options.length>1)s.selectedIndex=1"><?php foreach (ie_types() as $k => $l): ?><option value="<?= axca_h($k) ?>"><?= axca_h($l) ?></option><?php endforeach; ?></select>
          <?php if (in_array($t['status'], ['aktiv', 'icrada'], true) && ($cand = ie_prev_candidates($GLOBALS['conn'], (int)$t['id']))): ?>
          <select class="inp" name="geri_id"><option value="0">Yalnız bildir (mərhələni geri qaytarma)</option><?php foreach ($cand as $cd): ?><option value="<?= (int)$cd['id'] ?>">⏪ Geri qaytar: <?= axca_h($cd['ad']) ?><?= $cd['stn'] !== '' ? ' (' . axca_h($cd['stn']) . ')' : '' ?> · bitdi <?= axca_h(o_dt((string)$cd['bitme'])) ?></option><?php endforeach; ?></select>
          <select class="inp" name="cidd" title="Qüsurun ciddiliyi"><option value="1">Qüsur: yüngül</option><option value="2" selected>Qüsur: orta</option><option value="3">Qüsur: ağır (brak)</option></select>
          <?php endif; ?>
          <textarea class="inp" name="qeyd" rows="2" placeholder="Qısa izah (nə baş verib?)"></textarea><input type="file" name="sekil[]" accept="image/*" capture="environment" multiple>
          <button class="btn" style="background:#c0392b" type="submit">İdarəyə bildir</button></form></details>
      <?php endif; ?>
    </div>
    <?php
}

axca_layout_start('Tapşırıqlar', 'tapshiriq');
?>
<script>setInterval(function(){var n=Math.floor(Date.now()/1000);document.querySelectorAll('.tkT').forEach(function(e){var s=Math.max(0,n-(+e.dataset.t0)),m=Math.floor(s/60),h=Math.floor(m/60);var dd=Math.floor(h/24);e.textContent=dd>0?dd+' gün '+(h%24)+' saat '+(m%60)+' dəq':h>0?h+' saat '+(m%60)+' dəq':m+' dəq '+(s%60)+' san'})},1000);</script>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <h1 style="margin:0">Tapşırıqlarım</h1>
  <?php if ($mgr): ?><a class="btn ghost" style="margin-left:auto" href="tapshiriqlar.php<?= $all ? '' : '?hamisi=1' ?>"><?= $all ? 'Yalnız mənimkilər' : 'Bütün ustaların tapşırıqları' ?></a><?php endif; ?>
</div>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
<?php require_once __DIR__ . '/inc/usta_lib.php'; if ($usN = us_say($conn, (int)$_SESSION['user_id'])): ?><a class="card" style="display:flex;gap:10px;align-items:center;margin-top:12px;border-left:4px solid #f59e0b;text-decoration:none;color:inherit" href="usta_aksesuar.php?men=1"><i class="bi bi-box-seam"></i><b style="flex:1">Sizə <?= $usN ?> aksesuar verilib. Yoxlayıb «Aldım» basın.</b><span>→</span></a><?php endif; ?>
<?php require_once __DIR__ . '/inc/qr_lib.php'; $qzU = qz_user($conn, (int)$_SESSION['user_id']); if ($qzN = count(array_filter(qz_itkiler($conn), fn($p) => qz_order_ok($conn, $qzU, $p['oid'])))): ?><a class="card" style="display:flex;gap:10px;align-items:center;margin-top:12px;border-left:4px solid #dc2626;text-decoration:none;color:inherit" href="qr.php#ev1"><i class="bi bi-exclamation-triangle"></i><b style="flex:1"><?= $qzN ?> detal itib və ya zədəlidir, yenidən hazırlanmalıdır.</b><span>→</span></a><?php endif; ?>
<?php if (([$tlN, $tlG] = tl_men($conn, (int)$_SESSION['user_id'])) && $tlN): ?><a class="card" style="display:flex;gap:10px;align-items:center;margin-top:12px;border-left:4px solid <?= $tlG ? '#dc2626' : 'var(--s1)' ?>;text-decoration:none;color:inherit" href="qr.php?m=aletq"><i class="bi bi-tools"></i><b style="flex:1">Sizdə <?= $tlN ?> alət var<?= $tlG ? ', ' . $tlG . ' ədədi gecikib' : '' ?>. Fabrikə qayıdanda etiketini oxudun.</b><span>→</span></a><?php endif; ?>
<?php if (!$ready): ?><div class="warn" style="margin-top:12px">Tapşırıq cədvəli yaradıla bilmədi.</div><?php endif; ?>
<?php
as_ensure($conn);
$notes = d_rows($conn, "SELECT n.*, s.sifaris_id AS kod FROM asist_tapshiriq n LEFT JOIN sifarisler s ON s.id=n.sifaris_id WHERE n.status='acik'" . ($all ? '' : " AND FIND_IN_SET($uid, n.user_ids)") . ' ORDER BY n.id DESC LIMIT 30');
if ($notes): ?>
<h3 style="margin:16px 0 8px">📌 Verilmiş qeydlər / tapşırıqlar (<?= count($notes) ?>)</h3>
<?php foreach ($notes as $n): ?>
<div class="card" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
  <div style="flex:1;min-width:200px"><b><?= axca_h((string)$n['metn']) ?></b><div class="muted" style="font-size:13px"><?= $n['kime'] !== '' ? 'Kimə: ' . axca_h((string)$n['kime']) . ' · ' : '' ?><?= $n['kod'] ? 'Sifariş ' . axca_h((string)$n['kod']) . ' · ' : '' ?><?= axca_h(substr((string)$n['created_at'], 0, 16)) ?></div></div>
  <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="note_done"><input type="hidden" name="nid" value="<?= (int)$n['id'] ?>"><button class="btn">Bitdi</button></form>
</div>
<?php endforeach; endif; ?>

<h3 style="margin:16px 0 8px">İndi görüləcək işlər (<?= count($groups['work']) ?>)</h3>
<?php foreach ($groups['work'] as $t) tk_card($t, $users, $isStaff, $all, '', $rolesAll, $uid); if (!$groups['work']) echo '<div class="card muted">Hazırda aktiv tapşırıq yoxdur.</div>'; ?>

<h3 style="margin:16px 0 8px">Gələcək işlər: əvvəlcədən baxın (<?= count($groups['wait']) ?>)</h3>
<?php foreach ($groups['wait'] as $t) tk_card($t, $users, $isStaff, $all, $prevName($t), $rolesAll, $uid); if (!$groups['wait']) echo '<div class="card muted">Gözləyən tapşırıq yoxdur.</div>'; ?>

<h3 style="margin:16px 0 8px">Son 7 gündə bitənlər (<?= count($groups['done']) ?>)</h3>
<?php foreach ($groups['done'] as $t) tk_card($t, $users, $isStaff, $all, '', $rolesAll, $uid); if (!$groups['done']) echo '<div class="card muted">Yoxdur.</div>'; ?>
<?php axca_layout_end();
