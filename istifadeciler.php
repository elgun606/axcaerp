<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$meId = (int)($_SESSION['user_id'] ?? 0);
$meSuper = strtolower((string)($_SESSION['rol'] ?? '')) === 'superadmin';
$hasUR = d_table($conn, 'user_roles') && d_col($conn, 'user_roles', 'user_id') && d_col($conn, 'user_roles', 'rol');
require_once __DIR__ . '/inc/izn_lib.php'; $roleOpts = ['usta', 'admin', ...IZ_ROL];
if (d_table($conn, 'user_roles_list') && d_col($conn, 'user_roles_list', 'rol')) foreach (d_rows($conn, 'SELECT rol FROM user_roles_list ORDER BY rol ASC') as $r) $roleOpts[] = (string)$r['rol'];
$roleOpts = array_values(array_unique(array_filter($roleOpts)));
$isAdminRole = fn(string $r) => in_array(strtolower($r), ['admin', 'superadmin'], true);
$ok = ''; $err = '';
if (!empty($_SESSION['us_flash'])) { $ok = (string)$_SESSION['us_flash']; unset($_SESSION['us_flash']); }
function us_back(string $m): void { $_SESSION['us_flash'] = $m; header('Location: istifadeciler.php'); exit; }

/** Rolu user_roles_list-dən və iş əmri şablonlarından çıxar (müqayisə PHP-də, İ/I fərqi olmasın). */
function us_role_delete(mysqli $c, string $nn): void {
    if (d_table($c, 'user_roles_list')) foreach (d_rows($c, 'SELECT id, rol FROM user_roles_list') as $r) if (tk_role_norm((string)$r['rol']) === $nn) $c->query('DELETE FROM user_roles_list WHERE id=' . (int)$r['id']);
    foreach (['kateqoriya_is_emrleri', 'sifaris_tapshiriq'] as $t) if (d_table($c, $t)) foreach (d_rows($c, "SELECT id, rollar FROM $t WHERE rollar LIKE '%|" . $c->real_escape_string($nn) . "|%'") as $r)
        $c->query("UPDATE $t SET rollar='" . $c->real_escape_string(tk_roles_pack(array_diff(tk_roles_unpack((string)$r['rollar']), [$nn]))) . "' WHERE id=" . (int)$r['id']);
}

