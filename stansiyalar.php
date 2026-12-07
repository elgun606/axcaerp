<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/sex_lib.php';

$ready = tk_ensure($conn); if ($ready) tk_backfill_kenar($conn);
$uid = (int)($_SESSION['user_id'] ?? 0);
$users = tk_users($conn);
$flash = $_SESSION['stn_flash'] ?? null; unset($_SESSION['stn_flash']);
function stn_back(bool $ok, string $m, int $open = 0): void { $_SESSION['stn_flash'] = [$ok, $m]; header('Location: stansiyalar.php' . ($open ? '?o=' . $open : '')); exit; }

if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) stn_back(false, 'Sessiya xətası, səhifəni yeniləyin.');
    $do = (string)($_POST['do'] ?? ''); $sid = (int)($_POST['sid'] ?? 0);
    if ($do === 'test') { $on = !empty($_POST['on']); st_set_test($conn, $on); stn_back(true, $on ? 'TEST rejimi açıldı: hər masada siyahıdakı ilk işçi işdə sayılır.' : 'TEST rejimi söndürüldü: yenə davamiyyətə görə.'); }
    if ($do === 'sex_token') { sx_token($conn, true); stn_back(true, 'Sex ekranının yeni linki yaradıldı. Köhnə link işləməyəcək.'); }
    $all = st_all($conn);
    if ($do === 'add') {
        $ad = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ad'] ?? '')));
        if ($ad === '' || mb_strlen($ad) > 80) stn_back(false, 'Masanın adını yazın.');
        $tok = st_token(); $sira = count($all) + 1;
        $s = $conn->prepare('INSERT INTO stansiyalar (ad, token, sira, aktiv) VALUES (?,?,?,1)');
        $s->bind_param('ssi', $ad, $tok, $sira); $s->execute(); $new = (int)$conn->insert_id; $s->close();
        stn_back(true, 'Masa yaradıldı: ' . $ad . '. İndi işçiləri əlavə edin.', $new);
    }
    if (!isset($all[$sid])) stn_back(false, 'Masa tapılmadı.');
    if ($do === 'rename') {
        $ad = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ad'] ?? '')));
        if ($ad === '' || mb_strlen($ad) > 80) stn_back(false, 'Ad boş ola bilməz.', $sid);
        $s = $conn->prepare('UPDATE stansiyalar SET ad=?, aktiv=? WHERE id=?'); $ak = !empty($_POST['aktiv']) ? 1 : 0; $s->bind_param('sii', $ad, $ak, $sid); $s->execute(); $s->close();
        stn_back(true, 'Yadda saxlandı.', $sid);
    } elseif ($do === 'daimi') {
        $u = (int)($_POST['user'] ?? 0);
        if ($u > 0 && !isset($users[$u])) stn_back(false, 'İstifadəçi tapılmadı.', $sid);
        $conn->query("UPDATE stansiyalar SET daimi_user=$u WHERE id=$sid");
        if ($u > 0) $conn->query("INSERT IGNORE INTO stansiya_isciler (stansiya_id, user_id, sira) VALUES ($sid, $u, 0)");
        stn_back(true, $u > 0 ? 'Daimi usta təyin olundu: ' . $users[$u]['login'] . '. Artıq hər gün həmişə o olacaq.' : 'Daimi usta ləğv edildi, yenə davamiyyətə görə.', $sid);
    } elseif ($do === 'del') {
        $conn->query("DELETE FROM stansiya_isciler WHERE stansiya_id=$sid"); $conn->query("DELETE FROM stansiya_teyin WHERE stansiya_id=$sid");
        $conn->query("UPDATE kateqoriya_is_emrleri SET stansiya_id=0 WHERE stansiya_id=$sid"); $conn->query("UPDATE sifaris_tapshiriq SET stansiya_id=0 WHERE stansiya_id=$sid");
        $conn->query("DELETE FROM stansiyalar WHERE id=$sid");
        stn_back(true, 'Masa silindi. Ona bağlı addımlar "masasız" qaldı.');
    } elseif ($do === 'regen') {
        $tok = st_token(); $conn->query("UPDATE stansiyalar SET token='$tok' WHERE id=$sid");
        stn_back(true, 'Yeni link yaradıldı. Monitorda köhnə link işləməyəcək, yenisini açın.', $sid);
    } elseif ($do === 'madd') {
        $u = (int)($_POST['user'] ?? 0);
        if (!isset($users[$u])) stn_back(false, 'İstifadəçi seçin.', $sid);
        $n = (int)(d_one($conn, "SELECT COALESCE(MAX(sira),0)+1 AS n FROM stansiya_isciler WHERE stansiya_id=$sid")['n'] ?? 1);
        $conn->query("INSERT IGNORE INTO stansiya_isciler (stansiya_id, user_id, sira) VALUES ($sid, $u, $n)");
        stn_back(true, $users[$u]['login'] . ' siyahıya əlavə olundu.', $sid);
    } elseif ($do === 'mdel') {
        $u = (int)($_POST['user'] ?? 0); $conn->query("DELETE FROM stansiya_isciler WHERE stansiya_id=$sid AND user_id=$u");
        stn_back(true, 'Siyahıdan çıxarıldı.', $sid);
    } elseif ($do === 'mmove') {
        $u = (int)($_POST['user'] ?? 0); $dir = ($_POST['dir'] ?? '') === 'up' ? -1 : 1;
        $order = st_members($conn, $sid); $i = array_search($u, $order, true);
        if ($i !== false && isset($order[$i + $dir])) { [$order[$i], $order[$i + $dir]] = [$order[$i + $dir], $order[$i]]; foreach ($order as $k => $id) $conn->query('UPDATE stansiya_isciler SET sira=' . ($k + 1) . " WHERE stansiya_id=$sid AND user_id=" . (int)$id); }
        stn_back(true, 'Sıra dəyişdi.', $sid);
    } elseif ($do === 'now') {
        $u = (int)($_POST['user'] ?? 0);
        if ($u > 0 && !isset($users[$u])) stn_back(false, 'İstifadəçi tapılmadı.', $sid);
        $conn->query("INSERT INTO stansiya_teyin (stansiya_id, user_id, tarix, created_by, created_at) VALUES ($sid, $u, CURDATE(), $uid, NOW())");
        stn_back(true, $u > 0 ? 'İndi masaya təyin olundu: ' . $users[$u]['login'] : 'Avtomatik rejimə qayıdıldı (davamiyyətə görə).', $sid);
    } elseif ($do === 'pin') {
        $u = (int)($_POST['user'] ?? 0);
        if (!isset($users[$u])) stn_back(false, 'İstifadəçi tapılmadı.', $sid);
        $e = st_pin_set($conn, $u, (string)($_POST['pin'] ?? ''));
        stn_back($e === '', $e === '' ? 'PIN yadda saxlandı: ' . $users[$u]['login'] : $e, $sid);
    }
    stn_back(false, 'Əməliyyat tanınmadı.');
}

