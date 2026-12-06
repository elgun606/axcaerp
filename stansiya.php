<?php
/**
 * stansiya.php - iş masasının monitor ekranı (giriş tələb etmir, gizli token ilə açılır).
 * Ünvan: /stansiya.php?s=<masa id>&k=<token>
 * Masaya düşən usta davamiyyətə görə avtomatik görünür; avtomatik yoxdursa PIN ilə daxil olmaq olar.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/muqavile_lib.php';

$sid = (int)($_GET['s'] ?? 0); $key = (string)($_GET['k'] ?? '');
$all = tk_ensure($conn) ? st_all($conn) : [];
if ($all) mq_heal($conn);
if ($all) tk_backfill_kenar($conn);
$st = $all[$sid] ?? null;
if (!$st || (int)$st['aktiv'] !== 1 || $key === '' || !hash_equals((string)$st['token'], $key)) {
    http_response_code(404);
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center"><h2>Bu ünvan etibarsızdır</h2><p>Masanın düzgün linkini admin paneldən (İş masaları) götürün.</p></div>';
    exit;
}
$self = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);

/* PIN ilə daxil olmuş işçi (bu brauzer sessiyasında, 10 saat) */
$pinUid = 0;
if (!empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000) $pinUid = (int)$_SESSION['st_pin'][$sid]['u'];
$cur = st_current($conn, $sid);
$workerId = $pinUid > 0 ? $pinUid : $cur['uid'];
$src = $pinUid > 0 ? 'pin' : $cur['src'];
$users = tk_users($conn);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    $flash = null;
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    elseif ($do === 'pin') {
        if (($_SESSION['st_lock'] ?? 0) > time()) $flash = [false, 'Çox səhv cəhd. Bir az gözləyin.'];
        else {
            $u = st_pin_find($conn, $sid, (string)($_POST['pin'] ?? ''));
            if ($u > 0) { $_SESSION['st_pin'][$sid] = ['u' => $u, 't' => time()]; $_SESSION['st_fail'] = 0; $flash = [true, 'Salam, ' . ($users[$u]['login'] ?? '')]; }
            else { $_SESSION['st_fail'] = (int)($_SESSION['st_fail'] ?? 0) + 1; if ($_SESSION['st_fail'] >= 5) { $_SESSION['st_lock'] = time() + 60; $_SESSION['st_fail'] = 0; } $flash = [false, 'PIN səhvdir və ya bu masaya aid deyil.']; }
        }
    } elseif ($do === 'logout') { unset($_SESSION['st_pin'][$sid]); $flash = [true, 'Çıxış edildi.']; }
    elseif (in_array($do, ['start', 'finish'], true)) {
        $tid = (int)($_POST['id'] ?? 0);
        $t = d_one($conn, "SELECT stansiya_id FROM sifaris_tapshiriq WHERE id=$tid");
        if (!$t || (int)$t['stansiya_id'] !== $sid) $flash = [false, 'Bu tapşırıq bu masaya aid deyil.'];
        elseif ($workerId <= 0) $flash = [false, 'Əvvəlcə PIN ilə daxil olun (bu gün təyin olunan usta yoxdur).'];
        else {
            $flash = tk_action($conn, $tid, $do, $workerId, true);
            // hesabat tapşırığı başlayan kimi birbaşa hesabat formuna keç
            if ($do === 'start' && $flash[0] && ($scr = st_task_screen((string)($conn->query("SELECT nov FROM sifaris_tapshiriq WHERE id=$tid")->fetch_assoc()['nov'] ?? ''))) !== null) {
                header('Location: ' . $scr[0] . '?t=' . $tid . '&s=' . $sid . '&k=' . urlencode($key)); exit;
            }
        }
    }
    $_SESSION['st_flash'] = $flash;
    header('Location: ' . $self); exit;
}
$flash = $_SESSION['st_flash'] ?? null; unset($_SESSION['st_flash']);

