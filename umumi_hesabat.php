<?php
// Fayl: umumi_hesabat.php  (FINAL - Clean & Correct Logic)
// Qaydalar:
// - Satış yazılan: sifariş yaradıldı + manual satış + auto satış (ümumi qiymət/məbləğ)
// - Sifariş ödənişləri (satis_odenisleri):
//    * Sifariş GÜNÜ: total bağlanırsa -> Satış ödənişi, bağlanmırsa -> Avans
//    * Çatdırılma GÜNÜ: -> Satış ödənişi
//    * Digər günlər: -> Borc ödənişi
// - Yeni sütun: "Çatdırılıb borc qalıb": çatdırılma günü sonunda qalan borc

error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

register_shutdown_function(function () {
  $e = error_get_last();
  if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
    echo "<pre style='background:#111;color:#fff;padding:12px;border-radius:8px;white-space:pre-wrap'>";
    echo "FATAL:\n";
    echo htmlspecialchars(print_r($e, true), ENT_QUOTES, 'UTF-8');
    echo "</pre>";
  }
});

require_once __DIR__ . '/session_init.php';






if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}





require 'db.php';
date_default_timezone_set('Asia/Baku');






function axca_warm_user_cache_month(int $uid, int $ay, int $il): bool {

    // Proxy arxasındasan isə bunu da yoxla
    $scheme = (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']))
        ? $_SERVER['HTTP_X_FORWARDED_PROTO']
        : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');

    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // ✅ bu fayl hansı qovluqdadırsa, isci_hesabim.php-ni də o qovluqda axtar
    $dir  = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    $path = $dir . '/isci_hesabim.php';

    $qs = http_build_query([
        'user_id'     => $uid,
        'ay'          => $ay,
        'il'          => $il,
        'cache_only'  => 1,
    ]);

    $url = $scheme . '://' . $host . $path . '?' . $qs;

    // session lock açılmalıdır ki öz-özünü bloklamasın
    $sid   = session_id();
    $sname = session_name();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER     => ["Cookie: {$sname}={$sid}"],
            CURLOPT_USERAGENT      => 'AXCA-CacheWarm/1.0',
        ]);
        $out = curl_exec($ch);
        $ok  = (!curl_errno($ch));
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // ✅ HTTP 200 olmalıdır + cavabda OK olmalıdır
        return $ok && $http === 200 && is_string($out) && (strpos($out, 'OK') !== false);
    }

    // fallback
    $ctx = stream_context_create([
        'http' => [
            'method'  => 'GET',
            'timeout' => 20,
            'header'  => "Cookie: {$sname}={$sid}\r\nUser-Agent: AXCA-CacheWarm/1.0\r\n",
        ],
    ]);
    $out = @file_get_contents($url, false, $ctx);
    return is_string($out) && (strpos($out, 'OK') !== false);
}