$stations = $ready ? st_all($conn) : [];
$open = (int)($_GET['o'] ?? 0);
$present = st_present_today($conn);
$hasAtt = d_table($conn, 'isci_giris_cixis');

axca_layout_start('İş masaları', 'stansiya');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">İş masaları</h1><a class="btn ghost" href="is_saatlari.php"><i class="bi bi-clock-history"></i> İş saatları</a></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px">Hər iş masasının (kəsim mişarı, hesabat masası...) üstündə monitor qoyulur. Masaya <b>bu gün işə gəlmiş</b> siyahıdakı ilk işçi avtomatik təyin olunur. Gəlməyibsə növbəti işçiyə keçir. İstəsəniz "İndi təyin et" ilə dərhal özünüz seçə bilərsiniz.</div>
<?php if ($flash): ?><div class="warn" style="background:<?= $flash[0] ? '#e8f7ee;color:#116b35;border-color:#9ad3b0' : '#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($flash[1]) ?></div><?php endif; ?>
<?php $tm = st_test_mode($conn);
$sxUrl = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\') . '/sex_ekran.php?k=' . urlencode(sx_token($conn)); ?>
<div class="card" style="margin-bottom:12px">
  <b><i class="bi bi-megaphone"></i> Sex ekranı (ümumi çağırış monitoru)</b>
  <div class="muted" style="font-size:13px;margin:4px 0 8px">Sexdəki bir monitorda açıq qalır. Köməkçi təyin olunanda «<b>İşçi → masa</b>» yazılır və səslə elan olunur: «Ismixan, Yığım masasına yaxınlaş». Asistentə «Ismixanı kəsim masasına çağır» da deyə bilərsiniz.</div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input class="inp" readonly value="<?= axca_h($sxUrl) ?>" style="flex:1;min-width:260px" onclick="this.select()">
    <a class="btn" href="<?= axca_h($sxUrl) ?>" target="_blank"><i class="bi bi-box-arrow-up-right"></i> Aç</a>
    <button class="btn ghost" type="button" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.u);this.textContent='Köçürüldü'" data-u="<?= axca_h($sxUrl) ?>"><i class="bi bi-clipboard"></i> Köçür</button>
    <form method="post" onsubmit="return confirm('Yeni link yaransın? Monitordakı köhnə link işləməyəcək.')" style="margin:0"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="sex_token"><button class="btn ghost" type="submit">Yenilə</button></form>
  </div>
  <div class="muted" style="font-size:12px;margin-top:6px">Monitorda ekranı bir dəfə toxunub «Səsi aktiv et» basın (brauzer başqa cür səsə icazə vermir). Chrome-u <code>--autoplay-policy=no-user-gesture-required</code> ilə açsanız toxunuş da lazım olmur.</div>