function us_forget(mysqli $c, int $uid): void {
    foreach (['kateqoriya_is_emrleri', 'sifaris_tapshiriq'] as $t) {
        if (!d_table($c, $t)) continue;
        foreach (d_rows($c, "SELECT id, usta_ids FROM $t WHERE FIND_IN_SET($uid, REPLACE(usta_ids,' ',''))") as $r) {
            $left = array_values(array_filter(array_map('intval', explode(',', (string)$r['usta_ids'])), fn($x) => $x !== $uid));
            $c->query("UPDATE $t SET usta_ids='" . implode(',', $left) . "' WHERE id=" . (int)$r['id']);
        }
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $err = 'Sessiya xətası, səhifəni yeniləyin.';
    else {
        $do = (string)($_POST['do'] ?? '');
        $users = []; foreach (d_rows($conn, 'SELECT id, login, rol FROM users') as $r) $users[(int)$r['id']] = $r;

        if ($do === 'role_add') {
            $rn = trim(preg_replace('/\s+/u', ' ', (string)($_POST['rol_ad'] ?? '')));
            $exists = array_key_exists(tk_role_norm($rn), tk_all_roles($conn));
            if ($rn === '' || mb_strlen($rn) > 50 || strpos($rn, '|') !== false || strpos($rn, ',') !== false) $err = 'Rol adı 1-50 simvol olmalıdır (vergül və | olmaz).';
            elseif ($exists) $err = 'Bu rol artıq var.';
            elseif (!d_table($conn, 'user_roles_list')) $err = 'Rol cədvəli tapılmadı.';
            else { $st = $conn->prepare('INSERT INTO user_roles_list (rol) VALUES (?)'); $st->bind_param('s', $rn); $st->execute(); $st->close(); us_back('Rol əlavə olundu: ' . $rn); }
        } elseif ($do === 'role_del_bulk') {
            $names = array_values(array_unique(array_map('strval', (array)($_POST['rol_names'] ?? []))));
            $done = 0;
            $hold = tk_role_holders($conn);
            foreach ($names as $rn) {
                $nn = tk_role_norm($rn);
                if ($nn === '' || in_array($nn, ['admin', 'superadmin', 'usta'], true) || ($hold[$nn] ?? 0) > 0) continue;
                us_role_delete($conn, $nn); $done++;
            }
            us_back($done > 0 ? $done . ' istifadəsiz rol silindi.' : 'Silinəcək istifadəsiz rol tapılmadı.');
        } elseif ($do === 'role_del') {
            $rn = (string)($_POST['rol_ad'] ?? ''); $nn = tk_role_norm($rn);
            $held = tk_role_holders($conn)[$nn] ?? 0;
            if (in_array($nn, ['admin', 'superadmin', 'usta'], true)) $err = 'Sistem rolunu silmək olmaz.';
            elseif ($held > 0) $err = 'Bu rolu hələ ' . $held . ' istifadəçi daşıyır. Əvvəl onları dəyişin.';
            else { us_role_delete($conn, $nn); us_back('Rol silindi: ' . $rn . ' (iş əmri şablonlarından da çıxarıldı).'); }
        } elseif ($do === 'tg_kod') {
            require_once __DIR__ . '/inc/tg_baglanti_lib.php';
            $tid = (int)($_POST['id'] ?? 0);
            if (!isset($users[$tid])) $err = 'İstifadəçi tapılmadı.';
            else { $kod = tgb_kod_yarat($conn, $tid); us_back('Telegram kodu (' . $users[$tid]['login'] . '): ' . $kod . ' — işçi botla şəxsi söhbətində bu 6 rəqəmi 15 dəqiqə ərzində yazsın.'); }
        } elseif ($do === 'tg_unlink') {
            require_once __DIR__ . '/inc/tg_baglanti_lib.php';
            $tid = (int)($_POST['id'] ?? 0);
            if (!isset($users[$tid])) $err = 'İstifadəçi tapılmadı.';
            else { tgb_unlink($conn, $tid); us_back('Telegram bağlantısı silindi: ' . $users[$tid]['login']); }
        } elseif ($do === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $login = trim((string)($_POST['login'] ?? ''));
            $pass = (string)($_POST['sifre'] ?? '');
            $rol = trim((string)($_POST['rol'] ?? 'usta'));
            $extra = array_values(array_unique(array_filter(array_map('trim', (array)($_POST['roles'] ?? [])), fn($x) => $x !== '')));
            $dup = false; foreach ($users as $u) if ((int)$u['id'] !== $id && mb_strtolower((string)$u['login'], 'UTF-8') === mb_strtolower($login, 'UTF-8')) $dup = true;
            if (!preg_match('/^[\p{L}\p{N}._\- ]{2,50}$/u', $login)) $err = 'Login 2-50 simvol olmalıdır (hərf, rəqəm, nöqtə, tire).';
            elseif ($dup) $err = 'Bu login artıq var.';
            elseif ($id === 0 && strlen($pass) < 6) $err = 'Şifrə ən azı 6 simvol olmalıdır.';
            elseif ($id > 0 && $pass !== '' && strlen($pass) < 6) $err = 'Yeni şifrə ən azı 6 simvol olmalıdır.';
            elseif (strtolower($rol) === 'superadmin' && !$meSuper) $err = 'Superadmin rolunu yalnız superadmin verə bilər.';
            elseif ($id > 0 && !isset($users[$id])) $err = 'İstifadəçi tapılmadı.';
            elseif ($id > 0 && $id === $meId && !$isAdminRole($rol)) $err = 'Öz admin rolunuzu götürə bilməzsiniz.';
            else {
                if ($id > 0) {
                    if ($pass !== '') { $h = password_hash($pass, PASSWORD_DEFAULT); $st = $conn->prepare('UPDATE users SET login=?, rol=?, sifre=? WHERE id=?'); $st->bind_param('sssi', $login, $rol, $h, $id); }
                    else { $st = $conn->prepare('UPDATE users SET login=?, rol=? WHERE id=?'); $st->bind_param('ssi', $login, $rol, $id); }
                    $okq = $st->execute(); $st->close();
                } else {
                    $h = password_hash($pass, PASSWORD_DEFAULT);
                    $st = $conn->prepare('INSERT INTO users (login, sifre, rol) VALUES (?,?,?)'); $st->bind_param('sss', $login, $h, $rol);
                    $okq = $st->execute(); $id = (int)$st->insert_id; $st->close();
                }
                if (empty($okq)) $err = 'Yadda saxlanmadı: ' . $conn->error;
                else {
                    if ($hasUR) {
                        $conn->query("DELETE FROM user_roles WHERE user_id=$id");
                        $ins = $conn->prepare('INSERT INTO user_roles (user_id, rol) VALUES (?,?)');
                        if ($ins) { foreach ($extra as $x) { $ins->bind_param('is', $id, $x); $ins->execute(); } $ins->close(); }
                    }
                    us_back('İstifadəçi yadda saxlandı: ' . $login);
                }
            }
        } elseif ($do === 'delete') {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($i) => isset($users[$i]))));
            if (!$ids) $err = 'Silmək üçün istifadəçi seçilməyib.';
            elseif (in_array($meId, $ids, true)) $err = 'Özünüzü silə bilməzsiniz.';
            else {
                $left = 0; foreach ($users as $u) if (!in_array((int)$u['id'], $ids, true) && $isAdminRole((string)$u['rol'])) $left++;
                $needType = count($ids) > 3;
                if ($left < 1) $err = 'Ən azı bir admin qalmalıdır, bu silmə hamı adminləri aparır.';
                elseif ($needType && trim((string)($_POST['confirm'] ?? '')) !== 'SIL') $err = 'Çox istifadəçi silmək üçün təsdiq qutusuna SIL yazın.';
                else {
                    foreach ($ids as $i) {
                        if (!$meSuper && strtolower((string)$users[$i]['rol']) === 'superadmin') continue;
                        $conn->query("DELETE FROM users WHERE id=$i LIMIT 1");
                        if ($hasUR) $conn->query("DELETE FROM user_roles WHERE user_id=$i");
                        us_forget($conn, $i);
                    }
                    us_back(count($ids) . ' istifadəçi silindi.');
                }
            }
        }
    }
}

