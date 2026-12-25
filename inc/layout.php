<?php
/**
 * Ortaq səhifə çərçivəsi (köhnə AXCA yan menyusu).
 * Yeni modul hazır olanda $href dəyərini yazın: null olan bəndlər "tezliklə" kimi görünür.
 */
function axca_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Menyuda qırmızı say: usta — təhvil gözləyən aksesuar, anbar — qaytarma və təsdiqlər. */
function axca_menu_say(): array {
    $c = $GLOBALS['conn'] ?? null; $u = (int)($_SESSION['user_id'] ?? 0); if (!$c instanceof mysqli || !$u) return [];
    try { require_once __DIR__ . '/usta_lib.php'; $p = iz_perm($c, $u); $q = $p['anbar'] ? us_say($c) : 0; $m = us_say($c, $u); if ($p['anbar'] || $p['admin']) { require_once __DIR__ . '/qr_lib.php'; $z = qz_say($c); } return $p['admin'] ? ['qr' => $z, 'ustaaks' => $q + $m, 'antesdiq' => iz_say($c)] : ['qr' => $z ?? 0, 'ustaaks' => $m, 'ustalar' => $q, 'antesdiq' => $p['tesdiq'] ? iz_say($c) : 0]; } catch (Throwable $e) { return []; }
}
/** [kateqoriya => [[açar, href|null, ad, ikon], ...]] */
function axca_menu(): array {
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    $all = [
        'Əsas' => [
            ['dashboard',  'admin.php', 'Dashboard',        'bi-speedometer2'],
        ],
        'İdarəetmə' => [
            ['asist',      'asistent.php', 'Asistent (səslə idarə)', 'bi-mic'],
            ['orders',     'sifarisler.php', 'Sifarişlər',        'bi-cart'],
            ['sales',      'satislar.php', 'Satışlar',          'bi-bag'],
            ['xerc',       'xercler.php', 'Xərclər',          'bi-wallet2'],
            ['statuslar',  'statuslar.php', 'Sifariş statusları', 'bi-diagram-3'],
            ['temizle',    'sistem_temizle.php', 'Başlanğıc təmizliyi', 'bi-eraser'],
            ['iepanel',    'is_emri_panel.php', 'İş əmri paneli', 'bi-speedometer2'],
            ['maya',       'maya.php', 'Maya dəyəri', 'bi-calculator'],
            ['mayam',      'maya_mehsul.php', 'Məhsulun mayası və marja', 'bi-graph-up'],
            ['musteriler', 'musteriler.php', 'Müştərilər', 'bi-people'],
            ['mesajlar',   'mesajlar.php', 'Müştəri mesajları', 'bi-chat-dots'],
            ['sikayetler', 'sikayetler.php', 'Müştəri problemləri', 'bi-exclamation-triangle'],
            ['muqavile',   'muqavile_sablon.php', 'Müqavilə şablonu', 'bi-file-earmark-text'],
            ['wa',         'wa_ayar.php', 'WhatsApp mesajları', 'bi-whatsapp'],
            ['saytrender', 'sayt_render.php', 'Sayt şəkilləri (AI render)', 'bi-images'],
            ['saytsecim', 'sayt_secim.php', 'Sayt: dizayn seçimləri', 'bi-sliders'],
            ['saytsifaris', 'sayt_sifaris.php', 'Saytdan çatmayan sifarişlər', 'bi-cloud-slash'],
            ['saytkat', 'sayt_kateqoriya.php', 'Sayt: kateqoriyalar və baxışlar', 'bi-bar-chart'],
            ['saytendirim', 'sayt_endirim.php', 'Sayt: endirimlər', 'bi-percent'],
            ['saytbloq', 'sayt_bloq.php', 'Sayt: bloq', 'bi-journal-text'],
            ['saytstat', 'sayt_stat.php', 'Sayt: ziyarətçi statistikası', 'bi-graph-up-arrow'],
            ['saytyoxla', 'sayt_yoxla.php', 'Sayt: şablon yoxlaması', 'bi-clipboard2-check'],
        ],
        'İstehsalat (Sex)' => [
            ['tapshiriq',  'tapshiriqlar.php', 'Tapşırıqlarım',  'bi-list-check'],
            ['qr',         'qr.php', 'QR oxut', 'bi-qr-code-scan'],
            ['qrkod',      'qr_kodlar.php', 'QR etiketlər', 'bi-tags'],
            ['aletler',    'aletler.php', 'Alətlər: kimdədir', 'bi-tools'],
            ['stansiya',   'stansiyalar.php', 'İş masaları', 'bi-display'],
            ['reytinq',    'reytinq.php', 'Usta reytinqi', 'bi-trophy'],
            ['catdirilma', 'catdirilma.php', 'Çatdırılma masası', 'bi-box-seam'],
            ['kenar', 'kenar_isler.php', 'Kənar sifarişlər', 'bi-send'],
        ],
        'Anbar & Material' => [
            ['anbar',      'anbar.php', 'Anbar (alış, QR, etiket, qalıq)',  'bi-box-seam'],
            ['ustaaks', 'usta_aksesuar.php', 'Ustalara təhvil', 'bi-person-gear'],
            ['antesdiq', 'anbar_tesdiq.php', 'Anbar təsdiqləri', 'bi-check2-square'],
            ['products',   'hazir_mehsullar.php', 'Hazır Məhsullar',   'bi-handbag'],
            ['transfer',   null, 'Köçürmələr',        'bi-arrow-left-right'],
            ['geri',       null, 'Geri Qaytarma',     'bi-arrow-counterclockwise'],
        ],
        'Maliyyə & HR' => [
            ['surucu',     'surucular.php', 'Sürücülər və hesab', 'bi-truck'],
            ['surucu_haqq', 'surucu_haqq.php', 'Sürücü haqq hesabatı', 'bi-cash-stack'],
            ['xerite', 'xerite.php', 'Sifarişlər xəritədə', 'bi-geo-alt'],
            ['qaime', 'qaime.php', 'Şəkilli qaimə', 'bi-receipt'],
            ['imzalar', 'imzalar.php', 'İmzalanmalı işlər', 'bi-pen'],
            ['isci_hes',   'isci_maas_admin.php', 'İşçi Hesabatı',     'bi-clipboard-data'],
            ['maas',       'maas.php', 'İşçi Maaşları (yeni)', 'bi-cash-coin'],
            ['giris',      'davamiyyet.php', 'Giriş-Çıxış',       'bi-clock-history'],
            ['is_saat',    'is_saatlari.php', 'İş saatları', 'bi-stopwatch'],
            ['umumi',      'umumi_hesabat.php', 'Ümumi Hesabat',     'bi-graph-up-arrow'],
        ],
        'Ayarlar' => [
            ['users',      'istifadeciler.php', 'İstifadəçilər',  'bi-people'],
            ['kateqoriya', 'kateqoriyalar.php', 'Kateqoriyalar',     'bi-tags'],
            ['sablon',     null, 'Şablonlar',         'bi-file-code'],
            ['terminal',   null, 'Terminal Kodları',  'bi-qr-code'],
        ],
    ];
    if ($isStaff) return $all;
    // usta və digər istifadəçilər yalnız öz tapşırıqlarını görür
    $o = ['İstehsalat' => [['tapshiriq', 'tapshiriqlar.php', 'Tapşırıqlarım', 'bi-list-check'], ['qr', 'qr.php', 'QR oxut', 'bi-qr-code-scan'], ['ustaaks', 'usta_aksesuar.php?men=1', 'Aksesuarlarım', 'bi-person-gear']]];
    if (($GLOBALS['conn'] ?? null) instanceof mysqli) {   // «Anbarçı» və «Anbar təsdiqi» rolları
        require_once __DIR__ . '/izn_lib.php'; $p = iz_perm($GLOBALS['conn'], (int)($_SESSION['user_id'] ?? 0));
        if ($p['anbar']) $o['Anbar'] = array_merge([['anbar', 'anbar_qr.php', 'Mal: qəbul, sayım', 'bi-qr-code-scan'], ['alis', 'anbar_alis.php', 'Alış', 'bi-bag-plus'], ['qaime', 'qaime.php', 'Şəkilli qaimə', 'bi-receipt'], ['etiket', 'anbar_etiket.php', 'Mal etiketi', 'bi-printer'], ['qrkod', 'qr_kodlar.php', 'QR etiketlər', 'bi-tags'], ['aletler', 'aletler.php', 'Alətlər: kimdədir', 'bi-tools'], ['ustalar', 'usta_aksesuar.php', 'Ustalara təhvil', 'bi-people']], $p['tesdiq'] ? [['antesdiq', 'anbar_tesdiq.php', 'Təsdiqlər', 'bi-check2-square']] : []);
    }
    return $o;
}

