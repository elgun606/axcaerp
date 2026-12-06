<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$uid = (int)($_SESSION['user_id'] ?? 0);
$isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
$all = $isStaff && !empty($_GET['hamisi']);
$ready = tk_ensure($conn); if ($ready) tk_backfill_kenar($conn);
$msg = $_SESSION['tk_flash'] ?? null; unset($_SESSION['tk_flash']);

if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $msg = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    else {
        $_SESSION['tk_flash'] = tk_action($conn, (int)($_POST['id'] ?? 0), (string)($_POST['act'] ?? ''), $uid, $isStaff);
        header('Location: tapshiriqlar.php' . ($all ? '?hamisi=1' : '')); exit;
    }
}

$users = tk_users($conn);
$where = $all ? '1=1' : tk_visible_sql($conn, $uid, 't');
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
      <?php if ($t['status'] === 'gozleyir'): ?>
        <div style="margin-top:8px;font-size:13px;color:#b4500f"><i class="bi bi-hourglass-split"></i> Hələ başlamaq olmaz<?= $wait !== '' ? ': <b>' . axca_h($wait) . '</b> bitməlidir' : '' ?>. Növbə çatanda aktiv olacaq.</div>
      <?php endif; ?>
      <?php if ($t['status'] === 'bitdi'): ?><div class="muted" style="font-size:12px;margin-top:6px">Bitdi: <?= axca_h(substr((string)$t['bitme'], 0, 16)) ?></div><?php endif; ?>
      <?php if (in_array($t['status'], ['aktiv', 'icrada', 'gozleyir'], true)): ?>
      <form method="post" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">
        <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
        <?php if ($t['status'] === 'aktiv'): ?><button class="btn" name="act" value="start" type="submit"><i class="bi bi-play-fill"></i> Başla</button><?php endif; ?>
        <?php if (in_array($t['status'], ['aktiv', 'icrada'], true) && ((int)($t['icraci'] ?? 0) === 0 || (int)$t['icraci'] === $uid || $isStaff)): ?><button class="btn green" name="act" value="finish" type="submit" onclick="return confirm('Tapşırıq bitdi?')"><i class="bi bi-check2-circle"></i> Bitir</button><?php endif; ?>
        <?php if ($t['status'] === 'gozleyir' && $isStaff): ?><button class="btn ghost" name="act" value="force" type="submit"><i class="bi bi-lightning"></i> Sıranı gözləmədən aktiv et</button><?php endif; ?>
      </form>
      <?php endif; ?>
    </div>
    <?php
}

axca_layout_start('Tapşırıqlar', 'tapshiriq');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <h1 style="margin:0">Tapşırıqlarım</h1>
  <?php if ($isStaff): ?><a class="btn ghost" style="margin-left:auto" href="tapshiriqlar.php<?= $all ? '' : '?hamisi=1' ?>"><?= $all ? 'Yalnız mənimkilər' : 'Bütün ustaların tapşırıqları' ?></a><?php endif; ?>
</div>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="warn" style="margin-top:12px">Tapşırıq cədvəli yaradıla bilmədi.</div><?php endif; ?>

<h3 style="margin:16px 0 8px">İndi görüləcək işlər (<?= count($groups['work']) ?>)</h3>
<?php foreach ($groups['work'] as $t) tk_card($t, $users, $isStaff, $all, '', $rolesAll, $uid); if (!$groups['work']) echo '<div class="card muted">Hazırda aktiv tapşırıq yoxdur.</div>'; ?>

<h3 style="margin:16px 0 8px">Gələcək işlər: əvvəlcədən baxın (<?= count($groups['wait']) ?>)</h3>
<?php foreach ($groups['wait'] as $t) tk_card($t, $users, $isStaff, $all, $prevName($t), $rolesAll, $uid); if (!$groups['wait']) echo '<div class="card muted">Gözləyən tapşırıq yoxdur.</div>'; ?>

<h3 style="margin:16px 0 8px">Son 7 gündə bitənlər (<?= count($groups['done']) ?>)</h3>
<?php foreach ($groups['done'] as $t) tk_card($t, $users, $isStaff, $all, '', $rolesAll, $uid); if (!$groups['done']) echo '<div class="card muted">Yoxdur.</div>'; ?>
<?php axca_layout_end();