$list = d_rows($conn, 'SELECT id, login, rol FROM users ORDER BY id ASC');
$extraBy = [];
if ($hasUR) foreach (d_rows($conn, 'SELECT user_id, rol FROM user_roles ORDER BY rol') as $r) $extraBy[(int)$r['user_id']][] = (string)$r['rol'];
$usage = [];
foreach (['isci_giris_cixis', 'isci_odenisleri'] as $t) if (d_table($conn, $t) && d_col($conn, $t, 'user_id'))
    foreach (d_rows($conn, "SELECT user_id AS u, COUNT(*) AS n FROM $t GROUP BY user_id") as $r) $usage[(int)$r['u']] = ($usage[(int)$r['u']] ?? 0) + (int)$r['n'];
$editId = (int)($_GET['edit'] ?? 0); $newForm = isset($_GET['yeni']);
$f = ['id' => 0, 'login' => '', 'rol' => 'usta']; $fe = [];
foreach ($list as $u) if ((int)$u['id'] === $editId) { $f = $u; $fe = $extraBy[$editId] ?? []; }
if ($err !== '' && ($_POST['do'] ?? '') === 'save') { $f = ['id' => (int)($_POST['id'] ?? 0), 'login' => (string)($_POST['login'] ?? ''), 'rol' => (string)($_POST['rol'] ?? 'usta')]; $fe = (array)($_POST['roles'] ?? []); }
$showForm = $editId > 0 || $newForm || ($err !== '' && ($_POST['do'] ?? '') === 'save');
$rolesAll = tk_all_roles($conn);
$roleCount = [];
foreach ($list as $u) { foreach (array_unique(array_merge([tk_role_norm((string)$u['rol'])], array_map('tk_role_norm', $extraBy[(int)$u['id']] ?? []))) as $rn) if ($rn !== '') $roleCount[$rn] = ($roleCount[$rn] ?? 0) + 1; }
$nAdmin = count(array_filter($list, fn($u) => $isAdminRole((string)$u['rol'])));