function axca_layout_start(string $title, string $active = ''): void {
    $login = (string)($_SESSION['login'] ?? 'Admin');
    ?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0f172a">
<title><?= axca_h($title) ?> · AXCA</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<link rel="stylesheet" href="assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/app.css') ?>">
</head><body>
<div class="sidebar-overlay" id="overlay"></div>
<div class="sidebar" id="sidebar">
  <div class="sidebar-header"><i class="bi bi-grid-1x2-fill"></i> AXCA ERP</div>
  <?php $bn = axca_menu_say(); foreach (axca_menu() as $cat => $items): ?>
    <div class="nav-category"><?= axca_h($cat) ?></div>
    <?php foreach ($items as [$key, $href, $label, $icon]): ?>
      <?php if ($href): ?>
        <a href="<?= axca_h($href) ?>" class="<?= $key === $active ? 'active' : '' ?>"><i class="bi <?= axca_h($icon) ?>"></i> <?= axca_h($label) ?><?php if (!empty($bn[$key])): ?> <b style="background:#dc2626;color:#fff;border-radius:99px;padding:1px 8px;font-size:12px;margin-left:4px"><?= (int)$bn[$key] ?></b><?php endif; ?></a>
      <?php else: ?>
        <span class="soon"><i class="bi <?= axca_h($icon) ?>"></i> <?= axca_h($label) ?> <em>tezliklə</em></span>
      <?php endif; ?>
    <?php endforeach; ?>
  <?php endforeach; ?>
</div>
<div class="main">
  <div class="topbar">
    <button class="menu-toggle" id="menuBtn" aria-label="Menyu"><i class="bi bi-list"></i></button>
    <h5>İdarəetmə Paneli</h5>
    <div class="user-profile" id="userBtn">
      <div class="t"><small>Xoş gəldiniz,</small><b><?= axca_h($login) ?></b></div>
      <div class="av"><i class="bi bi-person"></i></div>
    </div>
    <div class="user-dropdown" id="userDrop">
      <a href="profil.php"><i class="bi bi-person-gear"></i> Profil</a>
      <a href="parol_deyis.php"><i class="bi bi-key"></i> Şifrəni dəyiş</a>
      <a href="logout.php" class="danger"><i class="bi bi-box-arrow-right"></i> Çıxış</a>
    </div>
  </div>
<?php
}

function axca_layout_end(): void {
    ?>
</div>
<script>
(function(){
  var sb=document.getElementById('sidebar'), ov=document.getElementById('overlay');
  document.getElementById('menuBtn').addEventListener('click',function(){sb.classList.add('active');ov.classList.add('active');});
  ov.addEventListener('click',function(){sb.classList.remove('active');ov.classList.remove('active');});
  var ub=document.getElementById('userBtn'), ud=document.getElementById('userDrop');
  ub.addEventListener('click',function(e){e.stopPropagation();ud.style.display=ud.style.display==='block'?'none':'block';});
  document.addEventListener('click',function(){ud.style.display='none';});
})();
</script>
</body></html>
<?php
}