if (function_exists('o_prio_ensure')) o_prio_ensure($conn);
$rows = d_rows($conn, "SELECT t.*, s.prioritet AS prio, s.sifaris_id AS kod, s.aciqlama, s.en, s.derinlik, s.hundurluk, s.metal_rengi, s.laminant_rengi,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname
    FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id
    WHERE t.stansiya_id=$sid AND t.status IN ('icrada','aktiv','gozleyir')
    ORDER BY FIELD(t.status,'icrada','aktiv','gozleyir'), s.prioritet DESC, t.sifaris_id ASC, t.sira ASC LIMIT 60");
$work = array_values(array_filter($rows, fn($r) => $r['status'] !== 'gozleyir'));
$next = array_values(array_filter($rows, fn($r) => $r['status'] === 'gozleyir'));

/* bu günkü iş: bu masada, işçi üzrə */
$todaySec = 0; $todayN = 0;
if ($workerId > 0) foreach (d_rows($conn, "SELECT baslama, bitme FROM sifaris_tapshiriq WHERE stansiya_id=$sid AND icraci=$workerId AND baslama >= CURDATE() AND status IN ('bitdi','icrada')") as $r) {
    $todayN++; $todaySec += max(0, strtotime($r['bitme'] ?: date('Y-m-d H:i:s')) - strtotime((string)$r['baslama']));
}
$wName = $workerId > 0 ? ($users[$workerId]['login'] ?? '—') : '';
$srcLabel = ['pin' => 'PIN ilə daxil olub', 'manual' => 'Admin təyin edib', 'auto' => 'Bu gün işə gəlib · avtomatik', 'test' => 'TEST rejimi: işdə sayılır', 'daimi' => 'Bu masanın daimi ustası', 'none' => ''][$src] ?? '';
$present = st_present_today($conn);
$t0 = $workerId > 0 && isset($present[$workerId]) ? substr($present[$workerId], 11, 5) : '';
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($st['ad']) ?> · AXCA</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#0b1220;color:#e8edf5;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:18px}
.top{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 24px;background:#111a2e;border-bottom:1px solid #22304d}
.top h1{margin:0;font-size:28px}
.clock{margin-left:auto;font-size:34px;font-variant-numeric:tabular-nums;font-weight:700}
.who{display:flex;align-items:center;gap:14px;padding:14px 24px;background:#0f1a31;border-bottom:1px solid #22304d;flex-wrap:wrap}
.av{width:58px;height:58px;border-radius:50%;background:#257de0;display:grid;place-items:center;font-size:26px;font-weight:700}
.av.none{background:#475569}
.who b{font-size:26px;display:block}
.who small{color:#94a3b8;font-size:14px}
.stat{margin-left:auto;text-align:right;color:#94a3b8;font-size:15px}.stat b{font-size:22px;color:#e8edf5;display:inline}
.main{padding:20px 24px;display:grid;gap:16px;max-width:1300px;margin:0 auto}
.task{background:#14203a;border:2px solid #22304d;border-radius:18px;padding:20px}
.task.run{border-color:#257de0;background:#10294d}
.task.go{border-color:#f47230}
.task h2{margin:0;font-size:30px}
.meta{color:#b8c4d8;margin-top:8px;line-height:1.5}
.pill{display:inline-block;padding:3px 12px;border-radius:999px;font-size:14px;font-weight:700;vertical-align:middle}
.row{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
.big{border:0;border-radius:14px;padding:18px 34px;font-size:26px;font-weight:700;cursor:pointer;color:#fff;min-width:220px}
.start{background:#16a34a}.fin{background:#dc2626}
.next{opacity:.8;border-style:dashed}
.next h3{margin:0;font-size:20px}
.warn{background:#3a2a10;color:#fcd9a0;border:1px solid #7a5a1f;border-radius:14px;padding:16px 18px}
.flash{padding:12px 18px;border-radius:12px;font-weight:600}
.ok{background:#12351f;color:#8de5ae}.err{background:#3a1515;color:#ffb4b4}
.pin{display:flex;gap:10px;align-items:center}
.pin input{font-size:26px;padding:12px 16px;width:200px;border-radius:12px;border:2px solid #334566;background:#0b1220;color:#fff;text-align:center;letter-spacing:6px}
.pin button,.sm{border:0;border-radius:12px;padding:14px 22px;font-size:20px;font-weight:700;background:#334566;color:#fff;cursor:pointer}
h4{margin:6px 0 0;color:#94a3b8;font-weight:600;font-size:16px;text-transform:uppercase;letter-spacing:.5px}
</style></head><body>
<div class="top">
  <i class="bi bi-display" style="font-size:34px;color:#257de0"></i>
  <h1><?= axca_h($st['ad']) ?></h1>
  <div class="clock" id="clk"><?= date('H:i') ?></div>
</div>
<div class="who">
  <div class="av <?= $workerId ? '' : 'none' ?>"><?= $workerId ? axca_h(mb_strtoupper(mb_substr($wName, 0, 1))) : '?' ?></div>
  <div>
    <?php if ($workerId): ?><b><?= axca_h($wName) ?></b><small><?= axca_h($srcLabel) ?><?= $t0 ? ' · giriş ' . $t0 : '' ?></small>
    <?php else: ?><b>Usta təyin olunmayıb</b><small>Bu gün bu masanın heç bir işçisi işə gəlməyib. PIN ilə daxil olun.</small><?php endif; ?>
  </div>
  <?php if ($workerId): ?><div class="stat">Bu gün bu masada<br><b><?= axca_h(st_dur($todaySec)) ?></b> · <?= $todayN ?> iş</div><?php endif; ?>
  <form method="post" class="pin" style="<?= $workerId ? 'margin-left:12px' : 'margin-left:auto' ?>">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="pin">
    <input type="password" name="pin" inputmode="numeric" autocomplete="off" placeholder="PIN" maxlength="16">
    <button type="submit"><?= $workerId ? 'Dəyiş' : 'Daxil ol' ?></button>
  </form>
  <?php if ($pinUid): ?><form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="logout"><button class="sm" type="submit">Çıxış</button></form><?php endif; ?>
</div>
<div class="main">
  <?php if ($flash): ?><div class="flash <?= $flash[0] ? 'ok' : 'err' ?>"><?= axca_h($flash[1]) ?></div><?php endif; ?>
  <?php if (!$workerId && $work): ?><div class="warn">Tapşırıq var, amma masada usta yoxdur. Usta öz PIN-i ilə daxil olub başlaya bilər və ya admin masaya adam təyin edə bilər.</div><?php endif; ?>

  <?php if (!$work): ?><div class="task" style="text-align:center;padding:50px"><i class="bi bi-cup-hot" style="font-size:52px;color:#94a3b8"></i><h2 style="margin-top:10px">İndi gözləyən iş yoxdur</h2><div class="meta">Yeni tapşırıq çatanda burada avtomatik görünəcək.</div></div><?php endif; ?>

  <?php foreach ($work as $t):
    $run = $t['status'] === 'icrada';
    $specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($t[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$t[$k], 1, '.', ''), '0'), '.');
    $col = array_filter([trim((string)($t['metal_rengi'] ?? '')), trim((string)($t['laminant_rengi'] ?? ''))]);
  ?>
  <?php $ps = st_paint_stage((string)$t['nov']); ?>
  <div class="task <?= $run ? 'run' : 'go' ?>"<?= $ps ? ' style="border-left:12px solid ' . axca_h($ps['color']) . '"' : '' ?>>
    <div class="row"><h2><?= axca_h($t['ad']) ?></h2>
      <?php if ($ps): ?><span class="pill" style="background:<?= axca_h($ps['color']) ?>"><i class="bi <?= axca_h($ps['icon']) ?>"></i> <?= (int)$ps['no'] ?>/<?= (int)$ps['total'] ?> · <?= axca_h($ps['label']) ?></span><?php endif; ?>
      <span class="pill" style="background:<?= $run ? '#1d4f9a' : '#7a3a10' ?>"><?= $run ? 'İcrada' : 'Sırası çatıb' ?></span>
      <span style="margin-left:auto;font-size:22px"><?= (int)($t['prio'] ?? 0) === 1 ? '<span class="pill" style="background:#c0392b;color:#fff">🔥 TƏCİLİ</span> ' : '' ?>Sifariş <b><?= axca_h($t['kod']) ?></b></span></div>
    <div class="meta">
      <?= axca_h($t['pname'] !== '' ? $t['pname'] : '') ?>
      <?= $specs ? ' · ' . axca_h(implode(', ', $specs)) . ' sm' : '' ?>
      <?= $col ? ' · ' . axca_h(implode(' / ', $col)) : '' ?>
      <?php if (trim((string)$t['aciqlama']) !== ''): ?><br><i class="bi bi-chat-left-text"></i> <?= axca_h(mb_substr(trim((string)$t['aciqlama']), 0, 300)) ?><?php endif; ?>
      <?php if ($run): ?><br>Başladı: <?= axca_h(substr((string)$t['baslama'], 11, 5)) ?><?php if ((int)$t['icraci'] > 0): ?> · icraçı: <b><?= axca_h($users[(int)$t['icraci']]['login'] ?? '—') ?></b><?php endif; ?><?php endif; ?>
    </div>
    <form method="post" class="row" style="margin-top:16px">
      <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
      <?php $scr2 = st_task_screen((string)$t['nov']); if ($run && $scr2): ?>
        <a class="big start" style="text-decoration:none;display:inline-block;text-align:center" href="<?= axca_h($scr2[0]) ?>?t=<?= (int)$t['id'] ?>&s=<?= $sid ?>&k=<?= axca_h(urlencode($key)) ?>"><i class="bi bi-clipboard2-data"></i> <?= axca_h($scr2[1]) ?></a>
        <button class="sm" name="do" value="finish" type="submit" onclick="return confirm('Ekransız bitirilsin?')" style="background:#334566"><?= axca_h($scr2[2]) ?></button>
      <?php elseif ($run): ?><button class="big fin" name="do" value="finish" type="submit"><i class="bi bi-check2-circle"></i> Bitir</button>
      <?php else: ?><button class="big start" name="do" value="start" type="submit"><i class="bi bi-play-fill"></i> Başla</button><?php endif; ?>
    </form>
  </div>
  <?php endforeach; ?>

  <?php if ($next): ?><h4>Növbəti işlər (<?= count($next) ?>)</h4>
  <?php foreach ($next as $t): ?>
    <?php $ps = st_paint_stage((string)$t['nov']); ?>
    <div class="task next"<?= $ps ? ' style="border-left:12px solid ' . axca_h($ps['color']) . '"' : '' ?>><div class="row"><h3><?= axca_h($t['ad']) ?></h3><?php if ($ps): ?><span class="pill" style="background:<?= axca_h($ps['color']) ?>"><?= (int)$ps['no'] ?>/<?= (int)$ps['total'] ?> · <?= axca_h($ps['label']) ?></span><?php endif; ?><span class="pill" style="background:#334155">Gözləyir</span>
      <span style="margin-left:auto"><?= (int)($t['prio'] ?? 0) === 1 ? '<span class="pill" style="background:#c0392b;color:#fff">🔥 TƏCİLİ</span> ' : '' ?>Sifariş <b><?= axca_h($t['kod']) ?></b></span></div>
      <div class="meta" style="font-size:15px"><?= axca_h($t['pname']) ?> · əvvəlki mərhələ bitəndən sonra aktiv olacaq</div></div>
  <?php endforeach; endif; ?>
</div>
<script>
(function(){
  var c=document.getElementById('clk');
  setInterval(function(){var d=new Date();c.textContent=('0'+d.getHours()).slice(-2)+':'+('0'+d.getMinutes()).slice(-2);},15000);
  // 20 saniyədən bir yenilə (PIN yazılırkən yox)
  setInterval(function(){ var a=document.activeElement; if(a&&a.tagName==='INPUT'&&a.value) return; location.reload(); }, 20000);
})();
</script>
</body></html>