axca_layout_start('İstifadəçilər', 'users');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <h1 style="margin:0">İstifadəçilər</h1>
  <a class="btn" href="istifadeciler.php?yeni=1#forma" style="margin-left:auto"><i class="bi bi-person-plus"></i> Yeni istifadəçi</a>
</div>
<?php if ($ok): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($ok) ?></div><?php endif; ?>
<?php if ($err): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0"><?= axca_h($err) ?></div><?php endif; ?>

<?php if ($editId > 0 && $f['login'] !== ''): require_once __DIR__ . '/inc/tg_baglanti_lib.php'; $tgAd = tgb_bagli_ad($conn, $editId); ?>
<section class="card" style="margin-top:12px">
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><i class="bi bi-telegram"></i> <b>Telegram bağlantısı</b>
    <span class="muted">— <?= $tgAd !== null ? 'bağlıdır (' . axca_h($tgAd) . ')' : 'bağlı deyil' ?></span></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
    <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="tg_kod"><input type="hidden" name="id" value="<?= (int)$editId ?>">
      <button class="btn" type="submit"><i class="bi bi-key"></i> Kod yarat</button></form>
    <?php if ($tgAd !== null): ?>
    <form method="post" onsubmit="return confirm('Telegram bağlantısı silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="tg_unlink"><input type="hidden" name="id" value="<?= (int)$editId ?>">
      <button class="btn danger" type="submit"><i class="bi bi-x-circle"></i> Bağlantını sil</button></form>
    <?php endif; ?>
  </div>
  <div class="muted" style="font-size:13px;margin-top:8px">Kod yaradın, işçi botla şəxsi söhbətində həmin 6 rəqəmi yazsın. Kod 15 dəqiqə etibarlıdır.</div>
</section>
<?php endif; ?>

<div class="grid" style="margin-top:12px">
  <div class="card kpi"><div class="l">Ümumi</div><div class="v"><?= count($list) ?></div></div>
  <div class="card kpi"><div class="l">Admin</div><div class="v"><?= $nAdmin ?></div></div>
  <div class="card kpi"><div class="l">Usta və digər</div><div class="v"><?= count($list) - $nAdmin ?></div></div>
</div>