</div>
<div class="card" style="margin-bottom:12px;<?= $tm ? 'border-color:#f2a600;background:#fff8e6;color:#5c4400' : '' ?>">
  <form method="post" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="test"><input type="hidden" name="on" value="<?= $tm ? '' : '1' ?>">
    <b><i class="bi bi-wrench-adjustable"></i> Test rejimi: <?= $tm ? 'AÇIQDIR' : 'söndürülüb' ?></b>
    <span style="font-size:13px"><?= $tm ? 'Davamiyyət yoxlanmır, hər masada siyahıdakı ilk işçi işdə sayılır. Sistem işləyəndən sonra söndürün.' : 'Davamiyyət cihazı qoşulmayıbsa, sistemi yoxlamaq üçün açın: siyahıdakı ilk işçi işdə sayılacaq.' ?></span>
    <button class="btn <?= $tm ? '' : 'ghost' ?>" type="submit" style="margin-left:auto"><?= $tm ? 'Testi söndür' : 'Testi aç' ?></button>
  </form>
</div>
<?php if (!$hasAtt): ?><div class="warn">Davamiyyət cədvəli (isci_giris_cixis) bazada tapılmadı: avtomatik təyin işləməyəcək, yalnız "İndi təyin et" və PIN ilə giriş mümkündür.</div><?php endif; ?>
<?php if (!$ready): ?><div class="warn" style="background:#fdecea;color:#7f1d1d">Cədvəllər yaradıla bilmədi.</div><?php else: ?>

<section class="card" style="margin-top:12px">
  <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="add">
    <input class="inp" name="ad" maxlength="80" required placeholder="Yeni masa adı, məs. Kəsim mişarı" style="flex:1;min-width:220px">
    <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Masa əlavə et</button>
  </form>
</section>

<?php if (!$stations): ?><div class="card" style="margin-top:12px">Hələ masa yoxdur. Yuxarıdan əlavə edin (məsələn: Kəsim mişarı, Hesabat masası, PVS, Yığım).</div><?php endif; ?>

<?php foreach ($stations as $sid => $st):
    $mem = st_members($conn, $sid); $cur = st_current($conn, $sid);
    $srcL = ['manual' => 'admin təyin edib', 'auto' => 'bu gün işə gəlib', 'daimi' => 'daimi usta', 'test' => 'test rejimi', 'none' => ''][$cur['src']];
    $isOpen = $open === $sid || count($stations) === 1;
    $url = st_url($st);
    $busy = (int)(d_one($conn, "SELECT COUNT(*) AS n FROM sifaris_tapshiriq WHERE stansiya_id=$sid AND status IN ('aktiv','icrada')")['n'] ?? 0);