/* ==========================
   AUTO WARM ENDPOINT (AJAX)  ✅ batch-batch bütün çatışmayanları doldurur
   URL: umumi_hesabat.php?warm_batch=1&il=YYYY&ay=MM&offset=0&limit=8
========================== */
if (isset($_GET['warm_batch'])) {
  header('Content-Type: application/json; charset=utf-8');






  if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    echo json_encode(['ok'=>false,'err'=>'Yalnız admin.'], JSON_UNESCAPED_UNICODE);
    exit;
  }





  // ✅ CSRF
  $csrf = (string)($_POST['csrf'] ?? '');
  $sess = (string)($_SESSION['csrf'] ?? '');
  if ($sess === '' || !hash_equals($sess, $csrf)) {
    echo json_encode(['ok'=>false,'err'=>'CSRF səhvdir.'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  $ay  = (int)($_GET['ay'] ?? 0);
  $il  = (int)($_GET['il'] ?? 0);
  $off = max(0, (int)($_GET['offset'] ?? 0));
  $lim = (int)($_GET['limit'] ?? 8);
  if ($lim < 1) $lim = 8;
  if ($lim > 20) $lim = 20;

  if ($ay < 1 || $ay > 12 || $il < 2000 || $il > 2100) {
    echo json_encode(['ok'=>false,'err'=>'Ay/il səhvdir.'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // tarix aralığı: ayın 1-i → (cari aydırsa bu gün, deyilsə ayın sonu)
  $basla = sprintf('%04d-%02d-01', $il, $ay);
  $bitir = date('Y-m-t', strtotime($basla));
  $bugun = date('Y-m-d');
  $need_end = ($bugun < $bitir) ? $bugun : $bitir;
  if ($need_end < $basla) $need_end = $basla;

  // cədvəllər var?
  $has_cache = false;
  $q = $conn->query("SHOW TABLES LIKE 'isci_gun_yekun_cache'");
  $has_cache = ($q && $q->num_rows > 0);

  $has_maas = false;
  $q = $conn->query("SHOW TABLES LIKE 'isci_maas'");
  $has_maas = ($q && $q->num_rows > 0);

  if (!$has_cache) {
    echo json_encode(['ok'=>true,'total_missing'=>0,'processed'=>0,'warmed_ok'=>0,'warmed_fail'=>0,'remaining'=>0], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // isci_maas column check
  $cols = [];
  if ($has_maas) {
    $cq = $conn->query("SHOW COLUMNS FROM `isci_maas`");
    if ($cq) while($r=$cq->fetch_assoc()){
      $cols[(string)$r['Field']] = true;
    }
  }

  $selM     = ($has_maas && isset($cols['ayliq_maas'])) ? "COALESCE(ayliq_maas,0) AS ayliq_maas" : "0 AS ayliq_maas";
  $selHire  = ($has_maas && isset($cols['ise_qebul_tarixi'])) ? "COALESCE(ise_qebul_tarixi,'') AS hire_date" : "'' AS hire_date";
  $selExit  = ($has_maas && isset($cols['isden_cixis_tarixi'])) ? "COALESCE(isden_cixis_tarixi,'') AS exit_date" : "'' AS exit_date";
  $selApply = ($has_maas && isset($cols['maas_cerime_apply'])) ? "COALESCE(maas_cerime_apply,1) AS maas_apply" : "1 AS maas_apply";
  $hasDel   = ($has_maas && isset($cols['deleted_at']));

  // ✅ namizədlər: isci_maas-dan (apply=1, maaş>0) — yoxdursa users-dan
  $workers = [];

  if ($has_maas) {
    $sql = "SELECT user_id, $selM, $selHire, $selExit, $selApply FROM isci_maas";
    if ($hasDel) $sql .= " WHERE deleted_at IS NULL";
    $sql .= " ORDER BY user_id ASC";

    $r = $conn->query($sql);
    if ($r) while($row=$r->fetch_assoc()){
      $uid = (int)$row['user_id'];
      $apply = (int)($row['maas_apply'] ?? 1);
      $maas  = (float)($row['ayliq_maas'] ?? 0);

      if ($uid <= 0) continue;
      if ($apply === 0) continue;
      if ($maas <= 0.000001) continue;

      $workers[$uid] = [
        'hire' => substr(trim((string)($row['hire_date'] ?? '')), 0, 10),
        'exit' => substr(trim((string)($row['exit_date'] ?? '')), 0, 10),
      ];
    }
  }

  if (empty($workers)) {
    $q2 = $conn->query("SHOW TABLES LIKE 'users'");
    if ($q2 && $q2->num_rows > 0) {
      $r = $conn->query("SELECT id FROM users WHERE rol <> 'admin' ORDER BY id ASC");
      if ($r) while($row=$r->fetch_assoc()){
        $uid = (int)$row['id'];
        if ($uid > 0) $workers[$uid] = ['hire'=>'','exit'=>''];
      }
    }
  }

  if (empty($workers)) {
    echo json_encode(['ok'=>true,'total_missing'=>0,'processed'=>0,'warmed_ok'=>0,'warmed_fail'=>0,'remaining'=>0], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // ✅ mövcud cache count (bazar günü daxil deyil)
  $bs = $conn->real_escape_string($basla);
  $ne = $conn->real_escape_string($need_end);

  $haveCnt = [];
  $rc = $conn->query("
    SELECT user_id, COUNT(*) AS cnt
    FROM isci_gun_yekun_cache
    WHERE tarix BETWEEN '$bs' AND '$ne'
      AND DAYOFWEEK(tarix) <> 1
    GROUP BY user_id
  ");
  if ($rc) while($row=$rc->fetch_assoc()){
    $haveCnt[(int)$row['user_id']] = (int)$row['cnt'];
  }

  // ✅ çatışmayan user-lar: expected(workdays) > haveCnt
  $missing = [];
  foreach ($workers as $uid => $meta) {
    $start = $basla;
    $end   = $need_end;

    $hire = trim((string)($meta['hire'] ?? ''));
    if ($hire !== '' && $hire > $start) $start = $hire;

    $exit = trim((string)($meta['exit'] ?? ''));
    if ($exit !== '' && $exit < $end) $end = $exit;

    if ($end < $start) continue;

    $expected = count_workdays_excluding_sunday_range($start, $end);
    if ($expected <= 0) continue;

    $have = (int)($haveCnt[(int)$uid] ?? 0);
    if ($have < $expected) $missing[] = (int)$uid;
  }

  $total_missing = count($missing);
  if ($total_missing <= 0) {
    echo json_encode([
      'ok'=>true,'total_missing'=>0,'processed'=>0,'warmed_ok'=>0,'warmed_fail'=>0,'remaining'=>0,'next_offset'=>0
    ], JSON_UNESCAPED_UNICODE);
    exit;
  }

  $slice = array_slice($missing, $off, $lim);

  // ✅ session lock aç (self-call bloklamasın)
  if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
  }

  $ok = 0; $fail = 0;
  foreach ($slice as $uid) {
    if ($uid <= 0) continue;
    if (axca_warm_user_cache_month($uid, $ay, $il)) $ok++;
    else $fail++;
  }

  $next_offset = $off + count($slice);
  $remaining   = max($total_missing - $next_offset, 0);

  echo json_encode([
    'ok'            => true,
    'total_missing' => $total_missing,
    'processed'     => count($slice),
    'warmed_ok'     => $ok,
    'warmed_fail'   => $fail,
    'offset'        => $off,
    'next_offset'   => $next_offset,
    'remaining'     => $remaining,
    'done'          => ($remaining === 0),
  ], JSON_UNESCAPED_UNICODE);
  exit;
}





if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
  die("Bu səhifəyə yalnız admin daxil ola bilər.");
}

/* =========================
   Helpers
========================= */


function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function first_col_simple(mysqli $conn, string $table, array $cands): string {
  foreach ($cands as $c) {
    $c = str_replace('`','',(string)$c);
    if ($c !== '' && col_exists($conn, $table, $c)) return $c;
  }
  return '';
}
function find_col_contains_simple(mysqli $conn, string $table, array $needles): string {
  $q = $conn->query("SHOW COLUMNS FROM `$table`");
  if (!$q) return '';
  $cols = [];
  while ($r = $q->fetch_assoc()) $cols[] = (string)($r['Field'] ?? '');
  foreach ($needles as $needle) {
    foreach ($cols as $c) {
      if ($c !== '' && stripos($c, (string)$needle) !== false) return $c;
    }
  }
  return '';
}



function pick_col_best(mysqli $conn, string $table, array $first, array $contains): string {
  $c = first_col_simple($conn, $table, $first);
  if ($c === '') $c = find_col_contains_simple($conn, $table, $contains);
  return $c;
}







function count_workdays_excluding_sunday_range(string $start, string $end): int {
  if ($start === '' || $end === '') return 0;
  if ($end < $start) return 0;

  $s = new DateTime($start);
  $e = new DateTime($end);
  $e->setTime(0,0,0);

  $cnt = 0;
  while ($s <= $e) {
    if ((int)$s->format('w') !== 0) $cnt++; // 0=bazar
    $s->modify('+1 day');
  }
  return $cnt;
}


















function table_exists(mysqli $conn, string $t): bool {
  $t = $conn->real_escape_string($t);
  $q = $conn->query("SHOW TABLES LIKE '$t'");
  return $q && $q->num_rows > 0;
}
function col_exists(mysqli $conn, string $t, string $c): bool {
  $t = $conn->real_escape_string($t);
  $c = $conn->real_escape_string($c);
  $q = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");
  return $q && $q->num_rows > 0;
}
function get_columns(mysqli $conn, string $table): array {
  $out = [];
  $t = str_replace('`','', $table);
  $q = $conn->query("SHOW COLUMNS FROM `$t`");
  if ($q) while ($r = $q->fetch_assoc()) {
    $out[] = [
      'field' => $r['Field'] ?? '',
      'type'  => strtolower((string)($r['Type'] ?? '')),
    ];
  }
  return $out;
}


function not_deleted_sql(mysqli $conn, string $table, string $alias=''): string {
  if (!table_exists($conn, $table)) return '';
  if (!col_exists($conn, $table, 'deleted_at')) return '';
  $a = trim($alias);
  return ' AND '.($a!=='' ? $a.'.' : '').'deleted_at IS NULL';
}


function money_html(float $v): string {
  $n = number_format($v, 2);
  $isZero = (abs($v) < 0.0005);
  $cls = $isZero ? 'money zero' : 'money nonzero';
  return '<span class="'.$cls.'"><span class="mnum">'.$n.'</span> <span class="mazn">AZN</span></span>';
}
function total_html(float $v): string { return '<span style="opacity:.85;">Cəmi:</span> '.money_html($v); }


function phone_last4(string $phone): string {
  $digits = preg_replace('/\D+/', '', (string)$phone);
  if ($digits === '') return '';
  return (strlen($digits) >= 4) ? substr($digits, -4) : $digits;
}


function total_ideal_kesr_html(float $ideal, float $kesr): string {
  return '<div style="display:flex;justify-content:space-between;gap:14px;flex-wrap:wrap">'
    . '<div><span style="opacity:.85;">Cəmi ideal:</span> '.money_html($ideal).'</div>'
    . '<div><span style="opacity:.85;">Cəmi kəsr:</span> '.money_html($kesr).'</div>'
    . '</div>';
}



function tip_kv2_ideal_kesr(float $ideal, float $kesr): string {
  return '<span class="kv2">'
    . '<span class="kv"><span class="k">ideal:</span><span class="v">'.money_html($ideal).'</span></span>'
    . '<span class="kv"><span class="k">kəsr:</span><span class="v">'.money_html($kesr).'</span></span>'
    . '</span>';
}










/* tooltip helpers */
function tip_row_link(string $href, string $leftHtml, string $rightHtml, string $cls=''): string {
  $cls = trim($cls);
  $c = 'tip-row' . ($cls!=='' ? ' '.$cls : '');
  return '<a class="'.$c.'" href="'.h($href).'"><span class="tip-left">'.$leftHtml.'</span><span class="tip-num">'.$rightHtml.'</span></a>';
}
function tip_box_html_from_items(array $items, int $limit=160): string {
  if (empty($items)) return '<div class="tip-line">Məlumat yoxdur.</div>';
  $out=''; $n=count($items); $shown=0;
  foreach ($items as $it) { $shown++; if ($shown>$limit) break; $out .= $it; }
  if ($n>$limit) $out .= '<div class="tip-line" style="opacity:.85;">… və daha '.($n-$limit).'</div>';
  return $out;
}
function finalize_map_html(array &$map): void {
  foreach ($map as $d => &$info) $info['html'] = tip_box_html_from_items($info['items'] ?? []);
  unset($info);
}
function b64u(string $s): string { return base64_encode($s); }

function tip_cell_link(string $title, string $html, string $totalHtml, string $labelHtml): string {
  $hb = b64u($html);
  $tb = b64u($totalHtml);
  return '<a class="cell-link js-tip" href="#" data-title="'.h($title).'" data-htmlb64="'.h($hb).'" data-totalb64="'.h($tb).'">'.$labelHtml.'</a>';
}
function cell_label(int $cnt, float $sum): string { return '<span class="badge">'.$cnt.'</span>'.money_html($sum); }
function cell_label_only(float $sum): string { return money_html($sum); }

function map_add(array &$map, string $d, float $amt, string $href, string $leftHtml, string $cls=''): void {
  if ($d === '') return;
  if (!isset($map[$d])) $map[$d] = ['sum'=>0.0,'cnt'=>0,'items'=>[]];
  $map[$d]['sum'] += $amt;
  $map[$d]['cnt']++;
  $map[$d]['items'][] = tip_row_link($href, $leftHtml, money_html($amt), $cls);
}

/* =========================
   Finders (auto column detect)
========================= */
function axca_find_text_col(mysqli $conn, string $table, array $keywords): ?string {
  if (!table_exists($conn,$table)) return null;
  $cols=get_columns($conn,$table);
  $best=null; $bestScore=-9999;
  foreach($cols as $c){
    $f=(string)($c['field']??''); if($f==='') continue;
    $lf=strtolower($f); $t=(string)($c['type']??'');
    $isString=(strpos($t,'char')!==false)||(strpos($t,'text')!==false);
    if(!$isString) continue;

    $score=0;
    foreach($keywords as $kw){ $kw=strtolower($kw); if (strpos($lf,$kw)!==false) $score+=70; }
    if (preg_match('/pass|sifre|token|hash/i',$lf)) $score-=1000;

    if($score>$bestScore){$bestScore=$score;$best=$f;}
  }
  return $best ? str_replace('`','',$best) : null;
}
function axca_find_int_fk_col(mysqli $conn, string $table, array $keywords): ?string {
  if (!table_exists($conn,$table)) return null;
  $cols=get_columns($conn,$table);
  $best=null; $bestScore=-9999;
  foreach($cols as $c){
    $f=(string)($c['field']??''); if($f==='') continue;
    $lf=strtolower($f); $t=(string)($c['type']??'');
    $isInt=(strpos($t,'int')!==false);
    if(!$isInt) continue;

    $score=0;
    foreach($keywords as $kw){ $kw=strtolower($kw); if (strpos($lf,$kw)!==false) $score+=80; }
    if ($lf==='id') $score-=500;
    if($score>$bestScore){$bestScore=$score;$best=$f;}
  }
  return $best ? str_replace('`','',$best) : null;
}
function axca_find_amount_col(mysqli $conn, string $table, array $keywords): ?string {
  if (!table_exists($conn,$table)) return null;
  $cols=get_columns($conn,$table);
  $best=null; $bestScore=-9999;
  foreach($cols as $c){
    $f=(string)($c['field']??''); if($f==='') continue;
    $lf=strtolower($f); $t=(string)($c['type']??'');
    $isNum=(strpos($t,'int')!==false)||(strpos($t,'decimal')!==false)||(strpos($t,'float')!==false)||(strpos($t,'double')!==false);
    if(!$isNum) continue;

    $score=0;
    foreach($keywords as $kw){ $kw=strtolower($kw); if (strpos($lf,$kw)!==false) $score+=60; }
    if (preg_match('/id$/i',$lf)) $score-=30;

    if($score>$bestScore){$bestScore=$score;$best=$f;}
  }
  return $best ? str_replace('`','',$best) : null;
}
function axca_find_date_col(mysqli $conn, string $table, array $keywords): ?string {
  if (!table_exists($conn,$table)) return null;
  $cols=get_columns($conn,$table);
  $best=null; $bestScore=-9999;
  foreach($cols as $c){
    $f=(string)($c['field']??''); if($f==='') continue;
    $lf=strtolower($f); $t=(string)($c['type']??'');
    $isDate = (strpos($t,'date')!==false) || (strpos($t,'timestamp')!==false) || (strpos($t,'datetime')!==false);
    if (!$isDate) continue;

    $score=0;
    foreach($keywords as $kw){ $kw=strtolower($kw); if (strpos($lf,$kw)!==false) $score+=60; }
    if (preg_match('/bit|done|tamam|end|finish/i',$lf)) $score+=30;

    if ($score>$bestScore){$bestScore=$score;$best=$f;}
  }
  return $best ? str_replace('`','',$best) : null;
}
function axca_pick_best_order_label_expr(array $cols, string $alias='s'): string {
  $best=null; $bestScore=-9999;
  foreach($cols as $c){
    $f=(string)($c['field']??''); if($f==='') continue;
    $lf=strtolower($f); $t=(string)($c['type']??'');
    if ($lf==='id') continue;
    $isString=(strpos($t,'char')!==false)||(strpos($t,'text')!==false);
    if(!$isString) continue;

    $score=0;
    if (preg_match('/musteri|müştəri|client|customer/i',$lf)) $score+=120;
    if (preg_match('/adsoyad|ad[_-]?soyad|fullname|full[_-]?name/i',$lf)) $score+=80;
    if (preg_match('/sifaris[_-]?kodu|order[_-]?code|kod/i',$lf)) $score+=50;
    if (preg_match('/ad|name/i',$lf)) $score+=25;
    if (preg_match('/pass|sifre|token|hash/i',$lf)) $score-=1000;
    if (preg_match('/status|merhele|stage|bolme|tarix|date|time/i',$lf)) $score-=200;

    if($score>$bestScore){$bestScore=$score;$best=$f;}
  }
  if($best){
    $col=str_replace('`','',$best);
    return "NULLIF(TRIM($alias.`$col`),'')";
  }
  return "CAST($alias.id AS CHAR)";
}



function axca_sum_prev_month_remaining(mysqli $conn, string $prev_from_sql, string $prev_to_sql, string $cutoff_sql): float {
  $sum = 0.0;

  if (!table_exists($conn,'satis_odenisleri')) return 0.0;

  $ptc = axca_find_text_col($conn,'satis_odenisleri',['satis_type','type','tip']);
  $psc = axca_find_int_fk_col($conn,'satis_odenisleri',['satis_id','sale_id','sid','sifaris_id','order_id']);
  $pdc = axca_find_date_col($conn,'satis_odenisleri',['tarix','date','created_at','dt','pay_dt']);
  $pac = axca_find_amount_col($conn,'satis_odenisleri',['mebleg','amount','sum','paid']);
  if (!$ptc || !$psc || !$pdc || !$pac) return 0.0;

  $ptcE = $conn->real_escape_string($ptc);
  $pscE = $conn->real_escape_string($psc);
  $pdcE = $conn->real_escape_string($pdc);
  $pacE = $conn->real_escape_string($pac);

  $payNotDel = col_exists($conn,'satis_odenisleri','deleted_at') ? " AND deleted_at IS NULL" : "";

  // ---------- MANUAL (keçən ay yaradılanların qalığı) ----------
  if (table_exists($conn,'satis_manual')) {
    $dtCol  = pick_col_best($conn,'satis_manual', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
    $amtCol = pick_col_best($conn,'satis_manual', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);
    if ($dtCol !== '' && $amtCol !== '') {
      $dtE = $conn->real_escape_string($dtCol);
      $amE = $conn->real_escape_string($amtCol);
      $del = col_exists($conn,'satis_manual','deleted_at') ? " AND sm.deleted_at IS NULL" : "";

      $q = $conn->query("
        SELECT COALESCE(SUM(GREATEST(COALESCE(sm.`$amE`,0) - COALESCE(p.paid,0), 0)),0) AS borc
        FROM satis_manual sm
        LEFT JOIN (
          SELECT `$pscE` AS sid, COALESCE(SUM(`$pacE`),0) AS paid
          FROM satis_odenisleri
          WHERE LOWER(COALESCE(`$ptcE`,''))='manual'
            AND `$pdcE` <= '$cutoff_sql'
            $payNotDel
          GROUP BY `$pscE`
        ) p ON p.sid = sm.id
        WHERE sm.`$dtE` BETWEEN '$prev_from_sql' AND '$prev_to_sql'
        $del
      ");
      if ($q && ($r=$q->fetch_assoc())) $sum += (float)$r['borc'];
    }
  }

  // ---------- AUTO (keçən ay yaradılanların qalığı) ----------
  if (table_exists($conn,'satislar')) {
    $dtCol  = pick_col_best($conn,'satislar', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
    $amtCol = pick_col_best($conn,'satislar', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);
    if ($dtCol !== '' && $amtCol !== '') {
      $dtE = $conn->real_escape_string($dtCol);
      $amE = $conn->real_escape_string($amtCol);
      $del = col_exists($conn,'satislar','deleted_at') ? " AND sa.deleted_at IS NULL" : "";

      $q = $conn->query("
        SELECT COALESCE(SUM(GREATEST(COALESCE(sa.`$amE`,0) - COALESCE(p.paid,0), 0)),0) AS borc
        FROM satislar sa
        LEFT JOIN (
          SELECT `$pscE` AS sid, COALESCE(SUM(`$pacE`),0) AS paid
          FROM satis_odenisleri
          WHERE LOWER(COALESCE(`$ptcE`,''))='auto'
            AND `$pdcE` <= '$cutoff_sql'
            $payNotDel
          GROUP BY `$pscE`
        ) p ON p.sid = sa.id
        WHERE sa.`$dtE` BETWEEN '$prev_from_sql' AND '$prev_to_sql'
        $del
      ");
      if ($q && ($r=$q->fetch_assoc())) $sum += (float)$r['borc'];
    }
  }

  // ---------- SIFARIS (keçən ay yaradılanların qalığı) ----------
  if (table_exists($conn,'sifarisler')) {

    $odCol = pick_col_best($conn,'sifarisler',
      ['created_at','tarix','sifaris_tarixi','tarix_saat','date','dt'],
      ['created','tarix','sifaris','date','dt']
    );
    if ($odCol === '' || !col_exists($conn,'sifarisler',$odCol)) {
      $odCol = col_exists($conn,'sifarisler','created_at') ? 'created_at' : 'tarix';
    }
    $odE = $conn->real_escape_string($odCol);

    $qtyCol = null;
    foreach (['miqdar','qty','say','count'] as $c) { if (col_exists($conn,'sifarisler',$c)) { $qtyCol=$c; break; } }

    $priceCol = pick_col_best($conn,'sifarisler',
      ['yekun_mebleg','umumi_mebleg','total','mebleg','summ','yekun','qiymet','price'],
      ['yekun','umumi','total','mebleg','summ','yekun','qiymet','price']
    );
    if ($priceCol === '' && col_exists($conn,'sifarisler','satis')) $priceCol = 'satis';

     // ✅ local qty col (bu scope-da hər dəfə təhlükəsiz tap)
  $qtyColLocal = null;
  foreach (['miqdar','qty','say','count'] as $c) {
    if (col_exists($conn,'sifarisler',$c)) { $qtyColLocal = $c; break; }
  }

  $orderTotalExpr = "COALESCE(s.satis,0)";
  if ($priceCol) {
    $pc = $conn->real_escape_string($priceCol);

    // qiymet/price varsa və qty sütunu varsa -> total = price * qty
    if ($qtyColLocal && ($priceCol === 'qiymet' || $priceCol === 'price')) {
      $qc = $conn->real_escape_string($qtyColLocal);
      $orderTotalExpr = "COALESCE(s.`$pc`,0) * GREATEST(COALESCE(s.`$qc`,1),1)";
    } else {
      $orderTotalExpr = "COALESCE(s.`$pc`,0)";
    }
  }


    $advCol = pick_col_best($conn,'sifarisler',
      ['avans','avans_mebleg','avans_meblegi','ilkin_odenis','advance','advance_amount'],
      ['avans','advance','ilkin']
    );
    $advExpr = ($advCol !== '' && col_exists($conn,'sifarisler',$advCol))
      ? "COALESCE(s.`".$conn->real_escape_string($advCol)."`,0)"
      : "0";

    $del = col_exists($conn,'sifarisler','deleted_at') ? " AND s.deleted_at IS NULL" : "";

    $q = $conn->query("
      SELECT COALESCE(SUM(GREATEST(($orderTotalExpr) - ($advExpr + COALESCE(p.paid,0)), 0)),0) AS borc
      FROM sifarisler s
      LEFT JOIN (
        SELECT `$pscE` AS sid, COALESCE(SUM(`$pacE`),0) AS paid
        FROM satis_odenisleri
        WHERE LOWER(COALESCE(`$ptcE`,''))='sifaris'
          AND `$pdcE` <= '$cutoff_sql'
          $payNotDel
        GROUP BY `$pscE`
      ) p ON p.sid = s.id
      WHERE s.`$odE` BETWEEN '$prev_from_sql' AND '$prev_to_sql'
      $del
    ");
    if ($q && ($r=$q->fetch_assoc())) $sum += (float)$r['borc'];
  }

  return round($sum, 2);
}



function axca_sum_borc_as_of(mysqli $conn, string $cutoff_sql): float {
  $sum = 0.0;

  // payments cols
  if (!table_exists($conn,'satis_odenisleri')) return 0.0;
  $ptc = axca_find_text_col($conn,'satis_odenisleri',['satis_type','type','tip']);
  $psc = axca_find_int_fk_col($conn,'satis_odenisleri',['satis_id','sale_id','sid','sifaris_id','order_id']);
  $pdc = axca_find_date_col($conn,'satis_odenisleri',['tarix','date','created_at','dt','pay_dt']);
  $pac = axca_find_amount_col($conn,'satis_odenisleri',['mebleg','amount','sum','paid']);
  if (!$ptc || !$psc || !$pdc || !$pac) return 0.0;

  $ptcE = $conn->real_escape_string($ptc);
  $pscE = $conn->real_escape_string($psc);
  $pdcE = $conn->real_escape_string($pdc);
  $pacE = $conn->real_escape_string($pac);
  $payNotDel = col_exists($conn,'satis_odenisleri','deleted_at') ? " AND deleted_at IS NULL" : "";

  // -------- manual debt --------
  if (table_exists($conn,'satis_manual')) {
    $dtCol  = pick_col_best($conn,'satis_manual', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
    $amtCol = pick_col_best($conn,'satis_manual', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);
    if ($dtCol !== '' && $amtCol !== '') {
      $dtE = $conn->real_escape_string($dtCol);
      $amE = $conn->real_escape_string($amtCol);
      $del = col_exists($conn,'satis_manual','deleted_at') ? " AND sm.deleted_at IS NULL" : "";

      $q = $conn->query("
        SELECT COALESCE(SUM(GREATEST(COALESCE(sm.`$amE`,0) - COALESCE(p.paid,0), 0)),0) AS borc
        FROM satis_manual sm
        LEFT JOIN (
          SELECT `$pscE` AS sid, COALESCE(SUM(`$pacE`),0) AS paid
          FROM satis_odenisleri
          WHERE LOWER(COALESCE(`$ptcE`,''))='manual'
            AND `$pdcE` <= '$cutoff_sql'
            $payNotDel
          GROUP BY `$pscE`
        ) p ON p.sid = sm.id
        WHERE sm.`$dtE` <= '$cutoff_sql'
        $del
      ");
      if ($q && ($r=$q->fetch_assoc())) $sum += (float)$r['borc'];
    }
  }

  // -------- auto debt --------
  if (table_exists($conn,'satislar')) {
    $dtCol  = pick_col_best($conn,'satislar', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
    $amtCol = pick_col_best($conn,'satislar', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);
    if ($dtCol !== '' && $amtCol !== '') {
      $dtE = $conn->real_escape_string($dtCol);
      $amE = $conn->real_escape_string($amtCol);
      $del = col_exists($conn,'satislar','deleted_at') ? " AND sa.deleted_at IS NULL" : "";

      $q = $conn->query("
        SELECT COALESCE(SUM(GREATEST(COALESCE(sa.`$amE`,0) - COALESCE(p.paid,0), 0)),0) AS borc
        FROM satislar sa
        LEFT JOIN (
          SELECT `$pscE` AS sid, COALESCE(SUM(`$pacE`),0) AS paid
          FROM satis_odenisleri
          WHERE LOWER(COALESCE(`$ptcE`,''))='auto'
            AND `$pdcE` <= '$cutoff_sql'
            $payNotDel
          GROUP BY `$pscE`
        ) p ON p.sid = sa.id
        WHERE sa.`$dtE` <= '$cutoff_sql'
        $del
      ");
      if ($q && ($r=$q->fetch_assoc())) $sum += (float)$r['borc'];
    }
  }

  // -------- sifaris debt --------
  if (table_exists($conn,'sifarisler')) {
    $odCol = pick_col_best($conn,'sifarisler',
      ['created_at','tarix','sifaris_tarixi','tarix_saat','date','dt'],
      ['created','tarix','sifaris','date','dt']
    );
    if ($odCol === '' || !col_exists($conn,'sifarisler',$odCol)) {
      $odCol = col_exists($conn,'sifarisler','created_at') ? 'created_at' : 'tarix';
    }

    $qtyCol = null;
    foreach (['miqdar','qty','say','count'] as $c) { if (col_exists($conn,'sifarisler',$c)) { $qtyCol=$c; break; } }

    $priceCol = pick_col_best($conn,'sifarisler',
      ['yekun_mebleg','umumi_mebleg','total','mebleg','summ','yekun','qiymet','price'],
      ['yekun','umumi','total','mebleg','summ','qiymet','price']
    );
    if ($priceCol === '' && col_exists($conn,'sifarisler','satis')) $priceCol = 'satis';

    $orderTotalExpr = "COALESCE(s.satis,0)";
    if ($priceCol) {
      $pc = $conn->real_escape_string($priceCol);
      if ($qtyCol && ($priceCol==='qiymet' || $priceCol==='price')) {
        $qc = $conn->real_escape_string($qtyCol);
        $orderTotalExpr = "COALESCE(s.`$pc`,0) * GREATEST(COALESCE(s.`$qc`,1),1)";
      } else {
        $orderTotalExpr = "COALESCE(s.`$pc`,0)";
      }
    }

    $advCol = pick_col_best($conn,'sifarisler',
      ['avans','avans_mebleg','avans_meblegi','ilkin_odenis','advance','advance_amount'],
      ['avans','advance','ilkin']
    );
    $advExpr = ($advCol !== '' && col_exists($conn,'sifarisler',$advCol))
      ? "COALESCE(s.`".$conn->real_escape_string($advCol)."`,0)"
      : "0";

    $odE  = $conn->real_escape_string($odCol);
    $del  = col_exists($conn,'sifarisler','deleted_at') ? " AND s.deleted_at IS NULL" : "";

    $q = $conn->query("
      SELECT COALESCE(SUM(GREATEST(($orderTotalExpr) - ($advExpr + COALESCE(p.paid,0)), 0)),0) AS borc
      FROM sifarisler s
      LEFT JOIN (
        SELECT `$pscE` AS sid, COALESCE(SUM(`$pacE`),0) AS paid
        FROM satis_odenisleri
        WHERE LOWER(COALESCE(`$ptcE`,''))='sifaris'
          AND `$pdcE` <= '$cutoff_sql'
          $payNotDel
        GROUP BY `$pscE`
      ) p ON p.sid = s.id
      WHERE s.`$odE` <= '$cutoff_sql'
      $del
    ");
    if ($q && ($r=$q->fetch_assoc())) $sum += (float)$r['borc'];
  }

  return round($sum, 2);
}







/* =========================
   Link config
========================= */
$isci_hesabim_page       = 'isci_hesabim.php';
$isci_hesabim_user_param = 'user_id';

$sifaris_view_page  = 'sifaris_bax.php';
$sifaris_view_param = 'id';

$xerc_list_page = 'xercler.php';

$satis_view_page = 'satislar.php';

/* =========================
   Ay/İl
========================= */
$il = isset($_GET['il']) ? (int)$_GET['il'] : (int)date('Y');
$ay = isset($_GET['ay']) ? (int)$_GET['ay'] : (int)date('n');
if ($ay < 1 || $ay > 12) $ay = (int)date('n');
if ($il < 2020 || $il > 2100) $il = (int)date('Y');

$basla = sprintf('%04d-%02d-01', $il, $ay);
$bitir = date('Y-m-t', strtotime($basla));

$basla_sql = $conn->real_escape_string($basla . ' 00:00:00');
$bitir_sql = $conn->real_escape_string($bitir . ' 23:59:59');

$bugun = date('Y-m-d');
$monthTitle = sprintf('%02d/%04d', $ay, $il);

/* =========================
   İş günü sayı
========================= */
function workdays_without_sunday_month(int $year, int $month): int {
  $start = new DateTime(sprintf('%04d-%02d-01', $year, $month));
  $end   = clone $start;
  $end->modify('last day of this month');
  $count = 0;
  while ($start <= $end) { if ($start->format('w') != 0) $count++; $start->modify('+1 day'); }
  return $count;
}
$ish_gunu_sayi = workdays_without_sunday_month($il, $ay);

/* =========================
   Workers (usta adını düzgün tap)
========================= */
$workers = [];
$workerNameById = [];
if (table_exists($conn,'users')) {

  // 1) əvvəl tək sütunla ad tapmağa çalış
  $nameCol = axca_find_text_col($conn,'users', [
    'adsoyad','ad_soyad','fullname','full_name',
    'ad','adi','name','username','user_name','display'
  ]);

  $nameExpr = "CAST(u.id AS CHAR)";

  if ($nameCol) {
    $col = $conn->real_escape_string($nameCol);
    $nameExpr = "NULLIF(TRIM(u.`$col`),'')";
  } else {
    // 2) ad + soyad ayrı sütunlardadırsa birləşdir
    $hasAd    = col_exists($conn,'users','ad')    || col_exists($conn,'users','adi');
    $hasSoyad = col_exists($conn,'users','soyad');

    $adCol = col_exists($conn,'users','ad') ? 'ad' : (col_exists($conn,'users','adi') ? 'adi' : null);

    if ($hasAd && $hasSoyad && $adCol) {
      $adColEsc = $conn->real_escape_string($adCol);
      $nameExpr = "NULLIF(TRIM(CONCAT(COALESCE(u.`$adColEsc`,''),' ',COALESCE(u.`soyad`,''))), '')";
    }
  }

  $whereRole = "1=1";
  if (col_exists($conn,'users','rol')) {
    $whereRole .= " AND (u.rol IS NULL OR u.rol NOT IN ('admin','superadmin'))";
  }

  $wQ = $conn->query("
    SELECT u.id, COALESCE($nameExpr, CONCAT('ID:',u.id)) AS ad
    FROM users u
    WHERE $whereRole
    ORDER BY ad ASC
  ");

  if ($wQ) {
    while ($r = $wQ->fetch_assoc()) {
      $workers[] = ['id'=>(int)$r['id'], 'ad'=>(string)$r['ad']];
    }
  }

  foreach ($workers as $wk) $workerNameById[(int)$wk['id']] = (string)$wk['ad'];
}










/* =========================
   ✅ İDEAL MAAŞ (gecikməsiz + tam iş günü) — bu günə qədər
   + ✅ HESABLANIB (cache cəmi)
   + ✅ KƏSR (ideal - hesablanıb)
========================= */
$ideal_maas_to_date        = 0.0;
$ideal_maas_hesablanib     = 0.0;
$ideal_maas_kesr_to_date   = 0.0;

$ideal_maas_items   = [];
$ideal_maas_html    = '<div class="tip-line">Məlumat yoxdur.</div>';

$to_date = ($bugun < $bitir) ? $bugun : $bitir;
if ($to_date < $basla) $to_date = $basla;

// ✅ cache map (user_id => (tarix => yekun))  — bu günə qədər
$cache_map = [];
if (table_exists($conn,'isci_gun_yekun_cache')) {
  $bs = $conn->real_escape_string($basla);
  $td = $conn->real_escape_string($to_date);
  $cq = $conn->query("
    SELECT user_id, tarix, COALESCE(yekun,0) AS yekun
    FROM isci_gun_yekun_cache
    WHERE tarix BETWEEN '$bs' AND '$td'
  ");
  if ($cq) while($cr = $cq->fetch_assoc()){
    $uid = (int)$cr['user_id'];
    $d   = (string)$cr['tarix'];
    $cache_map[$uid][$d] = (float)$cr['yekun'];
  }
}

if (table_exists($conn,'isci_maas') && $ish_gunu_sayi > 0 && !empty($workers)) {

  $selM    = col_exists($conn,'isci_maas','ayliq_maas') ? "COALESCE(ayliq_maas,0) AS ayliq_maas" : "0 AS ayliq_maas";
  $selHire = col_exists($conn,'isci_maas','ise_qebul_tarixi') ? "COALESCE(ise_qebul_tarixi,'') AS hire_date" : "'' AS hire_date";
  $selExit = col_exists($conn,'isci_maas','isden_cixis_tarixi') ? "COALESCE(isden_cixis_tarixi,'') AS exit_date" : "'' AS exit_date";
  $selApply= col_exists($conn,'isci_maas','maas_cerime_apply') ? "COALESCE(maas_cerime_apply,1) AS maas_apply" : "1 AS maas_apply";

  $ids = array_values(array_unique(array_map(fn($w)=>(int)$w['id'], $workers)));
  $in  = implode(',', $ids);

  $maasByUid = [];
  $qM = $conn->query("SELECT user_id, $selM, $selHire, $selExit, $selApply FROM isci_maas WHERE user_id IN ($in)");
  if ($qM) {
    while ($r = $qM->fetch_assoc()) {
      $maasByUid[(int)$r['user_id']] = $r;
    }
  }

  foreach ($workers as $wk) {
    $uid = (int)$wk['id'];
    $ad  = (string)$wk['ad'];

    $mr     = $maasByUid[$uid] ?? null;
    $ayliq  = (float)($mr['ayliq_maas'] ?? 0);
    $apply  = (int)($mr['maas_apply'] ?? 1);

    if ($apply === 0) continue;          // passiv işçi
    if ($ayliq <= 0.000001) continue;

    // range: ay daxilində + (hire/exit) + bu günə qədər
    $start = $basla;
    $end   = $to_date;

    $hire = trim((string)($mr['hire_date'] ?? ''));
    if ($hire !== '' && $hire > $start) $start = $hire;

    $exit = trim((string)($mr['exit_date'] ?? ''));
    if ($exit !== '' && $exit < $end) $end = $exit;

    if ($end < $start) continue;

    // ✅ ideal: ayliq / ay iş günü * işləməli olduğu iş günləri (bazar çıx)
    $workdays_to_date = count_workdays_excluding_sunday_range($start, $end);
    if ($workdays_to_date <= 0) continue;

    $daily_rate = $ayliq / (float)$ish_gunu_sayi;
    $ideal_amt  = $daily_rate * $workdays_to_date;

    // ✅ hesablanıb: cache-dən real cəm (Günün yekunu)
    $hesab = 0.0;
    $ds = new DateTime($start);
    $de = new DateTime($end);
    $de->setTime(0,0,0);
    while ($ds <= $de) {
      $dd = $ds->format('Y-m-d');
      if ((int)$ds->format('w') !== 0) { // bazarı saymırıq
        $hesab += (float)($cache_map[$uid][$dd] ?? 0.0);
      }
      $ds->modify('+1 day');
    }

    $ideal_amt = round($ideal_amt, 2);
    $hesab     = round($hesab, 2);

    // ✅ kəsr (ideal - hesab)
    $kesr = round($ideal_amt - $hesab, 2);

    $ideal_maas_to_date    += $ideal_amt;
    $ideal_maas_hesablanib += $hesab;
    $ideal_maas_kesr_to_date += $kesr;

    $link = $isci_hesabim_page.'?'.urlencode($isci_hesabim_user_param).'='.urlencode((string)$uid)
          .'&il='.urlencode((string)$il).'&ay='.urlencode((string)$ay);

    $left = '<span class="tip-name wk-name">'.h($ad).'</span>'
          . '<span class="tip-sub"> — '.h((string)$workdays_to_date).' gün</span>';

 $right = tip_kv2_ideal_kesr((float)$ideal_amt, (float)$kesr);


    $ideal_maas_items[] = tip_row_link($link, $left, $right, 'wk');
  }

  $ideal_maas_to_date      = round($ideal_maas_to_date, 2);
  $ideal_maas_hesablanib   = round($ideal_maas_hesablanib, 2);
  $ideal_maas_kesr_to_date = round($ideal_maas_kesr_to_date, 2);

  $ideal_maas_html = tip_box_html_from_items($ideal_maas_items);
}












/* =========================
   PLAN maaş cache (AUTO) — loop etməsin
========================= */
$plan_cache_exists = table_exists($conn,'isci_gun_yekun_cache');

$auto_cache_needed = 0;
$auto_cache_missing_ids = [];

if ($plan_cache_exists && !empty($workers)) {

  // cari ay isə bu günə qədər
  $need_end = ($bugun < $bitir) ? $bugun : $bitir;
  if ($need_end < $basla) $need_end = $basla;

  // isci_maas meta (maaş + hire/exit + apply)
  $maasMeta = [];
  if (table_exists($conn,'isci_maas')) {
    $selM    = col_exists($conn,'isci_maas','ayliq_maas') ? "COALESCE(ayliq_maas,0) AS ayliq_maas" : "0 AS ayliq_maas";
    $selHire = col_exists($conn,'isci_maas','ise_qebul_tarixi') ? "COALESCE(ise_qebul_tarixi,'') AS hire_date" : "'' AS hire_date";
    $selExit = col_exists($conn,'isci_maas','isden_cixis_tarixi') ? "COALESCE(isden_cixis_tarixi,'') AS exit_date" : "'' AS exit_date";
    $selApply= col_exists($conn,'isci_maas','maas_cerime_apply') ? "COALESCE(maas_cerime_apply,1) AS maas_apply" : "1 AS maas_apply";

    $ids = array_values(array_unique(array_map(fn($w)=>(int)$w['id'], $workers)));
    $in  = implode(',', $ids);

    $qM = $conn->query("SELECT user_id, $selM, $selHire, $selExit, $selApply FROM isci_maas WHERE user_id IN ($in)");
    if ($qM) while($r=$qM->fetch_assoc()){
      $maasMeta[(int)$r['user_id']] = $r;
    }
  }

  // mövcud cache günləri (bazarı saymırıq)
  $haveDates = [];
  $bs = $conn->real_escape_string($basla);
  $ne = $conn->real_escape_string($need_end);

  $ids = array_values(array_unique(array_map(fn($w)=>(int)$w['id'], $workers)));
  $in  = implode(',', $ids);

  $qq = $conn->query("
    SELECT user_id, tarix
    FROM isci_gun_yekun_cache
    WHERE tarix BETWEEN '$bs' AND '$ne'
      AND user_id IN ($in)
  ");
  if ($qq) while($rr=$qq->fetch_assoc()){
    $uid = (int)$rr['user_id'];
    $d   = (string)$rr['tarix'];
    if ($d==='') continue;

    // bazar günü yox
    if ((int)(new DateTime($d))->format('w') === 0) continue;

    $haveDates[$uid][$d] = 1;
  }

  // kimlərdə çatışmır?
  foreach ($workers as $wk) {
    $uid = (int)$wk['id'];

    $mr = $maasMeta[$uid] ?? null;
    $apply = (int)($mr['maas_apply'] ?? 1);
    $ayliq = (float)($mr['ayliq_maas'] ?? 0);

    // ✅ passiv və ya maaşı olmayan işçi üçün cache tələb ETMƏ (loop-un əsas səbəbi)
    if ($apply === 0) continue;
    if ($ayliq <= 0.000001) continue;

    $start = $basla;
    $end   = $need_end;

    $hire = trim((string)($mr['hire_date'] ?? ''));
    if ($hire !== '' && $hire > $start) $start = $hire;

    $exit = trim((string)($mr['exit_date'] ?? ''));
    if ($exit !== '' && $exit < $end) $end = $exit;

    if ($end < $start) continue;

    $expected = count_workdays_excluding_sunday_range($start, $end);
    if ($expected <= 0) continue;

    $haveCnt = 0;
    $ds = new DateTime($start);
    $de = new DateTime($end);
    $de->setTime(0,0,0);

    while ($ds <= $de) {
      $dd = $ds->format('Y-m-d');
      if ((int)$ds->format('w') !== 0 && isset($haveDates[$uid][$dd])) $haveCnt++;
      $ds->modify('+1 day');
    }

    if ($haveCnt < $expected) {
      $auto_cache_missing_ids[] = $uid;
    }
  }

  $auto_cache_missing_ids = array_values(array_unique($auto_cache_missing_ids));
  $auto_cache_needed = !empty($auto_cache_missing_ids) ? 1 : 0;
}

// ======================================================
// ✅ WARM CACHE endpoint (btnCache bunu çağıracaq)
// URL: umumi_hesabat.php?warm_cache=1&il=YYYY&ay=MM
// ======================================================
$warmKey = 'umumi_hesabat_warm_' . $il . '_' . $ay;

if (isset($_GET['warm_cache']) && (int)$_GET['warm_cache'] === 1) {
  header('Content-Type: application/json; charset=utf-8');



  if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    echo json_encode(['ok'=>false,'err'=>'Yalnız admin.'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // ✅ CSRF də əlavə et (warm_cache də qorunsun)
  $csrf = (string)($_POST['csrf'] ?? '');
  $sess = (string)($_SESSION['csrf'] ?? '');
  if ($sess === '' || !hash_equals($sess, $csrf)) {
    echo json_encode(['ok'=>false,'err'=>'CSRF səhvdir.'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // 5 dəqiqə “cooldown” (istəsən azaldarıq)
  $now = time();
  if (isset($_SESSION[$warmKey]) && ($now - (int)$_SESSION[$warmKey]) < 300) {
    echo json_encode([
      'ok' => true,
      'cooldown' => true,
      'message' => 'Warm bu ay üçün az əvvəl edilib (5 dəqiqə).'
    ], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // warm ediləcək user-lar: yalnız çatışmayanlar
  $todo = $auto_cache_missing_ids ?? [];
  $todo = array_values(array_unique(array_map('intval', $todo)));

  // limit (serveri yormayaq)
  $limit = 60;
  $slice = array_slice($todo, 0, $limit);

  $ok = 0; $fail = 0;
  foreach ($slice as $uid) {
    if ($uid <= 0) continue;
    if (axca_warm_user_cache_month($uid, $ay, $il)) $ok++;
    else $fail++;
  }

  $_SESSION[$warmKey] = time();

  echo json_encode([
    'ok' => true,
    'warmed_ok' => $ok,
    'warmed_fail' => $fail,
    'requested' => count($todo),
    'processed' => count($slice),
    'remaining' => max(count($todo) - count($slice), 0),
  ], JSON_UNESCAPED_UNICODE);
  exit;
}









$plan_per_user_day = [];
if ($plan_cache_exists) {
  $q = $conn->query("SELECT user_id, tarix, yekun FROM isci_gun_yekun_cache WHERE tarix BETWEEN '{$conn->real_escape_string($basla)}' AND '{$conn->real_escape_string($bitir)}'");
  if ($q) while ($r=$q->fetch_assoc()) {
    $uid=(int)$r['user_id'];
    $d=(string)$r['tarix'];
    $plan_per_user_day[$uid][$d] = (float)($r['yekun'] ?? 0);
  }
}




// ✅ Plan tooltip üçün işçi meta (hire/exit/apply/maaş)
$planMaasMeta = [];
if (table_exists($conn,'isci_maas') && !empty($workers)) {

  $selM     = col_exists($conn,'isci_maas','ayliq_maas') ? "COALESCE(ayliq_maas,0) AS ayliq_maas" : "0 AS ayliq_maas";
  $selHire  = col_exists($conn,'isci_maas','ise_qebul_tarixi') ? "COALESCE(ise_qebul_tarixi,'') AS hire_date" : "'' AS hire_date";
  $selExit  = col_exists($conn,'isci_maas','isden_cixis_tarixi') ? "COALESCE(isden_cixis_tarixi,'') AS exit_date" : "'' AS exit_date";
  $selApply = col_exists($conn,'isci_maas','maas_cerime_apply') ? "COALESCE(maas_cerime_apply,1) AS maas_apply" : "1 AS maas_apply";

  $ids = array_values(array_unique(array_map(fn($w)=>(int)$w['id'], $workers)));
  $in  = implode(',', $ids);

  $qM = $conn->query("SELECT user_id, $selM, $selHire, $selExit, $selApply FROM isci_maas WHERE user_id IN ($in)");
  if ($qM) {
    while ($r = $qM->fetch_assoc()) {
      $planMaasMeta[(int)$r['user_id']] = $r;
    }
  }
}









$maas_plan_map  = [];
$maas_plan_html = [];
$dtPlan = new DateTime($basla);
$endPlan= new DateTime($bitir);
while ($dtPlan <= $endPlan) {
  $d = $dtPlan->format('Y-m-d');
  $sum = 0.0; $items = [];
 foreach ($workers as $wk) {
  $uid = (int)$wk['id'];
  $ad  = (string)$wk['ad'];

  // ✅ İşdən çıxan / passiv olan işçi bu gündə görünməsin
  $mr    = $planMaasMeta[$uid] ?? null;
  $apply = (int)($mr['maas_apply'] ?? 1);
  $ayliq = (float)($mr['ayliq_maas'] ?? 0);

  // istəsən bunları saxlayaq (mən məsləhət görürəm):
  if ($apply === 0) continue;
  if ($ayliq <= 0.000001) continue;

  $hire = substr(trim((string)($mr['hire_date'] ?? '')), 0, 10); // YYYY-MM-DD
  $exit = substr(trim((string)($mr['exit_date'] ?? '')), 0, 10); // YYYY-MM-DD

  if ($hire !== '' && $d < $hire) continue;  // hələ işə başlamayıb
  if ($exit !== '' && $d > $exit) continue;  // ✅ işdən çıxıbsa, çıxış tarixindən SONRA göstərmə

  $yek = (float)($plan_per_user_day[$uid][$d] ?? 0.0);

  $link = $isci_hesabim_page.'?'.urlencode($isci_hesabim_user_param).'='.urlencode((string)$uid)
        .'&il='.urlencode((string)$il).'&ay='.urlencode((string)$ay).'#d-'.urlencode($d);

  $sum += $yek;
  $items[] = tip_row_link($link, '<span class="tip-name wk-name">'.h($ad).'</span>', money_html($yek), 'wk');
}

  $maas_plan_map[$d]  = $sum;
  $maas_plan_html[$d] = tip_box_html_from_items($items);
  $dtPlan->modify('+1 day');
}

/* =========================
   Faktiki maaş (isci_odenisleri)
========================= */
$fakt_map = [];
$total_maas_faktiki = 0.0;
if (table_exists($conn,'isci_odenisleri')) {
  $has_qeyd = col_exists($conn,'isci_odenisleri','qeyd');
  $qeydSel = $has_qeyd ? "o.qeyd" : "'' AS qeyd";
  $q = $conn->query("SELECT o.id, o.user_id, DATE(o.tarix) AS gun, COALESCE(o.mebleg,0) AS meb, $qeydSel FROM isci_odenisleri o WHERE o.tarix BETWEEN '$basla_sql' AND '$bitir_sql' ORDER BY o.tarix DESC, o.id DESC");
  if ($q) while ($r=$q->fetch_assoc()) {
    $d=(string)$r['gun'];
    $uid=(int)$r['user_id'];
    $meb=(float)$r['meb'];
    $qeyd=(string)($r['qeyd'] ?? '');
    if (!isset($fakt_map[$d])) $fakt_map[$d] = ['sum'=>0.0,'cnt'=>0,'items'=>[]];
    $fakt_map[$d]['sum'] += $meb;
    $fakt_map[$d]['cnt']++;
    $ad = $workerNameById[$uid] ?? ('ID:'.$uid);
    $link = $isci_hesabim_page.'?'.urlencode($isci_hesabim_user_param).'='.urlencode((string)$uid).'&il='.urlencode((string)$il).'&ay='.urlencode((string)$ay).'#payments';
$left = '<span class="tip-name wk-name">'.h($ad).'</span>'
      . ($qeyd!=='' ? '<span class="tip-sub"> — '.h($qeyd).'</span>' : '');
    $fakt_map[$d]['items'][] = tip_row_link($link, $left, money_html($meb));
  }
  finalize_map_html($fakt_map);
  foreach ($fakt_map as $d=>$info) $total_maas_faktiki += (float)$info['sum'];
}

/* =========================
   Digər xərclər (gunluk_xercler)
========================= */
$xerc_map = [];
if (table_exists($conn,'gunluk_xercler')) {
  $q = $conn->query("
    SELECT id, tarix, COALESCE(mebleg,0) AS meb,
           COALESCE(xerc_tip,'') AS xerc_tip,
           COALESCE(alt_kateqoriya,'') AS alt,
           COALESCE(mehsul_adi,'') AS mehsul,
           COALESCE(qeyd,'') AS qeyd
    FROM gunluk_xercler
    WHERE tarix BETWEEN '{$conn->real_escape_string($basla)}' AND '{$conn->real_escape_string($bitir)}'
    ORDER BY tarix DESC, id DESC
  ");
  if ($q) while ($r=$q->fetch_assoc()) {
    $d=(string)$r['tarix'];
    $meb=(float)$r['meb'];
    if (!isset($xerc_map[$d])) $xerc_map[$d] = ['sum'=>0.0,'cnt'=>0,'items'=>[]];
    $xerc_map[$d]['sum'] += $meb;
    $xerc_map[$d]['cnt']++;
    $link = $xerc_list_page.'?r=custom&f='.urlencode($d).'&t='.urlencode($d);
    $leftParts = [];
    if ($r['xerc_tip']!=='') $leftParts[] = (string)$r['xerc_tip'];
    if ($r['alt']!=='')     $leftParts[] = (string)$r['alt'];
    if ($r['mehsul']!=='')  $leftParts[] = (string)$r['mehsul'];
    if ($r['qeyd']!=='')    $leftParts[] = (string)$r['qeyd'];
    $left = '<span class="tip-name">'.h('#'.$r['id']).'</span> <span class="tip-sub">'.h(implode(' / ', $leftParts)).'</span>';
    $xerc_map[$d]['items'][] = tip_row_link($link, $left, money_html($meb));
  }
  finalize_map_html($xerc_map);
}

/* =========================================================
   MAPS
========================================================= */
$sales_written_map = []; // satış yazılan
$satis_pay_map     = []; // satış ödənişi (kassa)
$avans_map         = []; // avans
$borc_odenis_map   = []; // borc ödənişi
$catdir_open_map   = []; // çatdırılmayan
$qaliq_odenis_map   = []; // ✅ keçən ay satışının bu ay gələn ödənişi (cash-in)
$delivered_debt_map = []; // ✅ çatdırılıb borc qalıb (indikator, cash-in deyil)
$yigim_map         = []; // yığım tamam

/* =========================================================
   1) Manual satışlar -> Sales written
========================================================= */
if (table_exists($conn,'satis_manual')) {
$dtCol  = pick_col_best($conn,'satis_manual', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
$amtCol = pick_col_best($conn,'satis_manual', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);


  $smNameCol  = axca_find_text_col($conn,'satis_manual', ['sifaris_adi','mehsul_adi','satis_adi','title','ad','name','musteri_adi','musteri']);
  $smPhoneCol = axca_find_text_col($conn,'satis_manual', ['telefon','phone','mobile','tel']);
  $smAddrCol  = axca_find_text_col($conn,'satis_manual', ['unvan','ünvan','adres','address']);
  $smNoteCol  = axca_find_text_col($conn,'satis_manual', ['qeyd','note','aciqlama','description']);

  if ($dtCol && $amtCol) {
    $whereDel = col_exists($conn,'satis_manual','deleted_at') ? " AND sm.deleted_at IS NULL" : "";
    $dcol = $conn->real_escape_string($dtCol);
    $acol = $conn->real_escape_string($amtCol);

    $nameSel  = $smNameCol  ? "COALESCE(sm.`".str_replace('`','',$smNameCol)."`, '')"  : "''";
    $phoneSel = $smPhoneCol ? "COALESCE(sm.`".str_replace('`','',$smPhoneCol)."`, '')" : "''";
    $addrSel  = $smAddrCol  ? "COALESCE(sm.`".str_replace('`','',$smAddrCol)."`, '')"  : "''";
    $noteSel  = $smNoteCol  ? "COALESCE(sm.`".str_replace('`','',$smNoteCol)."`, '')"  : "''";

    $q = $conn->query("
      SELECT sm.id,
             DATE(sm.`$dcol`) AS gun,
             COALESCE(sm.`$acol`,0) AS amt,
             $nameSel  AS sname,
             $phoneSel AS phone,
             $addrSel  AS unvan,
             $noteSel  AS qeyd
      FROM satis_manual sm
      WHERE sm.`$dcol` BETWEEN '$basla_sql' AND '$bitir_sql'
      $whereDel
      ORDER BY sm.`$dcol` DESC, sm.id DESC
    ");
    if ($q) while ($r=$q->fetch_assoc()) {
      $d = (string)($r['gun'] ?? '');
      if ($d==='') continue;

      $sid = (int)$r['id'];
      $amt = (float)$r['amt'];

      $title = trim((string)$r['sname']);
      $phone = (string)$r['phone'];
      $unvan = trim((string)$r['unvan']);
      $qeyd  = trim((string)$r['qeyd']);

      $code = phone_last4($phone);
      if ($title==='') $title = 'Satış #'.$sid;

      $href = $satis_view_page.'?type=manual&edit='.$sid;

      $left = '<span class="tip-name">'.h(($code!==''?'ID: '.$code.' — ':'').$title).'</span>';
      if ($unvan!=='') $left .= '<br><span class="tip-sub">Ünvan: '.h($unvan).'</span>';
      if ($qeyd!=='')  $left .= '<br><span class="tip-sub">Qeyd: '.h($qeyd).'</span>';
      $left .= '<br><span class="tip-sub">Satış #'.h((string)$sid).'</span>';

      map_add($sales_written_map, $d, $amt, $href, $left);
    }
  }
}

/* =========================================================
   2) Auto satışlar (satislar) -> Sales written
========================================================= */
if (table_exists($conn,'satislar')) {
$dtCol  = pick_col_best($conn,'satislar', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
$amtCol = pick_col_best($conn,'satislar', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);

  $nmCol = col_exists($conn,'satislar','musteri_adi') ? 'musteri_adi' : (col_exists($conn,'satislar','musteri') ? 'musteri' : null);

  if ($dtCol && $amtCol) {
    $whereDel = col_exists($conn,'satislar','deleted_at') ? " AND deleted_at IS NULL" : "";
    $dcol = $conn->real_escape_string($dtCol);
    $acol = $conn->real_escape_string($amtCol);
    $labelSel = $nmCol ? "COALESCE(`".$conn->real_escape_string($nmCol)."`,'')" : "''";

    $q = $conn->query("
      SELECT id, DATE(`$dcol`) AS gun, COALESCE(`$acol`,0) AS amt, $labelSel AS label
      FROM satislar
      WHERE `$dcol` BETWEEN '$basla_sql' AND '$bitir_sql'
      $whereDel
      ORDER BY `$dcol` DESC, id DESC
    ");
    if ($q) while($r=$q->fetch_assoc()){
      $d=(string)$r['gun']; if($d==='') continue;
      $sid=(int)$r['id'];
      $amt=(float)$r['amt'];
      $lab=(string)$r['label'];

      $href = $satis_view_page.'?type=auto&edit='.$sid;
      $left = '<span class="tip-name">'.h('auto #'.$sid.' '.$lab).'</span>';
      map_add($sales_written_map, $d, $amt, $href, $left);
    }
  }
}

/* =========================================================
   3) Sifarişlər (sifarisler): sales_written + yığım + çatdırılmayan
========================================================= */
$catdirDoneAt = null;
$catdirPlanCol = null;
$yigimDoneAt = null;

if (table_exists($conn,'sifarisler')) {
  $sCols = get_columns($conn,'sifarisler');
  $labelExpr = axca_pick_best_order_label_expr($sCols,'s');

$orderDateCol = pick_col_best($conn,'sifarisler',
  ['created_at','tarix','sifaris_tarixi','tarix_saat','date','dt'],
  ['created','tarix','sifaris','date','dt']
);

if ($orderDateCol === '' || !col_exists($conn,'sifarisler',$orderDateCol)) {
  // fallback
  $orderDateCol = col_exists($conn,'sifarisler','created_at') ? 'created_at' : 'tarix';
}

// ✅ Məhsul adı sütununu tap (məs: mehsul_adi, product_name və s.)
// ✅ Məhsul/Təsvir sütununu tap (sifarisler-də məhsul ayrı sütundadırsa və ya təsvirə yazılırsa)
// ✅ Məhsul adı sütunu (dəqiq seç)
$prodCol = first_col_simple($conn, 'sifarisler', [
  'mehsul_adi','sifaris_adi','mehsul','product_name','product','item','model','sku','artikul','kod'
]);
if ($prodCol === '') {
  $prodCol = find_col_contains_simple($conn, 'sifarisler', ['mehsul','sifaris','product','item','model','sku','artikul','kod']);
}

// ✅ Təsvir/Açıqlama sütunu (view.php-dəki kimi)
$descCol2 = first_col_simple($conn, 'sifarisler', [
  'tesvir','aciqlama','aciklama','qeyd','note','description'
]);
if ($descCol2 === '') {
  $descCol2 = find_col_contains_simple($conn, 'sifarisler', ['tesvir','aciqlama','qeyd','note','desc']);
}

$prodSel = "'' AS product";
if ($prodCol !== '') {
  $pc = $conn->real_escape_string($prodCol);
  $prodSel = "NULLIF(TRIM(s.`$pc`),'') AS product";
}

$descSel2 = "'' AS sdesc";
if ($descCol2 !== '') {
  $dc2 = $conn->real_escape_string($descCol2);
  $descSel2 = "NULLIF(TRIM(s.`$dc2`),'') AS sdesc";
}












  $yigimDoneAt = axca_find_date_col($conn,'sifarisler',['yigim','yığım','yigim_tamam','yigim_done','assembly']);
  $catdirDoneAt= axca_find_date_col($conn,'sifarisler',['catdir','çatdir','delivery','teslim','catdirilma']);
  $catdirPlanCol= axca_find_date_col($conn,'sifarisler',['catdirilma_tarix','teslim_tarix','delivery_date','catdir_plan','teslimat_tarix']);

  // total expr
  $qtyCol = null;
  foreach (['miqdar','qty','say','count'] as $c) { if (col_exists($conn,'sifarisler',$c)) { $qtyCol=$c; break; } }
 $priceCol = pick_col_best($conn,'sifarisler',
  ['yekun_mebleg','umumi_mebleg','total','mebleg','summ','yekun','qiymet','price'],
  ['yekun','umumi','total','mebleg','summ','qiymet','price']
);

// heç nə tapmadısa ən sonda satis-i fallback et (sən istəsən bunu da çıxarda bilərik)
if ($priceCol === '' && col_exists($conn,'sifarisler','satis')) $priceCol = 'satis';


  $orderTotalExpr = "COALESCE(s.satis,0)";
  if ($priceCol) {
    $pc = $conn->real_escape_string($priceCol);
    if ($qtyCol && ($priceCol==='qiymet' || $priceCol==='price')) {
      $qc = $conn->real_escape_string($qtyCol);
      $orderTotalExpr = "COALESCE(s.`$pc`,0) * GREATEST(COALESCE(s.`$qc`,1),1)";
    } else {
      $orderTotalExpr = "COALESCE(s.`$pc`,0)";
    }
  }

  $whereDel = col_exists($conn,'sifarisler','deleted_at') ? " AND s.deleted_at IS NULL" : "";
  $odc = $conn->real_escape_string($orderDateCol);

  // 3a) Satış yazılan: sifariş yaradılan gün (ümumi qiymət)
 $q = $conn->query("
 SELECT s.id,
       DATE(s.`$odc`) AS gun,
       ($orderTotalExpr) AS amt,
       COALESCE($labelExpr, CONCAT('ID:',s.id)) AS label,
       $prodSel,
       $descSel2
FROM sifarisler s
  WHERE s.`$odc` BETWEEN '$basla_sql' AND '$bitir_sql'
  $whereDel
  ORDER BY s.`$odc` DESC, s.id DESC
");

  if ($q) while($r=$q->fetch_assoc()){
    $d=(string)$r['gun']; if($d==='') continue;
    $id=(int)$r['id'];
    $amt=(float)$r['amt'];
    $lab=(string)$r['label'];
    $href = $sifaris_view_page.'?'.$sifaris_view_param.'='.$id;
   $prod = trim((string)($r['product'] ?? ''));

$left = '<span class="tip-name">'.h('#'.$id.' '.$lab).'</span>';
if ($prod !== '') $left .= '<br><span class="tip-sub">Məhsul: '.h($prod).'</span>';
$left .= '<br><span class="tip-sub"> (sifariş)</span>';

map_add($sales_written_map, $d, $amt, $href, $left);

  }

  // 3b) Yığım tamam
  if ($yigimDoneAt) {
    $ydc = $conn->real_escape_string($yigimDoneAt);
    $q = $conn->query("
      SELECT s.id, DATE(s.`$ydc`) AS gun, ($orderTotalExpr) AS amt, COALESCE($labelExpr, CONCAT('ID:',s.id)) AS label
      FROM sifarisler s
      WHERE s.`$ydc` BETWEEN '$basla_sql' AND '$bitir_sql'
      $whereDel
      ORDER BY s.`$ydc` DESC, s.id DESC
    ");
    if ($q) while($r=$q->fetch_assoc()){
      $d=(string)$r['gun']; if($d==='') continue;
      $id=(int)$r['id']; $amt=(float)$r['amt']; $lab=(string)$r['label'];
      $href = $sifaris_view_page.'?'.$sifaris_view_param.'='.$id;
      map_add($yigim_map, $d, $amt, $href, '<span class="tip-name">'.h('#'.$id.' '.$lab).'</span>');
    }
  }

  // 3c) Çatdırılmayan (plan tarixi üzrə)
  $planExpr = $catdirPlanCol ? "s.`".$conn->real_escape_string($catdirPlanCol)."`" : "s.`$odc`";
  if ($catdirDoneAt) {
    $ddc = $conn->real_escape_string($catdirDoneAt);
    $q = $conn->query("
      SELECT s.id, DATE($planExpr) AS gun, ($orderTotalExpr) AS amt, COALESCE($labelExpr, CONCAT('ID:',s.id)) AS label
      FROM sifarisler s
      WHERE $planExpr BETWEEN '$basla_sql' AND '$bitir_sql'
        AND (s.`$ddc` IS NULL OR DATE(s.`$ddc`) > DATE($planExpr))
      $whereDel
      ORDER BY $planExpr DESC, s.id DESC
    ");
    if ($q) while($r=$q->fetch_assoc()){
      $d=(string)$r['gun']; if($d==='') continue;
      $id=(int)$r['id']; $amt=(float)$r['amt']; $lab=(string)$r['label'];
      $href = $sifaris_view_page.'?'.$sifaris_view_param.'='.$id;
      map_add($catdir_open_map, $d, $amt, $href, '<span class="tip-name">'.h('#'.$id.' '.$lab).'</span>');
    }
  }
}

























/* =========================================================
   4) Ödənişlər (satis_odenisleri) -> Avans / Satış ödənişi / Borc
   QAYDA:
   - İlk payment (ilk record):
       * first_amt >= total  -> Satış ödənişi
       * əks halda           -> Avans
   - Sonrakılar:
       * sifarişdə çatdırılma günü -> Satış ödənişi
       * başqa günlər              -> Borc ödənişi
========================================================= */

$satisPayTable = table_exists($conn,'satis_odenisleri') ? 'satis_odenisleri' : null;

$sPayTypeCol = $satisPayTable ? axca_find_text_col($conn,$satisPayTable,['satis_type','type','tip']) : null;
$sPaySidCol  = $satisPayTable ? axca_find_int_fk_col($conn,$satisPayTable,['satis_id','sale_id','sid','sifaris_id','order_id']) : null;
$sPayDtCol   = $satisPayTable ? axca_find_date_col($conn,$satisPayTable,['pay_dt','tarix','date','created_at','dt']) : null;
$sPayAmtCol  = $satisPayTable ? axca_find_amount_col($conn,$satisPayTable,['mebleg','amount','sum','paid']) : null;
$sPayNoteCol = $satisPayTable ? axca_find_text_col($conn,$satisPayTable,['qeyd','note','description','aciqlama']) : null;

if ($satisPayTable && $sPayTypeCol && $sPaySidCol && $sPayDtCol && $sPayAmtCol) {

  $pt = $conn->real_escape_string($satisPayTable);
  $tc = $conn->real_escape_string($sPayTypeCol);
  $sc = $conn->real_escape_string($sPaySidCol);
  $dc = $conn->real_escape_string($sPayDtCol);
  $ac = $conn->real_escape_string($sPayAmtCol);
  $noteSel = $sPayNoteCol ? "COALESCE(p.`".$conn->real_escape_string($sPayNoteCol)."`, '') AS qeyd" : "'' AS qeyd";
$payNotDelP   = not_deleted_sql($conn, $satisPayTable, 'p');
$payNotDelP1  = not_deleted_sql($conn, $satisPayTable, 'p1');
$payNotDelNoA = not_deleted_sql($conn, $satisPayTable, ''); // subquery üçün

$joinSNotDel  = (table_exists($conn,'sifarisler')    && col_exists($conn,'sifarisler','deleted_at'))    ? " AND s.deleted_at IS NULL"  : "";
$joinSmNotDel = (table_exists($conn,'satis_manual') && col_exists($conn,'satis_manual','deleted_at')) ? " AND sm.deleted_at IS NULL" : "";

  /* --- manual satış meta (total + day + label) --- */
$smDtCol  = table_exists($conn,'satis_manual')
  ? pick_col_best($conn,'satis_manual', ['created_at','tarix','date','dt'], ['created','tarix','date','dt'])
  : null;


$smAmtCol = table_exists($conn,'satis_manual')
  ? pick_col_best($conn,'satis_manual', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi'])
  : null;


  $smLabelCol = table_exists($conn,'satis_manual')
    ? axca_find_text_col($conn,'satis_manual',['musteri_adi','musteri','sifaris_adi','mehsul_adi','ad','name','title'])
    : null;





  /* --- auto satış meta (created day + label) --- */
  $saDtCol = table_exists($conn,'satislar')
    ? pick_col_best($conn,'satislar', ['created_at','tarix','date','dt'], ['created','tarix','date','dt'])
    : null;

  $saLabelCol = table_exists($conn,'satislar')
    ? axca_find_text_col($conn,'satislar', ['musteri_adi','musteri','ad','name','title'])
    : null;

  $joinSaNotDel = (table_exists($conn,'satislar') && col_exists($conn,'satislar','deleted_at'))
    ? " AND sa.deleted_at IS NULL" : "";








  /* --- sifariş meta (total + order_day + delivery_day + label) --- */
$orderDateColLocal = pick_col_best($conn,'sifarisler',
  ['created_at','tarix','sifaris_tarixi','tarix_saat','date','dt'],
  ['created','tarix','sifaris','date','dt']
);

if ($orderDateColLocal === '' || !col_exists($conn,'sifarisler',$orderDateColLocal)) {
  $orderDateColLocal = col_exists($conn,'sifarisler','created_at') ? 'created_at' : 'tarix';
}
$odc = $conn->real_escape_string($orderDateColLocal);

$priceCol = pick_col_best($conn,'sifarisler',
  ['yekun_mebleg','umumi_mebleg','total','mebleg','summ','yekun','qiymet','price'],
  ['yekun','umumi','total','mebleg','summ','qiymet','price']
);
if ($priceCol === '' && col_exists($conn,'sifarisler','satis')) $priceCol = 'satis';

  $orderTotalExpr = "COALESCE(s.satis,0)";
  if ($priceCol) {
    $pc = $conn->real_escape_string($priceCol);
    if ($qtyCol && ($priceCol==='qiymet' || $priceCol==='price')) {
      $qc = $conn->real_escape_string($qtyCol);
      $orderTotalExpr = "COALESCE(s.`$pc`,0) * GREATEST(COALESCE(s.`$qc`,1),1)";
    } else {
      $orderTotalExpr = "COALESCE(s.`$pc`,0)";
    }
  }

  $deliveryDaySel = ($catdirDoneAt ? "DATE(s.`".$conn->real_escape_string($catdirDoneAt)."`) AS delivery_day" : "NULL AS delivery_day");










  /* --- Bu ayın ödənişlərini çək (stype+sid) --- */
   $payRows = [];
  $needFirst = ['sifaris'=>[], 'manual'=>[]];

  $orderMeta = []; // ✅ çatdırılıb borc qalıb üçün meta

  $sqlPayRows = "
    SELECT
      p.id AS pid,
      LOWER(COALESCE(p.`$tc`,'')) AS stype,
      p.`$sc` AS sid,
      DATE(p.`$dc`) AS gun,
      COALESCE(p.`$ac`,0) AS meb,
      $noteSel,

      s.id AS oid,
      DATE(s.`$odc`) AS order_day,
      $deliveryDaySel,
      ($orderTotalExpr) AS order_total,
      COALESCE($labelExpr, CONCAT('ID:',s.id)) AS olabel,

      sm.id AS mid,
      ".($smDtCol ? "DATE(sm.`".$conn->real_escape_string($smDtCol)."`) AS mday" : "NULL AS mday").",
      ".($smAmtCol ? "COALESCE(sm.`".$conn->real_escape_string($smAmtCol)."`,0) AS mtotal" : "0 AS mtotal").",
      ".($smLabelCol ? "COALESCE(sm.`".$conn->real_escape_string($smLabelCol)."`, '') AS mlabel" : "'' AS mlabel").",









      sa.id AS aid,
      ".($saDtCol ? "DATE(sa.`".$conn->real_escape_string($saDtCol)."`) AS aday" : "NULL AS aday").",
      ".($saLabelCol ? "COALESCE(sa.`".$conn->real_escape_string($saLabelCol)."`, '') AS alabel" : "'' AS alabel")."











    FROM `$pt` p
    LEFT JOIN sifarisler s
      ON s.id = p.`$sc` AND LOWER(COALESCE(p.`$tc`,''))='sifaris' $joinSNotDel
      
      
          LEFT JOIN satislar sa
      ON sa.id = p.`$sc` AND LOWER(COALESCE(p.`$tc`,''))='auto' $joinSaNotDel

    LEFT JOIN satis_manual sm
      ON sm.id = p.`$sc` AND LOWER(COALESCE(p.`$tc`,''))='manual' $joinSmNotDel
    WHERE p.`$dc` BETWEEN '$basla_sql' AND '$bitir_sql'
      AND COALESCE(p.`$ac`,0) <> 0
      $payNotDelP
    ORDER BY p.`$dc` ASC, p.id ASC
  ";

  $q = $conn->query($sqlPayRows);
  if (!$q) {
    die("<pre style='background:#111;color:#fff;padding:12px;border-radius:8px;white-space:pre-wrap'>SQL ERROR:\n"
      . h($conn->error) . "\n\nSQL:\n" . h($sqlPayRows) . "</pre>");
  }

  while($r = $q->fetch_assoc()){
    $payRows[] = $r;

    $stype = (string)$r['stype'];
    $sid   = (int)$r['sid'];

    if ($stype === 'sifaris') {
      $needFirst['sifaris'][$sid] = 1;

      $oid = (int)($r['oid'] ?? 0);
      if ($oid > 0 && !isset($orderMeta[$oid])) {
        $orderMeta[$oid] = [
          'delivery_day' => (string)($r['delivery_day'] ?? ''),
          'total'        => (float)($r['order_total'] ?? 0),
          'label'        => (string)($r['olabel'] ?? ('ID:'.$oid)),
        ];
      }
    }

    if ($stype === 'manual') {
      $needFirst['manual'][$sid] = 1;
    }
  }




  /* --- ilk payment-i tap (PID + AMT) — hər sid üçün --- */
  $firstInfo = ['sifaris'=>[], 'manual'=>[]];

  foreach (['sifaris','manual'] as $tkey) {
    $ids = array_keys($needFirst[$tkey]);
    if (empty($ids)) continue;

    $ids = array_values(array_unique(array_map('intval',$ids)));
    $in  = implode(',', $ids);

  $qq = $conn->query("
  SELECT p1.`$sc` AS sid, p1.id AS pid, DATE(p1.`$dc`) AS pday, COALESCE(p1.`$ac`,0) AS pamt
  FROM `$pt` p1
  JOIN (
    SELECT `$sc` AS sid, MIN(`$dc`) AS first_dt
    FROM `$pt`
    WHERE LOWER(COALESCE(`$tc`,''))='$tkey'
      AND `$sc` IN ($in)
      $payNotDelNoA
    GROUP BY `$sc`
  ) x ON x.sid = p1.`$sc` AND p1.`$dc` = x.first_dt
  WHERE LOWER(COALESCE(p1.`$tc`,''))='$tkey'
    AND p1.`$sc` IN ($in)
    $payNotDelP1
  ORDER BY p1.`$sc` ASC, p1.id ASC
");


    if ($qq) while($rr = $qq->fetch_assoc()){
      $sid = (int)$rr['sid'];
      if (!isset($firstInfo[$tkey][$sid])) {
        $firstInfo[$tkey][$sid] = [
          'pid' => (int)$rr['pid'],
          'amt' => (float)$rr['pamt'],
          'day' => (string)$rr['pday'],
        ];
      }
    }
  }

  /* --- çatdırılma gününə qədər ödənən (çatdırılıb borc qalıb üçün) --- */
  $paidUntilDelivery = [];
















  // ✅ əvvəlki ayın aralığı (cari ayın "basla"sına görə)
  $curStart = new DateTime($basla);
  $prevStart = (clone $curStart)->modify('-1 month');
  $prevStart->modify('first day of this month');
  $prevEnd = (clone $prevStart)->modify('last day of this month');

  $prev_basla = $prevStart->format('Y-m-d');
  $prev_bitir = $prevEnd->format('Y-m-d');



























  /* --- classify --- */
  foreach ($payRows as $r) {

    $stype = (string)($r['stype'] ?? '');
    $gun   = (string)($r['gun'] ?? '');
    $sid   = (int)($r['sid'] ?? 0);
    $pid   = (int)($r['pid'] ?? 0);
    $meb   = (float)($r['meb'] ?? 0);
    $qeyd  = (string)($r['qeyd'] ?? '');

    /* ===== AUTO ===== */
      if ($stype === 'auto') {
      $sale_day = (string)($r['aday'] ?? ''); // auto satışın yaradılma günü

      $href = $satis_view_page.'?type=auto&edit='.$sid;
      $alab = trim((string)($r['alabel'] ?? ''));
      if ($alab==='') $alab = 'auto #'.$sid;

      // ✅ əgər satış keçən ay yaradılıbsa -> bu ay gələn ödəniş "QALIQ ÖDƏNİŞ" sayılır
      if ($sale_day !== '' && $sale_day >= $prev_basla && $sale_day <= $prev_bitir) {
        $left = '<span class="tip-name">'.h($alab).'</span>'
              . '<span class="tip-sub"> — keçən ay satışının qalıq ödənişi</span>'
              . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
              . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
map_add($qaliq_odenis_map, $gun, $meb, $href, $left);
        continue;
      }

      // normal halda əvvəlki kimi
      $left = '<span class="tip-name">'.h('auto #'.$sid).'</span>'
            . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
            . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
      map_add($satis_pay_map, $gun, $meb, $href, $left);
      continue;
    }

    /* ===== MANUAL ===== */
    if ($stype === 'manual') {
      $mtotal = (float)($r['mtotal'] ?? 0);
      $mlabel = trim((string)($r['mlabel'] ?? ''));
      if ($mlabel==='') $mlabel = 'manual #'.$sid;

      $href = $satis_view_page.'?type=manual&edit='.$sid;
      
      
      
            $sale_day = (string)($r['mday'] ?? ''); // manual satışın yaradılma günü

      if ($sale_day !== '' && $sale_day >= $prev_basla && $sale_day <= $prev_bitir) {
        $left = '<span class="tip-name">'.h($mlabel).'</span>'
              . '<span class="tip-sub"> — keçən ay satışının qalıq ödənişi</span>'
              . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
              . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
map_add($qaliq_odenis_map, $gun, $meb, $href, $left);
        continue;
      }

      
      

      $f = $firstInfo['manual'][$sid] ?? null;
      $isFirst = ($f && (int)$f['pid'] === $pid);
      $firstAmt = $f ? (float)$f['amt'] : $meb;

      if ($isFirst) {
        $full = ($mtotal <= 0.0005) ? true : ($firstAmt >= ($mtotal - 0.0005));
        if ($full) {
          $left = '<span class="tip-name">'.h($mlabel).'</span>'
                . '<span class="tip-sub"> — tam ödəniş (ilk payment)</span>'
                . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
                . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
          map_add($satis_pay_map, $gun, $meb, $href, $left);
        } else {
          $left = '<span class="tip-name">'.h($mlabel).'</span>'
                . '<span class="tip-sub"> — avans (ilk payment)</span>'
                . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
                . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
          map_add($avans_map, $gun, $meb, $href, $left);
        }
      } else {
        $left = '<span class="tip-name">'.h($mlabel).'</span>'
              . '<span class="tip-sub"> — borcdan ödəniş</span>'
              . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
              . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
        map_add($borc_odenis_map, $gun, $meb, $href, $left);
      }
      continue;
    }

    /* ===== SIFARIS ===== */
    if ($stype === 'sifaris') {
      $oid = (int)($r['oid'] ?? 0);
      if ($oid <= 0) continue;

      $order_total  = (float)($r['order_total'] ?? 0);
      $order_day    = (string)($r['order_day'] ?? '');
      $delivery_day = (string)($r['delivery_day'] ?? '');
      $olab         = (string)($r['olabel'] ?? ('ID:'.$oid));

      $href = $sifaris_view_page.'?'.$sifaris_view_param.'='.$oid;




      // ✅ sifariş keçən ay yaradılıbsa, bu ay gələn ödənişlər "QALIQ ÖDƏNİŞ" sayılır
      if ($order_day !== '' && $order_day >= $prev_basla && $order_day <= $prev_bitir) {
        $left = '<span class="tip-name">'.h('sifariş #'.$oid.' '.$olab).'</span>'
              . '<span class="tip-sub"> — keçən ay satışının qalıq ödənişi</span>'
              . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
              . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
map_add($qaliq_odenis_map, $gun, $meb, $href, $left);
        continue;
      }





      // çatdırılma gününə qədər topla (çatdırılıb borc qalıb üçün)
      if ($delivery_day !== '' && $gun !== '' && $gun <= $delivery_day) {
        if (!isset($paidUntilDelivery[$oid])) $paidUntilDelivery[$oid] = 0.0;
        $paidUntilDelivery[$oid] += $meb;
      }

      $f = $firstInfo['sifaris'][$oid] ?? null;
      $isFirst = ($f && (int)$f['pid'] === $pid);
      $firstAmt = $f ? (float)$f['amt'] : $meb;

      // 1) ilk payment -> avans / satış ödənişi
      if ($isFirst) {
        $full = ($order_total <= 0.0005) ? true : ($firstAmt >= ($order_total - 0.0005));
        if ($full) {
          $left = '<span class="tip-name">'.h('sifariş #'.$oid.' '.$olab).'</span>'
                . '<span class="tip-sub"> — tam ödəniş (ilk payment)</span>'
                . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
                . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
          map_add($satis_pay_map, $gun, $meb, $href, $left);
        } else {
          $left = '<span class="tip-name">'.h('sifariş #'.$oid.' '.$olab).'</span>'
                . '<span class="tip-sub"> — avans (ilk payment)</span>'
                . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
                . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
          map_add($avans_map, $gun, $meb, $href, $left);
        }
        continue;
      }

      // 2) çatdırılma günü -> satış ödənişi (kuryer)
      if ($delivery_day !== '' && $gun === $delivery_day) {
        $left = '<span class="tip-name">'.h('sifariş #'.$oid.' '.$olab).'</span>'
              . '<span class="tip-sub"> — çatdırılma ödənişi</span>'
              . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
              . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
        map_add($satis_pay_map, $gun, $meb, $href, $left);
        continue;
      }

      // 3) digər bütün ödənişlər -> borc
      $left = '<span class="tip-name">'.h('sifariş #'.$oid.' '.$olab).'</span>'
            . '<span class="tip-sub"> — borcdan ödəniş</span>'
            . '<span class="tip-sub"> — ödəniş #'.h((string)$pid).'</span>'
            . ($qeyd!=='' ? '<span class="tip-sub"> ('.h($qeyd).')</span>' : '');
      map_add($borc_odenis_map, $gun, $meb, $href, $left);
      continue;
    }
  }

  
  
  
  
  
  
  // ======================================================
// ✅ ÇATDIRILIB BORC QALIB  (indikator)
// delivery_day (çatdırılma günü) sonunda qalan borc = total - (çatdırılmaya qədər ödənən)
// ======================================================
if (table_exists($conn,'sifarisler') && $catdirDoneAt) {

  // 1) Bu ay çatdırılan sifarişləri götür
  $ddc = $conn->real_escape_string($catdirDoneAt);
  $whereDel = col_exists($conn,'sifarisler','deleted_at') ? " AND s.deleted_at IS NULL" : "";

  $deliveredOrders = []; // oid => ['delivery_day'=>..., 'total'=>..., 'label'=>...]
  $qDel = $conn->query("
    SELECT
      s.id AS oid,
      DATE(s.`$ddc`) AS delivery_day,
      ($orderTotalExpr) AS total,
      COALESCE($labelExpr, CONCAT('ID:',s.id)) AS label
    FROM sifarisler s
    WHERE s.`$ddc` BETWEEN '$basla_sql' AND '$bitir_sql'
    $whereDel
  ");
  if ($qDel) while($r = $qDel->fetch_assoc()){
    $oid = (int)($r['oid'] ?? 0);
    $day = (string)($r['delivery_day'] ?? '');
    if ($oid<=0 || $day==='') continue;
    $deliveredOrders[$oid] = [
      'delivery_day' => $day,
      'total' => (float)($r['total'] ?? 0),
      'label' => (string)($r['label'] ?? ('ID:'.$oid)),
    ];
  }

  // 2) Bu sifarişlər üçün ödənişləri ayın sonuna qədər çək (hamısını, tək bu ay deyil!)
  if (!empty($deliveredOrders) && $satisPayTable && $sPayTypeCol && $sPaySidCol && $sPayDtCol && $sPayAmtCol) {

    $pt = $conn->real_escape_string($satisPayTable);
    $tc = $conn->real_escape_string($sPayTypeCol);
    $sc = $conn->real_escape_string($sPaySidCol);
    $dc = $conn->real_escape_string($sPayDtCol);
    $ac = $conn->real_escape_string($sPayAmtCol);

    $ids = implode(',', array_map('intval', array_keys($deliveredOrders)));
    $notDel = col_exists($conn, $satisPayTable, 'deleted_at') ? " AND deleted_at IS NULL" : "";

    // ayın sonuna qədər ödənişlər (delivery_day bu ay içindədir)
    $qP = $conn->query("
      SELECT
        p.`$sc` AS oid,
        DATE(p.`$dc`) AS pday,
        COALESCE(p.`$ac`,0) AS meb
      FROM `$pt` p
      WHERE LOWER(COALESCE(p.`$tc`,''))='sifaris'
        AND p.`$sc` IN ($ids)
        AND p.`$dc` <= '$bitir_sql'
        $notDel
      ORDER BY p.`$dc` ASC, p.id ASC
    ");

    $paidUntilDelivery2 = []; // oid => sum
    if ($qP) while($pr = $qP->fetch_assoc()){
      $oid = (int)($pr['oid'] ?? 0);
      $pday = (string)($pr['pday'] ?? '');
      $meb = (float)($pr['meb'] ?? 0);

      if ($oid<=0 || $pday==='') continue;
      if (!isset($deliveredOrders[$oid])) continue;

      $delDay = (string)$deliveredOrders[$oid]['delivery_day'];
      if ($pday <= $delDay) {
        $paidUntilDelivery2[$oid] = (float)($paidUntilDelivery2[$oid] ?? 0) + $meb;
      }
    }

    // 3) Qalan borcu delivery_day-ə yaz
    foreach ($deliveredOrders as $oid => $meta) {
      $delDay = (string)$meta['delivery_day'];
      $total  = (float)$meta['total'];
      $paid   = (float)($paidUntilDelivery2[$oid] ?? 0.0);

      $rem = round($total - $paid, 2);
      if ($rem > 0.0005) {
        $href = $sifaris_view_page.'?'.$sifaris_view_param.'='.$oid;

        $left = '<span class="tip-name">'.h('sifariş #'.$oid.' '.$meta['label']).'</span>'
              . '<span class="tip-sub"> — çatdırıldı, borc qalıb</span>';

        // bu indikator olduğu üçün "məbləğ" kimi rem yazırıq
        map_add($delivered_debt_map, $delDay, $rem, $href, $left, 'warn');
      }
    }
  }
}

  
  
  
  
  
  
  
  
  

  finalize_map_html($satis_pay_map);
  finalize_map_html($avans_map);
  finalize_map_html($borc_odenis_map);
  finalize_map_html($delivered_debt_map);
finalize_map_html($qaliq_odenis_map);

    
}






/* finalize tooltip html */
finalize_map_html($sales_written_map);
finalize_map_html($satis_pay_map);
finalize_map_html($avans_map);
finalize_map_html($borc_odenis_map);
finalize_map_html($catdir_open_map);
finalize_map_html($delivered_debt_map);
finalize_map_html($yigim_map);








/* =========================
   KPI (Satış səhifəsi kimi): Ümumi satış / Avans / Ödəniş / Qalıq borc
   DƏYİŞİKLİK: Yalnız CARİ AYIN sifarişləri + Keçən ayın qalığı
========================= */

// KPI üçün bitiş tarixi (seçilən ayın sonu və ya bu gün)
$kpi_cutoff_date = ($bugun < $bitir) ? $bugun : $bitir;
$kpi_cutoff_sql  = $conn->real_escape_string($kpi_cutoff_date . ' 23:59:59');

// KPI üçün başlanğıc tarixi (ayın 1-i)
$kpi_start_sql   = $basla_sql; 

$kpi_sum_total = 0.0;
$kpi_sum_adv   = 0.0;
$kpi_sum_paid  = 0.0;
$kpi_sum_borc  = 0.0;
$kpi_rows_cnt  = 0;

$kpi_ids = ['manual'=>[], 'auto'=>[], 'sifaris'=>[]];
$kpi_total = ['manual'=>[], 'auto'=>[], 'sifaris'=>[]];
$kpi_adv   = ['sifaris'=>[]];

/* 1) manual sales - CARİ AY */
if (table_exists($conn,'satis_manual')) {
  $dtCol  = pick_col_best($conn,'satis_manual', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
  $amtCol = pick_col_best($conn,'satis_manual', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);
  if ($dtCol !== '' && $amtCol !== '') {
    $dcol = $conn->real_escape_string($dtCol);
    $acol = $conn->real_escape_string($amtCol);
    $whereDel = col_exists($conn,'satis_manual','deleted_at') ? " AND deleted_at IS NULL" : "";
    
    // DƏYİŞİKLİK: <= əvəzinə BETWEEN istifadə edirik
    $q = $conn->query("
      SELECT id, COALESCE(`$acol`,0) AS total
      FROM satis_manual 
      WHERE `$dcol` BETWEEN '$kpi_start_sql' AND '$kpi_cutoff_sql'
      $whereDel
    ");
    if ($q) while($r=$q->fetch_assoc()){
      $id = (int)$r['id'];
      $kpi_ids['manual'][$id]=1;
      $kpi_total['manual'][$id]=(float)$r['total'];
    }
  }
}

/* 2) auto sales - CARİ AY */
if (table_exists($conn,'satislar')) {
  $dtCol  = pick_col_best($conn,'satislar', ['created_at','tarix','date','dt'], ['created','tarix','date','dt']);
  $amtCol = pick_col_best($conn,'satislar', ['mebleg','total','yekun','umumi_mebleg'], ['mebleg','total','yekun','umumi']);
  if ($dtCol !== '' && $amtCol !== '') {
    $dcol = $conn->real_escape_string($dtCol);
    $acol = $conn->real_escape_string($amtCol);
    $whereDel = col_exists($conn,'satislar','deleted_at') ? " AND deleted_at IS NULL" : "";
    
    // DƏYİŞİKLİK: <= əvəzinə BETWEEN istifadə edirik
    $q = $conn->query("
      SELECT id, COALESCE(`$acol`,0) AS total
      FROM satislar 
      WHERE `$dcol` BETWEEN '$kpi_start_sql' AND '$kpi_cutoff_sql'
      $whereDel
    ");
    if ($q) while($r=$q->fetch_assoc()){
      $id = (int)$r['id'];
      $kpi_ids['auto'][$id]=1;
      $kpi_total['auto'][$id]=(float)$r['total'];
    }
  }
}

/* 3) orders (sifarisler) totals + avans - CARİ AY */
if (table_exists($conn,'sifarisler')) {
  $dcol = pick_col_best($conn,'sifarisler',
    ['created_at','tarix','sifaris_tarixi','tarix_saat','date','dt'],
    ['created','tarix','sifaris','date','dt']
  );
  if ($dcol === '' || !col_exists($conn,'sifarisler',$dcol)) {
    $dcol = col_exists($conn,'sifarisler','created_at') ? 'created_at' : 'tarix';
  }

  $totalCol = pick_col_best($conn,'sifarisler',
    ['yekun_mebleg','umumi_mebleg','total','mebleg','summ','yekun','qiymet','price'],
    ['yekun','umumi','total','mebleg','summ','qiymet','price']
  );
  if ($totalCol === '' && col_exists($conn,'sifarisler','satis')) $totalCol = 'satis';

  $advCol = pick_col_best($conn,'sifarisler',
    ['satis','avans','avans_mebleg','avans_meblegi','ilkin_odenis','advance','advance_amount'],
    ['satis','avans','advance','ilkin']
  );

  if ($dcol !== '' && $totalCol !== '') {
    $dc = $conn->real_escape_string($dcol);
    $tc = $conn->real_escape_string($totalCol);
    $ac = ($advCol !== '') ? $conn->real_escape_string($advCol) : '';
    $whereDel = col_exists($conn,'sifarisler','deleted_at') ? " AND deleted_at IS NULL" : "";

    // DƏYİŞİKLİK: <= əvəzinə BETWEEN istifadə edirik
    $q = $conn->query("
      SELECT id, 
             COALESCE(`$tc`,0) AS total, 
             ".($ac!=='' ? "COALESCE(`$ac`,0) AS adv" : "0 AS adv")."
      FROM sifarisler 
      WHERE `$dc` BETWEEN '$kpi_start_sql' AND '$kpi_cutoff_sql'
      $whereDel
    ");
    if ($q) while($r=$q->fetch_assoc()){
      $id = (int)$r['id'];
      $kpi_ids['sifaris'][$id]=1;
      $kpi_total['sifaris'][$id]=(float)$r['total'];
      $kpi_adv['sifaris'][$id]=(float)$r['adv'];
    }
  }
}

/* 4) payments total (all-time, sale üzrə) */
// Satış tapıldıqdan sonra onun ödənişini tam çəkməliyik ki, borc düzgün çıxsın
$kpi_pay = ['manual'=>[], 'auto'=>[], 'sifaris'=>[]];

if (table_exists($conn,'satis_odenisleri')) {
  $ptc = axca_find_text_col($conn,'satis_odenisleri',['satis_type','type','tip']);
  $psc = axca_find_int_fk_col($conn,'satis_odenisleri',['satis_id','sale_id','sid','sifaris_id','order_id']);
  $pac = axca_find_amount_col($conn,'satis_odenisleri',['mebleg','amount','sum','paid']);
  $pdc = axca_find_date_col($conn,'satis_odenisleri',['tarix','date','created_at','dt','pay_dt']);

  if ($ptc && $psc && $pac) {
    $tc = $conn->real_escape_string($ptc);
    $sc = $conn->real_escape_string($psc);
    $ac = $conn->real_escape_string($pac);
    $notDel = col_exists($conn,'satis_odenisleri','deleted_at') ? " AND deleted_at IS NULL" : "";

    // Ödənişləri bu günə qədər olanları sayırıq (cari satışın ödənişləri)
    $dtFilter = $pdc ? " AND `".$conn->real_escape_string($pdc)."` <= '$kpi_cutoff_sql'" : "";

    foreach (['manual','auto','sifaris'] as $tkey) {
      $ids = array_keys($kpi_ids[$tkey]);
      if (empty($ids)) continue;
      $in = implode(',', array_map('intval',$ids));

      $qq = $conn->query("
        SELECT `$sc` AS sid, COALESCE(SUM(`$ac`),0) AS s
        FROM satis_odenisleri
        WHERE LOWER(COALESCE(`$tc`,''))='$tkey'
          AND `$sc` IN ($in)
          $notDel
          $dtFilter
        GROUP BY `$sc`
      ");

      if ($qq) while($rr=$qq->fetch_assoc()){
        $kpi_pay[$tkey][(int)$rr['sid']] = (float)$rr['s'];
      }
    }
  }
}


/* 5) totals sum */
foreach (['manual','auto'] as $tkey) {
  foreach ($kpi_total[$tkey] as $id=>$total) {
    $paid = (float)($kpi_pay[$tkey][$id] ?? 0.0);
    $bal  = (float)$total - $paid;

    $kpi_rows_cnt++;
    $kpi_sum_total += (float)$total; // Bu indi yalnız CARİ AYIN cəmidir
    $kpi_sum_paid  += (float)$paid;
    if ($bal > 0.0001) $kpi_sum_borc += $bal;
  }
}
foreach ($kpi_total['sifaris'] as $id=>$total) {
  $adv  = (float)($kpi_adv['sifaris'][$id] ?? 0.0);
  $paid = $adv + (float)($kpi_pay['sifaris'][$id] ?? 0.0);
  $bal  = (float)$total - $paid;

  $kpi_rows_cnt++;
  $kpi_sum_total += (float)$total; // Bu indi yalnız CARİ AYIN cəmidir
  $kpi_sum_adv   += (float)$adv;
  $kpi_sum_paid  += (float)$paid;
  if ($bal > 0.0001) $kpi_sum_borc += $bal;
}

$kpi_sum_total = round($kpi_sum_total,2);
$kpi_sum_adv   = round($kpi_sum_adv,2);
$kpi_sum_paid  = round($kpi_sum_paid,2);
$kpi_sum_borc  = round($kpi_sum_borc,2);


// ✅ KPI DISPLAY FIX (aylıq baxış)
// 1) bu ayın sonuna/bu günə qədər (cari ay isə bu günə qədər)
$kpi_to_date = ($bugun < $bitir) ? $bugun : $bitir;

// 2) bu ayın ödənişləri (yalnız bu ay daxil olan pullar)
$kpi_paid_in_month = 0.0;
$dtX = new DateTime($basla);
$dtY = new DateTime($kpi_to_date);
while ($dtX <= $dtY) {
  $d = $dtX->format('Y-m-d');
  $kpi_paid_in_month += (float)($avans_map[$d]['sum'] ?? 0)
                     + (float)($borc_odenis_map[$d]['sum'] ?? 0)
                     + (float)($satis_pay_map[$d]['sum'] ?? 0)
+ (float)($qaliq_odenis_map[$d]['sum'] ?? 0); // keçən aydan qalıq ödəniş (cash-in)
  $dtX->modify('+1 day');
}
$kpi_paid_in_month = round($kpi_paid_in_month, 2);

// 3) ayın əvvəlinə qalan borc (carryover) -> Ümumi satışa əlavə edəcəyik
$prev_end_ymd = date('Y-m-d', strtotime($basla.' -1 day'));
$prev_end_sql = $conn->real_escape_string($prev_end_ymd.' 23:59:59');
// ✅ yalnız keçən ayın qalıq borcu (yanvarın qalıqları)
$prev_m_start = date('Y-m-01', strtotime($basla.' -1 month'));
$prev_m_end   = date('Y-m-t', strtotime($prev_m_start));

$prev_from_sql = $conn->real_escape_string($prev_m_start.' 00:00:00');
$prev_to_sql   = $conn->real_escape_string($prev_m_end.' 23:59:59');

// keçən ayın SONU (cutoff) - yəni yanvarın sonunda nə qalıbsa
$prev_cutoff_sql = $prev_to_sql;

$carry_prev_month = axca_sum_prev_month_remaining($conn, $prev_from_sql, $prev_to_sql, $prev_cutoff_sql);

// ✅ Ümumi satış display = bu ay satışları + keçən ayın qalıqları
$kpi_sum_total_display = round($kpi_sum_total + $carry_prev_month, 2);

// 4) bu günə/ayın sonuna qədər qalıq borc
$kpi_now_sql = $conn->real_escape_string($kpi_to_date.' 23:59:59');
$borc_now = axca_sum_borc_as_of($conn, $kpi_now_sql);
// ✅ display dəyərlər (SON)
$kpi_sum_total_display = round($kpi_sum_total + $carry_prev_month, 2); // yalnız cari ay + keçən ayın qalığı
$kpi_sum_paid_display  = $kpi_paid_in_month;                           // bu ay daxil olan pullar
$kpi_sum_borc_display  = $borc_now;                                    // bu günə qədər ümumi qalıq borc








/* =========================
   Daily rows + totals
========================= */
$daily_rows = [];

$total_avans = 0.0;
$total_borc_odenis = 0.0;
$total_satis_pay_to_date = 0.0;

$total_qaliq_odenis_to_date = 0.0;        // ✅ KEÇƏN AYDAN qalıq ödəniş (cash-in)
$total_delivered_debt_ind_to_date = 0.0;  // ✅ "çatdırılıb borc qalıb" indikator cəmi

$total_plan = 0.0;
$total_net = 0.0;
$total_xerc_to_date = 0.0;

// köhnə ad hardasa istifadə olunursa “alias” kimi saxla:
$total_delivered_debt_to_date = 0.0;


$running = 0.0;

$dt = new DateTime($basla);
$end= new DateTime($bitir);

while ($dt <= $end) {
  $d = $dt->format('Y-m-d');

  $swSum = (float)($sales_written_map[$d]['sum'] ?? 0);
  $swCnt = (int)($sales_written_map[$d]['cnt'] ?? 0);

  $spSum = (float)($satis_pay_map[$d]['sum'] ?? 0);
  $spCnt = (int)($satis_pay_map[$d]['cnt'] ?? 0);

  $aSum = (float)($avans_map[$d]['sum'] ?? 0);
  $aCnt = (int)($avans_map[$d]['cnt'] ?? 0);

  $bpSum = (float)($borc_odenis_map[$d]['sum'] ?? 0);
  $bpCnt = (int)($borc_odenis_map[$d]['cnt'] ?? 0);

  $oSum = (float)($catdir_open_map[$d]['sum'] ?? 0);
  $oCnt = (int)($catdir_open_map[$d]['cnt'] ?? 0);

  $qpSum = (float)($qaliq_odenis_map[$d]['sum'] ?? 0);   // keçən aydan qalıq ödəniş (cash-in)
$qpCnt = (int)($qaliq_odenis_map[$d]['cnt'] ?? 0);

$ddSum = (float)($delivered_debt_map[$d]['sum'] ?? 0); // indikator
$ddCnt = (int)($delivered_debt_map[$d]['cnt'] ?? 0);

// ✅ Yığım (yigim_map) — SƏNİN KODDA YOX İDİ, AMMA AŞAĞIDA İSTİFADƏ EDİRSƏN
$ySum = (float)($yigim_map[$d]['sum'] ?? 0);
$yCnt = (int)($yigim_map[$d]['cnt'] ?? 0);

// ✅ Plan / Fakt / Xərc — loop-da istifadə edirsən, mütləq burada çıxmalıdır
$plan = (float)($maas_plan_map[$d] ?? 0);
if ((new DateTime($d))->format('w') == 0) {  // bazar günü plan 0 olsun (istəsən silə bilərik)
  $plan = 0.0;
}

$fakt = (float)($fakt_map[$d]['sum'] ?? 0);  // faktiki maaş ödənişi (informativ)
$xerc = (float)($xerc_map[$d]['sum'] ?? 0);  // digər xərclər

// ✅ NET yalnız CASH-IN ilə hesablanır (indikator daxil deyil)
$cash_in = $aSum + $bpSum + $spSum + $qpSum;   // avans + borc ödənişi + satış ödənişi + qalıq ödəniş
$net = round($cash_in - ($plan + $xerc), 2);



  $cum = null;
  if ($d <= $bugun) {
   $running = round($running + $net, 2);
$total_qaliq_odenis_to_date += $qpSum;          // ✅ qalıq ödəniş (cash-in)
$total_delivered_debt_ind_to_date += $ddSum;    // ✅ indikator (cash-in DEYİL)
$total_delivered_debt_to_date = $total_delivered_debt_ind_to_date; // alias

$cum = $running;

    $total_avans += $aSum;
    $total_borc_odenis += $bpSum;
    $total_satis_pay_to_date += $spSum;
    $total_plan += $plan;
    $total_xerc_to_date += $xerc;


  }

  $daily_rows[] = [
    'tarix'=>$d,
    'swCnt'=>$swCnt,'swSum'=>$swSum,
    'spCnt'=>$spCnt,'spSum'=>$spSum,
    'yCnt'=>$yCnt,'ySum'=>$ySum,
    'aCnt'=>$aCnt,'aSum'=>$aSum,
    'bpCnt'=>$bpCnt,'bpSum'=>$bpSum,
    'oCnt'=>$oCnt,'oSum'=>$oSum,
    'ddCnt'=>$ddCnt,'ddSum'=>$ddSum,
    'plan'=>$plan,
    'fakt'=>$fakt,
    'xerc'=>$xerc,
    'net'=>$net,
    'cum'=>$cum
  ];

  $dt->modify('+1 day');
}

// ✅ Bu günə qədər yekun = Ödəniş cəmi - Plan maaş - Digər xərclər
$total_delivered_debt_to_date = $total_delivered_debt_to_date ?? 0.0; // ehtiyat

$odenis_cemi_to_date = round(
  $total_avans
  + $total_borc_odenis
  + $total_satis_pay_to_date
  + $total_qaliq_odenis_to_date,   // ✅ qalıq ödəniş daxildir
  2
);

// ✅ Bu günə qədər yekun = Cash-in - Plan - Xərc
$total_net = round($odenis_cemi_to_date - $total_plan - $total_xerc_to_date, 2);




function fmt_azn(float $v): string { return money_html($v); }
function is_today(string $d): bool { return $d === date('Y-m-d'); }
function is_sunday(string $d): bool { return (new DateTime($d))->format('w') == 0; }

?>
<!DOCTYPE html>
<html lang="az">
<head>
<meta charset="UTF-8">
<title>Ümumi gündəlik hesabat</title>
<meta name="viewport" content="width=device-width, initial-scale=1">

<style>
  :root{
    --bg:#f5f6fa; --card:#fff; --text:#0f172a; --muted:#64748b;
    --line:#e5e7eb; --soft:#f1f5f9; --ok:#16a34a; --bad:#dc2626; --warn:#b91c1c;
    --shadow:0 8px 20px rgba(2,6,23,.08); --radius:14px; --theadTop:0px;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--text);font-family:ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,Arial;padding:18px}
  .container{max-width:none;width:100%;margin:0}

  .topbar{
  position: static;   /* ✅ sticky söndü */
  top: auto;
  z-index: auto;

  background:var(--card);
  border:1px solid var(--line);
  border-radius:var(--radius);
  box-shadow:var(--shadow);
  padding:14px;
  display:flex;
  gap:12px;
  align-items:flex-start;
  justify-content:space-between;
}


  .title{display:flex;flex-direction:column;gap:4px;min-width:260px}
  .title h1{margin:0;font-size:18px;letter-spacing:.2px}
  .subtitle{color:var(--muted);font-size:12px;display:flex;gap:10px;flex-wrap:wrap}
  .chip{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);background:var(--soft);color:var(--muted);border-radius:999px;padding:4px 10px;font-size:12px;white-space:nowrap}

  .actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end}
  
  
  
  
  .top-filter{
  display:flex;
  gap:10px;
  align-items:flex-end;
  flex-wrap:wrap;
  margin-right:6px;
}
.top-filter .field{ gap:4px; }
.top-filter .field label{ font-size:11px; }
.top-filter .field input,
.top-filter .field select{
  height:38px;            /* səndəki input hündürlüyünə uyğun */
  padding:0 10px;
}

  .btn{
    appearance:none;border:1px solid var(--line);background:var(--card);color:var(--text);text-decoration:none;
    padding:10px 12px;border-radius:12px;font-size:13px;font-weight:700;display:inline-flex;align-items:center;gap:8px;cursor:pointer;transition:.15s ease
  }
  .btn:hover{transform:translateY(-1px);box-shadow:0 10px 20px rgba(2,6,23,.10)}
  .btn.primary{border-color:rgba(37,99,235,.25);background:rgba(37,99,235,.10);color:#1d4ed8}
  .btn.success{border-color:rgba(22,163,74,.22);background:rgba(22,163,74,.10);color:#166534}
  .btn.dark{border-color:rgba(15,23,42,.22);background:rgba(15,23,42,.92);color:#fff}
  .btn:disabled{opacity:.6;cursor:not-allowed;transform:none;box-shadow:none}

  .panel{margin-top:14px;background:var(--card);border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);padding:14px}
  .filters{display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap}
  .filters form{display:flex;gap:10px;align-items:end;flex-wrap:wrap}
  .field{display:flex;flex-direction:column;gap:6px}
  .field label{font-size:12px;color:var(--muted);font-weight:700}
  .field input,.field select{height:38px;padding:0 10px;border:1px solid var(--line);border-radius:10px;background:#fff;outline:none;font-size:13px}
  .small-note{font-size:12px;color:var(--muted)}
  #cacheStatus{font-size:12px;color:var(--muted);min-width:240px}








/* ✅ Kartlar default 3 sütun (12-lik grid-də 4 kart = 1 sırada) */
.s-card.span3{ grid-column: span 3; }


.s-card{
  grid-column:span 4;
  background:linear-gradient(180deg,#fff,#fbfdff);
  border:1px solid var(--line);
  border-radius:var(--radius);
  padding:12px;
  box-shadow:0 10px 24px rgba(2,6,23,.06);
  min-height:86px
}


  .s-val{font-size:18px;font-weight:900}
  .green{color:var(--ok)}
  .red{color:var(--bad)}
  .warnbox{grid-column:span 12;border:1px solid rgba(185,28,28,.25);background:rgba(185,28,28,.06)}
  .warnbox .s-val{font-size:13px;font-weight:800;color:var(--warn);line-height:1.35}











  .section-title{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:14px;margin-bottom:10px}
  .section-title h2{margin:0;font-size:14px;color:var(--text);letter-spacing:.2px}
  .hint{color:var(--muted);font-size:12px}

  .table-wrap{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);overflow:visible}
  .table-scroll{width:100%;overflow-x:auto;overflow-y:visible;-webkit-overflow-scrolling:touch}

  table{width:100%;min-width:0;table-layout:fixed;border-collapse:separate;border-spacing:0}
  th,td{padding:8px 10px;border-bottom:1px solid var(--line);font-size:12.5px;text-align:center;vertical-align:middle;overflow:hidden;text-overflow:ellipsis}
  td{white-space:nowrap}
thead th{
  position: sticky;
  top: var(--theadTop, 0px);
  z-index: 120;
  background:#f8fafc;
  font-size:12px;
  color:#334155;
  text-transform:uppercase;
  letter-spacing:.35px;
  white-space:normal;
}


  tbody td:first-child, thead th:first-child{
    position:sticky;left:0;text-align:left;font-weight:800;white-space:nowrap;width:120px;max-width:120px;
    padding-left:8px;padding-right:8px;border-right:1px solid var(--line)
  }
  thead th:first-child{z-index:80;background:#f8fafc}
  tbody td:first-child{z-index:40;background:#fff}

  tbody tr:nth-child(even) td{background:#fbfdff}
  tbody tr:nth-child(even) td:first-child{background:#fbfdff}
  tbody tr:hover td{background:#eef6ff}
  tbody tr:hover td:first-child{background:#eef6ff}
  tr.today td{background:rgba(37,99,235,.06)!important}
  tr.today td:first-child{background:rgba(37,99,235,.06)!important}
  tr.sunday td:first-child{color:#b45309}

  td.num{text-align:right;font-variant-numeric:tabular-nums}
  tbody td:nth-last-child(2), tbody td:last-child{font-weight:900}
  tbody td:nth-last-child(2) .mnum, tbody td:last-child .mnum{font-weight:900}

  .badge{display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:18px;padding:0 6px;border-radius:999px;background:#eef2ff;border:1px solid #e0e7ff;font-size:11px;font-weight:800;color:#334155}

  .money{display:inline-flex;align-items:baseline;gap:4px}
  .money .mnum{color:#0b5ed7;font-weight:900;font-size:1.2em}
  .money .mazn{color:#111;font-weight:700;font-size:.77em}
  .money.zero .mnum{color:#dc2626;font-weight:900}
  .money.zero .mazn{color:#dc2626;font-weight:800}

  td.green .mnum{color:var(--ok)}
  td.red .mnum{color:var(--bad)}

  .cell-link{display:inline-flex;max-width:100%;align-items:center;gap:8px;text-decoration:none;cursor:pointer;user-select:none}
  .cell-link:hover{text-decoration:underline}
  td.num .cell-link{justify-content:flex-end}




/* =========================
   SUMMARY (tək, sabit layout)
========================= */
.summary{
  display:grid;
  grid-template-columns:repeat(12,1fr);
  gap:12px;
}

/* kart */
.s-card{
  grid-column: span 4;              /* default: 3 kart/sıra */
  background:linear-gradient(180deg,#fff,#fbfdff);
  border:1px solid var(--line);
  border-radius:var(--radius);
  padding:12px;
  box-shadow:0 10px 24px rgba(2,6,23,.06);
  min-height:86px;
}

/* ölçü util-ləri */
.s-card.span3{ grid-column: span 3; }   /* 4 kart/sıra */
.s-card.span4{ grid-column: span 4; }   /* 3 kart/sıra */
.s-card.span6{ grid-column: span 6; }   /* 2 kart/sıra */
.s-card.span12{grid-column: span 12; }  /* full */

.s-sep{
  grid-column: span 12;
  margin-top: 4px;
  padding: 6px 2px;
  font-size: 11px;
  font-weight: 900;
  letter-spacing: .25px;
  color: var(--muted);
  text-transform: uppercase;
  opacity: .9;
}

/* sənin s-val/s-title-lar */
.s-val{font-size:18px;font-weight:900}

/* warn box full */
.warnbox{
  grid-column: span 12;
  border:1px solid rgba(185,28,28,.25);
  background:rgba(185,28,28,.06);
}
.warnbox .s-val{font-size:13px;font-weight:800;color:var(--warn);line-height:1.35}

/* mobil: hamısı 1 sütun */
@media (max-width:720px){
  .summary{grid-template-columns:1fr}
  .s-card,
  .s-card.span3,
  .s-card.span4,
  .s-card.span6,
  .s-card.span12{grid-column: span 12;}
}




/* tooltip sağ tərəfdə 3 göstəricini yanbayan göstər */
.tip-num{ display:flex; justify-content:flex-end; align-items:center; }







/* ideal + kəsr yanbayan */
.tip-num .kv2{
  display:flex;
  gap:14px;
  align-items:baseline;
  white-space:nowrap;
}
.tip-num .kv2 .kv{ display:inline-flex; gap:6px; align-items:baseline; }
.tip-num .kv2 .k{ opacity:.75; font-weight:800; font-size:11px; }
.tip-num .kv2 .v{ font-weight:900; }

@media (max-width:520px){
  .tip-num .kv2{ flex-wrap:wrap; white-space:normal; gap:10px; }
}












.tip-num .kv3{
  display:flex;
  gap:12px;
  align-items:baseline;
  white-space:nowrap;   /* 1 sətrdə saxla */
}

.tip-num .kv3 .kv{
  display:inline-flex;
  gap:4px;
  align-items:baseline;
}

.tip-num .kv3 .k{
  opacity:.75;
  font-weight:800;
  font-size:11px;
}

.tip-num .kv3 .v{
  font-weight:900;
}

/* ekran çox dar olanda məcburi sətirə düşə bilər */
@media (max-width: 520px){
  .tip-num .kv3{ flex-wrap:wrap; white-space:normal; gap:8px; }
}











  .tip-row{display:flex;justify-content:space-between;gap:10px;padding:8px 0;border-bottom:1px solid rgba(255,255,255,.10);text-decoration:none;color:#e5e7eb}
  .tip-row:hover{text-decoration:underline}
  .tip-row:last-child{border-bottom:none}
  .tip-name{font-weight:800}
  .tip-sub{opacity:.85}
  .wk-name{color:#fb7185}

  #gTip{
    position:fixed;z-index:999999;width:min(560px,calc(100vw - 16px));
    background:#0b1220;color:#fff;border-radius:14px;box-shadow:0 18px 38px rgba(0,0,0,.30);
    padding:10px 12px;display:none;pointer-events:auto
  }
  #gTip.show{display:block}
  #gTip .head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:8px}
  #gTip .title{font-weight:900;font-size:13px}
  #gTip .close{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.18);color:#fff;border-radius:10px;padding:6px 9px;cursor:pointer}
  #gTip .body{max-height:300px;overflow:auto;padding-right:4px}
  #gTip .total{margin-top:10px;padding-top:10px;border-top:1px solid rgba(255,255,255,.14);font-weight:900}
  #gTip .money .mnum{color:#93c5fd;font-weight:900;font-size:1.2em}
  #gTip .money .mazn{color:#cbd5e1;font-weight:700}
  #gTip .money.zero .mnum,#gTip .money.zero .mazn{color:#f87171}

 
  



@media (max-width: 900px){
  .top-filter{width:100%; justify-content:flex-start}
  .top-filter .field{flex:1; min-width:120px}

  .topbar{flex-direction:column;align-items:stretch}
  .actions{justify-content:flex-start}
  #cacheStatus{min-width:auto}

  table{min-width:1600px}
  .cell-link{flex-direction:column;align-items:flex-end;gap:2px}
  .money .mazn{display:none}
  th,td{padding:7px 8px;font-size:12px}
}

    
    
 


/* Kartların özü */
.s-card{
  width:auto !important;
  margin:0 !important;
  border-radius:12px;
}

/* Başlıq + rəqəm arası məsafəni yığcam et (çox uzanırsa) */
.s-card .s-title{ margin:0 0 8px 0; }
.s-card .s-value{ margin:0; }

/* Mobil daha səliqəli */
@media (max-width: 700px){
  .panel .summary{
    grid-template-columns: 1fr;
  }
}
.s-card.span2{ grid-column: span 2; }
.s-card.span3{ grid-column: span 3; }
.s-card.span4{ grid-column: span 4; }

    
    
    
    
<style>
  /* 1. Bütün sticky elementlərin z-index iyerarxiyasını sıfırlayırıq və yenidən qururuq */
  
  /* Ən üst təbəqə: Topbar (Filter hissəsi) */
  #topbar {
    position: sticky !important;   /* ✅ */
    top: 10px !important;
    z-index: 5000 !important; /* Ən yüksək */
    transition: height 0.2s ease;
  }

  /* Cədvəl başlığı (thead) */
  .report-table thead th {
    position: sticky !important;
    /* JS ilə hesablanacaq dəyişən, əks halda 100px */
    top: var(--dynamic-header-top, 0px) !important;
    z-index: 4000 !important; /* Topbardan aşağı, amma məzmundan yuxarı */
    background-color: #f8fafc !important; /* Arxa fon mütləq rəngli olmalıdır */
    box-shadow: 0 1px 2px rgba(0,0,0,0.1);
    border-bottom: 2px solid #e2e8f0;
  }

  /* Kəsişmə nöqtəsi: Sol üst künc (Tarix sütununun başlığı) */
  /* Bu həm yuxarıdan, həm soldan yapışdığı üçün ən yüksək z-index-ə (başlıqlar içində) malik olmalıdır */
  .report-table thead th:first-child {
    z-index: 4500 !important;
    left: 0 !important;
  }

  /* Sol tərəfdə yapışan birinci sütun (Tarixlər) */
  .report-table tbody td:first-child {
    position: sticky !important;
    left: 0 !important;
    z-index: 3000 !important; /* Normal məzmundan yuxarı, amma başlıqdan aşağı */
    background-color: #fff !important;
    border-right: 1px solid #e2e8f0;
  }
  
  /* Digər hüceyrələr */
  .report-table tbody td {
    z-index: 1;
    position: relative;
  }
</style>

<script>
(function() {
  function fixLayout() {
    const topbar = document.getElementById('topbar');
    if (!topbar) return;

    // 1. Topbar-ın hündürlüyünü və yuxarıdan məsafəsini ölçürük
    const rect = topbar.getBoundingClientRect();
    const style = window.getComputedStyle(topbar);
    const marginTop = parseFloat(style.marginTop) || 0;
    const topVal = parseFloat(style.top) || 10;

    // 2. Hesablama: Topbar hündürlüyü + onun 'top' məsafəsi + 10px boşluq
    // rect.height istifadə edirik ki, padding/border daxil olsun
    const totalOffset = rect.height + topVal + 5; 

    // 3. Dəyişəni bütün sənədə tətbiq edirik
    document.documentElement.style.setProperty('--dynamic-header-top', totalOffset + 'px');
  }

  // Yüklənəndə, scroll edəndə və ekran ölçüsü dəyişəndə hesabla
  window.addEventListener('load', fixLayout);
  window.addEventListener('resize', fixLayout);
  window.addEventListener('scroll', fixLayout, { passive: true });

  // Topbar-ın ölçüsü dəyişərsə (məs: filterlər alt sətrə keçərsə)
  if (window.ResizeObserver) {
    new ResizeObserver(fixLayout).observe(document.getElementById('topbar'));
  }
  
  // İlk işə salma
  fixLayout();
})();
</script>





<script>
document.addEventListener('keydown', function(e){
  if(e.key === 'Escape'){
    // səndə modalı bağlayan funksiya necə adlanırsa onu çağır
    closePlanMaasModal?.();
    // əgər funksiya yoxdursa, məsələn:
    // document.getElementById('planMaasModal').style.display='none';
  }
});
</script>






<script>
(function(){
  const AY = <?= (int)$ay ?>;
  const IL = <?= (int)$il ?>;
  const CSRF = <?= json_encode(function_exists('csrf_token') ? csrf_token() : (string)($_SESSION['csrf'] ?? '')) ?>;

  const box = document.getElementById('warmBox');
  const txt = document.getElementById('warmTxt');

  // batch ayarları
  const LIMIT = 5;

  let done = 0;
  let total = null;
  let offset = 0;
  let anyFail = false;

  async function step(){
    const url = `<?= htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8') ?>?warm_batch=1&ay=${AY}&il=${IL}&offset=${offset}&limit=${LIMIT}`;

    const res = await fetch(url, {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: new URLSearchParams({csrf: CSRF})
    });

    const j = await res.json();
    if (!j || !j.ok) throw new Error((j && j.err) ? j.err : 'warm_batch səhv');

    if (total === null) total = j.total_missing || 0;

    done = Math.min(total, offset + (j.batch_count || 0));
    offset += (j.batch_count || 0);

    if ((j.warmed_fail || 0) > 0) anyFail = true;

    if (box) box.style.display = 'block';
    if (txt) txt.textContent = `${done}/${total}`;

    if (offset < total) {
      return step();
    }
  }

// ✅ səhifə açılan kimi işə salaq
  step()
    .then(() => {
      // YALNIZ əgər həqiqətən nəsə iş görülübsə (total > 0) səhifəni yenilə
      if (total > 0) {
          if (box && txt) {
            txt.textContent = anyFail ? 'Bitdi (bəziləri alınmadı) — yenilə.' : 'Bitdi — yenilənir...';
          }
          setTimeout(() => location.reload(), anyFail ? 1200 : 600);
      } else {
          // İş yoxdursa heç nə etmə, sadəcə qutunu gizlət (və ya heç açma)
          if (box) box.style.display = 'none';
      }
    })
    .catch(err => {
      if (box) box.style.display = 'block';
      if (txt) txt.textContent = 'Xəta: ' + (err && err.message ? err.message : err);
      // refresh etmirik — user görsün
      console.error(err);
    });

})();
</script>


<script>
(function(){
  const IL = <?= (int)$il ?>;
  const AY = <?= (int)$ay ?>;
  const CSRF = "<?= h((string)($_SESSION['csrf'] ?? '')) ?>";

  const statusEl = document.getElementById('cacheStatus');
  const btn = document.getElementById('btnWarmAll') || document.getElementById('btnCacheWarm');

  let running = false;

  function setStatus(t){
    if (statusEl) statusEl.textContent = t;
  }

  async function warmLoop(){
    if (running) return;
    running = true;

    let offset = 0;
    let total = 0;
    let okSum = 0;
    let failSum = 0;
    let tries = 0;

    setStatus('Cache doldurulur...');

    while (true){
      tries++;
      if (tries > 999) { // qoruyucu (heç vaxt bu həddə gəlməməlidir)
        setStatus('Cache: təhlükəsizlik dayandırdı (çox dövr).');
        break;
      }

      const fd = new FormData();
      fd.append('csrf', CSRF);

      const url = `umumi_hesabat.php?warm_batch=1&il=${IL}&ay=${AY}&offset=${offset}&limit=8`;

      let res, json;
      try{
        res = await fetch(url, { method:'POST', body: fd, credentials:'same-origin' });
        json = await res.json();
      }catch(e){
        setStatus('Cache: bağlantı xətası. Yenidən cəhd edilir...');
        await new Promise(r=>setTimeout(r, 700));
        continue;
      }

      if (!json || json.ok !== true){
        setStatus('Cache: xəta — ' + (json && json.err ? json.err : 'unknown'));
        break;
      }

      total += 0; // yalnız göstəriş üçün saxlayırıq
      total = (json.total_missing ?? total);

      okSum   += (json.warmed_ok ?? 0);
      failSum += (json.warmed_fail ?? 0);

      const done = !!json.done;
      const remaining = (json.remaining ?? 0);
      const next = (json.next_offset ?? (offset + (json.processed ?? 0)));

      offset = next;

      const doneCount = Math.min(offset, total);
      setStatus(`Cache: ${doneCount}/${total} | OK:${okSum} | FAIL:${failSum} | qalıb:${remaining}`);

      if (done || remaining <= 0){
        setStatus(`Cache hazır ✅  (${doneCount}/${total})  Səhifə yenilənir...`);
        // cache doldu -> rəqəmlər düz görünsün deyə refresh
        setTimeout(()=>location.reload(), 600);
        break;
      }

      // serveri yormayaq
      await new Promise(r=>setTimeout(r, 250));
    }

    running = false;
  }

  // düymə varsa kliklə də işləsin
  if (btn){
    btn.addEventListener('click', function(e){
      e.preventDefault();
      warmLoop();
    });
  }

  // ✅ AUTO: səhifə açılan kimi, cache çatışırsa doldur
  const AUTO_NEEDED = <?= (int)$auto_cache_needed ?>;
  if (AUTO_NEEDED === 1){
    warmLoop();
  }else{
    setStatus('Cache hazırdır ✅');
  }
})();
</script>



</body>
</html>








    
    
    
</style>















<link rel="stylesheet" href="assets/modern.css?v=5">
</head>

<body class="mo mo-umumi">
<div class="container">

<div class="topbar" id="topbar">
    <div class="title">
      <h1>Ümumi gündəlik hesabat</h1>
      <div class="subtitle">
        <span class="chip">📅 Ay: <b><?= h($monthTitle) ?></b></span>
        <span class="chip">🧰 İş günü (bazar çıxılır): <b><?= (int)$ish_gunu_sayi ?></b></span>
        <span class="chip">👥 İşçi sayı: <b><?= (int)count($workers) ?></b></span>
      </div>
    </div>

   <div class="actions">

  <form method="get" class="top-filter">
    <div class="field">
      <label>İl</label>
      <input type="number" name="il" value="<?= h($il) ?>" min="2020" max="2100">
    </div>

    <div class="field">
      <label>Ay</label>
      <select name="ay">
        <?php for($m=1;$m<=12;$m++): ?>
          <option value="<?= $m ?>" <?= $m===$ay?'selected':'' ?>><?= sprintf('%02d', $m) ?></option>
        <?php endfor; ?>
      </select>
    </div>

    <button type="submit" class="btn primary">Göstər</button>
  </form>

  <a href="index.php" class="btn primary">⬅ Admin panel</a>
  <a href="xercler.php?ay=<?= (int)$il ?>-<?= sprintf('%02d', (int)$ay) ?>" class="btn success">➕ Günlük xərc</a>
  <button type="button" id="btnCache" class="btn dark">🔄 Cache doldur (plan maaş)</button>
  <div id="cacheStatus" class="small-note"></div>

</div>
</div> <!-- /.topbar -->

<div class="panel">
  <div class="summary">

    <div class="s-card span3">
      <h3>Ümumi satış (<?= h($basla) ?> → <?= h($bitir) ?>)</h3>
      <div class="s-val green"><?= fmt_azn($kpi_sum_total_display) ?></div>
      <div class="small-note">Sətir: <?= (int)$kpi_rows_cnt ?></div>
    </div>

    <div class="s-card span3">
      <h3>Avans cəmi</h3>
      <div class="s-val green"><?= fmt_azn($kpi_sum_adv) ?></div>
      <div class="small-note">Yalnız sifariş avansı</div>
    </div>

    <div class="s-card span3">
      <h3>Ödəniş cəmi</h3>
      <div class="s-val green"><?= fmt_azn($kpi_sum_paid_display) ?></div>
      <div class="small-note">Avans + əlavə ödənişlər</div>
    </div>

    <div class="s-card span3">
      <h3>Qalıq borc</h3>
      <div class="s-val red"><?= fmt_azn($kpi_sum_borc_display) ?></div>
      <div class="small-note">Yalnız müsbət qalıqlar</div>
    </div>
        
        
        
        
        
        
        
        
      <div class="s-card">
        <h3>Bu ay avans cəmi (bu günə qədər)</h3>
        <div class="s-val green"><?= fmt_azn($total_avans) ?></div>
      </div>

      <div class="s-card">
        <h3>Bu ay borc ödənişi cəmi (bu günə qədər)</h3>
        <div class="s-val green"><?= fmt_azn($total_borc_odenis) ?></div>
      </div>

      <div class="s-card">
        <h3>Bu ay satış ödənişi (kassa) (bu günə qədər)</h3>
        <div class="s-val green"><?= fmt_azn($total_satis_pay_to_date) ?></div>
      </div>

      <div class="s-card">
        <h3>Bu günə qədər plan maaş</h3>
        <div class="s-val red"><?= fmt_azn($total_plan) ?></div>
      </div>

      <div class="s-card">
        <h3>Bu ay faktiki ödənən maaş</h3>
        <div class="s-val red"><?= fmt_azn($total_maas_faktiki) ?></div>
      </div>

      <div class="s-card">
        <h3>Bu günə qədər digər xərclər</h3>
        <div class="s-val red"><?= fmt_azn($total_xerc_to_date) ?></div>
      </div>

      <div class="s-card">
<h3>Bu günə qədər yekun (avans + borc + satış ödənişi + qalıq ödəniş - plan - xərclər)</h3>
        <div class="s-val <?= $total_net>=0?'green':'red' ?>"><?= fmt_azn($total_net) ?></div>
      </div>

      <div class="s-card">
<h3>Bu ay qalıq ödəniş (keçən aydan) (bu günə qədər)</h3>
<div class="s-val green"><?= fmt_azn($total_delivered_debt_to_date) ?></div>
      </div>
      
      
  
      
      <div class="s-card">
  <h3>Bu ay ideal maaş (gecikməsiz, tam iş günü) (bu günə qədər)</h3>
  <div class="s-val red">
    <?= tip_cell_link(
      'İdeal maaş (bu günə qədər) — gecikməsiz, tam iş günü',
      $ideal_maas_html,
total_ideal_kesr_html((float)$ideal_maas_to_date, (float)$ideal_maas_kesr_to_date),
      fmt_azn((float)$ideal_maas_to_date)
    ) ?>
  </div>
</div>

      
      
      
      
      
      
      
      
      
      

   <?php if (!$plan_cache_exists): ?>
      <div class="s-card warnbox">
        <h3>Diqqət</h3>
        <div class="s-val">
          Plan maaş “0” görünəcək. Cache cədvəli (isci_gun_yekun_cache) yoxdursa, plan hesablaması dolmur.
        </div>
      </div>
    <?php endif; ?>

  </div>
</div>
 <div class="section-title">
    <div style="width:100%">
        <h2>Gündəlik göstəricilər</h2>
        <div class="hint">Sütun rəqəminin üstünə gəl → tooltip • Klik → “pin”</div>
    </div>
    
    <div style="overflow-x:auto; width:100%; margin-top:10px">
        <table class="report-table" style="margin-bottom:0">
             <thead>
              <tr>
                <th>Tarix</th>
                <th>Satış yazılan</th>
                <th>Satış ödənişi</th>
                <th>Yığım tamam</th>
                <th>Avans alınan</th>
                <th>Borc ödənişi</th>
                <th>Çatdırılmayan</th>
                <th>Qalıq ödəniş (keçən aydan)</th>
                <th>Plan maaş</th>
                <th>Faktiki maaş</th>
                <th>Digər xərclər</th>
                <th>Günün yekunu</th>
                <th>Ümumi yekun</th>
              </tr>
            </thead>
        </table>
    </div>
  </div>

  <div class="table-wrap" style="border-top:none; border-top-left-radius:0; border-top-right-radius:0; margin-top:0">
    <div class="table-scroll">
      <table class="report-table">
        <tbody>
        <?php foreach ($daily_rows as $r): ?>
          <?php
            $d = $r['tarix'];

            $swHtml = (string)($sales_written_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $spHtml = (string)($satis_pay_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $yHtml  = (string)($yigim_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $aHtml  = (string)($avans_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $bpHtml = (string)($borc_odenis_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $oHtml  = (string)($catdir_open_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $ddHtml = (string)($delivered_debt_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');

            $planHtml= (string)($maas_plan_html[$d] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $faktHtml= (string)($fakt_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');
            $xercHtml= (string)($xerc_map[$d]['html'] ?? '<div class="tip-line">Məlumat yoxdur.</div>');

            $rowCls = [];
            if (is_today($d)) $rowCls[]='today';
            if (is_sunday($d)) $rowCls[]='sunday';
          ?>
          <tr class="<?= h(implode(' ', $rowCls)) ?>">
            <td><?= h($d) ?></td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Satış yazılan (sifariş + manual + avto)',
                $swHtml,
                total_html((float)($sales_written_map[$d]['sum'] ?? 0)),
                cell_label((int)($sales_written_map[$d]['cnt'] ?? 0), (float)($sales_written_map[$d]['sum'] ?? 0))
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Satış ödənişi (kassa)',
                $spHtml,
                total_html((float)($satis_pay_map[$d]['sum'] ?? 0)),
                cell_label((int)($satis_pay_map[$d]['cnt'] ?? 0), (float)($satis_pay_map[$d]['sum'] ?? 0))
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Yığımı tamamlanan sifarişlər',
                $yHtml,
                total_html((float)($yigim_map[$d]['sum'] ?? 0)),
                cell_label((int)($yigim_map[$d]['cnt'] ?? 0), (float)($yigim_map[$d]['sum'] ?? 0))
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Avans (sifariş günü tam bağlanmayan ödənişlər)',
                $aHtml,
                total_html((float)($avans_map[$d]['sum'] ?? 0)),
                cell_label((int)($avans_map[$d]['cnt'] ?? 0), (float)($avans_map[$d]['sum'] ?? 0))
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Borcdan edilən ödənişlər (sonradan)',
                $bpHtml,
                total_html((float)($borc_odenis_map[$d]['sum'] ?? 0)),
                cell_label((int)($borc_odenis_map[$d]['cnt'] ?? 0), (float)($borc_odenis_map[$d]['sum'] ?? 0))
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Gün sonu çatdırılmayan (plan tarixi üzrə)',
                $oHtml,
                total_html((float)($catdir_open_map[$d]['sum'] ?? 0)),
                cell_label((int)($catdir_open_map[$d]['cnt'] ?? 0), (float)($catdir_open_map[$d]['sum'] ?? 0))
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Qalıq ödəniş (keçən ay satışlarından bu ay gələn ödənişlər)',
                $ddHtml,
                total_html((float)($delivered_debt_map[$d]['sum'] ?? 0)),
                cell_label((int)($delivered_debt_map[$d]['cnt'] ?? 0), (float)($delivered_debt_map[$d]['sum'] ?? 0))
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Plan maaş (isci hesabım “Günün yekunu”)',
                $planHtml,
                total_html((float)($maas_plan_map[$d] ?? 0)),
                cell_label_only((float)$r['plan'])
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Faktiki ödənişlər',
                $faktHtml,
                total_html((float)($fakt_map[$d]['sum'] ?? 0)),
                cell_label_only((float)$r['fakt'])
              ) ?>
            </td>

            <td class="num">
              <?= tip_cell_link(
                $d.' – Digər xərclər',
                $xercHtml,
                total_html((float)($xerc_map[$d]['sum'] ?? 0)),
                cell_label_only((float)$r['xerc'])
              ) ?>
            </td>

            <td class="num <?= $r['net']>=0 ? 'green':'red' ?>">
              <?php if ($d <= $bugun) echo fmt_azn((float)$r['net']); else echo '—'; ?>
            </td>

            <td class="num <?= ((float)($r['cum'] ?? 0))>=0 ? 'green':'red' ?>">
              <?php if (!is_null($r['cum'])) echo fmt_azn((float)$r['cum']); else echo '—'; ?>
            </td>

          </tr>
        <?php endforeach; ?>
        
        
        
        
        <script>
(function(){
  const root = document.documentElement;

  function setTopbarHeight(){
    const tb = document.getElementById('topbar');
    const h = tb ? Math.ceil(tb.getBoundingClientRect().height) : 0;
    root.style.setProperty('--topbar-h', h + 'px');
  }

  window.addEventListener('load', setTopbarHeight);
  window.addEventListener('resize', setTopbarHeight);
  setTimeout(setTopbarHeight, 50);
})();
</script>

        
        
        


        
        </tbody>
      </table>
    </div>
  </div>
      <script>
(function(){
  let raf = null;

  function setStickyTop(){
    if (raf) cancelAnimationFrame(raf);

    raf = requestAnimationFrame(() => {
      const tb = document.querySelector('.topbar');
      let top = 0;

      if (tb){
        const cs = getComputedStyle(tb);

        if (cs.position === 'sticky'){
          const stickyTop = parseFloat(cs.top) || 0; // səndə top:10px
          const r = tb.getBoundingClientRect();

          // topbar hələ “yapışmayıbsa” (normal axındadırsa) thead üçün offset vermə
          const isStuck = r.top <= stickyTop + 1;

          top = isStuck ? Math.round(r.bottom + 8) : 0;
        }
      }

      document.documentElement.style.setProperty('--theadTop', top + 'px');
    });
  }

  window.addEventListener('load', setStickyTop);
  window.addEventListener('resize', setStickyTop);
  window.addEventListener('scroll', setStickyTop, { passive: true });
})();
</script>

</div>

<!-- Global Tooltip -->
<div id="gTip">
  <div class="head">
    <div class="title" id="gTipTitle"></div>
    <button type="button" class="close" id="gTipClose">✕</button>
  </div>
  <div class="body" id="gTipBody"></div>
  <div class="total" id="gTipTotal"></div>
</div>

<script>
(function(){
  const tip = document.getElementById('gTip');
  const tTitle = document.getElementById('gTipTitle');
  const tBody  = document.getElementById('gTipBody');
  const tTotal = document.getElementById('gTipTotal');
  const btnClose = document.getElementById('gTipClose');

  let activeEl = null;
  let pinned = false;
  let hideTimer = null;

  function b64ToUtf8(b64){
    try{
      const bin = atob(b64 || '');
      const bytes = Uint8Array.from(bin, c => c.charCodeAt(0));
      if (window.TextDecoder) return new TextDecoder('utf-8').decode(bytes);

      // fallback (çox köhnə brauzerlər)
      let s = '';
      for (let i=0;i<bytes.length;i++) s += String.fromCharCode(bytes[i]);
      try { return decodeURIComponent(escape(s)); } catch(e){ return s; }
    }catch(e){ return ''; }
  }

  function showFor(el){
    if(!el) return;

    const title = el.getAttribute('data-title') || '';
    const htmlB64 = el.getAttribute('data-htmlb64') || '';
    const totalB64 = el.getAttribute('data-totalb64') || '';

    tTitle.textContent = title;
    tBody.innerHTML = b64ToUtf8(htmlB64) || '<div class="tip-line">Məlumat yoxdur.</div>';
    tTotal.innerHTML = b64ToUtf8(totalB64) || '';

    tip.classList.add('show');
    activeEl = el;

    place(el);
  }

  function hideTip(){
    tip.classList.remove('show');
    pinned = false;
    activeEl = null;
  }

  function clearHideTimer(){
    if (hideTimer){ clearTimeout(hideTimer); hideTimer = null; }
  }

  function scheduleHide(){
    clearHideTimer();
    hideTimer = setTimeout(() => {
      if (!pinned) hideTip();
    }, 450);
  }

// Tooltip-in üstündəykən itirmə
tip.addEventListener('mouseenter', () => {
  if (!pinned) clearHideTimer();
});

tip.addEventListener('mouseleave', () => {
  if (!pinned) scheduleHide();
});



  function place(el){
    if(!el) return;

    // ölçü üçün müvəqqəti görünməz edirik
    tip.style.visibility = 'hidden';
    tip.style.left = '0px';
    tip.style.top  = '0px';

    const r = el.getBoundingClientRect();
    const pad = 10;

    requestAnimationFrame(() => {
      const tw = tip.offsetWidth || 360;
      const th = tip.offsetHeight || 240;

      let x = r.left;
      let y = r.bottom + 8;

      // sağdan daşma
      if (x + tw > window.innerWidth - pad) {
        x = window.innerWidth - tw - pad;
      }
      if (x < pad) x = pad;

      // altdan daşma -> yuxarı qoy
      if (y + th > window.innerHeight - pad) {
        y = r.top - th - 8;
      }
      if (y < pad) y = pad;

      tip.style.left = Math.round(x) + 'px';
      tip.style.top  = Math.round(y) + 'px';
      tip.style.visibility = 'visible';
    });
  }

  // Hover (tooltip)
 document.addEventListener('mouseout', (e) => {
  const el = e.target && e.target.closest ? e.target.closest('.js-tip') : null;
  if (!el) return;
  if (pinned) return;

  // Linkdən çıxıb tooltip-in içinə gedirsənsə, bağlama
  if (tip.contains(e.relatedTarget)) return;

  scheduleHide();
});


  document.addEventListener('mouseout', (e) => {
    const el = e.target && e.target.closest ? e.target.closest('.js-tip') : null;
    if (!el) return;
    if (pinned) return;
    scheduleHide();
  });

  // Click -> pin/unpin
  document.addEventListener('click', (e) => {
    const el = e.target && e.target.closest ? e.target.closest('.js-tip') : null;

    // tooltip-un içində klik edirsə bağlama
    if (tip.contains(e.target)) return;

    if (!el){
      // boş yerə klik -> pinned deyil isə bağla
      if (!pinned) hideTip();
      return;
    }

    e.preventDefault();

    // eyni elementə yenə klik -> unpin + bağla
    if (pinned && activeEl === el){
      hideTip();
      return;
    }

    // pin et
    pinned = true;
    clearHideTimer();
    showFor(el);
  });

  // Close düyməsi
  btnClose.addEventListener('click', (e) => {
    e.preventDefault();
    hideTip();
  });



// ESC basanda tooltip bağlansın
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' || e.key === 'Esc') {
    // Tooltip açıq deyilsə boşuna işləməsin
    const isVisible = (tip && tip.offsetParent !== null); // display:none deyilmi?
    if (!isVisible && !pinned) return;

    e.preventDefault();

    // Səndə ✕ necə bağlayırsa, ESC də elə bağlasın
    if (typeof btnClose !== 'undefined' && btnClose) {
      btnClose.click();
    } else {
      // ehtiyat variant (əgər btnClose yoxdursa)
      pinned = false;
      clearHideTimer();
      tip.style.display = 'none';
    }
  }
});



  // Scroll/resize zamanı pinned tooltip yerini yenilə
  window.addEventListener('scroll', () => {
    if (activeEl) place(activeEl);
  }, true);

  window.addEventListener('resize', () => {
    if (activeEl) place(activeEl);
  });
})();
</script>








<script>
(function(){
  const root = document.documentElement;

  function refreshStickyVars(){
    const tb = document.getElementById('topbar');
    const h = tb ? Math.ceil(tb.getBoundingClientRect().height) : 0;
    const top = tb ? (parseFloat(getComputedStyle(tb).top) || 0) : 0;

    root.style.setProperty('--topbar-h', h + 'px');
    root.style.setProperty('--topbar-top', top + 'px');
  }

  window.addEventListener('load', refreshStickyVars);
  window.addEventListener('resize', refreshStickyVars);
  refreshStickyVars();

  // topbar içi açılıb-yığılanda da avtomatik tutsun
  if (window.ResizeObserver){
    const tb = document.getElementById('topbar');
    if (tb){
      new ResizeObserver(refreshStickyVars).observe(tb);
    }
  }
})();
</script>




<script>
(() => {
  const btn = document.getElementById('btnCache');
  const st  = document.getElementById('cacheStatus');
  if (!btn || !st) return;

  btn.addEventListener('click', async () => {
    btn.disabled = true;
    st.textContent = 'Cache doldurulur...';

    try {
      const url = `umumi_hesabat.php?warm_cache=1&il=<?= (int)$il ?>&ay=<?= (int)$ay ?>`;
      const res = await fetch(url, { credentials: 'same-origin' });
      const j = await res.json();

      if (j.ok) {
        if (j.cooldown) {
          st.textContent = j.message || 'Warm az əvvəl edilib.';
        } else {
          st.textContent = `OK: ${j.warmed_ok} | Fail: ${j.warmed_fail} | Qalan: ${j.remaining}`;
        }
      } else {
        st.textContent = j.error || 'Warm zamanı xəta oldu.';
      }
    } catch (e) {
      st.textContent = 'Xəta: ' + (e?.message || e);
    } finally {
      btn.disabled = false;
    }
  });
})();
</script>




</body>
</html>  