<?php
$activeRoles = []; $unusedRoles = [];
foreach ($rolesAll as $rn => $rl) { if (($roleCount[$rn] ?? 0) > 0 || in_array($rn, ['admin', 'usta'], true)) $activeRoles[$rn] = $rl; else $unusedRoles[$rn] = $rl; }
?>
<section class="card" style="margin-top:12px">
  <details<?= $err !== '' && strpos($err, 'rol') !== false ? ' open' : '' ?>>
    <summary style="cursor:pointer;font-weight:700;font-size:16px;list-style:none;display:flex;align-items:center;gap:8px"><i class="bi bi-diagram-2"></i> Rollar
      <span class="muted" style="font-weight:400;font-size:13px">(<?= count($activeRoles) ?> istifadə olunur<?= $unusedRoles ? ', ' . count($unusedRoles) . ' istifadəsiz' : '' ?>)</span><i class="bi bi-chevron-down" style="margin-left:auto"></i></summary>
    <div class="muted" style="font-size:13px;margin:10px 0">Rol = adamlar qrupu (Sex rəisi, Dizayner, Usta...). Tapşırıqlar rola görə yönlənir. Köhnə sistemdəki "LAMİNANT KƏSİM" kimi rollar əslində iş əmri adlarıdır, onlara ehtiyac yoxdur, aşağıdan silə bilərsiniz.</div>
    <div class="lbl">İstifadə olunan rollar</div>
    <div class="chips" style="margin:6px 0 12px">
      <?php foreach ($activeRoles as $rn => $rl): ?><span class="pill" style="background:var(--border);color:var(--text);padding:5px 12px;font-size:13px"><?= axca_h($rl) ?> <small class="muted">(<?= (int)($roleCount[$rn] ?? 0) ?>)</small></span><?php endforeach; ?>
    </div>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="role_add">
      <input name="rol_ad" maxlength="50" placeholder="Yeni rol: məs. Sex rəisi" required style="flex:1;min-width:200px;padding:9px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text)">
      <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Rol əlavə et</button></form>
    <?php if ($unusedRoles): ?>
    <form method="post" onsubmit="return confirm('Seçilən rollar silinsin? Bu rolu heç kim daşımır.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="role_del_bulk">
      <div class="lbl" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">İstifadəsiz rollar (heç kimin rolu deyil)
        <button type="button" class="btn ghost" style="padding:3px 10px;font-size:12px" onclick="document.querySelectorAll('.unR').forEach(function(c){c.checked=true})">Hamısını seç</button>
        <button type="submit" class="btn danger" style="padding:3px 10px;font-size:12px"><i class="bi bi-trash"></i> Seçilənləri sil</button></div>
      <div class="chips" style="margin-top:8px"><?php foreach ($unusedRoles as $rn => $rl): ?><label class="chipcb"><input type="checkbox" class="unR" name="rol_names[]" value="<?= axca_h($rl) ?>"><span><?= axca_h($rl) ?></span></label><?php endforeach; ?></div>
    </form>
    <?php endif; ?>
  </details>
</section>

<?php if ($showForm): ?>
<section class="card" id="forma" style="margin-top:12px;border-color:var(--s1,#257de0)">
  <h3 style="margin-top:0"><?= $f['id'] ? 'İstifadəçini dəyiş: ' . axca_h($f['login']) : 'Yeni istifadəçi' ?></h3>
  <form method="post" action="istifadeciler.php" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
    <div class="fgrid">
      <label>Login (ustanın adı)<input name="login" value="<?= axca_h($f['login']) ?>" maxlength="50" required autofocus></label>
      <label>Şifrə <?= $f['id'] ? '<span class="muted">(dəyişmək istəmirsinizsə boş qoyun)</span>' : '' ?><input type="text" name="sifre" <?= $f['id'] ? '' : 'required' ?> minlength="6" autocomplete="new-password" placeholder="ən azı 6 simvol"></label>
      <label>Əsas rol
        <select name="rol" style="width:100%;padding:10px;margin-top:4px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text)">
          <?php foreach (array_unique(array_merge($roleOpts, [(string)$f['rol']])) as $r): if ($r === '') continue; ?>
            <option value="<?= axca_h($r) ?>" <?= strtolower($r) === strtolower((string)$f['rol']) ? 'selected' : '' ?>><?= axca_h($r) ?></option>
          <?php endforeach; ?>
        </select></label>
    </div>
    <?php if ($hasUR && $roleOpts): ?>
    <div class="lbl" style="margin-top:12px">Əlavə rollar (istəyə bağlı)</div>
    <div class="chips"><?php foreach ($roleOpts as $r): ?><label class="chipcb"><input type="checkbox" name="roles[]" value="<?= axca_h($r) ?>" <?= in_array($r, $fe, true) ? 'checked' : '' ?>><span><?= axca_h($r) ?></span></label><?php endforeach; ?></div>
    <?php endif; ?>
    <div style="display:flex;gap:8px;margin-top:14px"><button class="btn" type="submit"><i class="bi bi-check2"></i> Yadda saxla</button><a class="btn ghost" href="istifadeciler.php">Ləğv et</a></div>
  </form>
</section>
<?php endif; ?>