?>
<details class="card" style="margin-top:12px"<?= $isOpen ? ' open' : '' ?>>
  <summary style="cursor:pointer;list-style:none;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <i class="bi bi-display" style="font-size:20px"></i><b style="font-size:17px"><?= axca_h($st['ad']) ?></b>
    <?php if (!(int)$st['aktiv']): ?><span class="pill" style="background:#eceff3;color:#5b6573">Passiv</span><?php endif; ?>
    <?php if ($cur['uid']): ?><span class="pill" style="background:#dff5e7;color:#116b35"><i class="bi bi-person-check"></i> <?= axca_h($users[$cur['uid']]['login'] ?? '—') ?> · <?= axca_h($srcL) ?></span>
    <?php else: ?><span class="pill" style="background:#fdecea;color:#7f1d1d">Bu gün usta yoxdur</span><?php endif; ?>
    <?php if ($busy): ?><span class="pill" style="background:#e0efff;color:#1757ac"><?= $busy ?> aktiv iş</span><?php endif; ?>
    <span style="display:inline-flex;gap:6px;margin-left:auto" onclick="event.stopPropagation()">
      <a class="btn ghost" href="<?= axca_h($url) ?>" target="_blank" rel="noopener" title="Monitoru aç" onclick="event.stopPropagation()" style="padding:4px 9px"><i class="bi bi-box-arrow-up-right"></i></a>
      <button class="btn ghost" type="button" title="Linki kopyala" style="padding:4px 9px" onclick="event.preventDefault();event.stopPropagation();navigator.clipboard&&navigator.clipboard.writeText(this.dataset.u);this.innerHTML='<i class=&quot;bi bi-check2&quot;></i>'" data-u="<?= axca_h($url) ?>"><i class="bi bi-clipboard"></i></button>
    </span>
    <small class="muted"><i class="bi bi-chevron-down"></i></small>
  </summary>

  <div style="margin-top:14px">
    <div class="lbl" style="margin-top:0">Daimi usta <span class="muted" style="font-weight:400">(seçilsə, bu masada həmişə o olur, davamiyyətə baxılmır, hər gün dəyişmək lazım deyil)</span></div>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:6px">
      <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="daimi"><input type="hidden" name="sid" value="<?= $sid ?>">
      <select class="inp" name="user"><option value="0">Yoxdur (davamiyyətə görə avtomatik)</option>
        <?php foreach ($users as $u => $x): ?><option value="<?= $u ?>" <?= (int)($st['daimi_user'] ?? 0) === $u ? 'selected' : '' ?>><?= axca_h($x['login']) ?></option><?php endforeach; ?></select>
      <button class="btn" type="submit"><i class="bi bi-pin-angle"></i> Daimi təyin et</button>
    </form>
    <div class="lbl">Bu gün kim işləsin?</div>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="now"><input type="hidden" name="sid" value="<?= $sid ?>">
      <select class="inp" name="user"><option value="0">Avtomatik (davamiyyətə görə)</option>
        <?php foreach ($users as $u => $x): ?><option value="<?= $u ?>" <?= $cur['src'] === 'manual' && $cur['uid'] === $u ? 'selected' : '' ?>><?= axca_h($x['login']) ?><?= isset($present[$u]) ? ' ✓ işdədir' : '' ?></option><?php endforeach; ?></select>
      <button class="btn" type="submit"><i class="bi bi-lightning-charge"></i> İndi təyin et</button>
      <span class="muted" style="font-size:12px">Təyinat yalnız bu gün üçün keçərlidir. Sabah yenə avtomatik olacaq.</span>
    </form>

    <div class="lbl">İşçilər (üstünlük sırası ilə: 1-ci əsas usta, sonrakılar ehtiyat)</div>
    <div style="overflow-x:auto"><table class="rt" style="width:100%">
      <thead><tr><th>№</th><th>İşçi</th><th>Bu gün</th><th>PIN</th><th></th></tr></thead><tbody>
      <?php foreach ($mem as $i => $u): $pin = st_pin_of($conn, $u); ?>
        <tr>
          <td data-l="№"><?= $i + 1 ?></td>
          <td data-l="İşçi"><b><?= axca_h($users[$u]['login'] ?? '—') ?></b><?= $cur['uid'] === $u ? ' <span class="tag">indi masada</span>' : '' ?></td>
          <td data-l="Bu gün"><?= isset($present[$u]) ? '<span class="pill" style="background:#dff5e7;color:#116b35">işdədir ' . axca_h(substr($present[$u], 11, 5)) . '</span>' : '<span class="pill" style="background:#eceff3;color:#5b6573">gəlməyib</span>' ?></td>
          <td data-l="PIN">
            <form method="post" style="display:flex;gap:4px;align-items:center">
              <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="pin"><input type="hidden" name="sid" value="<?= $sid ?>"><input type="hidden" name="user" value="<?= $u ?>">
              <input class="inp" name="pin" value="<?= axca_h($pin) ?>" placeholder="yoxdur" maxlength="16" style="width:90px"><button class="btn ghost" type="submit" style="padding:6px 10px"><i class="bi bi-check2"></i></button>
            </form></td>
          <td style="white-space:nowrap">
            <?php foreach (['up' => 'bi-arrow-up', 'down' => 'bi-arrow-down'] as $d => $ic): ?>
            <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mmove"><input type="hidden" name="sid" value="<?= $sid ?>"><input type="hidden" name="user" value="<?= $u ?>"><input type="hidden" name="dir" value="<?= $d ?>"><button class="btn ghost" type="submit"><i class="bi <?= $ic ?>"></i></button></form>
            <?php endforeach; ?>
            <form method="post" style="display:inline" onsubmit="return confirm('Siyahıdan çıxarılsın?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mdel"><input type="hidden" name="sid" value="<?= $sid ?>"><input type="hidden" name="user" value="<?= $u ?>"><button class="btn danger" type="submit"><i class="bi bi-x-lg"></i></button></form>
          </td></tr>
      <?php endforeach; if (!$mem): ?><tr><td colspan="5" class="muted">Hələ işçi yoxdur. Aşağıdan əlavə edin.</td></tr><?php endif; ?>
      </tbody></table></div>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
      <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="madd"><input type="hidden" name="sid" value="<?= $sid ?>">
      <select class="inp" name="user"><option value="0">İşçi seç...</option><?php foreach ($users as $u => $x): if (in_array($u, $mem, true)) continue; ?><option value="<?= $u ?>"><?= axca_h($x['login']) ?></option><?php endforeach; ?></select>
      <button class="btn" type="submit"><i class="bi bi-person-plus"></i> Siyahıya əlavə et</button>
    </form>
    <div class="muted" style="font-size:12px;margin-top:6px">PIN: işçinin masada özünü tanıtması üçün (avtomatik təyin olunmayanda). Boş buraxsanız PIN olmaz.</div>

    <div class="lbl">Monitor linki</div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <input class="inp" readonly value="<?= axca_h($url) ?>" style="flex:1;min-width:260px" onclick="this.select()">
      <a class="btn" href="<?= axca_h($url) ?>" target="_blank"><i class="bi bi-box-arrow-up-right"></i> Aç</a>
      <button class="btn ghost" type="button" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.u);this.textContent='Köçürüldü'" data-u="<?= axca_h($url) ?>"><i class="bi bi-clipboard"></i> Köçür</button>
    </div>
    <div class="muted" style="font-size:12px;margin-top:6px">Bu linki masanın monitorunda açıb tam ekran (F11) saxlayın. Giriş tələb etmir, link gizlidir. Kimsə linki bilsə baxa bilər, ona görə kənara verməyin.</div>

    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px;align-items:center;border-top:1px solid var(--border);padding-top:12px">
      <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="rename"><input type="hidden" name="sid" value="<?= $sid ?>">
        <input class="inp" name="ad" value="<?= axca_h($st['ad']) ?>" maxlength="80" style="width:220px">
        <label class="chipcb"><input type="checkbox" name="aktiv" value="1" <?= (int)$st['aktiv'] ? 'checked' : '' ?>><span>Aktiv</span></label>
        <button class="btn ghost" type="submit"><i class="bi bi-check2"></i> Saxla</button>
      </form>
      <form method="post" onsubmit="return confirm('Yeni link yaransın? Monitordakı köhnə link işləməyəcək.')" style="margin-left:auto"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="regen"><input type="hidden" name="sid" value="<?= $sid ?>"><button class="btn ghost" type="submit"><i class="bi bi-arrow-repeat"></i> Linki yenilə</button></form>
      <form method="post" onsubmit="return confirm('Masa silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="del"><input type="hidden" name="sid" value="<?= $sid ?>"><button class="btn danger" type="submit"><i class="bi bi-trash"></i> Masanı sil</button></form>
    </div>
  </div>
</details>
<?php endforeach; ?>
<?php endif; ?>
<?php axca_layout_end();