<section class="card" style="margin-top:12px">
  <form method="post" action="istifadeciler.php" id="delForm" onsubmit="return usConfirm()">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="delete">
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
      <input type="search" placeholder="Axtar…" style="flex:1;min-width:160px;padding:9px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text)" oninput="var q=this.value.toLowerCase();document.querySelectorAll('#ut tbody tr').forEach(function(r){r.style.display=r.textContent.toLowerCase().indexOf(q)>-1?'':'none'})">
      <button type="button" class="btn ghost" onclick="usPick(false)">Adminlər xaric hamısını seç</button>
      <button type="button" class="btn ghost" onclick="usPick(null)">Seçimi təmizlə</button>
      <input type="text" name="confirm" id="usConf" placeholder="4-dən çox üçün SIL yazın" style="width:190px;padding:9px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text)">
      <button type="submit" class="btn danger"><i class="bi bi-trash"></i> Seçilənləri sil (<span id="usCnt">0</span>)</button>
    </div>
    <div style="overflow-x:auto"><table class="rt" id="ut" style="width:100%">
      <thead><tr><th></th><th>ID</th><th>Login</th><th>Əsas rol</th><th>Əlavə rollar</th><th>Qeydlər</th><th></th></tr></thead><tbody>
      <?php foreach ($list as $u): $adm = $isAdminRole((string)$u['rol']); $self = (int)$u['id'] === $meId; ?>
        <tr>
          <td><input type="checkbox" class="usC" name="ids[]" value="<?= (int)$u['id'] ?>" data-admin="<?= $adm ? 1 : 0 ?>" <?= $self ? 'disabled title="Özünüzü silə bilməzsiniz"' : '' ?> onchange="usCount()"></td>
          <td data-l="ID"><?= (int)$u['id'] ?></td>
          <td data-l="Login"><b><?= axca_h($u['login']) ?></b><?= $self ? ' <span class="tag">siz</span>' : '' ?></td>
          <td data-l="Rol"><span class="pill" style="background:<?= $adm ? '#fff1e6;color:#b4500f' : 'var(--border);color:var(--text)' ?>"><?= axca_h($u['rol'] !== '' ? $u['rol'] : '—') ?></span></td>
          <td data-l="Əlavə"><?php foreach ($extraBy[(int)$u['id']] ?? [] as $r): ?><span class="tag" style="margin:1px"><?= axca_h($r) ?></span><?php endforeach; ?></td>
          <td data-l="Qeyd"><?= !empty($usage[(int)$u['id']]) ? '<small class="muted">' . (int)$usage[(int)$u['id']] . ' giriş/ödəniş qeydi</small>' : '' ?></td>
          <td><a class="btn ghost" href="usta.php?id=<?= (int)$u['id'] ?>" title="Usta kartı: iş və səhv göstəriciləri">👷 Kart</a> <a class="btn ghost" href="istifadeciler.php?edit=<?= (int)$u['id'] ?>#forma"><i class="bi bi-pencil"></i> Dəyiş</a></td>
        </tr>
      <?php endforeach; if (!$list): ?><tr><td colspan="7" class="muted">İstifadəçi yoxdur.</td></tr><?php endif; ?>
      </tbody></table></div>
  </form>
  <div class="muted" style="font-size:12px;margin-top:10px">İstifadəçi silinəndə onun giriş-çıxış və maaş ödənişi kimi köhnə qeydləri bazada qalır, amma ad göstərilməyə bilər. Silinən ustalar iş əmri şablonlarından da çıxarılır. Ən azı bir admin həmişə qalmalıdır.</div>
</section>
<script>
function usCount(){ document.getElementById('usCnt').textContent = document.querySelectorAll('.usC:checked').length; }
function usPick(v){ document.querySelectorAll('.usC').forEach(function(c){ if (c.disabled) return; c.checked = v === null ? false : (c.dataset.admin !== '1'); }); usCount(); }
function usConfirm(){ var n=document.querySelectorAll('.usC:checked').length; if(!n){ alert('Silmək üçün istifadəçi seçin.'); return false; } return confirm(n+' istifadəçi silinsin? Bu geri qaytarılmır.'); }
</script>
<?php axca_layout_end();
