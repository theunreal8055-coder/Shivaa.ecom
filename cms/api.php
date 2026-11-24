<?php
/* ═══════════════════════════════════════════════════════════════
   SHIVAA API — PHP edition (Hostinger / cPanel shared hosting)
   Same REST API as server.js, same data/db.json, zero dependencies.
   Rewrite rule (see .htaccess): /api/*  →  api.php?__route=…
   ═══════════════════════════════════════════════════════════════ */
declare(strict_types=1);
date_default_timezone_set('Asia/Kolkata');
/* v82 — fatal/warning text must never reach a browser; log it server-side.
   Also suppress the PHP version banner PHP otherwise sends automatically. */
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
header_remove('X-Powered-By');

/* v81 — include-only libraries (hallmark/trust/sms/mail) refuse to run when
   requested directly over HTTP, even if .htaccess is missing or ignored. */
define('SHV_RUN', true);

$ROOT = __DIR__;
$DB_FILE = $ROOT . '/data/db.json';
$CAT_DIR = $ROOT . '/uploads/catalogs';
require_once __DIR__ . '/hallmark.php';
require_once __DIR__ . '/trust.php';
require_once __DIR__ . '/sms.php';   // v33 — OTP SMS delivery plug-in (no-op in demo mode)
require_once __DIR__ . '/mail.php';  // v48 — OTP by email when no SMS gateway exists
require_once __DIR__ . '/billing-sync.php'; // v253 — two-way signed showroom billing bridge

/* ───────── helpers ───────── */
function jout(int $code, $payload): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  header('X-Content-Type-Options: nosniff');
  header('X-Frame-Options: DENY');
  header('Referrer-Policy: strict-origin-when-cross-origin');
  header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
  $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if (!is_string($body)) $body = '{}';
  /* v252 — compress larger JSON answers (such as /api/boot and /api/products)
     when the web server has not already turned zlib compression on. Cuts cold
     catalogue transfer by ~80 % without changing a single field. */
  if (strlen($body) >= 1024
      && !headers_sent()
      && ob_get_level() === 0
      && function_exists('gzencode')
      && !filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN)
      && stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
    $gz = @gzencode($body, 6);
    if (is_string($gz) && strlen($gz) < strlen($body)) {
      header('Vary: Accept-Encoding');
      header('Content-Encoding: gzip');
      header('Content-Length: ' . strlen($gz));
      echo $gz;
      exit;
    }
  }
  echo $body;
  exit;
}
function now_iso(): string { return date('c'); }
function uid(string $p = 'id'): string { return $p . '_' . bin2hex(random_bytes(6)); }
/* v82 — customer-facing business numbers: 8 time digits PLUS 4 random hex
   digits. Two orders placed in the same second used to get the SAME id, and
   every route then matched the first one (payments, refunds, status PUTs). */
function biz_id(string $p): string { return $p . substr((string)time(), -8) . strtoupper(bin2hex(random_bytes(2))); }
/* v83 — media URLs on products are rendered in <img src>/<video src>. Even an
   admin-only writer must not be able to store an attribute-breaking value
   (x" onerror=…) that later executes in every visitor's browser. Relative
   site paths and http(s) URLs only; no quotes, angle brackets or control
   characters, max 300 chars. */
function shv_safe_media_url($v): ?string {
  if (!is_scalar($v)) return null;
  $u = trim((string)$v);
  if ($u === '' || strlen($u) > 300) return null;
  if (preg_match('#[<>"\'`\x00-\x20\x7F]#u', $u)) return null;
  if (preg_match('#^(?:/|https?://)#i', $u)) return $u;
  return null;
}
function shv_sanitize_product_media(array &$p): void {
  if (array_key_exists('images', $p)) {
    $imgs = is_array($p['images']) ? array_slice($p['images'], 0, 12) : [];
    $out = [];
    foreach ($imgs as $im) { $u = shv_safe_media_url($im); if ($u !== null) $out[] = $u; }
    $p['images'] = $out;
  }
  if (array_key_exists('video', $p)) {
    $u = shv_safe_media_url($p['video']);
    $p['video'] = $u ?? '';
  }
}
/* v84 — product catalogue writes are admin-only, but a fat-fingered or
   corrupted write used to flow straight into server-side price maths
   (negative weight → negative price, NaN making charges, 100k-sized stock).
   Whitelist the catalogue fields, type them and clamp them. Hallmark data
   has its own staff editor and is intentionally NOT in this list. */
function shv_sanitize_product_fields(array $b, array $existing = []): array {
  $out = $existing;
  $texts = ['name' => 200, 'category' => 60, 'metal' => 20, 'purity' => 20,
            'stoneType' => 40, 'stoneColour' => 40, 'stoneDesc' => 300,
            'sku' => 60, 'desc' => 20000, 'mediaNote' => 300,
            /* v182 — intake provenance: which owner sheet/tag the weight came
               from (standing law: weights/purity/prices are NEVER invented) */
            'weightSource' => 120];
  foreach ($texts as $tk => $lim) {
    if (array_key_exists($tk, $b))
      $out[$tk] = is_scalar($b[$tk]) ? mb_substr(trim((string)$b[$tk]), 0, $lim) : '';
  }
  $num = function ($k, $lo, $hi, $default, $round = 3) use ($b, $out) {
    $v = array_key_exists($k, $b) ? $b[$k] : ($out[$k] ?? $default);
    if (!is_numeric($v) || !is_finite((float)$v)) $v = $default;
    return max($lo, min($hi, $round === 0 ? (int)round((float)$v) : round((float)$v, $round)));
  };
  $out['weightG']     = $num('weightG', 0.001, 1000000, $existing['weightG'] ?? 1);
  $out['lessWeightG'] = $num('lessWeightG', 0, (float)$out['weightG'], $existing['lessWeightG'] ?? 0);
  $out['wastagePct']  = $num('wastagePct', 0, 100, $existing['wastagePct'] ?? 0, 2);
  $out['stock']       = $num('stock', 0, 10000000, $existing['stock'] ?? 0, 0);
  $out['stoneValue']  = $num('stoneValue', 0, 1000000000, $existing['stoneValue'] ?? 0, 0);
  $mcScheme = in_array($b['mcScheme'] ?? ($existing['mcScheme'] ?? 'fixed'), ['fixed', 'percent', 'perGram'], true)
            ? ($b['mcScheme'] ?? $existing['mcScheme'] ?? 'fixed') : 'fixed';
  $out['mcScheme'] = $mcScheme;
  $mcHi = $mcScheme === 'percent' ? 100 : ($mcScheme === 'perGram' ? 1000000 : 1000000000);
  $out['mcValue'] = $num('mcValue', 0, $mcHi, $existing['mcValue'] ?? 0, 2);
  if (array_key_exists('active', $b)) {
    $av = $b['active'];
    $out['active'] = is_bool($av) ? $av : in_array(strtolower(trim((string)$av)), ['1', 'true', 'on', 'yes'], true);
  }
  /* v182 — review-queue state machine: pending_review → live (owner approves)
     / skipped (owner rejects). Anything else keeps the prior value. */
  if (array_key_exists('status', $b)) {
    $st = is_scalar($b['status']) ? trim((string)$b['status']) : '';
    if (in_array($st, ['pending_review', 'live', 'skipped'], true)) $out['status'] = $st;
  }
  if (array_key_exists('batchId', $b)) {
    $out['batchId'] = is_scalar($b['batchId'])
      ? mb_substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$b['batchId']), 0, 64) : '';
  }
  // media arrays arrive already through shv_sanitize_product_media()
  if (array_key_exists('images', $b)) $out['images'] = is_array($b['images']) ? array_slice(array_values($b['images']), 0, 12) : [];
  if (array_key_exists('video', $b)) $out['video'] = is_scalar($b['video']) ? (string)$b['video'] : '';
  foreach (['sizes' => [20, 30], 'tags' => [30, 30]] as $ak => [$maxN, $maxLen]) {
    if (array_key_exists($ak, $b)) {
      $arr = is_array($b[$ak]) ? array_slice($b[$ak], 0, $maxN) : [];
      $clean = [];
      foreach ($arr as $av) if (is_scalar($av)) $clean[] = mb_substr(trim((string)$av), 0, $maxLen);
      $out[$ak] = $ak === 'tags' ? array_map('strtolower', array_values(array_unique($clean))) : $clean;
    }
  }
  return $out;
}
function body_json(): array {
  // JSON writes must not accept browser-simple form types (text/plain,
  // application/x-www-form-urlencoded, multipart). Otherwise a cross-site
  // no-cors POST can carry parseable JSON without a CORS preflight.
  $rawType = (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
  $mime = strtolower(trim(explode(';', $rawType, 2)[0]));
  if ($mime !== 'application/json' && !preg_match('~^application/[a-z0-9!#$&^_.+-]+\\+json$~i', $mime)) {
    jout(415, ['error' => 'Content-Type must be application/json']);
  }
  // v81 — cap request bodies (memory-exhaustion / DoS guard)
  static $checked = false;
  if (!$checked) {
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > 3 * 1024 * 1024) jout(413, ['error' => 'Request too large']);
    $checked = true;
  }
  $raw = file_get_contents('php://input', false, null, 0, 3 * 1024 * 1024 + 1);
  if (strlen((string)$raw) > 3 * 1024 * 1024) jout(413, ['error' => 'Request too large']);
  $d = json_decode($raw ?: '{}', true);
  return is_array($d) ? $d : [];
}
function shv_request_origin_matches_host(): bool {
  $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
  if ($origin === '') return true;  // non-browser/server-to-server clients
  if (strcasecmp($origin, 'null') === 0) return false;
  $o = parse_url($origin);
  $hostHeader = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
  $h = $hostHeader !== '' ? parse_url('//' . $hostHeader) : false;
  if (!is_array($o) || !is_array($h) || empty($o['scheme']) || empty($o['host']) || empty($h['host'])) return false;
  if (isset($o['user']) || isset($o['pass']) || isset($o['query']) || isset($o['fragment'])
      || (isset($o['path']) && $o['path'] !== '' && $o['path'] !== '/')) return false;
  $originScheme = strtolower((string)$o['scheme']);
  if (!in_array($originScheme, ['http', 'https'], true)) return false;
  $https = strtolower(trim((string)($_SERVER['HTTPS'] ?? '')));
  $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''), 2)[0]));
  $requestScheme = ($https !== '' && $https !== 'off' && $https !== '0') || $forwardedProto === 'https' ? 'https' : 'http';
  $originPort = (int)($o['port'] ?? ($originScheme === 'https' ? 443 : 80));
  $requestPort = (int)($h['port'] ?? ($requestScheme === 'https' ? 443 : 80));
  return $originScheme === $requestScheme && strcasecmp((string)$o['host'], (string)$h['host']) === 0
      && $originPort === $requestPort;
}
function shv_guard_write_origin(string $route, string $method): void {
  if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)
      || $route === 'pay/cashfree/webhook'
      || str_starts_with($route, 'billing/')) return;
  if (!shv_request_origin_matches_host()) jout(403, ['error' => 'Cross-origin state-changing request rejected']);
}
/* v81 — real client IP. X-Forwarded-For is a client-controlled header, so it
   is trusted ONLY when the TCP peer is a local/known proxy (e.g. a VPS with
   nginx in front). On shared hosting REMOTE_ADDR is the true client address;
   honouring XFF there let attackers forge their IP to bypass every per-IP
   lockout and rate limit. */
function client_ip(): string {
  $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '?');
  if ($remote !== '?' && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
    return $remote;
  }
  $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
  if ($xff !== '') {
    $first = trim(explode(',', $xff)[0]);
    if (filter_var($first, FILTER_VALIDATE_IP)) return $first;
  }
  $ri = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
  if (filter_var($ri, FILTER_VALIDATE_IP)) return $ri;
  return $remote;
}
/* v81 — generic sliding-window limiter stored in the DB. $scope names the
   door, $id the bucket (IP, phone, email), $cap hits per $windowSec. */
function rate_hit(array &$db, string $scope, string $id, int $cap, int $windowSec = 3600, int $blockSec = 900): ?array {
  $key = $scope . '|' . $id;
  $now = time();
  $rec = $db['rateLimit'][$key] ?? ['hits' => [], 'until' => 0];
  if (($rec['until'] ?? 0) > $now) return ['blocked' => true, 'retry' => $rec['until'] - $now];
  $hits = array_values(array_filter($rec['hits'] ?? [], fn($t) => (int)$t > $now - $windowSec));
  if (count($hits) >= $cap) {
    $hits[] = $now;
    $db['rateLimit'][$key] = ['hits' => $hits, 'until' => $now + $blockSec];
    return ['blocked' => true, 'retry' => $blockSec];
  }
  $hits[] = $now;
  $db['rateLimit'][$key] = ['hits' => $hits, 'until' => 0];
  if (count($db['rateLimit'] ?? []) > 4000) {
    $db['rateLimit'] = array_slice($db['rateLimit'] ?? [], -3000, null, true);
  }
  return null;
}
function rate_block(array &$db, string $scope, string $id, int $cap, int $windowSec = 3600, int $blockSec = 900, string $msg = 'Too many attempts — please wait a few minutes.'): void {
  $hit = rate_hit($db, $scope, $id, $cap, $windowSec, $blockSec);
  // Persist the sliding window even when the route itself never saves
  // (e.g. read-only validation); later route saves simply overwrite with
  // the same counters, which were mutated in $db by reference.
  if ($hit === null) { db_save($GLOBALS['DB_FILE'], $db); return; }
  db_save($GLOBALS['DB_FILE'], $db); jout(429, ['error' => $msg, 'retryAfter' => $hit['retry']]);
}
/* v82 — serialize full request critical sections. A write request takes an
   EXCLUSIVE lock before reading the database and keeps it until the response
   saves, so two concurrent requests can never do read-modify-write on stale
   copies (lost orders, duplicate invoice numbers, double-spent loyalty points
   or bypassed per-day attempt/rate counters). Routes that wait on slow
   external HTTP calls (SMS/email gateways, Cashfree, GST/Angel APIs) are
   intentionally excluded so one slow upstream cannot stall the whole API. */
function shv_wants_write_lock(string $route, string $method): bool {
  if ($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS') return false;
  static $slow = [
    'auth/send-otp' => 1, 'kyc/send-otp' => 1, 'auth/reset/start' => 1,
    'partners/apply' => 1, 'pay/order' => 1, 'rates/refresh' => 1,
    'pay/cashfree/status' => 1, 'pay/cashfree/webhook' => 1,
        'admin/refund' => 1, 'admin/pay-test' => 1,
    'sms/test' => 1, 'mail/test' => 1, 'admin/feed-test' => 1,
    'admin/billing/test' => 1, 'admin/billing/retry' => 1,
    'kyc/gst-lookup' => 1, 'admin/gst-reverify' => 1, 'bullion/tick' => 1, // v87/v88: GST calls wait on apitxt.com
  ];
  if (isset($slow[$route])) return false;
  return true;
}
function shv_acquire_lock(string $DB_FILE, string $route, string $method): void {
  if (!shv_wants_write_lock($route, $method)) return;
  $h = @fopen($DB_FILE . '.lock', 'c');
  if (!$h || !flock($h, LOCK_EX)) jout(503, ['error' => 'Database lock unavailable — please retry.']);
  $GLOBALS['__shv_lock'] = $h;
}
function get_db_pdo(): ?PDO {
  static $pdo = null;
  if ($pdo !== null) return $pdo;
  $configFile = __DIR__ . '/config.php';
  if (!file_exists($configFile)) return null;
  try {
    $config = require $configFile;
    $ms = $config['mysql'] ?? [];
    if (empty($ms['dbname']) || $ms['dbname'] === 'YOUR_HOSTINGER_DB_NAME') return null;
    $dsn = "mysql:host={$ms['host']};port=" . ($ms['port'] ?? 3306) . ";dbname={$ms['dbname']};charset=" . ($ms['charset'] ?? 'utf8mb4');
    $pdo = new PDO($dsn, $ms['username'], $ms['password'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
  } catch (Throwable $e) {
    return null;
  }
}
/* ───────── v180 · dual-mode storage (Hostinger MySQL + JSON safety net) ─────────
   Design laws — do not weaken:
   1. data/db.json stays the write-time source of truth for every request
      (flock, atomic rename, 409 snapshot — all unchanged below).
   2. Reads overlay $db['products'] from SQL ONLY when the mirror is provably
      healthy: db_driver === 'mysql', PDO connects, no mirror-behind flag, and
      every JSON product id exists in SQL with equal counts (the installer
      reconciles). Any doubt → JSON products + an honest reason in /api/version.
   3. Writes: after the JSON save succeeds, product rows are diffed per-id
      (hash vs the load snapshot) and mirrored — upserts + deletes — so EVERY
      mutation site (admin CRUD, stock decrements, hallmark edits) is covered
      without touching a single route. GET/HEAD never mirror (read routes do
      not mutate products; rate polls stay free). A mirror failure never fails
      the request: it writes data/.sql-mirror-behind and reads fall back to
      JSON until /upgrade-sql.php reconciles — while the flag exists the
      mirror also refuses to write, so healing is installer-owned and audited. */
function shv_config_arr(): array {
  /* No static cache: config.php is a tiny `return [...]` file (opcode-cached
     by PHP anyway), and a per-process memo would pin stale settings for the
     lifetime of a long-running worker after the owner edits the file. */
  $f = __DIR__ . '/config.php';
  if (!file_exists($f)) return [];
  try { $x = require $f; return is_array($x) ? $x : []; } catch (Throwable $e) { return []; }
}
function shv_db_driver(): string {
  $d = shv_config_arr()['db_driver'] ?? 'json';
  return $d === 'mysql' ? 'mysql' : 'json';
}
function shv_mirror_behind_file(): string { return __DIR__ . '/data/.sql-mirror-behind'; }
function shv_product_row_hash(array $p): string {
  $j = json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  return hash('sha256', $j === false ? '' : $j);
}
function shv_sql_upsert_sql(): string {
  /* v182 — products.status / products.batch_id ride along (review-queue gate);
     /upgrade-sql.php adds the columns idempotently in the same install step. */
  return 'INSERT INTO `products` (`id`,`sku`,`name`,`category`,`metal`,`purity`,`weightG`,`lessWeightG`,`mcScheme`,`mcValue`,`stoneValue`,`stoneDesc`,`images_json`,`desc`,`rating`,`reviews`,`stock`,`active`,`status`,`batch_id`,`data_json`)'
    . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    . ' ON DUPLICATE KEY UPDATE `sku`=VALUES(`sku`),`name`=VALUES(`name`),`category`=VALUES(`category`),'
    . '`metal`=VALUES(`metal`),`purity`=VALUES(`purity`),`weightG`=VALUES(`weightG`),`lessWeightG`=VALUES(`lessWeightG`),'
    . '`mcScheme`=VALUES(`mcScheme`),`mcValue`=VALUES(`mcValue`),`stoneValue`=VALUES(`stoneValue`),`stoneDesc`=VALUES(`stoneDesc`),'
    . '`images_json`=VALUES(`images_json`),`desc`=VALUES(`desc`),`rating`=VALUES(`rating`),`reviews`=VALUES(`reviews`),'
    . '`stock`=VALUES(`stock`),`active`=VALUES(`active`),`status`=VALUES(`status`),`batch_id`=VALUES(`batch_id`),`data_json`=VALUES(`data_json`)';
}
function shv_sql_product_values(array $p): array {
  $enc = fn($v) => ($j = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false ? '[]' : $j;
  $data = json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($data === false) $data = '{}';
  return [
    (string)($p['id'] ?? ''),
    mb_substr((string)($p['sku'] ?? ''), 0, 60),
    mb_substr((string)($p['name'] ?? ''), 0, 200),
    mb_substr((string)($p['category'] ?? ''), 0, 60),
    mb_substr((string)($p['metal'] ?? 'Gold'), 0, 20),
    mb_substr((string)($p['purity'] ?? '22K'), 0, 20),
    (float)($p['weightG'] ?? 0),
    (float)($p['lessWeightG'] ?? 0),
    mb_substr((string)($p['mcScheme'] ?? 'perGram'), 0, 20),
    (float)($p['mcValue'] ?? 0),
    (float)($p['stoneValue'] ?? 0),
    mb_substr((string)($p['stoneDesc'] ?? ''), 0, 300),
    $enc(array_values(is_array($p['images'] ?? null) ? $p['images'] : [])),
    mb_substr((string)($p['desc'] ?? ''), 0, 20000),
    (float)($p['rating'] ?? 5.0),
    (int)($p['reviews'] ?? 0),
    (int)($p['stock'] ?? 0),
    !empty($p['active']) ? 1 : 0,
    mb_substr((string)($p['status'] ?? 'live'), 0, 32),
    ($p['batchId'] ?? '') !== '' ? mb_substr((string)$p['batchId'], 0, 64) : null,
    $data,
  ];
}
/* Pure verdict: may SQL content replace the JSON products array? '' = yes. */
function shv_sql_overlay_verdict(array $jsonProducts, array $sqlById): string {
  $nJson = count($jsonProducts); $nSql = count($sqlById);
  if ($nSql === 0 && $nJson > 0) return 'sql-empty';
  if ($nSql !== $nJson) return 'count-mismatch';
  foreach ($jsonProducts as $jp) if (!isset($sqlById[(string)($jp['id'] ?? '')])) return 'id-mismatch';
  return '';
}
function shv_sql_products_overlay(array $jsonProducts): array {
  $state = ['driver' => shv_db_driver(), 'mode' => 'json', 'reason' => 'driver-json',
            'sqlCount' => null, 'jsonCount' => count($jsonProducts)];
  $fallback = function (string $reason) use ($jsonProducts, $state) {
    $state['reason'] = $reason;
    return ['products' => $jsonProducts, 'state' => $state];
  };
  if (shv_db_driver() !== 'mysql') return $fallback('driver-json');
  if (file_exists(shv_mirror_behind_file())) return $fallback('mirror-behind');
  $pdo = get_db_pdo();
  if (!$pdo) return $fallback('no-connection');
  try { $rows = $pdo->query('SELECT * FROM `products`')->fetchAll(); }
  catch (Throwable $e) { return $fallback('sql-error'); }
  $byId = [];
  foreach ($rows as $r) {
    $decoded = json_decode((string)($r['data_json'] ?? ''), true);
    if (is_array($decoded) && isset($decoded['id'])) { $byId[(string)$decoded['id']] = $decoded; continue; }
    /* pre-v180 row (setup-mysql.php copy, no data_json) — hydrate from columns
       so nothing disappears; /upgrade-sql.php rewrites it with the full row. */
    $byId[(string)($r['id'] ?? '')] = [
      'id' => (string)($r['id'] ?? ''), 'sku' => (string)($r['sku'] ?? ''),
      'name' => (string)($r['name'] ?? ''), 'category' => (string)($r['category'] ?? ''),
      'metal' => (string)($r['metal'] ?? 'Gold'), 'purity' => (string)($r['purity'] ?? '22K'),
      'weightG' => (float)($r['weightG'] ?? 0), 'lessWeightG' => (float)($r['lessWeightG'] ?? 0),
      'mcScheme' => (string)($r['mcScheme'] ?? 'perGram'), 'mcValue' => (float)($r['mcValue'] ?? 0),
      'stoneValue' => (float)($r['stoneValue'] ?? 0), 'stoneDesc' => (string)($r['stoneDesc'] ?? ''),
      'images' => json_decode((string)($r['images_json'] ?? '[]'), true) ?: [],
      'desc' => (string)($r['desc'] ?? ''), 'rating' => (float)($r['rating'] ?? 5.0),
      'reviews' => (int)($r['reviews'] ?? 0), 'stock' => (int)($r['stock'] ?? 0),
      'active' => (bool)(int)($r['active'] ?? 0),
    ];
  }
  $state['sqlCount'] = count($byId);
  $verdict = shv_sql_overlay_verdict($jsonProducts, $byId);
  if ($verdict !== '') return $fallback($verdict);
  /* SQL content wins per id; the JSON array defines membership and order, so
     the shop renders the catalogue in exactly the order it renders today. */
  $out = [];
  foreach ($jsonProducts as $jp) $out[] = $byId[(string)($jp['id'] ?? '')];
  $state['mode'] = 'mysql'; $state['reason'] = '';
  return ['products' => $out, 'state' => $state];
}
function shv_sql_products_mirror(array $products): void {
  if (shv_db_driver() !== 'mysql') return;
  $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  if ($m === 'GET' || $m === 'HEAD' || $m === 'OPTIONS') return;   // reads never mutate
  if (file_exists(shv_mirror_behind_file())) return;               // installer owns healing
  $pdo = get_db_pdo();
  if (!$pdo) return;                                               // reads already fell back
  $cur = [];
  foreach ($products as $p) {
    $id = (string)($p['id'] ?? '');
    if ($id !== '') $cur[$id] = shv_product_row_hash($p);
  }
  $prev = $GLOBALS['__shv_prod_hashes'] ?? null;
  try {
    $stmt = $pdo->prepare(shv_sql_upsert_sql());
    $del  = $pdo->prepare('DELETE FROM `products` WHERE `id` = ?');
    $byId = [];
    foreach ($products as $p) { $id = (string)($p['id'] ?? ''); if ($id !== '') $byId[$id] = $p; }
    if (is_array($prev)) {
      $up = [];
      foreach ($cur as $id => $h) if (!isset($prev[$id]) || $prev[$id] !== $h) $up[] = $id;
      $rm = array_diff_key($prev, $cur);
    } else {
      $up = array_keys($cur); $rm = [];   // no load snapshot — defensive full upsert
    }
    if ($up || $rm) {
      if (!$pdo->inTransaction()) $pdo->beginTransaction();
      foreach ($up as $id) $stmt->execute(shv_sql_product_values($byId[$id]));
      foreach ($rm as $id => $_) $del->execute([$id]);
      $pdo->commit();
    }
    $GLOBALS['__shv_prod_hashes'] = $cur;
    @unlink(shv_mirror_behind_file());
  } catch (Throwable $e) {
    try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
    /* The JSON save already succeeded — never fail the request. Flag the
       mirror; reads fall back to JSON until /upgrade-sql.php reconciles. */
    @file_put_contents(shv_mirror_behind_file(),
      json_encode(['at' => date('c'), 'error' => mb_substr((string)$e->getMessage(), 0, 300)]));
  }
}
function shv_version_db(): array {
  $st = $GLOBALS['__shv_sql_state'] ?? ['driver' => shv_db_driver(), 'mode' => 'json', 'reason' => 'not-loaded',
                                         'sqlCount' => null, 'jsonCount' => null];
  $st['mirrorBehind'] = file_exists(shv_mirror_behind_file());
  return [
    'driver'       => $st['driver'] ?? shv_db_driver(),
    'mode'         => $st['mode'] ?? 'json',
    'reason'       => $st['reason'] ?? '',
    'sqlCount'     => $st['sqlCount'] ?? null,
    'jsonCount'    => $st['jsonCount'] ?? null,
    'mirrorBehind' => (bool)($st['mirrorBehind'] ?? false),
  ];
}
/* v182 — settlements rows in db.json carry partnerId + weekEnding but NO
   explicit id (the owner's weekly partner rows never had one). The 25 Sep
   live reconcile taught this the hard way: id-less rows were SKIPPED by the
   upsert loop (settlements count: json=10 sql=0). One resolver — explicit id
   wins, else the composite partnerId_weekEnding, else a stable position
   fallback — shared by the installer, the overlay matcher and the mirror so
   every side derives the SAME key. Rows keep their original shape: no id is
   ever injected into the stored JSON. */
function shv_settlement_id(array $s, int $idx): string {
  $id = trim((string)($s['id'] ?? ''));
  if ($id !== '') return $id;
  $pid = trim((string)($s['partnerId'] ?? ''));
  $wk  = trim((string)($s['weekEnding'] ?? ''));
  if ($pid !== '' && $wk !== '') return $pid . '_' . $wk;
  return 'set_' . $idx;
}
/* v181 — Phase 3 SQL overlay for settings, orders, users, reviews, coupons, settlements */
function shv_sql_phase3_overlay(array &$db): void {
  if (($GLOBALS['__shv_sql_state']['mode'] ?? '') !== 'mysql') return;
  $pdo = get_db_pdo();
  if (!$pdo) return;
  try {
    // 1. Settings overlay
    $sRows = $pdo->query('SELECT `key_name`, `val_json` FROM `settings`')->fetchAll();
    if (!empty($sRows)) {
      $sqlSettings = [];
      foreach ($sRows as $sr) {
        $k = (string)($sr['key_name'] ?? '');
        if ($k === '_all_settings') {
          $dec = json_decode((string)($sr['val_json'] ?? ''), true);
          if (is_array($dec)) $sqlSettings = array_merge($dec, $sqlSettings);
        } else {
          $val = json_decode((string)($sr['val_json'] ?? ''), true);
          $sqlSettings[$k] = $val;
        }
      }
      if (!empty($sqlSettings) && is_array($db['settings'] ?? null)) {
        $db['settings'] = array_merge($db['settings'], $sqlSettings);
      }
    }
    $GLOBALS['__shv_settings_hash'] = hash('sha256', json_encode($db['settings'] ?? []));

    // 2. Orders overlay
    $oRows = $pdo->query('SELECT * FROM `orders`')->fetchAll();
    $sqlOrders = [];
    foreach ($oRows as $or) {
      $dec = json_decode((string)($or['data_json'] ?? ''), true);
      if (is_array($dec) && ($dec['id'] ?? '') !== '') {
        $sqlOrders[(string)$dec['id']] = $dec;
      }
    }
    $jsonOrders = is_array($db['orders'] ?? null) ? $db['orders'] : [];
    if (count($sqlOrders) === count($jsonOrders) && count($jsonOrders) > 0) {
      $outOrders = [];
      $allMatched = true;
      foreach ($jsonOrders as $jo) {
        $jid = (string)($jo['id'] ?? '');
        if (isset($sqlOrders[$jid])) $outOrders[] = $sqlOrders[$jid];
        else { $allMatched = false; break; }
      }
      if ($allMatched) $db['orders'] = $outOrders;
    }
    $oh = [];
    foreach (($db['orders'] ?? []) as $__o) {
      $__oid = (string)($__o['id'] ?? '');
      if ($__oid !== '') $oh[$__oid] = hash('sha256', json_encode($__o));
    }
    $GLOBALS['__shv_order_hashes'] = $oh;

    // 3. Users overlay
    $uRows = $pdo->query('SELECT * FROM `users`')->fetchAll();
    $sqlUsers = [];
    foreach ($uRows as $ur) {
      $dec = json_decode((string)($ur['data_json'] ?? ''), true);
      if (is_array($dec) && ($dec['id'] ?? '') !== '') {
        $sqlUsers[(string)$dec['id']] = $dec;
      }
    }
    $jsonUsers = is_array($db['users'] ?? null) ? $db['users'] : [];
    if (count($sqlUsers) === count($jsonUsers) && count($jsonUsers) > 0) {
      $outUsers = [];
      $allMatched = true;
      foreach ($jsonUsers as $ju) {
        $juid = (string)($ju['id'] ?? '');
        if (isset($sqlUsers[$juid])) $outUsers[] = $sqlUsers[$juid];
        else { $allMatched = false; break; }
      }
      if ($allMatched) $db['users'] = $outUsers;
    }
    $uh = [];
    foreach (($db['users'] ?? []) as $__u) {
      $__uid = (string)($__u['id'] ?? '');
      if ($__uid !== '') $uh[$__uid] = hash('sha256', json_encode($__u));
    }
    $GLOBALS['__shv_user_hashes'] = $uh;

    // 4. Reviews overlay
    $rRows = $pdo->query('SELECT * FROM `reviews`')->fetchAll();
    $sqlReviews = [];
    foreach ($rRows as $rr) {
      $dec = json_decode((string)($rr['data_json'] ?? ''), true);
      if (is_array($dec) && ($dec['id'] ?? '') !== '') {
        $sqlReviews[(string)$dec['id']] = $dec;
      }
    }
    $jsonReviews = is_array($db['reviews'] ?? null) ? $db['reviews'] : [];
    if (count($sqlReviews) === count($jsonReviews) && count($jsonReviews) > 0) {
      $outReviews = [];
      $allMatched = true;
      foreach ($jsonReviews as $jr) {
        $jrid = (string)($jr['id'] ?? '');
        if (isset($sqlReviews[$jrid])) $outReviews[] = $sqlReviews[$jrid];
        else { $allMatched = false; break; }
      }
      if ($allMatched) $db['reviews'] = $outReviews;
    }

    // 5. Coupons overlay
    $cRows = $pdo->query('SELECT * FROM `coupons`')->fetchAll();
    $sqlCoupons = [];
    foreach ($cRows as $cr) {
      $dec = json_decode((string)($cr['data_json'] ?? ''), true);
      if (is_array($dec) && ($dec['id'] ?? ($dec['code'] ?? '')) !== '') {
        $cid = (string)($dec['id'] ?? $dec['code']);
        $sqlCoupons[$cid] = $dec;
      }
    }
    $jsonCoupons = is_array($db['coupons'] ?? null) ? $db['coupons'] : [];
    if (count($sqlCoupons) === count($jsonCoupons) && count($jsonCoupons) > 0) {
      $outCoupons = [];
      $allMatched = true;
      foreach ($jsonCoupons as $jc) {
        $jcid = (string)($jc['id'] ?? ($jc['code'] ?? ''));
        if (isset($sqlCoupons[$jcid])) $outCoupons[] = $sqlCoupons[$jcid];
        else { $allMatched = false; break; }
      }
      if ($allMatched) $db['coupons'] = $outCoupons;
    }

    // 6. Settlements overlay (v182 — composite ids: partnerId_weekEnding)
    $stRows = $pdo->query('SELECT * FROM `settlements`')->fetchAll();
    $sqlSettlements = [];
    foreach ($stRows as $si => $str) {
      $dec = json_decode((string)($str['data_json'] ?? ''), true);
      if (!is_array($dec)) continue;
      /* key = the row PK the mirror wrote (shv_settlement_id), with a
         resolver fallback so a pre-v182 row without PK still matches */
      $sid = (string)($str['id'] ?? '');
      if ($sid === '') $sid = shv_settlement_id($dec, (int)$si);
      $sqlSettlements[$sid] = $dec;
    }
    $jsonSettlements = is_array($db['settlements'] ?? null) ? $db['settlements'] : [];
    if (count($sqlSettlements) === count($jsonSettlements) && count($jsonSettlements) > 0) {
      $outSettlements = [];
      $allMatched = true;
      foreach ($jsonSettlements as $jsi => $js) {
        $jsid = shv_settlement_id(is_array($js) ? $js : [], (int)$jsi);
        if (isset($sqlSettlements[$jsid])) $outSettlements[] = $sqlSettlements[$jsid];
        else { $allMatched = false; break; }
      }
      if ($allMatched) $db['settlements'] = $outSettlements;
    }
  } catch (Throwable $e) {
    @error_log('Shivaa Phase3 overlay fallback: ' . $e->getMessage());
  }
}

/* v181 — Phase 3 SQL mirror for settings, orders, users, reviews, coupons, settlements */
function shv_sql_phase3_mirror(array $db): void {
  if (shv_db_driver() !== 'mysql') return;
  $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  if ($m === 'GET' || $m === 'HEAD' || $m === 'OPTIONS') return;
  if (file_exists(shv_mirror_behind_file())) return;
  $pdo = get_db_pdo();
  if (!$pdo) return;

  try {
    $inTx = $pdo->inTransaction();
    if (!$inTx) $pdo->beginTransaction();

    // 1. Settings mirror
    if (isset($db['settings']) && is_array($db['settings'])) {
      $curSetHash = hash('sha256', json_encode($db['settings']));
      $prevSetHash = $GLOBALS['__shv_settings_hash'] ?? null;
      if ($prevSetHash === null || $curSetHash !== $prevSetHash) {
        $stmtS = $pdo->prepare('INSERT INTO `settings` (`key_name`, `val_json`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `val_json`=VALUES(`val_json`)');
        foreach ($db['settings'] as $k => $v) {
          if (!is_string($k) || $k === '') continue;
          $stmtS->execute([$k, json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        }
        $stmtS->execute(['_all_settings', json_encode($db['settings'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        $GLOBALS['__shv_settings_hash'] = $curSetHash;
      }
    }

    // 2. Orders mirror
    if (isset($db['orders']) && is_array($db['orders'])) {
      $curO = [];
      foreach ($db['orders'] as $o) {
        $oid = (string)($o['id'] ?? '');
        if ($oid !== '') $curO[$oid] = hash('sha256', json_encode($o));
      }
      $prevO = $GLOBALS['__shv_order_hashes'] ?? null;
      $stmtO = $pdo->prepare('INSERT INTO `orders`
        (`id`, `user_id`, `user_name`, `phone`, `total`, `amount_paid`, `payment_method`, `payment_status`, `status`, `invoice_no`, `items_json`, `address_json`, `data_json`, `created_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
        `user_id`=VALUES(`user_id`), `user_name`=VALUES(`user_name`), `phone`=VALUES(`phone`),
        `total`=VALUES(`total`), `amount_paid`=VALUES(`amount_paid`), `payment_method`=VALUES(`payment_method`),
        `payment_status`=VALUES(`payment_status`), `status`=VALUES(`status`), `invoice_no`=VALUES(`invoice_no`),
        `items_json`=VALUES(`items_json`), `address_json`=VALUES(`address_json`), `data_json`=VALUES(`data_json`)');
      $delO = $pdo->prepare('DELETE FROM `orders` WHERE `id` = ?');

      $byIdO = [];
      foreach ($db['orders'] as $o) { $oid = (string)($o['id'] ?? ''); if ($oid !== '') $byIdO[$oid] = $o; }

      if (is_array($prevO)) {
        $upO = [];
        foreach ($curO as $oid => $h) if (!isset($prevO[$oid]) || $prevO[$oid] !== $h) $upO[] = $oid;
        $rmO = array_diff_key($prevO, $curO);
      } else {
        $upO = array_keys($curO); $rmO = [];
      }

      foreach ($upO as $oid) {
        $o = $byIdO[$oid];
        $data = json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $items = json_encode($o['items'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
        $addr = json_encode($o['address'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $created = !empty($o['createdAt']) ? date('Y-m-d H:i:s', strtotime($o['createdAt'])) : date('Y-m-d H:i:s');
        $stmtO->execute([
          $oid,
          (string)($o['userId'] ?? 'guest'),
          (string)($o['userName'] ?? ($o['customerName'] ?? '')),
          (string)($o['phone'] ?? ''),
          (float)($o['total'] ?? 0),
          (float)($o['amountPaid'] ?? 0),
          (string)($o['gateway'] ?? ($o['paymentMethod'] ?? 'Online')),
          (string)($o['paymentStatus'] ?? 'Awaiting payment'),
          (string)($o['status'] ?? 'Placed'),
          !empty($o['invoiceNo']) ? (string)$o['invoiceNo'] : null,
          $items,
          $addr,
          $data,
          $created,
        ]);
      }
      foreach ($rmO as $oid => $_) $delO->execute([$oid]);
      $GLOBALS['__shv_order_hashes'] = $curO;
    }

    // 3. Users mirror
    if (isset($db['users']) && is_array($db['users'])) {
      $curU = [];
      foreach ($db['users'] as $u) {
        $uid = (string)($u['id'] ?? '');
        if ($uid !== '') $curU[$uid] = hash('sha256', json_encode($u));
      }
      $prevU = $GLOBALS['__shv_user_hashes'] ?? null;
      $stmtU = $pdo->prepare('INSERT INTO `users` (`id`, `role`, `name`, `phone`, `email`, `data_json`, `created_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE `role`=VALUES(`role`), `name`=VALUES(`name`), `phone`=VALUES(`phone`), `email`=VALUES(`email`), `data_json`=VALUES(`data_json`)');
      $delU = $pdo->prepare('DELETE FROM `users` WHERE `id` = ?');

      $byIdU = [];
      foreach ($db['users'] as $u) { $uid = (string)($u['id'] ?? ''); if ($uid !== '') $byIdU[$uid] = $u; }

      if (is_array($prevU)) {
        $upU = [];
        foreach ($curU as $uid => $h) if (!isset($prevU[$uid]) || $prevU[$uid] !== $h) $upU[] = $uid;
        $rmU = array_diff_key($prevU, $curU);
      } else {
        $upU = array_keys($curU); $rmU = [];
      }

      foreach ($upU as $uid) {
        $u = $byIdU[$uid];
        $data = json_encode($u, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $created = !empty($u['createdAt']) ? date('Y-m-d H:i:s', strtotime($u['createdAt'])) : date('Y-m-d H:i:s');
        $stmtU->execute([
          $uid,
          (string)($u['role'] ?? 'customer'),
          (string)($u['name'] ?? ''),
          (string)($u['phone'] ?? ''),
          (string)($u['email'] ?? ''),
          $data,
          $created,
        ]);
      }
      foreach ($rmU as $uid => $_) $delU->execute([$uid]);
      $GLOBALS['__shv_user_hashes'] = $curU;
    }

    // 4. Reviews mirror
    if (isset($db['reviews']) && is_array($db['reviews'])) {
      $curR = [];
      foreach ($db['reviews'] as $r) {
        $rid = (string)($r['id'] ?? '');
        if ($rid !== '') $curR[$rid] = hash('sha256', json_encode($r));
      }
      $prevR = $GLOBALS['__shv_review_hashes'] ?? null;
      $stmtR = $pdo->prepare('INSERT INTO `reviews` (`id`, `product_id`, `rating`, `data_json`, `created_at`)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE `product_id`=VALUES(`product_id`), `rating`=VALUES(`rating`), `data_json`=VALUES(`data_json`)');
      $delR = $pdo->prepare('DELETE FROM `reviews` WHERE `id` = ?');

      $byIdR = [];
      foreach ($db['reviews'] as $r) { $rid = (string)($r['id'] ?? ''); if ($rid !== '') $byIdR[$rid] = $r; }

      if (is_array($prevR)) {
        $upR = [];
        foreach ($curR as $rid => $h) if (!isset($prevR[$rid]) || $prevR[$rid] !== $h) $upR[] = $rid;
        $rmR = array_diff_key($prevR, $curR);
      } else {
        $upR = array_keys($curR); $rmR = [];
      }

      foreach ($upR as $rid) {
        $r = $byIdR[$rid];
        $data = json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $created = !empty($r['createdAt']) ? date('Y-m-d H:i:s', strtotime($r['createdAt'])) : date('Y-m-d H:i:s');
        $stmtR->execute([
          $rid,
          (string)($r['productId'] ?? ($r['product_id'] ?? '')),
          (int)($r['rating'] ?? 5),
          $data,
          $created,
        ]);
      }
      foreach ($rmR as $rid => $_) $delR->execute([$rid]);
      $GLOBALS['__shv_review_hashes'] = $curR;
    }

    // 5. Coupons mirror
    if (isset($db['coupons']) && is_array($db['coupons'])) {
      $stmtC = $pdo->prepare('INSERT INTO `coupons` (`id`, `data_json`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `data_json`=VALUES(`data_json`)');
      foreach ($db['coupons'] as $c) {
        $cid = (string)($c['id'] ?? ($c['code'] ?? ''));
        if ($cid === '') continue;
        $data = json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $stmtC->execute([$cid, $data]);
      }
    }

    // 6. Settlements mirror (v182 — composite id: partnerId_weekEnding)
    if (isset($db['settlements']) && is_array($db['settlements'])) {
      $stmtSt = $pdo->prepare('INSERT INTO `settlements` (`id`, `data_json`, `created_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `data_json`=VALUES(`data_json`)');
      foreach ($db['settlements'] as $siS => $s) {
        if (!is_array($s)) continue;
        $sid = shv_settlement_id($s, (int)$siS);
        $data = json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $created = !empty($s['createdAt']) ? date('Y-m-d H:i:s', strtotime($s['createdAt'])) : date('Y-m-d H:i:s');
        $stmtSt->execute([$sid, $data, $created]);
      }
    }

    if (!$inTx && $pdo->inTransaction()) $pdo->commit();
  } catch (Throwable $e) {
    try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
    @file_put_contents(shv_mirror_behind_file(),
      json_encode(['at' => date('c'), 'error' => mb_substr((string)$e->getMessage(), 0, 300)]));
  }
}

/* ═══ v182 · auto-catalogue staging (Phase 4) — shared helpers ═══════════
   Staged designs are ORDINARY products rows (active=0, status='pending_review')
   so they already ride the v180 product overlay/mirror untouched. The batch
   ledger (catalogBatches → catalog_batches) follows the Phase-3 laws: JSON is
   the write-time source of truth, SQL mirrors on save, reads overlay only when
   counts & ids agree. Nothing reaches the storefront until the owner approves. */
function shv_catalog_counts(array $products, string $batchId): array {
  $c = ['total' => 0, 'pending' => 0, 'live' => 0, 'skipped' => 0];
  foreach ($products as $p) {
    if (!is_array($p) || (string)($p['batchId'] ?? '') !== $batchId) continue;
    $c['total']++;
    $st = (string)($p['status'] ?? 'live');
    if ($st === 'pending_review') $c['pending']++;
    elseif ($st === 'skipped') $c['skipped']++;
    else $c['live']++;
  }
  return $c;
}
function shv_catalog_batch_view(array $b, array $products): array {
  $counts = shv_catalog_counts($products, (string)($b['id'] ?? ''));
  return array_merge($b, ['counts' => $counts,
    'status' => $counts['pending'] > 0 ? 'review' : ($counts['total'] > 0 ? 'published' : (string)($b['status'] ?? 'intake'))]);
}
function shv_catalog_refresh_batches(array &$db): void {
  foreach ($db['catalogBatches'] as $bi => $b) {
    if (!is_array($b) || ($b['id'] ?? '') === '') continue;
    $db['catalogBatches'][$bi] = shv_catalog_batch_view($b, $db['products'] ?? []);
  }
}
/* v182 — save a validated upload. Web SAPIs use move_uploaded_file (the only
   safe path for real requests — php-wasm reports SAPI "wasm", Hostinger runs
   fpm-fcgi/cgi-fcgi where the fallback is dead); the non-web fallback exists
   so the smoke fixture can exercise the same route code. On any real web SAPI
   a non-uploaded tmp_name can never reach here (PHP fills $_FILES). */
function shv_store_upload(string $tmp, string $dest): bool {
  if (@move_uploaded_file($tmp, $dest)) return true;
  return in_array(PHP_SAPI, ['cli', 'wasm'], true) && is_file($tmp) && @rename($tmp, $dest);
}
/* v187 — business-card KYC documents are never stored in the web root.
   Production defaults to a private sibling of the document root; an absolute
   environment override exists for hosts with a dedicated private-data mount
   and for the isolated PHP-WASM fixture. Refuse symlinks, relative paths, and
   any resolved location inside this app's document root. */
function shv_kyc_private_dir(): ?string {
  $docRoot = realpath(__DIR__);
  if ($docRoot === false) return null;
  $configured = getenv('SHIVAA_PRIVATE_KYC_DIR');
  $dir = is_string($configured) && trim($configured) !== ''
    ? trim($configured)
    : dirname($docRoot) . DIRECTORY_SEPARATOR . '.shivaa-private-kyc';
  if ($dir === '' || $dir[0] !== DIRECTORY_SEPARATOR) return null;
  if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
  if (is_link($dir)) return null;
  $real = realpath($dir);
  if ($real === false || $real === $docRoot || str_starts_with($real, $docRoot . DIRECTORY_SEPARATOR)) return null;
  if (!is_dir($real) || !is_writable($real)) return null;
  @chmod($real, 0700);
  $mode = @fileperms($real);
  if ($mode === false || (($mode & 0077) !== 0)) return null;
  return $real;
}
function shv_kyc_detect_ext(string $head): ?string {
  if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return 'jpg';
  if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) return 'png';
  if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') return 'webp';
  if (strncmp($head, 'GIF87a', 6) === 0 || strncmp($head, 'GIF89a', 6) === 0) return 'gif';
  if (strncmp($head, '%PDF-', 5) === 0) return 'pdf';
  return null;
}
function shv_kyc_store_upload(string $tmp, string $ext): ?string {
  if (!in_array($ext, ['jpg', 'png', 'webp', 'gif', 'pdf'], true) || !is_file($tmp)) return null;
  $dir = shv_kyc_private_dir();
  if ($dir === null) return null;
  $size = @filesize($tmp);
  if ($size === false || $size < 1 || $size > 8388608) return null;
  $head = (string)@file_get_contents($tmp, false, null, 0, 12);
  if (shv_kyc_detect_ext($head) !== $ext) return null;
  $name = 'card_' . bin2hex(random_bytes(16)) . '.' . $ext;
  $dest = $dir . DIRECTORY_SEPARATOR . $name;
  if (!shv_store_upload($tmp, $dest) || !is_file($dest) || is_link($dest)) return null;
  @chmod($dest, 0600);
  $mode = @fileperms($dest);
  $storedHead = (string)@file_get_contents($dest, false, null, 0, 12);
  if ($mode === false || (($mode & 0077) !== 0) || shv_kyc_detect_ext($storedHead) !== $ext) {
    @unlink($dest);
    return null;
  }
  return 'private-kyc:' . $name;
}
function shv_kyc_legacy_path(string $ref): ?string {
  if (!preg_match('#\\A/uploads/kyc/(card_[a-f0-9]{10}\\.(?:jpe?g|png|webp|gif|pdf))\\z#i', $ref)) return null;
  $base = __DIR__ . '/uploads/kyc';
  if (is_link($base) || !is_dir($base)) return null;
  $candidate = __DIR__ . $ref;
  if (is_link($candidate) || !is_file($candidate)) return null;
  $realBase = realpath($base); $realFile = realpath($candidate);
  if ($realBase === false || $realFile === false || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) return null;
  return $realFile;
}
function shv_kyc_resolve_ref(string $ref): ?array {
  $isPrivate = preg_match('#\\Aprivate-kyc:(card_[a-f0-9]{32}\\.(?:jpg|png|webp|gif|pdf))\\z#', $ref) === 1;
  if ($isPrivate) {
    $dir = shv_kyc_private_dir();
    if ($dir === null) return null;
    $name = substr($ref, strlen('private-kyc:'));
    $candidate = $dir . DIRECTORY_SEPARATOR . $name;
    if (is_link($candidate) || !is_file($candidate)) return null;
    $real = realpath($candidate);
    if ($real === false || !str_starts_with($real, $dir . DIRECTORY_SEPARATOR)) return null;
    $pathExt = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
    $head = (string)@file_get_contents($real, false, null, 0, 12);
    $ext = shv_kyc_detect_ext($head);
    if ($ext === null || $ext !== $pathExt) return null;
  } else {
    $real = shv_kyc_legacy_path($ref);
    if ($real === null) return null;
    $head = (string)@file_get_contents($real, false, null, 0, 12);
    $ext = shv_kyc_detect_ext($head);
    if ($ext === null) return null;
  }
  $size = @filesize($real);
  if ($size === false || $size < 1 || $size > 8388608) return null;
  return ['path' => $real, 'ext' => $ext, 'size' => $size];
}
function shv_kyc_migrate_copy(string $source, string $ext): ?string {
  if (!in_array($ext, ['jpg', 'png', 'webp', 'gif', 'pdf'], true) || !is_file($source) || is_link($source)) return null;
  $size = @filesize($source);
  if ($size === false || $size < 1 || $size > 8388608) return null;
  $dir = shv_kyc_private_dir();
  if ($dir === null) return null;
  $head = (string)@file_get_contents($source, false, null, 0, 12);
  if (shv_kyc_detect_ext($head) !== $ext) return null;
  $name = 'card_' . bin2hex(random_bytes(16)) . '.' . $ext;
  $dest = $dir . DIRECTORY_SEPARATOR . $name;
  $tmp = $dest . '.tmp';
  if (!@copy($source, $tmp)) { @unlink($tmp); return null; }
  $srcHash = @hash_file('sha256', $source); $tmpHash = @hash_file('sha256', $tmp);
  if ($srcHash === false || $tmpHash === false || !hash_equals($srcHash, $tmpHash) || @filesize($tmp) !== $size) {
    @unlink($tmp); return null;
  }
  @chmod($tmp, 0600);
  $mode = @fileperms($tmp);
  if ($mode === false || (($mode & 0077) !== 0) || !@rename($tmp, $dest)) { @unlink($tmp); return null; }
  return 'private-kyc:' . $name;
}
/* v182 — batch-ledger dual-mode overlay (catalogBatches ↔ catalog_batches) */
function shv_sql_catalog_overlay(array &$db): void {
  if (($GLOBALS['__shv_sql_state']['mode'] ?? '') !== 'mysql') return;
  $pdo = get_db_pdo();
  if (!$pdo) return;
  try {
    $rows = $pdo->query('SELECT * FROM `catalog_batches`')->fetchAll();
    $sqlB = [];
    foreach ($rows as $r) {
      $dec = json_decode((string)($r['data_json'] ?? ''), true);
      if (is_array($dec) && ($dec['id'] ?? '') !== '') $sqlB[(string)$dec['id']] = $dec;
    }
    $jsonB = is_array($db['catalogBatches'] ?? null) ? $db['catalogBatches'] : [];
    if (count($sqlB) === count($jsonB) && count($jsonB) > 0) {
      $outB = [];
      $allMatched = true;
      foreach ($jsonB as $jb) {
        $jid = (string)(is_array($jb) ? ($jb['id'] ?? '') : '');
        if ($jid !== '' && isset($sqlB[$jid])) $outB[] = $sqlB[$jid];
        else { $allMatched = false; break; }
      }
      if ($allMatched) $db['catalogBatches'] = $outB;
    }
    $bh = [];
    foreach (($db['catalogBatches'] ?? []) as $__b) {
      $__bid = (string)(is_array($__b) ? ($__b['id'] ?? '') : '');
      if ($__bid !== '') $bh[$__bid] = hash('sha256', json_encode($__b));
    }
    $GLOBALS['__shv_catalogb_hashes'] = $bh;
  } catch (Throwable $e) {
    @error_log('Shivaa catalog overlay fallback: ' . $e->getMessage());
  }
}
function shv_sql_catalog_mirror(array $db): void {
  if (shv_db_driver() !== 'mysql') return;
  $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  if ($m === 'GET' || $m === 'HEAD' || $m === 'OPTIONS') return;   // reads never mutate
  if (file_exists(shv_mirror_behind_file())) return;               // installer owns healing
  $pdo = get_db_pdo();
  if (!$pdo) return;
  try {
    $inTx = $pdo->inTransaction();
    if (!$inTx) $pdo->beginTransaction();
    if (isset($db['catalogBatches']) && is_array($db['catalogBatches'])) {
      $cur = [];
      $byId = [];
      foreach ($db['catalogBatches'] as $b) {
        if (!is_array($b)) continue;
        $bid = (string)($b['id'] ?? '');
        if ($bid === '') continue;
        $cur[$bid] = hash('sha256', json_encode($b));
        $byId[$bid] = $b;
      }
      $prev = $GLOBALS['__shv_catalogb_hashes'] ?? null;
      $stmt = $pdo->prepare('INSERT INTO `catalog_batches` (`id`, `label`, `status`, `counts_json`, `data_json`, `created_at`)'
        . ' VALUES (?, ?, ?, ?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE `label`=VALUES(`label`), `status`=VALUES(`status`),'
        . '`counts_json`=VALUES(`counts_json`), `data_json`=VALUES(`data_json`)');
      $del = $pdo->prepare('DELETE FROM `catalog_batches` WHERE `id` = ?');
      if (is_array($prev)) {
        $up = [];
        foreach ($cur as $bid => $h) if (!isset($prev[$bid]) || $prev[$bid] !== $h) $up[] = $bid;
        $rm = array_diff_key($prev, $cur);
      } else {
        $up = array_keys($cur); $rm = [];   // no load snapshot — defensive full upsert
      }
      foreach ($up as $bid) {
        $b = $byId[$bid];
        $data = json_encode($b, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $counts = json_encode($b['counts'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $created = !empty($b['createdAt']) ? date('Y-m-d H:i:s', strtotime($b['createdAt'])) : date('Y-m-d H:i:s');
        $stmt->execute([
          $bid,
          mb_substr((string)($b['label'] ?? ''), 0, 255),
          mb_substr((string)($b['status'] ?? 'intake'), 0, 32),
          $counts,
          $data,
          $created,
        ]);
      }
      foreach ($rm as $bid => $_) $del->execute([$bid]);
      $GLOBALS['__shv_catalogb_hashes'] = $cur;
    }
    if (!$inTx && $pdo->inTransaction()) $pdo->commit();
  } catch (Throwable $e) {
    try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
    @file_put_contents(shv_mirror_behind_file(),
      json_encode(['at' => date('c'), 'error' => mb_substr((string)$e->getMessage(), 0, 300)]));
  }
}
function db_load(string $DB_FILE): array {
  for ($i = 0; $i < 5; $i++) {
    if (!empty($GLOBALS['__shv_lock'])) {
      // This request already holds the EX lock — a second handle would
      // self-deadlock; the file is stable under our own lock.
      $raw = file_get_contents($DB_FILE);
    } else {
      $lock = fopen($DB_FILE . '.lock', 'c');
      if ($lock) { flock($lock, LOCK_SH); $raw = file_get_contents($DB_FILE); flock($lock, LOCK_UN); fclose($lock); }
      else $raw = file_get_contents($DB_FILE);
    }
    $db = json_decode((string)$raw, true);
    if (is_array($db)) {
      $GLOBALS['__shv_snapshots'][$DB_FILE] = hash('sha256', (string)$raw);
      /* v180 — when db_driver=mysql and the mirror is provably healthy, product
         content comes from Hostinger MySQL (JSON still defines order/membership
         as the reconciliation baseline). Any doubt → JSON, honest reason stored
         for /api/version. */
      /* function_exists: the executed legacy gates pull EXACTLY the
         db_load/db_save bodies out of this file. With the helper layer
         absent they must keep exercising the original JSON path (that is
         what they assert); in the shipped api.php every helper lives in
         this same file, so the guard never changes production behaviour. */
      if (function_exists('shv_sql_products_overlay')) {
        $ov = shv_sql_products_overlay(is_array($db['products'] ?? null) ? $db['products'] : []);
        $db['products'] = $ov['products'];
        $GLOBALS['__shv_sql_state'] = $ov['state'];
        $ph = [];
        foreach ($db['products'] as $__p) { $__id = (string)($__p['id'] ?? ''); if ($__id !== '') $ph[$__id] = shv_product_row_hash($__p); }
        $GLOBALS['__shv_prod_hashes'] = $ph;
      }
      if (function_exists('shv_sql_phase3_overlay')) {
        shv_sql_phase3_overlay($db);
      }
      /* v182 — batch-ledger overlay rides the same health gate as Phase 3 */
      if (function_exists('shv_sql_catalog_overlay')) {
        shv_sql_catalog_overlay($db);
      }
      return $db;
    }
    usleep(120000);
  }
  jout(500, ['error' => 'Database file unreadable — check data/db.json exists & permissions (755/644)']);
}
function db_save(string $DB_FILE, array $db): void {
  $held = !empty($GLOBALS['__shv_lock']);
  $lock = $held ? null : fopen($DB_FILE . '.lock', 'c');
  if (!$held && (!$lock || !flock($lock, LOCK_EX))) jout(503, ['error' => 'Database lock unavailable — please retry.']);
  /* v169: slow gateway/GET requests do not own a read-modify-write lock.
     Never overwrite a concurrent order, OTP or payment with their old snapshot.
     Caller must reload/reconcile; do not blindly retry a money-changing POST. */
  $expected = $GLOBALS['__shv_snapshots'][$DB_FILE] ?? null;
  if ($expected !== null && !hash_equals($expected, (string)@hash_file('sha256', $DB_FILE))) {
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    jout(409, ['error' => 'Data changed during this request — refresh and check the latest status before retrying.', 'code' => 'DATA_CONFLICT']);
  }
  // v81 — atomic replace: write a temp file in the same directory, flush,
  // then rename over db.json. A crash/disk-full mid-write can never leave a
  // truncated/zero-byte database (the old file stays intact until rename).
  $json = json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  // v84 — fail closed: a failed encode (false, e.g. invalid UTF-8) or an
  // empty/short temp write must NOT rename over the live database. Log it
  // and leave the previous file untouched rather than blanking every record.
  if ($json === false || $json === '') {
    @error_log('Shivaa db_save: json_encode failed (' . json_last_error_msg() . ') — keeping previous db.json');
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    jout(500, ['error' => 'Could not save data safely — please retry; the previous data was kept.']);
  }
  $tmp = $DB_FILE . '.tmp-' . bin2hex(random_bytes(4));
  $w = fopen($tmp, 'wb');
  if ($w) {
    $written = fwrite($w, $json);
    fflush($w); fclose($w);
    if ($written !== strlen($json)) {
      @unlink($tmp);
      @error_log('Shivaa db_save: short write — keeping previous db.json');
      if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
      jout(500, ['error' => 'Could not save all data (disk full?) — previous data was kept.']);
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $DB_FILE)) {
      @unlink($tmp);
      if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
      jout(500, ['error' => 'Could not finalise the save — please retry.']);
    }
  } else {
    // Never fall back to truncating the live file if staging failed.
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    jout(500, ['error' => 'Could not stage the save — previous data was kept.']);
  }
  $GLOBALS['__shv_snapshots'][$DB_FILE] = hash('sha256', $json);
  /* v180 — JSON is saved; mirror any product delta to MySQL while the write
     lock is still held (mirrors never run on GET; a failure flags
     data/.sql-mirror-behind instead of failing this request). */
  if (function_exists('shv_sql_products_mirror')) shv_sql_products_mirror($db['products'] ?? []);
  /* v181 — Phase 3: mirror orders, settings, users, reviews, coupons, settlements */
  if (function_exists('shv_sql_phase3_mirror')) shv_sql_phase3_mirror($db);
  /* v182 — batch-ledger mirror (catalogBatches → catalog_batches) */
  if (function_exists('shv_sql_catalog_mirror')) shv_sql_catalog_mirror($db);
  if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
}
function clampn($v, $a, $b) { return max($a, min($b, $v)); }
/* v50 hardening: per-IP hourly cap on anonymous write routes (contact /
   newsletter) so the database cannot be flooded by a script. Same shape as
   the mailed-code cap. */
function pub_rate(array &$db, string $DB_FILE, string $key, int $cap): void {
  $ip = client_ip();   // v81: spoof-proof (was attacker-controllable XFF)
  $now = time();
  $hits = array_values(array_filter($db['pubRate'][$key . '|' . $ip] ?? [], fn($t) => (int)$t > $now - 3600));
  if (count($hits) >= $cap) {
    $db['pubRate'][$key . '|' . $ip] = $hits; db_save($DB_FILE, $db);
    jout(429, ['error' => 'Too many submissions from this connection — please try again in an hour.']);
  }
  $hits[] = $now; $db['pubRate'][$key . '|' . $ip] = $hits;
  // v81 — bound the collection itself (one key per IP × action, forever)
  if (count($db['pubRate'] ?? []) > 4000) {
    // Drop the oldest-touched keys, keep the 3000 freshest.
    $age = [];
    foreach ($db['pubRate'] as $k2 => $hs) $age[$k2] = max((array)$hs);
    arsort($age);
    $keep = array_slice(array_keys($age), 0, 3000, true);
    $db['pubRate'] = array_intersect_key($db['pubRate'], array_flip($keep));
  }
}

function cut500(string $s): string { return function_exists('mb_substr') ? mb_substr($s, 0, 500) : substr($s, 0, 500); }
function fetch_url(string $url, int $timeout = 4): ?array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => $timeout,
    CURLOPT_CONNECTTIMEOUT => $timeout,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Shivaa/1.0)',
  ]);
  $raw = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if (!$raw || $code >= 400) return null;
  $d = json_decode($raw, true);
  return is_array($d) ? $d : null;
}
/* v61 — raw (non-JSON) HTTP fetch for RSS/XML feeds */
function fetch_raw(string $url, int $timeout = 6): ?string {
  if (!function_exists('curl_init')) return null;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $timeout,
    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Shivaa/1.0)',
  ]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
  return (!$raw || $code >= 400) ? null : (string)$raw;
}

/* v61 — bullion market news for the jeweller desk: cached RSS headlines,
   filtered to bullion/MCX stories, with curated evergreen fallback. */
function bullion_news(array &$db): array {
  $cache = $db['bullion']['newsCache'] ?? null;
  $fresh = is_array($cache) && (time() - (int)($cache['fetchedAt'] ?? 0)) < 2700;
  if ($fresh && !empty($cache['items'])) return $cache['items'];
  $items = [];
  $feeds = [
    ['u' => 'https://www.moneycontrol.com/rss/commodities.xml', 's' => 'Moneycontrol'],
    ['u' => 'https://www.livemint.com/rss/markets', 's' => 'Mint'],
    ['u' => 'https://economictimes.indiatimes.com/markets/commodities/rssfeeds/1688041442.cms', 's' => 'ET Markets'],
  ];
  $kw = ['gold', 'silver', 'bullion', 'mcx', 'comex', 'precious metal', 'rbi rate', 'duty', 'sovereign'];
  foreach ($feeds as $f) {
    $xml = @simplexml_load_string((string)fetch_raw($f['u'], 6));
    if (!$xml || empty($xml->channel->item)) continue;
    foreach ($xml->channel->item as $it) {
      $title = trim(html_entity_decode(strip_tags((string)$it->title), ENT_QUOTES));
      $link = trim((string)$it->link);
      $desc = trim(html_entity_decode(strip_tags((string)$it->description), ENT_QUOTES));
      $hay = strtolower($title . ' ' . $desc);
      $hit = false; foreach ($kw as $k) if (strpos($hay, $k) !== false) { $hit = true; break; }
      // v83 — only real web links ever leave the RSS parser (no javascript:/relative bait)
      if (!$hit || $title === '' || $link === '' || !preg_match('#^https?://[A-Za-z0-9.\-]+#i', $link)) continue;
      $ago = '';
      if (!empty($it->pubDate)) {
        $ts = strtotime((string)$it->pubDate);
        if ($ts) { $mins = max(0, (int)floor((time() - $ts) / 60)); $ago = $mins < 60 ? $mins . 'm ago' : (int)floor($mins / 60) . 'h ago'; }
      }
      $title = function_exists('mb_substr') ? mb_substr($title, 0, 140) : substr($title, 0, 140);
      $items[] = ['title' => $title, 'source' => $f['s'], 'url' => $link, 'ago' => $ago,
        'cat' => stripos($title, 'silver') !== false ? 'Silver' : 'Gold'];
      if (count($items) >= 10) break;
    }
    if (count($items) >= 8) break;
  }
  if (!$items) {
    if (is_array($cache) && !empty($cache['items'])) return $cache['items'];
    $items = [
      ['title' => 'MCX Gold & Silver futures — today’s session', 'source' => 'MCX India', 'url' => 'https://www.mcxindia.com/market-data/spot-market-price', 'ago' => '', 'cat' => 'Gold'],
      ['title' => 'IBJA daily gold & silver indicative prices', 'source' => 'IBJA', 'url' => 'https://ibja.in/', 'ago' => '', 'cat' => 'Gold'],
      ['title' => 'RBI reference rate USD/INR', 'source' => 'RBI', 'url' => 'https://www.rbi.org.in/scripts/ReferenceRateArchive.aspx', 'ago' => '', 'cat' => 'FX'],
    ];
  }
  $db['bullion']['newsCache'] = ['fetchedAt' => time(), 'items' => array_slice($items, 0, 10)];
  return $db['bullion']['newsCache']['items'];
}

/* v58 — JSON POST with optional HTTP Basic auth (payment gateways) */
function http_post_json(string $url, array $payload, string $userPwd = '', int $timeout = 12): ?array {
  if (!function_exists('curl_init')) return null;
  $ch = curl_init($url);
  $opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => $timeout,
    CURLOPT_CONNECTTIMEOUT => $timeout,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Shivaa/1.0)',
  ];
  if ($userPwd !== '') $opts[CURLOPT_USERPWD] = $userPwd;
  curl_setopt_array($ch, $opts);
  $raw = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  $d = json_decode((string)$raw, true);
  return ($code >= 200 && $code < 300 && is_array($d)) ? $d : null;
}

/* ═══════════ v128 — Cashfree Hosted Web Checkout (PG API 2023-08-01) ═══════════
   The ONLY live card/UPI gateway on the shop. Flow per Cashfree docs:
   1) Server creates an order (POST /pg/orders with x-client-id + x-client-secret)
      and receives an order_id + payment_session_id.
   2) The browser loads the Cashfree JS SDK (sdk.cashfree.com/js/v3/cashfree.js)
      and opens the PCI-compliant hosted checkout with the payment_session_id.
   3) After payment the browser returns to our return_url and Cashfree also
      POSTs an HMAC-signed webhook; credits are issued ONLY after the server
      calls GET /pg/orders/{order_id} and sees order_status PAID for the exact
      amount. The redirect / webhook alone are never trusted.
   Sandbox base: https://sandbox.cashfree.com/pg
   Prod base:    https://api.cashfree.com/pg */

function cashfree_cfg(array $db): array {
  $s = $db['settings'] ?? [];
  $env = (($s['cfEnv'] ?? 'sandbox') === 'production') ? 'production' : 'sandbox';
  /* v139 · Cashfree ONE CLICK CHECKOUT (OCC).
     The owner switched the product on in the Merchant Dashboard and saw no
     change on the site. That is expected: OCC is not a dashboard skin — for a
     custom website Cashfree's own integration note ("Custom website",
     cashfree.com/docs/payments/checkout/integration-one-click-checkout) says you
     must EXTEND the Create Order call with `products.one_click_checkout` and
     `cart_details`, and then read the collected data back with the
     Get Order Extended API. Without those two objects Cashfree serves the plain
     hosted checkout and never logs the customer in, never pre-fills an address
     and never shows the cart summary. Both are now sent, behind these switches:
       cfOcc       — master switch (default OFF: a new gateway behaviour is an
                     owner decision, and it needs his dashboard product active)
       cfOccAddress— allow `checkoutCollectAddress` (WhatsApp-OTP login +
                     address pre-filled from Cashfree's 100M+ saved addresses)
       cfOccAuth   — allow `checkoutAuthenticate` (verified-number login)
     `occApiVersion` is separate because Cashfree's OCC sample pins
     x-api-version 2025-01-01 while the rest of this integration is written
     against 2023-08-01; only the create-order call that carries `products` is
     bumped, so no other call's response shape can move. */
  $occ = !empty($s['cfOcc']);
  return [
    'appId'      => trim((string)($s['cfAppId'] ?? '')),
    'secret'     => trim((string)($s['cfSecretKey'] ?? '')),
    'env'        => $env,
    'host'       => $env === 'production' ? 'https://api.cashfree.com' : 'https://sandbox.cashfree.com',
    'apiVersion' => '2023-08-01',
    'occ'        => $occ,
    /* both features are allowed unless the owner explicitly turns one off */
    'occAddress' => $occ && !array_key_exists('cfOccAddress', $s) ? true : ($occ && !empty($s['cfOccAddress'])),
    'occAuth'    => $occ && !array_key_exists('cfOccAuth', $s) ? true : ($occ && !empty($s['cfOccAuth'])),
    'occApiVersion' => '2025-01-01',
  ];
}
/* Only demo + Cashfree can be selected; any legacy payu/phonepe/razorpay
   value saved by older releases is treated as demo (their code is gone). */
function cashfree_active_provider(array $db): string {
  $p = (string)($db['settings']['payProvider'] ?? 'demo');
  return in_array($p, ['demo', 'cashfree'], true) ? $p : 'demo';
}
function cashfree_ready(array $db): bool {
  $c = cashfree_cfg($db);
  return cashfree_active_provider($db) === 'cashfree' && $c['appId'] !== '' && $c['secret'] !== '';
}
/* v135 (#21) — the simulated gateway used to switch on from shv_dev_mode()
   alone, and shv_dev_mode() returns true whenever data/.otp-dev-mode exists.
   That directory is EXCLUDED from the auto-deploy, so one stray file on the
   server — invisible to this repo and surviving every deploy — would have made
   pay/order hand out demo_ references that pay/verify then self-credited:
   free jewellery, no gateway involved. The demo gateway now needs the dev-host
   check AND an explicit admin setting, and is refused outright in production.
   To use it on a local build set "allowDemoPayments": true in data/db.json. */
function shv_demo_payments_ok(array $db): bool {
  if (!shv_dev_mode()) return false;
  if ((string)($db['settings']['cfEnv'] ?? '') === 'production') return false;
  return !empty($db['settings']['allowDemoPayments']);
}
/* public base URL Cashfree returns the browser to / posts webhooks at. */
function shv_site_base(array $db): string {
  $base = trim((string)($db['settings']['siteBaseUrl'] ?? ''));
  if ($base === '') {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['SERVER_PORT'] ?? '') === '443')
          || (strcasecmp((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''), 'https') === 0);
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $base = ($https ? 'https' : 'http') . '://' . preg_replace('#[^a-z0-9.:_\-/]#i', '', $host);
  }
  $base = preg_replace('#/api/?$#', '', $base);
  return rtrim($base, '/');
}
/* Cashfree ids: alphanumerics, - and _ only (order_id max 50, refund_id max 40). */
function cashfree_sanitize_id(string $v, int $max = 50): string {
  $v = preg_replace('#[^A-Za-z0-9_-]#', '', $v);
  return substr((string)$v, 0, $max);
}

/* v164 · the 6 Gold Biscuit Scheme studs as FULL store-grade records.
   These rows are byte-identical in shape to the 6 products now living in
   master cms/data/db.json (ids p_stud_* / SKUs SHV-*ST-*): earrings category,
   sizes [] (earrings take no size — the PDP guards this too), rating/reviews,
   stock, full tags, all 4 photoshoot images, 15% MC. They serve as the
   fallback whenever the live database has not yet received the catalogue rows
   (code deploys never touch live data/), so the product page, cart, checkout,
   wishlist and Cashfree checkout behave EXACTLY like any other store piece.
   Once the Catalogue Deploy carries the db.json rows live, the products list
   below suppresses these twins by id-or-SKU so the shop never shows doubles. */
function campaign_studs_catalog(): array {
  $mensTags = ['campaign', 'scheme', 'gold-biscuit', 'earrings', 'gold', '22k', 'studs', 'mens', 'tops'];
  $ladiesTags = ['campaign', 'scheme', 'gold-biscuit', 'earrings', 'gold', '22k', 'studs', 'ladies', 'tops'];
  $mk = function (string $id, string $sku, string $name, string $subtitle, float $weightG, string $stoneDesc, string $desc, array $tags, array $images): array {
    return ['id' => $id, 'sku' => $sku, 'name' => $name, 'subtitle' => $subtitle,
      'category' => 'earrings', 'metal' => 'Gold', 'purity' => '22K', 'weightG' => $weightG,
      'mcScheme' => 'percent', 'mcValue' => 15, 'mcPct' => 15, 'stoneValue' => 0,
      'stoneDesc' => $stoneDesc, 'stoneType' => 'White', 'stoneColour' => '',
      'lessWeightG' => 0, 'wastagePct' => 8, 'stock' => 50, 'active' => true,
      'rating' => 4.8, 'reviews' => 0, 'sizes' => [], 'tags' => $tags, 'images' => $images,
      'desc' => $desc, 'isCampaignStud' => true];
  };
  return [
    'p_stud_m1' => $mk('p_stud_m1', 'SHV-MST-01', "Shivaa Veer 22K Gold Men's Square Stud (Pair)", 'Classic Solitaire-Square · Sparkling White Stones', 3.0, 'solitaire-square white accent stones', 'A sharp solitaire-square stud pair in certified solid 22K yellow gold (3.00 g pair), hand-set with sparkling white accent stones. Made for everyday royal distinction. Qualifies for 10g Gold Biscuit Scheme.', $mensTags, ['/images/products/studs/mst01-studio.jpg', '/images/products/studs/mst01-macro.jpg', '/images/products/studs/mst01-worn.jpg', '/images/products/studs/mst01-gift.jpg']),
    'p_stud_m2' => $mk('p_stud_m2', 'SHV-MST-02', "Shivaa Rudra 22K Gold Men's Cushion Stud (Pair)", 'Bold Cushion Frame · Double Stone Halo', 3.0, 'double-frame white stone halo', 'A bold concave-cushion stud pair in certified solid 22K yellow gold (3.00 g pair) with a double frame of sparkling white stones and secure screw-back post. Qualifies for 10g Gold Biscuit Scheme.', $mensTags, ['/images/products/studs/mst02-studio.jpg', '/images/products/studs/mst02-macro.jpg', '/images/products/studs/mst02-worn.jpg', '/images/products/studs/mst02-gift.jpg']),
    'p_stud_m3' => $mk('p_stud_m3', 'SHV-MST-03', "Shivaa Bali 22K Gold Men's Huggy Hoop (Pair)", 'Sleek Huggy Bali · Stone Pavé Line', 3.0, 'pavé-line white stones', 'A sleek huggy-hoop bali pair in certified solid 22K yellow gold (3.00 g pair), pavé-lined with sparkling white stones. Light, secure and unmistakably royal. Qualifies for 10g Gold Biscuit Scheme.', $mensTags, ['/images/products/studs/mst03-studio.jpg', '/images/products/studs/mst03-macro.jpg', '/images/products/studs/mst03-worn.jpg', '/images/products/studs/mst03-gift.jpg']),
    'p_stud_w1' => $mk('p_stud_w1', 'SHV-LST-01', 'Shivaa Heer Paisley-Heart 22K Gold Ladies Tops (Pair)', 'Paisley-Heart Drops · White Stone Pavé', 3.255, 'white stone pavé with pear drop', 'Paisley-heart drop tops in certified solid 22K yellow gold (3.255 g pair), finished with white stone pavé and a pear drop. Tag BT-16101. Qualifies for 10g Gold Biscuit Scheme.', $ladiesTags, ['/images/products/studs/lst01-studio.jpg', '/images/products/studs/lst01-macro.jpg', '/images/products/studs/lst01-worn.jpg', '/images/products/studs/lst01-gift.jpg']),
    'p_stud_w2' => $mk('p_stud_w2', 'SHV-LST-02', 'Shivaa Morni Swirl 22K Gold Ladies Drop Tops (Pair)', 'Spiral Swirl · Green Accent · Pear Drop', 2.928, 'white stone arc, green accent, pear drop', 'Spiral-swirl drop tops in certified solid 22K yellow gold (2.928 g pair) with a green accent stone, white stone arc and pear drop. Tag BT-17675. Qualifies for 10g Gold Biscuit Scheme.', $ladiesTags, ['/images/products/studs/lst02-studio.jpg', '/images/products/studs/lst02-macro.jpg', '/images/products/studs/lst02-worn.jpg', '/images/products/studs/lst02-gift.jpg']),
    'p_stud_w3' => $mk('p_stud_w3', 'SHV-LST-03', 'Shivaa Sitara Star 22K Gold Ladies Round Tops (Pair)', 'Round Star Medallion · Red Accent Halo', 3.086, 'white stone halo with red accent', 'Round star-medallion tops in certified solid 22K yellow gold (3.086 g pair) with a red accent stone in a white stone halo. Tag BT-18159. Qualifies for 10g Gold Biscuit Scheme.', $ladiesTags, ['/images/products/studs/lst03-studio.jpg', '/images/products/studs/lst03-macro.jpg', '/images/products/studs/lst03-worn.jpg', '/images/products/studs/lst03-gift.jpg']),
  ];
}

/* v163 · Gold Biscuit Scheme qualifying items check (global scope for Cashfree return) */
function finale_qualifies(array $items): bool {
  $CAMPAIGN_SKUS = ['SHV-MST-01', 'SHV-MST-02', 'SHV-MST-03', 'SHV-LST-01', 'SHV-LST-02', 'SHV-LST-03', 'p_stud_m1', 'p_stud_m2', 'p_stud_m3', 'p_stud_w1', 'p_stud_w2', 'p_stud_w3'];
  foreach ($items as $it) {
    $id = (string)($it['id'] ?? $it['productId'] ?? '');
    $sku = (string)($it['sku'] ?? '');
    $isCamp = !empty($it['isCampaignStud']) || !empty($it['campaignStud']);
    if (in_array($id, $CAMPAIGN_SKUS, true) || in_array($sku, $CAMPAIGN_SKUS, true) || $isCamp) return true;
  }
  return false;
}

/* v142 · GUEST EXPRESS CHECKOUT — a shopper who buys without an account still
   needs to reach their own order afterwards (the Cashfree return lands on the
   order page, and the page's pin poller reads orders/{id}). The bearer for that
   is a per-order access code: for members the account token, for guest orders a
   hash of data only the order itself knows (ids, createdAt, delivery phone).
   It can be written into the customer's own links but never reversed or guessed,
   and pay/cashfree/status — the only mutation a guest can reach with it — is
   IP-rate-limited and does nothing but read the payment state from Cashfree. */
/* Browser order views do not need the entropy used to derive access pins. */
function shv_public_order(array $o): array {
  unset($o['tail']);
  return $o;
}
function shv_guest_pin(array $o): string {
  /* Only fields fixed at creation may enter the hash. gatewayOrderId is written
     by the first pay attempt, and cfCheckout.phone (the number Cashfree
     verified) can differ from the number a first-time buyer typed — hashing
     either would recompute a pin the customer no longer holds and lock them
     out of their own order the moment payment succeeds. id, createdAt and the
     private `tail` never change. */
  $raw = implode('|', [
    (string)($o['id'] ?? ''),
    (string)($o['createdAt'] ?? ''),
    (string)($o['tail'] ?? ''),   // set at creation; ties even identical orders apart
  ]);
  return substr(hash('sha256', $raw), 0, 16);
}

/* v142 · cap how many Cashfree charge-sessions one shop order can ever mint.
   Without this, a guest holding only an access pin could replay pay/order
   until the freezer (rate_block) stopped them — the freezer is IP scoped, so a
   distributed replay is still possible; this is a crisp per-ORDER ceiling.
   Members keep a higher ceiling (paying in steps, retries); guests are one
   tap, three sessions. */
function shv_cap_cf_create(array &$db, array $o, bool $guest): bool {
  $max = $guest ? 3 : 12;
  $n = 0;
  foreach (($o['cfAttempts'] ?? []) as $a) if (!empty($a['cfOrderId'])) $n++;
  return $n < $max;
}

/* v142 · resolve an order for the current request, member or guest. The only
   routes that call this are the three a guest-buy customer must reach without
   an account: read the order, mint the Cashfree charge, poll its status.
   Legacy orders are unaffected — guest access applies only to rows explicitly
   saved with guest:true, and the pin must match under a constant-time compare. */
function shv_resolve_order(array $db, string $id, string $pin = ''): array {
  $i = null; $o = null;
  foreach ($db['orders'] as $idx => $x) if (($x['id'] ?? '') === $id) { $i = $idx; $o = $x; break; }
  if ($o === null) return ['o' => null, 'denied' => true];
  $u = req_user($db);
  if ($u && ($o['userId'] ?? '') === $u['id']) return ['i' => $i, 'o' => $o, 'u' => $u, 'guest' => false];
  if ($u && ($u['role'] ?? '') === 'admin') return ['i' => $i, 'o' => $o, 'u' => $u, 'guest' => false];
  if (($o['guest'] ?? false) === true && $pin !== '' && hash_equals(shv_guest_pin($o), $pin))
    return ['i' => $i, 'o' => $o, 'u' => null, 'guest' => true];
  return ['o' => null, 'denied' => true];
}
/* authenticated PG API call (x-api-version + x-client-id + x-client-secret). */
function cashfree_call(array $cfg, string $method, string $path, ?array $body = null): array {
  if (!function_exists('curl_init')) return ['code' => 0, 'json' => null, 'raw' => 'curl missing'];
  $ch = curl_init($cfg['host'] . $path);
  $headers = [
    'Accept: application/json',
    'x-api-version: ' . $cfg['apiVersion'],
    'x-client-id: ' . $cfg['appId'],
    'x-client-secret: ' . $cfg['secret'],
  ];
  $opts = [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Shivaa/1.0)',
  ];
  if ($body !== null) {
    $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $headers[] = 'Content-Type: application/json';
  }
  curl_setopt_array($ch, $opts);
  curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
  $raw = (string)curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $err = (string)curl_error($ch);
  curl_close($ch);
  return ['code' => $code, 'json' => json_decode($raw, true), 'raw' => $raw, 'err' => $err];
}
/* v184 · event-level Cashfree settlement reconciliation. The current
   POST /pg/settlement/recon (API v2026-01-01) returns a cursor/data envelope
   whose event rows contain nested event/order/payment/settlement details.
   Compare an allowlisted projection only; never return customer_details or
   the provider's raw response to the browser. */
function cashfree_settlement_recon_payload(string $from, string $to, string $cursor = ''): array {
  return [
    'pagination' => ['limit' => 10, 'cursor' => $cursor !== '' ? $cursor : null],
    'filters' => [
      'start_date_processed_on' => $from . 'T00:00:00+05:30',
      'end_date_processed_on' => $to . 'T23:59:59+05:30',
    ],
  ];
}
function cashfree_reconciliation_date_valid(string $date): bool {
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m)) return false;
  return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}
/* Cashfree v2026 recon responds with {cursor, limit, data:[...]}. Reject a
   malformed/oversized page instead of dropping rows or claiming completeness. */
function cashfree_settlement_recon_response(array $json): ?array {
  $data = $json['data'] ?? null;
  if (!is_array($data) || !array_is_list($data) || count($data) > 10) return null;
  foreach ($data as $entry) if (!is_array($entry)) return null;
  $cursor = trim((string)($json['cursor'] ?? ''));
  if (strlen($cursor) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $cursor)) return null;
  return ['data' => $data, 'cursor' => $cursor];
}
/* Compare successful PAYMENT events to the existing Cashfree payment ledger.
   `payment_amount` (or the PAYMENT event's amount fallback) is gross;
   `event_settlement_amount` is displayed separately and is never compared to
   the shopper's gross amount. Refund/dispute/adjustment events remain manual. */
function cashfree_settlement_recon_compare(array $db, array $data): array {
  $ownersByOrder = []; $localByPayment = []; $localByOrder = [];
  foreach (($db['orders'] ?? []) as $o) {
    if (!is_array($o)) continue;
    $localOrderId = (string)($o['id'] ?? '');
    foreach (($o['cfAttempts'] ?? []) as $attempt) {
      $cfOrderId = trim((string)($attempt['cfOrderId'] ?? ''));
      if ($cfOrderId !== '' && $localOrderId !== '') $ownersByOrder[$cfOrderId][$localOrderId] = true;
    }
    foreach (($o['payments'] ?? []) as $payment) {
      if (!is_array($payment) || strtolower((string)($payment['mode'] ?? '')) !== 'cashfree'
          || strtolower((string)($payment['status'] ?? '')) !== 'approved') continue;
      $cfOrderId = trim((string)($payment['cfOrderId'] ?? $payment['gatewayPaymentId'] ?? $payment['ref'] ?? ''));
      $cfPaymentId = trim((string)($payment['cfPaymentId'] ?? ''));
      $record = ['orderId' => $localOrderId, 'cfOrderId' => $cfOrderId,
        'cfPaymentId' => $cfPaymentId, 'amount' => (int)($payment['amount'] ?? 0)];
      if ($cfPaymentId !== '') $localByPayment[$cfPaymentId][] = $record;
      if ($cfOrderId !== '') { $localByOrder[$cfOrderId][] = $record; if ($localOrderId !== '') $ownersByOrder[$cfOrderId][$localOrderId] = true; }
    }
    foreach (($o['overpayments'] ?? []) as $overpayment) {
      if (!is_array($overpayment)) continue;
      $cfOrderId = trim((string)($overpayment['cfOrderId'] ?? ''));
      $cfPaymentId = trim((string)($overpayment['cfPaymentId'] ?? ''));
      $record = ['orderId' => $localOrderId, 'cfOrderId' => $cfOrderId,
        'cfPaymentId' => $cfPaymentId, 'amount' => (int)($overpayment['amount'] ?? 0)];
      if ($cfPaymentId !== '') $localByPayment[$cfPaymentId][] = $record;
      if ($cfOrderId !== '') { $localByOrder[$cfOrderId][] = $record; if ($localOrderId !== '') $ownersByOrder[$cfOrderId][$localOrderId] = true; }
    }
  }

  $out = []; $summary = ['rows' => 0, 'matched' => 0, 'amountMismatches' => 0, 'missingLocal' => 0, 'needsReview' => 0];
  foreach ($data as $row) {
    if (!is_array($row)) continue;
    $event = is_array($row['event_details'] ?? null) ? $row['event_details'] : [];
    $order = is_array($row['order_details'] ?? null) ? $row['order_details'] : [];
    $payment = is_array($row['payment_details'] ?? null) ? $row['payment_details'] : [];
    $settlement = is_array($row['settlement_details'] ?? null) ? $row['settlement_details'] : [];
    $eventType = strtoupper(trim((string)($event['event_type'] ?? '')));
    $eventStatus = strtoupper(trim((string)($event['event_status'] ?? '')));
    $paymentStatus = strtoupper(trim((string)($payment['status'] ?? '')));
    $cfPaymentId = trim((string)($payment['cf_payment_id'] ?? ''));
    $cfOrderId = trim((string)($order['order_id'] ?? ''));
    $providerAmount = is_numeric($payment['payment_amount'] ?? null)
      ? round((float)$payment['payment_amount'], 2)
      : ($eventType === 'PAYMENT' && is_numeric($event['event_amount'] ?? null) ? round((float)$event['event_amount'], 2) : null);
    $ownerIds = array_keys($ownersByOrder[$cfOrderId] ?? []);
    $localOrderId = count($ownerIds) === 1 ? (string)$ownerIds[0] : '';
    $candidate = null; $matchedByOrder = false;
    $status = 'needs_review';
    $note = $eventType === 'PAYMENT'
      ? 'Payment event is not marked SUCCESS in both provider status fields.'
      : 'Non-payment event; review Cashfree refund, dispute, or adjustment records manually.';

    if ($eventType === 'PAYMENT' && $eventStatus === 'SUCCESS' && $paymentStatus === 'SUCCESS') {
      $exact = $cfPaymentId !== '' ? ($localByPayment[$cfPaymentId] ?? []) : [];
      $candidate = count($exact) === 1 ? $exact[0] : null;
      $status = 'missing_local';
      $note = $localOrderId !== ''
        ? 'Cashfree order is linked locally, but this successful payment is not in its approved Cashfree ledger.'
        : 'No Shivaa order is linked to this Cashfree order or payment.';
      if (count($exact) > 1) {
        $status = 'ambiguous';
        $note = 'This Cashfree payment ID appears more than once in the local ledger.';
      } elseif (!$candidate && $cfOrderId !== '') {
        $orderRecords = $localByOrder[$cfOrderId] ?? [];
        $legacy = array_values(array_filter($orderRecords, static fn($p) => ($p['cfPaymentId'] ?? '') === ''));
        if (count($legacy) === 1) { $candidate = $legacy[0]; $matchedByOrder = true; }
      }
      if ($candidate) {
        $localOrderId = (string)$candidate['orderId'];
        if ($cfOrderId === '') {
          $status = 'needs_review';
          $note = 'Cashfree order ID is missing; the payment ID cannot be verified against a local payment attempt.';
        } elseif (count($ownerIds) > 1) {
          $status = 'ambiguous';
          $note = 'This Cashfree order ID is linked to multiple local orders.';
        } elseif (!$ownerIds) {
          $status = 'needs_review';
          $note = 'Cashfree payment ID matched, but its order ID is not linked to a local payment attempt.';
        } elseif ((($candidate['cfOrderId'] ?? '') !== '' && $candidate['cfOrderId'] !== $cfOrderId)
            || !in_array($localOrderId, $ownerIds, true)) {
          $status = 'order_mismatch';
          $note = 'The payment ID and Cashfree order ID point to different local payment attempts.';
        } elseif ($providerAmount === null) {
          $status = 'needs_review';
          $note = 'Local payment ID matched, but Cashfree did not return a gross payment amount.';
        } elseif (abs($providerAmount - (float)$candidate['amount']) > 0.01) {
          $status = 'amount_mismatch';
          $note = 'Cashfree gross payment amount differs from the approved local payment amount.';
        } elseif ($matchedByOrder) {
          $status = 'legacy_match';
          $note = 'Order ID and amount match; this older local row has no Cashfree payment ID.';
        } else {
          $status = 'matched';
          $note = 'Cashfree payment ID, order ID, and gross amount match the local payment ledger.';
        }
      }
    }

    $out[] = [
      'eventId' => substr(trim((string)($event['event_id'] ?? '')), 0, 60),
      'eventType' => substr($eventType, 0, 40),
      'eventStatus' => substr($eventStatus, 0, 24),
      'cfPaymentId' => substr($cfPaymentId, 0, 60),
      'cfOrderId' => substr($cfOrderId, 0, 100),
      'localOrderId' => substr($localOrderId, 0, 100),
      'eventAmount' => is_numeric($event['event_amount'] ?? null) ? round((float)$event['event_amount'], 2) : null,
      'paymentAmount' => $providerAmount,
      'localAmount' => $candidate ? (int)$candidate['amount'] : null,
      'settlementAmount' => is_numeric($event['event_settlement_amount'] ?? null) ? round((float)$event['event_settlement_amount'], 2) : null,
      'currency' => substr(trim((string)($payment['payment_currency'] ?? $event['event_currency'] ?? '')), 0, 8),
      'settlementId' => substr(trim((string)($settlement['cf_settlement_id'] ?? '')), 0, 60),
      'settlementUtr' => substr(trim((string)($settlement['settlement_utr'] ?? '')), 0, 80),
      'settlementDate' => substr(trim((string)($settlement['settlement_date'] ?? '')), 0, 40),
      'settlementInitiatedOn' => substr(trim((string)($settlement['settlement_initiated_on'] ?? '')), 0, 40),
      'paymentTime' => substr(trim((string)($payment['payment_time'] ?? '')), 0, 40),
      'paymentGroup' => substr(trim((string)($payment['payment_group'] ?? '')), 0, 30),
      'status' => $status,
      'note' => $note,
    ];
    $summary['rows']++;
    if ($status === 'matched') $summary['matched']++;
    elseif ($status === 'amount_mismatch') { $summary['amountMismatches']++; $summary['needsReview']++; }
    elseif ($status === 'missing_local') { $summary['missingLocal']++; $summary['needsReview']++; }
    else $summary['needsReview']++;
  }
  return ['rows' => $out, 'summary' => $summary];
}
/* v139 · the two objects Cashfree's "Custom website" One Click Checkout guide
   says to add to Create Order. Returns [] when OCC is off, so the caller can
   simply merge. `cart_details` is what makes the checkout summary show the
   actual pieces; `products.one_click_checkout.conditions` is what turns on the
   verified login and the pre-filled address. */
function cashfree_occ_block(array $cfg, array $db, array $o, bool $force = false): array {
  if (empty($cfg['occ']) && !$force) return [];
  $features = [];
  if (!empty($cfg['occAddress'])) $features[] = 'checkoutCollectAddress';
  if (!empty($cfg['occAuth'])) $features[] = 'checkoutAuthenticate';
  $block = ['one_click_checkout' => ['enabled' => true]];
  if ($features) $block['one_click_checkout']['conditions'] = [
    ['key' => 'features', 'action' => 'ALLOW', 'values' => $features],
  ];
  $items = [];
  foreach ((array)($o['items'] ?? []) as $it) {
    if (!is_array($it)) continue;
    $nm = trim((string)($it['name'] ?? $it['productName'] ?? 'Shivaa piece'));
    if ($nm === '') $nm = 'Shivaa piece';
    $qty = max(1, (int)($it['qty'] ?? 1));
    $unit = max(0.01, round(((float)($it['price'] ?? $it['unitPrice'] ?? 0)) ?: 1, 2));
    $row = [
      'item_id' => cashfree_sanitize_id((string)($it['productId'] ?? $it['id'] ?? ('item' . count($items))), 40) ?: ('item' . count($items)),
      'item_name' => mb_substr($nm, 0, 120),
      'item_quantity' => $qty,
      'item_original_unit_price' => $unit,
      'item_discounted_unit_price' => $unit,
      'item_currency' => 'INR',
    ];
    $img = '';
    foreach ([(array)($it['image'] ?? null), (array)($it['images'] ?? []), (array)($it['img'] ?? null)] as $cand) {
      foreach ($cand as $c) { if (is_string($c) && $c !== '') { $img = $c; break 2; } }
    }
    if ($img !== '') {
      /* Cashfree displays this; only ever an http(s) URL of our own site */
      if (preg_match('#^https?://#i', $img)) $row['item_image_url'] = substr($img, 0, 500);
      else $row['item_image_url'] = substr(shv_site_base($db) . '/' . ltrim($img, '/'), 0, 500);
    }
    $items[] = $row;
    if (count($items) >= 20) break;      // a cart summary, not a data dump
  }
  return $items ? ['products' => $block, 'cart_details' => ['cart_items' => $items]]
                : ['products' => $block];
}
function cashfree_create_order(array $cfg, array $payload): array {
  return cashfree_call($cfg, 'POST', '/pg/orders', $payload);
}
/* v139 · Get Order Extended — GET /pg/orders/{order_id}/extended. This is the
   ONLY place Cashfree returns what its One Click Checkout actually collected:
   the logged-in customer, the shipping/billing address the shopper confirmed
   (which may differ from the one typed on shivaa.in) and any applied offer.
   Read-only: a failure here must never fail a payment. */
function cashfree_fetch_order_extended(array $cfg, string $cfOrderId): array {
  $c = $cfg;
  $c['apiVersion'] = $cfg['occApiVersion'] ?? '2025-01-01';
  return cashfree_call($c, 'GET', '/pg/orders/' . rawurlencode($cfOrderId) . '/extended');
}
/* Reduce the extended payload to the few fields worth keeping on the order. */
function cashfree_occ_capture(array $cfg, string $cfOrderId): array {
  if (empty($cfg['occ'])) return [];
  $res = cashfree_fetch_order_extended($cfg, $cfOrderId);
  $j = is_array($res['json'] ?? null) ? $res['json'] : [];
  if (!$j || !in_array((int)$res['code'], [200, 201], true)) return [];
  $keep = function ($a) {
    if (!is_array($a)) return null;
    $out = [];
    foreach (['name', 'phone', 'email', 'address_line_one', 'address_line_two',
              'city', 'state', 'pin_code', 'country'] as $k) {
      if (isset($a[$k]) && is_scalar($a[$k])) $out[$k] = mb_substr(trim((string)$a[$k]), 0, 160);
    }
    return $out ?: null;
  };
  $cap = [];
  $ship = $keep($j['shipping_address'] ?? null); if ($ship) $cap['shipping'] = $ship;
  $bill = $keep($j['billing_address'] ?? null); if ($bill) $cap['billing'] = $bill;
  if (isset($j['customer_details']['customer_phone'])) $cap['phone'] = mb_substr((string)$j['customer_details']['customer_phone'], 0, 20);
  if (isset($j['offer']['offer_meta']['offer_title'])) $cap['offer'] = mb_substr((string)$j['offer']['offer_meta']['offer_title'], 0, 120);
  return $cap;
}
/* Step 3 of the Cashfree flow — GET /pg/orders/{order_id}. An order counts as
   paid only when order_status is PAID. */
function cashfree_fetch_order(array $cfg, string $cfOrderId): array {
  return cashfree_call($cfg, 'GET', '/pg/orders/' . rawurlencode($cfOrderId));
}
/* v135 — the instrument lives on the PAYMENT entity, not the order entity:
   GET /pg/orders/{order_id}/payments returns cf_payment_id, bank_reference,
   payment_method and payment_amount. Without this call the ledger could never
   answer "how did the customer pay", could not defend a chargeback and could
   not be matched line-by-line against Cashfree's settlement report. */
function cashfree_fetch_payments(array $cfg, string $cfOrderId): array {
  return cashfree_call($cfg, 'GET', '/pg/orders/' . rawurlencode($cfOrderId) . '/payments');
}
/* v135 — pick the successful payment out of the list and reduce it to the few
   fields worth keeping. Tolerates both the documented list shape and a single
   object, and never throws on an unexpected payload. */
function cashfree_payment_detail(array $cfg, string $cfOrderId): array {
  $res = cashfree_fetch_payments($cfg, $cfOrderId);
  $rows = $res['json'] ?? null;
  if (!is_array($rows)) return [];
  if (isset($rows['cf_payment_id'])) $rows = [$rows];
  $best = null;
  foreach ($rows as $r) {
    if (!is_array($r)) continue;
    $ps = strtoupper((string)($r['payment_status'] ?? ''));
    if ($ps === 'SUCCESS' || $ps === 'CAPTURED') { $best = $r; break; }
    if ($best === null) $best = $r;
  }
  if (!is_array($best)) return [];
  $method = '';
  $pm = $best['payment_method'] ?? null;
  if (is_array($pm)) {
    // payment_method is a one-key object: {"upi": {...}} / {"card": {...}} / …
    $keys = array_keys($pm);
    $method = (string)($keys[0] ?? '');
    if ($method === 'card' && is_array($pm['card'] ?? null)) {
      $brand = (string)($pm['card']['card_type'] ?? '');
      $last4 = (string)($pm['card']['card_last4'] ?? '');
      $method = trim('card ' . $brand . ($last4 !== '' ? ' ••••' . $last4 : ''));
    } elseif ($method === 'netbanking' && is_array($pm['netbanking'] ?? null)) {
      $method = trim('netbanking ' . (string)($pm['netbanking']['netbanking_bank_name'] ?? ''));
    } elseif ($method === 'upi' && is_array($pm['upi'] ?? null)) {
      $method = trim('upi ' . (string)($pm['upi']['channel'] ?? ''));
    }
  } elseif (is_string($pm)) {
    $method = $pm;
  }
  return [
    'cfPaymentId'  => substr((string)($best['cf_payment_id'] ?? ''), 0, 40),
    'bankRef'      => substr((string)($best['bank_reference'] ?? ''), 0, 60),
    'method'       => substr(trim($method), 0, 60),
    'paymentGroup' => substr((string)($best['payment_group'] ?? ''), 0, 30),
    'paymentAmount'=> isset($best['payment_amount']) ? round((float)$best['payment_amount'], 2) : null,
  ];
}
/* find the Shivaa order index owning a Cashfree order id we created */
function cashfree_find_order_index(array $db, string $cfOrderId): ?int {
  if ($cfOrderId === '') return null;
  foreach ($db['orders'] ?? [] as $i => $o) {
    foreach (($o['cfAttempts'] ?? []) as $a) if (($a['cfOrderId'] ?? '') === $cfOrderId) return $i;
  }
  return null;
}
/* reconcile a fetched order status into the ledger. Idempotent on the
   Cashfree order id; the amount must match the attempt exactly. */
function cashfree_apply(array &$db, int $i, array $st, string $cfOrderId): array {
  $o = &$db['orders'][$i];
  $attempt = null;
  foreach (($o['cfAttempts'] ?? []) as $a) if (($a['cfOrderId'] ?? '') === $cfOrderId) { $attempt = $a; break; }
  if (!$attempt) return ['ok' => false, 'code' => 'ATTEMPT_NOT_FOUND'];
  $state = strtoupper(trim((string)($st['order_status'] ?? '')));
  foreach ($o['cfAttempts'] as &$aa) {
    if (($aa['cfOrderId'] ?? '') === $cfOrderId) {
      $aa['lastState'] = $state;
      if (!empty($st['payment_session_id'])) $aa['sessionId'] = (string)$st['payment_session_id'];
      $aa['checkedAt'] = now_iso();
    }
  }
  unset($aa);
  if ($state === 'FAILED') {
    $o['cfLastFailure'] = ['cfOrderId' => $cfOrderId, 'at' => now_iso()];
    db_save($GLOBALS['DB_FILE'], $db);
    return ['ok' => false, 'code' => 'FAILED', 'state' => 'FAILED'];
  }
  if ($state !== 'PAID') {
    db_save($GLOBALS['DB_FILE'], $db);
    return ['ok' => false, 'code' => (string)($st['order_status'] ?? 'PENDING'), 'state' => $state];
  }
  // security: the paid amount must equal this attempt exactly
  $paidRupees = (float)($st['order_amount'] ?? 0);
  if ((int)round($paidRupees) !== (int)$attempt['amount'])
    return ['ok' => false, 'code' => 'AMOUNT_MISMATCH', 'expected' => (int)$attempt['amount'], 'got' => (int)round($paidRupees)];
  $ref = $cfOrderId;
  /* v135 — the instrument, the gateway payment id and the bank reference come
     from the PAYMENT entity. The order entity has no payment_method field, so
     the old `'instrument' => $st['payment_method']` was always an empty
     string and the shop stored no evidence at all for a dispute. */
  $det = cashfree_payment_detail(cashfree_cfg($db), $cfOrderId);
  foreach (($o['payments'] ?? []) as $p) {
    if (($p['ref'] ?? '') === $ref || ($p['gatewayPaymentId'] ?? '') === $ref)
      return ['ok' => true, 'already' => true, 'state' => 'PAID'];
  }
  /* v135 — a SECOND Cashfree order on an already-settled shop order used to be
     swallowed silently (and order_add_payment would have clamped it to a ₹0
     ledger row). Two tabs, or a retry that succeeded after the first one also
     succeeded, left the customer out of pocket with nothing recorded. It is
     now written to overpayments[] and audit-logged so the owner can refund it
     with the existing one-tap Cashfree refund. */
  $total = (int)($o['total'] ?? 0);
  if ((int)($o['amountPaid'] ?? 0) >= $total && $total > 0) {
    $o['overpayments'] = $o['overpayments'] ?? [];
    foreach ($o['overpayments'] as $op) if (($op['cfOrderId'] ?? '') === $cfOrderId) {
      db_save($GLOBALS['DB_FILE'], $db);
      return ['ok' => true, 'already' => true, 'state' => 'PAID'];
    }
    $o['overpayments'][] = [
      'cfOrderId' => $cfOrderId, 'amount' => (int)round($paidRupees), 'at' => now_iso(),
      'cfPaymentId' => (string)($det['cfPaymentId'] ?? ''), 'bankRef' => (string)($det['bankRef'] ?? ''),
      'method' => (string)($det['method'] ?? ''), 'state' => 'UNREFUNDED',
    ];
    audit_log($db, 'payment.overpayment', ['order' => $o['id'], 'amount' => (int)round($paidRupees),
      'cfOrderId' => $cfOrderId, 'cfPaymentId' => (string)($det['cfPaymentId'] ?? '')]);
    db_save($GLOBALS['DB_FILE'], $db);
    return ['ok' => true, 'state' => 'PAID', 'overpaid' => (int)round($paidRupees), 'ref' => $ref];
  }
  order_add_payment($o, [
    'amount' => max(1, (int)round($paidRupees)), 'mode' => 'cashfree',
    'ref' => $ref, 'gatewayPaymentId' => $ref, 'at' => now_iso(), 'status' => 'approved',
    'instrument' => (string)($det['method'] ?? ''),
    'cfPaymentId' => (string)($det['cfPaymentId'] ?? ''),
    'bankReference' => (string)($det['bankRef'] ?? ''),
    'paymentGroup' => (string)($det['paymentGroup'] ?? ''),
  ]);
  $total = (int)($o['total'] ?? 0);
  $paid = (int)($o['amountPaid'] ?? 0);
  if ($paid >= $total && $total > 0) { $o['paymentStatus'] = 'Paid'; $o['paidAt'] = $o['paidAt'] ?? now_iso(); $o['balance'] = 0; }
  elseif ($paid > 0) { $o['paymentStatus'] = 'Partially paid'; $o['balance'] = max(0, $total - $paid); }
  $o['paymentRef'] = $ref; $o['gateway'] = 'cashfree';
  /* v139 · if this payment ran through Cashfree One Click Checkout, read back
     what Cashfree actually collected (verified phone, the confirmed shipping /
     billing address, any applied offer) and store it ALONGSIDE the address the
     shopper typed on shivaa.in — never over it. The two can differ when the
     customer edits the address on Cashfree's page, and that difference is
     exactly what the owner needs to see before dispatch. Read-only and
     best-effort: a failure here must never fail a confirmed payment. */
  if (!empty($o['cfOcc'])) {
    $cap = cashfree_occ_capture(cashfree_cfg($db), $cfOrderId);
    if ($cap) { $cap['capturedAt'] = now_iso(); $o['cfCheckout'] = $cap;
      /* v154 — when the address row is still ONLY the canonical boundary
         placeholders (nobody typed anything on shivaa.in), promote Cashfree's
         verified contact INTO the row so the dispatch queue always holds the
         real number and address. A typed-flow order is never touched: the
         number the customer gave us stays the number we show. */
      if (($o['address']['line'] ?? '') === 'Collected on Cashfree (verified address)'
          && ($o['address']['name'] ?? '') === 'Valued Customer'
          && ($o['address']['pincode'] ?? '') === '000000') {
        $cp = preg_replace('/\D/', '', (string)($cap['phone'] ?? ''));
        if (strlen($cp) >= 10 && preg_match('/^[6-9]\d{9}$/', substr($cp, -10))) $o['address']['phone'] = substr($cp, -10);
        $cdn = trim((string)($cap['name'] ?? ''));
        if ($cdn === '') $cdn = trim((string)($cap['shipping']['name'] ?? $cap['billing']['name'] ?? ''));
        if ($cdn !== '' && $cdn !== 'Valued Customer') $o['address']['name'] = mb_substr(preg_replace('#[<>|]#', '', $cdn), 0, 60);
        $sh = is_array($cap['shipping'] ?? null) ? $cap['shipping'] : (is_array($cap['billing'] ?? null) ? $cap['billing'] : null);
        if ($sh) {
          $l1 = trim(implode(', ', array_filter([trim((string)($sh['address_line_one'] ?? $sh['address'] ?? $sh['line1'] ?? '')), trim((string)($sh['address_line_two'] ?? $sh['line2'] ?? ''))])));
          if ($l1 !== '') $o['address']['line'] = mb_substr($l1, 0, 160);
          $ct = trim((string)($sh['city'] ?? '')); if ($ct !== '') $o['address']['city'] = mb_substr($ct, 0, 60);
          $st = trim((string)($sh['state'] ?? '')); if ($st !== '') $o['address']['state'] = mb_substr($st, 0, 60);
          $pz = preg_replace('/\D/', '', (string)($sh['pin_code'] ?? $sh['pincode'] ?? '')); if (strlen($pz) === 6) $o['address']['pincode'] = $pz;
        }
      }
    }
  }
  order_issue_invoice($db, $o);   // v136 (#25) — the Tax Invoice appears now, not at checkout
  order_grant_points($db, $o);    // v137 (#16) — royalty points are earned now, not at checkout
  audit_log($db, 'payment.cashfree-paid', ['order' => $o['id'], 'amount' => (int)round($paidRupees), 'cfOrderId' => $cfOrderId]);
  db_save($GLOBALS['DB_FILE'], $db);
  return ['ok' => true, 'state' => 'PAID', 'ref' => $ref];
}
/* refund entity from POST /refunds or GET /refunds/{id}: advance a refund row.
   Cashfree refund_status: PENDING / SUCCESS / FAILED. */
function cashfree_apply_refund(array &$db, int $i, array $p): array {
  $o = &$db['orders'][$i];
  $rfId = (string)($p['refund_id'] ?? '');
  $state = strtoupper((string)($p['refund_status'] ?? ''));
  $touched = false;
  foreach (($o['refunds'] ?? []) as $k => $r) {
    if (($r['cfRefundId'] ?? '') === $rfId) {
      $o['refunds'][$k] = array_merge($r, [
        'state' => $state !== '' ? $state : ($r['state'] ?? 'PENDING'),
        'cfRefundGatewayId' => (string)($p['cf_refund_id'] ?? $r['cfRefundGatewayId'] ?? ''),
        'updatedAt' => now_iso(),
        'status' => $state === 'SUCCESS' ? 'accepted' : ($state === 'FAILED' ? 'failed' : ($r['status'] ?? 'pending')),
      ]);
      $touched = true;
    }
  }
  if (!$touched) return ['ok' => false, 'code' => 'REFUND_NOT_FOUND'];
  $refundedDone = array_sum(array_map(fn($r) => ($r['status'] ?? '') === 'accepted' ? (int)($r['amount'] ?? 0) : 0, $o['refunds'] ?? []));
  $paid = (int)($o['amountPaid'] ?? 0);
  if ($state === 'SUCCESS') {
    $o['paymentStatus'] = $refundedDone >= $paid && $paid > 0 ? 'Refunded' : 'Partially refunded';
    /* v137 (#16) — a fully refunded order gives its royalty points back.
       Only on a FULL refund: a partial refund leaves the customer with a
       partly-paid order that still earned its points. */
    if ($o['paymentStatus'] === 'Refunded') order_revoke_points($db, $o);
    audit_log($db, 'payment.cashfree-refund-done', ['order' => $o['id'], 'refund' => $rfId]);
  } elseif ($state === 'FAILED') {
    audit_log($db, 'payment.cashfree-refund-failed', ['order' => $o['id'], 'refund' => $rfId]);
  }
  db_save($GLOBALS['DB_FILE'], $db);
  return ['ok' => true, 'state' => $state !== '' ? $state : 'PENDING'];
}
/* Cashfree signs webhooks as base64(HMAC-SHA256(timestamp . rawBody, secret)).
   Verified over the RAW body; a stale timestamp (>10 min) is rejected. */
function cashfree_webhook_verified(array $cfg, string $raw, array $srv): bool {
  $sig = trim((string)($srv['HTTP_X_WEBHOOK_SIGNATURE'] ?? ''));
  $ts = trim((string)($srv['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''));
  if ($sig === '' || $ts === '' || $cfg['secret'] === '') return false;
  if (!preg_match('/^\d{10,16}$/', $ts)) return false;
  /* v135 (#24) — Cashfree documents milliseconds, but a 10-digit SECONDS
     timestamp passes the regex above and used to fail the age check by
     ~1.7e12 ms, which would reject EVERY webhook as "bad signature" with no
     diagnostic to tell it apart from a real forgery. */
  $ms = strlen($ts) <= 11 ? ((int)$ts) * 1000 : (int)substr($ts, 0, 13);
  $age = abs(time() * 1000 - $ms);
  if ($age > 600000) return false;   // older than 10 minutes — replay guard
  $expect = base64_encode(hash_hmac('sha256', $ts . $raw, $cfg['secret'], true));
  return hash_equals($expect, $sig);
}

/* v61 — generic JSON POST/GET with custom headers (Angel One SmartAPI) */
function angel_http(string $url, string $method, ?array $payload, array $headers, int $timeout = 8): array {
  $ret = ['code' => 0, 'json' => null, 'raw' => ''];
  if (!function_exists('curl_init')) return $ret;
  $ch = curl_init($url);
  $h = ['Accept: application/json', 'Content-Type: application/json'];
  foreach ($headers as $k => $v) $h[] = $k . ': ' . $v;
  $opts = [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $timeout,
    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h,
    CURLOPT_ENCODING => '', CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Shivaa/1.0)',
  ];
  if ($payload !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
  curl_setopt_array($ch, $opts);
  $raw = curl_exec($ch);
  $ret['code'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  $ret['raw'] = (string)$raw;
  $ret['json'] = json_decode((string)$raw, true);
  return $ret;
}

/* RFC 6238 TOTP (6 digits, 30 s window) from a Base32 secret — Angel One login */
function totp_now(string $base32Secret): string {
  $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  $secret = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $base32Secret));
  if ($secret === '') return '';
  $bits = '';
  foreach (str_split($secret) as $c) {
    $v = strpos($alphabet, $c);
    if ($v === false) continue;
    $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
  }
  $key = '';
  foreach (str_split($bits, 8) as $byte) {
    if (strlen($byte) === 8) $key .= chr(bindec($byte));
  }
  $counter = floor(time() / 30);
  $bin = pack('N*', 0) . pack('N*', $counter);
  $hash = hash_hmac('sha1', $bin, $key, true);
  $off = ord($hash[strlen($hash) - 1]) & 0x0F;
  $num = ((ord($hash[$off]) & 0x7F) << 24) | (ord($hash[$off + 1]) << 16) | (ord($hash[$off + 2]) << 8) | ord($hash[$off + 3]);
  return str_pad((string)($num % 1000000), 6, '0', STR_PAD_LEFT);
}

/* v63 — parse an Angel instrument-master expiry ("27NOV2026" / "27NOV26"
   / "2026-11-27" / "27-Nov-2026" / "27/11/2026"). Always returns a unix
   timestamp or 0. Tries the raw field first, then an embedded ddMMMyy group
   (usually extracted from the trading symbol). */
function angel_scrip_expiry(string $e, string $sym = ''): int {
  $candidates = [trim($e)];
  if (preg_match('/(\d{1,2})[-\s]?([A-Z]{3})[-\s]?(\d{2,4})/i', $sym, $m)) {
    $candidates[] = sprintf('%02d%s%s', (int)$m[1], strtoupper($m[2]), $m[3]);
  }
  foreach ($candidates as $c) {
    if ($c === '') continue;
    foreach (['dMY', 'dMy', '!dMY', 'Y-m-d', '!Y-m-d', 'd-M-Y', 'd/m/Y', 'd-m-Y'] as $f) {
      $d = DateTime::createFromFormat($f, $c);
      $errs = DateTime::getLastErrors();
      if ($d && (!$errs || empty($errs['warning_count'])) && $d->getTimestamp() > 946684800) return $d->getTimestamp();
    }
    if (preg_match('/^(\d{1,2})([A-Z]{3})(\d{2,4})$/i', $c, $m)) {
      $yy = strlen($m[3]) === 2 ? 2000 + (int)$m[3] : (int)$m[3];
      $mo = ['JAN'=>1,'FEB'=>2,'MAR'=>3,'APR'=>4,'MAY'=>5,'JUN'=>6,'JUL'=>7,'AUG'=>8,'SEP'=>9,'OCT'=>10,'NOV'=>11,'DEC'=>12][strtoupper($m[2])] ?? 0;
      if ($mo) { $ts = strtotime(sprintf('%04d-%02d-%02d', $yy, $mo, (int)$m[1])); if ($ts) return $ts; }
    }
    $ts = strtotime($c);
    if ($ts && $ts > 946684800) return $ts;
  }
  return 0;
}

/* v63/v65 — resolve near-month MCX GOLD (1 kg, 995) & SILVER (30 kg) tokens.
   Manual token settings win; otherwise the public Angel instrument master
   is downloaded (~once per 2 days). v65 matching is symbol-driven
   (GOLDddMMMyyyy future = exact 1 kg contract; GOLDM/GUINEA/PETAL/TEN and
   SILVERM/MICRO are excluded by the symbol pattern itself), tolerates
   whitespace/format quirks in the file, and records diagnostics. */
function angel_master_fetch(string &$diag): ?string {
  $urls = [
    'https://margincalculator.angelbroking.com/OpenAPI_File/files/OpenAPIScripMaster.json',
    'https://margincalculator.angelone.in/OpenAPI_File/files/OpenAPIScripMaster.json',
  ];
  foreach ($urls as $u) {
    $r = angel_http($u, 'GET', null, ['Accept' => 'application/json'], 90);
    $raw = (string)($r['raw'] ?? '');
    $diag = 'HTTP ' . $r['code'] . ' · ' . strlen($raw) . ' bytes from ' . parse_url($u, PHP_URL_HOST);
    if ($r['code'] === 200 && strlen($raw) >= 100000 && (strpos($raw, 'MCX') !== false)) return $raw;
  }
  return null;
}

function angel_tokens(array &$db): ?array {
  $s = $db['settings'] ?? [];
  $gManual = trim((string)($s['angelGoldToken'] ?? ''));
  $sManual = trim((string)($s['angelSilverToken'] ?? ''));
  if ($gManual !== '' && $sManual !== '') {
    return ['gold' => $gManual, 'silver' => $sManual, 'goldSymbol' => 'manual GOLD', 'silverSymbol' => 'manual SILVER', 'auto' => false];
  }
  $cache = is_array($db['angelTokens'] ?? null) ? $db['angelTokens'] : null;
  // each cached contract is [expiry-unix, token, trading symbol]
  $fromCache = static function (?array $c): array {
    return ['gold' => (string)($c['gold'][1] ?? ''), 'silver' => (string)($c['silver'][1] ?? ''),
      'goldExp' => (int)($c['gold'][0] ?? 0), 'silverExp' => (int)($c['silver'][0] ?? 0),
      'goldSymbol' => $c['gold'][2] ?? 'GOLD', 'silverSymbol' => $c['silver'][2] ?? 'SILVER', 'auto' => true];
  };
  $cacheFresh = static function () use ($cache): bool {
    if (!$cache || empty($cache['gold'][1]) || empty($cache['silver'][1]) || empty($cache['at'])) return false;
    $at = strtotime((string)$cache['at']);
    if (!$at || time() - $at > 2 * 86400) return false;
    foreach (['gold', 'silver'] as $m) {
      $exp = (int)($cache[$m][0] ?? 0);
      if (!$exp) $exp = angel_scrip_expiry('', (string)($cache[$m][2] ?? ''));
      if ($exp && $exp < time() + 2 * 86400) return false;   // rolls ~2 days before expiry
    }
    return true;
  };
  if ($cacheFresh()) return $fromCache($cache);

  $fail = static function (string $msg) use (&$db, $cache, $fromCache): ?array {
    // a previous resolution stays usable until the contract actually expires
    if ($cache && !empty($cache['gold'][1]) && !empty($cache['silver'][1])) return $fromCache($cache);
    $db['angelSession'] = array_merge($db['angelSession'] ?? [], ['lastError' => $msg, 'errorAt' => now_iso()]);
    return null;
  };

  $diagLine = '';
  $raw = angel_master_fetch($diagLine);
  if ($raw === null) return $fail('Could not download the Angel instrument master (' . $diagLine . ') — tokens can be entered manually for now.');

  /* raise PCRE limits — the master is tens of MB and the flat-record regex
     walks the whole string */
  @ini_set('pcre.backtrack_limit', '200000000');
  @ini_set('pcre.jit', '0');
  if (!preg_match_all('/\{[^{}]*?"exch_seg"\s*:\s*"MCX"[^{}]*?\}/', $raw, $mm) || empty($mm[0])) {
    $pe = preg_last_error();
    return $fail('Angel instrument master unparseable (regex error ' . $pe . '; ' . $diagLine . ') — tokens can be entered manually.');
  }

  /* future-symbol patterns — these alone identify the 1 kg GOLD / 30 kg
     SILVER commodity futures; options (…CE/…PE) and mini/micro contracts
     cannot match */
  $pat = [
    'GOLD'   => '/^GOLD(\d{1,2})([A-Z]{3})(\d{2,4})$/',
    'SILVER' => '/^SILVER(\d{1,2})([A-Z]{3})(\d{2,4})$/',
  ];
  $pick = ['GOLD' => null, 'SILVER' => null];
  $mcx = 0; $goldish = [];
  foreach ($mm[0] as $rec) {
    $o = json_decode($rec, true);
    if (!is_array($o)) continue;
    $mcx++;
    $name = strtoupper(trim((string)($o['name'] ?? '')));
    $sym = strtoupper(trim((string)($o['symbol'] ?? '')));
    $inst = strtoupper(trim((string)($o['instrumenttype'] ?? '')));
    if (count($goldish) < 8 && preg_match('/^(GOLD|SILVER)[A-Z0-9]*$/', $sym)) $goldish[] = $sym;
    $metal = null;
    if ($inst === '' || $inst === 'FUTCOM') {
      if ($name === 'GOLD' || $name === 'SILVER') $metal = $name;
    }
    if (!$metal) {
      foreach ($pat as $mName => $re) {
        if (preg_match($re, $sym)) {
          // reject anything with trailing symbol letters (strike/CE/PE…) and
          // anything not flagged a commodity future
          $tail = preg_replace($re, '', $sym);
          if ($tail === '' && ($inst === '' || $inst === 'FUTCOM')) { $metal = $mName; break; }
        }
      }
    }
    if (!$metal) continue;
    $exp = angel_scrip_expiry((string)($o['expiry'] ?? ''), $sym);
    if (!$exp || $exp < time() - 3 * 86400) continue;
    $tok = trim((string)($o['token'] ?? ''));
    if ($tok === '') continue;
    $cand = [$exp, $tok, $sym];
    if (!$pick[$metal] || $cand[0] < $pick[$metal][0]) $pick[$metal] = $cand;
  }
  if (!$pick['GOLD'] || !$pick['SILVER']) {
    return $fail('Near-month MCX GOLD/SILVER not found (' . $diagLine . '; ' . $mcx . ' MCX rows; e.g. '
      . implode(', ', array_slice(array_unique($goldish), 0, 6)) . ') — paste tokens manually for now.');
  }
  $db['angelTokens'] = [
    'gold' => $pick['GOLD'], 'silver' => $pick['SILVER'], 'at' => now_iso(),
    'diag' => $diagLine . '; ' . $mcx . ' MCX rows',
  ];
  try { db_save($GLOBALS['DB_FILE'], $db); } catch (Throwable $e) {}
  return $fromCache($db['angelTokens']);
}

/* v61 — official MCX futures feed via Angel One SmartAPI (free demat account).
   Fully automatic: TOTP is generated from the secret, so the daily 3:30 AM
   token expiry self-heals on the next poll. Returns null when unconfigured. */
/* v67 — official token discovery through the authenticated Search Scrip
   endpoint (same JWT session as quotes). Returns future candidates, nearest
   expiry first, separately for the 1 kg GOLD and 30 kg SILVER contracts;
   mini/micro/options cannot match the exact future-symbol pattern. */
function angel_search_candidates(array $sess, array $baseHeaders): ?array {
  $h = $baseHeaders + ['Authorization' => 'Bearer ' . $sess['jwt'], 'X-FeedToken' => $sess['feed'] ?? ''];
  $pat = ['GOLD' => '/^GOLD(\d{1,2})([A-Z]{3})(\d{2,4})$/',
          'SILVER' => '/^SILVER(\d{1,2})([A-Z]{3})(\d{2,4})$/'];
  $out = ['GOLD' => [], 'SILVER' => []];
  foreach (['GOLD', 'SILVER'] as $metal) {
    $r = angel_http('https://apiconnect.angelbroking.com/rest/secure/angelbroking/order/v1/searchScrip',
      'POST', ['exchange' => 'MCX', 'searchscrip' => $metal], $h, 12);
    $j = $r['json'];
    $rows = (is_array($j) && !empty($j['status']) && is_array($j['data'] ?? null)) ? $j['data'] : [];
    foreach ($rows as $row) {
      if (!is_array($row)) continue;
      $sym = strtoupper(trim((string)($row['tradingsymbol'] ?? $row['tradingSymbol'] ?? $row['symbol'] ?? '')));
      $tok = trim((string)($row['symboltoken'] ?? $row['symbolToken'] ?? $row['token'] ?? ''));
      if ($tok === '' || !preg_match($pat[$metal], $sym)) continue;
      $exp = angel_scrip_expiry('', $sym);
      if (!$exp || $exp < time() - 3 * 86400) continue;
      $out[$metal][] = ['exp' => $exp, 'token' => $tok, 'symbol' => $sym];
    }
    usort($out[$metal], fn($a, $b) => $a['exp'] <=> $b['exp']);
    $out[$metal] = array_slice($out[$metal], 0, 6);
  }
  return ($out['GOLD'] && $out['SILVER']) ? $out : null;
}

function angel_ltp(array &$db): ?array {
  $s = $db['settings'];
  if (empty($s['angelEnabled'])) return null;
  $apiKey = trim((string)($s['angelApiKey'] ?? ''));
  $client = trim((string)($s['angelClient'] ?? ''));
  $mpin = (string)($s['angelMpin'] ?? '');
  $totpSecret = trim((string)($s['angelTotpSecret'] ?? ''));
  if ($apiKey === '' || $client === '' || $mpin === '' || $totpSecret === '') return null;

  $baseHeaders = ['X-UserType' => 'USER', 'X-SourceID' => 'WEB', 'X-ClientLocalIP' => '127.0.0.1',
    'X-ClientPublicIP' => '127.0.0.1', 'X-MACAddress' => '00:00:00:00:00:00', 'X-PrivateKey' => $apiKey];

  $login = function () use (&$db, $baseHeaders, $apiKey, $client, $mpin, $totpSecret) {
    $code = totp_now($totpSecret);
    if ($code === '') return null;
    $r = angel_http('https://apiconnect.angelbroking.com/rest/auth/angelbroking/user/v1/loginByPassword',
      'POST', ['clientcode' => $client, 'password' => $mpin, 'totp' => $code], $baseHeaders, 10);
    $j = $r['json'];
    if (is_array($j) && !empty($j['status']) && !empty($j['data']['jwtToken'])) {
      $db['angelSession'] = ['jwt' => $j['data']['jwtToken'], 'feed' => $j['data']['feedToken'] ?? '',
        'at' => now_iso(), 'refresh' => $j['data']['refreshToken'] ?? ''];
      // persist immediately — the daily session must survive even if this
      // request's rate stamp is unchanged and skips the normal save path
      try { db_save($GLOBALS['DB_FILE'], $db); } catch (Throwable $e) {}
      return $db['angelSession'];
    }
    $db['angelSession'] = array_merge($db['angelSession'] ?? [], ['lastError' => $j['message'] ?? ('HTTP ' . $r['code']), 'errorAt' => now_iso()]);
    try { db_save($GLOBALS['DB_FILE'], $db); } catch (Throwable $e) {}
    return null;
  };

  $quoteTokens = function (array $sess, array $tokens) use ($baseHeaders) {
    $h = $baseHeaders + ['Authorization' => 'Bearer ' . $sess['jwt'], 'X-FeedToken' => $sess['feed'] ?? ''];
    return angel_http('https://apiconnect.angelbroking.com/rest/secure/angelbroking/market/v1/quote/',
      'POST', ['mode' => 'LTP', 'exchangeTokens' => ['MCX' => array_values($tokens)]], $h, 10);
  };

  $sess = $db['angelSession'] ?? null;
  if (!$sess || empty($sess['jwt'])) $sess = $login();
  if (!$sess) return null;

  /* v67 — candidate contracts: Search Scrip first, instrument-master file as
     fallback. Each metal is an expiry-ordered list we probe until a token
     actually returns a live LTP, so one wrong pick can never stall the feed. */
  $cands = angel_search_candidates($sess, $baseHeaders);
  if (!$cands) {
    $tok = angel_tokens($db);
    if ($tok) {
      $cands = ['GOLD' => [['exp' => 0, 'token' => $tok['gold'], 'symbol' => $tok['goldSymbol'] ?? 'GOLD']],
                'SILVER' => [['exp' => 0, 'token' => $tok['silver'], 'symbol' => $tok['silverSymbol'] ?? 'SILVER']]];
    }
  }
  if (!$cands) {
    $db['angelSession'] = array_merge($db['angelSession'] ?? [],
      ['lastError' => 'Could not resolve MCX GOLD/SILVER contracts (Search Scrip and instrument master both unavailable) — tokens can be entered manually.', 'errorAt' => now_iso()]);
    try { db_save($GLOBALS['DB_FILE'], $db); } catch (Throwable $e) {}
    return null;
  }

  $recordFailure = function (string $msg, array $debug = []) use (&$db) {
    $db['angelSession'] = array_merge($db['angelSession'] ?? [],
      ['lastError' => $msg, 'errorAt' => now_iso(), 'debug' => $debug]);
    try { db_save($GLOBALS['DB_FILE'], $db); } catch (Throwable $e) {}
  };

  $found = [];          // metal => candidate with live ltp
  $gi = 0; $si = 0;
  $diag = ['attempts' => [], 'goldCandidates' => array_map(fn($c) => $c['symbol'] . '=' . $c['token'], $cands['GOLD']),
           'silverCandidates' => array_map(fn($c) => $c['symbol'] . '=' . $c['token'], $cands['SILVER'])];
  for ($attempt = 0; $attempt < 8; $attempt++) {
    $want = [];
    if (!isset($found['GOLD']) && isset($cands['GOLD'][$gi])) $want['GOLD'] = $cands['GOLD'][$gi];
    if (!isset($found['SILVER']) && isset($cands['SILVER'][$si])) $want['SILVER'] = $cands['SILVER'][$si];
    if (!$want) break;
    $byToken = [];
    foreach ($want as $metal => $c) $byToken[(string)$c['token']] = $metal;
    $r = $quoteTokens($sess, array_keys($byToken));
    // session rejected (daily 3:30 AM expiry) — re-login once and retry
    if ($r['code'] === 401 || $r['code'] === 400 || (is_array($r['json']) && empty($r['json']['status']) && empty($r['json']['data']))) {
      $sess = $login();
      if (!$sess) return null;
      $r = $quoteTokens($sess, array_keys($byToken));
    }
    $j = $r['json'];
    $fetched = (is_array($j) && is_array($j['data']['fetched'] ?? null)) ? $j['data']['fetched'] : [];
    $unfetched = (is_array($j) && is_array($j['data']['unfetched'] ?? null)) ? $j['data']['unfetched'] : [];
    $stepDiag = ['tokens' => array_keys($byToken), 'http' => $r['code'], 'fetched' => count($fetched),
      'rejected' => array_map(fn($u) => ($u['symbolToken'] ?? '?') . ':' . ($u['message'] ?? ($u['errorCode'] ?? 'err')), $unfetched)];
    $hitTokens = [];
    foreach ($fetched as $it) {
      $tTok = (string)($it['symbolToken'] ?? '');
      $ltp = (float)($it['ltp'] ?? 0);
      $metal = $byToken[$tTok] ?? null;
      if ($metal && $ltp > 0 && !isset($found[$metal])) { $found[$metal] = $want[$metal] + ['ltp' => $ltp]; $hitTokens[$tTok] = true; }
    }
    foreach ($want as $metal => $c) {
      if (isset($found[$metal])) continue;
      $idxKey = $metal === 'GOLD' ? 'gi' : 'si';
      $$idxKey++;   // advance this metal to its next-nearest contract
    }
    $stepDiag['note'] = $j && isset($j['message']) ? (string)$j['message'] : ('HTTP ' . $r['code']);
    $diag['attempts'][] = $stepDiag;
  }

  $goldC = $found['GOLD'] ?? null;
  $silC = $found['SILVER'] ?? null;
  if (!$goldC || !$silC) {
    $reasons = [];
    foreach ($diag['attempts'] as $a) foreach ($a['rejected'] as $rr) if ($rr) $reasons[] = $rr;
    $msg = 'Angel quote returned no live MCX price' . ($reasons ? ' — ' . implode('; ', array_slice(array_unique($reasons), 0, 4)) : ' (market may be closed)');
    $recordFailure($msg, $diag);
    return null;
  }
  $gold10g = (float)$goldC['ltp'];
  $silverKg = (float)$silC['ltp'];

  /* v68 — one FULL quote on the locked pair: the exchange's own open/high/low,
     previous-session close (real day change) and best bid/ask market depth. */
  $fullQuote = function (array $sess, array $tokens) use ($baseHeaders) {
    $h = $baseHeaders + ['Authorization' => 'Bearer ' . $sess['jwt'], 'X-FeedToken' => $sess['feed'] ?? ''];
    return angel_http('https://apiconnect.angelbroking.com/rest/secure/angelbroking/market/v1/quote/',
      'POST', ['mode' => 'FULL', 'exchangeTokens' => ['MCX' => array_values($tokens)]], $h, 10);
  };
  $pack = static function (array $it): array {
    $depth = is_array($it['depth'] ?? null) ? $it['depth'] : [];
    $buy1 = is_array($depth['buy'][0] ?? null) ? $depth['buy'][0] : [];
    $sell1 = is_array($depth['sell'][0] ?? null) ? $depth['sell'][0] : [];
    $f = static fn($x) => (float)($x ?? 0);
    return [
      'open' => $f($it['open'] ?? 0), 'high' => $f($it['high'] ?? 0),
      'low' => $f($it['low'] ?? 0), 'close' => $f($it['close'] ?? 0),
      'atp' => $f($it['atp'] ?? ($it['averageTradePrice'] ?? 0)),
      'bid' => $f($buy1['price'] ?? 0), 'ask' => $f($sell1['price'] ?? 0),
      'bidQty' => (int)($buy1['quantity'] ?? 0), 'askQty' => (int)($sell1['quantity'] ?? 0),
      'oi' => $f($it['oi'] ?? 0),
      'vol' => $f($it['tradeVolume'] ?? ($it['volumeTradedToday'] ?? ($it['volume'] ?? 0))),
      'feedTime' => (string)($it['exchangeFeedTime'] ?? ($it['feedTime'] ?? ($it['quoteTime'] ?? ($it['lastTradeTime'] ?? '')))),
    ];
  };
  $rf = $fullQuote($sess, ['GOLD' => $goldC['token'], 'SILVER' => $silC['token']]);
  if ($rf['code'] === 401 || $rf['code'] === 400) {
    $sess2 = $login();
    if ($sess2) $rf = $fullQuote($sess2, ['GOLD' => $goldC['token'], 'SILVER' => $silC['token']]);
  }
  $fq = ['GOLD' => [], 'SILVER' => []];
  foreach ((is_array($rf['json']) ? ($rf['json']['data']['fetched'] ?? []) : []) as $it) {
    $tTok = (string)($it['symbolToken'] ?? '');
    if ($tTok === (string)$goldC['token']) $fq['GOLD'] = $pack($it);
    if ($tTok === (string)$silC['token']) $fq['SILVER'] = $pack($it);
  }
  $gq = $fq['GOLD'] + ['open' => 0, 'high' => 0, 'low' => 0, 'close' => 0, 'bid' => 0, 'ask' => 0, 'bidQty' => 0, 'askQty' => 0, 'oi' => 0, 'atp' => 0, 'vol' => 0, 'feedTime' => ''];
  $sq = $fq['SILVER'] + ['open' => 0, 'high' => 0, 'low' => 0, 'close' => 0, 'bid' => 0, 'ask' => 0, 'bidQty' => 0, 'askQty' => 0, 'oi' => 0, 'atp' => 0, 'vol' => 0, 'feedTime' => ''];
  $chg = static fn(float $ltp, float $close) => $close > 0 ? round($ltp - $close, 2) : 0;
  $pct = static fn(float $ltp, float $close) => $close > 0 ? round(($ltp - $close) / $close * 100, 2) : 0;

  if (!empty($db['angelSession']['lastError'])) {
    unset($db['angelSession']['lastError'], $db['angelSession']['errorAt'], $db['angelSession']['debug']);
  }
  // remember the working pair so the file-based fallback always has a token
  $db['angelTokens'] = [
    'gold' => [$goldC['exp'], $goldC['token'], $goldC['symbol']],
    'silver' => [$silC['exp'], $silC['token'], $silC['symbol']], 'at' => now_iso(),
  ];
  return [
    'goldPerG' => round($gold10g / 10, 2), 'silverPerG' => round($silverKg / 1000, 3),
    'goldLtp' => $gold10g, 'silverLtp' => $silverKg, 'at' => now_iso(),
    'goldToken' => $goldC['token'], 'silverToken' => $silC['token'],
    'goldSymbol' => $goldC['symbol'], 'silverSymbol' => $silC['symbol'],
    'goldOpen' => $gq['open'], 'goldHigh' => $gq['high'], 'goldLow' => $gq['low'], 'goldClose' => $gq['close'],
    'goldBid' => $gq['bid'], 'goldAsk' => $gq['ask'], 'goldBidQty' => $gq['bidQty'], 'goldAskQty' => $gq['askQty'],
    'goldOi' => $gq['oi'], 'goldAtp' => $gq['atp'], 'goldVol' => $gq['vol'], 'goldFeedTime' => $gq['feedTime'],
    'goldChg' => $chg($gold10g, $gq['close']), 'goldChgPct' => $pct($gold10g, $gq['close']),
    'silverOpen' => $sq['open'], 'silverHigh' => $sq['high'], 'silverLow' => $sq['low'], 'silverClose' => $sq['close'],
    'silverBid' => $sq['bid'], 'silverAsk' => $sq['ask'], 'silverBidQty' => $sq['bidQty'], 'silverAskQty' => $sq['askQty'],
    'silverOi' => $sq['oi'], 'silverAtp' => $sq['atp'], 'silverVol' => $sq['vol'], 'silverFeedTime' => $sq['feedTime'],
    'silverChg' => $chg($silverKg, $sq['close']), 'silverChgPct' => $pct($silverKg, $sq['close']),
    'fullQuote' => $rf['code'] === 200, 'autoTokens' => true];
}

/* v71 — build the rates_refresh mcx pack from a recent tick cache, so the
   10-minute refresh never repeats the Search-Scrip probe pipeline (which
   would collide with the 1 rps tick stream). Returns null when no fresh
   tick exists (caller then falls back to the full angel_ltp() pipeline). */
function angel_mcx_from_tick(array $db, int $maxAgeSec = 120): ?array {
  $cacheFile = $GLOBALS['ROOT'] . '/data/.angel-tick.json';
  if (!is_file($cacheFile)) return null;
  $t = json_decode((string)@file_get_contents($cacheFile), true);
  if (!is_array($t) || !empty($t['stale']) || (time() - filemtime($cacheFile)) > $maxAgeSec) return null;
  $g = $t['gold'] ?? null; $s = $t['silver'] ?? null;
  if (!is_array($g) || !is_array($s) || ($g['ltp'] ?? 0) <= 0 || ($s['ltp'] ?? 0) <= 0) return null;
  $pair = angel_locked_pair($db);
  $map = static function (array $q, string $m, string $tok) {
    $out = [];
    foreach (['ltp' => 'Ltp', 'bid' => 'Bid', 'ask' => 'Ask', 'open' => 'Open', 'high' => 'High',
              'low' => 'Low', 'close' => 'Close', 'chg' => 'Chg', 'chgPct' => 'ChgPct',
              'oi' => 'Oi', 'atp' => 'Atp', 'vol' => 'Vol'] as $k => $cap) {
      $out[$m . $cap] = (float)($q[$k] ?? 0);
    }
    $out[$m . 'BidQty'] = (int)($q['bidQty'] ?? 0);
    $out[$m . 'AskQty'] = (int)($q['askQty'] ?? 0);
    $out[$m . 'FeedTime'] = (string)($q['feedTime'] ?? '');
    $out[$m . 'Symbol'] = (string)($q['symbol'] ?? '');
    $out[$m . 'Token'] = $tok;
    return $out;
  };
  $out = array_merge(
    $map($g, 'gold', $pair['g'] ?? ''),
    $map($s, 'silver', $pair['s'] ?? '')
  );
  $out['goldPerG'] = round($out['goldLtp'] / 10, 2);
  $out['silverPerG'] = round($out['silverLtp'] / 1000, 3);
  $out['at'] = (string)($t['at'] ?? now_iso());
  $out['autoTokens'] = true;
  $out['fullQuote'] = true;
  return $out;
}

/* v90 — zero-cost LIVE quote for the STOREFRONT. Reads the shared tick
   snapshot the relay/1 s loop already maintains: no HTTP, no Angel quota,
   no db.json write. Freshness uses the payload microtimestamp (the relay
   pushes ~10 frames/s), so shopper prices can track the official MCX
   future in near real time instead of waiting for the ~10 min refresh. */
function live_tick_quote(array $db, float $maxAgeSec = 12.0): ?array {
  $cacheFile = $GLOBALS['ROOT'] . '/data/.angel-tick.json';
  if (!is_file($cacheFile)) return null;
  $t = json_decode((string)@file_get_contents($cacheFile), true);
  if (!is_array($t) || !empty($t['stale'])) return null;
  $g = $t['gold'] ?? null; $s = $t['silver'] ?? null;
  if (!is_array($g) || !is_array($s) || (float)($g['ltp'] ?? 0) <= 0 || (float)($s['ltp'] ?? 0) <= 0) return null;
  $ts = (float)($t['ts'] ?? 0);
  $age = $ts > 0 ? max(0.0, microtime(true) - $ts)
                 : max(0.0, microtime(true) - (float)@filemtime($cacheFile));
  if ($age > $maxAgeSec) return null;
  return [
    'goldPerG'    => round((float)$g['ltp'] / 10, 2),
    'silverPerG'  => round((float)$s['ltp'] / 1000, 3),
    'ageMs'       => (int)round($age * 1000),
    'at'          => (string)($t['at'] ?? now_iso()),
    'open'        => !empty($t['open']) && (float)($g['bid'] ?? 0) > 0 && (float)($g['ask'] ?? 0) > 0,
    'source'      => !empty($t['relay']) ? 'mcx-relay' : 'mcx-live',
    'servedFrom'  => (string)($t['servedFrom'] ?? ''),
    'goldChgPct'  => (float)($g['chgPct'] ?? 0),
    'silverChgPct' => (float)($s['chgPct'] ?? 0),
  ];
}
/* MCX bullion-futures session hint (exchange clock is IST, set globally).
   The tick snapshot remains the source of truth; this only labels the
   "market hours" chip. Mon–Fri 09:00–23:40 IST. */
function mcx_hours_open(): bool {
  $d = (int)date('N'); $hm = (int)date('Hi');
  return $d >= 1 && $d <= 5 && $hm >= 900 && $hm <= 2340;
}

/* v69 — per-second bullion tick. All viewers share ONE micro-cached exchange
   quote (flock-coalesced) so the board feels real-time while the account
   stays well inside Angel's quote rate limit (1 rps post-2024 change).
   Never writes db.json during normal ticking; on contract rollover or an
   expired session it bootstraps once through the full angel_ltp() pipeline. */
function angel_locked_pair(array $db): ?array {
  $m = $db['rates']['mcx'] ?? null;
  if (is_array($m) && !empty($m['goldToken']) && !empty($m['silverToken'])) {
    return ['g' => (string)$m['goldToken'], 's' => (string)$m['silverToken'],
      'gs' => (string)($m['goldSymbol'] ?? 'GOLD'), 'ss' => (string)($m['silverSymbol'] ?? 'SILVER')];
  }
  $t = $db['angelTokens'] ?? null;
  if (is_array($t) && !empty($t['gold'][1]) && !empty($t['silver'][1])) {
    return ['g' => (string)$t['gold'][1], 's' => (string)$t['silver'][1],
      'gs' => (string)($t['gold'][2] ?? 'GOLD'), 'ss' => (string)($t['silver'][2] ?? 'SILVER')];
  }
  return null;
}
function angel_tick_from_mcx(array $m): array {
  $norm = static function (string $metal, array $m) {
    $ltp = (float)($m[$metal . 'Ltp'] ?? 0);
    $close = (float)($m[$metal . 'Close'] ?? 0);
    return [
      'symbol' => (string)($m[$metal . 'Symbol'] ?? ''),
      'ltp' => $ltp, 'bid' => (float)($m[$metal . 'Bid'] ?? 0), 'ask' => (float)($m[$metal . 'Ask'] ?? 0),
      'bidQty' => (int)($m[$metal . 'BidQty'] ?? 0), 'askQty' => (int)($m[$metal . 'AskQty'] ?? 0),
      'open' => (float)($m[$metal . 'Open'] ?? 0), 'high' => (float)($m[$metal . 'High'] ?? 0),
      'low' => (float)($m[$metal . 'Low'] ?? 0), 'close' => $close,
      'oi' => (float)($m[$metal . 'Oi'] ?? 0), 'atp' => (float)($m[$metal . 'Atp'] ?? 0),
      'vol' => (float)($m[$metal . 'Vol'] ?? 0), 'feedTime' => (string)($m[$metal . 'FeedTime'] ?? ''),
      'chg' => (float)($m[$metal . 'Chg'] ?? ($close > 0 ? round($ltp - $close, 2) : 0)),
      'chgPct' => (float)($m[$metal . 'ChgPct'] ?? ($close > 0 ? round(($ltp - $close) / $close * 100, 2) : 0)),
    ];
  };
  $g = $norm('gold', $m); $s = $norm('silver', $m);
  return ['at' => (string)($m['at'] ?? now_iso()), 'source' => 'live-mcx',
    'open' => ($g['bid'] > 0 && $g['ask'] > 0 && $s['bid'] > 0 && $s['ask'] > 0),
    'gold' => $g, 'silver' => $s, 'stale' => false];
}
function angel_tick(array &$db): array {
  $cacheFile = $GLOBALS['ROOT'] . '/data/.angel-tick.json';
  $lockFile = $GLOBALS['ROOT'] . '/data/.angel-tick.lock';
  $bootFile = $GLOBALS['ROOT'] . '/data/.angel-tick.boot';
  $readCache = static function () use ($cacheFile): ?array {
    if (!is_file($cacheFile)) return null;
    $c = json_decode((string)@file_get_contents($cacheFile), true);
    return (is_array($c) && !empty($c['at'])) ? $c : null;
  };
  $staleOut = static function (?array $c, string $why, int $delayMs) use ($cacheFile) {
    if ($c) {
      $c['open'] = $c['open'] ?? false; $c['stale'] = true; $c['error'] = $why;
      $c['delayMs'] = $delayMs; $c['servedFrom'] = 'stale';
      // keep serving the last good numbers, but don't rewrite the good cache's age
      return $c;
    }
    return ['at' => now_iso(), 'source' => 'live-mcx', 'open' => false, 'stale' => true,
      'error' => $why, 'delayMs' => $delayMs, 'gold' => null, 'silver' => null];
  };
  // v77 — 1.0 s micro-cache; sub-second age from an in-payload timestamp
  // (filemtime has 1 s resolution, so the old 1.1 s gate actually served
  // stale for 2-3 s between real exchange fetches).
  // v78 — a push relay (cms/relay) rewrites this file ~10×/second straight
  // from the official SmartStream WebSocket; serve its snapshots for 2 s.
  $ageOf = static function (?array $c): float { return $c ? microtime(true) - (float)($c['ts'] ?? 0) : 9e9; };
  if (($c = $readCache())) {
    $age = $ageOf($c);
    if ((!empty($c['relay']) && $age < 2.0) || (empty($c['relay']) && $age < 1.0)) {
      $c['servedFrom'] = !empty($c['relay']) ? 'relay-cache' : 'cache';
      $c['ageMs'] = (int)($age * 1000);
      return $c;
    }
  }
  $fp = @fopen($lockFile, 'c');
  if ($fp) flock($fp, LOCK_EX);
  try {
    if (($c = $readCache())) {
      $age = $ageOf($c);
      if ((!empty($c['relay']) && $age < 2.0) || (empty($c['relay']) && $age < 1.0)) {
        $c['servedFrom'] = !empty($c['relay']) ? 'relay-cache' : 'cache';
        return $c;   // another viewer refreshed within this window
      }
    }
    // v78 — off-box push relay (relay runs on a free/cheap Node host, not
    // this shared box): pull its latest snapshot, then behave as if written
    // locally. The shared flock already coalesces this to one pull/refresh.
    $relayUrl = trim((string)($db['settings']['angelRelayUrl'] ?? ''));
    if ($relayUrl !== '' && !preg_match('#^https?://#i', $relayUrl)) $relayUrl = '';
    if ($relayUrl !== '') {
      $rKey = trim((string)($db['settings']['angelRelayKey'] ?? ''));
      $rch = curl_init(rtrim($relayUrl, '/') . '/tick');
      curl_setopt_array($rch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1, CURLOPT_CONNECTTIMEOUT => 1,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_HTTPHEADER => $rKey !== '' ? ['X-Relay-Key: ' . $rKey] : [],
      ]);
      $rj = json_decode((string)curl_exec($rch), true);
      $rCode = (int)curl_getinfo($rch, CURLINFO_RESPONSE_CODE);
      curl_close($rch);
      $relayOkNow = ($rCode === 200 && is_array($rj) && !empty($rj['gold']['ltp']) && !empty($rj['silver']['ltp']));
      // v179 — relay health for the health strip: a tiny side file, written
      // only on state change or a 5 min (ok) / 60 s (down) throttle — the
      // 1 s tick path must never hammer the disk.
      $rhFile = $GLOBALS['ROOT'] . '/data/.relay-health.json';
      $rhPrev = is_file($rhFile) ? (json_decode((string)@file_get_contents($rhFile), true) ?: null) : null;
      $rhThrottle = $relayOkNow ? 300 : 60;
      if (!$rhPrev || ($rhPrev['ok'] ?? null) !== $relayOkNow || (time() - (int)($rhPrev['atT'] ?? 0)) >= $rhThrottle) {
        @file_put_contents($rhFile, json_encode(['ok' => $relayOkNow, 'at' => now_iso(), 'atT' => time(),
          'error' => $relayOkNow ? '' : ('HTTP ' . $rCode)]), LOCK_EX);
      }
      if ($relayOkNow) {
        $rj['ts'] = microtime(true); $rj['relay'] = true; $rj['servedFrom'] = 'relay-http';
        @file_put_contents($cacheFile, json_encode($rj), LOCK_EX);
        return $rj;
      }
    }
    $s = $db['settings'];
    $apiKey = trim((string)($s['angelApiKey'] ?? ''));
    $pair = angel_locked_pair($db);
    $sess = is_array($db['angelSession'] ?? null) ? $db['angelSession'] : null;
    $baseHeaders = ['X-UserType' => 'USER', 'X-SourceID' => 'WEB', 'X-ClientLocalIP' => '127.0.0.1',
      'X-ClientPublicIP' => '127.0.0.1', 'X-MACAddress' => '00:00:00:00:00:00', 'X-PrivateKey' => $apiKey];
    $fullQuote = static function (array $sess, array $pair) use ($baseHeaders) {
      $h = $baseHeaders + ['Authorization' => 'Bearer ' . $sess['jwt'], 'X-FeedToken' => $sess['feed'] ?? ''];
      return angel_http('https://apiconnect.angelbroking.com/rest/secure/angelbroking/market/v1/quote/',
        'POST', ['mode' => 'FULL', 'exchangeTokens' => ['MCX' => [$pair['g'], $pair['s']]]], $h, 8);
    };
    /* v71 — the heavy bootstrap (login + Search Scrip probing + LTP probes)
       may run AT MOST once per 30 s; otherwise a rejected tick would storm
       Angel (searchScrip is itself 1 rps) and trip the account throttle. */
    $bootstrapAllowed = !is_file($bootFile) || (time() - (int)@filemtime($bootFile)) >= 30;
    $bootstrap = static function () use (&$db, $bootFile, $bootstrapAllowed): ?array {
      if (!$bootstrapAllowed) return null;
      @touch($bootFile);
      $m = angel_ltp($db);
      if (!$m) return null;
      // persist the full pack (bid/ask/H/L/chg + locked tokens) for later ticks
      $db['rates']['mcx'] = $m;
      try { db_save($GLOBALS['DB_FILE'], $db); } catch (Throwable $e) {}
      return angel_tick_from_mcx($m);
    };
    if (!$apiKey) return $staleOut($readCache(), 'Angel API key missing', 30000);
    if (!$pair || !$sess || empty($sess['jwt'])) {
      if (!$bootstrapAllowed) return $staleOut($readCache(), 'session warm-up in progress', 5000);
      $boot = $bootstrap();
      if ($boot) { $pair = angel_locked_pair($db); $sess = $db['angelSession'] ?? null; $boot['ts'] = microtime(true); @file_put_contents($cacheFile, json_encode($boot + ['servedFrom' => 'bootstrap']), LOCK_EX); return $boot; }
      return $staleOut($readCache(), 'feed offline — login/contract resolution failed', 10000);
    }
    $rf = $fullQuote($sess, $pair);
    $j = $rf['json'];
    $code = (int)$rf['code'];
    // session rejected → one re-login+reprobe (rate-limited by the 30 s gate)
    if ($code === 401 || $code === 400 || $code === 403 || $code === 429
        || (is_array($j) && empty($j['status']) && empty($j['data']))) {
      if ($code === 429 || $code === 403) return $staleOut($readCache(), 'Angel rate limit (HTTP ' . $code . ') — backing off', 5000);
      if (!$bootstrapAllowed) return $staleOut($readCache(), 'session expired — re-login queued', 5000);
      $boot = $bootstrap();
      if ($boot) { $pair = angel_locked_pair($db); $sess = $db['angelSession'] ?? null; $rf = $fullQuote($sess, $pair); $j = $rf['json']; $code = (int)$rf['code']; }
    }
    $fetched = (is_array($j) && is_array($j['data']['fetched'] ?? null)) ? $j['data']['fetched'] : [];
    $unfetched = (is_array($j) && is_array($j['data']['unfetched'] ?? null)) ? $j['data']['unfetched'] : [];
    $byTok = [];
    foreach ($fetched as $it) $byTok[(string)($it['symbolToken'] ?? '')] = $it;
    $pack = static function (?array $it, string $symbol) {
      if (!$it) return null;
      $depth = is_array($it['depth'] ?? null) ? $it['depth'] : [];
      $b1 = is_array($depth['buy'][0] ?? null) ? $depth['buy'][0] : [];
      $a1 = is_array($depth['sell'][0] ?? null) ? $depth['sell'][0] : [];
      $f = static fn($x) => (float)($x ?? 0);
      $ltp = $f($it['ltp'] ?? 0); $close = $f($it['close'] ?? 0);
      return ['symbol' => $symbol, 'ltp' => $ltp,
        'bid' => $f($b1['price'] ?? 0), 'ask' => $f($a1['price'] ?? 0),
        'bidQty' => (int)($b1['quantity'] ?? 0), 'askQty' => (int)($a1['quantity'] ?? 0),
        'open' => $f($it['open'] ?? 0), 'high' => $f($it['high'] ?? 0),
        'low' => $f($it['low'] ?? 0), 'close' => $close,
        'oi' => $f($it['oi'] ?? 0), 'atp' => $f($it['atp'] ?? ($it['averageTradePrice'] ?? 0)),
        'vol' => $f($it['tradeVolume'] ?? ($it['volumeTradedToday'] ?? ($it['volume'] ?? 0))),
        'feedTime' => (string)($it['exchangeFeedTime'] ?? ($it['feedTime'] ?? ($it['lastTradeTime'] ?? ''))),
        'chg' => $close > 0 ? round($ltp - $close, 2) : 0,
        'chgPct' => $close > 0 ? round(($ltp - $close) / $close * 100, 2) : 0];
    };
    $g = $pack($byTok[$pair['g']] ?? null, $pair['gs']);
    $sv = $pack($byTok[$pair['s']] ?? null, $pair['ss']);
    // contract rolled away (no LTP) → one rate-limited bootstrap through Search-Scrip probing
    if ((!$g || (float)$g['ltp'] <= 0) || (!$sv || (float)$sv['ltp'] <= 0)) {
      $why = 'no live quote (HTTP ' . $code . ')';
      if ($unfetched) {
        $msgs = array_map(static fn($u) => (string)($u['message'] ?? ($u['errorCode'] ?? 'token rejected')), array_slice($unfetched, 0, 2));
        if ($msgs) $why .= ' — ' . implode('; ', array_unique($msgs));
      }
      if ($bootstrapAllowed) {
        $boot = $bootstrap();
        if ($boot) { $boot['ts'] = microtime(true); $boot['servedFrom'] = 'bootstrap'; @file_put_contents($cacheFile, json_encode($boot), LOCK_EX); return $boot; }
      }
      return $staleOut($readCache(), $why, 8000);
    }
    $tick = ['at' => now_iso(), 'source' => 'live-mcx', 'http' => $code,
      'open' => ($g['bid'] > 0 && $g['ask'] > 0 && $sv['bid'] > 0 && $sv['ask'] > 0),
      'gold' => $g, 'silver' => $sv, 'stale' => false, 'error' => '', 'servedFrom' => 'fetch',
      'delayMs' => 800, 'ts' => microtime(true)];
    @file_put_contents($cacheFile, json_encode($tick), LOCK_EX);
    return $tick;
  } finally {
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
  }
}

/* v68/v72 — international spot OHLC with several independent providers so a
   single host blocking the datacenter IP can never blank the dollar cards:
   Yahoo COMEX futures (two mirrors); FX additionally falls back to Frankfurter
   (v107.3: Stooq's CSV quote service was retired by stooq - removed)
   (ECB data). Cached 10 min. Any failure leaves the previous cache intact. */
function intl_ohlc(array &$db): array {
  $c = $db['rates']['intlOhlc'] ?? null;
  if (is_array($c) && (time() - (int)($c['fetchedAt'] ?? 0)) < 600 && (time() - (int)($c['fetchedAt'] ?? 0)) >= 0) return $c;
  /* v107.3 - Yahoo retired the XAUUSD=X / XAGUSD=X spot symbols (the chart API
     answers Not Found for them, which is the 404 row owners saw). The COMEX
     futures symbols are the supported ones - verified live: GC=F / SI=F return
     regularMarketPrice plus day bands. Stooq's /q/l/ CSV service was retired by
     stooq itself (404 on every host and URL variant), so its fallback is gone. */
  $ySyms = ['gold' => 'GC=F', 'silver' => 'SI=F', 'inr' => 'INR=X'];
  $out = [];
  foreach ($ySyms as $k => $sym) {
    $meta = null;
    foreach (['query1.finance.yahoo.com', 'query2.finance.yahoo.com'] as $yh) {
      $j = fetch_url('https://' . $yh . '/v8/finance/chart/' . rawurlencode($sym) . '?range=1d&interval=5m', 5);
      $meta = is_array($j) ? ($j['chart']['result'][0]['meta'] ?? null) : null;
      if (is_array($meta) && (float)($meta['regularMarketPrice'] ?? 0) > 0) break;
    }
    if (is_array($meta) && (float)($meta['regularMarketPrice'] ?? 0) > 0) {
      $out[$k] = [
        'price' => (float)($meta['regularMarketPrice'] ?? 0),
        'high' => (float)($meta['regularMarketDayHigh'] ?? 0),
        'low' => (float)($meta['regularMarketDayLow'] ?? 0),
        'prev' => (float)($meta['chartPreviousClose'] ?? ($meta['previousClose'] ?? 0)),
        'src' => 'yahoo'];
    }
  }
  // FX extra mirror: ECB via Frankfurter (very datacenter-friendly)
  if (empty($out['inr']['price'])) {
    $ff = fetch_url('https://api.frankfurter.app/latest?from=USD&to=INR', 6);
    if (is_array($ff) && (float)($ff['rates']['INR'] ?? 0) > 0) {
      $out['inr'] = ['price' => (float)$ff['rates']['INR'], 'high' => 0, 'low' => 0, 'prev' => 0, 'src' => 'ecb'];
    }
  }
  if ($out) { $out['fetchedAt'] = time(); $db['rates']['intlOhlc'] = $out; return $out; }
  return is_array($c) ? $c : [];
}

/* v73 — parallel external probe. Returns [key => ['code','ms','body','err']]
   in roughly the slowest-response time, not the sum. Hosts that block the
   datacenter IP fail together instead of stacking six timeouts. */
function spot_probe_multi(array $urls, int $timeout = 5): array {
  if (!function_exists('curl_multi_init')) return [];
  $mh = curl_multi_init();
  $hs = [];
  foreach ($urls as $k => $u) {
    $ch = curl_init($u);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $timeout,
      CURLOPT_SSL_VERIFYPEER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2,
      CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Shivaa/1.0)',
      CURLOPT_HTTPHEADER => ['Accept: application/json,text/csv,*/*'],
      CURLOPT_ENCODING => '']);
    curl_multi_add_handle($mh, $ch);
    $hs[$k] = ['ch' => $ch, 't0' => microtime(true)];
  }
  $running = null;
  do { $st = curl_multi_exec($mh, $running);
    if ($running) curl_multi_select($mh, 0.5);
  } while ($running > 0 && $st === CURLM_OK);
  $out = [];
  foreach ($hs as $k => $h) {
    $body = (string)curl_multi_getcontent($h['ch']);
    $out[$k] = ['code' => (int)curl_getinfo($h['ch'], CURLINFO_RESPONSE_CODE),
      'ms' => round((microtime(true) - $h['t0']) * 1000),
      'body' => $body, 'err' => (string)curl_error($h['ch'])];
    curl_multi_remove_handle($mh, $h['ch']); curl_close($h['ch']);
  }
  curl_multi_close($mh);
  return $out;
}

/* v73 — single source of truth for international spot. Probes every provider
   in parallel and fills gold/silver/FX legs independently, so one blocked
   host can never blank the dollar cards. jsDelivr (a static CDN carrying the
   open currency dataset incl. XAU/XAG/INR) is the guaranteed-fill floor.
   Manual owner overrides win outright. v107.4: cached 30 s (was 10 min — the
   shop polls every 15 s, so the server cache must be shorter than the poll
   or prices move in stale ten-minute jumps). */
function spot_resolve(array &$db, bool $force = false): array {
  $cached = $db['rates']['spot'] ?? null;
  if (!$force && is_array($cached) && (time() - (int)($cached['fetchedAt'] ?? 0)) < 30) return $cached;
  $empty = static fn() => ['price' => 0.0, 'high' => 0.0, 'low' => 0.0, 'prev' => 0.0, 'pct' => 0.0, 'src' => ''];
  $legs = ['gold' => $empty(), 'silver' => $empty(), 'inr' => $empty()];
  $urls = [
    'jsd'      => 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json',
    'jsdFast'  => 'https://fastly.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json',
    'gxau'     => 'https://api.gold-api.com/price/XAU',
    'gxag'     => 'https://api.gold-api.com/price/XAG',
    'er'       => 'https://open.er-api.com/v6/latest/USD',
    'yGold'    => 'https://query1.finance.yahoo.com/v8/finance/chart/GC%3DF?range=1d&interval=5m',
    'ySilver'  => 'https://query1.finance.yahoo.com/v8/finance/chart/SI%3DF?range=1d&interval=5m',
    'yInr'     => 'https://query1.finance.yahoo.com/v8/finance/chart/INR%3DX?range=1d&interval=5m',
    'ffDev'    => 'https://api.frankfurter.dev/v1/latest?base=USD&symbols=INR',
    'ffApp'    => 'https://api.frankfurter.app/latest?from=USD&to=INR',
  ];
  $p = spot_probe_multi($urls, 5);
  $diag = [];
  foreach ($p as $k => $r) {
    $diag[$k] = ['code' => $r['code'], 'ms' => $r['ms'],
      'ok' => $r['code'] >= 200 && $r['code'] < 300 && $r['body'] !== '',
      'err' => $r['err'] ?: null,
      'sample' => substr(preg_replace('/\s+/', ' ', $r['body'] ?? ''), 0, 80)];
  }
  // rank tiers (v107.4): jsDelivr daily 1 · ECB 2 · exchange-rate 3 · Yahoo futures 3 · gold-api spot 4 · Yahoo INR 4
  $offer = static function (string $leg, float $price, string $src, int $rank, float $hi = 0, float $lo = 0, float $prev = 0) use (&$legs) {
    if ($price <= 0) return;
    if ($legs[$leg]['price'] > 0 && ($legs[$leg]['rank'] ?? 0) >= $rank) return;
    $legs[$leg] = ['price' => $price, 'high' => $hi ?: $price, 'low' => $lo ?: $price, 'prev' => $prev,
      'pct' => $prev > 0 ? round(($price - $prev) / $prev * 100, 2) : 0.0, 'src' => $src, 'rank' => $rank];
  };
  // jsDelivr currency dataset (static CDN, highest firewall compatibility):
  // values are units per USD, so XAU price/oz = 1/xau. Daily snapshot = floor.
  foreach (['jsd', 'jsdFast'] as $jk) {
    $j = isset($p[$jk]) ? json_decode($p[$jk]['body'], true) : null;
    $usd = is_array($j) ? ($j['usd'] ?? null) : null;
    if (is_array($usd)) {
      if (($v = (float)($usd['xau'] ?? 0)) > 0) $offer('gold', round(1 / $v, 2), 'jsDelivr', 1);
      if (($v = (float)($usd['xag'] ?? 0)) > 0) $offer('silver', round(1 / $v, 3), 'jsDelivr', 1);
      if (($v = (float)($usd['inr'] ?? 0)) > 0) $offer('inr', round($v, 2), 'jsDelivr', 1);
    }
  }
  foreach (['ffDev', 'ffApp'] as $jk) {
    $j = isset($p[$jk]) ? json_decode($p[$jk]['body'], true) : null;
    if (is_array($j) && (float)($j['rates']['INR'] ?? 0) > 0) $offer('inr', (float)$j['rates']['INR'], 'ECB', 2);
  }
  if (isset($p['er'])) { $j = json_decode($p['er']['body'], true); if (is_array($j) && (float)($j['rates']['INR'] ?? 0) > 0) $offer('inr', (float)$j['rates']['INR'], 'exchangerate', 3); }
  foreach (['gxau' => 'gold', 'gxag' => 'silver'] as $jk => $leg) {
    $j = isset($p[$jk]) ? json_decode($p[$jk]['body'], true) : null;
    if (is_array($j) && (float)($j['price'] ?? 0) > 0) $offer($leg, (float)$j['price'], 'gold-api', 4);   // v107.4 — true spot outranks futures premium for metals
  }
  foreach (['yGold' => 'gold', 'ySilver' => 'silver', 'yInr' => 'inr'] as $jk => $leg) {
    $j = isset($p[$jk]) ? json_decode($p[$jk]['body'], true) : null;
    $m = is_array($j) ? ($j['chart']['result'][0]['meta'] ?? null) : null;
    if (is_array($m) && (float)($m['regularMarketPrice'] ?? 0) > 0) {
      // v107.4 — Yahoo GC=F/SI=F are FUTURES (small premium over spot): backup
      // tier 3 for metals so gold-api spot stays the consistent winner; INR=X
      // is genuine live FX and keeps top tier 4.
      $rank = $leg === 'inr' ? 4 : 3;
      if ($legs[$leg]['price'] > 0 && ($legs[$leg]['rank'] ?? 0) >= $rank) continue;
      $pv = (float)($m['chartPreviousClose'] ?? ($m['previousClose'] ?? 0));
      $price = (float)$m['regularMarketPrice'];
      $legs[$leg] = ['price' => $price,
        'high' => (float)($m['regularMarketDayHigh'] ?? 0) ?: $price,
        'low' => (float)($m['regularMarketDayLow'] ?? 0) ?: $price,
        'prev' => $pv,
        'pct' => $pv > 0 ? round(($price - $pv) / $pv * 100, 2) : 0.0, 'src' => 'yahoo', 'rank' => $rank];
    }
  }
  // manual owner overrides (absolute priority)
  $st = $db['settings'] ?? [];
  foreach (['gold' => 'manualXauUsd', 'silver' => 'manualXagUsd', 'inr' => 'manualUsdInr'] as $leg => $sk) {
    if ((float)($st[$sk] ?? 0) > 0) $legs[$leg] = ['price' => (float)$st[$sk], 'high' => 0, 'low' => 0, 'prev' => 0, 'pct' => 0, 'src' => 'manual', 'rank' => 9];
  }
  $out = array_merge($legs, ['fetchedAt' => time(), 'diag' => $diag]);
  $db['rates']['spot'] = $out;
  // keep the legacy intlOhlc cache in the same shape
  $db['rates']['intlOhlc'] = [
    'gold' => ['price' => $legs['gold']['price'], 'high' => $legs['gold']['high'], 'low' => $legs['gold']['low'], 'prev' => $legs['gold']['prev'], 'src' => $legs['gold']['src']],
    'silver' => ['price' => $legs['silver']['price'], 'high' => $legs['silver']['high'], 'low' => $legs['silver']['low'], 'prev' => $legs['silver']['prev'], 'src' => $legs['silver']['src']],
    'inr' => ['price' => $legs['inr']['price'], 'high' => $legs['inr']['high'], 'low' => $legs['inr']['low'], 'prev' => $legs['inr']['prev'], 'src' => $legs['inr']['src']],
    'fetchedAt' => time()];
  return $out;
}

/* v74–v77 — LIVE international spot, micro-cached 1.0 s (v75: 6 s → 2.5 s;
   v76: 2.5 s → 1.5 s + non-blocking lock; v77: 1.5 s → 1.0 s with sub-second
   in-payload timestamps and a two-tier probe). v107.4 retuned the tiers: the
   fast lane is gold-api true spot XAU/XAG + Yahoo INR (3 requests, all
   verified green on the live host); the wide fan (Yahoo COMEX futures
   GC=F/SI=F mirrors, INR query1, jsDelivr daily floor) fires only into legs
   the fast lane missed, so provider load stays ~3 requests/refresh at a 1 s
   cadence and the board never hops between price bases. Below that it walks
   the 30-second resolver cache, manual owner overrides, and finally the
   MCX-implied value. Owner fine-tune offsets (spotXauAdj / spotXagAdj /
   spotInrAdj, in the quoted unit) are added last so the board can match the
   reference feed exactly. */
const SPOT_TICK_TTL = 1.0;
function spot_tick(array &$db, ?array $mcxTick = null): array {
  $cacheFile = $GLOBALS['ROOT'] . '/data/.spot-tick.json';
  $lockFile = $GLOBALS['ROOT'] . '/data/.spot-tick.lock';
  $read = static function () use ($cacheFile): ?array {
    if (!is_file($cacheFile)) return null;
    $c = json_decode((string)@file_get_contents($cacheFile), true);
    return (is_array($c) && !empty($c['at'])) ? $c : null;
  };
  // v77 — sub-second age from an in-payload timestamp (filemtime() only has
  // 1-second resolution, which made sub-2-second TTLs meaningless).
  $fresh = static function () use ($read, $cacheFile): ?array {
    $c = $read();
    if (!$c) return null;
    $age = microtime(true) - (float)($c['_ts'] ?? @filemtime($cacheFile));
    return $age < SPOT_TICK_TTL ? $c : null;
  };
  if (($c = $fresh())) { $c['servedFrom'] = 'cache'; unset($c['_ts']); return $c; }
  $fp = @fopen($lockFile, 'c');
  // v76 — non-blocking: another viewer refreshing? serve the last value now.
  if ($fp && !flock($fp, LOCK_EX | LOCK_NB)) {
    if (($c = $fresh())) { $c['servedFrom'] = 'cache-busy'; unset($c['_ts']); fclose($fp); return $c; }
    flock($fp, LOCK_EX);   // cold cache only: wait for the first refresh
  }
  try {
    if (($c = $fresh())) { $c['servedFrom'] = 'cache'; unset($c['_ts']); return $c; }
    /* v107.4 — the old fast lane probed XAUUSD=X / XAGUSD=X, which Yahoo
       retired (Not Found), so EVERY tick fell through to the wide fan and the
       board flip-flopped between sources quoting different prices (spot vs
       daily snapshot vs futures premium) — the "sometimes up, sometimes down"
       symptom. Fast lane is now only feeds verified green on the live host:
       gold-api true spot + Yahoo INR. Stooq removed (service retired). */
    $urls = [
      'gg' => 'https://api.gold-api.com/price/XAU',
      'gs' => 'https://api.gold-api.com/price/XAG',
      'yi' => 'https://query1.finance.yahoo.com/v8/finance/chart/INR%3DX?range=1d&interval=1m',
      'yi2' => 'https://query2.finance.yahoo.com/v8/finance/chart/INR%3DX?range=1d&interval=1m',
      'yg' => 'https://query1.finance.yahoo.com/v8/finance/chart/GC%3DF?range=1d&interval=1m',
      'yg2' => 'https://query2.finance.yahoo.com/v8/finance/chart/GC%3DF?range=1d&interval=1m',
      'ys' => 'https://query1.finance.yahoo.com/v8/finance/chart/SI%3DF?range=1d&interval=1m',
      'ys2' => 'https://query2.finance.yahoo.com/v8/finance/chart/SI%3DF?range=1d&interval=1m',
      'jsd' => 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json',
    ];
    $blank = static fn() => ['price' => 0, 'high' => 0, 'low' => 0, 'prev' => 0, 'pct' => 0, 'src' => ''];
    $legs = ['gold' => $blank(), 'silver' => $blank(), 'inr' => $blank()];
    $fill = static function (string $leg, float $price, string $src, int $rank, float $hi = 0, float $lo = 0, float $prev = 0) use (&$legs) {
      if ($price <= 0) return;
      if ($legs[$leg]['price'] > 0 && ($legs[$leg]['rank'] ?? 0) >= $rank) return;
      $legs[$leg] = ['price' => $price, 'high' => $hi ?: $price, 'low' => $lo ?: $price, 'prev' => $prev,
        'pct' => $prev > 0 ? round(($price - $prev) / $prev * 100, 2) : 0, 'src' => $src, 'rank' => $rank];
    };
    // v107.4 fast lane — ONE parallel 3-request call: gold-api spot XAU/XAG
    // (true $/oz market price, no futures premium) + Yahoo INR query2.
    $p = spot_probe_multi(['gg' => $urls['gg'], 'gs' => $urls['gs'], 'yi2' => $urls['yi2']], 2);
    foreach (['gg' => 'gold', 'gs' => 'silver'] as $jk => $leg) {
      $j = isset($p[$jk]) ? json_decode($p[$jk]['body'], true) : null;
      if (is_array($j) && (float)($j['price'] ?? 0) > 0) $fill($leg, (float)$j['price'], 'gold-api live', 1);
    }
    $j = isset($p['yi2']) ? json_decode($p['yi2']['body'], true) : null;
    $m = is_array($j) ? ($j['chart']['result'][0]['meta'] ?? null) : null;
    if (is_array($m) && (float)($m['regularMarketPrice'] ?? 0) > 0) {
      $price = (float)$m['regularMarketPrice']; $pv = (float)($m['chartPreviousClose'] ?? ($m['previousClose'] ?? 0));
      $fill('inr', $price, 'Yahoo live', 1,
        (float)($m['regularMarketDayHigh'] ?? 0), (float)($m['regularMarketDayLow'] ?? 0), $pv);
    }
    if ($legs['gold']['price'] <= 0 || $legs['silver']['price'] <= 0 || $legs['inr']['price'] <= 0) {
      $fb = ['yg' => $urls['yg'], 'yg2' => $urls['yg2'], 'ys' => $urls['ys'], 'ys2' => $urls['ys2'],
        'yi' => $urls['yi'], 'jsd' => $urls['jsd']];
      $p = array_merge(spot_probe_multi($fb, 2), $p);
      // COMEX futures (GC=F/SI=F) carry a small premium over spot — backup
      // tier only, and ONLY into legs the fast lane left empty so the board
      // never hops between two price bases within one session.
      foreach (['yg' => 'gold', 'yg2' => 'gold', 'ys' => 'silver', 'ys2' => 'silver', 'yi' => 'inr'] as $jk => $leg) {
        if ($legs[$leg]['price'] > 0) continue;
        $j = isset($p[$jk]) ? json_decode($p[$jk]['body'], true) : null;
        $m = is_array($j) ? ($j['chart']['result'][0]['meta'] ?? null) : null;
        if (is_array($m) && (float)($m['regularMarketPrice'] ?? 0) > 0) {
          $price = (float)$m['regularMarketPrice']; $pv = (float)($m['chartPreviousClose'] ?? ($m['previousClose'] ?? 0));
          $fill($leg, $price, 'Yahoo futures', 2,
            (float)($m['regularMarketDayHigh'] ?? 0), (float)($m['regularMarketDayLow'] ?? 0), $pv);
        }
      }
      // jsDelivr daily snapshot — last-resort floor so a leg is never blank.
      $j = isset($p['jsd']) ? json_decode($p['jsd']['body'], true) : null;
      $usd = is_array($j) ? ($j['usd'] ?? null) : null;
      if (is_array($usd)) {
        if ($legs['gold']['price'] <= 0 && ($v = (float)($usd['xau'] ?? 0)) > 0) $fill('gold', round(1 / $v, 2), 'jsDelivr floor', 5);
        if ($legs['silver']['price'] <= 0 && ($v = (float)($usd['xag'] ?? 0)) > 0) $fill('silver', round(1 / $v, 3), 'jsDelivr floor', 5);
        if ($legs['inr']['price'] <= 0 && ($v = (float)($usd['inr'] ?? 0)) > 0) $fill('inr', round($v, 2), 'jsDelivr floor', 5);
      }
    }
    // walk fallbacks: 10-min resolver cache → manual override → MCX implied
    $deep = is_array($db['rates']['spot'] ?? null) ? $db['rates']['spot'] : [];
    $manual = ['gold' => (float)($db['settings']['manualXauUsd'] ?? 0),
      'silver' => (float)($db['settings']['manualXagUsd'] ?? 0),
      'inr' => (float)($db['settings']['manualUsdInr'] ?? 0)];
    foreach (['gold', 'silver', 'inr'] as $leg) {
      if ($legs[$leg]['price'] <= 0 && (float)($deep[$leg]['price'] ?? 0) > 0) {
        $d = $deep[$leg];
        $legs[$leg] = ['price' => (float)$d['price'], 'high' => (float)($d['high'] ?? 0) ?: (float)$d['price'],
          'low' => (float)($d['low'] ?? 0) ?: (float)$d['price'], 'prev' => (float)($d['prev'] ?? 0),
          'pct' => (float)($d['pct'] ?? 0), 'src' => $d['src'] ?? 'cache', 'rank' => 5];
      }
    }
    $fx = $legs['inr']['price'] ?: $manual['inr'] ?: (float)($db['rates']['last']['usdInr'] ?? 95.5);
    $gImp = (float)($db['settings']['spotImpliedGoldFactor'] ?? 1.1371);
    $sImp = (float)($db['settings']['spotImpliedSilverFactor'] ?? 1.1838);
    if ($legs['gold']['price'] <= 0 && $mcxTick && ($mcxTick['gold']['ltp'] ?? 0) > 0 && $fx > 0) {
      $legs['gold'] = ['price' => round((float)$mcxTick['gold']['ltp'] / 10 * OZ / $fx / $gImp, 2),
        'high' => 0, 'low' => 0, 'prev' => 0, 'pct' => 0, 'src' => 'MCX ~impl', 'rank' => 6];
    }
    if ($legs['silver']['price'] <= 0 && $mcxTick && ($mcxTick['silver']['ltp'] ?? 0) > 0 && $fx > 0) {
      $legs['silver'] = ['price' => round((float)$mcxTick['silver']['ltp'] / 1000 * OZ / $fx / $sImp, 3),
        'high' => 0, 'low' => 0, 'prev' => 0, 'pct' => 0, 'src' => 'MCX ~impl', 'rank' => 6];
    }
    foreach (['gold', 'silver', 'inr'] as $leg) {
      if ($legs[$leg]['price'] <= 0 && $manual[$leg] > 0) {
        $legs[$leg] = array_merge($legs[$leg], ['price' => $manual[$leg], 'src' => 'manual', 'rank' => 9]);
      }
    }
    // owner fine-tune offsets (quoted units: $/oz gold, $/oz silver, ₹ per USD)
    $adj = ['gold' => (float)($db['settings']['spotXauAdj'] ?? 0),
      'silver' => (float)($db['settings']['spotXagAdj'] ?? 0),
      'inr' => (float)($db['settings']['spotInrAdj'] ?? 0)];
    foreach ($adj as $leg => $a) {
      if ($legs[$leg]['price'] > 0 && $a != 0.0) {
        $legs[$leg]['price'] = round($legs[$leg]['price'] + $a, $leg === 'silver' ? 3 : 2);
        $legs[$leg]['src'] .= ' adj';
      }
    }
    unset($legs['gold']['rank'], $legs['silver']['rank'], $legs['inr']['rank']);
    $out = ['at' => now_iso(), 'gold' => $legs['gold'], 'silver' => $legs['silver'], 'inr' => $legs['inr'],
      'ratio' => $legs['silver']['price'] > 0 ? round($legs['gold']['price'] / $legs['silver']['price'], 1) : 0];
    $out['_ts'] = microtime(true);
    @file_put_contents($cacheFile, json_encode($out), LOCK_EX);
    unset($out['_ts']);
    return $out;
  } finally {
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
  }
}

/* ───────── rate engine (identical math to Node) ───────── */
const PURITY_22 = 0.9167, PURITY_18 = 0.75, OZ = 31.1034768;
const BASE_GOLD = 11850.0, BASE_SILVER = 168.0;

/* v179 — the MCX-over-spot premium (import duty + market premium),
   auto-learned. While the official MCX future and the international spot
   are BOTH live, the live ratio (MCX ₹/g ÷ spot ₹/g) is recorded — a
   rolling window of the last 200 samples. This is the same quantity the
   owner-tunable settings factors spotImplied*Factor already carry (they
   were used only MCX→USD until now); learning it from live data means the
   fallback below stays honest as duties or the market structure drift. */
function premium_calibrate(array &$db, array $mcx, float $gUsd, float $sUsd, float $inr): void {
  if ($inr <= 0) return;
  $gSpot = ($gUsd * $inr) / OZ; $sSpot = ($sUsd * $inr) / OZ;
  $gM = (float)($mcx['goldPerG'] ?? 0); $sM = (float)($mcx['silverPerG'] ?? 0);
  $entry = ['at' => time()];
  if ($gSpot > 0 && $gM > 0) $entry['gold'] = $gM / $gSpot;
  if ($sSpot > 0 && $sM > 0) $entry['silver'] = $sM / $sSpot;
  if (!isset($entry['gold']) && !isset($entry['silver'])) return;
  $cal = is_array($db['rates']['premiumCalib'] ?? null) ? $db['rates']['premiumCalib'] : [];
  $cal[] = $entry;
  $db['rates']['premiumCalib'] = array_slice($cal, -200);
}
/* v179 — the factor the fallback uses: the median of the recent sane
   calibrated samples (< 7 days old, 0.9–1.5) when any exist, otherwise the
   owner's settings factor. Returns [factor, origin]. */
function premium_factor_for(array $db, string $metal): array {
  $cutoff = time() - 7 * 86400;
  $cal = is_array($db['rates']['premiumCalib'] ?? null) ? $db['rates']['premiumCalib'] : [];
  $vals = [];
  foreach ($cal as $e) {
    if (is_array($e) && (int)($e['at'] ?? 0) >= $cutoff && isset($e[$metal])) {
      $v = (float)$e[$metal];
      if ($v >= 0.9 && $v <= 1.5) $vals[] = $v;
    }
  }
  if ($vals) {
    $vals = array_slice($vals, -60);
    sort($vals);
    return [ (float)$vals[intdiv(count($vals), 2)], 'calibrated' ];
  }
  $key = $metal === 'gold' ? 'spotImpliedGoldFactor' : 'spotImpliedSilverFactor';
  $def = $metal === 'gold' ? 1.1371 : 1.1838;
  return [ (float)($db['settings'][$key] ?? $def), 'settings' ];
}
/* v179 — one honest glance at the whole bullion pipeline (storefront
   /api/rates payload + the admin health strip). Reads only — never writes.
   'ok' = official MCX live · 'degraded' = spot + calibrated premium
   estimate (MCX down) or spot-only live · 'down' = neither. */
function rates_health(array $db): array {
  $last = is_array($db['rates']['last'] ?? null) ? $db['rates']['last'] : [];
  $lg = is_array($db['rates']['mcxLastGood'] ?? null) ? $db['rates']['mcxLastGood'] : [];
  $sess = is_array($db['angelSession'] ?? null) ? $db['angelSession'] : [];
  $relayOk = null; $relayAge = null; $served = null;
  $tf = $GLOBALS['ROOT'] . '/data/.angel-tick.json';
  if (is_file($tf)) {
    $t = json_decode((string)@file_get_contents($tf), true);
    if (is_array($t)) {
      $ts = (float)($t['ts'] ?? 0);
      $relayAge = $ts > 0 ? max(0.0, microtime(true) - $ts) : max(0.0, microtime(true) - (float)@filemtime($tf));
      $relayOk = !empty($t['relay']); $served = (string)($t['servedFrom'] ?? '');
    }
  }
  $rhFile = $GLOBALS['ROOT'] . '/data/.relay-health.json';
  $rh = is_file($rhFile) ? (json_decode((string)@file_get_contents($rhFile), true) ?: null) : null;
  $spotAge = (!empty($last['t'])) ? max(0, time() - strtotime((string)$last['t'])) : null;
  $cal = is_array($db['rates']['premiumCalib'] ?? null) ? $db['rates']['premiumCalib'] : [];
  $calLast = $cal ? end($cal) : null;
  $pg = premium_factor_for($db, 'gold'); $ps = premium_factor_for($db, 'silver');
  $src = (string)($last['source'] ?? 'unavailable');
  $overall = ($src === 'live-mcx') ? 'ok' : (!empty($last['premiumEst']) || $src === 'live' ? 'degraded' : 'down');
  return [
    'overall' => $overall,
    'mcx' => ['live' => $src === 'live-mcx', 'source' => $src,
      'lastGoodAt' => (string)($lg['at'] ?? ''), 'lastGoodGoldPerG' => (float)($lg['goldPerG'] ?? 0),
      'lastGoodSilverPerG' => (float)($lg['silverPerG'] ?? 0),
      'goldSymbol' => (string)($lg['goldSymbol'] ?? ''), 'silverSymbol' => (string)($lg['silverSymbol'] ?? '')],
    'tick' => ['relayFresh' => $relayOk === true && $relayAge !== null && $relayAge < 2.0,
      'relay' => $relayOk, 'ageSec' => $relayAge === null ? null : round($relayAge, 1), 'servedFrom' => $served],
    'relay' => is_array($rh) ? ['ok' => (bool)($rh['ok'] ?? false), 'at' => (string)($rh['at'] ?? ''), 'error' => (string)($rh['error'] ?? '')] : null,
    'angel' => ['configured' => !empty($db['settings']['angelEnabled'])
      && trim((string)($db['settings']['angelApiKey'] ?? '')) !== ''
      && trim((string)($db['settings']['angelClient'] ?? '')) !== ''
      && trim((string)($db['settings']['angelMpin'] ?? '')) !== ''
      && trim((string)($db['settings']['angelTotpSecret'] ?? '')) !== '',
      'lastError' => (string)($sess['lastError'] ?? ''), 'errorAt' => (string)($sess['errorAt'] ?? '')],
    'spot' => ['src' => (array)($last['spotSrc'] ?? []), 'ageSec' => $spotAge],
    'premium' => ['gold' => ['factor' => $pg[0], 'origin' => $pg[1]],
                  'silver' => ['factor' => $ps[0], 'origin' => $ps[1]],
                  'samples' => count($cal), 'lastAt' => is_array($calLast) ? (int)($calLast['at'] ?? 0) : 0],
  ];
}

function rates_refresh(array &$db): array {
  $last = $db['rates']['last'] ?? null;
  $gold24 = $last['gold24'] ?? 0;
  $silver = $last['silver'] ?? 0;
  $source = 'unavailable';
  // v73 — one parallel resolver across all providers (gold/silver/FX)
  $spot = spot_resolve($db);
  $gLeg = $spot['gold']; $sLeg = $spot['silver']; $fxLeg = $spot['inr'];
  $gUsd = (float)$gLeg['price']; $sUsd = (float)$sLeg['price']; $inr = (float)$fxLeg['price'];
  $usdGold = $gUsd; $usdSilver = $sUsd;
  $spotSrc = ['gold' => $gLeg['src'], 'silver' => $sLeg['src'], 'fx' => $fxLeg['src']];
  $liveLegs = 0;
  if ($gUsd > 0 && $inr > 0) { $gold24 = ($gUsd * $inr) / OZ; $liveLegs++; }
  if ($sUsd > 0 && $inr > 0) { $silver = ($sUsd * $inr) / OZ; $liveLegs++; }
  // Keep each available live leg, hold a missing leg at its last known value.
  // Random jitter is not market data, and must never become a customer quote.
  $source = $liveLegs === 2 ? 'live' : ($liveLegs > 0 ? 'partial' : (($gold24 > 0 || $silver > 0) ? 'cached' : 'unavailable'));
  if ($inr <= 0) $inr = (float)($last['usdInr'] ?? ($db['settings']['manualUsdInr'] ?? ($db['settings']['usdInr'] ?? 95.5)));
  $gUsdHi = (float)$gLeg['high'] ?: $gUsd; $gUsdLo = (float)$gLeg['low'] ?: $gUsd;
  $sUsdHi = (float)$sLeg['high'] ?: $sUsd; $sUsdLo = (float)$sLeg['low'] ?: $sUsd;
  $fxHi = (float)$fxLeg['high'] ?: $inr; $fxLo = (float)$fxLeg['low'] ?: $inr;
  $gUsdPct = (float)$gLeg['pct']; $sUsdPct = (float)$sLeg['pct']; $fxPct = (float)$fxLeg['pct'];
  $spotImplied = false;
  /* v61 — official MCX futures (Angel One SmartAPI) override when configured.
     MCX GOLD LTP is quoted per 10 g of 995-fine; SILVER per kg. Fully
     automatic TOTP login; failures fall back to the international feed above. */
  $sess0 = $db['angelSession'] ?? null;
  $errTick = is_array($sess0) ? strtotime((string)($sess0['errorAt'] ?? '')) : false;
  $cooling = $errTick ? (time() - $errTick < 600) : false;
  $mcx = null;
  $premiumEst = null;   // v179 — the premium applied by the fallback, for honesty
  if (!$cooling) {
    // v71 — reuse the live 1-second tick stream; only run the full probe
    // pipeline when no fresh tick is available (first boot / after outage)
    $mcx = angel_mcx_from_tick($db) ?: angel_ltp($db);
    if ($mcx) {
      $gold24 = $mcx['goldPerG'];
      $silver = $mcx['silverPerG'];
      $source = 'live-mcx';
      $db['rates']['mcx'] = $mcx;
      // v179 — persist the last official pack: the health strip and the
      // admin always know the last true MCX price and exactly when.
      $db['rates']['mcxLastGood'] = ['at' => now_iso(), 'goldPerG' => (float)$mcx['goldPerG'],
        'silverPerG' => (float)$mcx['silverPerG'], 'goldSymbol' => (string)($mcx['goldSymbol'] ?? ''),
        'silverSymbol' => (string)($mcx['silverSymbol'] ?? '')];
      // v179 — auto-calibrate the MCX-over-spot premium while both are live.
      if ($gUsd > 0 && $sUsd > 0 && $inr > 0) premium_calibrate($db, $mcx, $gUsd, $sUsd, $inr);
      // v73 — if international providers were unreachable, the dollar cards
      // still render: derive LBMA-equivalent spot from the live future.
      if ($usdGold <= 0 || $usdSilver <= 0) {
        $gImp = (float)($db['settings']['spotImpliedGoldFactor'] ?? 1.1371);
        $sImp = (float)($db['settings']['spotImpliedSilverFactor'] ?? 1.1838);
        if ($usdGold <= 0) $usdGold = round($mcx['goldPerG'] * OZ / max(1, $inr) / $gImp, 2);
        if ($usdSilver <= 0) $usdSilver = round($mcx['silverPerG'] * OZ / max(1, $inr) / $sImp, 3);
        if (!$gUsd) { $gUsd = $usdGold; $gUsdHi = $gUsdLo = $gUsd; $spotSrc['gold'] = 'mcx-implied'; }
        if (!$sUsd) { $sUsd = $usdSilver; $sUsdHi = $sUsdLo = $sUsd; $spotSrc['silver'] = 'mcx-implied'; }
        $spotImplied = true;
      }
    }
  }
  /* v179 — the permanent fallback. MCX down (relay dead, Angel unconfigured
     or failing, session cooling): price from spot × the calibrated
     MCX-over-spot premium — duty + market premium, auto-learned while the
     two feeds were both alive. The quote stays ≈ market with nobody
     touching a rate; the honest 'mcx-est' label is visible to the owner,
     the admin health strip and (via rtgs_strip/bullion_anchors) every B2B
     RTGS line, which derive from this same anchor. */
  if (!$mcx && $inr > 0) {
    $pgF = premium_factor_for($db, 'gold'); $psF = premium_factor_for($db, 'silver');
    $applied = false;
    if ($gUsd > 0 && $pgF[0] > 0) { $gold24 = ($gUsd * $inr) / OZ * $pgF[0]; $applied = true; }
    if ($sUsd > 0 && $psF[0] > 0) { $silver = ($sUsd * $inr) / OZ * $psF[0]; $applied = true; }
    if ($applied) {
      $source = ($liveLegs >= 2) ? 'mcx-est' : 'mcx-est(partial)';
      $premiumEst = ['gold' => ['factor' => $pgF[0], 'origin' => $pgF[1]],
                     'silver' => ['factor' => $psF[0], 'origin' => $psF[1]]];
    }
  }
  $stamp = [
    't' => now_iso(),
    'gold24' => (int)round($gold24),
    'gold22' => (int)round($gold24 * PURITY_22),
    'gold18' => (int)round($gold24 * PURITY_18),
    'silver' => round($silver, 1),
    'usdGold' => round($usdGold, 2),
    'usdSilver' => round($usdSilver, 3),
    'usdInr' => round((float)($inr ?? $db['settings']['manualUsdInr'] ?? ($db['settings']['usdInr'] ?? 95.5)), 2),
    'usdGoldHigh' => round($gUsdHi, 2), 'usdGoldLow' => round($gUsdLo, 2), 'usdGoldPct' => $gUsdPct,
    'usdSilverHigh' => round($sUsdHi, 3), 'usdSilverLow' => round($sUsdLo, 3), 'usdSilverPct' => $sUsdPct,
    'usdInrHigh' => round($fxHi, 3), 'usdInrLow' => round($fxLo, 3), 'usdInrPct' => $fxPct,
    'spotSrc' => $spotSrc,
    'spotKind' => $spotImplied ? 'mcx-implied' : ($premiumEst ? 'mcx-est' : ($liveLegs >= 2 ? 'live' : 'partial')),
    'source' => $source,
    'premiumEst' => $premiumEst,
    'quotedAt' => in_array($source, ['live', 'live-mcx', 'mcx-est', 'mcx-est(partial)'], true) ? now_iso() : ($last['quotedAt'] ?? $last['t'] ?? null),
  ];
  $db['rates']['last'] = $stamp;
  $db['rates']['history'][] = $stamp;
  if (count($db['rates']['history']) > 720) $db['rates']['history'] = array_slice($db['rates']['history'], -720);
  return $stamp;
}
function rates_stale(array $db): bool {
  $t = $db['rates']['last']['t'] ?? null;
  if (!$t) return true;
  return (time() - strtotime($t)) > 11 * 60;
}
/* ─── v119 · Task-2 owner decision (LOCKED) ──────────────────────────────
   The 22K retail premium is its own explicit number — ₹398/g on the
   desk-physical basis. It rides the SAME anchor as every other line, so
   `jaipur.gold22` is always round(anchorLevel.goldPerG × 0.9167) + 398.
   The 24K/18K lines keep `jaipurPremium` untouched, and an admin override
   still wins over everything. */
function gold22_premium(array $db): int {
  $v = $db['settings']['gold22Premium'] ?? 398;
  return is_numeric($v) ? (int)round((float)$v) : 398;
}
/* ─── v156 · owner decision (2026-09-19, LOCKED) ─────────────────────────
   The 24K retail premium is now its own explicit number too — ₹398/g, the
   SAME figure the 22K line carries ("add the same premium as the 22 karat",
   owner chose: same total, ₹398/g, replacing the old ₹55 on the 24K line).
   It rides the SAME anchor as every other line, so `jaipur.gold24` is
   always round(anchorLevel.goldPerG) + 398. The legacy `jaipurPremium` (₹55)
   no longer touches 24K — it only feeds the 18K line (×0.75), and an admin
   rate override still wins over everything. B2C only: the B2B bullion desk
   prices off the raw anchor (bullion_rows/rtgs_strip) and is untouched. */
function gold24_premium(array $db): int {
  $v = $db['settings']['gold24Premium'] ?? 398;
  return is_numeric($v) ? (int)round((float)$v) : 398;
}
/* v119 — one derivation for the whole shop: anchor → Shivaa retail. */
function jaipur_from_anchor(array $db, array $anchor): array {
  $gp   = (int)($db['settings']['jaipurPremium'] ?? 55);
  $gp22 = gold22_premium($db);
  $gp24 = gold24_premium($db);
  $sp   = (double)($db['settings']['jaipurSilverPremium'] ?? 3);
  $g24  = (float)($anchor['goldPerG'] ?? 0);
  $sil  = (float)($anchor['silverPerG'] ?? 0);
  return ['gold24' => $g24 > 0 ? (int)round($g24) + $gp24 : 0,
          'gold22' => $g24 > 0 ? (int)round($g24 * PURITY_22) + $gp22 : 0,
          'gold18' => $g24 > 0 ? (int)round($g24 * PURITY_18) + (int)round($gp * 0.75) : 0,
          'silver' => $sil > 0 ? round($sil + $sp, 1) : 0];
}
/* v119 — the anchor block /api/rates publishes. `mode` is what the rate card
   shows: the MCX future whenever the exchange feed is the live source,
   'spot' when it is not, 'override' while an admin rate override is pinned. */
function anchor_level(array $db): array {
  $anc = bullion_anchors($db);
  $lv  = live_tick_quote($db, 120.0);
  if ($lv) {
    return ['mode' => $anc['mcxOn'] ? 'mcx-future' : 'spot', 'source' => (string)$lv['source'],
            'goldPerG' => (float)$lv['goldPerG'], 'silverPerG' => (float)$lv['silverPerG'],
            'at' => (string)$lv['at'], 'ageMs' => (int)$lv['ageMs']];
  }
  if ($anc['mcxOn']) {
    $mcx = is_array($db['rates']['mcx'] ?? null) ? $db['rates']['mcx'] : [];
    return ['mode' => 'mcx-future', 'source' => 'mcx-future',
            'goldPerG' => (float)$anc['gA'], 'silverPerG' => (float)$anc['sA'],
            'at' => (string)($mcx['at'] ?? ($db['rates']['last']['t'] ?? '')), 'ageMs' => null];
  }
  $r = is_array($db['rates']['last'] ?? null) ? $db['rates']['last'] : [];
  return ['mode' => 'spot', 'source' => (string)($r['source'] ?? 'spot'),
          'goldPerG' => (float)($r['gold24'] ?? 0), 'silverPerG' => (float)($r['silver'] ?? 0),
          'at' => (string)($r['quotedAt'] ?? $r['t'] ?? ''), 'ageMs' => null];
}
function current_rates(array $db): array {
  $ov = $db['rates']['override'] ?? null;
  if ($ov) return ['gold24' => (int)$ov['gold24'], 'gold22' => (int)$ov['gold22'], 'gold18' => (int)$ov['gold18'], 'silver' => (double)$ov['silver']];
  // v2026-09-14 — CONNECTED: live rates panel now takes data DIRECTLY from bullion panel's MCX tick
  // If a fresh bullion tick exists (even up to 120s old), jaipur rates are derived from it — interface unchanged
  $lv = live_tick_quote($db, 120.0);
  if ($lv) return jaipur_live_from_tick($db, $lv);
  /* v113 — retail and the B2B bullion desk now quote the SAME anchor.
     Before this, retail fell back to international spot + ₹55 whenever the
     Angel tick file was older than 120 s, while bullion_rows() kept pricing
     off $db['rates']['mcx'] (the exchange future) for as long as
     source === 'live-mcx'. Between 2 min and 11 min of tick age the two
     screens showed different gold — exactly the discrepancy the owner saw,
     and retail could read BELOW the B2B RTGS board. Re-anchoring retail to
     the identical future removes the window entirely. */
  $anc = bullion_anchors($db);
  if ($anc['mcxOn'] && $anc['gA'] > 0 && $anc['sA'] > 0) {
    return jaipur_live_from_tick($db, ['goldPerG' => $anc['gA'], 'silverPerG' => $anc['sA']]);
  }
  $l = $db['rates']['last'];
  $gp = (int)($db['settings']['jaipurPremium'] ?? 55); $sp = (double)($db['settings']['jaipurSilverPremium'] ?? 3);
  return ['gold24' => $l['gold24'] > 0 ? (int)$l['gold24'] + gold24_premium($db) : 0, 'gold22' => $l['gold22'] > 0 ? (int)$l['gold22'] + gold22_premium($db) : 0,
          'gold18' => $l['gold18'] > 0 ? (int)$l['gold18'] + (int)round($gp * 0.75) : 0, 'silver' => $l['silver'] > 0 ? round((double)$l['silver'] + $sp, 1) : 0];
}
/* v90 — same Jaipur premium math as current_rates(), but anchored to the
   fresh MCX tick per-gram price instead of the ~10 min persisted stamp.
   v119 — gold22 now carries the 22K premium (₹398/g) through the one shared
   derivation, so the tick path and the rate card can never disagree. */
function jaipur_live_from_tick(array $db, array $lv): array {
  return jaipur_from_anchor($db, ['goldPerG' => (float)($lv['goldPerG'] ?? 0),
                                  'silverPerG' => (float)($lv['silverPerG'] ?? 0)]);
}
function gstin_check(string $g): array {
  $g = strtoupper(trim($g));
  if (!preg_match('#^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$#', $g)) return ['valid' => false, 'reason' => 'Format must be 15 chars, e.g. 08AABCU9603R1ZM'];
  $states = ['08'=>'Rajasthan','27'=>'Maharashtra','29'=>'Karnataka','24'=>'Gujarat','07'=>'Delhi','09'=>'UP','33'=>'Tamil Nadu','36'=>'Telangana','19'=>'West Bengal','23'=>'Madhya Pradesh','32'=>'Kerala','06'=>'Haryana','03'=>'Punjab','05'=>'Uttarakhand','30'=>'Goa','37'=>'Andhra Pradesh'];
  $state = $states[substr($g, 0, 2)] ?? null;
  if (!$state) return ['valid' => false, 'reason' => 'Unknown state code'];
  $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
  $sum = 0;
  for ($i = 0; $i < 14; $i++) {
    $n = strpos($chars, $g[$i]); if ($n === false) return ['valid' => false, 'reason' => 'Illegal character'];
    $n *= ($i % 2 === 0) ? 1 : 2;
    $sum += intdiv($n, 36) + ($n % 36);
  }
  if ($g[14] !== $chars[(36 - ($sum % 36)) % 36]) return ['valid' => false, 'reason' => 'Checksum failed — please retype the GSTIN'];
  return ['valid' => true, 'state' => $state, 'pan' => substr($g, 2, 10)];
}

/* ════════════════════════════════════════════════════════════════════
   v87 · live GST verification via APITxT (apitxt.com/api/gst/:gstin).
   The SAME auth key that sends OTP works for verification — no new
   deploy step. Key lookup order: data/gst-config.json (a future
   verification-only key), then data/sms-config.json (the live OTP key).
   Every successful/negative answer is cached in db['gstCache'] so the
   partner form's lookup and the application's authoritative re-check
   spend ONE credit total per GSTIN, never two. Transport/auth failures
   are never cached (they must be retryable).
   ════════════════════════════════════════════════════════════════════ */
function apitxt_key(): ?string {
  static $key = false;                         // false = not looked up yet
  if ($key === false) {
    $key = '';
    foreach ([__DIR__ . '/data/gst-config.json', __DIR__ . '/data/sms-config.json'] as $f) {
      if (is_readable($f)) {
        $j = json_decode((string)@file_get_contents($f), true);
        // sms-config must actually be the apitxt provider; a dedicated
        // gst-config may use any {"authkey": "..."} document.
        if (is_array($j) && !empty($j['authkey']) && ($f !== __DIR__ . '/data/sms-config.json' || ($j['provider'] ?? '') === 'apitxt')) {
          $key = (string)$j['authkey'];
          break;
        }
      }
    }
  }
  return $key !== '' ? $key : null;
}

/* Normalise APITxT's data block to the handful of fields we store/show. */
function apitxt_gst_normalize(array $d, string $g): array {
  $clean = static function ($v, $n = 120) { return is_string($v) ? mb_substr(trim($v), 0, $n) : ''; };
  return [
    'gstin'            => strtoupper($clean($d['gstin'] ?? $g, 15) ?: $g),
    'active'           => !empty($d['verified']) && strcasecmp((string)($d['status'] ?? ''), 'Active') === 0,
    'status'           => $clean($d['status'] ?? '', 40) ?: 'Unknown',
    'legalName'        => $clean($d['legal_name'] ?? $d['legalName'] ?? '', 160),
    'tradeName'        => $clean($d['trade_name'] ?? $d['tradeName'] ?? '', 160),
    'businessType'     => $clean($d['business_type'] ?? $d['businessType'] ?? '', 120),
    'registrationDate' => $clean($d['registration_date'] ?? $d['registrationDate'] ?? '', 20),
    'address'          => $clean($d['address'] ?? '', 300),
    'state'            => $clean($d['state'] ?? '', 60),
    'district'         => $clean($d['district'] ?? '', 60),
    'pincode'          => $clean($d['pincode'] ?? '', 10),
  ];
}

/* One network call to APITxT. Returns one of:
   ['state'=>'ok',    'info'=>normalized]              verified answer (active or not)
   ['state'=>'dead',  'reason'=>human note, 'retry'=>bool]  transport/key/balance */
function apitxt_gst_call(string $g): array {
  $key = apitxt_key();
  if (!$key) return ['state' => 'dead', 'reason' => 'GST verification is not configured.', 'retry' => false];
  if (!function_exists('shivaa_sms_http')) return ['state' => 'dead', 'reason' => 'HTTP support unavailable on the server.', 'retry' => true];
  // Auth key rides the query string exactly as the APITxT docs show; the
  // GSTIN has already passed the 15-char checksum regex so it is URL-safe.
  $url = 'https://apitxt.com/api/gst/' . rawurlencode($g) . '?authkey=' . urlencode($key);
  [$st, $body, $err] = shivaa_sms_http('GET', $url, ['Accept: application/json'], '');
  $j = $body !== '' ? json_decode($body, true) : null;
  if (!is_array($j)) return ['state' => 'dead', 'reason' => 'GST service could not be reached — the shop verifies the number manually at approval.', 'retry' => true];
  $ok = (($j['status'] ?? '') === 'success' || $j['status'] === 200 || $j['status'] === '200') && isset($j['data']) && is_array($j['data']);
  if ($ok) return ['state' => 'ok', 'info' => apitxt_gst_normalize($j['data'], $g)];
  // APITxT error codes: 301 = wallet empty, 304 = bad key / IP not allowed.
  $code = (string)($j['code'] ?? $j['error_code'] ?? '');
  $msg  = (string)($j['message'] ?? $j['error'] ?? '');
  if ($code === '301') return ['state' => 'dead', 'reason' => 'The GST verification wallet is out of credit — the shop will top up and verify manually.', 'retry' => false];
  if ($code === '304') return ['state' => 'dead', 'reason' => 'GST verification key rejected — the shop verifies manually for now.', 'retry' => false];
  if ($st === 202 || $code === '202') return ['state' => 'ok', 'info' => ['gstin' => $g, 'active' => false, 'status' => 'Invalid format', 'legalName' => '', 'tradeName' => '', 'businessType' => '', 'registrationDate' => '', 'address' => '', 'state' => '', 'district' => '', 'pincode' => '']];
  return ['state' => 'dead', 'reason' => $msg !== '' ? ('GST service declined the lookup — ' . mb_substr($msg, 0, 140)) : 'GST service could not be reached — the shop verifies the number manually at approval.', 'retry' => true];
}

/* Persist ONE cache entry with a fresh locked read-merge-write. This runs
   just after an unprotected HTTP wait (the GST routes skip the global write
   lock so a slow upstream can't stall the API), so saving the request's
   in-memory $db would clobber writes that happened during the wait. */
function gst_cache_persist(string $DB_FILE, string $g, array $result): void {
  $h = fopen($DB_FILE . '.lock', 'c');
  if ($h) flock($h, LOCK_EX);
  $GLOBALS['__shv_lock'] = $h ?: null;   // stop db_load/db_save opening a second handle
  $fresh = db_load($DB_FILE);
  $fresh['gstCache'] = $fresh['gstCache'] ?? [];
  $fresh['gstCache'][$g] = ['at' => time(), 'result' => $result];
  if (count($fresh['gstCache']) > 500) {                         // bound the table
    uasort($fresh['gstCache'], fn($a, $b) => ($a['at'] ?? 0) <=> ($b['at'] ?? 0));
    $fresh['gstCache'] = array_slice($fresh['gstCache'], -400, null, true);
  }
  db_save($DB_FILE, $fresh);
  $GLOBALS['__shv_lock'] = null;
  if ($h) { flock($h, LOCK_UN); fclose($h); }
}

/* Cached live lookup used by both the form's verify button and the
   application submission. Returns:
   ['active'=>true,  'info'=>..., 'cached'=>bool]
   ['active'=>false, 'status'=>..., 'cached'=>bool]
   ['active'=>null,  'note'=>string]   ← service unreachable / unconfigured */
function gst_live_lookup(array &$db, string $g, bool $useCache = true): array {
  $now = time();
  if ($useCache && isset($db['gstCache'][$g]) && is_array($db['gstCache'][$g])) {
    $c = $db['gstCache'][$g];
    $ttl = empty($c['result']['active']) ? 86400 : (30 * 86400);  // 1 day if not active, 30 days if active
    if (($c['at'] ?? 0) > $now - $ttl) return ['cached' => true] + ($c['result'] ?? []);
  }
  $r = apitxt_gst_call($g);
  if ($r['state'] === 'dead') return ['active' => null, 'note' => $r['reason'], 'retry' => $r['retry'] ?? true, 'cached' => false];
  $info = $r['info'];
  $result = $info['active']
    ? ['active' => true, 'info' => $info]
    : ['active' => false, 'status' => $info['status'] !== '' ? $info['status'] : 'not registered / not Active'];
  $db['gstCache'] = $db['gstCache'] ?? [];                        // in-memory, for this request only
  $db['gstCache'][$g] = ['at' => $now, 'result' => $result];
  gst_cache_persist($GLOBALS['DB_FILE'], $g, $result);            // locked merge onto disk
  return ['cached' => false] + $result;
}

/* ════════════════════════════════════════════════════════════════════
   v88 · official GST certificate PDF (Form GST REG-06) on demand.
   APITxT's action=download returns binary PDF; it costs a credit, so
   each certificate is cached to disk for 30 days under data/ (the
   whole data/ tree is Require-all-denied — PDFs are only ever streamed
   through the admin-authenticated PHP route, never served directly).
   ════════════════════════════════════════════════════════════════════ */
function gst_cert_dir(): string {
  $d = __DIR__ . '/data/gst-certs';
  if (!is_dir($d)) @mkdir($d, 0755, true);
  // defense in depth even if a host stops honouring the parent data/.htaccess
  if (is_dir($d) && !is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "# GST certificates are identity documents — PHP streaming only, never direct.\nRequire all denied\nOptions -Indexes\n");
  return $d;
}
/* ['ok'=>true,'pdf'=>bytes,'cached'=>bool] | ['ok'=>false,'error'=>msg] */
function apitxt_gst_certificate(string $g, bool $useCache = true): array {
  $file = gst_cert_dir() . '/' . $g . '.pdf';
  if ($useCache && is_file($file) && filesize($file) > 1000 && (time() - filemtime($file)) < 30 * 86400) {
    $pdf = (string)@file_get_contents($file);
    if (substr($pdf, 0, 4) === '%PDF') return ['ok' => true, 'pdf' => $pdf, 'cached' => true];
  }
  $key = apitxt_key();
  if (!$key) return ['ok' => false, 'error' => 'GST verification key is not configured.'];
  if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'PHP cURL is unavailable on the server.'];
  $url = 'https://apitxt.com/api/gst/' . rawurlencode($g) . '?authkey=' . urlencode($key) . '&action=download';
  $ch = curl_init($url);
  $ct = '';
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 25,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 2,
    CURLOPT_HEADERFUNCTION => function ($ch2, $line) use (&$ct) {
      if (preg_match('/^content-type:\s*(.+)$/i', trim($line), $m)) $ct = trim($m[1]);
      return strlen($line);
    },
  ]);
  $body = curl_exec($ch);
  $st   = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $err  = curl_error($ch);
  curl_close($ch);
  if ($body === false || $body === '') return ['ok' => false, 'error' => 'Certificate service could not be reached' . ($err ? ' — ' . $err : '') . '.'];
  // A real certificate starts with %PDF regardless of the claimed header.
  if (is_string($body) && substr($body, 0, 4) === '%PDF') {
    @file_put_contents($file . '.part', $body, LOCK_EX);
    @rename($file . '.part', $file);            // atomic swap inside the private data tree
    @chmod($file, 0644);
    return ['ok' => true, 'pdf' => $body, 'cached' => false];
  }
  // Anything else is a JSON error document (inactive GSTIN, wallet, key…).
  $j = json_decode((string)$body, true);
  if (is_array($j)) {
    $code = (string)($j['code'] ?? $j['error_code'] ?? '');
    $msg  = (string)($j['message'] ?? $j['error'] ?? '');
    if ($code === '301') return ['ok' => false, 'error' => 'APITxT wallet is out of credit — top up and retry.'];
    if ($code === '304') return ['ok' => false, 'error' => 'APITxT rejected the key — check it in data/sms-config.json.'];
    if ($code === '205') return ['ok' => false, 'error' => 'GST certificates are only issued for Active GSTINs (register status: not Active).'];
    if ($msg !== '') return ['ok' => false, 'error' => 'Certificate not available — ' . mb_substr($msg, 0, 160)];
  }
  return ['ok' => false, 'error' => 'The register did not return a certificate for this GSTIN (HTTP ' . $st . ').'];
}

function compute_price(array $p, array $R): array {
  /* v180 — a row missing metal/purity (API-created, or a pre-v180 legacy row)
     must price with the catalogue defaults instead of erroring the product
     page. Every real catalogue row carries both keys, so this changes nothing
     for existing prices. */
  $key = (($p['metal'] ?? 'Gold') === 'Silver') ? 'silver' : ('gold' . str_replace('K', '', (string)($p['purity'] ?? '22K')));
  $rate = (float)$R[$key];
  $metalValue = (int)round($rate * (float)$p['weightG']);
  $makingCharge = (int)round($p['mcScheme'] === 'percent' ? $metalValue * (float)$p['mcValue'] / 100 : ($p['mcScheme'] === 'perGram' ? (float)$p['mcValue'] * (float)$p['weightG'] : (float)$p['mcValue']));
  $stoneValue = (int)round((float)($p['stoneValue'] ?? 0));
  $subtotal = $metalValue + $makingCharge + $stoneValue;
  $gst = (int)round($subtotal * 0.03);
  return ['ratePerGram' => round($rate, 2), 'metalValue' => $metalValue, 'makingCharge' => $makingCharge,
          'stoneValue' => $stoneValue, 'subtotal' => $subtotal, 'gst' => $gst, 'total' => $subtotal + $gst];
}

/* ══════════════════════════════════════════════════════════════════════════
   v176 — A SALE IS MONEY THAT ACTUALLY ARRIVED.

   The owner's report: "how can you show sales even if the payment is failed."
   Both revenue endpoints filtered orders only on fulfilment status
   (`status !== 'Cancelled'`) and never looked at paymentStatus. A Cashfree
   payment that failed, was dropped, or was never completed leaves the order
   row sitting at 'Awaiting payment' — so every gateway test the owner ran
   while wiring up Cashfree was counted as real revenue in the dashboard and
   the sales report.

   This helper is the single definition of "money received" and every revenue
   figure now goes through it. It is deliberately conservative: an order only
   counts when the shop has the money (fully or in part). COD is excluded too
   because that money is still in the customer's pocket until delivery.
   ══════════════════════════════════════════════════════════════════════════ */
function order_money_received(array $o): int {
  $ps = (string)($o['paymentStatus'] ?? '');
  if ($ps === 'Paid') return max(0, (int)($o['total'] ?? 0));
  if ($ps === 'Partially paid') return max(0, min((int)($o['amountPaid'] ?? 0), (int)($o['total'] ?? 0)));
  return 0;   // Awaiting payment · Confirm on WhatsApp · Proof submitted · Pending (COD) · Refunded …
}
/* True when the order is a genuine, money-received sale. */
function order_is_paid_sale(array $o): bool {
  return order_money_received($o) > 0;
}
/* v176 — an order whose payment never completed: a failed/dropped/abandoned
   gateway attempt, an unconfirmed WhatsApp enquiry, or an unverified proof.
   These are the rows the purge removes. A COD order is NOT in this set — the
   money is genuinely owed and will be collected at the door. */
function order_is_unpaid_attempt(array $o): bool {
  $ps = (string)($o['paymentStatus'] ?? '');
  return in_array($ps, ['Awaiting payment', 'Confirm on WhatsApp', 'Proof submitted', 'Failed', 'Payment failed', 'Cancelled'], true);
}

/* v60 — payment ledger on an order: supports multiple part payments/advances.
   Mutates the order array and recomputes amountPaid + paymentStatus. */
function order_add_payment(array &$ord, array $pay): void {
  $pay['amount'] = (int)round((float)($pay['amount'] ?? $ord['total'] ?? 0));
  $pay['at'] = $pay['at'] ?? now_iso();
  $pay['status'] = $pay['status'] ?? 'approved';
  // v84 — a payment ledger line can never be negative or push money received
  // past the order total (a mistyped manual amount used to inflate revenue
  // reports and the amountPaid figure that refund clamping relies on).
  if (($pay['status'] ?? '') === 'approved') {
    $already = array_sum(array_map(fn($p) => ($p['status'] ?? '') === 'approved' ? (int)($p['amount'] ?? 0) : 0, $ord['payments'] ?? []));
    $room = max(0, (int)($ord['total'] ?? 0) - $already);
    $pay['amount'] = max(0, min($pay['amount'], $room));
  }
  $ord['payments'] = $ord['payments'] ?? [];
  $ord['payments'][] = $pay;
  if ($pay['status'] === 'approved') {
    $ord['amountPaid'] = array_sum(array_map(fn($p) => $p['status'] === 'approved' ? (int)$p['amount'] : 0, $ord['payments']));
    $total = (int)($ord['total'] ?? 0);
    if ($ord['amountPaid'] >= $total && $total > 0) { $ord['paymentStatus'] = 'Paid'; $ord['paidAt'] = $ord['paidAt'] ?? now_iso(); $ord['balance'] = 0; }
    elseif ($ord['amountPaid'] > 0) { $ord['paymentStatus'] = 'Partially paid'; $ord['balance'] = max(0, $total - $ord['amountPaid']); }
  }
}

/* v136 (#25) — mint the GST invoice number the moment an order is actually
   PAID, not when the checkout form is submitted.

   Before this, order creation assigned `invoiceNo` unconditionally, so:
     • a customer who reached checkout and walked away without paying still
       consumed a sequential invoice number, punching a permanent hole in the
       GST series (the series must be continuous when you file);
     • the order page printed "Tax invoice SHV/26-27/0101 · HSN 71131910" over
       an order with no money against it.

   Owner decision 18 Sep 2026: invoice on payment for every method, COD
   included — a COD order is invoiced once the cash is collected, not when the
   parcel is dispatched. Orders already in the database keep whatever number
   they carry, because the helper returns early when `invoiceNo` is non-empty;
   the historical series therefore stays continuous.

   Idempotent by construction: safe to call from every payment path, and safe
   to call twice on the same order. */
function order_issue_invoice(array &$db, array &$ord): void {
  if (!empty($ord['invoiceNo'])) return;                 // already invoiced — never renumber
  if (($ord['paymentStatus'] ?? '') !== 'Paid') return;  // only a settled order gets a Tax Invoice
  if ((int)($ord['total'] ?? 0) <= 0) return;            // a zero-value order is not a supply
  /* Financial year runs Apr–Mar (IST), per the v114 scheme. */
  $fyStart = ((int)date('n') >= 4) ? (int)date('y') : (int)date('y') - 1;
  $fy = str_pad((string)$fyStart, 2, '0', STR_PAD_LEFT) . '-' . str_pad((string)($fyStart + 1), 2, '0', STR_PAD_LEFT);
  /* str_pad() is string-typed under declare(strict_types=1) — cast explicitly. */
  $seq = (int)($db['settings']['invoiceSeq'] ?? 100) + 1;
  $db['settings']['invoiceSeq'] = $seq;
  $ord['invoiceNo'] = 'SHV/' . $fy . '/' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
  $ord['invoicedAt'] = now_iso();
  audit_log($db, 'invoice.issued', ['order' => $ord['id'] ?? '', 'invoiceNo' => $ord['invoiceNo'],
                                    'amount' => (int)($ord['amountPaid'] ?? 0)]);
  shv_billing_emit_order($db, $ord, 'order.paid');
}

/* v137 (#16) — royalty points are EARNED when the order is paid, not when the
   checkout form is submitted. Owner decision 18 Sep 2026.

   Before this, order creation credited `earnedPoints` to the customer's
   balance in the same write that created the order row. Those points were
   immediately redeemable against the next order (10% cap), and nothing ever
   took them back — so an abandoned cart permanently granted spendable value
   against money the shop never received, and a refunded order kept its points.

   Mirrors order_issue_invoice(): called from every settling path, idempotent
   via the `pointsGranted` flag, and a no-op unless the order is actually Paid.
   The balance is clamped at zero, so a clawback can never push a customer
   negative. */
function order_grant_points(array &$db, array &$ord): void {
  /* Only orders created by v137+ defer their points. This guard is what makes
     the deploy safe: a pre-v137 order already banked its `earnedPoints` at
     creation under the old code and carries no `pointsDeferred` marker, so
     without this check marking such an order Paid afterwards would credit the
     same points a SECOND time. */
  if (empty($ord['pointsDeferred'])) return;              // legacy order — points already banked at creation
  if (!empty($ord['pointsGranted'])) return;              // already credited — never double-grant
  if (($ord['paymentStatus'] ?? '') !== 'Paid') return;   // only a settled order earns
  $earn = (int)($ord['earnedPoints'] ?? 0);
  $uid = (string)($ord['userId'] ?? '');
  if ($uid === '' || $earn <= 0) { $ord['pointsGranted'] = true; return; }
  $credited = false;
  foreach ($db['users'] as &$uu) {
    if (($uu['id'] ?? '') !== $uid) continue;
    $uu['loyaltyPoints'] = max(0, (int)($uu['loyaltyPoints'] ?? 0)) + $earn;
    $credited = true;
    break;
  }
  unset($uu);
  /* Only mark it granted — and only write the audit line — if a customer
     balance actually moved. Otherwise a missing user record would leave an
     audit entry claiming a credit that never happened, and the order would be
     flagged done so a later retry could never repair it. */
  if (!$credited) {
    audit_log($db, 'loyalty.grant-skipped', ['order' => $ord['id'] ?? '', 'user' => $uid,
      'points' => $earn, 'note' => 'no matching user record; order left unflagged for retry']);
    return;
  }
  $ord['pointsGranted'] = true;
  $ord['pointsGrantedAt'] = now_iso();
  audit_log($db, 'loyalty.granted', ['order' => $ord['id'] ?? '', 'user' => $uid, 'points' => $earn]);
}

/* v137 (#16) — take the earned points back when an order is refunded.
   Clamped at zero: if the customer already spent them we absorb the loss
   rather than driving a customer balance negative. Only ever reverses a grant
   this code actually made (`pointsGranted`), so pre-v137 orders — whose points
   were credited at creation and are not flagged — are left untouched. */
function order_revoke_points(array &$db, array &$ord): void {
  if (empty($ord['pointsGranted'])) return;
  $earn = (int)($ord['earnedPoints'] ?? 0);
  $uid = (string)($ord['userId'] ?? '');
  if ($uid === '' || $earn <= 0) return;
  foreach ($db['users'] as &$uu) {
    if (($uu['id'] ?? '') !== $uid) continue;
    $before = max(0, (int)($uu['loyaltyPoints'] ?? 0));
    $uu['loyaltyPoints'] = max(0, $before - $earn);
    audit_log($db, 'loyalty.revoked', ['order' => $ord['id'] ?? '', 'user' => $uid,
      'points' => $before - $uu['loyaltyPoints'], 'asked' => $earn,
      'short' => $earn - ($before - $uu['loyaltyPoints'])]);
    break;
  }
  unset($uu);
  $ord['pointsGranted'] = false;
  $ord['pointsRevokedAt'] = now_iso();
}

/* v137 — points a customer REDEEMED on an order are returned when that order
   is cancelled. They were deducted at checkout against an order that never
   happened; keeping them would charge the customer for a cancelled purchase.
   Guarded by `pointsRestored` so repeated status edits cannot refund twice. */
function order_restore_points(array &$db, array &$ord): void {
  if (($ord['status'] ?? '') !== 'Cancelled') return;
  if (!empty($ord['pointsRestored'])) return;
  $used = (int)($ord['pointsUsed'] ?? 0);
  $uid = (string)($ord['userId'] ?? '');
  $ord['pointsRestored'] = true;      // set even when $used is 0 — one shot only
  if ($uid === '' || $used <= 0) return;
  foreach ($db['users'] as &$uu) {
    if (($uu['id'] ?? '') !== $uid) continue;
    $uu['loyaltyPoints'] = max(0, (int)($uu['loyaltyPoints'] ?? 0)) + $used;
    audit_log($db, 'loyalty.restored', ['order' => $ord['id'] ?? '', 'user' => $uid, 'points' => $used]);
    break;
  }
  unset($uu);
}

/* v137 (#26) — cancelling an order also returns the stock it reserved.
   Order creation debits product stock at the same moment it debits redeemed
   points, but only the points side had a matching credit, so every cancelled
   order permanently shrank inventory by units that were never actually sold.
   Mirrors order_restore_points() deliberately: same status guard, same
   one-shot flag, same audit event shape, so repeated status edits cannot
   inflate stock twice.
   Note this is unconditional on dispatch state — a piece cancelled after
   dispatch still had its stock debited at creation, so the credit is
   symmetric either way. Stock in this shop is advisory (no route refuses an
   order on it and no buy button disables on it), so this corrects the
   low-stock report rather than changing what a customer can purchase. */
function order_restore_stock(array &$db, array &$ord): void {
  if (($ord['status'] ?? '') !== 'Cancelled') return;
  if (!empty($ord['stockRestored'])) return;
  $items = is_array($ord['items'] ?? null) ? $ord['items'] : [];
  $ord['stockRestored'] = true;     // set even when there are no items — one shot only
  if (!$items) return;
  foreach ($items as $it) {
    $pid = (string)($it['productId'] ?? '');
    $qty = (int)($it['stockReserved'] ?? $it['qty'] ?? 0);
    if ($pid === '' || $qty <= 0) continue;
    foreach ($db['products'] as &$pr) {
      if (($pr['id'] ?? '') !== $pid) continue;
      $pr['stock'] = max(0, (int)($pr['stock'] ?? 0)) + $qty;
      audit_log($db, 'stock.restored', ['order' => $ord['id'] ?? '', 'product' => $pid, 'qty' => $qty]);
      break;
    }
  }
  unset($pr);
}

/* ───────── auth ───────── */
/* ── password hashing (bcrypt, with transparent upgrade from legacy sha256+salt) ── */
function pw_hash(string $plain): string { return password_hash($plain, PASSWORD_DEFAULT); }

/**
 * Verifies $plain against a user record. Supports both the modern
 * password_hash() format and the legacy sha256(salt.plain) scheme.
 * Sets $needsRehash when the stored credential should be upgraded.
 */
function pw_verify(array $u, string $plain, bool &$needsRehash = false): bool {
  $needsRehash = false;
  $stored = (string)($u['passHash'] ?? '');
  if ($stored === '') return false;
  // modern bcrypt/argon hashes always start with $
  if ($stored[0] === '$') {
    if (!password_verify($plain, $stored)) return false;
    $needsRehash = password_needs_rehash($stored, PASSWORD_DEFAULT);
    return true;
  }
  // legacy: sha256(salt . plain) — constant-time compare, then flag for upgrade
  $ok = hash_equals($stored, hash('sha256', (string)($u['salt'] ?? '') . $plain));
  if ($ok) $needsRehash = true;
  return $ok;
}

function issue_token(array &$db, array $user): string {
  $tk = bin2hex(random_bytes(24));
  $db['tokens'] = $db['tokens'] ?? [];
  /* v82 — bound session growth: a stolen/abused login loop must not let the
     token map grow without limit (memory + save cost). Keep 12 newest
     sessions per account, dropping oldest first. */
  $mine = [];
  foreach ($db['tokens'] as $t => $meta) if (($meta['userId'] ?? '') === $user['id']) $mine[] = $t;
  $over = count($mine) - 11;            // room for the one we are about to add
  for ($i = 0; $i < $over; $i++) unset($db['tokens'][$mine[$i]]);
  $db['tokens'][$tk] = ['userId' => $user['id'], 'exp' => time() + 30 * 86400];
  return $tk;
}
function req_user(array $db): ?array {
  $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
  if (!preg_match('#^Bearer (\w+)$#', $h, $m)) return null;
  $tk = $db['tokens'][$m[1]] ?? null;
  if (!$tk || $tk['exp'] < time()) return null;
  foreach ($db['users'] as $u) if ($u['id'] === $tk['userId']) return $u;
  return null;
}
function pub_user(array $u): array {
  /* Shivaa Black: returned only in this account's own payload, and only while the
     account still carries the registered mobile bound at issue. */
  $card = is_array($u['blackCard'] ?? null) ? $u['blackCard'] : null;
  if ($card && !black_card_bound_to_user($card, $u)) $card = null;
  return ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'phone' => $u['phone'] ?? '',
          'role' => $u['role'], 'loyaltyPoints' => $u['loyaltyPoints'] ?? 0, 'partnerId' => $u['partnerId'] ?? null,
          'createdAt' => $u['createdAt'] ?? '', 'profile' => $u['profile'] ?? [], 'addresses' => $u['addresses'] ?? [],
          'referralCode' => $u['referralCode'] ?? null, 'premium' => !empty($u['premium']),
          'premiumCode' => (!empty($u['premium']) && ($u['role'] ?? 'customer') === 'customer') ? premium_code_for_user($u) : null,
          'blackCard' => $card ? black_card_public($card) : null];
}
function need_admin(array $db): array {
  $u = req_user($db);
  if (!$u || $u['role'] !== 'admin') jout(403, ['error' => 'Admin access required']);
  return $u;
}
/* v83 — the bullion desk / fine-metal exchange / partner catalogues are for
   APPROVED jeweller partners only. The partner-apply route used to issue a
   full partner session immediately (application status stayed "pending"),
   so an applicant could trade before the shop approved them. */
function require_partner_approved(array $db, ?array $u): array {
  if (!$u) jout(401, ['error' => 'Login required']);
  if (($u['role'] ?? '') === 'admin') return $u;
  if (($u['role'] ?? '') !== 'partner') jout(403, ['error' => 'Jeweller partners only — apply on the For Jewellers page']);
  if (partner_is_approved($db, $u)) return $u;
  jout(403, ['error' => 'Your jeweller application is still pending approval — the trade desk opens after Shivaa approves your GST KYC.']);
}
function partner_is_approved(array $db, ?array $u): bool {
  if (!$u) return false;
  if (($u['role'] ?? '') === 'admin') return true;
  if (($u['role'] ?? '') !== 'partner') return false;
  $pid = (string)($u['partnerId'] ?? '');
  foreach (($db['partners'] ?? []) as $pr) {
    if (($pr['id'] ?? '') === $pid && ($pr['status'] ?? '') === 'approved') return true;
  }
  return false;
}

/* ════════════════════════════════════════════════════════════════════
   v113 · ONE anchor for every metal screen.
   bullion_rows() (the B2B desk) and rtgs_strip() (the retail rate strip)
   and current_rates() (storefront pricing) all call this, so a customer
   and a jeweller looking at the same minute see the same per-gram future.
   $fb supplies the spot-fallback values bullion_rows() already computed.
   ════════════════════════════════════════════════════════════════════ */
function bullion_anchors(array $db, ?array $fb = null): array {
  $r = is_array($db['rates']['last'] ?? null) ? $db['rates']['last'] : [];
  $mcx = is_array($db['rates']['mcx'] ?? null) ? $db['rates']['mcx'] : null;
  $mcxOn = (($r['source'] ?? '') === 'live-mcx') && $mcx;
  if ($mcxOn) {
    return ['mcxOn' => true,
      'gA' => (float)$mcx['goldLtp'] / 10, 'sA' => (float)$mcx['silverLtp'] / 1000,
      'gBandLo' => (float)$mcx['goldLow'] / 10, 'gBandHi' => (float)$mcx['goldHigh'] / 10,
      'sBandLo' => (float)$mcx['silverLow'] / 1000, 'sBandHi' => (float)$mcx['silverHigh'] / 1000,
      'gChgPG' => (float)($mcx['goldChg'] ?? 0) / 10,
      'sChgPG' => (float)($mcx['silverChg'] ?? 0) / 1000];
  }
  $f = is_array($fb) ? $fb : [];
  return ['mcxOn' => false,
    'gA' => (float)($f['fine'] ?? ($r['gold24'] ?? 0)),
    'sA' => (float)($f['sil'] ?? ($r['silver'] ?? 0)),
    'gBandLo' => (float)($f['gLo'] ?? ($r['gold24'] ?? 0)), 'gBandHi' => (float)($f['gHi'] ?? ($r['gold24'] ?? 0)),
    'sBandLo' => (float)($f['sLo'] ?? ($r['silver'] ?? 0)), 'sBandHi' => (float)($f['sHi'] ?? ($r['silver'] ?? 0)),
    'gChgPG' => null, 'sChgPG' => null];
}
/* v70 row table — shared by the desk and the retail strip so the factors and
   the owner's calibration apply identically everywhere.
   [key, metal, factor(MCX), factor(spot), premDisp, spreadDisp, side, label, purity, mode, editable] */
function bullion_defs(): array {
  return [
    ['tdsGold9999',  'g', 1.000, 0.9999, 3680, 810, 'both', 'TDS GOLD 9999 RTGS', '9999 · ' . date('d-m'), 'RTGS', false],
    ['tdsGold995',   'g', 1.000, 0.9950, 3572, 810, 'both', 'TDS GOLD 995 IND', '995 · ' . date('d-m'), 'RTGS', false],
    ['silverChorsa', 's', 1.000, 0.9800, -1021, 0, 'sell', 'TDS SIL CHORSA', '98.00 · ' . date('d-m'), 'RTGS', false],
    ['silverPeti',   's', 1.000, 0.9990, 1510, 1790, 'both', 'TDS SIL PETI 999.9', '999.9 · ' . date('d-m'), 'RTGS', false],
    ['goldIndian',   'g', 0.995, 0.9950, 350, 200, 'both', 'REF – GOLD 99.50 INDIAN', '99.50 · ' . date('d/m'), 'CASH', true],
    ['goldRef9930',  'g', 0.993, 0.9930, 200, 200, 'both', 'REF – GOLD 99.30 LOCAL', '99.30 · ' . date('d/m'), 'CASH', true],
    ['silverKachcha','s', 1.000, 0.9400, -8220, 0, 'buy', 'REF – SIL KACHCHA DHEPA', 'Kachcha · ' . date('d-m'), 'RTGS', false],
    ['silverPetiBulk','s', 1.000, 0.9800, -8899, 4722, 'both', 'REF – SIL CHORSA 98.00', '98.00 · ' . date('d-m'), 'RTGS', false],
    ['silverGrn999', 's', 1.000, 0.9720, -2473, 2559, 'both', 'REF – SIL GRN 999', '999 · ' . date('d-m'), 'RTGS', false],
  ];
}
/* v113 · the four headline RTGS quotes, cheap enough to ride along on the
   1-second retail /api/rates poll (no chart pass, no history scan).
   Values are in DISPLAY units exactly like the desk: gold ₹/10 g, silver ₹/kg. */
function rtgs_strip(array $db): array {
  $an = bullion_anchors($db);
  if ($an['gA'] <= 0 && $an['sA'] <= 0) return [];
  $ov = is_array($db['bullion']['rtgs'] ?? null) ? $db['bullion']['rtgs'] : [];
  $want = ['tdsGold9999' => 'RTGS Gold 9999', 'tdsGold995' => 'RTGS Gold 995',
           'silverPeti' => 'RTGS Silver 999.9', 'silverChorsa' => 'RTGS Silver 98.0'];
  $out = [];
  foreach (bullion_defs() as $d) {
    [$key, $metal, $fM, $fS, $dPrem, $dSpread, $dSide, $label, $pur, $mode] = $d;
    if (!isset($want[$key]) || $mode !== 'RTGS') continue;
    $o = is_array($ov[$key] ?? null) ? $ov[$key] : [];
    $factor = (float)($o['factor'] ?? ($an['mcxOn'] ? $fM : $fS));
    $premD = (float)($o['prem'] ?? $dPrem);
    $spreadD = (float)($o['spread'] ?? $dSpread);
    $side = (string)($o['side'] ?? $dSide);
    if ($side === 'off') continue;
    $u = $metal === 'g' ? 10 : 1000;          // display units per gram
    $premG = $premD / $u; $spreadG = $spreadD / $u;
    if ($metal === 'g') {
      $base = $an['gA'] * $factor;
      $chg = $an['gChgPG'] !== null ? $an['gChgPG'] * $factor : null;
      $q = static fn($x) => (int)round($x);
    } else {
      $base = $an['sA'] * $factor;
      $chg = $an['sChgPG'] !== null ? $an['sChgPG'] * $factor : null;
      $q = static fn($x) => round($x, 3);
    }
    $mid = $base + $premG;
    /* v115 — the strip's rows are quoted in DISPLAY units (gold ₹/10 g,
       silver ₹/kg), exactly as the unit label says and exactly as the partner
       desk renders them (admin.js scales its per-gram rows by ×10/×1000).
       The first cut returned the per-gram mid under a per-10 g label, so the
       homepage printed "RTGS Gold 9999 ₹15,491 / 10 g" — a tenth of the
       truth. Premium/spread are already stored in display units ($premD,
       $spreadD), so scaling the quote by $u reconciles both. */
    $out[$key] = ['key' => $key, 'label' => $want[$key], 'purity' => $pur, 'unit' => $metal === 'g' ? '₹/10 g' : '₹/kg',
      'buy' => $side === 'sell' ? 0 : $q(($mid - $spreadG) * $u),
      'sell' => $side === 'buy' ? 0 : $q(($mid + $spreadG) * $u),
      'mid' => $q($mid * $u),
      'change' => $chg !== null ? $q($chg * $u) : 0];
  }
  return $out ? ['rows' => $out, 'anchor' => $an['mcxOn'] ? 'mcx-future' : 'spot',
                 'updatedAt' => now_iso()] : [];
}
function bullion_defaults(): array {
  return ['cash' => [
    'goldImport995' => ['label' => 'Imported Gold 995 — CASH', 'purity' => '99.50%', 'buy' => 0, 'sell' => 0],
    'goldIndian' => ['label' => 'Indian Gold (IND) — CASH', 'purity' => '99.50%', 'buy' => 0, 'sell' => 0],
    'goldRef9930' => ['label' => 'Ref. Gold Local 99.30 — CASH', 'purity' => '99.30%', 'buy' => 0, 'sell' => 0],
  ], 'updatedAt' => now_iso()];
}
function bullion_rows(array &$db): array {
  if (!isset($db['bullion']['cash'])) $db['bullion'] = bullion_defaults();
  foreach (bullion_defaults()['cash'] as $k => $v) if (!isset($db['bullion']['cash'][$k])) $db['bullion']['cash'][$k] = $v;
  $db['bullion']['prev'] = $db['bullion']['prev'] ?? [];
  $r = $db['rates']['last'];
  $gp = (int)($db['settings']['bullionGoldPremium'] ?? 10);
  $sp = (int)($db['settings']['bullionSilverPremium'] ?? 2);
  $fine = (float)$r['gold24']; $sil = (float)$r['silver'];

  /* v57 — day's low/high band from the polling history (last 72 ticks).
     v59 fix: capture $hist via `use` — `global $hist` read an unset global (null)
     and crashed the jeweller Bullion Desk with "array_slice(): Argument #1 must be array". */
  $hist = is_array($db['rates']['history'] ?? null) ? $db['rates']['history'] : [];
  $band = static function (string $metal, float $cur) use ($hist): array {
    $vals = array_map(static fn($h) => (float)($h[$metal] ?? $cur), array_slice($hist, -72));
    if (!$vals) $vals = [$cur];
    return [(float)min($vals), (float)max($vals)];
  };
  [$gLo, $gHi] = $band('gold24', $fine);
  [$sLo, $sHi] = $band('silver', $sil);

  $goldRow = static function (string $key, string $label, string $purity, string $mode,
                              float $buyF, float $sellF, array $loHi, bool $edit = false) use ($gLo, $gHi, $fine): array {
    return ['key' => $key, 'label' => $label, 'purity' => $purity, 'mode' => $mode,
      'buy' => (int)round($buyF), 'sell' => (int)round($sellF),
      'low' => (int)round($loHi[0]), 'high' => (int)round($loHi[1]),
      'editable' => $edit, 'change' => 0];
  };
  /* v68 — uniform board model. Every row is: exchange anchor × purity factor
     + premium ± spread, with per-row calibration stored in
     bullion.rtgs (values in DISPLAY units: gold ₹/10 g, silver ₹/kg).
     Factors/anchors track the official MCX future; L/H and day-change come
     from the exchange's own FULL quote (real, not tick-to-tick synthetic). */
  $mcx = is_array($db['rates']['mcx'] ?? null) ? $db['rates']['mcx'] : null;
  $mcxOn = ($r['source'] ?? '') === 'live-mcx' && $mcx;
  /* v113 — anchors moved into bullion_anchors() so the retail rate strip and
     the B2B desk are guaranteed to start from the identical per-gram number. */
  $an = bullion_anchors($db, ['fine' => $fine, 'sil' => $sil,
    'gLo' => $gLo, 'gHi' => $gHi, 'sLo' => $sLo, 'sHi' => $sHi]);
  $gA = $an['gA']; $sA = $an['sA'];
  $gBandLo = $an['gBandLo']; $gBandHi = $an['gBandHi'];
  $sBandLo = $an['sBandLo']; $sBandHi = $an['sBandHi'];
  $gChgPG = $an['gChgPG']; $sChgPG = $an['sChgPG'];
  /* v70 — defaults calibrated to the live physical bullion screen (all
     physical rows track the future 1:1 with a level offset; the reference
     board's identical T-change per metal confirms factor ≈ 1 for every
     physical form). Owner calibration in bullion.rtgs overrides per row.
     [key, metal, factor(MCX), factor(spot), premDisp, spreadDisp, side, label, purity, mode, editable] */
  $gp10 = $gp * 10; $spKg = $sp * 1000;
  $defs = bullion_defs();   // v113 — single source of truth, shared with rtgs_strip()
  $rtgsOv = is_array($db['bullion']['rtgs'] ?? null) ? $db['bullion']['rtgs'] : [];
  $rtgsCfg = [];   // effective calibration, echoed for the admin editor (display units)
  $facMap = [];    // key => factor, for spot-mode tick changes
  $rows = [];
  foreach ($defs as $d) {
    [$key, $metal, $fM, $fS, $dPrem, $dSpread, $dSide, $label, $pur, $mode, $editable] = $d;
    $o = is_array($rtgsOv[$key] ?? null) ? $rtgsOv[$key] : [];
    $factor = (float)($o['factor'] ?? ($mcxOn ? $fM : $fS));
    $premD = (float)($o['prem'] ?? $dPrem);
    $spreadD = (float)($o['spread'] ?? $dSpread);
    $side = (string)($o['side'] ?? $dSide);
    $rtgsCfg[$key] = ['factor' => round($factor, 4), 'prem' => round($premD, 1),
      'spread' => round($spreadD, 1), 'side' => $side, 'metal' => $metal];
    if ($side === 'off') continue;
    $facMap[$key] = $factor;
    $u = $metal === 'g' ? 10 : 1000;          // display units per gram
    $premG = $premD / $u; $spreadG = $spreadD / $u;
    if ($metal === 'g') {
      $base = $gA * $factor; $lo = $gBandLo * $factor; $hi = $gBandHi * $factor;
      $chg = $gChgPG !== null ? $gChgPG * $factor : null;
      $q = static fn($x) => (int)round($x);
    } else {
      $base = $sA * $factor; $lo = $sBandLo * $factor; $hi = $sBandHi * $factor;
      $chg = $sChgPG !== null ? $sChgPG * $factor : null;
      $q = static fn($x) => round($x, 3);     // keep ₹/kg precision at the gram
    }
    $mid = $base + $premG;
    $rows[] = ['key' => $key, 'label' => $label, 'purity' => $pur, 'mode' => $mode,
      'buy' => $side === 'sell' ? 0 : $q($mid - $spreadG),
      'sell' => $side === 'buy' ? 0 : $q($mid + $spreadG),
      'low' => $side === 'sell' ? 0 : $q($lo + $premG),
      'high' => $side === 'buy' ? 0 : $q($hi + $premG),
      'editable' => $editable,
      'change' => $chg !== null ? $q($chg) : 0];
  }

  /* CASH rows the counter sets itself (values are per gram; imported 995 only when configured) */
  foreach ($db['bullion']['cash'] as $k => $c) {
    if ($k === 'goldImport995') {
      $buy = (int)($c['buy'] ?? 0); $sell = (int)($c['sell'] ?? 0);
      $prev = $db['bullion']['prev'][$k]['buy'] ?? $buy;
      if ($buy > 0 || $sell > 0) {
        $at = 0;
        foreach ($rows as $idx => $rw) { if ($rw['key'] === 'silverPeti') { $at = $idx; break; } }
        array_splice($rows, $at, 0, [['key' => $k, 'label' => $c['label'], 'purity' => $c['purity'], 'mode' => 'CASH',
          'buy' => $buy, 'sell' => $sell, 'low' => $buy, 'high' => $sell,
          'change' => $buy - $prev, 'editable' => true]]);
      }
      continue;
    }
    foreach ($rows as &$rw) {
      if ($rw['key'] === $k) {
        $buy = (int)($c['buy'] ?? 0); $sell = (int)($c['sell'] ?? 0);
        $prev = $db['bullion']['prev'][$k]['buy'] ?? $rw['buy'];
        if ($buy > 0) $rw['buy'] = $buy;
        if ($sell > 0) $rw['sell'] = $sell;
        if ($buy > 0) $rw['low'] = min($rw['low'], $buy);
        if ($sell > 0) $rw['high'] = max($rw['high'], $sell);
        $rw['change'] = ($buy ?: $rw['buy']) - $prev;
      }
    }
    unset($rw);
  }
  /* on the spot fallback feed, day change = move since the previous feed tick */
  if (!$mcxOn && count($hist) > 1) {
    $y = $hist[count($hist) - 2];
    $dg = (float)$r['gold24'] - (float)$y['gold24'];
    $ds = (float)$r['silver'] - (float)$y['silver'];
    foreach ($rows as &$row) {
      if ($row['mode'] !== 'RTGS') continue;
      $isG = !preg_match('#sil|silver#i', $row['label']);
      $row['change'] = $isG ? (int)round($dg * $facMap[$row['key']])
                            : round($ds * $facMap[$row['key']], 3);
    }
    unset($row);
  }
  foreach ($rows as &$row) $row['change'] = $row['change'] ?? 0;
  unset($row);

  /* v57/v68 — spot / MCX future / customs cards for the Pride-Gold style
     board. The spot strip now shows the real international DOLLAR spot with
     the day's exchange H/L; future bid/ask & band come from the exchange FULL
     quote; customs = dollar parity × USD/INR × the (editable) duty multiplier.
     Gold shown per 10 g, silver per kg — the way the bullion market quotes. */
  $goldSpot10 = (int)round($fine * 10);
  $silSpotKg = (int)round($sil * 1000);
  $gPrem = (float)($db['settings']['bullionFuturePrem'] ?? 0.0025);
  $sPrem = (float)($db['settings']['silverFuturePrem'] ?? 0.0018);
  $xau = (float)($r['usdGold'] ?? 0); $xag = (float)($r['usdSilver'] ?? 0);
  $fxNow = (float)($r['usdInr'] ?? ($db['settings']['manualUsdInr'] ?? ($db['settings']['usdInr'] ?? 95.5)));
  $oh = is_array($db['rates']['intlOhlc'] ?? null) ? $db['rates']['intlOhlc'] : [];
  $r2 = static fn($x, $d = 2) => $x > 0 ? round((float)$x, $d) : 0;
  // v72 — if every dollar provider failed but the MCX future is live, derive
  // the international spot from the future price (editable import factors),
  // so the dollar strip can never be blank while the exchange is open.
  $spotKind = (string)($r['spotKind'] ?? 'live');
  if ($xau <= 0 && $mcxOn) {
    $gImp = (float)($db['settings']['spotImpliedGoldFactor'] ?? 1.1371);
    $xau = (float)$mcx['goldLtp'] / 10 * OZ / max(1, $fxNow) / $gImp;
    $spotKind = 'mcx-implied';
  }
  if ($xag <= 0 && $mcxOn) {
    $sImp = (float)($db['settings']['spotImpliedSilverFactor'] ?? 1.1838);
    $xag = (float)$mcx['silverLtp'] / 1000 * OZ / max(1, $fxNow) / $sImp;
    $spotKind = 'mcx-implied';
  }
  if ($mcxOn) {
    $gLtp = (int)$mcx['goldLtp']; $sLtp = (int)$mcx['silverLtp'];
    $future = [
      'real' => true,
      'gold' => ['ltp' => $gLtp,
        'bid' => (int)round($mcx['goldBid'] ?: $gLtp), 'ask' => (int)round($mcx['goldAsk'] ?: $gLtp)],
      'silver' => ['ltp' => $sLtp,
        'bid' => (int)round($mcx['silverBid'] ?: $sLtp), 'ask' => (int)round($mcx['silverAsk'] ?: $sLtp)],
      'goldLow' => (int)round($mcx['goldLow'] ?: $gLtp), 'goldHigh' => (int)round($mcx['goldHigh'] ?: $gLtp),
      'silverLow' => (int)round($mcx['silverLow'] ?: $sLtp), 'silverHigh' => (int)round($mcx['silverHigh'] ?: $sLtp),
      'goldOpen' => (int)round($mcx['goldOpen'] ?? 0), 'goldClose' => (int)round($mcx['goldClose'] ?? 0),
      'silverOpen' => (int)round($mcx['silverOpen'] ?? 0), 'silverClose' => (int)round($mcx['silverClose'] ?? 0),
      'goldChg' => (float)($mcx['goldChg'] ?? 0), 'goldChgPct' => (float)($mcx['goldChgPct'] ?? 0),
      'silverChg' => (float)($mcx['silverChg'] ?? 0), 'silverChgPct' => (float)($mcx['silverChgPct'] ?? 0),
      'goldOi' => (float)($mcx['goldOi'] ?? 0), 'silverOi' => (float)($mcx['silverOi'] ?? 0),
      'goldAtp' => (float)($mcx['goldAtp'] ?? 0), 'silverAtp' => (float)($mcx['silverAtp'] ?? 0),
      'goldVol' => (float)($mcx['goldVol'] ?? 0), 'silverVol' => (float)($mcx['silverVol'] ?? 0),
      'goldFeedTime' => (string)($mcx['goldFeedTime'] ?? ''), 'silverFeedTime' => (string)($mcx['silverFeedTime'] ?? ''),
    ];
  } else {
    $future = [
      'real' => false,
      'gold' => ['ltp' => $goldSpot10,
        'bid' => (int)round($goldSpot10 * (1 + $gPrem) - 30), 'ask' => (int)round($goldSpot10 * (1 + $gPrem) + 31)],
      'silver' => ['ltp' => $silSpotKg,
        'bid' => (int)round($silSpotKg * (1 + $sPrem) - 40), 'ask' => (int)round($silSpotKg * (1 + $sPrem) + 114)],
      'goldLow' => (int)round($gLo * 10), 'goldHigh' => (int)round($gHi * 10 * (1 + $gPrem)),
      'silverLow' => (int)round($sLo * 1000), 'silverHigh' => (int)round($sHi * 1000 * (1 + $sPrem)),
      'goldOpen' => 0, 'goldClose' => 0, 'silverOpen' => 0, 'silverClose' => 0,
      'goldChg' => 0, 'goldChgPct' => 0, 'silverChg' => 0, 'silverChgPct' => 0,
      'goldOi' => 0, 'silverOi' => 0, 'goldAtp' => 0, 'silverAtp' => 0,
      'goldVol' => 0, 'silverVol' => 0, 'goldFeedTime' => '', 'silverFeedTime' => '',
    ];
  }
  // landed customs values: import parity (dollar spot × FX × troy-oz conversion)
  // times the all-in duty multiplier the counter calibrates (settings).
  $gDutyMult = (float)($db['settings']['bullionGoldDutyMult'] ?? 1.553);
  $sDutyMult = (float)($db['settings']['bullionSilverDutyMult'] ?? 1.62);
  $gParity100 = $xau * $fxNow / OZ * 100;       // ₹ per 100 g gold
  $sParityKg = $xag * $fxNow / OZ * 1000;      // ₹ per kg silver
  $gUsdHi2 = (float)($r['usdGoldHigh'] ?? 0) ?: (float)($oh['gold']['high'] ?? 0);
  $gUsdLo2 = (float)($r['usdGoldLow'] ?? 0) ?: (float)($oh['gold']['low'] ?? 0);
  $sUsdHi2 = (float)($r['usdSilverHigh'] ?? 0) ?: (float)($oh['silver']['high'] ?? 0);
  $sUsdLo2 = (float)($r['usdSilverLow'] ?? 0) ?: (float)($oh['silver']['low'] ?? 0);
  $fxHi2 = (float)($r['usdInrHigh'] ?? 0) ?: (float)($oh['inr']['high'] ?? 0);
  $fxLo2 = (float)($r['usdInrLow'] ?? 0) ?: (float)($oh['inr']['low'] ?? 0);
  $ratio = $xag > 0 ? round($xau / $xag, 1) : 0;
  $board = [
    'spot' => [
      'goldUsd' => $r2($xau), 'goldUsdLow' => $r2($gUsdLo2), 'goldUsdHigh' => $r2($gUsdHi2), 'goldUsdPct' => (float)($r['usdGoldPct'] ?? 0),
      'silverUsd' => $r2($xag, 3), 'silverUsdLow' => $r2($sUsdLo2, 3), 'silverUsdHigh' => $r2($sUsdHi2, 3), 'silverUsdPct' => (float)($r['usdSilverPct'] ?? 0),
      'inr' => $r2($fxNow), 'inrLow' => $r2($fxLo2), 'inrHigh' => $r2($fxHi2), 'inrPct' => (float)($r['usdInrPct'] ?? 0),
      'ratio' => $ratio, 'kind' => $spotKind,
      'goldSrc' => (string)($r['spotSrc']['gold'] ?? ''), 'silverSrc' => (string)($r['spotSrc']['silver'] ?? ''),
      'inrSrc' => (string)($r['spotSrc']['fx'] ?? ''),
      // legacy rupee keys (per 10 g / per kg), used by older tiles
      'gold' => $goldSpot10, 'silver' => $silSpotKg,
      'goldLow' => (int)round($gHi * 10 * 0.9985), 'goldHigh' => (int)round($gHi * 10 * 1.001),
      'silverLow' => (int)round($sLo * 1000 * 0.999), 'silverHigh' => (int)round($sHi * 1000 * 1.001)],
    'future' => $future,
    'duty' => ['gold' => (int)round($gParity100 * $gDutyMult), 'silver' => (int)round($sParityKg * $sDutyMult),
      'goldParity' => (int)round($gParity100), 'silverParity' => (int)round($sParityKg),
      'goldMult' => $gDutyMult, 'silverMult' => $sDutyMult],
    /* v61 — international spot (USD/troy oz) + derived karat rates per 10 g */
    'intl' => [
      'xauUsd' => round((float)($r['usdGold'] ?? 0), 2),
      'xagUsd' => round((float)($r['usdSilver'] ?? 0), 3),
      'xauUsdPerG' => round(((float)($r['usdGold'] ?? 0)) / OZ, 2),
      'xagUsdPerG' => round(((float)($r['usdSilver'] ?? 0)) / OZ, 3),
      'inr' => round((float)($r['usdInr'] ?? ($db['settings']['manualUsdInr'] ?? ($db['settings']['usdInr'] ?? 95.5))), 2),
    ],
    'karat' => [
      'k24' => (int)round($fine * 10),
      'k22' => (int)round($fine * PURITY_22 * 10),
      'k20' => (int)round($fine * (20 / 24) * 10),
      'k18' => (int)round($fine * PURITY_18 * 10),
      'silverKg' => (int)round($sil * 1000),
    ],
    'ticker' => (string)($db['settings']['bullionTicker'] ?? '★ सोना व चांदी में UNFIX सुविधा उपलब्ध है ★'),
    'time' => date('H:i:s A'),
    'feedSource' => (string)($r['source'] ?? ''),
    // v78 — browser push endpoint for the Angel SmartStream relay (SSE), when configured
    'relayStream' => (string)($db['settings']['angelRelayStreamUrl'] ?? ''),
    'mcx' => $db['rates']['mcx'] ?? null,
  ];
  if (is_array($db['bullion']['boardOverride'] ?? null)) $board = array_replace_recursive($board, $db['bullion']['boardOverride']);

  /* v60 — intraday chart series (display units: gold per 10 g, silver per kg) */
  $chart = ['t' => [], 'gold995' => [], 'silverChorsa' => [], 'goldSpot' => [], 'silverSpot' => []];
  foreach (array_slice($hist, -180) as $h) {
    $hf = (($h['source'] ?? '') === 'live-mcx') ? 1.0 : 0.995;
    $g995Chart = ($hf === 1.0) ? (float)$h['gold24'] : ((float)$h['gold24'] * 0.995 + $gp - 2);
    $chart['t'][] = $h['t'] ?? now_iso();
    $chart['gold995'][] = (int)round($g995Chart * 10);
    $chart['silverChorsa'][] = (int)round((float)$h['silver'] * 0.98 * 1000);
    $chart['goldSpot'][] = (int)round((float)$h['gold24'] * 10);
    $chart['silverSpot'][] = (int)round((float)$h['silver'] * 1000);
  }

  return ['rows' => $rows, 'board' => $board, 'chart' => $chart, 'rtgsConfig' => $rtgsCfg,
    'updatedAt' => $db['bullion']['updatedAt'], 'date' => date('d M Y')];
}

/* ══════════════════════════════════════════════════════════════════════════
   v233 — SWARNA NIDHI, MADE TRACEABLE  (server side)
   ──────────────────────────────────────────────────────────────────────────
   The scheme shipped at v60 and the passbook at v60 too, but a plan lived
   only as `savingsPlans[i]` with a machine id nobody could quote on a phone
   call: "sp_9f2c…" is not a plan number. v233 gives every plan a HUMAN number
   (SN26-0001), a numbered receipt per instalment, a month-by-month schedule,
   a next-due date computed on the same month arithmetic the renewal code
   uses, and ONE view function that every surface reads — the customer's
   passbook, the public "track my plan" box, the admin ledger and the receipt
   modal. Four surfaces, one truth: they cannot disagree.

   Nothing here moves money, and nothing re-prices a past receipt: a receipt
   keeps the 22K rate it was taken at (rate22), and grams are amount ÷ that
   rate, so a plan's accrued grams never change when gold moves.
   ══════════════════════════════════════════════════════════════════════════ */
function savings_add_months(string $from, int $months): string {
  $ts = strtotime($from);
  if ($ts === false) $ts = time();
  $day = (int)date('j', $ts);
  $first = strtotime(date('Y-m-01', $ts));
  $target = strtotime('+' . max(0, $months) . ' months', $first === false ? $ts : $first);
  if ($target === false) $target = $ts;
  $y = (int)date('Y', $target); $m = (int)date('n', $target);
  $d = min($day, (int)date('t', $target));
  return sprintf('%04d-%02d-%02dT%s', $y, $m, $d, date('H:i:s', $ts));
}

/* The number a customer reads out. New plans get a sequential one; a plan
   opened before v233 gets a STABLE number derived from its own id, so the
   same plan can never answer to two numbers on two different screens. */
function savings_plan_no(array $p): string {
  $stored = strtoupper(trim((string)($p['planNo'] ?? '')));
  if (preg_match('/^SN\d{2}-[A-Z0-9]{3,8}$/', $stored)) return $stored;
  $raw = strtoupper((string)preg_replace('/[^a-z0-9]/i', '', (string)($p['id'] ?? '')));
  $tail = substr($raw, -4);
  if (strlen($tail) < 3) $tail = str_pad($tail, 3, '0', STR_PAD_LEFT);
  $ts = strtotime((string)($p['startedAt'] ?? '')) ?: time();
  return 'SN' . date('y', $ts) . '-' . $tail;
}

function savings_next_no(array &$db): string {
  $used = [];
  foreach (($db['savingsPlans'] ?? []) as $q) {
    $n = strtoupper(trim((string)($q['planNo'] ?? '')));
    if ($n !== '') $used[$n] = 1;
  }
  $n = max(0, (int)($db['savingsSeq'] ?? 0));
  do {
    $n++;
    $no = 'SN' . date('y') . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
  } while (isset($used[$no]) && $n < 10000);
  $db['savingsSeq'] = $n;
  return $no;
}

function savings_receipt_no(string $planNo, int $seq): string {
  return $planNo . '-' . str_pad((string)max(1, $seq), 2, '0', STR_PAD_LEFT);
}

/* The desk answers a customer request by performing it; the request row is
   kept (never deleted) and stamped done, so the history stays honest. */
function savings_close_requests(array &$db, int $pi): void {
  if (!isset($db['savingsPlans'][$pi]['requests']) || !is_array($db['savingsPlans'][$pi]['requests'])) return;
  foreach ($db['savingsPlans'][$pi]['requests'] as $k => $rq) {
    if ((string)($rq['status'] ?? '') === 'pending') {
      $db['savingsPlans'][$pi]['requests'][$k]['status'] = 'done';
      $db['savingsPlans'][$pi]['requests'][$k]['doneAt'] = now_iso();
    }
  }
}

function savings_mode_label(string $mode): string {
  $m = strtolower(trim($mode));
  if ($m === 'cash') return 'Cash';
  if ($m === 'bank') return 'Bank / RTGS';
  if ($m === 'upi') return 'UPI';
  if ($m === 'card') return 'Card';
  return $m === '' ? '—' : ucfirst($m);
}

/* ONE view for every surface. $live is current_rates($db) — the same 22K
   number the storefront prints, never a second source. */
function savings_view(array $p, array $live): array {
  $no = savings_plan_no($p);
  $amount = (int)round((float)($p['monthlyAmount'] ?? 0));
  $insts = is_array($p['installments'] ?? null) ? array_values($p['installments']) : [];
  $receipts = []; $paid = 0; $months = 0; $grams = 0.0;
  foreach ($insts as $i => $q) {
    $seq = $i + 1;
    $amt = (int)round((float)($q['amount'] ?? 0));
    $rate = (float)($q['rate22'] ?? 0);
    $ok = ((string)($q['status'] ?? 'approved')) === 'approved';
    $g = $rate > 0 ? $amt / $rate : 0.0;
    if ($ok) { $paid += $amt; $months++; $grams += $g; }
    $receipts[] = [
      'seq' => $seq,
      'receiptNo' => (string)($q['receiptNo'] ?? '') !== '' ? (string)$q['receiptNo'] : savings_receipt_no($no, $seq),
      'id' => (string)($q['id'] ?? ''),
      'amount' => $amt,
      'mode' => (string)($q['mode'] ?? ''),
      'modeLabel' => savings_mode_label((string)($q['mode'] ?? '')),
      'at' => (string)($q['at'] ?? ''),
      'rate22' => $rate,
      'grams' => round($g, 4),
      'status' => $ok ? 'paid' : 'pending',
    ];
  }
  $bonus = $months >= 11 ? $amount : 0;
  $buying = $paid + $bonus;
  $g22 = (float)($live['gold22'] ?? 0);
  $started = (string)($p['startedAt'] ?? ($p['createdAt'] ?? ''));
  $status = (string)($p['status'] ?? 'active');

  $schedule = [];
  for ($i = 0; $i < 12; $i++) {
    if ($i === 11) $state = $months >= 11 ? 'gift' : 'gift-locked';
    elseif ($i < $months) $state = 'paid';
    elseif ($i === $months && $status === 'active') $state = 'due';
    else $state = 'upcoming';
    $schedule[] = [
      'month' => $i + 1,
      'dueAt' => $started !== '' ? savings_add_months($started, $i) : '',
      'state' => $state,
    ];
  }
  $nextDueAt = null;
  if ($status === 'active' && $months < 11 && $started !== '') $nextDueAt = savings_add_months($started, $months);

  $requests = array_values(is_array($p['requests'] ?? null) ? $p['requests'] : []);
  $pending = null;
  foreach (array_reverse($requests) as $rq) {
    if ((string)($rq['status'] ?? '') === 'pending') { $pending = $rq; break; }
  }
  $labels = ['active' => 'Active', 'matured' => 'Matured', 'redeemed' => 'Redeemed',
    'closed-refund' => 'Closed · refunded', 'closed' => 'Closed'];

  return [
    'id' => (string)($p['id'] ?? ''),
    'planNo' => $no,
    'monthlyAmount' => $amount,
    'status' => $status,
    'statusLabel' => $labels[$status] ?? ucfirst($status),
    'startedAt' => $started,
    'maturesOn' => $started !== '' ? substr(savings_add_months($started, 11), 0, 10) : '',
    'monthsPaid' => $months,
    'progressPct' => (int)round(min(100, $months / 11 * 100)),
    'contributed' => $paid,
    'bonus' => $bonus,
    'bonusUnlocked' => $months >= 11,
    'buyingPower' => $buying,
    'gramsAccrued' => round($grams, 3),
    'indicativeGrams' => $g22 > 0 ? round($buying / $g22, 3) : 0,
    'gold22' => $g22,
    'nextDueAt' => $nextDueAt,
    'receipts' => $receipts,
    'schedule' => $schedule,
    'requests' => $requests,
    'pendingRequest' => $pending,
    'redeemedAt' => (string)($p['redeemedAt'] ?? ''),
    'closedAt' => (string)($p['closedAt'] ?? ''),
  ];
}

/* The public lookup is answerable WITHOUT a login (a customer at the counter
   does not remember a password), so it is strictly minimised: masked name,
   no phone, no email, no staff notes, no order ids — receipts reduced to
   number, date and amount. */
function savings_mask_name(string $name): string {
  $name = trim($name);
  if ($name === '') return 'Shivaa customer';
  $words = preg_split('/\s+/', $name) ?: [];
  $out = [];
  foreach ($words as $w) {
    $w = (string)$w;
    $len = function_exists('mb_strlen') ? mb_strlen($w) : strlen($w);
    if ($len <= 2) { $out[] = $w; continue; }
    $first = function_exists('mb_substr') ? mb_substr($w, 0, 1) : substr($w, 0, 1);
    $last = function_exists('mb_substr') ? mb_substr($w, -1) : substr($w, -1);
    $out[] = $first . str_repeat('•', max(2, $len - 2)) . $last;
  }
  return implode(' ', $out);
}

function savings_track_view(array $v, string $name): array {
  $keep = ['planNo', 'monthlyAmount', 'status', 'statusLabel', 'startedAt', 'maturesOn',
    'monthsPaid', 'progressPct', 'contributed', 'bonus', 'bonusUnlocked', 'buyingPower',
    'gramsAccrued', 'nextDueAt', 'schedule', 'redeemedAt', 'gold22'];
  $out = [];
  foreach ($keep as $k) if (array_key_exists($k, $v)) $out[$k] = $v[$k];
  $out['holder'] = savings_mask_name($name);
  $out['receipts'] = array_map(static function ($r) {
    return ['seq' => $r['seq'], 'receiptNo' => $r['receiptNo'], 'amount' => $r['amount'],
      'at' => $r['at'], 'grams' => $r['grams'], 'status' => $r['status']];
  }, $v['receipts']);
  return $out;
}

/* ── v233 · the jeweller's desk: purity maths, a firm quote, exposure ───── */
/* "995 (99.50%)" → 0.995 · "999 fine (99.9%)" → 0.999 · "98.00%" → 0.98.
   The 3-digit assay code is checked first because it is the printed one. */
function bullion_purity_factor(string $purity): float {
  $s = strtolower(trim($purity));
  if (preg_match('/\b(999|995|993|990|980|916|750)\b/', $s, $m)) return ((float)$m[1]) / 1000;
  if (preg_match('/(\d{1,2}(?:\.\d+)?)\s*%/', $s, $m)) {
    $f = ((float)$m[1]) / 100;
    if ($f >= 0.3 && $f <= 1.0) return $f;
  }
  if (preg_match('/\b(\d{2})\s*k\b/', $s, $m)) return ((float)$m[1]) / 24;
  return 0.0;
}

/* Per-row desk analytics, keyed by board key. Every number a jeweller needs
   to compare two purities on one screen: ₹ per FINE gram, spread, day move. */
function bullion_desk_view(array $rows): array {
  $out = [];
  $bestG = null; $bestS = null; $bestGKey = ''; $bestSKey = '';
  foreach ($rows as $r) {
    $key = (string)($r['key'] ?? '');
    $sil = stripos($key, 'silver') !== false;
    $fine = bullion_purity_factor((string)($r['purity'] ?? ''));
    $buy = (float)($r['buy'] ?? 0); $sell = (float)($r['sell'] ?? 0);
    $mid = ($buy > 0 && $sell > 0) ? ($buy + $sell) / 2 : max($buy, $sell);
    $chg = (float)($r['change'] ?? 0);
    $prev = $buy - $chg;
    $fineBuy = ($fine > 0 && $buy > 0) ? round($buy / $fine, 2) : 0.0;
    $row = [
      'metal' => $sil ? 'silver' : 'gold',
      'unit' => $sil ? 1000 : 10,
      'fine' => $fine > 0 ? round($fine, 4) : 0.0,
      'fineBuy' => $fineBuy,
      'fineSell' => ($fine > 0 && $sell > 0) ? round($sell / $fine, 2) : 0.0,
      'spread' => ($buy > 0 && $sell > 0) ? round($sell - $buy, 2) : 0.0,
      'spreadPct' => ($mid > 0 && $buy > 0 && $sell > 0) ? round(($sell - $buy) / $mid * 100, 3) : 0.0,
      'chgPct' => $prev > 0 ? round($chg / $prev * 100, 3) : 0.0,
    ];
    if ($fineBuy > 0) {
      if (!$sil && ($bestG === null || $fineBuy < $bestG)) { $bestG = $fineBuy; $bestGKey = $key; }
      if ($sil && ($bestS === null || $fineBuy < $bestS)) { $bestS = $fineBuy; $bestSKey = $key; }
    }
    $out[$key] = $row;
  }
  return ['rows' => $out,
    'best' => ['gold' => $bestG, 'goldKey' => $bestGKey, 'silver' => $bestS, 'silverKey' => $bestSKey]];
}

/* Open metal this jeweller has not settled yet, marked to the board. A buy
   order gains when the SELL side rises (that is what the metal is worth to
   them); a sell order gains when the BUY side falls. */
function bullion_exposure(array $db, array $u, array $rows): array {
  $byKey = [];
  foreach ($rows as $r) $byKey[(string)($r['key'] ?? '')] = $r;
  $openBuy = 0.0; $openSell = 0.0; $value = 0; $mtm = 0.0; $open = 0; $settled = 0; $settledGrams = 0.0;
  foreach (($db['bullionOrders'] ?? []) as $o) {
    if ((string)($o['partnerId'] ?? '') !== (string)($u['partnerId'] ?? '')) continue;
    $st = strtolower((string)($o['status'] ?? ''));
    if ($st === 'cancelled') continue;
    /* v234 — a tranche that has been delivered is no longer open metal, and
       its value is no longer exposure. Only the remaining grams are marked. */
    $grams = bullion_order_grams($o);
    $delivered = bullion_order_settled($o);
    $settledGrams += $delivered;
    $grams = round($grams - $delivered, 3);
    $done = in_array($st, ['delivered', 'settled', 'closed'], true);
    if ($done || $grams <= 0.0005) { $settled++; continue; }
    $open++;
    if ((string)($o['side'] ?? '') === 'sell') $openSell += $grams; else $openBuy += $grams;
    $value += (int)round((float)($o['rate'] ?? 0) * $grams);
    $cur = $byKey[(string)($o['metKey'] ?? '')] ?? null;
    if ($cur) {
      $now = (float)(((string)($o['side'] ?? '') === 'buy') ? ($cur['sell'] ?? 0) : ($cur['buy'] ?? 0));
      if ($now > 0) {
        $dir = ((string)($o['side'] ?? '') === 'buy') ? 1 : -1;
        $mtm += $dir * ($now - (float)($o['rate'] ?? 0)) * $grams;
      }
    }
  }
  return ['openDeals' => $open, 'settledDeals' => $settled,
    'openBuyGrams' => round($openBuy, 3), 'openSellGrams' => round($openSell, 3),
    'netGrams' => round($openBuy - $openSell, 3), 'openValue' => $value,
    'settledGrams' => round($settledGrams, 3),
    'mtm' => (int)round($mtm)];
}

function bullion_quote_no(array &$db): string {
  $used = [];
  foreach (($db['bullionQuotes'] ?? []) as $q) if (!empty($q['id'])) $used[(string)$q['id']] = 1;
  $n = max(0, (int)($db['bullionQuoteSeq'] ?? 0));
  do {
    $n++;
    $id = 'BQ' . date('ymd') . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
  } while (isset($used[$id]) && $n < 10000);
  $db['bullionQuoteSeq'] = $n;
  return $id;
}

/* ══════════════════════════════════════════════════════════════════════════
   v234 · THE DESK APP — server side
   ──────────────────────────────────────────────────────────────────────────
   v233 gave the jeweller a firm quote. A quote is a price, not paperwork: the
   moment metal changes hands the counter needs a numbered document, the day
   needs a total, and the owner needs to know what is still open. This release
   adds exactly three things and no new price source:

     1 · THE DEALING SLIP.  Every settlement — in full or in tranches — writes
         a numbered slip DS<yymd>-nnnn with grams, fine grams, rate, value, TCS
         and who stamped it. An order can settle 40 g today and 60 g tomorrow;
         the order keeps its remaining grams and its own status.
     2 · THE DAY BOOK.  Today's buy/sell grams, fine grams, value, TCS, what is
         settled and what is still open, in one answer the app prints or exports.
     3 · THE WATCHLIST.  The rows a jeweller actually trades, saved per partner
         so the board opens on his metals instead of all of them.
   ══════════════════════════════════════════════════════════════════════════ */

/* DS<yymd>-<nnnn>, unique against every slip ever written. */
function bullion_slip_no(array &$db): string {
  $used = [];
  foreach (($db['bullionSlips'] ?? []) as $s) if (!empty($s['id'])) $used[(string)$s['id']] = 1;
  $n = max(0, (int)($db['bullionSlipSeq'] ?? 0));
  do {
    $n++;
    $id = 'DS' . date('ymd') . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
  } while (isset($used[$id]) && $n < 10000);
  $db['bullionSlipSeq'] = $n;
  return $id;
}

/* grams on an order, whatever shape the order was written in */
function bullion_order_grams(array $o): float {
  if (isset($o['qtyGrams']) && is_numeric($o['qtyGrams'])) return (float)$o['qtyGrams'];
  $mult = ((string)($o['unit'] ?? 'g')) === 'kg' ? 1000 : 1;
  return (float)($o['qty'] ?? 0) * $mult;
}

/* grams already delivered against an order (partial settlements included) */
function bullion_order_settled(array $o): float {
  $g = 0.0;
  foreach (($o['settlements'] ?? []) as $s) $g += (float)($s['grams'] ?? 0);
  return round($g, 3);
}

/* one slip, as the app prints it */
function bullion_slip_view(array $s, ?array $o = null): array {
  return [
    'slipNo' => (string)($s['id'] ?? ''),
    'orderId' => (string)($s['orderId'] ?? ''),
    'side' => (string)($s['side'] ?? ''),
    'metal' => (string)($s['metal'] ?? ''),
    'purity' => (string)($s['purity'] ?? ''),
    'grams' => (float)($s['grams'] ?? 0),
    'fineGrams' => (float)($s['fineGrams'] ?? 0),
    'rate' => (float)($s['rate'] ?? 0),
    'amount' => (int)($s['amount'] ?? 0),
    'tcs' => (int)($s['tcs'] ?? 0),
    'total' => (int)($s['total'] ?? 0),
    'note' => (string)($s['note'] ?? ''),
    'by' => (string)($s['by'] ?? ''),
    'at' => (string)($s['at'] ?? ''),
    'quoteNo' => (string)($o['quoteNo'] ?? ($s['quoteNo'] ?? '')),
  ];
}

/* The day book. `today` is the server's own date — a jeweller's phone being on
   another timezone must not move the totals to yesterday. */
function bullion_daybook(array $db, array $u, array $rows): array {
  $today = date('Y-m-d');
  $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
  $pid = (string)($u['partnerId'] ?? '');
  $byKey = [];
  foreach ($rows as $r) $byKey[(string)($r['key'] ?? '')] = $r;

  $tot = ['deals' => 0, 'buyGrams' => 0.0, 'sellGrams' => 0.0, 'buyFineGrams' => 0.0, 'sellFineGrams' => 0.0,
    'buyValue' => 0, 'sellValue' => 0, 'tcs' => 0, 'settledGrams' => 0.0, 'settledValue' => 0,
    'settledDeals' => 0, 'openDeals' => 0, 'openGrams' => 0.0, 'openValue' => 0, 'mtm' => 0,
    /* v236 — money, not just metal. `due` is today's unpaid value, so the day
       book and the ledger cannot disagree about what the day owes. */
    'paid' => 0, 'due' => 0];
  $deals = [];
  foreach (($db['bullionOrders'] ?? []) as $o) {
    if (!$isAdmin && (string)($o['partnerId'] ?? '') !== $pid) continue;
    $at = (string)($o['createdAt'] ?? '');
    if (substr($at, 0, 10) !== $today) continue;
    $grams = bullion_order_grams($o);
    $settled = bullion_order_settled($o);
    $remaining = round(max(0, $grams - $settled), 3);
    $fine = bullion_purity_factor((string)($o['purity'] ?? ''));
    $side = (string)($o['side'] ?? 'buy');
    $amount = (int)($o['amount'] ?? 0);
    $tcs = $side === 'buy' ? (int)round($amount * 0.001) : 0;
    $st = (string)($o['status'] ?? 'New');
    $low = strtolower($st);
    $tot['deals']++;
    if ($side === 'sell') { $tot['sellGrams'] += $grams; $tot['sellFineGrams'] += $grams * $fine; $tot['sellValue'] += $amount; }
    else { $tot['buyGrams'] += $grams; $tot['buyFineGrams'] += $grams * $fine; $tot['buyValue'] += $amount; $tot['tcs'] += $tcs; }
    $tot['settledGrams'] += $settled;
    $tot['settledValue'] += (int)round((float)($o['rate'] ?? 0) * $settled);
    $tot['paid'] += bullion_order_paid($o);
    $tot['due'] += bullion_order_due($o);
    if ($low !== 'cancelled') {
      if ($remaining > 0.0005) {
        $tot['openDeals']++; $tot['openGrams'] += $remaining; $tot['openValue'] += (int)round((float)($o['rate'] ?? 0) * $remaining);
        $cur = $byKey[(string)($o['metKey'] ?? '')] ?? null;
        if ($cur) {
          $now = (float)(($side === 'buy') ? ($cur['sell'] ?? 0) : ($cur['buy'] ?? 0));
          if ($now > 0) $tot['mtm'] += ($side === 'buy' ? 1 : -1) * ($now - (float)($o['rate'] ?? 0)) * $remaining;
        }
      } else { $tot['settledDeals']++; }
    }
    $deals[] = ['id' => (string)($o['id'] ?? ''), 'side' => $side,
      'metal' => (string)($o['metal'] ?? ''), 'metKey' => (string)($o['metKey'] ?? ''),
      'purity' => (string)($o['purity'] ?? ''), 'qty' => (float)($o['qty'] ?? 0),
      'unit' => (string)($o['unit'] ?? 'g'), 'grams' => round($grams, 3),
      'fineGrams' => round($grams * $fine, 3), 'rate' => (float)($o['rate'] ?? 0),
      'amount' => $amount, 'tcs' => $tcs, 'status' => $st,
      'quoteNo' => (string)($o['quoteNo'] ?? ''), 'createdAt' => $at,
      'settledGrams' => $settled, 'remainingGrams' => $remaining,
      'paid' => bullion_order_paid($o), 'due' => bullion_order_due($o),
      'total' => bullion_order_total($o),
      'payments' => count((array)($o['payments'] ?? [])),
      'slips' => array_map(fn($s) => (string)($s['id'] ?? ''), array_values((array)($o['settlements'] ?? [])))];
  }
  foreach ($tot as $k => $v) {
    if (in_array($k, ['buyGrams', 'sellGrams', 'buyFineGrams', 'sellFineGrams', 'settledGrams', 'openGrams'], true)) $tot[$k] = round((float)$v, 3);
  }
  $tot['mtm'] = (int)round($tot['mtm']);

  $slips = [];
  foreach (($db['bullionSlips'] ?? []) as $s) {
    if (!$isAdmin && (string)($s['partnerId'] ?? '') !== $pid) continue;
    if (substr((string)($s['at'] ?? ''), 0, 10) !== $today) continue;
    $slips[] = bullion_slip_view($s);
  }
  return ['date' => $today, 'totals' => $tot, 'deals' => array_reverse($deals),
    'slips' => array_reverse($slips), 'watch' => bullion_watch_of($db, $u)];
}

/* v234 — the rows this jeweller actually trades, in board order. Empty = all. */
function bullion_watch_of(array $db, array $u): array {
  $w = $db['partnerWatch'][(string)($u['partnerId'] ?? '')] ?? [];
  return is_array($w) ? array_values($w) : [];
}

/* ══════════════════════════════════════════════════════════════════════════
   v236 · THE COUNTER BOOK — six things a working desk was still missing
   ──────────────────────────────────────────────────────────────────────────
   v234 gave the desk paperwork; v235 made it current. What neither fixed is
   what a jeweller asks at six in the evening:

     1 · MONEY.  A deal recorded its value and nothing else. A deal now carries
         its own payments (cash / UPI / RTGS / cheque, each with a reference),
         so "kitna baaki hai" has one answer that the party ledger and the month
         total both read from the same function.
     2 · BEING TOLD.  A rate alert only fired while the page was open. Alerts
         that have been reached can now be *claimed* by the desk or by the
         service worker, once — so a notification is never sent twice, and a
         phone in a pocket still hears about it.
     3 · THE INVOICE.  A dealing slip is not a tax document. A slip can now be
         rendered as a GST tax invoice (HSN, place of supply, TCS 0.1 %, amount
         in words) built from the same numbers the slip already carries.
     4 · UNFIX, HONESTLY.  The board advertised "unfix (rate-lock)" while the
         code only filed a request. Rate-lock requests are now a real queue the
         office works through, with a status the jeweller can see.
     5 · THE LIMIT.  Exposure was measured and never bounded. A partner can be
         given a rupee limit; a deal that would break it is refused in words.
     6 · THE BOOK ITSELF.  Deals can be searched and date-ranged, because a
         counter does not remember numbers, it remembers days and names.
   ══════════════════════════════════════════════════════════════════════════ */

/* What an order is worth to the counter: value + TCS on a buy, value on a sell.
   One function, so the invoice, the ledger and the limit check can never differ. */
function bullion_order_total(array $o): int {
  $amount = (int)($o['amount'] ?? 0);
  $tcs = ((string)($o['side'] ?? '')) === 'buy' ? (int)round($amount * 0.001) : 0;
  return $amount + $tcs;
}
function bullion_order_paid(array $o): int {
  $p = 0;
  foreach ((array)($o['payments'] ?? []) as $x) $p += (int)($x['amount'] ?? 0);
  return $p;
}
/* Rupees still owed on a deal. A cancelled deal owes nothing; a settled one
   still owes whatever has not been paid — metal moving is not money moving. */
function bullion_order_due(array $o): int {
  if (strtolower((string)($o['status'] ?? '')) === 'cancelled') return 0;
  return max(0, bullion_order_total($o) - bullion_order_paid($o));
}

/* Rupees owed by this partner across every deal that is not cancelled. This is
   the number a credit limit is measured against and the number the ledger
   closes on, so both call this. */
function bullion_outstanding(array $db, string $pid): int {
  $sum = 0;
  foreach (($db['bullionOrders'] ?? []) as $o) {
    if ((string)($o['partnerId'] ?? '') !== $pid) continue;
    $sum += bullion_order_due($o);
  }
  return $sum;
}

/* The party ledger: every deal in a date window with what it was worth, what
   was paid and what is left, plus a closing balance that includes deals from
   BEFORE the window (a ledger that starts at zero every fortnight is a lie). */
function bullion_ledger(array $db, array $u, string $from, string $to): array {
  $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
  $pid = (string)($u['partnerId'] ?? '');
  $rows = [];
  $inWindow = ['deals' => 0, 'value' => 0, 'paid' => 0, 'tcs' => 0, 'due' => 0];
  $opening = 0;
  foreach (($db['bullionOrders'] ?? []) as $o) {
    if (!$isAdmin && (string)($o['partnerId'] ?? '') !== $pid) continue;
    if (strtolower((string)($o['status'] ?? '')) === 'cancelled') continue;
    $day = substr((string)($o['createdAt'] ?? ''), 0, 10);
    $due = bullion_order_due($o);
    if ($day !== '' && $day < $from) { $opening += $due; continue; }
    if ($day !== '' && $day > $to) continue;
    $paid = bullion_order_paid($o);
    $tcs = (int)round((float)($o['amount'] ?? 0) * (((string)($o['side'] ?? '')) === 'buy' ? 0.001 : 0));
    $rows[] = ['id' => (string)($o['id'] ?? ''), 'date' => $day, 'side' => (string)($o['side'] ?? ''),
      'metal' => (string)($o['metal'] ?? ''), 'grams' => bullion_order_grams($o),
      'value' => (int)($o['amount'] ?? 0), 'tcs' => $tcs, 'total' => bullion_order_total($o),
      'paid' => $paid, 'due' => $due, 'status' => (string)($o['status'] ?? ''),
      'payments' => array_values((array)($o['payments'] ?? []))];
    $inWindow['deals']++;
    $inWindow['value'] += (int)($o['amount'] ?? 0);
    $inWindow['tcs'] += $tcs;
    $inWindow['paid'] += $paid;
    $inWindow['due'] += $due;
  }
  usort($rows, fn($a, $b) => strcmp($b['date'] . $b['id'], $a['date'] . $a['id']));
  $inWindow['closing'] = $opening + $inWindow['due'];
  return ['from' => $from, 'to' => $to, 'opening' => $opening, 'totals' => $inWindow,
    'rows' => $rows, 'outstanding' => $isAdmin ? null : bullion_outstanding($db, $pid),
    'limit' => $isAdmin ? null : (int)($db['partnerLimits'][$pid]['amount'] ?? 0)];
}

/* Rupees in words, Indian numbering, the way an invoice prints them. */
function bullion_words(int $n): string {
  if ($n === 0) return 'Zero rupees only';
  if ($n < 0) return 'Minus ' . bullion_words(-$n);
  $ones = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
    'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
  $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
  $two = static function (int $x) use ($ones, $tens): string {
    if ($x < 20) return $ones[$x];
    return $tens[intdiv($x, 10)] . ($x % 10 ? '-' . $ones[$x % 10] : '');
  };
  $parts = [];
  foreach ([[10000000, 'crore'], [100000, 'lakh'], [1000, 'thousand'], [100, 'hundred']] as [$div, $name]) {
    if ($n >= $div) {
      $q = intdiv($n, $div);
      $parts[] = ($q >= 100 ? bullion_words($q) : $two($q)) . ' ' . $name;
      $n %= $div;
    }
  }
  if ($n > 0) $parts[] = $two($n);
  $w = implode(' ', $parts);
  return ucfirst($w) . ' rupees only';
}

/* A dealing slip as a GST tax invoice. No new money is invented here: every
   number is taken from the slip the counter already stamped. */
function bullion_invoice(array $db, array $u, array $slip): array {
  $amount = (int)($slip['amount'] ?? 0);
  $tcs = (int)($slip['tcs'] ?? 0);
  $total = $amount + $tcs;
  $side = (string)($slip['side'] ?? 'buy');
  $partner = ['firm' => (string)($slip['partnerName'] ?? ''),
    'gstin' => (string)($u['gstin'] ?? ''), 'city' => (string)($u['city'] ?? '')];
  return ['invoiceNo' => 'INV/' . (string)($slip['slipNo'] ?? ''),
    'slipNo' => (string)($slip['slipNo'] ?? ''), 'date' => substr((string)($slip['at'] ?? ''), 0, 10),
    'at' => (string)($slip['at'] ?? ''), 'partner' => $partner,
    'orderId' => (string)($slip['orderId'] ?? ''), 'metal' => (string)($slip['metal'] ?? ''),
    'hsn' => preg_match('/silver/i', (string)($slip['metal'] ?? '')) ? '7106' : '7108',
    'purity' => (string)($slip['purity'] ?? ''), 'grams' => (float)($slip['grams'] ?? 0),
    'fineGrams' => (float)($slip['fineGrams'] ?? 0), 'rate' => (float)($slip['rate'] ?? 0),
    'amount' => $amount, 'tcs' => $tcs, 'total' => $total,
    'tcsRate' => 0.1, 'side' => $side, 'quoteNo' => (string)($slip['quoteNo'] ?? ''),
    'amountWords' => bullion_words($total),
    'by' => (string)($slip['by'] ?? ''), 'note' => (string)($slip['note'] ?? ''),
    /* TCS applies to a buy (the counter collects it); a sell invoice is the
       jeweller's own sale to the desk, so the tax column is zero and says so. */
    'tcsLabel' => $side === 'buy' ? 'TCS 206C(1H) @ 0.1%' : 'TCS not applicable on a sell to the desk'];
}

/* v57 ── personal occasion coupons (birthday / anniversary) ──
   Auto-issued up to 7 days before the date in the shopper's profile; one
   per person per occasion per year. They surface in the account + checkout
   immediately — WhatsApp delivery turns on with the SMS gateway in v58. */
function coupon_for_user(array $c, ?array $u): bool {
  if (empty($c['forUser'])) return true;
  return $u !== null && $c['forUser'] === $u['id'];
}
function coupon_live(array $c): bool {
  if (empty($c['active'])) return false;
  if (!empty($c['expiresAt']) && strtotime((string)$c['expiresAt']) !== false
      && strtotime((string)$c['expiresAt']) < time()) return false;
  return true;
}
/* v184 ── what a coupon actually discounts ──
   Every percent coupon used to take its slice of the WHOLE line value: the
   metal, the stones AND the making charges. That is fine for a shop-wide
   offer, and it is wrong for an offer that says "off making charges" — a 20%
   coupon written as "20% off making charges" silently took 20% of the metal
   too (₹20,000 off a ₹1,00,000 order instead of ₹2,400 off its making).

   A coupon may now declare a scope:
     scope 'all'    (default, and what every existing coupon has) — the
                    discount is a slice of the whole order value, exactly as
                    before. Nothing that is already stored changes behaviour.
     scope 'making' — the discount is a slice of the MAKING CHARGES ONLY, and
                    is clamped to them. Metal and stone money is never touched.

   The base is computed once, in the order route, from the per-line
   makingCharge the server itself priced — the client can never widen it. */
function coupon_scope($c): string {
  if (!is_array($c) || empty($c)) return 'all';
  $s = strtolower(trim((string)($c['scope'] ?? '')));
  return in_array($s, ['making', 'makingcharge', 'making_charge'], true) ? 'making' : 'all';
}
/* v184 — one source of truth for the money a coupon saves. Both the checkout
   preview (coupons/validate) and the order route call this, so the number a
   shopper is shown and the number they are charged are the same number.
   $makingBase is the making-charge part of the cart; it is ignored unless the
   coupon is making-scoped, and a making-scoped coupon on a cart with no
   making charges at all (e.g. bullion) simply saves nothing. */
function coupon_discount(array $c, float $orderBase, float $makingBase): array {
  $scope = coupon_scope($c);
  $base = $scope === 'making' ? max(0, $makingBase) : max(0, $orderBase);
  $raw = ($c['type'] ?? 'percent') === 'percent' ? $base * (float)($c['value'] ?? 0) / 100 : (float)($c['value'] ?? 0);
  $disc = (int)round(max(0, min($base, $raw)));
  return ['scope' => $scope, 'base' => $base, 'discount' => $disc];
}
function event_coupons_ensure(array &$db, array $u): array {
  global $DB_FILE;
  $out = [];
  $prof = is_array($u['profile'] ?? null) ? $u['profile'] : [];
  $year = (int)date('Y');
  $today = strtotime('today');
  $kinds = [
    'dob' => ['birthday', 'BDAY', 'Happy Birthday from Shivaa', 5],
    'anniversary' => ['anniversary', 'ANNI', 'Happy Anniversary from Shivaa', 5],
  ];
  foreach ($kinds as $pk => $cfg) {
    [$kind, $pre, $title, $pct] = $cfg;
    $d = (string)($prof[$pk] ?? '');
    if (!preg_match('/^\d{4}-(\d{2})-(\d{2})/', $d, $m)) continue;
    $target = strtotime(sprintf('%04d-%s-%s 00:00:00', $year, $m[1], $m[2]));
    if ($target === false) continue;
    $diffDays = (int)round(($target - $today) / 86400);
    if ($diffDays < -1 || $diffDays > 7) continue;
    $seed = preg_replace('/[^A-Za-z0-9]/', '', $u['id']) ?: 'CUST';
    $code = $pre . '-' . strtoupper(substr($seed, -4)) . '-' . $year;
    $found = null;
    foreach ($db['coupons'] as $c) if (($c['code'] ?? '') === $code) { $found = $c; break; }
    if (!$found) {
      $found = ['id' => uid('c'), 'code' => $code, 'type' => 'percent', 'value' => $pct,
        'minOrder' => 10000, 'active' => true, 'kind' => $kind, 'forUser' => $u['id'],
        'year' => $year, 'title' => $title,
        'note' => ($kind === 'birthday'
          ? 'Birthday gift — 5% off your order, with love from Shivaa'
          : 'Anniversary gift — 5% off your order, with love from Shivaa'),
        'expiresAt' => date('c', $target + 10 * 86400), 'createdAt' => now_iso()];
      $db['coupons'][] = $found;
    }
    if (coupon_live($found)) $out[] = $found;
  }
  if ($out) db_save($DB_FILE, $db);
  return $out;
}
/* ═════════ v195 · Shivaa Black retail membership ═════════
   Ported from the v184–v186 line and reconciled with the current coupon system.
   - The signed-in member's card is the authority. Its 20% off the MAKING charges
     is computed from the card on every request (never stored as a public coupon).
   - coupon_resolve() is the ONE lookup used by coupons/validate and the order route.
     A Black card number can never fall through to a public coupon.
   - The claim collects the delivery address; the physical card ships FREE. */
function black_mobile($v): string {
  $d = substr(preg_replace('/\D/', '', is_scalar($v) ? (string)$v : ''), -10);
  return preg_match('/^[6-9]\d{9}$/', $d) ? $d : '';
}
function black_code_key($v): string {
  return strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', is_scalar($v) ? (string)$v : ''));
}
function black_card_active(array $card): bool {
  $until = strtotime((string)($card['expiresAt'] ?? ''));
  return $until !== false && $until >= time();
}
function black_card_bound_to_user(array $card, array $u): bool {
  $bound = black_mobile($card['mobile'] ?? '');
  $current = black_mobile($u['phone'] ?? '');
  return $bound !== '' && $current !== '' && hash_equals($bound, $current);
}
/* v229 — the member benefit is a setting, not a literal scattered through the
   site. 0 switches the discount off WITHOUT deleting anybody's card: the
   member number, the certificate and the account all stay exactly as they
   are, which is why this is a clamp and never a delete.
   Default 25 — the gap over the public MAKING20 offer the owner asked for. */
function black_pct_setting(array $db): int {
  $v = $db['settings']['blackDiscountPct'] ?? null;
  /* v230 (owner): "25% is a false claim — everywhere an offer is mentioned it
     must be 20% off making charges for prestigious members." The default ships
     at 20. The setting stays the owner's to change (Admin -> Settings, 0-40);
     what ships must match what the site has always said. */
  if ($v === null || $v === '' || is_array($v) || !is_numeric($v)) return 20;
  return max(0, min(40, (int)round((float)$v)));
}
function black_discount_pct(): int {
  if (!isset($GLOBALS['shv_black_pct'])) $GLOBALS['shv_black_pct'] = 25;
  return max(0, min(40, (int)$GLOBALS['shv_black_pct']));
}
/* v229 — add whole calendar months the way the six-month card already does:
   a 31st lands on the last day of a shorter month and never rolls over into
   the next one, so a renewal never quietly gifts or steals a day. */
function black_add_months(string $from, int $months): string {
  $start = new DateTimeImmutable($from);
  $day = (int)$start->format('d');
  $first = $start->modify('first day of this month')->modify('+' . max(1, $months) . ' months');
  $clamped = min($day, (int)$first->format('t'));
  return $first->setDate((int)$first->format('Y'), (int)$first->format('m'), $clamped)
               ->setTime((int)$start->format('H'), (int)$start->format('i'), (int)$start->format('S'))
               ->format('c');
}
function black_card_public(array $card): array {
  $out = $card;
  $out['program'] = 'Shivaa Black';
  $out['discountPct'] = black_discount_pct();
  $out['discountBasis'] = 'making-charges';
  $out['certificateTitle'] = 'Shivaa Family Prestigious Member';
  $out['status'] = black_card_active($card) ? 'active' : 'expired';
  $out['benefitActive'] = $out['status'] === 'active';
  /* v229 — the renewal facts travel with the card, so the page and the server
     can never disagree about whether the button exists. renewable = expired,
     or inside the last 30 days of validity. */
  $until = strtotime((string)($card['expiresAt'] ?? ''));
  $left = $until === false ? 0 : $until - time();
  $out['daysLeft'] = $left > 0 ? (int)floor($left / 86400) : 0;
  $out['renewals'] = (int)($card['renewals'] ?? 0);
  $out['renewable'] = $until !== false && $left <= 30 * 86400;
  return $out;
}
function black_six_month_expiry(string $issuedAt): string {
  $issued = new DateTimeImmutable($issuedAt);
  /* A calendar anniversary: 31 Aug becomes 28/29 Feb, never a PHP month-end roll-over. */
  $first = $issued->modify('first day of this month')->modify('+6 months');
  $day = min((int)$issued->format('d'), (int)$first->format('t'));
  return $first->setDate((int)$first->format('Y'), (int)$first->format('m'), $day)
               ->setTime((int)$issued->format('H'), (int)$issued->format('i'), (int)$issued->format('s'))
               ->format('c');
}
function black_unique_code(array $db): string {
  $used = [];
  foreach (($db['coupons'] ?? []) as $c) $used[black_code_key($c['code'] ?? '')] = true;
  foreach (($db['users'] ?? []) as $u) if (is_array($u['blackCard'] ?? null))
    $used[black_code_key($u['blackCard']['cardNumber'] ?? '')] = true;
  for ($try = 0; $try < 80; $try++) {
    $digits = '2020';                       // branded prefix: the Shivaa Black privilege
    for ($i = 0; $i < 12; $i++) $digits .= (string)random_int(0, 9);
    if (empty($used[$digits])) return implode(' ', str_split($digits, 4));
  }
  throw new RuntimeException('Could not allocate a unique Shivaa Black member code');
}
function black_unique_identity(array $db, string $prefix): string {
  $used = [];
  foreach (($db['users'] ?? []) as $u) {
    $bc = is_array($u['blackCard'] ?? null) ? $u['blackCard'] : [];
    foreach (['memberId', 'certificateNo'] as $k) if (!empty($bc[$k])) $used[(string)$bc[$k]] = true;
  }
  for ($try = 0; $try < 40; $try++) {
    $id = $prefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
    if (empty($used[$id])) return $id;
  }
  throw new RuntimeException('Could not allocate a unique membership identity');
}
/* The delivery address the card ships to. Validated on the server; the
   client's checks are only a convenience. */
function black_address_clean($a): array {
  if (!is_array($a)) jout(400, ['error' => 'Please add your delivery address for the free physical card.']);
  $txt = function ($v, int $max): string {
    return mb_substr(trim((string)preg_replace('/\s+/u', ' ', is_scalar($v) ? (string)$v : '')), 0, $max);
  };
  $out = [
    'name' => $txt($a['name'] ?? '', 80), 'phone' => black_mobile($a['phone'] ?? ''),
    'line1' => $txt($a['line1'] ?? '', 120), 'line2' => $txt($a['line2'] ?? '', 120),
    'city' => $txt($a['city'] ?? '', 60), 'state' => $txt($a['state'] ?? '', 60),
    'pincode' => preg_replace('/\D/', '', is_scalar($a['pincode'] ?? '') ? (string)$a['pincode'] : ''),
  ];
  if (mb_strlen($out['name']) < 2) jout(400, ['error' => 'Please enter the name the card should be issued to.']);
  if ($out['phone'] === '') jout(400, ['error' => 'Please enter a valid 10-digit mobile for delivery.']);
  if (mb_strlen($out['line1']) < 5) jout(400, ['error' => 'Please enter your house number and street.']);
  if (mb_strlen($out['city']) < 2 || mb_strlen($out['state']) < 2) jout(400, ['error' => 'Please enter your city and state.']);
  if (!preg_match('/^[1-9]\d{5}$/', $out['pincode'])) jout(400, ['error' => 'Please enter a valid 6-digit PIN code.']);
  return $out;
}
function black_delivery(array $address): array {
  /* Physical card, delivered FREE: no fee is ever charged for it. */
  return ['type' => 'physical-card', 'fee' => 0, 'status' => 'to-ship', 'address' => $address, 'addedAt' => now_iso()];
}
/* The canonical virtual coupon for the signed-in member. Computed from the card on
   every call: 20% off the making charges only, bound to the member's mobile, live
   for six months. Nothing is written to the public coupon list. */
function black_coupon_for_user(?array $u): ?array {
  if (!$u || ($u['role'] ?? 'customer') !== 'customer') return null;
  $card = is_array($u['blackCard'] ?? null) ? $u['blackCard'] : null;
  if (!$card || !black_card_bound_to_user($card, $u) || !black_card_active($card)) return null;
  $code = (string)($card['cardNumber'] ?? '');
  if (black_code_key($code) === '') return null;
  /* v229 — no coupon row is stored for a member, so moving the one setting
     moves every member at once: nothing to reissue, no card number changes. */
  $pct = black_discount_pct();
  return [
    'id' => (string)($card['couponId'] ?? ''), 'code' => $code, 'type' => 'percent', 'value' => $pct,
    'scope' => 'making', 'freeShipping' => false, 'minOrder' => 0, 'active' => true,
    'oncePerUser' => false, 'forNewUsers' => false, 'kind' => 'shivaa-black',
    'forUser' => (string)($u['id'] ?? ''), 'title' => 'Shivaa Black · ' . $pct . '% off making charges',
    'note' => 'Shivaa Black member card · ' . $pct . '% off the making charges only · six months',
    'expiresAt' => (string)($card['expiresAt'] ?? ''),
  ];
}
function premium_code_for_user(array $u): string {
  return 'SHV-P-' . strtoupper(substr(hash('sha256', 'premium|' . (string)($u['id'] ?? '')), 0, 8));
}
function premium_coupon_for_user(?array $u): ?array {
  if (!$u || ($u['role'] ?? 'customer') !== 'customer' || empty($u['premium'])) return null;
  return [
    'id' => 'prem-' . (string)($u['id'] ?? ''), 'code' => premium_code_for_user($u), 'type' => 'percent', 'value' => 20,
    'scope' => 'making', 'freeShipping' => false, 'minOrder' => 0, 'active' => true,
    'oncePerUser' => false, 'forNewUsers' => false, 'kind' => 'shivaa-premium',
    'forUser' => (string)($u['id'] ?? ''), 'title' => 'Shivaa Premium · 20% off making charges',
    'note' => 'Premium card · 20% off the making charges only · for life', 'expiresAt' => '',
  ];
}
function black_holder_name(array $body, array $u): string {
  $typed = is_scalar($body['name'] ?? null) ? trim((string)preg_replace('/\s+/u', ' ', (string)$body['name'])) : '';
  if (mb_strlen($typed) >= 2) return mb_substr($typed, 0, 60);
  $name = trim((string)($u['name'] ?? ''));
  return $name !== '' ? mb_substr($name, 0, 100) : 'Shivaa Member';
}
function black_code_reserved(array $db, $entered): bool {
  $key = black_code_key($entered);
  if ($key === '') return false;
  foreach (($db['users'] ?? []) as $row) {
    $card = is_array($row['blackCard'] ?? null) ? $row['blackCard'] : null;
    if ($card && black_code_key($card['cardNumber'] ?? '') === $key) return true;
  }
  return false;
}
/* The ONE coupon lookup (v195). Order: the member's own live card, then a Black
   code that belongs to any card (fails closed, never reinterpreted), then the
   ordinary coupon list exactly as before. */
function coupon_resolve(array $db, $entered, ?array $u): ?array {
  $typed = trim(is_scalar($entered) ? (string)$entered : '');
  if ($typed === '') return null;
  $black = black_coupon_for_user($u);
  if ($black && black_code_key($black['code']) === black_code_key($typed)) return $black;
  $prem = premium_coupon_for_user($u);
  if ($prem && black_code_key($prem['code']) === black_code_key($typed)) return $prem;
  if (black_code_reserved($db, $typed)) return null;
  foreach (($db['coupons'] ?? []) as $c) {
    if (strtoupper((string)($c['code'] ?? '')) !== strtoupper($typed)) continue;
    if (coupon_live($c) && coupon_for_user($c, $u)) return $c;
  }
  return null;
}

/* ═══ v229 — in-store purchase bills ═══════════════════════════════════════
   Customers buy at the counter and the paper bill stays with the owner. This
   is the owner-side vault for those papers. The customer side has exactly two
   verbs — VIEW and DOWNLOAD — and never sees the owner's private note.
   Nothing here is reachable by URL: files live outside the document root and
   are streamed by index through an authenticated route. */
function shv_bill_private_dir(): ?string {
  $docRoot = realpath(__DIR__);
  if ($docRoot === false) return null;
  $configured = getenv('SHIVAA_PRIVATE_BILLS_DIR');
  $dir = is_string($configured) && trim($configured) !== ''
    ? trim($configured)
    : dirname($docRoot) . DIRECTORY_SEPARATOR . '.shivaa-private-bills';
  if ($dir === '' || $dir[0] !== DIRECTORY_SEPARATOR) return null;
  if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
  if (is_link($dir)) return null;
  $real = realpath($dir);
  if ($real === false || $real === $docRoot || str_starts_with($real, $docRoot . DIRECTORY_SEPARATOR)) return null;
  if (!is_dir($real) || !is_writable($real)) return null;
  @chmod($real, 0700);
  $mode = @fileperms($real);
  if ($mode === false || (($mode & 0077) !== 0)) return null;
  return $real;
}
function shv_bill_detect_ext(string $head): ?string {
  if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return 'jpg';
  if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) return 'png';
  if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') return 'webp';
  if (strncmp($head, '%PDF-', 5) === 0) return 'pdf';
  return null;
}
function shv_bill_mime(string $ext): string {
  return ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
          'pdf' => 'application/pdf'][$ext] ?? 'application/octet-stream';
}
function shv_bill_store_upload(string $tmp): ?array {
  if (!is_file($tmp)) return null;
  $dir = shv_bill_private_dir();
  if ($dir === null) return null;
  $size = @filesize($tmp);
  if ($size === false || $size < 1 || $size > 8388608) return null;
  $head = (string)@file_get_contents($tmp, false, null, 0, 12);
  $kind = shv_bill_detect_ext($head);          // the content decides, never the filename
  if ($kind === null) return null;
  $name = 'bill_' . bin2hex(random_bytes(16)) . '.' . $kind;
  $dest = $dir . DIRECTORY_SEPARATOR . $name;
  if (!shv_store_upload($tmp, $dest) || !is_file($dest) || is_link($dest)) return null;
  @chmod($dest, 0600);
  $mode = @fileperms($dest);
  $storedHead = (string)@file_get_contents($dest, false, null, 0, 12);
  if ($mode === false || (($mode & 0077) !== 0) || shv_bill_detect_ext($storedHead) !== $kind) {
    @unlink($dest);
    return null;
  }
  return ['ref' => 'private-bills:' . $name, 'ext' => $kind, 'size' => (int)$size];
}
function shv_bill_resolve_ref(string $ref): ?array {
  if (preg_match('#\Aprivate-bills:(bill_[a-f0-9]{32}\.(?:jpg|png|webp|pdf))\z#', $ref) !== 1) return null;
  $dir = shv_bill_private_dir();
  if ($dir === null) return null;
  $name = substr($ref, strlen('private-bills:'));
  $candidate = $dir . DIRECTORY_SEPARATOR . $name;
  if (is_link($candidate) || !is_file($candidate)) return null;
  $real = realpath($candidate);
  if ($real === false || !str_starts_with($real, $dir . DIRECTORY_SEPARATOR)) return null;
  $pathExt = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
  $head = (string)@file_get_contents($real, false, null, 0, 12);
  $ext = shv_bill_detect_ext($head);           // re-checked on the way out
  if ($ext === null || $ext !== $pathExt) return null;
  $size = @filesize($real);
  if ($size === false || $size < 1) return null;
  return ['path' => $real, 'ext' => $ext, 'size' => (int)$size];
}
function shv_bill_unlink(string $ref): bool {
  $doc = shv_bill_resolve_ref($ref);
  if ($doc === null) return false;
  return @unlink($doc['path']);
}
/* One serialiser for both sides. $admin decides whether the owner's note, the
   customer's mobile and the stored reference leave the server at all — a
   shared serialiser that leaks one field to the wrong reader is how a private
   note ends up on a customer's screen. */
function bill_public(array $b, bool $admin = false): array {
  $files = [];
  foreach (($b['files'] ?? []) as $i => $f) {
    if (!is_array($f)) continue;
    $files[] = ['i' => (int)$i, 'ext' => (string)($f['ext'] ?? ''), 'size' => (int)($f['size'] ?? 0),
      'label' => (string)($f['label'] ?? ''), 'uploadedAt' => (string)($f['uploadedAt'] ?? '')];
  }
  $out = [
    'id' => (string)($b['id'] ?? ''),
    'billNo' => (string)($b['billNo'] ?? ''),
    'billDate' => (string)($b['billDate'] ?? ''),
    'store' => (string)($b['store'] ?? ''),
    'customerName' => (string)($b['customerName'] ?? ''),
    'amount' => (float)($b['amount'] ?? 0),
    'items' => (string)($b['items'] ?? ''),
    'files' => $files,
    'createdAt' => (string)($b['createdAt'] ?? ''),
    'updatedAt' => (string)($b['updatedAt'] ?? ''),
  ];
  if ($admin) {
    $out['phone'] = (string)($b['phone'] ?? '');
    $out['userId'] = (string)($b['userId'] ?? '');
    $out['notes'] = (string)($b['notes'] ?? '');
    $out['createdBy'] = (string)($b['createdBy'] ?? '');
    $out['source'] = (string)($b['source'] ?? 'manual');
    $out['externalId'] = (string)($b['externalId'] ?? '');
    $out['anonymizedAt'] = isset($b['anonymizedAt']) ? (string)$b['anonymizedAt'] : null;
  }
  return $out;
}
/* Whose bill is this? By account id when it is linked, otherwise by the last
   ten digits of the mobile written on the paper — hash_equals, so a timing
   probe cannot walk a phone number one digit at a time. */
function bills_for_user(array $db, array $u): array {
  $uid = (string)($u['id'] ?? '');
  $mobile = black_mobile($u['phone'] ?? '');
  $out = [];
  foreach (($db['storeBills'] ?? []) as $b) {
    if (!is_array($b)) continue;
    if ($uid !== '' && (string)($b['userId'] ?? '') === $uid) { $out[] = $b; continue; }
    $bp = black_mobile($b['phone'] ?? '');
    if ($mobile !== '' && $bp !== '' && hash_equals($mobile, $bp)) $out[] = $b;
  }
  usort($out, fn($a, $b2) => strcmp((string)($b2['billDate'] ?? ''), (string)($a['billDate'] ?? '')));
  return $out;
}
function bill_index(array $db, string $id): ?int {
  foreach (($db['storeBills'] ?? []) as $i => $b) if (is_array($b) && (string)($b['id'] ?? '') === $id) return (int)$i;
  return null;
}
/* Link a fresh bill to an existing retail account by the mobile on the paper,
   so a customer who registers later still finds their old purchases. */
function bill_link_user(array $db, array &$b): bool {
  if ((string)($b['userId'] ?? '') !== '') return false;
  $mobile = black_mobile($b['phone'] ?? '');
  if ($mobile === '') return false;
  foreach (($db['users'] ?? []) as $u) {
    if (($u['role'] ?? 'customer') !== 'customer') continue;
    if (hash_equals($mobile, black_mobile($u['phone'] ?? ''))) { $b['userId'] = (string)$u['id']; return true; }
  }
  return false;
}
function bill_clean(array $in, bool $create): array {
  $t = static function ($k, $max) use ($in): string {
    $v = $in[$k] ?? '';
    if (!is_scalar($v)) $v = '';
    $v = trim((string)$v);
    return $max > 0 ? mb_substr($v, 0, $max) : $v;
  };
  $row = ['error' => ''];
  $row['billNo'] = $t('billNo', 40);
  $row['store'] = $t('store', 120);
  if ($row['store'] === '') $row['store'] = 'Shivaa Jewels · Jaipur';
  $row['customerName'] = $t('customerName', 120);
  $row['items'] = $t('items', 600);
  $row['notes'] = $t('notes', 600);           // owner-side only — never in bill_public($b, false)
  $digits = preg_replace('/\D/', '', $t('phone', 24));
  $row['phone'] = strlen((string)$digits) > 10 ? substr((string)$digits, -10) : (string)$digits;
  $amt = $in['amount'] ?? '';
  $row['amount'] = is_numeric($amt) ? round(max(0.0, min(100000000.0, (float)$amt)), 2) : 0.0;
  $d = $t('billDate', 10);
  if ($d === '') $d = date('Y-m-d');
  $row['billDate'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
  if (!$create) return $row;
  if ($row['billNo'] === '') $row['error'] = 'The bill number is required — it is what the customer and your register both quote.';
  elseif ($row['customerName'] === '') $row['error'] = 'The customer name is required.';
  elseif (!preg_match('/^[6-9]\d{9}$/', $row['phone'])) $row['error'] = 'A valid 10-digit customer mobile is required — it is how the bill reaches the right account.';
  elseif ($row['billDate'] === '') $row['error'] = 'The bill date must look like 2026-05-06.';
  elseif (strcmp($row['billDate'], date('Y-m-d', time() + 86400)) > 0) $row['error'] = 'A bill date cannot be in the future.';
  return $row;
}
/* Turn $_FILES into stored rows. At most six files per bill, each at most
   8 MB. Over the cap the upload is REFUSED, not silently truncated: a bill
   missing its last page is worse than an error the owner can act on. */
function bill_files_from_upload(array $existing, int $cap = 6): ?array {
  $src = !empty($_FILES['files']) ? $_FILES['files'] : (!empty($_FILES['file']) ? $_FILES['file'] : null);
  if ($src === null) return $existing;
  $names = is_array($src['name'] ?? null)
    ? $src
    : ['name' => [$src['name'] ?? ''], 'tmp_name' => [$src['tmp_name'] ?? ''],
       'error' => [$src['error'] ?? 0], 'size' => [$src['size'] ?? 0]];
  $rows = $existing;
  $total = count($names['tmp_name'] ?? []);
  for ($i = 0; $i < $total; $i++) {
    if ((int)($names['error'][$i] ?? 0) !== UPLOAD_ERR_OK) continue;
    if (count($rows) >= $cap) return null;
    $stored = shv_bill_store_upload((string)$names['tmp_name'][$i]);
    if ($stored === null) return null;
    $label = mb_substr(basename((string)($names['name'][$i] ?? '')), 0, 80);
    $rows[] = ['ref' => $stored['ref'], 'ext' => $stored['ext'], 'size' => $stored['size'],
      'label' => $label, 'originalName' => $label, 'uploadedAt' => now_iso()];
  }
  return $rows;
}
/* v229 — erasure treats an in-store bill like an order: it is a GST/tax
   record, so the paper stays and the person leaves it. BOTH erasure routes
   call this, so a self-erase and an owner-side anonymise behave identically. */
function bills_anonymize(array &$db, string $uid, string $phoneLast): int {
  $n = 0;
  foreach (($db['storeBills'] ?? []) as $i => $b) {
    if (!is_array($b)) continue;
    $hitUid = $uid !== '' && (string)($b['userId'] ?? '') === $uid;
    $hitPhone = $phoneLast !== '' &&
      substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10) === $phoneLast;
    if (!$hitUid && !$hitPhone) continue;
    $db['storeBills'][$i]['customerName'] = 'Deleted customer';
    $db['storeBills'][$i]['phone'] = '';
    $db['storeBills'][$i]['userId'] = '';
    $db['storeBills'][$i]['notes'] = '';
    $db['storeBills'][$i]['anonymizedAt'] = now_iso();
    $n++;
  }
  return $n;
}

/* ═════════ router ═════════ */
$route = $_GET['__route'] ?? '';
$route = trim((string)$route, '/');
$method = $_SERVER['REQUEST_METHOD'];
// Browser writes may come only from this exact origin. Requests from CLI or
// server-to-server clients without Origin remain supported; the signed Cashfree
// webhook has its own independent verifier and does not use browser auth.
shv_guard_write_origin($route, $method);
// v82 — take the global write lock BEFORE the first read for integrity routes
shv_acquire_lock($DB_FILE, $route, $method);
hallmark_public_route($route, $method);
// Feature 2: current allowlisted settings only, before any legacy schema/rate
// defaults are added. This route is read-only and never queries a registry.
if ($route === 'trust') {
  if ($method !== 'GET') {
    header('Allow: GET');
    jout(405, ['error' => 'Business details are read-only.']);
  }
  jout(200, trust_profile(db_load($DB_FILE)));
}
$db = db_load($DB_FILE);
/* v229 — the Shivaa Black member percentage is ONE setting. It is resolved
   once per request, before the router, so the card, the certificate, the
   virtual coupon and the checkout maths can never disagree with each other. */
$GLOBALS['shv_black_pct'] = black_pct_setting($db);
/* auto-heal schema (old databases) so nothing ever fatals */
$db['otps'] = $db['otps'] ?? [];
foreach (['products','users','orders','partners','coupons','catalogs','reviews','settlements','serviceRequests','newsletter','contactMsgs','rateAlerts','pages','tokens','loginfails','bullionOrders','bullionSlips','bullionQuotes','metalOrders','customOrders','finaleEntries','finaleAttempts','securityLog','resetRate','pubRate','events','carts','khata','goldPurchases','karigars','jobWork','cashbook','refundRequests','savingsPlans','auditLog','bullionAlerts','rateLimit','storeBills','partnerWatch','partnerLimits'] as $__k) $db[$__k] = $db[$__k] ?? [];

/* v60 — lightweight audit trail for money/status actions */
function audit_log(array &$db, string $what, array $meta = []): void {
  $u = req_user($db);
  $db['auditLog'][] = ['id' => uid('al'), 'what' => substr($what, 0, 120), 'meta' => $meta,
    'by' => $u ? ($u['name'] ?? $u['id']) : 'system', 'at' => now_iso()];
  if (count($db['auditLog']) > 4000) $db['auditLog'] = array_slice($db['auditLog'], -4000);
}
if (!is_array($db['bullion'] ?? null) || !isset($db['bullion']['cash'])) {
  $db['bullion'] = ['cash' => [
    'goldImport995' => ['label' => 'Imported Gold 995 — CASH', 'purity' => '99.50%', 'buy' => 0, 'sell' => 0],
    'goldIndian' => ['label' => 'Indian Gold (IND) — CASH', 'purity' => '99.50%', 'buy' => 0, 'sell' => 0],
    'goldRef9930' => ['label' => 'Ref. Gold Local 99.30 — CASH', 'purity' => '99.30%', 'buy' => 0, 'sell' => 0],
  ], 'updatedAt' => now_iso()];
}
if (!isset($db['rates']['last'])) { $db['rates']['last'] = ['t' => '1970-01-01T00:00:00Z', 'gold24' => 0, 'gold22' => 0, 'gold18' => 0, 'silver' => 0, 'source' => 'unavailable']; $db['rates']['history'] = $db['rates']['history'] ?? []; }
foreach (['freeShipAbove' => 50000, 'shippingFee' => 250, 'jaipurPremium' => 55, 'gold24Premium' => 398, 'gold22Premium' => 398, 'jaipurSilverPremium' => 3, 'whatsapp' => '91890505921', 'metalFactor' => 0.92, 'finePurity' => '99.50%',
  /* v166 — "customers should only see the latest version of the website".
     ON (default): a device running an older release moves itself to the newest
     one as soon as the release check sees it (never over a form or a payment).
     OFF: the old quiet behaviour — the new release is picked up on the next
     visit, with no reload. Flipped by the owner in Admin → Settings. */
  'forceLatestVersion' => true] as $__k => $__v) if (!isset($db['settings'][$__k])) $db['settings'][$__k] = $__v;
/* v182 — auto-catalogue batch ledger */
if (!isset($db['catalogBatches']) || !is_array($db['catalogBatches'])) $db['catalogBatches'] = [];
/* v82 — hourly housekeeping so ephemeral collections never grow forever:
   expired bearer tokens, stale OTPs and old per-IP mail counters. Runs
   inside a request that already holds the EX write lock, at most once an
   hour, and saves immediately so no stale snapshot can be written later. */
$__nowT = time();
if (!empty($GLOBALS['__shv_lock']) && (int)($db['lastHousekeep'] ?? 0) < $__nowT - 3600) {
  $db['tokens']  = array_filter($db['tokens']  ?? [], fn($t) => (int)($t['exp'] ?? 0) > $__nowT);
  $db['otps']    = array_filter($db['otps']    ?? [], fn($o) => (int)($o['exp'] ?? 0) > $__nowT - 3600);
  if (!empty($db['mailRate'])) foreach ($db['mailRate'] as $ip => $hits)
    $db['mailRate'][$ip] = array_values(array_filter((array)$hits, fn($t) => (int)$t > $__nowT - 3600));
  $db['mailRate'] = array_filter($db['mailRate'] ?? [], fn($h) => count((array)$h) > 0);
  $db['lastHousekeep'] = $__nowT;
  db_save($DB_FILE, $db);
}
$changed = false;

/* v252 — shared helpers so GET /api/boot returns the exact same rate, public
   setting and active catalogue shapes as the six separate boot calls it
   replaces, in ONE PHP worker and ONE db load. */
function shv_rates_payload(array &$db, bool &$changed, string $dbFile): array {
  if (rates_stale($db)) { rates_refresh($db); $changed = true; }
  if ($changed) { db_save($dbFile, $db); $changed = false; }
  $last = $db['rates']['last'];
  $base = $last;
  if (!empty($db['rates']['override'])) { $base = array_merge($base, $db['rates']['override'], ['source' => 'override (admin)', 't' => now_iso()]); }
  $ancLevel = anchor_level($db);
  if (empty($db['rates']['override'])) $jaipur = jaipur_from_anchor($db, $ancLevel);
  else { $jaipur = current_rates($db); $ancLevel['mode'] = 'override'; }
  $liveMeta = ['live' => false, 'marketHours' => mcx_hours_open()];
  if (empty($db['rates']['override'])) {
    $lv = live_tick_quote($db);
    if ($lv) {
      $liveMeta = ['live' => true, 'liveAt' => $lv['at'], 'liveAgeMs' => $lv['ageMs'],
        'liveSource' => $lv['source'], 'marketOpen' => $lv['open'],
        'marketHours' => mcx_hours_open(),
        'liveChg' => ['goldPct' => $lv['goldChgPct'], 'silverPct' => $lv['silverChgPct']]];
    }
  } else { $liveMeta['override'] = true; }
  return array_merge($base, [
    'spot' => ['gold24' => $last['gold24'], 'gold22' => $last['gold22'], 'gold18' => $last['gold18'], 'silver' => $last['silver']],
    'jaipur' => $jaipur,
    'anchorLevel' => $ancLevel,
    'rtgs' => rtgs_strip($db),
    'premium' => ['gold22' => gold22_premium($db), 'gold24' => gold24_premium($db), 'gold' => (int)($db['settings']['jaipurPremium'] ?? 55), 'silver' => (double)($db['settings']['jaipurSilverPremium'] ?? 3)],
    'override' => $db['rates']['override'] ?? null,
    'history' => array_slice($db['rates']['history'] ?? [], -120),
    'health' => rates_health($db),
    'nextUpdateIn' => 60,
  ], $liveMeta);
}
function shv_settings_for_user(array $db, ?array $uSet): array {
  $raw = is_array($db['settings'] ?? null) ? $db['settings'] : [];
  if ($uSet && ($uSet['role'] ?? '') === 'admin') {
    /* v253 — billingSyncSecret is strictly write-only: never echo the raw HMAC
       key back over HTTP even to an admin tab; expose only a masked marker. */
    $hasBillingKey = trim((string)($raw['billingSyncSecret'] ?? '')) !== '';
    $raw['billingSyncConfigured'] = $hasBillingKey;
    if ($hasBillingKey) $raw['billingSyncSecret'] = '••••';
    else unset($raw['billingSyncSecret']);
    return $raw;
  }
  /* v253 — strip all billing-bridge configuration from public /boot & /settings. */
  foreach (['billingSyncSecret', 'billingSyncConfigured', 'billingAppUrl', 'billingWebhookUrl',
            'billingPushCustomers', 'billingPushLeads', 'billingPushOrders',
            'billingAcceptBills', 'billingAcceptStock'] as $bk) {
    unset($raw[$bk]);
  }
  $blockedSubs = ['secret', 'password', 'passwd', 'private', 'apikey', 'appkey', 'mpin',
    'relaykey', 'smskey', 'otpkey', 'authkey', 'clientsecret', 'accesstoken', 'gstapi', 'gstkey',
    'token', 'credential', 'webhooksecret', 'saltkey', 'salt', 'webhookpass', 'clientsecret'];
  $isSecretKey = static function ($k) use ($blockedSubs): bool {
    $k = strtolower((string)$k);
    foreach ($blockedSubs as $b) if (strpos($k, $b) !== false) return true;
    return false;
  };
  $sanitize = function ($v, $kk = null) use (&$sanitize, $isSecretKey) {
    if (is_array($v)) {
      $out = [];
      foreach ($v as $k2 => $vv) {
        if ($isSecretKey($k2)) continue;
        $out[$k2] = $sanitize($vv, $k2);
      }
      return $out;
    }
    if (is_string($v) && $kk !== null && stripos((string)$kk, 'url') !== false && preg_match('/[?&](key|token|secret)=/i', $v)) {
      $v = (string)preg_replace('/([?&])(key|token|secret)=[^&#]*/i', '$1$2=', $v);
    }
    return $v;
  };
  $pubSettings = $sanitize($raw);
  if (!empty($pubSettings['angelRelayStreamUrl'])) {
    $pubSettings['angelRelayStreamUrl'] = (string)preg_replace(
      '/([?&])key=[^&#]*/i', '$1key=', (string)$pubSettings['angelRelayStreamUrl']);
  }
  return $pubSettings;
}

try {
  /* ── v253 · two-way signed showroom billing bridge ── */
  shv_billing_handle_route($route, $method, $db, $DB_FILE);

  /* ── v252 · one-round-trip storefront boot ── */
  if ($route === 'boot' && $method === 'GET') {
    $ratesPayload = shv_rates_payload($db, $changed, $DB_FILE);
    $uBoot = req_user($db);
    $evBoot = $uBoot ? event_coupons_ensure($db, $uBoot) : [];
    $mePayload = ['user' => $uBoot ? pub_user($uBoot) : null, 'events' => $evBoot];
    $setPayload = shv_settings_for_user($db, $uBoot);
    $mcPayload = ['table' => $db['makingCharges'] ?? [], 'gst' => 3];
    $pList = array_values(array_filter($db['products'] ?? [], fn($x) => !empty($x['active'])));
    $camps = campaign_studs_catalog();
    $haveIds = []; $haveSkus = [];
    foreach ($pList as $lx) { $haveIds[$lx['id']] = true; if (!empty($lx['sku'])) $haveSkus[$lx['sku']] = true; }
    foreach ($camps as $cid => $cp) {
      if (empty($haveIds[$cid]) && empty($haveSkus[$cp['sku'] ?? ''])) $pList[] = $cp;
    }
    $R = current_rates($db);
    $pOut = [];
    foreach ($pList as $x) {
      $y = hallmark_product($x);
      $y['lessWeightG'] = $y['lessWeightG'] ?? 0;
      $y['wastagePct'] = $y['wastagePct'] ?? 8;
      $y['price'] = compute_price($x, $R);
      $pOut[] = $y;
    }
    if (!partner_is_approved($db, $uBoot)) {
      $catPayload = ['catalogs' => [], 'gated' => true];
    } else {
      $cList = $db['catalogs'] ?? [];
      usort($cList, fn($a, $b) => ($b['featured'] ? 1 : 0) - ($a['featured'] ? 1 : 0) ?: strcmp($b['addedAt'], $a['addedAt']));
      $catPayload = ['catalogs' => $cList];
    }
    $pgList = array_values(array_filter($db['pages'] ?? [], fn($x) => !empty($x['published'])));
    $pgPayload = ['pages' => array_map(fn($x) => ['title' => $x['title'], 'slug' => $x['slug'], 'updatedAt' => $x['updatedAt'] ?? ''], $pgList)];
    jout(200, [
      'ok' => true,
      'rel' => 254,
      'me' => $mePayload,
      'settings' => $setPayload,
      'mc' => $mcPayload,
      'prods' => ['products' => $pOut, 'rates' => $R],
      'cats' => $catPayload,
      'pages' => $pgPayload,
      'rates' => $ratesPayload,
    ]);
  }

  /* ── rates ── */
  if ($route === 'rates' && $method === 'GET') {
    jout(200, shv_rates_payload($db, $changed, $DB_FILE));
  }
  if ($route === 'rates/refresh' && $method === 'POST') {
    need_admin($db);
    rates_refresh($db);
    $db['rates']['last']['source'] .= ' (manual)';
    $changed = true; db_save($DB_FILE, $db);
    jout(200, $db['rates']['last']);
  }
  if ($route === 'rates/override' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    if (!empty($b['clear'])) $db['rates']['override'] = null;
    else {
      $g24 = (float)$b['gold24']; $sil = (float)$b['silver'];
      // v83 — a mistyped/zero override used to flow straight into pricing;
      // bounds are ₹/10 g gold and ₹/kg silver, wide enough for any real market.
      if (!is_finite($g24) || $g24 < 10000 || $g24 > 5000000) jout(400, ['error' => 'Gold 24K rate is outside a sane range (₹10,000–50,00,000 per 10 g)']);
      if (!is_finite($sil) || $sil < 1000 || $sil > 50000000) jout(400, ['error' => 'Silver rate is outside a sane range (₹1,000–5,00,00,000 per kg)']);
      $db['rates']['override'] = ['gold24' => (int)round($g24), 'gold22' => (int)round($g24 * PURITY_22),
                                  'gold18' => (int)round($g24 * PURITY_18), 'silver' => $sil];
    }
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'override' => $db['rates']['override']]);
  }
  if ($route === 'rates/alert' && $method === 'POST') {
    pub_rate($db, $DB_FILE, 'ratealert', 30);
    $b = body_json();
    $target = (float)($b['target'] ?? 0);
    if ($target <= 0 || $target > 100000000) jout(400, ['error' => 'Enter a valid target rate']);
    $email = filter_var((string)($b['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? substr((string)$b['email'], 0, 160) : '';
    $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    if ($email === '' && !preg_match('/^[6-9]\d{9}$/', $phone)) jout(400, ['error' => 'A valid email or 10-digit mobile is required']);  // v84
    $raRec = ['id' => uid('ra'), 'email' => $email,
      'phone' => preg_match('/^[6-9]\d{9}$/', $phone) ? $phone : '',
      'metal' => substr((string)($b['metal'] ?? ''), 0, 20), 'target' => $target,
      'productId' => substr((string)($b['productId'] ?? ''), 0, 40),
      'userId' => ($u = req_user($db)) ? $u['id'] : '', 'createdAt' => now_iso()];
    $db['rateAlerts'][] = $raRec;
    if (count($db['rateAlerts']) > 2000) $db['rateAlerts'] = array_slice($db['rateAlerts'], -2000);
    shv_billing_emit_lead($db, 'rate_alert', $raRec);
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }

  /* ── Feature 1: staff-entered piece HUIDs (never BIS verification) ── */
  if (preg_match('#^admin/products/([\w-]+)/hallmark$#', $route, $hm)) {
    need_admin($db);
    // v84 — only GET/PUT are understood here
    if (!in_array($method, ['GET', 'PUT'], true)) { header('Allow: GET, PUT'); jout(405, ['error' => 'Method not allowed']); }
    try {
      if ($method === 'GET') {
        foreach ($db['products'] as $p) if ($p['id'] === $hm[1]) {
          jout(200, ['productId' => $p['id'], 'name' => $p['name'], 'hallmark' => hallmark_staff_record($p)]);
        }
        jout(404, ['error' => 'Product not found.']);
      }
      if ($method === 'PUT') {
        $p = hallmark_save($DB_FILE, $hm[1], hallmark_request_body(100000));
        jout(200, ['hallmark' => hallmark_staff_record($p), 'product' => hallmark_product($p)]);
      }
      header('Allow: GET, PUT');
      jout(405, ['error' => 'Method not allowed.']);
    } catch (HallmarkProblem $e) { jout($e->httpStatus, ['error' => $e->getMessage()]); }
    catch (Throwable $e) { jout(500, ['error' => 'HUID records could not be saved. Reopen the editor and check before retrying.']); }
  }

  /* ── products ── */
  if ($route === 'products' && $method === 'GET') {
    foreach (['category', 'q', 'metal', 'tag'] as $__filter) {
      if (isset($_GET[$__filter]) && !is_string($_GET[$__filter])) {
        jout(400, ['error' => 'Invalid product filter']);
      }
    }
    $list = array_values(array_filter($db['products'], fn($x) => !empty($x['active'])));
    $camps = campaign_studs_catalog();
    // v164 — campaign twins only when the live db.json does not already carry
    // the real rows (code ships before the Catalogue Deploy): match by id OR
    // sku so the shop never renders a doubled Earrings grid. The db row — with
    // its live stock, ratings and staff HUIDs — always wins over the twin.
    $haveIds = []; $haveSkus = [];
    foreach ($list as $lx) { $haveIds[$lx['id']] = true; if (!empty($lx['sku'])) $haveSkus[$lx['sku']] = true; }
    foreach ($camps as $cid => $cp) {
      if (empty($haveIds[$cid]) && empty($haveSkus[$cp['sku'] ?? ''])) $list[] = $cp;
    }
    if (!empty($_GET['category'])) $list = array_values(array_filter($list, fn($x) => $x['category'] === $_GET['category']));
    if (!empty($_GET['q'])) { $s = strtolower($_GET['q']); $list = array_values(array_filter($list, fn($x) => str_contains(strtolower($x['name'] . ' ' . $x['category'] . ' ' . ($x['desc'] ?? '') . ' ' . implode(' ', $x['tags'] ?? [])), $s))); }
    if (!empty($_GET['metal'])) $list = array_values(array_filter($list, fn($x) => $x['metal'] === $_GET['metal']));
    if (!empty($_GET['tag'])) $list = array_values(array_filter($list, fn($x) => in_array($_GET['tag'], $x['tags'] ?? [])));
    $R = current_rates($db);
    $out = [];
    foreach ($list as $x) { $y = hallmark_product($x); $y['lessWeightG'] = $y['lessWeightG'] ?? 0; $y['wastagePct'] = $y['wastagePct'] ?? 8; $y['price'] = compute_price($x, $R); $out[] = $y; }
    jout(200, ['products' => $out, 'rates' => current_rates($db)]);
  }
  if (preg_match('#^products/([\w-]+)$#', $route, $m)) {
    $idx = null; foreach ($db['products'] as $i => $x) if ($x['id'] === $m[1]) $idx = $i;
    if ($method === 'GET') {
      if ($idx === null) {
        $camps = campaign_studs_catalog();
        if (isset($camps[$m[1]])) {
          // v164 — the fallback twins are full store-grade records now: the
          // same hallmark pass, the same defaults and the same priced
          // siblings as the db path, so the product page renders before the
          // Catalogue Deploy lands exactly as it renders after it. Reviews
          // read the live db rows (members can review the studs too) so a
          // twin never hides feedback left on the real piece.
          $R = current_rates($db);
          $p = hallmark_product($camps[$m[1]]);
          $p['lessWeightG'] = $p['lessWeightG'] ?? 0; $p['wastagePct'] = $p['wastagePct'] ?? 8;
          $p['price'] = compute_price($p, $R);
          $sim = [];
          foreach ($camps as $sid => $sp) {
            if ($sid === $m[1]) continue;
            $y = hallmark_product($sp); $y['price'] = compute_price($sp, $R); $sim[] = $y;
            if (count($sim) >= 4) break;
          }
          $rvw = array_values(array_filter($db['reviews'] ?? [], fn($r) => ($r['productId'] ?? '') === $m[1]));
          jout(200, ['product' => $p, 'rates' => current_rates($db), 'similar' => $sim, 'reviews' => $rvw]);
        }
        jout(404, ['error' => 'Not found']);   // v82 — never index with null
      }
      /* v182 — a staged (not-yet-approved) piece is invisible to shoppers:
         only an admin may open its page before the review-queue Approve tap. */
      if (empty($db['products'][$idx]['active'])) {
        $uPdp = req_user($db);
        if (!$uPdp || ($uPdp['role'] ?? '') !== 'admin') jout(404, ['error' => 'Not found']);
      }
      $R = current_rates($db);
      $similar = [];
      foreach ($db['products'] as $x) if ($x['category'] === $db['products'][$idx]['category'] && $x['id'] !== $m[1] && !empty($x['active'])) { $y = hallmark_product($x); $y['price'] = compute_price($x, $R); $similar[] = $y; if (count($similar) >= 4) break; }
      $reviews = array_values(array_filter($db['reviews'] ?? [], fn($r) => ($r['productId'] ?? '') === $m[1]));
      $p = hallmark_product($db['products'][$idx]); $p['price'] = compute_price($p, $R);
      jout(200, ['product' => $p, 'rates' => current_rates($db), 'similar' => $similar, 'reviews' => $reviews]);
    }
    if ($method === 'PUT') {
      need_admin($db);
      if ($idx === null) jout(404, ['error' => 'Not found']);
      $b = body_json();
      try { hallmark_guard_product_write($b); }
      catch (HallmarkProblem $e) { jout($e->httpStatus, ['error' => $e->getMessage()]); }
      shv_sanitize_product_media($b);   // v83 — strip attribute-breaking media URLs
      // v83 — identity/timestamps are server-owned; a PUT must never re-key
      // the row (two products sharing an id collapse every later lookup).
      unset($b['id'], $b['createdAt']);
      // v84 — only typed/clamped catalogue fields merge; unknown keys dropped
      $db['products'][$idx] = shv_sanitize_product_fields($b, $db['products'][$idx]);
      db_save($DB_FILE, $db); jout(200, hallmark_product($db['products'][$idx]));
    }
    if ($method === 'DELETE') {
      need_admin($db);
      $db['products'] = array_values(array_filter($db['products'], fn($x) => $x['id'] !== $m[1]));
      db_save($DB_FILE, $db); jout(200, ['ok' => true]);
    }
  }
  if ($route === 'products' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    try { hallmark_guard_product_write($b); }
    catch (HallmarkProblem $e) { jout($e->httpStatus, ['error' => $e->getMessage()]); }
    shv_sanitize_product_media($b);   // v83 — strip attribute-breaking media URLs
    unset($b['id'], $b['createdAt']);  // v83 — identity is server-minted
    $prod = shv_sanitize_product_fields($b);   // v84 — typed/clamped catalogue fields
    if (trim((string)($b['name'] ?? '')) === '') jout(400, ['error' => 'Product name required']);
    if (!isset($b['weightG']) || !is_numeric($b['weightG']) || (float)$b['weightG'] <= 0) jout(400, ['error' => 'Weight must be greater than 0']);
    if (empty($prod['images'])) jout(400, ['error' => 'Add at least one product picture']);
    $prod['createdAt'] = now_iso();
    $prod['active'] = $prod['active'] ?? true;
    $prod['rating'] = (float)($prod['rating'] ?? 4.6);
    $prod['reviews'] = (int)($prod['reviews'] ?? 0);
    $prod['id'] = uid('p');
    $db['products'][] = $prod; db_save($DB_FILE, $db); jout(200, hallmark_product($prod));
  }

  /* ── media upload (v36 — AI photoshoot shots + product videos) ── */
  if ($route === 'media' && $method === 'POST') {
    need_admin($db);
    if (empty($_FILES['file'])) jout(400, ['error' => 'No file field named "file"']);
    $f = $_FILES['file'];
    if ($f['error'] !== UPLOAD_ERR_OK) jout(400, ['error' => 'Upload failed (code ' . $f['error'] . ')']);
    if (($f['size'] ?? 0) > 26214400) jout(400, ['error' => 'File too large (max 25 MB)']);
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'webp']);
    $isVid = in_array($ext, ['mp4', 'webm', 'mov']);
    if (!$isImg && !$isVid) jout(400, ['error' => 'Only jpg/png/webp images or mp4/webm videos']);
    $head = (string)@file_get_contents($f['tmp_name'], false, null, 0, 12);
    $headOk = match ($ext) {
      'jpg', 'jpeg' => substr($head, 0, 3) === "\xFF\xD8\xFF",
      'png' => substr($head, 0, 8) === "\x89PNG\r\n\x1a\n",
      'webp' => substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP',
      'webm' => substr($head, 0, 4) === "\x1a\x45\xdf\xa3",
      'mp4', 'mov' => substr($head, 4, 4) === 'ftyp',
      default => false,
    };
    if (!$headOk) jout(400, ['error' => 'File content does not match its extension']);
    $cat = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($_POST['category'] ?? 'general'))) ?: 'general';
    $sub = $isVid ? 'videos' : 'designs';
    $dir = __DIR__ . '/uploads/' . $sub . '/' . $cat;
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = $cat . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) jout(500, ['error' => 'Could not save — check uploads/ permissions (755)']);
    jout(200, ['url' => '/uploads/' . $sub . '/' . $cat . '/' . $name, 'size' => (int)$f['size'], 'ext' => $ext]);
  }

  /* ═══ v182 · auto-catalogue intake & review queue (Phase 4) ═════════════
     The owner's flow (plan §3): raw drop → agent intake & metadata → import
     STAGED (active=0, status=pending_review) → owner reviews in Admin →
     Catalogue Intake → [Approve] flips active=1 and only then it appears on
     the site. NOTHING goes live without the owner's tap.
     Standing law enforced at this gate: weightG, purity and the weight source
     must come from the owner's sheet/tags — never invented. */
  if ($route === 'admin/catalogue/batch' && $method === 'POST') {
    $adm = need_admin($db);
    $b = body_json();
    $label = trim((string)($b['label'] ?? ''));
    if ($label === '') jout(400, ['error' => 'Batch label required (e.g. "Hitesh bhai rings — 67 pcs")']);
    $batch = ['id' => uid('cb'), 'label' => mb_substr($label, 0, 120), 'status' => 'intake',
      'counts' => ['total' => 0, 'pending' => 0, 'live' => 0, 'skipped' => 0],
      'createdBy' => (string)($adm['name'] ?? 'admin'), 'createdAt' => now_iso()];
    $db['catalogBatches'][] = $batch;
    audit_log($db, 'catalogue.batch.create', ['batchId' => $batch['id'], 'label' => $batch['label']]);
    db_save($DB_FILE, $db); jout(200, ['batch' => $batch]);
  }

  if ($route === 'admin/catalogue/upload' && $method === 'POST') {
    need_admin($db);
    $batchId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_POST['batchId'] ?? ''));
    if ($batchId === '') jout(400, ['error' => 'batchId required']);
    $known = false;
    foreach ($db['catalogBatches'] as $cb) if (is_array($cb) && ($cb['id'] ?? '') === $batchId) { $known = true; break; }
    if (!$known) jout(404, ['error' => 'Batch not found — create the batch first']);
    if (empty($_FILES['files'])) jout(400, ['error' => 'No files field named "files"']);
    $files = is_array($_FILES['files']['name'])
      ? $_FILES['files']
      : ['name' => [$_FILES['files']['name']], 'tmp_name' => [$_FILES['files']['tmp_name']],
         'error' => [$_FILES['files']['error']], 'size' => [$_FILES['files']['size']]];
    $dir = __DIR__ . '/uploads/catalogue/' . $batchId;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) jout(500, ['error' => 'Could not create uploads/catalogue — check uploads/ permissions (755)']);
    $urls = [];
    foreach ($files['name'] as $fi => $fname) {
      if (count($urls) >= 24) break;
      if (($files['error'][$fi] ?? 1) !== UPLOAD_ERR_OK) continue;
      if (($files['size'][$fi] ?? 0) > 8388608) continue;   // 8 MB per shot
      $ext = strtolower(pathinfo((string)$fname, PATHINFO_EXTENSION));
      if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) $ext = 'jpg';
      $head = (string)@file_get_contents($files['tmp_name'][$fi], false, null, 0, 12);
      $isImage = substr($head, 0, 3) === "\xFF\xD8\xFF" || substr($head, 0, 8) === "\x89PNG\r\n\x1a\n"
        || (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP');
      if (!$isImage) continue;
      $nm = 'cat_' . bin2hex(random_bytes(5)) . '.' . $ext;
      if (!shv_store_upload($files['tmp_name'][$fi], $dir . '/' . $nm)) continue;
      $urls[] = '/uploads/catalogue/' . $batchId . '/' . $nm;
    }
    if (!$urls) jout(400, ['error' => 'No valid image accepted (jpg/png/webp, ≤8 MB each, image content checked)']);
    jout(200, ['urls' => $urls, 'batchId' => $batchId]);
  }

  if ($route === 'admin/catalogue/import' && $method === 'POST') {
    $adm = need_admin($db);
    rate_block($db, 'cat-import', (string)($adm['id'] ?? 'admin'), 120, 3600);
    $b = body_json();
    $batchId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($b['batchId'] ?? ''));
    if ($batchId === '') jout(400, ['error' => 'batchId required']);
    $known = false;
    foreach ($db['catalogBatches'] as $cb) if (is_array($cb) && ($cb['id'] ?? '') === $batchId) { $known = true; break; }
    if (!$known) jout(404, ['error' => 'Batch not found — create the batch first']);
    $items = is_array($b['items'] ?? null) ? $b['items'] : [];
    if (!count($items)) jout(400, ['error' => 'items array required']);
    if (count($items) > 200) jout(400, ['error' => 'Too many items in one call (max 200 per chunk — the batch worker loops)']);
    $imported = [];
    $rejected = [];
    foreach ($items as $ii => $it) {
      if (!is_array($it)) { $rejected[] = ['index' => $ii, 'error' => 'item must be an object']; continue; }
      /* ── standing law: weight / purity / price facts come from the owner's
         sheet or tags. The importer REJECTS rows that do not declare them —
         nothing is ever invented or defaulted here. ── */
      $wsrc  = trim((string)($it['weightSource'] ?? ''));
      $purity = trim((string)($it['purity'] ?? ''));
      $w = $it['weightG'] ?? null;
      if (!is_numeric($w) || (float)$w <= 0) {
        $rejected[] = ['index' => $ii, 'error' => 'weightG must be > 0 and taken from the owner sheet/tag — weights are NEVER invented']; continue;
      }
      if ($purity === '') {
        $rejected[] = ['index' => $ii, 'error' => 'purity must come from the owner sheet/tag — purity is NEVER invented']; continue;
      }
      if ($wsrc === '') {
        $rejected[] = ['index' => $ii, 'error' => 'weightSource required — record which owner sheet/tag the weight came from']; continue;
      }
      if (trim((string)($it['name'] ?? '')) === '') {
        $rejected[] = ['index' => $ii, 'error' => 'name required']; continue;
      }
      shv_sanitize_product_media($it);
      if (empty($it['images'])) {
        $rejected[] = ['index' => $ii, 'error' => 'at least one image URL required (upload first)']; continue;
      }
      $prod = shv_sanitize_product_fields($it);
      $prod['id'] = uid('p');
      $prod['createdAt'] = now_iso();
      $prod['active'] = false;
      $prod['status'] = 'pending_review';
      $prod['batchId'] = $batchId;
      $prod['purity'] = mb_substr($purity, 0, 20);
      $prod['weightSource'] = mb_substr($wsrc, 0, 120);
      $prod['rating'] = 5.0;
      $prod['reviews'] = 0;
      if (!array_key_exists('stock', $it)) $prod['stock'] = 1;   // unique pieces by default
      $db['products'][] = $prod;
      $imported[] = ['id' => $prod['id'], 'name' => $prod['name']];
    }
    shv_catalog_refresh_batches($db);
    audit_log($db, 'catalogue.import', ['batchId' => $batchId, 'imported' => count($imported), 'rejected' => count($rejected)]);
    db_save($DB_FILE, $db);
    jout(200, ['imported' => count($imported), 'items' => $imported, 'rejected' => $rejected, 'batches' => $db['catalogBatches']]);
  }

  if ($route === 'admin/catalogue/queue' && $method === 'GET') {
    need_admin($db);
    $filter = (string)($_GET['status'] ?? 'pending_review');
    if (!in_array($filter, ['pending_review', 'live', 'skipped', 'all'], true)) $filter = 'pending_review';
    $batchF = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_GET['batchId'] ?? ''));
    $items = [];
    foreach (($db['products'] ?? []) as $p) {
      if (!is_array($p)) continue;
      $st = (string)($p['status'] ?? 'live');
      if ($filter !== 'all' && $st !== $filter) continue;
      if ($batchF !== '' && (string)($p['batchId'] ?? '') !== $batchF) continue;
      $items[] = $p;
    }
    $batches = [];
    foreach (($db['catalogBatches'] ?? []) as $bb) {
      if (!is_array($bb) || ($bb['id'] ?? '') === '') continue;
      $batches[] = shv_catalog_batch_view($bb, $db['products'] ?? []);
    }
    jout(200, ['items' => $items, 'batches' => $batches, 'filter' => $filter]);
  }

  if ($route === 'admin/catalogue/batches' && $method === 'GET') {
    need_admin($db);
    $batches = [];
    foreach (($db['catalogBatches'] ?? []) as $bb) {
      if (!is_array($bb) || ($bb['id'] ?? '') === '') continue;
      $batches[] = shv_catalog_batch_view($bb, $db['products'] ?? []);
    }
    jout(200, ['batches' => $batches]);
  }

  if ($route === 'admin/catalogue/approve' && $method === 'POST') {
    $adm = need_admin($db);
    $b = body_json();
    $ids = is_array($b['ids'] ?? null) ? array_values($b['ids']) : [];
    $batchAll = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($b['batchId'] ?? ''));
    $all = !empty($b['all']) && $batchAll !== '';
    if (!$ids && !$all) jout(400, ['error' => 'ids[] or {batchId, all:true} required']);
    $published = [];
    foreach ($db['products'] as &$p) {
      if (!is_array($p)) continue;
      $pid = (string)($p['id'] ?? '');
      $hit = $all
        ? ((string)($p['batchId'] ?? '') === $batchAll && (string)($p['status'] ?? '') === 'pending_review')
        : in_array($pid, $ids, true);
      if (!$hit) continue;
      $p['active'] = true;
      $p['status'] = 'live';
      $p['approvedAt'] = now_iso();
      $p['approvedBy'] = (string)($adm['name'] ?? 'admin');
      $published[] = $pid;
    }
    unset($p);
    shv_catalog_refresh_batches($db);
    if ($published) {
      audit_log($db, 'catalogue.approve', ['count' => count($published), 'batchId' => $batchAll, 'ids' => array_slice($published, 0, 50)]);
      db_save($DB_FILE, $db);
    }
    jout(200, ['published' => $published, 'batches' => $db['catalogBatches']]);
  }

  if ($route === 'admin/catalogue/skip' && $method === 'POST') {
    $adm = need_admin($db);
    $b = body_json();
    $ids = is_array($b['ids'] ?? null) ? array_values($b['ids']) : [];
    if (!$ids) jout(400, ['error' => 'ids[] required']);
    $skipped = [];
    foreach ($db['products'] as &$p) {
      if (!is_array($p)) continue;
      $pid = (string)($p['id'] ?? '');
      if (!in_array($pid, $ids, true)) continue;
      $p['active'] = false;
      $p['status'] = 'skipped';
      $skipped[] = $pid;
    }
    unset($p);
    shv_catalog_refresh_batches($db);
    if ($skipped) {
      audit_log($db, 'catalogue.skip', ['count' => count($skipped), 'ids' => array_slice($skipped, 0, 50)]);
      db_save($DB_FILE, $db);
    }
    jout(200, ['skipped' => $skipped, 'batches' => $db['catalogBatches']]);
  }

  /* ── making charges ── */
  if ($route === 'making-charges' && $method === 'GET') jout(200, ['table' => $db['makingCharges'], 'gst' => 3]);
  if ($route === 'making-charges' && $method === 'PUT') {
    need_admin($db);
    // v84 — the chart is displayed to B2B partners; validate its shape so a
    // corrupt/hostile body can't push nested objects or NaN into the board.
    $in = body_json()['table'] ?? [];
    if (!is_array($in)) jout(400, ['error' => 'table must be a list']);
    if (count($in) > 100) jout(400, ['error' => 'Too many rows (max 100)']);
    $cleanTable = [];
    foreach ($in as $row) {
      if (!is_array($row)) continue;
      $cr = [];
      foreach ($row as $k => $v) {
        $k = preg_replace('/[^\w-]/', '', (string)$k);
        if ($k === '' || strlen($k) > 24) continue;
        if (is_string($v)) $cr[$k] = mb_substr(trim($v), 0, 60);
        elseif (is_bool($v)) $cr[$k] = $v;
        elseif (is_numeric($v)) {
          $nv = (float)$v;
          if (!is_finite($nv) || $nv < -1000000 || $nv > 100000000) jout(400, ['error' => 'A charge value is out of range']);
          $cr[$k] = $nv;
        }
      }
      $cleanTable[] = $cr;
    }
    $db['makingCharges'] = $cleanTable;
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }

  /* ── auth (with OTP) ── */
  function shivaa_sms_log(array &$db, array $r): void {   // v33 — gateway health trail for the admin panel
    $s = $db['sms'] ?? ['sent' => 0, 'ok' => 0, 'lastErr' => null, 'lastAt' => null];
    $s['sent']++;
    if (!empty($r['ok'])) $s['ok']++;
    else { $s['lastErr'] = cut500((string)($r['error'] ?? 'unknown')); $s['lastResp'] = cut500((string)($r['response'] ?? '')); }
    $s['lastAt'] = now_iso(); $s['provider'] = $r['provider'] ?? null; $s['mode'] = $r['mode'] ?? null;
    $db['sms'] = $s;
  }
  /* ── v48 — one-time code delivery ───────────────────────────────────
     SMS when a gateway is configured and accepts the message, otherwise
     EMAIL to the account's own address (or, for a new registration, the
     address the person just typed). The code is NEVER returned to the
     caller — that was the account-takeover hole of v33…v47.
     ─────────────────────────────────────────────────────────────────── */
  /* v57: customer login/KYC/reset codes are short 4-digit PINs — easy to read
     aloud and type on a jewellery-counter phone (gateway arrives in v58). */
  function otp_new_code(): string { return str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT); }
  /* v82 — one-time codes may appear in HTTP responses ONLY on a genuine
     local/preview build. On a public host (Hostinger) it would let anyone
     request a code for ANY mobile and read it straight out of the response,
     then sign in / reset that account — full takeover. A marker file is an
     explicit owner opt-in; loopback and the CLI/preview are local by nature. */
  function shv_dev_mode(): bool {
    if (PHP_SAPI === 'cli') return true;
    if (is_file(__DIR__ . '/data/.otp-dev-mode')) return true;
    $ra = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ra === '127.0.0.1' || $ra === '::1' || $ra === '0.0.0.0';
  }
  function otp_deliver(array &$db, string $phone, string $code, string $email, string $purpose, string $name = ''): array {
    global $DB_FILE;                       // this runs in function scope
    $sms = shivaa_sms_send($phone, $code);
    shivaa_sms_log($db, $sms);
    /* No SMS gateway configured ("demo" build). On a LOCAL/preview build the
       code is returned on screen so previews work. On a PUBLIC host it must
       fall through to the email fallback (the v48 takeover fix) instead. */
    if (($sms['mode'] ?? '') === 'demo') {
      if (shv_dev_mode()) {
        return ['ok' => true, 'channel' => 'sms', 'mode' => 'demo',
                'devCode' => $code, 'masked' => '+91 ••••••' . substr($phone, -4)];
      }
      $sms = ['mode' => 'demo', 'ok' => false, 'error' => 'no SMS gateway configured'];
    }
    if (($sms['mode'] ?? '') === 'live' && !empty($sms['ok'])) {
      return ['ok' => true, 'channel' => 'sms', 'mode' => 'live', 'masked' => '+91 ••••••' . substr($phone, -4)];
    }
    if ($email === '') {
      return ['ok' => false, 'channel' => 'none',
              'error' => 'SMS failed: ' . cut500((string)($sms['error'] ?? 'unknown')) . ' and no fallback email is on file'];
    }
    /* email fallback — capped per IP so the site cannot be used as a relay */
    $ip = client_ip();
    $ip = trim(explode(',', $ip)[0]);
    $now = time();
    $hits = array_values(array_filter($db['mailRate'][$ip] ?? [], fn($t) => (int)$t > $now - 3600));
    if (count($hits) >= 12) {
      $db['mailRate'][$ip] = $hits; db_save($DB_FILE, $db);
      return ['ok' => false, 'channel' => 'none', 'error' => 'too many codes requested from this connection in the last hour'];
    }
    $hits[] = $now; $db['mailRate'][$ip] = $hits;

    $m = shivaa_mail_send($email, $code, $purpose === 'reset' ? 'reset' : 'verify', $name);
    $db['mail'] = $db['mail'] ?? ['sent' => 0, 'ok' => 0, 'lastErr' => null, 'lastAt' => null];
    $db['mail']['sent'] = (int)$db['mail']['sent'] + 1;
    if (!empty($m['ok'])) $db['mail']['ok'] = (int)$db['mail']['ok'] + 1;
    else $db['mail']['lastErr'] = cut500((string)($m['error'] ?? 'unknown'));
    $db['mail']['lastAt'] = now_iso();
    $db['mail']['lastTo'] = $m['to'] ?? '';

    if (!empty($m['ok'])) return ['ok' => true, 'channel' => 'email', 'masked' => (string)$m['to'], 'name' => $name];
    $why = (($sms['mode'] ?? '') === 'live' && empty($sms['ok']))
      ? 'SMS failed: ' . cut500((string)($sms['error'] ?? 'unknown'))
      : 'email failed: ' . cut500((string)($m['error'] ?? 'unknown'));
    return ['ok' => false, 'channel' => 'none', 'error' => $why];
  }
  /* the account owner's address for a mobile number ('' when unknown) */
  function otp_email_for_phone(array $db, string $phone): string {
    foreach (($db['users'] ?? []) as $u) {
      if (substr(preg_replace('/\D/', '', (string)($u['phone'] ?? '')), -10) === $phone) {
        return strtolower(trim((string)($u['email'] ?? '')));
      }
    }
    return '';
  }
  function otp_name_for_phone(array $db, string $phone): string {
    foreach (($db['users'] ?? []) as $u) {
      if (substr(preg_replace('/\D/', '', (string)($u['phone'] ?? '')), -10) === $phone) return trim((string)($u['name'] ?? ''));
    }
    return '';
  }
  /* v83 — a phone-verification code is single-use: the moment registration,
     partner KYC application or the existing-account auto-sign-in accepts it,
     it is burned. Previously the same verified code stayed valid for an hour
     and could be replayed against register, the login door and partner apply. */
  function otp_consume_verified(array &$db, string $phone): void {
    if (!is_array($db['otps'] ?? null)) return;
    foreach ($db['otps'] as &$oRec) {
      if (($oRec['phone'] ?? '') === $phone && ($oRec['purpose'] ?? 'login') !== 'reset'
          && !empty($oRec['verified']) && empty($oRec['consumedByLogin'])) {
        $oRec['consumedByLogin'] = true;
      }
    }
    unset($oRec);
  }
  function otp_dest_hint(array $d): string {
    return $d['channel'] === 'email' ? ('the email address ' . $d['masked']) : ('the mobile ' . $d['masked']);
  }

  if ($route === 'auth/send-otp' && $method === 'POST') {
    $b = body_json();
    $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    if (!preg_match('#^[6-9]\d{9}$#', $phone)) jout(400, ['error' => 'Enter a valid 10-digit Indian mobile']);
    // v81 — per-connection SMS cap: without this, a script could request
    // codes for thousands of different numbers (SMS cost / spam bombing).
    rate_block($db, 'otp-send-ip', client_ip(), 14, 3600, 1800, 'Too many OTP requests from this connection — try again later.');
    rate_block($db, 'otp-send-phone', $phone, 8, 3600, 1800, 'Too many OTP requests for this number — try again in 30 minutes.');
    foreach (($db['otps'] ?? []) as $o) if ($o['phone'] === $phone && time() - $o['at'] < 30) jout(429, ['error' => 'Wait 30 seconds between OTP requests', 'retryAfter' => 30 - (time() - $o['at'])]);
    /* v56 — OTP goes to EVERY valid mobile number, registered or not.
       Existing accounts: SMS first, email fallback to the account address.
       Brand-new numbers: SMS (or the on-screen code in demo builds); after
       the code verifies, the client collects name / DOB / place once. */
    $dest = otp_email_for_phone($db, $phone);
    $hasAccount = $dest !== '';
    $typed = strtolower(trim((string)($b['email'] ?? '')));
    $toNew = false;
    if ($dest === '' && filter_var($typed, FILTER_VALIDATE_EMAIL)) { $dest = $typed; $toNew = true; }

    $code = (string)otp_new_code();
    $db['otps'] = array_values(array_filter($db['otps'] ?? [], fn($o) => $o['exp'] > time() - 3600));
    $db['otps'][] = ['phone' => $phone, 'hash' => hash('sha256', 'shv' . $phone . $code), 'exp' => time() + 300, 'tries' => 0, 'at' => time(), 'verified' => false, 'email' => $dest];
    $d = otp_deliver($db, $phone, $code, $dest, 'verify', $hasAccount ? otp_name_for_phone($db, $phone) : '');
    db_save($DB_FILE, $db);
    if (empty($d['ok'])) jout(502, ['error' => 'The code could not be sent just now — please retry in a minute, or WhatsApp +91 89050 05921.', 'channel' => $d['channel'] ?? 'none', 'configured' => (bool)shivaa_sms_config()]);
    jout(200, ['ok' => true, 'sent' => true, 'via' => $d['channel'], 'masked' => $d['masked'],
               'hasAccount' => $hasAccount && !$toNew,
               'devCode' => $d['devCode'] ?? null,
               'message' => 'A 4-digit code is on its way to ' . otp_dest_hint($d) . '.']);
  }
  if ($route === 'auth/otp-login' && $method === 'POST') {
    $b = body_json();
    $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    if (preg_match('#^[6-9]\d{9}$#', $phone)) {
      // v81 — throttle code guessing across OTPs and connections
      rate_block($db, 'otp-try-ip', client_ip(), 40, 3600, 900, 'Too many code attempts from this connection — request a new code later.');
      rate_block($db, 'otp-try-phone', $phone, 18, 3600, 900, 'Too many code attempts for this number — request a new code later.');
    } else jout(400, ['error' => 'Enter a valid 10-digit mobile']);
    $found = null;
    for ($i = count($db['otps'] ?? []) - 1; $i >= 0; $i--) if ($db['otps'][$i]['phone'] === $phone && ($db['otps'][$i]['purpose'] ?? 'login') !== 'reset') { $found = $i; break; }
    if ($found === null) jout(400, ['error' => 'Request an OTP first']);
    $o = &$db['otps'][$found];
    if ($o['exp'] < time()) jout(400, ['error' => 'OTP expired — request a new one']);
    if (!empty($o['consumedByLogin'])) jout(400, ['error' => 'That code was already used — request a new one']);
    if ($o['tries'] >= 5) jout(429, ['error' => 'Too many attempts — request a new OTP']);
    $o['tries']++;
    if (!hash_equals((string)$o['hash'], hash('sha256', 'shv' . $phone . (string)($b['code'] ?? '')))) { db_save($DB_FILE, $db); jout(400, ['error' => 'Incorrect OTP']); }
    $o['verified'] = true;
    unset($db['rateLimit']['otp-try-ip|' . client_ip()], $db['rateLimit']['otp-try-phone|' . $phone]);
    // v85 — find the account BEFORE consuming the code. Marking a code
    // consumed for a brand-new number made /auth/register reject the details
    // form ("Verify your phone with OTP first") — new customers could never
    // complete sign-up through the Passport sheet. For an unknown number we
    // leave the record verified (but unconsumed) so registration can use it
    // once; the register route burns it and enforces single use.
    $loginUser = null;
    foreach ($db['users'] as $uL) if (substr(preg_replace('/\D/', '', (string)($uL['phone'] ?? '')), -10) === $phone) { $loginUser = $uL; break; }
    if ($loginUser) {
      // v82 — single-use: a code cannot be replayed within its 5-minute window.
      $o['consumedByLogin'] = true;
      $tk = issue_token($db, $loginUser);
      shv_billing_link_user_bills($db, $loginUser);
      shv_billing_emit_customer($db, $loginUser, 'customer.created', true);
      db_save($DB_FILE, $db);
      jout(200, ['token' => $tk, 'user' => pub_user($loginUser)]);
    }
    $o['verified'] = true;   // new number: verified, awaiting the one-time details step
    db_save($DB_FILE, $db);
    jout(404, ['error' => 'No account with this number — please register first', 'newNumber' => true]);
  }
  if ($route === 'auth/register' && $method === 'POST') {
    $b = body_json();
    if (empty($b['name'])) jout(400, ['error' => 'Name is required']);
    $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    if (!preg_match('#^[6-9]\d{9}$#', $phone)) jout(400, ['error' => 'Valid 10-digit phone required']);
    if (!empty($b['password']) && strlen((string)$b['password']) < 8) jout(400, ['error' => 'Password must be at least 8 characters']);
    if (strlen((string)($b['password'] ?? '')) > 4096) jout(400, ['error' => 'Password is too long']);
    $otpOk = false;
    foreach (($db['otps'] ?? []) as $o) if ($o['phone'] === $phone && ($o['purpose'] ?? 'login') !== 'reset' && !empty($o['verified']) && empty($o['consumedByLogin']) && $o['exp'] > time() - 3600) $otpOk = true;
    if (!$otpOk) jout(400, ['error' => 'Verify your phone with OTP first']);
    /* v254 \u00b7 DPDP Act 2023 \u2014 age gate: registration requires date of birth and
       an explicit 18+ confirmation. Under-18 users cannot create an account
       (parental consent is required under DPDP; the shop does not process
       minors' data). The DOB is validated server-side \u2014 a crafted request
       cannot dodge it. */
    $dobRaw = trim((string)($b['dob'] ?? ''));
    if ($dobRaw === '') jout(400, ['error' => 'Date of birth is required \u2014 Shivaa accounts are for customers aged 18 or above.']);
    $dobTs = strtotime($dobRaw);
    if ($dobTs === false || $dobTs > time()) jout(400, ['error' => 'Enter a valid date of birth.']);
    $ageYears = (int)floor((time() - $dobTs) / (365.25 * 24 * 3600));
    if ($ageYears < 18) jout(400, ['error' => 'Shivaa accounts are for customers aged 18 or above. If you are under 18, please ask a parent or guardian to shop with you.']);
    if (empty($b['ageConfirmed'])) jout(400, ['error' => 'Please confirm you are 18 or older to create an account.']);
    if (empty($b['termsAccepted'])) jout(400, ['error' => 'Please accept the Terms of Sale and Privacy Policy to create an account.']);
    /* one account per mobile — the OTP already proves possession */
    foreach ($db['users'] as $uE) if (substr(preg_replace('/\D/', '', (string)($uE['phone'] ?? '')), -10) === $phone) {
      otp_consume_verified($db, $phone);   // v83 — burn the code on use
      $tk = issue_token($db, $uE); db_save($DB_FILE, $db); jout(200, ['token' => $tk, 'user' => pub_user($uE)]);
    }
    /* v56 mobile-first sign-up: email & password are optional. Missing email
       gets a non-routable synthetic address keyed to the verified number; a
       missing password becomes a random secret (OTP remains the login door). */
    $email = strtolower(trim((string)($b['email'] ?? '')));
    if ($email !== '') {
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) jout(400, ['error' => 'That email does not look valid']);
      foreach ($db['users'] as $u) if (strtolower($u['email']) === $email) jout(409, ['error' => 'Email already registered']);
    } else {
      $email = $phone . '@phone.shivaa.in';
    }
    $pass = !empty($b['password']) ? (string)$b['password'] : bin2hex(random_bytes(16));
    /* one-time personal details (name/DOB/place form) */
    $profile = is_array($b['profile'] ?? null) ? $b['profile'] : [];
    foreach (['dob', 'anniversary', 'gender', 'city'] as $pk) {
      if (isset($b[$pk])) $profile[$pk] = $b[$pk];
    }
    foreach ($profile as $pk => $pv) {
      if (!in_array($pk, ['dob', 'anniversary', 'gender', 'city'], true)) { unset($profile[$pk]); continue; }
      $profile[$pk] = mb_substr(trim((string)$pv), 0, 40);
    }
    $profile = array_filter($profile, fn($v) => $v !== '');
    $ref = strtoupper((string)($b['ref'] ?? ''));
    /* v254 \u00b7 DPDP consent record \u2014 when the customer consented, to which
       policy version, and that age was verified. Kept on the user row so a
       future audit can prove consent was taken before processing. */
    $consent = ['at' => now_iso(), 'policy' => 'v254', 'ageVerified' => true, 'dob' => date('Y-m-d', $dobTs)];
    $u = ['id' => uid('u'), 'name' => cut500(trim((string)$b['name'])), 'email' => strtolower($email), 'phone' => $phone,
          'passHash' => pw_hash($pass), 'role' => 'customer',
          'loyaltyPoints' => 120, 'wishlist' => [], 'createdAt' => now_iso(), 'consent' => $consent,
          'referralCode' => 'SH' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)),
          'referredBy' => preg_match('/^SH[A-Z0-9]{5}$/', $ref) ? $ref : null];
    if ($profile) $u['profile'] = $profile;
    $db['users'][] = $u;
    otp_consume_verified($db, $phone);   // v83 — burn the code on use
    shv_billing_link_user_bills($db, $u);
    shv_billing_emit_customer($db, $u, 'customer.created');
    $tk = issue_token($db, $u);
    db_save($DB_FILE, $db); jout(200, ['token' => $tk, 'user' => pub_user($u)]);
  }
  if ($route === 'auth/login' && $method === 'POST') {
    $b = body_json();
    $ip = client_ip();
    $email = strtolower(trim((string)($b['email'] ?? '')));
    // v81 — two independent doors: a per-connection cap (stops password spray
    // against many / non-existent accounts) and an account cap (stops
    // guessing from rotating IPs/VPNs).
    rate_block($db, 'login-ip', $ip, 20, 900, 900, 'Too many sign-in attempts from this connection — wait 15 minutes.');
    $acctRec = $db['loginfails']['acct|' . $email] ?? ['n' => 0, 'until' => 0];
    if (($acctRec['until'] ?? 0) > time()) jout(429, ['error' => 'Too many attempts — try again in 15 minutes']);
    $matched = null;
    foreach ($db['users'] as $u) if (strtolower($u['email']) === $email) { $matched = $u; break; }
    $__rehash = false;
    // v83 — spend a bcrypt comparison even when the account does not exist,
    // so response timing cannot be used to enumerate registered emails.
    if (!$matched) {
      password_verify((string)($b['password'] ?? ''), '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');
    }
    if ($matched && pw_verify($matched, (string)($b['password'] ?? ''), $__rehash)) {
      $u = $matched;
      if ($__rehash) {
        foreach ($db['users'] as $__i => $__uu) if ($__uu['id'] === $u['id']) {
          $db['users'][$__i]['passHash'] = pw_hash((string)($b['password'] ?? ''));
          unset($db['users'][$__i]['salt']);
        }
      }
      unset($db['loginfails']['acct|' . $email]);
      // v81: deliberately keep the IP sliding window on success — clearing it
      // would let an attacker reset their own spray budget with one good login.
      /* v51 hardening: admin sign-ins are audited so the owner can see
         every successful admin login (who + when + from where). */
      if (($u['role'] ?? '') === 'admin') {
        $db['securityLog'] = $db['securityLog'] ?? [];
        $db['securityLog'][] = ['at' => now_iso(), 'event' => 'admin-login',
                                'email' => $u['email'] ?? '', 'ip' => $ip];
        if (count($db['securityLog']) > 400) $db['securityLog'] = array_slice($db['securityLog'], -400);
      }
      $tk = issue_token($db, $u); db_save($DB_FILE, $db);
      jout(200, ['token' => $tk, 'user' => pub_user($u)]);
    }
    // failed: account counter only for accounts that exist (don't create
    // lockout rows for random addresses); IP counter always ticks
    if ($matched) {
      $acctRec['n'] = ($acctRec['n'] ?? 0) + 1;
      if ($acctRec['n'] >= 8) {
        $acctRec['until'] = time() + 900; $acctRec['n'] = 0;
        $db['securityLog'] = $db['securityLog'] ?? [];
        $db['securityLog'][] = ['at' => now_iso(), 'event' => 'login-lockout', 'email' => $email, 'ip' => $ip];
        if (count($db['securityLog']) > 400) $db['securityLog'] = array_slice($db['securityLog'], -400);
      }
      $db['loginfails']['acct|' . $email] = $acctRec;
    }
    db_save($DB_FILE, $db);
    // identical response whether or not the email exists (no enumeration)
    jout(401, ['error' => 'Invalid email or password']);
  }
  /* ── password reset & change (v45) ───────────────────────────────────
     The site had no way to recover a password: only a signed-in admin
     could set someone else's, so the owner themselves could get locked
     out with no way back in. Three doors now exist, in order of what a
     real person has available:

       1. auth/reset/start + auth/reset/confirm — email → 4-digit OTP to
          the account's REGISTERED MOBILE (possession factor) → new
          password. Works for admin accounts too. Never reveals whether
          an email exists. Every existing session token for that account
          is revoked on success, so a stolen session cannot survive.
       2. auth/change-password — signed in already? change it with the
          current password; other sessions are dropped, this one stays.
       3. admin-reset.php (shipped as a separate break-glass file) — for
          when the SIM/SMS is unavailable. One-time, key-gated, deletes
          itself. Nothing about it lives in this API.

     Every event is written to db['securityLog'] with time, role and IP.
     ──────────────────────────────────────────────────────────────────── */
  if ($route === 'auth/reset/start' && $method === 'POST') {
    if (($db['settings']['otpReset'] ?? true) === false) {
      jout(403, ['error' => 'Password reset by SMS is switched off on this site — please contact the owner, or use the admin-reset.php recovery file on the server.']);
    }
    /* v227 — the identifier may be the account's mobile number (default) or
       its email. Both close the same door and both deliver the code to the
       account's registered mobile, so the possession factor never changes. */
    $rb = body_json();
    $email = strtolower(trim((string)($rb['email'] ?? '')));
    $wantPhone = substr(preg_replace('/\D/', '', (string)($rb['phone'] ?? '')), -10);
    $byPhone = ($email === '' && preg_match('#^[6-9]\d{9}$#', $wantPhone));
    if (!$byPhone && ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
      jout(400, ['error' => 'Enter the 10-digit mobile number on your account, or its email address']);
    }
    rate_block($db, 'reset-ip', client_ip(), 15, 3600, 1800, 'Too many reset requests from this connection — try again later.');
    // The reply is deliberately identical whether or not the account exists.
    $generic = ['ok' => true, 'sent' => true,
                'message' => $byPhone
                  ? 'If that mobile number has a Shivaa account, a 4-digit code is on its way to it.'
                  : 'If that email has a Shivaa account, a 4-digit code is on its way to the registered mobile number.'];
    $helpNote = 'No mobile on file, or no SMS arriving? Use the admin-reset.php recovery file in your hosting panel, or WhatsApp +91 89050 05921.';

    $now = time();
    /* one counter per identifier: a shopper retrying with the number cannot be
       throttled by someone else's email, and vice versa */
    $rateKey = $byPhone ? ('ph:' . $wantPhone) : $email;
    $hits = array_values(array_filter($db['resetRate'][$rateKey] ?? [], fn($t) => (int)$t > $now - 3600));
    if (!empty($hits) && $now - (int)end($hits) < 30) jout(429, ['error' => 'Please wait 30 seconds before requesting another code']);
    if (count($hits) >= 5) jout(429, ['error' => 'Too many reset codes requested for this account — please try again after an hour, or use admin-reset.php.']);
    $hits[] = $now; $db['resetRate'][$rateKey] = $hits;

    $user = null;
    if ($byPhone) {
      foreach ($db['users'] as $u)
        if (substr(preg_replace('/\D/', '', (string)($u['phone'] ?? '')), -10) === $wantPhone) { $user = $u; break; }
    } else {
      foreach ($db['users'] as $u) if (strtolower((string)($u['email'] ?? '')) === $email) { $user = $u; break; }
    }
    if (!$user) { db_save($DB_FILE, $db); jout(200, $generic); }
    /* the account's own email is what every record and every log line below
       carries, whichever identifier the shopper used */
    $email = strtolower((string)($user['email'] ?? ''));

    $phone = substr(preg_replace('/\D/', '', (string)($user['phone'] ?? '')), -10);
    if (!preg_match('#^[6-9]\d{9}$#', $phone)) {
      $db['securityLog'][] = ['at' => now_iso(), 'event' => 'password-reset-blocked-no-phone', 'email' => $email,
                              'role' => $user['role'] ?? 'customer', 'ip' => client_ip()];
      db_save($DB_FILE, $db);
      jout(200, array_merge($generic, ['noPhone' => true, 'message' => 'That account has no mobile number on file, so an SMS code cannot be sent. ' . $helpNote]));
    }

    $code = (string)otp_new_code();
    $db['otps'] = array_values(array_filter($db['otps'] ?? [], fn($o) => (int)($o['exp'] ?? 0) > $now - 3600));
    $db['otps'][] = ['phone' => $phone, 'hash' => hash('sha256', 'shv' . $phone . $code), 'exp' => $now + 300,
                     'tries' => 0, 'at' => $now, 'verified' => false, 'purpose' => 'reset', 'email' => $email];
    $d = otp_deliver($db, $phone, $code, (string)($user['email'] ?? ''), 'reset', (string)($user['name'] ?? ''));
    $db['securityLog'][] = ['at' => now_iso(), 'event' => 'password-reset-requested', 'email' => $email,
                            'role' => $user['role'] ?? 'customer', 'channel' => $d['channel'] ?? 'none',
                            'sent' => !empty($d['ok']),
                            'ip' => client_ip()];
    db_save($DB_FILE, $db);
    if (empty($d['ok'])) jout(502, ['error' => 'The code could not be sent just now — please retry in a minute, or use admin-reset.php. ' . $helpNote]);
    // v83 CRITICAL — a password-reset code is a credential that changes the
    // password. Demo builds hand login/registration codes back to the browser
    // for testing; that shortcut must NEVER exist for a reset code, or anyone
    // could reset any customer's — and the admin's — password.
    jout(200, array_merge($generic, ['masked' => $d['masked'], 'via' => $d['channel'],
        'devCode' => null,
        'message' => ($byPhone
            ? 'If that mobile number has a Shivaa account, a 4-digit code is on its way to '
            : 'If that email has a Shivaa account, a 4-digit code is on its way to ')
            . otp_dest_hint($d) . '.']));
  }

  if ($route === 'auth/reset/confirm' && $method === 'POST') {
    $b = body_json();
    /* v227 — the same two identifiers the start route accepts. The account is
       resolved first, then the account's own email is what the v82 rule is
       checked against, so a reset begun by mobile and a reset begun by email
       behave identically from here on. */
    $email = strtolower(trim((string)($b['email'] ?? '')));
    $wantPhone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    $byPhone = ($email === '' && preg_match('#^[6-9]\d{9}$#', $wantPhone));
    $code = preg_replace('/\D/', '', (string)($b['code'] ?? ''));
    $pw = (string)($b['password'] ?? '');
    if (strlen($pw) < 8) jout(400, ['error' => 'New password must be at least 8 characters']);
    if (strlen($pw) > 4096) jout(400, ['error' => 'Password is too long']);
    if (!in_array(strlen($code), [4, 6], true)) jout(400, ['error' => 'Enter the code from the SMS']);
    rate_block($db, 'otp-try-ip', client_ip(), 40, 3600, 900, 'Too many code attempts from this connection — request a new code later.');
    $idx = null; $user = null;
    if ($byPhone) {
      foreach ($db['users'] as $i => $u)
        if (substr(preg_replace('/\D/', '', (string)($u['phone'] ?? '')), -10) === $wantPhone) { $idx = $i; $user = $u; break; }
    } else {
      foreach ($db['users'] as $i => $u) if (strtolower((string)($u['email'] ?? '')) === $email) { $idx = $i; $user = $u; break; }
    }
    if ($idx === null) jout(400, ['error' => 'That code is not valid — request a new one']);
    $email = strtolower((string)($user['email'] ?? ''));
    $phone = substr(preg_replace('/\D/', '', (string)($user['phone'] ?? '')), -10);
    // v82 — only a code minted BY the reset flow for THIS email may reset it
    // (a login/KYC code on the same number must never reset the password).
    $found = null;
    for ($i = count($db['otps'] ?? []) - 1; $i >= 0; $i--)
      if (($db['otps'][$i]['phone'] ?? '') === $phone && ($db['otps'][$i]['purpose'] ?? '') === 'reset'
          && strtolower((string)($db['otps'][$i]['email'] ?? '')) === $email) { $found = $i; break; }
    if ($found === null) jout(400, ['error' => 'Request a reset code first']);
    $o = &$db['otps'][$found];
    if ((int)$o['exp'] < time()) jout(400, ['error' => 'That code has expired — request a new one']);
    if (!empty($o['consumedByLogin'])) jout(400, ['error' => 'That code was already used — request a fresh reset code']);
    if ((int)$o['tries'] >= 5) jout(429, ['error' => 'Too many attempts on this code — request a new one']);
    $o['tries'] = (int)$o['tries'] + 1;
    if (!hash_equals((string)$o['hash'], hash('sha256', 'shv' . $phone . $code))) {
      db_save($DB_FILE, $db);
      jout(400, ['error' => 'Incorrect code']);
    }

    /* ── accepted: rotate the credential, kill every old session ── */
    $db['users'][$idx]['passHash'] = pw_hash($pw);
    unset($db['users'][$idx]['salt']);                       // drop any legacy sha256 salt
    $db['users'][$idx]['passwordChangedAt'] = now_iso();
    // db['tokens'] is KEYED BY the token string — rebuild it key-for-key so
    // only this account's sessions are revoked and everyone else stays signed in.
    $revoked = 0; $keepTokens = [];
    foreach (($db['tokens'] ?? []) as $tk => $t) {
      if (($t['userId'] ?? '') === ($user['id'] ?? '')) { $revoked++; continue; }
      $keepTokens[$tk] = $t;
    }
    $db['tokens'] = $keepTokens;
    foreach (array_keys($db['loginfails'] ?? []) as $k) if (str_contains((string)$k, '|' . $email)) unset($db['loginfails'][$k]);
    $db['otps'] = array_values(array_filter($db['otps'], fn($o2) => ($o2['phone'] ?? '') !== $phone));
    $db['securityLog'][] = ['at' => now_iso(), 'event' => 'password-reset-done', 'email' => $email,
                            'role' => $user['role'] ?? 'customer', 'via' => 'otp-sms', 'sessionsRevoked' => $revoked,
                            'ip' => client_ip()];
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'email' => $email, 'role' => $user['role'] ?? 'customer', 'sessionsRevoked' => $revoked,
               'message' => 'Password updated. Sign in with your email and the new password.']);
  }

  if ($route === 'auth/change-password' && $method === 'POST') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    $b = body_json();
    $cur = (string)($b['current'] ?? '');
    $pw = (string)($b['password'] ?? '');
    if (strlen($pw) < 8) jout(400, ['error' => 'New password must be at least 8 characters']);
    if (strlen($pw) > 4096) jout(400, ['error' => 'Password is too long']);
    if (!pw_verify($u, $cur)) jout(403, ['error' => 'Current password is incorrect']);
    $mine = '';
    if (preg_match('#^Bearer (\w+)$#', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) $mine = $m[1];
    foreach ($db['users'] as $i => $uu) if ($uu['id'] === $u['id']) {
      $db['users'][$i]['passHash'] = pw_hash($pw);
      unset($db['users'][$i]['salt']);
      $db['users'][$i]['passwordChangedAt'] = now_iso();
    }
    // keep the session doing the change; drop this account's other sessions only
    $keep = []; $revoked = 0;
    foreach (($db['tokens'] ?? []) as $tk => $t) {
      if (($t['userId'] ?? '') === $u['id'] && $tk !== $mine) { $revoked++; continue; }
      $keep[$tk] = $t;
    }
    $db['tokens'] = $keep;
    $db['securityLog'][] = ['at' => now_iso(), 'event' => 'password-changed', 'email' => $u['email'] ?? '',
                            'role' => $u['role'] ?? 'customer', 'via' => 'signed-in', 'sessionsRevoked' => $revoked,
                            'ip' => client_ip()];
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'sessionsRevoked' => $revoked, 'message' => 'Password changed. Other devices were signed out.']);
  }

  if ($route === 'admin/security-log' && $method === 'GET') {
    need_admin($db);
    jout(200, ['log' => array_slice(array_reverse($db['securityLog'] ?? []), 0, 100),
               'otpResetEnabled' => (($db['settings']['otpReset'] ?? true) !== false)]);
  }

  if ($route === 'auth/me' && $method === 'GET') {
    $u = req_user($db);
    $events = $u ? event_coupons_ensure($db, $u) : [];
    jout(200, ['user' => $u ? pub_user($u) : null, 'events' => $events]);
  }
  /* v80 — real sign-out: revoke the presented bearer token server-side so a
     token left on a shared/lost phone stops working immediately */
  if ($route === 'auth/logout' && $method === 'POST') {
    if (preg_match('#^Bearer (\w+)$#', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $lm)
        && isset($db['tokens'][$lm[1]])) {
      unset($db['tokens'][$lm[1]]);
      // opportunistically prune expired tokens too
      $nowT = time();
      $db['tokens'] = array_filter($db['tokens'] ?? [], fn($tk) => ($tk['exp'] ?? 0) > $nowT);
      db_save($DB_FILE, $db);
    }
    jout(200, ['ok' => true]);
  }
  if ($route === 'auth/profile' && $method === 'PUT') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    $b = body_json();
    foreach ($db['users'] as &$uu) if ($uu['id'] === $u['id']) {
      $uu['profile'] = $uu['profile'] ?? [];
      foreach (['dob', 'anniversary', 'gender', 'city'] as $k) if (isset($b[$k])) $uu['profile'][$k] = mb_substr((string)$b[$k], 0, 40);
      if (!empty($b['name'])) $uu['name'] = cut500(trim((string)$b['name']));
      $u = $uu;
    }
    shv_billing_emit_customer($db, $u, 'customer.updated');
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'user' => pub_user($u)]);
  }
  /* v183 — SELF-SERVICE ACCOUNT ERASURE.
     Google Play's User Data policy makes this a hard requirement for any app
     that lets people create an account: the deletion must be possible INSIDE
     the app, and Play Console needs a URL that does the same from the web.
     Before v183 a shopper could only ask the Grievance Officer by email, which
     Play does not accept - the listing would have been rejected on that alone.

     What this deliberately does NOT do: hard-delete the row or the orders.
     DPDPA section 6 of the privacy policy already promises the opposite -
     order, invoice and KYC records are retained as long as tax and PMLA law
     requires - so the account is ANONYMISED exactly the way the admin's
     user-data/anonymise action has done since v86, with the same field set,
     and every login token for the account is revoked at the same time.

     Proof of identity: EITHER a live session token OR a fresh OTP for the
     registered mobile. Never an email alone - email is not proof of anything. */
  if ($route === 'auth/delete-account' && $method === 'POST') {
    rate_block($db, 'acct-del-ip', client_ip(), 6, 3600, 3600, 'Too many deletion attempts from this connection — try again later.');
    $b = body_json();
    $u = req_user($db);
    $otpPhone = null;
    if (!$u) {
      // No session: the request must carry a freshly verified OTP for the number.
      $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
      if (!preg_match('#^[6-9]\d{9}$#', $phone)) jout(400, ['error' => 'Enter the 10-digit mobile on the account']);
      rate_block($db, 'acct-del-phone', $phone, 6, 3600, 3600, 'Too many deletion attempts for this number — try again later.');
      $code = (string)($b['code'] ?? '');
      if ($code === '') jout(400, ['error' => 'Request a code first']);
      /* v183 — the code is verified HERE, against the code itself. The erasure
         page never calls /auth/otp-login (a shopper does not want to be signed
         in before deleting the account), so demanding a record some other
         route already marked `verified` would leave this path dead. The window
         is the OTP's own 5 minutes — no hour of grace on a destructive action. */
      $matchIdx = null;
      foreach (($db['otps'] ?? []) as $oi => $oRec) {
        if (($oRec['phone'] ?? '') !== $phone) continue;
        if (($oRec['purpose'] ?? 'login') === 'reset') continue;
        if (!empty($oRec['consumedByLogin'])) continue;
        if ($oRec['exp'] < time()) continue;
        if (hash_equals((string)$oRec['hash'], hash('sha256', 'shv' . $phone . $code))) { $matchIdx = $oi; break; }
      }
      if ($matchIdx === null) {
        // count the guess against this code, the way /auth/otp-login does
        foreach ($db['otps'] as &$oRec) {
          if (($oRec['phone'] ?? '') !== $phone || ($oRec['purpose'] ?? 'login') === 'reset') continue;
          if (empty($oRec['consumedByLogin']) && $oRec['exp'] >= time()) $oRec['tries'] = (int)($oRec['tries'] ?? 0) + 1;
        }
        unset($oRec);
        db_save($DB_FILE, $db);
        /* One answer for "wrong code" and "no such number": an erasure endpoint
           that names which numbers are registered is an account-enumeration
           oracle, and this is a 4-digit code. */
        jout(400, ['error' => 'That code is not valid — request a new one']);
      }
      $otpPhone = $phone;
      $db['otps'][$matchIdx]['consumedByLogin'] = true;   // single use, burned here
      foreach ($db['users'] as $uF)
        if (substr(preg_replace('/\D/', '', (string)($uF['phone'] ?? '')), -10) === $phone) { $u = $uF; break; }
      if (!$u) { db_save($DB_FILE, $db); jout(400, ['error' => 'That code is not valid — request a new one']); }
    }
    if (($u['role'] ?? '') === 'admin')
      jout(400, ['error' => 'The owner account cannot be erased from the app — it is the showroom\'s only admin.']);
    if (($u['role'] ?? '') === 'partner')
      jout(400, ['error' => 'This is a B2B partner account — ask Shivaa to close it so the ledger stays intact.']);
    // A deliberate, explicit confirmation word stops a stray double-tap.
    if (trim((string)($b['confirm'] ?? '')) !== 'DELETE')
      jout(400, ['error' => 'Type DELETE to confirm']);

    $uid = $u['id'];
    /* v229 — captured BEFORE the phone is cleared: it is the only way to find
       the in-store bills that belong to this person. */
    $billPhone = substr(preg_replace('/\D/', '', (string)($u['phone'] ?? '')), -10);
    foreach ($db['users'] as $ui => $x) if ($x['id'] === $uid) {
      $db['users'][$ui]['name'] = 'Deleted customer';
      $db['users'][$ui]['email'] = 'deleted+' . $x['id'] . '@privacy.local';
      $db['users'][$ui]['phone'] = '';
      $db['users'][$ui]['anonymizedAt'] = now_iso();
      $db['users'][$ui]['selfErased'] = true;
      // v86 — erasure must clear direct identifiers, not just name/phone
      $db['users'][$ui]['addresses'] = [];
      $db['users'][$ui]['profile'] = ['erased' => true];
      $db['users'][$ui]['wishlist'] = [];
      unset($db['users'][$ui]['referralCode'], $db['users'][$ui]['referredBy']);
      unset($db['users'][$ui]['password']);
    }
    // every device logged in as this account stops working immediately
    $keptT = [];
    foreach (($db['tokens'] ?? []) as $tk => $tRec) if (($tRec['userId'] ?? '') !== $uid) $keptT[$tk] = $tRec;
    $db['tokens'] = $keptT;
    /* v229 — in-store bills are GST/tax records: the paper stays, the person
       leaves it. Same rule as orders, applied at BOTH erasure routes. */
    $billsWiped = bills_anonymize($db, (string)$uid, (string)$billPhone);
    audit_log($db, 'user.self_erased', ['user' => $uid, 'via' => $otpPhone ? 'otp' : 'session',
      'storeBillsAnonymized' => $billsWiped]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'erased' => true,
               'message' => 'Your account is erased. Orders already placed stay with us for tax and hallmarking records, with your name removed.']);
  }
  if ($route === 'addresses' && $method === 'GET') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    jout(200, ['addresses' => $u['addresses'] ?? []]);
  }
  if ($route === 'addresses' && $method === 'POST') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    $b = body_json();
    if (empty($b['name']) || empty($b['phone']) || empty($b['line']) || empty($b['city']) || empty($b['pincode'])) jout(400, ['error' => 'Name, phone, address, city & pincode required']);
    if (!preg_match('#^\d{6}$#', (string)$b['pincode'])) jout(400, ['error' => 'Pincode must be 6 digits']);
    // v84 — delivery phone must resolve to a usable 10-digit Indian mobile
    $aPhone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    if (!preg_match('#^[6-9]\d{9}$#', $aPhone)) jout(400, ['error' => 'Enter a valid 10-digit delivery mobile']);
    foreach ($db['users'] as &$uu) if ($uu['id'] === $u['id']) {
      $uu['addresses'] = $uu['addresses'] ?? [];
      if (count($uu['addresses']) >= 10) jout(400, ['error' => 'Address book is full (max 10) — delete one first.']);
      $label = in_array($b['label'] ?? '', ['Home', 'Work', 'Other'], true) ? $b['label'] : 'Home';
      $addr = ['id' => uid('ad'), 'label' => $label,
               'name' => mb_substr(trim((string)$b['name']), 0, 80),
               'phone' => $aPhone,
               'line' => mb_substr(trim((string)$b['line']), 0, 160),
               'city' => mb_substr(trim((string)$b['city']), 0, 60),
               'state' => mb_substr((string)($b['state'] ?? 'Rajasthan'), 0, 60), 'pincode' => (string)$b['pincode']];
      if (!empty($b['isDefault']) || !count($uu['addresses'])) { foreach ($uu['addresses'] as &$a) $a['isDefault'] = false; $addr['isDefault'] = true; }
      $uu['addresses'][] = $addr;
      $out = $uu;
    }
    if (!empty($out)) shv_billing_emit_customer($db, $out, 'customer.updated');
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'addresses' => $out['addresses']]);
  }
  if (preg_match('#^addresses/([\w-]+)$#', $route, $mAD)) {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    // v84 — only PUT/DELETE touch the address book; GET never rewrites db.json
    if (!in_array($method, ['GET', 'PUT', 'DELETE'], true)) { header('Allow: GET, PUT, DELETE'); jout(405, ['error' => 'Method not allowed']); }
    $found = false; $mutated = false;
    foreach ($db['users'] as &$uu) if ($uu['id'] === $u['id']) {
      $uu['addresses'] = $uu['addresses'] ?? [];
      foreach ($uu['addresses'] as $i => $a) if ($a['id'] === $mAD[1]) {
        $found = true;
        if ($method === 'PUT') {
          $mutated = true;
          $b = body_json();
          if (!empty($b['setDefault'])) { foreach ($uu['addresses'] as &$a2) $a2['isDefault'] = false; $uu['addresses'][$i]['isDefault'] = true; }
          else {
            $alims = ['label' => 20, 'name' => 80, 'phone' => 15, 'line' => 160, 'city' => 60, 'state' => 60, 'pincode' => 10];
            foreach ($alims as $k => $al) if (isset($b[$k])) $uu['addresses'][$i][$k] = mb_substr(trim((string)$b[$k]), 0, $al);
            if (array_key_exists('phone', $b)) { $ePhone = substr(preg_replace('/\D/', '', (string)$b['phone']), -10);
              if (!preg_match('#^[6-9]\d{9}$#', $ePhone)) jout(400, ['error' => 'Enter a valid 10-digit delivery mobile']);
              $uu['addresses'][$i]['phone'] = $ePhone; }
            if (!empty($uu['addresses'][$i]['pincode']) && !preg_match('#^\d{6}$#', $uu['addresses'][$i]['pincode'])) jout(400, ['error' => 'Pincode must be 6 digits']);
            if (!empty($b['isDefault'])) { foreach ($uu['addresses'] as &$a2) $a2['isDefault'] = false; $uu['addresses'][$i]['isDefault'] = true; }
          }
        } elseif ($method === 'DELETE') { array_splice($uu['addresses'], $i, 1); $mutated = true; }
      }
      $out = $uu;
    }
    if (!$found) jout(404, ['error' => 'Address not found']);
    if ($mutated && !empty($out)) shv_billing_emit_customer($db, $out, 'customer.updated');
    if ($mutated) db_save($DB_FILE, $db);   // v84 — GET never rewrites the database
    jout(200, ['ok' => true, 'addresses' => $out['addresses'] ?? []]);
  }

  /* ── wishlist ── */
  if ($route === 'wishlist' && $method === 'GET') {
    $u = req_user($db);
    $w = $u ? ($u['wishlist'] ?? []) : [];
    $R = current_rates($db); $items = [];
    foreach ($db['products'] as $x) if (in_array($x['id'], $w)) { $y = hallmark_product($x); $y['price'] = compute_price($x, $R); $items[] = $y; }
    // v164 — stud ids saved to a wishlist before the Catalogue Deploy lands
    // resolve through the campaign twins, so members see the pieces, not gaps.
    if ($w) {
      $seenW = []; foreach ($items as $it) $seenW[$it['id']] = true;
      foreach (campaign_studs_catalog() as $cid => $cp) {
        if (in_array($cid, $w) && empty($seenW[$cid])) { $y = hallmark_product($cp); $y['price'] = compute_price($cp, $R); $items[] = $y; }
      }
    }
    jout(200, ['wishlist' => $w, 'items' => $items]);
  }
  if ($route === 'wishlist' && $method === 'POST') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Login required']);
    $b = body_json();
    $wid = (string)($b['id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $wid)) jout(400, ['error' => 'Invalid product.']);
    $prodExists = array_key_exists($wid, campaign_studs_catalog()); foreach ($db['products'] as $pe) if (($pe['id'] ?? '') === $wid) { $prodExists = true; break; }
    if (!$prodExists) jout(404, ['error' => 'Product not found.']);
    foreach ($db['users'] as &$uu) if ($uu['id'] === $u['id']) {
      $uu['wishlist'] = array_slice($uu['wishlist'] ?? [], -199);
      if (!empty($b['add']) && !in_array($wid, $uu['wishlist'])) $uu['wishlist'][] = $wid;
      if (empty($b['add'])) $uu['wishlist'] = array_values(array_filter($uu['wishlist'], fn($x) => $x !== $wid));
      $w = $uu['wishlist'];
    }
    db_save($DB_FILE, $db); jout(200, ['wishlist' => $w ?? []]);
  }

  /* v190 — the public offers, for EVERY customer (guests too):
       making — 20% off making charges (code: settings.bannerOfferCode, default MAKING20)
       delivery — FREE home delivery (code FREEDEL)
     Both coupons are created on first use and run until the owner switches them off
     (settings.bannerOfferOn = false). An owner who disables one in Coupons keeps it off. */
  if ($route === 'offers/banner' && $method === 'GET') {
    $set = $db['settings'] ?? [];
    $on = !array_key_exists('bannerOfferOn', $set) || !empty($set['bannerOfferOn']);
    $offers = [];
    if ($on) {
      $mCode = strtoupper(trim((string)($set['bannerOfferCode'] ?? '')));
      if ($mCode === '') $mCode = 'MAKING20';
      if (!is_array($db['coupons'] ?? null)) $db['coupons'] = [];
      $want = [
        ['code' => $mCode, 'type' => 'percent', 'value' => 20, 'scope' => 'making', 'freeShipping' => false,
         'title' => '20% off making charges', 'note' => 'Every customer: 20% off the making charges on your order.'],
        ['code' => 'FREEDEL', 'type' => 'flat', 'value' => 0, 'scope' => 'all', 'freeShipping' => true,
         'title' => 'Free home delivery', 'note' => 'Every customer: free home delivery on your order.'],
      ];
      $changed = false;
      foreach ($want as $w) {
        $have = false;
        foreach ($db['coupons'] as $c) if (strtoupper((string)($c['code'] ?? '')) === $w['code']) { $have = true; break; }
        if (!$have) {
          $db['coupons'][] = ['id' => uid('c'), 'code' => $w['code'], 'type' => $w['type'], 'value' => $w['value'],
            'minOrder' => 0, 'active' => true, 'scope' => $w['scope'], 'freeShipping' => $w['freeShipping'],
            'oncePerUser' => false, 'kind' => 'public-offer', 'title' => $w['title'], 'note' => $w['note']];
          $changed = true;
        }
      }
      if ($changed) db_save($GLOBALS['DB_FILE'], $db);
      foreach ($db['coupons'] as $c) {
        if (!coupon_live($c) || !empty($c['forUser'])) continue;
        $code = strtoupper((string)($c['code'] ?? ''));
        if ($code === $mCode && coupon_scope($c) === 'making' && ($c['type'] ?? 'percent') === 'percent')
          $offers[] = ['kind' => 'making', 'code' => (string)$c['code'], 'percent' => (float)($c['value'] ?? 0)];
        if ($code === 'FREEDEL' && !empty($c['freeShipping']))
          $offers[] = ['kind' => 'delivery', 'code' => (string)$c['code']];
      }
    }
    $viewer = req_user($db);
    jout(200, ['offers' => $offers, 'premium' => ['claimed' => !empty($viewer['premium'])]]);
  }

  /* v191 — the Premium card: free home delivery for LIFE, free for everyone who claims it.
     Signed-in only. Idempotent: claiming twice changes nothing. */
  if ($route === 'premium/claim' && $method === 'POST') {
    $cu = req_user($db);
    if (!$cu) jout(401, ['error' => 'Sign in to claim your Premium card.']);
    rate_block($db, 'premium-u', $cu['id'] ?? '?', 20, 3600);
    foreach ($db['users'] as $i => $uu) {
      if (($uu['id'] ?? '') === ($cu['id'] ?? '')) {
        if (empty($uu['premium'])) {
          $db['users'][$i]['premium'] = true;
          $db['users'][$i]['premiumSince'] = date('c');
          audit_log($db, 'premium.claimed', ['userId' => $cu['id']]);
          db_save($GLOBALS['DB_FILE'], $db);
        }
        jout(200, ['ok' => true, 'user' => pub_user($db['users'][$i])]);
      }
    }
    jout(404, ['error' => 'Account not found.']);
  }

  /* v195 — Shivaa Black: read the member's card. Signed in and retail only. */
  if ($route === 'black-card' && $method === 'GET') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Sign in with your registered mobile to open Shivaa Black.']);
    if (($u['role'] ?? 'customer') !== 'customer') jout(403, ['error' => 'Shivaa Black is exclusively for retail customers.']);
    $card = is_array($u['blackCard'] ?? null) ? $u['blackCard'] : null;
    if ($card && !black_card_bound_to_user($card, $u))
      jout(403, ['error' => 'This card is bound to a different registered mobile. Please contact Shivaa support.']);
    jout(200, ['membership' => $card ? black_card_public($card) : null]);
  }
  /* v195 — claim the card. The last step collects the delivery address; the
     physical card is delivered FREE. Idempotent: a second claim changes nothing
     except filling in a missing delivery address. */
  if ($route === 'black-card/delivery' && $method === 'POST') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Sign in by OTP with your registered mobile to request your physical card.']);
    if (($u['role'] ?? 'customer') !== 'customer') jout(403, ['error' => 'Shivaa Black is exclusively for retail customers.']);
    $idx = null;
    foreach (($db['users'] ?? []) as $i => $row) if (($row['id'] ?? '') === ($u['id'] ?? '')) { $idx = $i; break; }
    if ($idx === null) jout(404, ['error' => 'Customer account not found.']);
    $card = is_array($db['users'][$idx]['blackCard'] ?? null) ? $db['users'][$idx]['blackCard'] : null;
    if (!$card) jout(404, ['error' => 'Create your Shivaa Black card first.']);
    if (!black_card_bound_to_user($card, $db['users'][$idx]))
      jout(409, ['error' => 'The Shivaa Black card is bound to another registered mobile. Please contact support.']);
    if (!empty($card['delivery'])) jout(409, ['error' => 'Your physical card is already set for delivery to the address on file.']);
    rate_block($db, 'black-card-delivery', (string)$u['id'], 8, 3600, 900,
      'Too many delivery requests — please wait 15 minutes and try again.');
    $body = body_json();
    $address = black_address_clean($body['address'] ?? null);
    $card['delivery'] = black_delivery($address);
    $card['deliveryRequestedAt'] = now_iso();
    $db['users'][$idx]['blackCard'] = $card;
    audit_log($db, 'black-card.delivery', ['userId' => $u['id'], 'memberId' => $card['memberId'] ?? '']);
    db_save($GLOBALS['DB_FILE'], $db);
    jout(200, ['ok' => true, 'membership' => black_card_public($card), 'user' => pub_user($db['users'][$idx])]);
  }
  if ($route === 'black-card/claim' && $method === 'POST') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Sign in by OTP with your registered mobile to claim Shivaa Black.']);
    if (($u['role'] ?? 'customer') !== 'customer') jout(403, ['error' => 'Shivaa Black is exclusively for retail customers.']);
    $mobile = black_mobile($u['phone'] ?? '');
    if ($mobile === '') jout(400, ['error' => 'A valid registered Indian mobile is required. Sign in by OTP or contact support.']);
    $idx = null;
    foreach (($db['users'] ?? []) as $i => $row) if (($row['id'] ?? '') === ($u['id'] ?? '')) { $idx = $i; break; }
    if ($idx === null) jout(404, ['error' => 'Customer account not found.']);
    rate_block($db, 'black-card-claim', (string)$u['id'], 12, 3600, 900,
      'Too many Shivaa Black requests — please wait 15 minutes and try again.');
    $body = body_json();
    $card = is_array($db['users'][$idx]['blackCard'] ?? null) ? $db['users'][$idx]['blackCard'] : null;
    $created = false; $changed = false;
    if ($card) {
      if (!black_card_bound_to_user($card, $db['users'][$idx]))
        jout(409, ['error' => 'The existing Shivaa Black card is bound to another registered mobile. Please contact support.']);
      if (empty($card['delivery']) && !empty($body['address'])) {
        $card['delivery'] = black_delivery(black_address_clean($body['address']));
        $db['users'][$idx]['blackCard'] = $card;
        $changed = true;
      }
    } else {
      $address = is_array($body['address'] ?? null) ? black_address_clean($body['address']) : null;
      $issuedAt = now_iso();
      $card = [
        'version' => 2, 'program' => 'Shivaa Black',
        'memberId' => black_unique_identity($db, 'SBM'),
        'cardNumber' => black_unique_code($db),
        'holderName' => black_holder_name($body, $db['users'][$idx]),
        'mobile' => $mobile, 'issuedAt' => $issuedAt,
        'expiresAt' => black_six_month_expiry($issuedAt),
        'discountPct' => black_discount_pct(), 'discountBasis' => 'making-charges',
        'renewals' => 0,
        'couponId' => uid('c'),
        'certificateNo' => black_unique_identity($db, 'SFP'),
        'certificateTitle' => 'Shivaa Family Prestigious Member', 'certificateIssuedAt' => $issuedAt,
        'delivery' => $address ? black_delivery($address) : null,
      ];
      $db['users'][$idx]['blackCard'] = $card;
      $created = true; $changed = true;
      audit_log($db, 'black-card.claim', ['userId' => $u['id'], 'memberId' => $card['memberId'],
        'expiresAt' => $card['expiresAt']]);
      shv_billing_emit_customer($db, $db['users'][$idx], 'customer.updated');
    }
    if ($changed) db_save($GLOBALS['DB_FILE'], $db);
    jout(200, ['ok' => true, 'created' => $created, 'membership' => black_card_public($card),
      'user' => pub_user($db['users'][$idx])]);
  }

  /* v229 — renewal in one tap, from the member's own Shivaa Black page. It
     opens only in the last 30 days of validity or after expiry; memberId,
     cardNumber and certificateNo never change, so the plastic already in the
     customer's pocket stays correct and only the window moves. */
  if ($route === 'black-card/renew' && $method === 'POST') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Sign in with your registered mobile to renew Shivaa Black.']);
    if (($u['role'] ?? 'customer') !== 'customer') jout(403, ['error' => 'Shivaa Black is exclusively for retail customers.']);
    $idx = null;
    foreach (($db['users'] ?? []) as $i => $row) if (($row['id'] ?? '') === ($u['id'] ?? '')) { $idx = $i; break; }
    if ($idx === null) jout(404, ['error' => 'Customer account not found.']);
    $card = is_array($db['users'][$idx]['blackCard'] ?? null) ? $db['users'][$idx]['blackCard'] : null;
    if (!$card) jout(404, ['error' => 'Create your Shivaa Black card first.']);
    if (!black_card_bound_to_user($card, $db['users'][$idx]))
      jout(403, ['error' => 'This card is bound to a different registered mobile. Please contact Shivaa support.']);
    rate_block($db, 'black-card-renew', (string)$u['id'], 6, 3600, 900,
      'Too many renewal attempts — please wait 15 minutes and try again.');
    $until = strtotime((string)($card['expiresAt'] ?? ''));
    if ($until === false) jout(409, ['error' => 'This card has no readable expiry — please contact Shivaa support.']);
    $left = $until - time();
    if ($left > 30 * 86400) {
      $days = (int)floor($left / 86400);
      jout(409, ['error' => 'Renewal opens in the last 30 days of your validity — ' . $days . ' days to go.',
        'daysLeft' => $days, 'renewable' => false]);
    }
    $previous = (string)$card['expiresAt'];
    /* Still valid → extend from the expiry the member already earned. Already
       expired → restart from today, so a lapse never gifts free months. */
    $card['previousExpiresAt'] = $previous;
    $card['expiresAt'] = black_add_months($left > 0 ? $previous : now_iso(), 6);
    $card['renewedAt'] = now_iso();
    $card['renewals'] = (int)($card['renewals'] ?? 0) + 1;
    $card['discountPct'] = black_discount_pct();
    $db['users'][$idx]['blackCard'] = $card;
    audit_log($db, 'black-card.renew', ['userId' => $u['id'], 'memberId' => $card['memberId'] ?? '',
      'from' => $previous, 'to' => $card['expiresAt'], 'renewals' => $card['renewals'], 'by' => 'member']);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'membership' => black_card_public($card), 'user' => pub_user($db['users'][$idx]),
      'previousExpiresAt' => $previous, 'renewals' => $card['renewals']]);
  }

  /* v229 — in-store purchases, customer side. Exactly two verbs: view and
     download. There is no upload, no edit, no delete and no dispute route on
     this side of the API at all. */
  if ($route === 'store-bills' && $method === 'GET') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Sign in with your registered mobile to see your in-store purchases.']);
    if (($u['role'] ?? 'customer') === 'admin') {
      $rows = array_map(fn($b) => bill_public($b, true), array_reverse($db['storeBills'] ?? []));
      jout(200, ['bills' => $rows, 'count' => count($rows), 'storage' => shv_bill_private_dir() !== null]);
    }
    $mine = bills_for_user($db, $u);
    jout(200, ['bills' => array_map(fn($b) => bill_public($b, false), $mine), 'count' => count($mine)]);
  }
  /* Streamed by INDEX, never by path: a caller cannot address a file that
     belongs to somebody else, and cannot put ../ or a stored ref in the URL. */
  if (preg_match('#^store-bills/([\w-]+)/file/(\d+)$#', $route, $mBF)) {
    if ($method !== 'GET') { header('Allow: GET'); jout(405, ['error' => 'Bill files are read-only.']); }
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Sign in to open your in-store purchase.']);
    $bi = bill_index($db, $mBF[1]);
    if ($bi === null) jout(404, ['error' => 'Purchase not found.']);
    $bill = $db['storeBills'][$bi];
    if (($u['role'] ?? 'customer') !== 'admin') {
      $mine = false;
      foreach (bills_for_user($db, $u) as $b) if ((string)($b['id'] ?? '') === $mBF[1]) { $mine = true; break; }
      if (!$mine) jout(403, ['error' => 'This purchase belongs to another customer.']);
    }
    $idx = (int)$mBF[2];
    $files = array_values(array_filter(($bill['files'] ?? []), 'is_array'));
    if ($idx < 0 || $idx >= count($files)) jout(404, ['error' => 'That page of the bill does not exist.']);
    $ref = (string)($files[$idx]['ref'] ?? '');
    if ($ref === '') jout(404, ['error' => 'That file is no longer stored.']);
    if (shv_bill_private_dir() === null)
      jout(503, ['error' => 'Private bill storage is unavailable — please contact Shivaa support.']);
    $doc = shv_bill_resolve_ref($ref);
    if ($doc === null) jout(404, ['error' => 'Bill file not found or unsupported.']);
    $wantDl = isset($_GET['download']) && !in_array((string)$_GET['download'], ['', '0', 'false'], true);
    $safeNo = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($bill['billNo'] !== '' ? $bill['billNo'] : $bill['id']));
    header('Content-Type: ' . shv_bill_mime($doc['ext']));
    header('Content-Disposition: ' . ($wantDl ? 'attachment' : 'inline')
      . '; filename="shivaa-bill-' . $safeNo . '-' . ($idx + 1) . '.' . $doc['ext'] . '"');
    header('Content-Length: ' . (int)$doc['size']);
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: SAMEORIGIN');
    readfile($doc['path']);
    exit;
  }

  /* v229 — the owner's side of Shivaa Black: renew for a member, and move the
     free physical card through to-ship → printed → shipped. */
  /* v229 — the numbers behind the Admin sidebar badge and the Shivaa Black
     tab's summary strip. One pass over users[], no joins, no file reads: the
     admin shell asks for it on every tab, so it has to stay cheap. */
  if ($route === 'admin/black-card/queue' && $method === 'GET') {
    need_admin($db);
    $q = ['members' => 0, 'active' => 0, 'expired' => 0, 'renewable' => 0,
          'toShip' => 0, 'printed' => 0, 'shipped' => 0, 'pct' => black_discount_pct()];
    foreach (($db['users'] ?? []) as $u) {
      $card = is_array($u['blackCard'] ?? null) ? $u['blackCard'] : null;
      if (!$card) continue;
      $q['members']++;
      $pub = black_card_public($card);
      if ($pub['status'] === 'active') $q['active']++; else $q['expired']++;
      if (!empty($pub['renewable'])) $q['renewable']++;
      $st = (string)($card['delivery']['status'] ?? '');
      if (!empty($card['delivery'])) {
        if ($st === 'printed') $q['printed']++;
        elseif ($st === 'shipped') $q['shipped']++;
        else $q['toShip']++;
      }
    }
    jout(200, $q);
  }
  if ($route === 'admin/black-card/renew' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $months = (int)($b['months'] ?? 6);
    if ($months < 1 || $months > 36) jout(400, ['error' => 'months must be between 1 and 36']);
    $idx = null;
    foreach (($db['users'] ?? []) as $i => $row) if (($row['id'] ?? '') === (string)($b['userId'] ?? '')) { $idx = $i; break; }
    if ($idx === null) jout(404, ['error' => 'Customer not found']);
    $card = is_array($db['users'][$idx]['blackCard'] ?? null) ? $db['users'][$idx]['blackCard'] : null;
    if (!$card) jout(404, ['error' => 'This customer has no Shivaa Black card']);
    $previous = (string)($card['expiresAt'] ?? '');
    $until = strtotime($previous);
    /* A live card EXTENDS from its own expiry, so renewing early never takes
       away a day the member already paid for. */
    $card['previousExpiresAt'] = $previous;
    $card['expiresAt'] = black_add_months($until !== false && $until > time() ? $previous : now_iso(), $months);
    $card['renewedAt'] = now_iso();
    $card['renewals'] = (int)($card['renewals'] ?? 0) + 1;
    $card['discountPct'] = black_discount_pct();
    $db['users'][$idx]['blackCard'] = $card;
    audit_log($db, 'black-card.renew', ['userId' => $db['users'][$idx]['id'], 'memberId' => $card['memberId'] ?? '',
      'from' => $previous, 'to' => $card['expiresAt'], 'months' => $months, 'renewals' => $card['renewals'], 'by' => 'admin']);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'membership' => black_card_public($card), 'user' => pub_user($db['users'][$idx]),
      'previousExpiresAt' => $previous, 'months' => $months, 'renewals' => $card['renewals']]);
  }
  if ($route === 'admin/black-card/delivery' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $status = (string)($b['status'] ?? '');
    if (!in_array($status, ['to-ship', 'printed', 'shipped'], true))
      jout(400, ['error' => 'status must be to-ship, printed or shipped']);
    $idx = null;
    foreach (($db['users'] ?? []) as $i => $row) if (($row['id'] ?? '') === (string)($b['userId'] ?? '')) { $idx = $i; break; }
    if ($idx === null) jout(404, ['error' => 'Customer not found']);
    $card = is_array($db['users'][$idx]['blackCard'] ?? null) ? $db['users'][$idx]['blackCard'] : null;
    if (!$card) jout(404, ['error' => 'This customer has no Shivaa Black card']);
    if (empty($card['delivery'])) jout(409, ['error' => 'This member has not requested the free physical card yet']);
    $card['delivery']['status'] = $status;
    $card['delivery']['updatedAt'] = now_iso();
    $track = trim((string)($b['trackingNo'] ?? ''));
    if ($track !== '') $card['delivery']['trackingNo'] = mb_substr(preg_replace('/[^A-Za-z0-9 _-]/', '', $track), 0, 60);
    if ($status === 'shipped' && empty($card['delivery']['shippedAt'])) $card['delivery']['shippedAt'] = now_iso();
    $db['users'][$idx]['blackCard'] = $card;
    audit_log($db, 'black-card.delivery.status', ['userId' => $db['users'][$idx]['id'],
      'memberId' => $card['memberId'] ?? '', 'status' => $status, 'trackingNo' => $card['delivery']['trackingNo'] ?? '']);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'membership' => black_card_public($card), 'delivery' => $card['delivery']]);
  }

  /* v229 — the owner's side of the in-store bills. */
  if ($route === 'admin/store-bills' && $method === 'GET') {
    need_admin($db);
    $rows = array_map(fn($b) => bill_public($b, true), array_reverse($db['storeBills'] ?? []));
    jout(200, ['bills' => $rows, 'count' => count($rows), 'storage' => shv_bill_private_dir() !== null,
      'storageDir' => shv_bill_private_dir() !== null ? 'private (outside the web root)' : 'unavailable']);
  }
  if ($route === 'admin/store-bills' && $method === 'POST') {
    need_admin($db);
    rate_block($db, 'bill-create', client_ip(), 300, 3600);
    if (shv_bill_private_dir() === null)
      jout(503, ['error' => 'Private bill storage is unavailable — nothing was saved. Ask the host for a writable folder beside public_html (or set SHIVAA_PRIVATE_BILLS_DIR).']);
    $clean = bill_clean($_POST, true);          // multipart: the fields arrive in $_POST
    if ($clean['error'] !== '') jout(400, ['error' => $clean['error']]);
    $files = bill_files_from_upload([], 6);
    if ($files === null) jout(400, ['error' => 'Each bill takes up to 6 files of 8 MB — jpg, png, webp or pdf, and the file must really be one of those.']);
    if (count($files) < 1) jout(400, ['error' => 'Attach the bill itself — a photo or a PDF of the paper.']);
    $me = need_admin($db);
    $row = [
      'id' => uid('sb'), 'billNo' => $clean['billNo'], 'billDate' => $clean['billDate'],
      'store' => $clean['store'], 'customerName' => $clean['customerName'],
      'phone' => $clean['phone'], 'userId' => '', 'amount' => $clean['amount'],
      'items' => $clean['items'], 'notes' => $clean['notes'], 'files' => $files,
      'createdBy' => (string)($me['id'] ?? 'admin'), 'createdAt' => now_iso(), 'updatedAt' => now_iso(),
    ];
    $linked = bill_link_user($db, $row);
    $db['storeBills'][] = $row;
    audit_log($db, 'bill.create', ['id' => $row['id'], 'billNo' => $row['billNo'],
      'files' => count($files), 'linked' => $linked, 'userId' => $row['userId']]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'linked' => $linked, 'bill' => bill_public($row, true)]);
  }
  if (preg_match('#^admin/store-bills/([\w-]+)$#', $route, $mBA) && in_array($method, ['POST', 'DELETE'], true)) {
    need_admin($db);
    $bi = bill_index($db, $mBA[1]);
    if ($bi === null) jout(404, ['error' => 'Bill not found']);
    if ($method === 'DELETE') {
      $row = $db['storeBills'][$bi];
      $gone = 0;
      foreach (($row['files'] ?? []) as $f) if (is_array($f) && shv_bill_unlink((string)($f['ref'] ?? ''))) $gone++;
      array_splice($db['storeBills'], $bi, 1);
      audit_log($db, 'bill.delete', ['id' => $mBA[1], 'billNo' => (string)($row['billNo'] ?? ''), 'filesUnlinked' => $gone]);
      db_save($DB_FILE, $db);
      jout(200, ['ok' => true, 'deleted' => $mBA[1], 'filesUnlinked' => $gone]);
    }
    /* POST = edit the paper's details, attach more pages, or drop one page. */
    $in = !empty($_POST) ? $_POST : body_json();
    $drop = isset($_GET['dropFile']) ? (int)$_GET['dropFile'] : -1;
    $row = $db['storeBills'][$bi];
    if ($drop >= 0) {
      $files = array_values(array_filter(($row['files'] ?? []), 'is_array'));
      if ($drop >= count($files)) jout(404, ['error' => 'That page of the bill does not exist.']);
      $ref = (string)($files[$drop]['ref'] ?? '');
      if ($ref !== '') shv_bill_unlink($ref);
      array_splice($files, $drop, 1);
      $row['files'] = $files;
      audit_log($db, 'bill.file.drop', ['id' => $row['id'], 'index' => $drop, 'left' => count($files)]);
    }
    $clean = bill_clean(is_array($in) ? $in : [], false);
    foreach (['billNo', 'billDate', 'store', 'customerName', 'phone', 'amount', 'items', 'notes'] as $k) {
      if (!array_key_exists($k, $in)) continue;
      if ($k === 'billDate' && $clean['billDate'] === '') continue;      // never blank a real date
      if ($k === 'billDate' && strcmp($clean['billDate'], date('Y-m-d', time() + 86400)) > 0)
        jout(400, ['error' => 'A bill date cannot be in the future.']);
      $row[$k] = $clean[$k];
    }
    if (!empty($_FILES)) {
      if (shv_bill_private_dir() === null)
        jout(503, ['error' => 'Private bill storage is unavailable — nothing was saved.']);
      $files = bill_files_from_upload(array_values(array_filter(($row['files'] ?? []), 'is_array')), 6);
      if ($files === null) jout(400, ['error' => 'Each bill takes up to 6 files of 8 MB — jpg, png, webp or pdf, and the file must really be one of those.']);
      $row['files'] = $files;
    }
    if (($row['phone'] ?? '') !== '' && (string)($row['userId'] ?? '') === '') bill_link_user($db, $row);
    $row['updatedAt'] = now_iso();
    $db['storeBills'][$bi] = $row;
    audit_log($db, 'bill.update', ['id' => $row['id'], 'billNo' => (string)($row['billNo'] ?? ''),
      'files' => count(array_filter(($row['files'] ?? []), 'is_array')), 'userId' => (string)($row['userId'] ?? '')]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'bill' => bill_public($row, true)]);
  }

  /* ── coupons ── */
  if ($route === 'coupons/validate' && $method === 'POST') {
    $b = body_json();
    $cu = req_user($db);
    rate_block($db, 'coupon-ip', client_ip(), 80, 3600);
    if ($cu) rate_block($db, 'coupon-u', $cu['id'] ?? '?', 120, 3600);
    if (($c = coupon_resolve($db, $b['code'] ?? '', $cu)) !== null) {
      if ((float)($b['amount'] ?? 0) < (float)($c['minOrder'] ?? 0)) jout(400, ['error' => 'Minimum order ₹' . number_format((float)$c['minOrder']) . ' for ' . $c['code']]);
      // v84 — same server-side flags the order route enforces
      if ($cu && !empty($c['oncePerUser'])) {
        foreach ($db['orders'] as $__o) if (($__o['userId'] ?? '') === $cu['id'] && (($__o['coupon'] ?? '') === $c['code'])) jout(400, ['error' => 'You have already used ' . $c['code'] . '.']);
      }
      if ($cu && !empty($c['forNewUsers'])) {
        foreach ($db['orders'] as $__o) if (($__o['userId'] ?? '') === $cu['id'] && ($__o['status'] ?? '') !== 'Cancelled') jout(400, ['error' => $c['code'] . ' is for first orders only.']);
      }
      /* v184 — the server, not the browser, decides how much this coupon
         saves. It used to hand back the coupon and let the client do
         `subtotal x value%`, which is right for a whole-order coupon and
         quietly overstates a making-charges one. The checkout now shows this
         figure and the order route recomputes the identical one. */
      $mkTotal = (float)($b['makingTotal'] ?? $b['makingAmount'] ?? 0);
      if ($mkTotal < 0) $mkTotal = 0;
      $calc = coupon_discount($c, (float)($b['amount'] ?? 0), $mkTotal);
      $c['scope'] = $calc['scope'];
      $c['discount'] = $calc['discount'];
      $c['discountBase'] = $calc['base'];
      if ($calc['scope'] === 'making' && $calc['base'] <= 0)
        jout(400, ['error' => $c['code'] . ' takes off making charges — this bag carries none (bullion and stones are already at shop rate).']);
      if ($calc['scope'] === 'making') { $c['type'] = 'making_percent'; $c['eligibleBasis'] = (int)round($calc['base']); }
      jout(200, $c);
    }
    jout(404, ['error' => 'Invalid coupon code']);
  }
  if ($route === 'coupons' && $method === 'GET') {
    $u = req_user($db);
    $list = ($u && $u['role'] === 'admin') ? $db['coupons'] : array_values(array_filter($db['coupons'], fn($c) => coupon_live($c) && coupon_for_user($c, $u)));
    if ($u && ($__bk = black_coupon_for_user($u))) $list[] = $__bk;
    if ($u && ($__pr = premium_coupon_for_user($u))) $list[] = $__pr;
    jout(200, ['coupons' => $list]);
  }
  if ($route === 'coupons' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    // v82 — sanitize coupon definitions (defense in depth for the order math)
    $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9\-]/', '', (string)($b['code'] ?? '')), 0, 24));
    if ($code === '') jout(400, ['error' => 'Coupon code required (letters, digits, dash)']);
    foreach ($db['coupons'] as $cc) if (strtoupper($cc['code']) === $code) jout(409, ['error' => 'That code already exists']);
    $type = ($b['type'] ?? 'percent') === 'flat' ? 'flat' : 'percent';
    $value = (float)($b['value'] ?? 0);
    $value = $type === 'percent' ? max(0, min(100, $value)) : max(0, min(10000000, $value));
    // v83 — whitelist coupon fields (array_merge($b, …) used to store every
    // raw body key) and bound the customer-visible note.
    $clean = ['code' => $code, 'type' => $type, 'value' => $value,
      'minOrder' => max(0, min(10000000, (float)($b['minOrder'] ?? 0))),
      'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 140),
      // v184 — what the coupon discounts (see coupon_scope()). Absent means
      // 'all', which is exactly what every coupon written before v184 did.
      'scope' => coupon_scope($b),
      // v86 — real booleans; a string "false" used to be truthy under !empty()
      'active' => array_key_exists('active', $b) ? in_array($b['active'], [true, 'true', '1', 1], true) : true,
      'oncePerUser' => in_array($b['oncePerUser'] ?? false, [true, 'true', '1', 1], true),
      'forNewUsers' => in_array($b['forNewUsers'] ?? false, [true, 'true', '1', 1], true)];
    // v86 — expiry must be a real ISO/date string (a corrupt expiry otherwise
    // makes strtotime() return false and the coupon never expires)
    if (array_key_exists('expiresAt', $b) && trim((string)$b['expiresAt']) !== '') {
      $ex = trim((string)$b['expiresAt']);
      if (strtotime($ex) === false) jout(400, ['error' => 'Coupon expiry must be a valid date']);
      $clean['expiresAt'] = mb_substr($ex, 0, 40);
    }
    if (!empty($b['forUser']) && is_string($b['forUser'])) $clean['forUser'] = mb_substr($b['forUser'], 0, 40);
    $db['coupons'][] = array_merge(['id' => uid('c')], $clean);
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }

  /* v184 — edit an existing coupon. This exists because of a real one: a coupon
     whose NOTE says "20% off making charges" but whose scope is the whole
     order takes 20% of the metal too. The owner needs to be able to correct
     that himself, in one click, without anyone hand-editing the live database.
     Only these fields may move; the code itself and the coupon's history are
     never rewritten. */
  if (preg_match('#^coupons/([\\w-]+)$#', $route, $cpM) && $method === 'PUT') {
    need_admin($db);
    $b = body_json();
    $cp = null; $cpIdx = -1;
    foreach ($db['coupons'] as $i => $c) if ((string)($c['id'] ?? '') === $cpM[1] || strtoupper((string)($c['code'] ?? '')) === strtoupper($cpM[1])) { $cp = &$db['coupons'][$i]; $cpIdx = $i; break; }
    if ($cpIdx < 0) jout(404, ['error' => 'Coupon not found']);
    $changed = [];
    if (array_key_exists('active', $b)) {
      $v = $b['active'];
      $cp['active'] = in_array($v, [true, 'true', '1', 1, 'on', 'yes'], true);
      $changed[] = 'active=' . ($cp['active'] ? 'on' : 'off');
    }
    if (array_key_exists('scope', $b)) {
      $cp['scope'] = coupon_scope(['scope' => $b['scope']]);
      $changed[] = 'scope=' . $cp['scope'];
    }
    if (array_key_exists('value', $b)) {
      $nv = (float)$b['value'];
      if (!is_finite($nv) || $nv < 0 || $nv > ($cp['type'] === 'percent' ? 100 : 10000000))
        jout(400, ['error' => 'Discount value is outside its allowed range']);
      $cp['value'] = $cp['type'] === 'percent' ? round($nv, 4) : (int)round($nv);
      $changed[] = 'value=' . $cp['value'];
    }
    if (array_key_exists('minOrder', $b)) {
      $nv = (float)$b['minOrder'];
      if (!is_finite($nv) || $nv < 0 || $nv > 10000000) jout(400, ['error' => 'Minimum order is outside its allowed range']);
      $cp['minOrder'] = (int)round($nv);
      $changed[] = 'minOrder=' . $cp['minOrder'];
    }
    if (array_key_exists('expiresAt', $b)) {
      $ex = trim((string)$b['expiresAt']);
      if ($ex === '') { unset($cp['expiresAt']); $changed[] = 'expiresAt=cleared'; }
      else {
        if (strtotime($ex) === false) jout(400, ['error' => 'Coupon expiry must be a valid date']);
        $cp['expiresAt'] = mb_substr($ex, 0, 40);
        $changed[] = 'expiresAt=' . $cp['expiresAt'];
      }
    }
    if (array_key_exists('note', $b)) {
      $cp['note'] = mb_substr(trim((string)$b['note']), 0, 140);
      $changed[] = 'note';
    }
    if (!$changed) jout(400, ['error' => 'Nothing to change']);
    audit_log($db, 'coupon.updated', ['code' => $cp['code'] ?? '?', 'changes' => implode(', ', $changed)]);
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'coupon' => $cp]);
  }

  /* ══════════════════════════════════════════════════════════════════════
     v184 ── Amrita ji's thank-you page ──
     One private, phone-first page for one guest. It asks how the sandwiches
     were, lets her choose what she would like next, confirms her mobile
     number with the SAME OTP system every retail customer uses, and then
     issues one real coupon: 20% off making charges.

     Two things make this safe to switch on and off without a deployment:

       1. The page is dark by default. It renders only while
          settings.amritaPage is true. The owner turns the switch on in
          Admin → Settings, and turns it off when he is done.
       2. The switch is enforced HERE, not just in the browser. With it off
          this route answers 404 and no new card can be minted — so the
          one-click "remove this page" really does close the door, not only
          hide the link.

     Her record lives in its own collection (amritaGuests) and is never
     deleted when the page is switched off. Removing the page must never cost
     her the card she was given.
     ══════════════════════════════════════════════════════════════════════ */
  $AMRITA_DISHES = [
    'idli'   => ['title' => 'Idli Sambhar', 'sub' => 'with special coconut chutney'],
    'dosa'   => ['title' => 'Special Veg-Cheese Dosa', 'sub' => 'with 2 secret chutney recipes'],
    'paneer' => ['title' => 'Paneer Butter Masala', 'sub' => 'with laccha paratha'],
  ];
  function amrita_card_code(array $db): string {
    // System-allotted, and unambiguous to read aloud: no 0/O, no 1/I.
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 40; $try++) {
      $a = ''; $b = '';
      for ($i = 0; $i < 4; $i++) { $a .= $alpha[random_int(0, strlen($alpha) - 1)]; $b .= $alpha[random_int(0, strlen($alpha) - 1)]; }
      $code = 'AMR-' . $a . '-' . $b;
      $clash = false;
      foreach ($db['coupons'] as $c) if (strtoupper((string)($c['code'] ?? '')) === $code) { $clash = true; break; }
      if (!$clash) return $code;
    }
    return 'AMR-' . strtoupper(bin2hex(random_bytes(4)));
  }
  if ($route === 'amrita/card' && $method === 'POST') {
    // ── the one-click kill switch, enforced on the server ──
    if (empty($db['settings']['amritaPage']))
      jout(404, ['error' => 'This page is no longer available.']);
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Please confirm your mobile number first.']);
    $b = body_json();
    $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    // A missing or malformed number is a form mistake, and says so plainly —
    // checked BEFORE the session comparison, so a guest who simply has not
    // typed one yet is never told to "confirm" it.
    if (!preg_match('#^[6-9]\d{9}$#', $phone))
      jout(400, ['error' => 'Please add your 10-digit mobile number.']);
    // The OTP session already proves possession of this number; require the
    // submitted number to be the one that was verified. A token for one
    // account can never mint a card addressed to another.
    $uPhone = substr(preg_replace('/\D/', '', (string)($u['phone'] ?? '')), -10);
    if ($phone !== $uPhone)
      jout(403, ['error' => 'Please confirm the mobile number you verified.']);
    $stars = (int)($b['stars'] ?? 0);
    if ($stars < 1 || $stars > 5) jout(400, ['error' => 'Please rate the sandwiches first.']);
    $dish = (string)($b['dish'] ?? '');
    if (!isset($AMRITA_DISHES[$dish])) jout(400, ['error' => 'Please choose what you would like next.']);
    rate_block($db, 'amrita-card-ip', client_ip(), 20, 3600);
    rate_block($db, 'amrita-card-u', $u['id'], 10, 3600);
    if (!is_array($db['amritaGuests'] ?? null)) $db['amritaGuests'] = [];
    $name = mb_substr(trim((string)($b['name'] ?? ($u['name'] ?? ''))), 0, 80);
    if ($name === '') jout(400, ['error' => 'Please add your name.']);
    // Idempotent: a refreshed page or a re-tapped button must never mint a
    // second coupon for the same person.
    $existing = null;
    foreach ($db['amritaGuests'] as $g) if (($g['userId'] ?? '') === $u['id']) { $existing = $g; break; }
    if ($existing && !empty($existing['cardCode'])) {
      jout(200, ['ok' => true, 'card' => $existing['cardCode'], 'dish' => $AMRITA_DISHES[$existing['dish'] ?? $dish] ?? $AMRITA_DISHES[$dish], 'already' => true]);
    }
    $code = amrita_card_code($db);
    $coupon = ['id' => uid('c'), 'code' => $code, 'type' => 'percent', 'value' => 20,
      'minOrder' => 0, 'active' => true,
      // v184 — the point of the whole page: 20% off MAKING CHARGES. Without
      // this scope a percent coupon takes 20% of the metal too.
      'scope' => 'making',
      'oncePerUser' => true, 'forUser' => $u['id'],
      'kind' => 'amrita',
      'title' => '20% off making charges',
      'note' => 'A thank-you card from Shivaa — 20% off the making charges on your order.'];
    $db['coupons'][] = $coupon;
    $guest = ['id' => uid('am'), 'userId' => $u['id'], 'name' => $name, 'phone' => $phone,
      'stars' => $stars, 'dish' => $dish, 'cardCode' => $code, 'couponId' => $coupon['id'],
      'ip' => trim(explode(',', client_ip())[0]), 'createdAt' => now_iso()];
    $db['amritaGuests'][] = $guest;
    audit_log($db, 'amrita.card.issued', ['userId' => $u['id'], 'card' => $code, 'stars' => $stars, 'dish' => $dish]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'card' => $code, 'dish' => $AMRITA_DISHES[$dish], 'already' => false]);
  }
  if ($route === 'amrita/guest' && $method === 'GET') {
    // admin-only read-back, so the owner can see her details without guessing
    need_admin($db);
    jout(200, ['guests' => array_values($db['amritaGuests'] ?? [])]);
  }

  /* ── orders ── */
  if ($route === 'orders' && $method === 'POST') {
    $u = req_user($db);
    /* v142 · GUEST EXPRESS CHECKOUT — previously an order without an account was
       refused outright, so the whole buy journey (login → typed address → coupon
       → Cashfree → order page) could never be skipped. With the flag on, a guest
       order is allowed because it is SAFE, not because it is simpler:
         · the delivery phone/gst fields are still validated exactly like before
         · the customer id can only ever be its own synthetic 'guest' value
         · member-only coupons and loyalty points are silently off
         · the order is tagged guest:true and the returned object carries a
           one-way access pin — it does NOT open the member account surface
       The flag defaults OFF; nothing about existing member checkout moves. */
    $guestBuyOk = !empty($db['settings']['guestCheckout']);
    if (!$u && !$guestBuyOk) jout(401, ['error' => 'Login required to place order']);
    $userId = $u ? $u['id'] : ($guestBuyOk ? 'guest' : null);
    rate_block($db, 'order-ip', client_ip(), $guestBuyOk ? 300 : 60, 3600);
    rate_block($db, 'order-u', $u ? $u['id'] : 'guest-ip:' . client_ip(), 40, 3600);
    $b = body_json();
    /* v254 \u00b7 DPDP \u2014 guest orders also need an explicit 18+ confirmation.
       Members already passed the age gate at registration. */
    if (!$u && empty($b['ageConfirmed'])) jout(400, ['error' => 'Please confirm you are 18 or older to place an order.']);
    if (!is_array($b['items'] ?? null) || !count($b['items'])) jout(400, ['error' => 'Cart is empty']);
    if (count($b['items']) > 100) jout(400, ['error' => 'Too many cart items (max 100 per order).']);
    $pm = (string)($b['paymentMethod'] ?? 'Online');
    if (!in_array($pm, ['Online', 'COD', 'WhatsApp'], true)) jout(400, ['error' => 'Unknown payment method.']);
    /* v142 — a guest express order carries a provisional address that Cashfree
       replaces on payment; COD and WhatsApp settle (or get confirmed) without
       that payment, so they would leave an unshippable placeholder order.
       Guest buying is prepaid-online only, enforced server-side: a crafted
       request cannot dodge it. Members keep COD/WhatsApp as before. */
    if (!$u && $pm !== 'Online')
      jout(400, ['error' => 'Guest checkout can only pay online (UPI / card / net-banking). Sign in to choose cash on delivery or WhatsApp.']);
    $b['paymentMethod'] = $pm;
    // Bound free-text checkout fields before they are stored/printed on invoices.
    if (is_array($b['address'] ?? null)) {
      $af = [];
      foreach ($b['address'] as $ak => $av) {
        if (count($af) >= 20) break;
        if (!preg_match('/^[A-Za-z0-9_]{1,30}$/', (string)$ak)) continue;
        if (is_scalar($av)) $af[$ak] = mb_substr(trim((string)$av), 0, 160);
      }
      $b['address'] = $af;
      // v84 — the invoice/shipper phone & pincode must be real even when the
      // order doesn't reference a saved address (same grammar as address book)
      if (!empty($af['phone'])) {
        $oPhone = substr(preg_replace('/\D/', '', (string)$af['phone']), -10);
        if (!preg_match('/^[6-9]\d{9}$/', $oPhone)) jout(400, ['error' => 'Enter a valid 10-digit delivery mobile']);
        $af['phone'] = $oPhone;
      }
      if (!empty($af['pincode']) && !preg_match('/^\d{6}$/', (string)$af['pincode'])) jout(400, ['error' => 'Pincode must be 6 digits']);
      $b['address'] = $af;
    } else $b['address'] = [];
    // v84 — jewellery is a physical good: the API used to accept orders with
    // NO delivery address at all (a crafted request, or a broken client),
    // which then sat unshippable in the admin queue. Require the same fields
    // the checkout form collects.
    $af = $b['address'];
    foreach (['name', 'phone', 'line', 'city', 'pincode'] as $ak) {
      if (!isset($af[$ak]) || trim((string)$af[$ak]) === '')
        jout(400, ['error' => 'Complete delivery address required (name, mobile, address, city, pincode).']);
    }
    /* v143/v154 — guest contact rules, final form. v143 existed because an
       EMPTY customer_phone made Cashfree itself refuse the order. The owner's
       19-Sep rule ("tap goes DIRECTLY to the cashfree payment portal"; "the
       customer can type their number on Cashfree's side") lets exactly ONE
       shape bypass the typed-phone demand: the CANONICAL boundary signature —
       every field an exact match — and only while the Express switch AND the
       Cashfree provider are both on. The real number then lives on Cashfree's
       verified side and the paid sweep promotes it into this row. ANY other
       guest order still needs a real 10-digit mobile, or it never existed. */
    $exSig = ($db['settings']['guestCheckout'] ?? null) === true
          && ($db['settings']['payProvider'] ?? 'demo') === 'cashfree'
          && (string)($af['name'] ?? '') === 'Valued Customer'
          && (string)($af['line'] ?? '') === 'Collected on Cashfree (verified address)'
          && (string)($af['city'] ?? '') === 'Pending verification'
          && (string)($af['state'] ?? '') === 'Pending verification'
          && (string)($af['pincode'] ?? '') === '000000';
    $gPhone = substr(preg_replace('/\D/', '', (string)($af['phone'] ?? '')), -10);
    if (!$u) {
      if ($exSig && ($gPhone === '9999999999' || $gPhone === '')) {
        $b['address']['phone'] = '9999999999';   // Cashfree's page replaces it at payment
      } elseif (!preg_match('/^[6-9]\d{9}$/', $gPhone) || $gPhone === '9999999999')
        jout(400, ['error' => 'Please enter your real 10-digit mobile number — Cashfree needs it to start the payment.']);
    } else {
      if ($exSig && ($gPhone === '9999999999' || $gPhone === '')) {
        $uPhone = preg_replace('/\D/', '', (string)($u['phone'] ?? ''));
        $b['address']['phone'] = (strlen($uPhone) >= 10 && preg_match('/^[6-9]\d{9}$/', substr($uPhone, -10))) ? substr($uPhone, -10) : '9999999999';
      }
    }
    $R = current_rates($db);
    /* v57: honour a 20-minute checkout rate lock — accepted only inside a
       2% safety band so a locked quote can never be abused. */
    $lockedR = null;
    if (!empty($b['rateLock']['stampedAt']) && !empty($b['rateLock']['rates'])) {
      $stamp = strtotime((string)$b['rateLock']['stampedAt']);
      /* v135 (#20) — the window the customer is promised is rateLockMinutes
         (pay/config publishes it and the checkout counts it down, clamped to
         5–60 min), but this check was hardcoded to 1200 s. With rateLockMinutes
         set to 30 the UI counted down half an hour while every lock older than
         20 minutes was silently dropped here and the order priced at LIVE
         rates — a price-integrity bug on a shop selling by the gram. */
      $lockSec = max(300, min(3600, (int)($db['settings']['rateLockMinutes'] ?? 20) * 60));
      $allowLock = true;
      /* v142 — a rate lock only makes sense when the shopper has been ON the
         checkout watching the countdown; requiring it of a walked-in guest
         order would fail every express purchase. Guests are priced live. */
      if (!$u) $allowLock = false;
      if ($allowLock && $stamp !== false && $stamp <= time() && (time() - $stamp) <= $lockSec) {
        $L = (array)$b['rateLock']['rates']; $ok = true;
        foreach (['gold22','gold24','gold18','silver'] as $rk) {
          if (isset($L[$rk]) && is_numeric($L[$rk]) && !empty($R[$rk])
              && abs(((float)$L[$rk] - (float)$R[$rk]) / (float)$R[$rk]) > 0.02) $ok = false;
        }
        if ($ok) { foreach (['gold22','gold24','gold18','silver'] as $rk) if (isset($L[$rk]) && is_numeric($L[$rk])) $R[$rk] = (float)$L[$rk]; $lockedR = $L; }
      }
    }
    $subtotal = 0; $items = []; $makingBase = 0;
    $allProds = array_merge($db['products'], array_values(campaign_studs_catalog()));
    foreach (($b['items'] ?? []) as $it) {
      if (!is_array($it)) jout(400, ['error' => 'Invalid cart item — refresh your bag.']);
      $found = false;
      $qty = (int)($it['qty'] ?? 1);
      if ($qty < 1) $qty = 1; elseif ($qty > 99) $qty = 99;
      $targetId = (string)($it['id'] ?? ($it['productId'] ?? ''));
      foreach ($allProds as $prod) if ($prod['id'] === $targetId || ($prod['sku'] ?? '') === $targetId) {
        if (empty($prod['active'])) jout(400, ['error' => 'A selected design is no longer available — refresh your bag.']);
        $found = true;
        $pr = compute_price($prod, $R);
        if ($pr['ratePerGram'] <= 0) jout(503, ['error' => 'Pricing for this metal is unavailable — please retry later or contact the shop.']);
        $line = ['productId' => $prod['id'], 'sku' => $prod['sku'] ?? $prod['id'], 'name' => $prod['name'], 'img' => $prod['images'][0] ?? null,
                 'qty' => $qty, 'weightG' => $prod['weightG'], 'purity' => $prod['purity'], 'metal' => $prod['metal'],
                 'hsn' => ($prod['metal'] ?? '') === 'Silver' ? '71131110' : '71131910',
                 'unitPrice' => $pr['total'], 'ratePerGram' => $pr['ratePerGram'], 'makingCharge' => $pr['makingCharge'], 'gst' => $pr['gst'],
                 'size' => isset($it['size']) ? mb_substr(trim((string)$it['size']), 0, 30) : null,
                 'engraving' => isset($it['engraving']) ? mb_substr(trim((string)$it['engraving']), 0, 80) : null];
        if (!empty($prod['isCampaignStud']) || array_key_exists($prod['id'], campaign_studs_catalog())) {
          $line['isCampaignStud'] = true;
          $line['campaignStud'] = true;
        }
        $subtotal += $line['unitPrice'] * $line['qty'];
        // v184 — the making-charge part of this line, kept separately so a
        // making-scoped coupon can be limited to it. The server prices it.
        $makingBase += ((float)($pr['makingCharge'] ?? 0)) * $qty;
        $items[] = $line; break;
      }
      if (!$found) jout(400, ['error' => 'A selected design was not found — refresh your bag.']);
    }
    if (!$items) jout(400, ['error' => 'Cart is empty']);
    // v83 — fail closed: never accept an order priced against a dead/zero rate
    // feed (metal value would collapse to ₹0 + stones).
    if ($subtotal <= 0) jout(503, ['error' => 'Live pricing is temporarily unavailable — please retry in a minute, or order on WhatsApp.']);
    $coupon = null;
    if (!empty($b['coupon']) && !empty($u)) $coupon = coupon_resolve($db, $b['coupon'], $u);
    // v84 — honour the admin's "once per customer" / "new customers only"
    // flags server-side (the checkout UI only hid the code; the API used it).
    if ($coupon && !empty($coupon['oncePerUser'])) {
      foreach ($db['orders'] as $__o) if (($__o['userId'] ?? '') === $u['id'] && (($__o['coupon'] ?? '') === $coupon['code'])) { $coupon = null; break; }
    }
    if ($coupon && !empty($coupon['forNewUsers'])) {
      foreach ($db['orders'] as $__o) if (($__o['userId'] ?? '') === $u['id'] && ($__o['status'] ?? '') !== 'Cancelled') { $coupon = null; break; }
    }
    $discount = 0; $couponScope = 'all'; $couponDisc = 0;
    if ($coupon && $subtotal >= (float)($coupon['minOrder'] ?? 0)) {
      // v82 — clamp every coupon into 0…subtotal; a mistyped percent/value
      // (negative, >100%) must never inflate the total or pay the customer.
      // v184 — and slice the right thing: a making-charges coupon takes its
      // percentage off the making charges only, never off the metal.
      $calc = coupon_discount($coupon, $subtotal, $makingBase);
      $discount = $calc['discount']; $couponDisc = (float)$calc['discount'];
      $couponScope = $calc['scope'];
    }
    $pointsUsed = 0;
    if (!empty($b['usePoints']) && !empty($u)) {
      $maxPts = (int)min((float)($u['loyaltyPoints'] ?? 0), floor($subtotal * 0.1));
      $pointsUsed = max(0, (int)min($maxPts, (int)floor(max(0, $subtotal - $discount))));
      $discount += $pointsUsed;
    }
    $discount = min($discount, $subtotal);   // combined discounts never exceed the goods value
    $freeShip = (float)($db['settings']['freeShipAbove'] ?? 50000);
    $shipping = $subtotal >= $freeShip ? 0 : (int)($db['settings']['shippingFee'] ?? 250);
    /* v190 — a coupon with freeShipping (the FREEDEL card) waives the delivery fee */
    if ($coupon && !empty($coupon['freeShipping']) && $subtotal >= (float)($coupon['minOrder'] ?? 0)) $shipping = 0;
    /* v58 — prepaid incentive: online prepayment earns an instant discount
       (default 2%); COD/WhatsApp orders pay the full total. */
    $pm = $b['paymentMethod'] ?? 'Online';
    $prepaidPct = (float)($db['settings']['prepaidPct'] ?? 2);
    $prepaid = 0;
    if ($pm === 'Online' && $prepaidPct > 0) $prepaid = (int)round($subtotal * $prepaidPct / 100);
    /* v58 — optional COD handling fee (percentage of subtotal); default 0 */
    $codFeePct = (float)($db['settings']['codFeePct'] ?? 0);
    $codFee = ($pm === 'COD' && $codFeePct > 0) ? (int)round($subtotal * $codFeePct / 100) : 0;
    /* v135 (#8) — the checkout has always promised "Cash on Delivery available
       on orders below ₹50,000", but only the UI ever enforced it, and only on
       pincode grounds. The API accepted COD for any amount, so a crafted
       request could place a ₹3,00,000 order with nothing paid up front. The
       ceiling is now a server-side setting (codMaxAmount, default 50000). */
    $codMax = (int)($db['settings']['codMaxAmount'] ?? 50000);
    if ($pm === 'COD' && $codMax > 0 && $subtotal > $codMax)
      jout(400, ['error' => 'Cash on delivery is available up to ₹' . number_format($codMax) . ' — for this order please pay online, or order on WhatsApp.']);
    $total = max(0, $subtotal - $discount - $prepaid + $codFee + $shipping);
    $earned = (int)floor($total / 100);
    /* v136 (#25) — the GST invoice number is NO LONGER minted here.
       v114 assigned it the instant the order row was created, so a customer
       who opened checkout and walked away without paying still burned a
       sequential invoice number (GST filing expects a continuous series), and
       the order page printed "Tax invoice SHV/…" over money never received.
       The number is now minted by order_issue_invoice() the moment the order
       reaches Paid. Owner decision 18 Sep 2026: COD included — a COD invoice
       is issued only after the cash is collected, not at dispatch.
       Orders already in the database keep the number they carry (below is a
       no-op for them), so the historical series stays continuous. */
    $order = [
      'id' => biz_id('SHV'), 'hsn' => '71131910',
      'userId' => $userId, 'userName' => $u ? $u['name'] : trim((string)($b['address']['name'] ?? 'Valued customer')), 'items' => $items,
      'address' => $b['address'] ?? (object)[], 'paymentMethod' => $pm,
      'paymentStatus' => $pm === 'COD' ? 'Pending (COD)' : ($pm === 'WhatsApp' ? 'Confirm on WhatsApp' : 'Awaiting payment'),
      'subtotal' => $subtotal, 'discount' => $discount, 'prepaidDiscount' => $prepaid, 'codFee' => $codFee,
      'pointsUsed' => $pointsUsed, 'coupon' => $coupon['code'] ?? null,
      'makingChargeDiscount' => $couponScope === 'making' ? round($couponDisc, 2) : 0,
      // v184 — which base the coupon actually took its slice from, so the
      // order row itself shows why the discount is what it is.
      'couponScope' => $couponScope,
      'shipping' => $shipping, 'total' => $total, 'earnedPoints' => $earned,
      /* v137 (#16) — marks this order as one whose points are deferred to
         payment. order_grant_points() refuses to act without it, which is what
         keeps pre-v137 orders (points already banked at creation, no marker)
         from being credited a second time when they are later marked Paid. */
      'pointsDeferred' => true,
      'rateSnapshot' => array_merge($R, ['stampedAt' => now_iso(), 'locked' => $lockedR !== null]),
      'status' => 'Placed', 'createdAt' => now_iso(), 'timeline' => [['s' => 'Placed', 't' => now_iso()]],
    ];
    /* v142/v161 — guest express orders: tag them and mint the access pin. `tail` is
       private entropy that enters the pin hash and is never sent to the browser.
       The derived pin IS returned to its buyer for authenticated guest links. */
    if (!$u || $exSig) {
      if (!$u) $order['guest'] = true;
      $order['tail'] = bin2hex(random_bytes(12));
      if (!$u) $order['email'] = '';
    }
    foreach ($order['items'] as &$reserved) {
      $reserved['stockReserved'] = 0;
      foreach ($db['products'] as &$prodStock) if ($prodStock['id'] === $reserved['productId']) {
        $reserved['stockReserved'] = min(max(0, (int)($prodStock['stock'] ?? 0)), (int)$reserved['qty']);
        $prodStock['stock'] = max(0, (int)($prodStock['stock'] ?? 0)) - $reserved['stockReserved'];
        break;
      }
      unset($prodStock);
    }
    unset($reserved);
    $db['orders'][] = $order;
    /* v137 (#16) — only the REDEMPTION happens here; the earning does not.
       Redeeming at checkout is correct (it prices this order), but crediting
       `earnedPoints` in the same write meant an abandoned cart permanently
       granted spendable points against money never received. Earning now
       happens in order_grant_points() when the order reaches Paid. */
    foreach ($db['users'] as &$uu) if ($u && $uu['id'] === $u['id']) {
      $uu['loyaltyPoints'] = max(0, (int)($uu['loyaltyPoints'] ?? 0) - $pointsUsed);
    }
    unset($uu);
    shv_billing_emit_order($db, $order, 'order.created');
    db_save($DB_FILE, $db);
    /* v142/v161 — order gets the access pin (`pin`, never persisted to the database)
       that lets the order page read / pay / poll without a member account. */
    $resp = shv_public_order($order);
    if (!$u || $exSig || !empty($order['guest']) || !empty($order['tail'])) {
      $resp['pin'] = shv_guest_pin($order);
    }
    jout(200, $resp);
  }
  if ($route === 'orders' && $method === 'GET') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Login required']);
    $list = $u['role'] === 'admin' ? $db['orders'] : array_values(array_filter($db['orders'], fn($o) => $o['userId'] === $u['id']));
    jout(200, ['orders' => array_map('shv_public_order', array_reverse(array_values($list)))]);
  }
  if (preg_match('#^orders/([\w-]+)$#', $route, $m)) {
    $o = null; foreach ($db['orders'] as $x) if ($x['id'] === $m[1]) $o = $x;
    if ($method === 'GET') {
      $u = req_user($db);
      if (!$o) jout(404, ['error' => 'Not found']);
      $guestPinOk = (($o['guest'] ?? false) === true) && hash_equals(shv_guest_pin($o), trim((string)($_GET['pin'] ?? '')));
      if (($o['userId'] ?? '') !== ($u['id'] ?? '') && ($u['role'] ?? '') !== 'admin' && !$guestPinOk) jout(403, ['error' => 'Not yours']);
      jout(200, ['order' => shv_public_order($o)]);
    }
    if ($method === 'PUT') {
      need_admin($db);
      $patch = body_json();
      foreach ($db['orders'] as &$x) if ($x['id'] === $m[1]) {
        $st = $patch['status'] ?? null;
        if ($st !== null) $st = trim((string)$st);
        if ($st !== null && $st !== '' && !preg_match('/^[A-Za-z0-9 &\-\/.,()\']{1,40}$/', $st)) jout(400, ['error' => 'Status contains invalid characters']);
        if ($st && $st !== $x['status']) {
          $x['status'] = $st; $x['timeline'][] = ['s' => $st, 't' => now_iso()];
          /* v137 — cancelling returns the points the customer redeemed on this
             order. They were deducted at checkout against a purchase that is
             no longer happening. Guarded so repeated status edits cannot
             refund the same points twice. */
          order_restore_points($db, $x);
          /* v137 (#26) — and the stock the same order reserved. */
          order_restore_stock($db, $x);
        }
        if (!empty($patch['paymentStatus']) && !preg_match('/^[A-Za-z0-9 &\-\/.,()]{1,40}$/', (string)$patch['paymentStatus'])) jout(400, ['error' => 'Payment status contains invalid characters']);
        if (!empty($patch['paymentStatus'])) {
          $newPs = substr(trim((string)$patch['paymentStatus']), 0, 40);
          if (strcasecmp($newPs, 'Paid') === 0) $newPs = 'Paid';
          /* v135 (#17) — paymentStatus used to be settable straight from the
             request with no ledger row, no amountPaid and no balance, so the
             customer-facing order page could read "Paid via Online ₹62,877"
             over an empty ledger. Marking an order Paid from the dropdown now
             writes an explicit manual ledger line carrying the reason, so the
             status and the money can never disagree. */
          if (preg_match('/^paid$/i', $newPs)
              && (int)($x['total'] ?? 0) > 0
              && (int)($x['amountPaid'] ?? 0) < (int)$x['total']) {
            $why = substr(trim((string)($patch['reason'] ?? '')) ?: 'Confirmed manually by the shop', 0, 120);
            order_add_payment($x, ['amount' => (int)$x['total'] - (int)($x['amountPaid'] ?? 0),
              'mode' => 'manual', 'ref' => 'manual', 'at' => now_iso(),
              'status' => 'approved', 'note' => $why, 'byAdmin' => true]);
            audit_log($db, 'payment.manual-override', ['order' => $x['id'], 'to' => $newPs, 'reason' => $why]);
          }
          if (preg_match('/^refunded$/i', $newPs) && empty($x['refunds']))
            audit_log($db, 'payment.manual-refund-flag', ['order' => $x['id'],
              'note' => 'status set to Refunded with no gateway refund on record']);
          $x['paymentStatus'] = $newPs;
          /* v136 (#25) — an owner marking an order Paid (including a COD order
             once the cash is in hand) is the moment its Tax Invoice is minted. */
          order_issue_invoice($db, $x);
          order_grant_points($db, $x);   // v137 (#16)
        }
        $o = $x;
      }
      if (!$o) jout(404, ['error' => 'Order not found']);   // v82 — don't answer 200 null for unknown ids
      if (!empty($patch['status']) || !empty($patch['paymentStatus'])) {
        audit_log($db, 'order.updated', ['order' => $m[1], 'status' => $patch['status'] ?? null, 'payment' => $patch['paymentStatus'] ?? null]);
        if (($patch['paymentStatus'] ?? '') !== 'Paid') shv_billing_emit_order($db, $o, 'order.updated');
      }
      db_save($DB_FILE, $db); jout(200, $o);
    }
  }

  /* ════════ v128 · payments — Cashfree hosted checkout (demo until keys added) ════════
     No keys needed to operate: in demo mode checkout offers the UPI QR proof
     flow (or a simulated screen on local builds). Paste the Cashfree App ID +
     Secret Key in admin Settings → Payments and the same routes create real
     Cashfree orders and verify them server-to-server. */
  if ($route === 'pay/config' && $method === 'GET') {
    $s = $db['settings'];
    $provider = cashfree_active_provider($db);
    // v128 — Cashfree hosted checkout is the only live gateway in the UI.
    $cfCfg = cashfree_cfg($db);
    $cfLive = cashfree_ready($db);
    /* v142 — the storefront builds the express checkout ONLY when it sees this
       flag; the flag is on only when the owner has switched it on AND a live
       Cashfree connection exists AND Cashfree One Click Checkout is enabled.
       Those last two are what make the "auto-verify name/number/address, only
       ask for the PIN" promise real — without them it is just a payment form. */
    $guestEnabled = !empty($s['guestCheckout']) && $cfLive && !empty($cfCfg['occ']);
    jout(200, [
      'mode' => $cfLive ? 'cashfree' : 'demo',
      'guestCheckout' => $guestEnabled,
      'provider' => $provider,
      /* v135 (#9) — this route is public and used to broadcast whether the shop
         is running Cashfree sandbox or production. Only a boolean now. */
      'cashfree' => ['ready' => $cfLive, 'test' => $cfCfg['env'] !== 'production'],
      'prepaidPct' => (float)($s['prepaidPct'] ?? 2),
      /* v107 — checkout reads the rate-lock window from here (was hardcoded) */
      'lockMinutes' => (int)($s['rateLockMinutes'] ?? 20),
      'codFeePct' => (float)($s['codFeePct'] ?? 0),
      /* v59 — UPI QR fallback works with zero gateway keys: customer scans
         the counter UPI ID, uploads the payment screenshot; admin approves. */
      'upiId' => (string)($s['upiId'] ?? ''),
      'upiName' => (string)($s['upiName'] ?? 'Shivaa Jewellers'),
      'currency' => 'INR',
    ]);
  }

  /* v152 — the phone-verify routes (callback / result / refetch / config) are REMOVED
     by owner decision 19 Sep: Express to Cashfree direct is the only flow now. */

  /* v151 · api/version — the ONLY honest "did my deploy land?" endpoint. The
     DEPLOY docs had been pointing at an /api/health that never existed (the
     route table has no health entry — it answers Unknown API); this fixes the
     lie by shipping the real one. NOTHING secret: release constants + the same
     four already-public doctor summary lines (no keys, no phones, no names). */
  /* v166 — this endpoint is now the shop's "am I on the latest release?" dial.
     js/v166.js asks it (never cached) on every load, on returning to the tab,
     on focus and every 5 minutes: if `rel` is newer than the release the page
     is running, the page clears its caches and re-enters on the new one. The
     owner's switch `forceLatestVersion` (Admin → Settings, ON by default)
     decides whether that happens by itself or only on the shopper's next
     visit. Public payload on purpose: release constants, one boolean and the
     file times a support agent can compare — no keys, no names, no numbers. */
  if ($route === 'version' && $method === 'GET') {
    $swSrc = (string)@file_get_contents(__DIR__ . '/sw.js');
    $sh = preg_match("/SHELL = '([^']+)'/", $swSrc, $m) ? $m[1] : '?';
    $swRel = (int)(preg_match("/REL\s*=\s*(\d+)/", $swSrc, $mr) ? $mr[1] : 0);
    $idxSrc = (string)@file_get_contents(__DIR__ . '/index.html');
    $idxRel = (int)(preg_match('/__SHIVAA_REL\s*=\s*(\d+)/', $idxSrc, $mi) ? $mi[1] : 0);
    $appRel = (int)(preg_match('/APP_REL\s*=\s*(\d+)/', (string)@file_get_contents(__DIR__ . '/js/app.js'), $ma) ? $ma[1] : 0);
    jout(200, [
      'ok'    => true,
      'rel' => 254,
      'shell' => $sh,
      'builtAt' => (function_exists('date') ? date('c', (int)(@filemtime(__DIR__ . '/index.html') ?: time())) : ''),
      'forceLatest' => (bool)(($db['settings']['forceLatestVersion'] ?? true) !== false),
      'stamp' => ['index' => $idxRel, 'app' => $appRel, 'sw' => $swRel,
                  'matched' => ($idxRel === $appRel && ($swRel === 0 || $swRel === $idxRel))],
      /* v180 — data-source dial: booleans/counts only, never credentials.
         mode 'mysql' = product reads served by Hostinger MySQL right now;
         reason explains any JSON fallback in plain terms. */
      'db' => shv_version_db(),
    ]);
  }

  $find_order_owner = function (string $id) use ($db) {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Login required']);
    foreach ($db['orders'] as $i => $o) if ($o['id'] === $id) {
      if ($o['userId'] !== $u['id'] && ($u['role'] ?? '') !== 'admin') jout(403, ['error' => 'Not your order']);
      return [$i, $o, $u];
    }
    jout(404, ['error' => 'Order not found']);
  };
  if ($route === 'pay/order' && $method === 'POST') {
    $b = body_json();
    /* v142/v161 — guest express order: the charge can be minted with the order's own
       access pin instead of a member token. If a pin is provided, verify against the pin
       first regardless of any lingering auth token, falling back to member lookup. */
    $pin = (string)($b['pin'] ?? '');
    if ($pin !== '') {
      $gr = shv_resolve_order($db, (string)($b['orderId'] ?? ''), $pin);
      if (!empty($gr['o'])) {
        [$i, $o, $u] = [$gr['i'], $gr['o'], $gr['u'] ?? null];
        $guest = !empty($gr['guest']);
      } else {
        jout(403, ['error' => 'Order not found or access code incorrect']);
      }
    } else {
      $guest = false;
      [$i, $o, $u] = $find_order_owner((string)($b['orderId'] ?? ''));
    }
    // v86 — a cancelled order must never create a gateway charge (a customer
    // replaying a stale checkout could otherwise pay for a dead order).
    if (($o['status'] ?? '') === 'Cancelled') jout(400, ['error' => 'This order was cancelled — please place a new order.']);
    // v86 — cap payment-order creation so a scripted checkout can't flood the
    // gateway (Cashfree orders) or the manual proof queue.
    rate_block($db, 'payorder-u', $u ? $u['id'] : 'guest-ip:' . client_ip(), 60, 3600);
    $s = $db['settings'];
    // v60: charge only the outstanding balance (advances / part payments already made)
    $already = (int)($o['amountPaid'] ?? 0);
    if (empty($o['payments']) && ($o['paymentStatus'] ?? '') === 'Paid') $already = max($already, (int)($o['total'] ?? 0));
    $due = max(0, (int)($o['total'] ?? 0) - $already);
    if ($due <= 0) jout(400, ['error' => 'This order is already fully paid']);
    if ($due > 100000000) jout(400, ['error' => 'Amount above the online limit — pay via WhatsApp / RTGS at the shop.']);  // v82 ₹1 cr ceiling
    $amountPaise = (int)round($due * 100);
    /* v128 — Cashfree hosted checkout (Step 1: create the order server-side).
       Cashfree returns an order_id + payment_session_id; the browser then
       opens the hosted page with the JS SDK. Nothing is credited until
       GET /pg/orders/{id} reports PAID (return URL / webhook / poller). */
    if (cashfree_ready($db)) {
      $cfg = cashfree_cfg($db);
      $base = shv_site_base($db);
      $baseOk = filter_var($base, FILTER_VALIDATE_URL) && in_array(strtolower((string)parse_url($base, PHP_URL_SCHEME)), ['http', 'https'], true);
      if (!$baseOk) jout(500, ['error' => 'Site base URL is missing/invalid — set it in Admin → Payments.']);
      if ($cfg['env'] === 'production' && strtolower((string)parse_url($base, PHP_URL_SCHEME)) !== 'https')
        jout(500, ['error' => 'Cashfree production mode needs an https site. Set the https Site URL in Admin → Payments.']);
      $attempts = $db['orders'][$i]['cfAttempts'] ?? [];
      /* v142 — each retry mints a fresh Cashfree session and each one is a
         gateway call; no single order may ever mint unbounded ones (members:
         12, guests: 3 — enough for the happy path, a retry and one bank drop). */
      if (!shv_cap_cf_create($db, $o, $guest))
        jout(429, ['error' => 'Too many payment sessions — please pay on WhatsApp / COD, or contact the shop.']);
      // each retry gets a fresh Cashfree order id; charset [A-Za-z0-9_-], max 50.
      $cfOrderId = cashfree_sanitize_id($o['id'], 44) . '-A' . (count($attempts) + 1);
      $phoneRaw = (string)(($o['address']['phone'] ?? '') ?: ($u['phone'] ?? ''));
      $phone = preg_replace('#\D#', '', $phoneRaw);
      $phone = substr($phone, -10) !== '' ? substr($phone, -10) : '9999999999';
      if ($phone === '9999999999' && !empty($u['phone'])) {
        $uPhone = preg_replace('#\D#', '', (string)$u['phone']);
        if (strlen($uPhone) >= 10 && preg_match('/^[6-9]\d{9}$/', substr($uPhone, -10))) {
          $phone = substr($uPhone, -10);
        }
      }
      if (!$u && $phone === '9999999999'
          && (string)($o['address']['line'] ?? '') !== 'Collected on Cashfree (verified address)')
        jout(400, ['error' => 'Please enter your real mobile number — Cashfree needs a 10-digit phone to start the payment.']);
      $isSentinel = ($phone === '9999999999');
      $isBoundary = ((string)($o['address']['line'] ?? '') === 'Collected on Cashfree (verified address)');
      $name = trim((string)(($o['address']['name'] ?? '') ?: ($u['name'] ?? '')));
      $name = substr(preg_replace('#[<>|]#', '', $name) ?: 'Customer', 0, 60);
      $email = trim((string)($u['email'] ?? $o['email'] ?? ''));
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        // Cashfree wants a syntactically valid email; use a neutral placeholder
        $email = 'orders@' . (preg_replace('#[^a-z0-9.-]#', '', (string)parse_url($base, PHP_URL_HOST)) ?: 'shivaa.in');
      }
      /* v175 — NEVER put the shop's own mobile in front of a customer.
         The old fallback substituted $db['settings']['phone'] — the OWNER'S
         number — whenever the shopper's number was not a plain 10-digit one.
         Every Express-lane customer (whose real number Cashfree collects and
         OTP-verifies on its own page, exactly as the v154 boundary design
         intends) was shown the owner's personal 8905005921 pre-filled in the
         payment form. Cashfree only needs a SYNTACTICALLY VALID 10-digit
         number at create-order (v143 proved an empty one is refused), so the
         placeholder is now a neutral number that belongs to nobody — the same
         treatment the customer_email line above already gets. The customer's
         real number is still used whenever we actually have one. */
      $cfPlaceholder = '9000000000';
      $cfPhone = (strlen($phone) === 10 && preg_match('/^[6-9]\d{9}$/', $phone) && !preg_match('/^(\d)\1{9}$/', $phone))
        ? $phone
        : $cfPlaceholder;
      $payload = [
        'order_id' => $cfOrderId,
        'order_amount' => round($due, 2),
        'order_currency' => 'INR',
        'customer_details' => [
          'customer_id' => cashfree_sanitize_id((string)($u['id'] ?? 'guest'), 32) ?: 'guest',
          'customer_name' => $name,
          'customer_email' => $email,
          'customer_phone' => $cfPhone,   // v143/v161 — always a verified 10-digit number for Cashfree PG
        ],
        'order_meta' => [
          // {order_id} is replaced by Cashfree at redirect time (documented placeholder)
          'return_url' => $base . '/api/pay/cashfree/return?co=' . urlencode($o['id'])
                        . ($u && empty($pin) ? '' : '&pin=' . rawurlencode(shv_guest_pin($o))) . '&order_id={order_id}',   // v142 · guest orders ride their pin home
          'notify_url' => $base . '/api/pay/cashfree/webhook',
        ],
        'order_note' => substr('Shivaa Jewellers order ' . $o['id'], 0, 100),
        'order_tags' => ['checkout_context' => 'Shivaa order ' . $o['id']],
      ];
      /* v139/v161 · One Click Checkout */
      $occOn = !empty($cfg['occ']) || $isSentinel || $isBoundary || $guest;
      if ($occOn) {
        $occBlock = cashfree_occ_block($cfg, $db, $o, $occOn);
        if ($occBlock) {
          $payload = array_merge($payload, $occBlock);
          if ($guest || $isSentinel || $isBoundary || !empty($cfg['cfOccAuth'])) {
            $blockArr =& $payload['products']['one_click_checkout'];
            if (!isset($blockArr['conditions'])) $blockArr['conditions'] = [];
            $hasAuth = false;
            foreach ($blockArr['conditions'] as $__c) {
              if (($__c['key'] ?? '') === 'features' && (($__c['action'] ?? '') === 'ALLOW') && !empty($__c['values'])) {
                $hasAuth = in_array('checkoutAuthenticate', $__c['values'], true);
                break;
              }
            }
            if (!$hasAuth) $blockArr['conditions'][] = ['key' => 'features', 'action' => 'ALLOW', 'values' => ['checkoutAuthenticate']];
            unset($blockArr, $__c);
          }
          $cfgOcc = $cfg; $cfgOcc['apiVersion'] = $cfg['occApiVersion'];
          $res = cashfree_call($cfgOcc, 'POST', '/pg/orders', $payload);
          $rj = $res['json'];
          if (!in_array($res['code'], [200, 201], true) || !is_array($rj) || (string)($rj['payment_session_id'] ?? '') === '') {
            audit_log($db, 'payment.cashfree-occ-fallback', [
              'order' => $o['id'], 'cfOrderId' => $cfOrderId, 'http' => $res['code'],
              'resp' => $rj, 'err' => $res['err'],
              'note' => 'One Click Checkout payload rejected — retrying as a standard hosted checkout',
            ]);
            unset($payload['products'], $payload['cart_details']);
            $occOn = false;
            $cfOrderId = cashfree_sanitize_id($o['id'], 44) . '-A' . (count($attempts) + 2);
            $payload['order_id'] = $cfOrderId;
            $res = cashfree_create_order($cfg, $payload);
          }
        } else { $occOn = false; $res = cashfree_create_order($cfg, $payload); }
      } else {
        $res = cashfree_create_order($cfg, $payload);
      }
      $j = $res['json'];
      $sessionId = is_array($j) ? (string)($j['payment_session_id'] ?? '') : '';
      if (!in_array($res['code'], [200, 201], true) || $sessionId === '') {
        audit_log($db, 'payment.cashfree-init-fail', ['order' => $o['id'], 'http' => $res['code'], 'amount' => (int)$due, 'resp' => $j, 'err' => $res['err']]);
        /* v165 — say WHY. Cashfree's own troubleshooting lists "exceeded the
           maximum amount limit set for your MID" as a create-order rejection
           (new/young merchant accounts carry a per-transaction cap until it is
           raised). The 6 campaign ear studs are the first pieces priced above
           roughly ₹50k, and the amount is the only field in the Create-Order
           payload that changes per product — which is why ONLY those six ever
           saw this error while every lighter piece paid smoothly. Detect that
           case and answer with an honest, actionable line instead of a generic
           "retry in a moment" that could never succeed. */
        $gwCode = strtolower(trim((string)($j['code'] ?? ($j['type'] ?? ''))));
        $gwText = mb_strtolower(trim((string)($j['message'] ?? '') . ' ' . ($j['type'] ?? '') . ' ' . $res['raw']));
        $amtLimit = ($gwCode === 'order_amount_invalid')
          || preg_match('/(maximum|exceed\w*|limit).{0,60}(amount|order_amount)|(amount|order_amount).{0,60}(maximum|exceed\w*|limit)/i', $gwText);
        if ($amtLimit) {
          jout(502, ['error' => 'This piece is above our current online-payment limit — please pay with the UPI QR tab (works for any amount) or on WhatsApp/COD. We are raising the limit with our payment partner.',
                     'kind' => 'amount-limit',
                     'gatewayCode' => $j['code'] ?? ($j['type'] ?? null),
                     'gatewayMessage' => $j['message'] ?? ($res['err'] ?: null)]);
        }
        jout(502, ['error' => 'Cashfree could not start this payment — choose WhatsApp/COD, the UPI QR tab, or retry in a moment.',
                   'gatewayCode' => $j['code'] ?? ($j['type'] ?? null),
                   'gatewayMessage' => $j['message'] ?? ($res['err'] ?: null)]);
      }
      $db['orders'][$i]['cfAttempts'][] = [
        'cfOrderId' => $cfOrderId, 'sessionId' => $sessionId, 'amount' => (int)$due,
        'env' => $cfg['env'], 'at' => now_iso(), 'lastState' => strtoupper((string)($j['order_status'] ?? 'ACTIVE')),
      ];
      $db['orders'][$i]['gateway'] = 'cashfree';
      $db['orders'][$i]['gatewayOrderId'] = $cfOrderId;
      $db['orders'][$i]['cfOcc'] = $occOn;      // v139 — was this attempt a One Click Checkout?
      db_save($DB_FILE, $db);
      jout(200, ['mode' => 'cashfree', 'paymentSessionId' => $sessionId, 'cfOrderId' => $cfOrderId,
                 'amount' => $amountPaise, 'orderId' => $o['id'], 'env' => $cfg['env'],
                 'oneClick' => $occOn]);
    }
    /* No live gateway keys. A local/preview build gets a fake order id whose
       "demo success" works on screen; a PUBLIC host must never hand out
       self-confirmable receipts — send the customer to the real UPI QR +
       owner-approved screenshot flow instead (v82). */
    if (shv_demo_payments_ok($db)) {   // v135 (#21) — dev host AND explicit admin setting, never in production
      $ref = 'demo_' . bin2hex(random_bytes(8));
      $db['orders'][$i]['gatewayOrderId'] = $ref;
      db_save($DB_FILE, $db);
      jout(200, ['mode' => 'demo', 'gatewayOrder' => ['id' => $ref, 'amount' => $amountPaise, 'currency' => 'INR'],
                 'upiId' => (string)($s['upiId'] ?? ''), 'upiName' => (string)($s['upiName'] ?? 'Shivaa Jewellers'),
                 'amount' => $amountPaise, 'orderId' => $o['id']]);
    }
    jout(200, ['mode' => 'upi-proof',
               'upiId' => (string)($s['upiId'] ?? ''), 'upiName' => (string)($s['upiName'] ?? 'Shivaa Jewellers'),
               'amount' => $amountPaise, 'orderId' => $o['id']]);
  }
  if ($route === 'pay/verify' && $method === 'POST') {
    /* v128 — real online payments run through Cashfree and are confirmed by
       the server-side GET /pg/orders call (return URL / webhook / poller).
       This route only completes the simulated gateway used on local/preview
       builds when no Cashfree keys are configured yet. */
    $b = body_json();
    [$i, $o] = $find_order_owner((string)($b['orderId'] ?? ''));
    if (($o['status'] ?? '') === 'Cancelled') jout(400, ['error' => 'This order was cancelled — no payment can be applied to it.']);  // v86
    $gOrderId = (string)($b['gatewayOrderId'] ?? ($o['gatewayOrderId'] ?? ''));
    $payId = (string)($b['paymentId'] ?? '');
    if (strpos($gOrderId, 'demo_') !== 0) {
      jout(400, ['error' => 'Online checkout runs through Cashfree — open the secure payment page again, or use WhatsApp/COD or the UPI screenshot option.']);
    }
    // v82 — the simulated gateway only auto-completes on a local/preview
    // build, and only with the reference this server issued for this order.
    // A public host always goes through Cashfree or the owner-approved UPI
    // screenshot flow — never a self-issued "demo" receipt.
    if (!shv_demo_payments_ok($db) || $gOrderId !== (string)($o['gatewayOrderId'] ?? ''))   // v135 (#21)
      jout(400, ['error' => 'Online card/UPI checkout is not switched on. Please use WhatsApp/COD or attach a payment screenshot — the shop confirms it manually.']);
    $gw = 'demo';
    // v83 — idempotency: a captured gateway payment id must credit the order
    // exactly once (a replayed verify call used to add another ₹1+ line).
    foreach (($o['payments'] ?? []) as $__p) {
      if ($payId !== '' && (($__p['ref'] ?? '') === $payId || ($__p['gatewayPaymentId'] ?? '') === $payId))
        jout(200, ['ok' => true, 'already' => true, 'orderId' => $o['id']]);
    }
    $alreadyNow = array_sum(array_map(fn($p) => ($p['status'] ?? '') === 'approved' ? (int)$p['amount'] : 0, $o['payments'] ?? []));
    $paidAmt = max(1, (int)($o['total'] ?? 0) - $alreadyNow);
    order_add_payment($db['orders'][$i], ['amount' => $paidAmt, 'mode' => $gw, 'ref' => $payId ?: $gOrderId, 'at' => now_iso(), 'status' => 'approved']);
    $db['orders'][$i]['paymentStatus'] = 'Paid';
    $db['orders'][$i]['paidAt'] = now_iso();
    $db['orders'][$i]['paymentRef'] = $payId ?: $gOrderId;
    $db['orders'][$i]['gateway'] = $gw;
    order_issue_invoice($db, $db['orders'][$i]);   // v136 (#25)
    order_grant_points($db, $db['orders'][$i]);    // v137 (#16)
    audit_log($db, 'payment.gateway-paid', ['order' => $o['id'], 'amount' => $paidAmt, 'gateway' => $gw]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'order' => shv_public_order($db['orders'][$i])]);
  }

  /* ════════ v59 · UPI QR payment proof (works with no gateway keys) ════════
     Customer scans the counter UPI QR, attaches the payment screenshot.
     Status becomes "Proof submitted" until the owner approves it in admin. */
  if ($route === 'pay/proof' && $method === 'POST') {
    // multipart/form-data: fields arrive in $_POST, screenshot in $_FILES
    $proofOrderId = (string)($_POST['orderId'] ?? (body_json()['orderId'] ?? ''));
    [$i, $o] = $find_order_owner($proofOrderId);
    if (($o['status'] ?? '') === 'Cancelled') jout(400, ['error' => 'This order was cancelled — no payment proof can be attached.']);  // v86
    /* v135 (#18) — this route used to set paymentStatus unconditionally, so a
       screenshot uploaded against an order Cashfree had already marked Paid
       flipped it back to "Proof submitted" and the order page started showing
       a settled order as awaiting verification. */
    if ((int)($o['total'] ?? 0) > 0 && (int)($o['amountPaid'] ?? 0) >= (int)$o['total'])
      jout(400, ['error' => 'This order is already paid — no proof is needed. Contact the shop if something looks wrong.']);
    rate_block($db, 'payproof-ip', client_ip(), 40, 3600);
    rate_block($db, 'payproof-u', $o['userId'] ?? '?', 30, 3600);
    if (count($db['orders'][$i]['payments'] ?? []) >= 12) jout(400, ['error' => 'Too many payment submissions for this order — contact the shop.']);
    if (empty($_FILES['proof'])) jout(400, ['error' => 'Attach the payment screenshot']);
    $f = $_FILES['proof'];
    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) jout(400, ['error' => 'Upload failed (code ' . ($f['error'] ?? '?') . ')']);
    if (($f['size'] ?? 0) > 6291456) jout(400, ['error' => 'Screenshot must be under 6 MB']);
    // v81 — verify the bytes really are an image (never trust the filename)
    $head = (string)@file_get_contents($f['tmp_name'], false, null, 0, 12);
    $isImg = substr($head, 0, 3) === "\xFF\xD8\xFF"
          || substr($head, 0, 8) === "\x89PNG\r\n\x1a\n"
          || (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP');
    if (!$isImg) jout(400, ['error' => 'Only real JPG / PNG / WEBP images are accepted']);
    $ext = strtolower(pathinfo((string)($f['name'] ?? 'p.jpg'), PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) $ext = 'jpg';
    if (!is_dir(__DIR__ . '/uploads/payproofs')) @mkdir(__DIR__ . '/uploads/payproofs', 0755, true);
    $name = 'pp_' . $o['id'] . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], __DIR__ . '/uploads/payproofs/' . $name))
      jout(500, ['error' => 'Could not save the screenshot — check uploads/ permissions (755)']);
    // Never trust the claimed amount — keep it inside 1…order total; the
    // owner still manually approves before it counts as paid.
    $partAmt = max(1, min((int)$o['total'], (int)round((float)($_POST['amount'] ?? $o['total']))));
    $proof = ['file' => '/uploads/payproofs/' . $name,
      'at' => now_iso(), 'amount' => $partAmt,
      'ref' => substr(trim((string)($_POST['ref'] ?? '')), 0, 60),
      'mode' => 'upi-qr', 'status' => 'submitted'];
    // v60: every proof becomes a ledger line (advances / part payments supported)
    $db['orders'][$i]['payments'] = $db['orders'][$i]['payments'] ?? [];
    $db['orders'][$i]['payments'][] = $proof;
    $alreadyApproved = array_sum(array_map(fn($p) => ($p['status'] ?? '') === 'approved' ? (int)$p['amount'] : 0, $db['orders'][$i]['payments']));
    $db['orders'][$i]['amountPaid'] = $alreadyApproved;
    $db['orders'][$i]['balance'] = max(0, (int)$o['total'] - $alreadyApproved);
    $db['orders'][$i]['paymentStatus'] = 'Proof submitted';
    $db['orders'][$i]['payProof'] = $proof;   // latest proof, for simple UI
    $db['orders'][$i]['gateway'] = 'upi-qr';
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'order' => shv_public_order($db['orders'][$i])]);
  }
  if ($route === 'admin/pay-proofs' && $method === 'GET') {
    need_admin($db);
    $pend = array_values(array_filter($db['orders'], fn($x) => ($x['paymentStatus'] ?? '') === 'Proof submitted' || !empty($x['payProof'])));
    jout(200, ['orders' => array_reverse($pend)]);
  }

  /* ════════ v128 · Cashfree hosted-checkout return + webhook + client poll ════════
     Browser flow: pay/order → Cashfree hosted page → browser GETs back to
     return_url here. Server flow: Cashfree POSTs an HMAC-signed webhook.
     Both paths ONLY trigger a reconcile — credits are issued after the
     server-to-server GET /pg/orders/{order_id} reports order_status PAID;
     the redirect / webhook payload alone is never trusted. */
  $cashfree_reconcile = function (int $i, string $cfOrderId) use (&$db): array {
    $cfg = cashfree_cfg($db);
    /* v135 (#10) — the gateway call happens FIRST, before this request holds
       the write lock or mutates anything. The three Cashfree lanes (browser
       return, signed webhook, page poller) are all on the no-write-lock list
       precisely because they wait on Cashfree, and db_save() rewrites the
       WHOLE db.json from this request's snapshot. Waiting 25 s on a stale
       snapshot and then writing it back silently discarded every other write
       that landed meanwhile — and the browser return and the webhook arrive
       milliseconds apart, so every payment raced itself. */
    $st = cashfree_fetch_order($cfg, $cfOrderId);
    if (!is_array($st['json'] ?? null)) {
      audit_log($db, 'payment.cashfree-status-fail', ['order' => $db['orders'][$i]['id'] ?? '?', 'cfOrderId' => $cfOrderId,
        'http' => $st['code'], 'raw' => substr((string)$st['raw'], 0, 300), 'err' => $st['err'] ?? '']);
      return ['ok' => false, 'code' => 'STATUS_UNAVAILABLE'];
    }
    /* Now take the exclusive lock (only if this request does not already hold
       one — flock on a second handle from the same process would self-block)
       and re-read the database, so we apply against the current state and not
       against a snapshot that predates the gateway call. */
    if (empty($GLOBALS['__shv_lock'])) shv_acquire_lock($GLOBALS['DB_FILE'], 'cashfree-reconcile', 'POST');
    $db = db_load($GLOBALS['DB_FILE']);
    $fresh = cashfree_find_order_index($db, $cfOrderId);
    if ($fresh === null) return ['ok' => false, 'code' => 'ATTEMPT_NOT_FOUND'];
    return cashfree_apply($db, $fresh, $st['json'], $cfOrderId);
  };
  if ($route === 'pay/cashfree/return') {
    /* Cashfree redirects the customer to order_meta.return_url (?co=shop order
       &order_id=<cashfree order>). v135 changes three things here:
       #19 — this route used to call Cashfree (up to a 25 s timeout) BEFORE
             sending the 302, so a slow gateway response left the customer on a
             blank white page at the worst moment of the purchase. It now
             redirects straight away and the order page's poller resolves the
             state in about a second.
       #1  — the poller sweeps every non-terminal attempt instead of only the
             newest one, so a customer who retried (or paid in a second tab)
             and completed an OLDER Cashfree order is still confirmed. The old
             code reconciled only $attempts[count-1] and ignored the order_id
             Cashfree handed back.
       #22 — the route is unauthenticated and used to trigger an outbound
             gateway call per hit; it is now rate-limited per IP. */
    rate_block($db, 'cfreturn-ip', client_ip(), 120, 3600, 900,
      'Too many payment redirects from this connection — please wait a few minutes.');
    $co = (string)($_GET['co'] ?? '');
    $orderId = preg_match('/^[A-Za-z0-9_-]{1,48}$/', $co) ? substr($co, 0, 48) : '';
    $rp = '';
    $isCampOrder = false;
    if ($orderId !== '') {          // v142 · guest express orders ride their pin home
      foreach ($db['orders'] as $x) if (($x['id'] ?? '') === $orderId) {
        if (($x['guest'] ?? false) === true && !empty($_GET['pin'])
            && hash_equals(shv_guest_pin($x), trim((string)$_GET['pin']))) $rp = '&pin=' . rawurlencode((string)$_GET['pin']);
        if (finale_qualifies($x['items'] ?? [])) $isCampOrder = true;
        break;
      }
    }
    if ($isCampOrder && $orderId !== '') {
      $target = '/#/scheme?step=quiz&orderId=' . rawurlencode($orderId) . '&cf=pending' . $rp;
    } else {
      $target = $orderId !== '' ? '/#/order/' . rawurlencode($orderId) . '?cf=pending' . $rp
                               : '/#/account?tab=orders';
    }
    header('Cache-Control: no-store');
    header('Location: ' . $target, true, 302);
    exit;
  }
  if ($route === 'pay/cashfree/webhook' && $method === 'POST') {
    // Cashfree signs the raw body: base64(HMAC-SHA256(timestamp . body, secret))
    $raw = (string)file_get_contents('php://input');
    $cfg = cashfree_cfg($db);
    if (!cashfree_webhook_verified($cfg, $raw, $_SERVER)) {
      audit_log($db, 'payment.cashfree-webhook-bad-sig', ['have' => substr((string)($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? ''), 0, 24)]);
      jout(401, ['success' => false, 'error' => 'bad signature']);
    }
    $ev = json_decode($raw, true);
    if (!is_array($ev)) jout(400, ['success' => false, 'error' => 'bad payload']);
    /* Payment webhooks carry the order in data.order (PAYMENT_SUCCESS_WEBHOOK /
       PAYMENT_FAILED_WEBHOOK / PAYMENT_USER_DROPPED_WEBHOOK); refund events
       carry it in data.order too, with the refund in data.refund. We never
       trust the event — the order is always re-fetched from Cashfree. */
    $type = strtoupper((string)($ev['type'] ?? $ev['event'] ?? ''));
    $cfOrderId = (string)($ev['data']['order']['order_id'] ?? ($ev['data']['payment']['order_id'] ?? ''));
    if ($cfOrderId === '') {
      audit_log($db, 'payment.cashfree-webhook-noorder', ['event' => $type]);
      jout(200, ['success' => true, 'ignored' => 'no order id']);
    }
    $wi = cashfree_find_order_index($db, $cfOrderId);
    if ($wi === null) {
      audit_log($db, 'payment.cashfree-webhook-unknown', ['cfOrderId' => $cfOrderId, 'event' => $type]);
      jout(200, ['success' => true, 'ignored' => 'unknown order']);
    }
    $r = $cashfree_reconcile($wi, $cfOrderId);   // also refreshes $db by reference
    /* v135 (#12) — a refund webhook used to be read only for its order id, so
       cashfree_apply_refund() ran from the customer poller alone: a refund
       Cashfree completed while the customer never reopened the order page
       stayed PENDING in the ledger forever. */
    if (strpos($type, 'REFUND') !== false && is_array($ev['data']['refund'] ?? null)) {
      $ri = cashfree_find_order_index($db, $cfOrderId);
      if ($ri !== null) cashfree_apply_refund($db, $ri, (array)$ev['data']['refund']);
    }
    /* v135 (#11) — answering 200 tells Cashfree "delivered, stop retrying".
       When the status call itself failed the event was lost for good, which is
       exactly the pay-and-close-the-tab case this webhook exists for. Ask for a
       retry instead; terminal states and unknown orders still answer 200. */
    if (($r['code'] ?? '') === 'STATUS_UNAVAILABLE')
      jout(503, ['success' => false, 'error' => 'order status unavailable — please retry']);
    jout(200, ['success' => true]);
  }
  if ($route === 'pay/cashfree/status' && $method === 'POST') {
    // order page poller: ask the server to reconcile Cashfree right now
    $b = body_json();
    /* v142 — guest express order: the poller that confirms the Cashfree payment
       also accepts the order's access pin. Every other order mutation stays
       member-only. */
    $pin = (string)($b['pin'] ?? '');
    $guest = $pin !== '' && empty(req_user($db));
    if ($guest) {
      $gr = shv_resolve_order($db, (string)($b['orderId'] ?? ''), $pin);
      if (empty($gr['o']) || empty($gr['guest'])) jout(403, ['error' => 'Order not found or access code incorrect']);
      [$i, $o] = [$gr['i'], $gr['o']];
    } else {
      [$i, $o] = $find_order_owner((string)($b['orderId'] ?? ''));
    }
    if (!empty($db['orders'][$i]['cfAttempts'])) {
      $cfg = cashfree_cfg($db);
      $oid = (string)($db['orders'][$i]['id'] ?? '');
      /* v135 (#1) — sweep every recent attempt that is not already terminal,
         newest first. Since v133 each retry mints a FRESH Cashfree order, and a
         customer who taps "Try Cashfree again" (or pays in a second tab) can
         complete an OLDER one; reconciling only the newest left them staring at
         "Confirming your payment…" forever while the webhook quietly fixed the
         order behind their back. Bounded at four gateway calls per poll. */
      $attempts = $db['orders'][$i]['cfAttempts'];
      $queue = [];
      $lastId = (string)($attempts[count($attempts) - 1]['cfOrderId'] ?? '');
      if ($lastId !== '') $queue[] = $lastId;   // the newest always gets one look
      foreach (array_reverse($attempts) as $a) {
        if (in_array(strtoupper((string)($a['lastState'] ?? '')), ['PAID', 'FAILED'], true)) continue;
        $qid = (string)($a['cfOrderId'] ?? '');
        if ($qid === '' || in_array($qid, $queue, true)) continue;
        $queue[] = $qid;
        if (count($queue) >= 4) break;
      }
      foreach ($queue as $qid) {
        $cashfree_reconcile($i, $qid);
        /* the reconcile re-reads the database under the lock, so this order's
           index may have moved — re-find it before touching anything else. */
        $i = null;
        foreach ($db['orders'] as $ii => $oo) if (($oo['id'] ?? '') === $oid) { $i = $ii; break; }
        if ($i === null) break;
        if ((int)($db['orders'][$i]['total'] ?? 0) > 0
            && (int)($db['orders'][$i]['amountPaid'] ?? 0) >= (int)$db['orders'][$i]['total'])
          break;   // settled — stop spending gateway calls
      }
      if ($i === null) jout(404, ['error' => 'Order not found']);
      // Cashfree settles refunds asynchronously — advance any pending refund rows
      foreach (($db['orders'][$i]['refunds'] ?? []) as $rf) {
        if (in_array((string)($rf['state'] ?? ''), ['PENDING', 'ACTIVE', ''], true) && !empty($rf['cfRefundId']) && !empty($rf['cfOrderId'])) {
          $rr = cashfree_call($cfg, 'GET', '/pg/orders/' . rawurlencode((string)$rf['cfOrderId']) . '/refunds/' . rawurlencode((string)$rf['cfRefundId']));
          if (is_array($rr['json'] ?? null)) {
            $rp = $rr['json'];
            if (empty($rp['refund_id'])) $rp['refund_id'] = $rf['cfRefundId'];
            cashfree_apply_refund($db, $i, $rp);
          }
        }
      }
    }
    jout(200, ['ok' => true, 'order' => shv_public_order($db['orders'][$i])]);
  }
  if ($route === 'admin/pay-proof' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $decision = (string)($b['decision'] ?? '');
    foreach ($db['orders'] as $idx => $ord) if (($ord['id'] ?? '') === (string)($b['orderId'] ?? '')) {
      if ($decision === 'approve') {
        // approve the latest submitted proof (or an admin-entered manual amount)
        $manualAmt = isset($b['amount']) ? (int)round((float)$b['amount']) : 0;
        if ($manualAmt > 0) {
          order_add_payment($db['orders'][$idx], ['amount' => $manualAmt, 'mode' => substr((string)($b['mode'] ?? 'cash'), 0, 12), 'ref' => substr((string)($b['ref'] ?? ''), 0, 60), 'at' => now_iso(), 'status' => 'approved']);
        } else {
          $pays =& $db['orders'][$idx]['payments'];
          for ($k = count($pays) - 1; $k >= 0; $k--) { if (($pays[$k]['status'] ?? '') === 'submitted') { $pays[$k]['status'] = 'approved'; $pays[$k]['approvedAt'] = now_iso(); break; } }
          unset($pays);
          $paid = array_sum(array_map(fn($p) => ($p['status'] ?? '') === 'approved' ? (int)$p['amount'] : 0, $db['orders'][$idx]['payments'] ?? []));
          $db['orders'][$idx]['amountPaid'] = $paid;
          $db['orders'][$idx]['balance'] = max(0, (int)$ord['total'] - $paid);
          $db['orders'][$idx]['paymentStatus'] = $paid >= (int)$ord['total'] ? 'Paid' : ($paid > 0 ? 'Partially paid' : 'Awaiting payment');
          if ($db['orders'][$idx]['paymentStatus'] === 'Paid') $db['orders'][$idx]['paidAt'] = now_iso();
        }
        $db['orders'][$idx]['gateway'] = 'upi-qr';
        order_issue_invoice($db, $db['orders'][$idx]);   // v136 (#25)
        order_grant_points($db, $db['orders'][$idx]);    // v137 (#16)
        audit_log($db, 'payment.approved', ['order' => $ord['id'], 'manual' => $manualAmt]);
      } else {
        $pays =& $db['orders'][$idx]['payments'];
        for ($k = count($pays) - 1; $k >= 0; $k--) { if (($pays[$k]['status'] ?? '') === 'submitted') { $pays[$k]['status'] = 'rejected'; $pays[$k]['rejectNote'] = substr((string)($b['note'] ?? ''), 0, 200); break; } }
        unset($pays);
        $paid = array_sum(array_map(fn($p) => ($p['status'] ?? '') === 'approved' ? (int)$p['amount'] : 0, $db['orders'][$idx]['payments'] ?? []));
        $db['orders'][$idx]['paymentStatus'] = $paid > 0 ? 'Partially paid' : 'Awaiting payment';
        $db['orders'][$idx]['balance'] = max(0, (int)$ord['total'] - $paid);
        if (!empty($db['orders'][$idx]['payProof'])) {
          $db['orders'][$idx]['payProof']['rejectedAt'] = now_iso();
          $db['orders'][$idx]['payProof']['rejectNote'] = substr((string)($b['note'] ?? ''), 0, 200);
        }
        audit_log($db, 'payment.proof-rejected', ['order' => $ord['id']]);
      }
      db_save($DB_FILE, $db);
      jout(200, ['ok' => true, 'order' => shv_public_order($db['orders'][$idx])]);
    }
    jout(404, ['error' => 'Order not found']);
  }

  /* v128 — admin "Test keys" for Cashfree. Probes GET /pg/orders/{probe}:
     valid App ID + Secret Key answer 404 (order not found); wrong or
     missing credentials answer 401/403 (authentication failed).
     Cashfree keys are prefixed: sandbox keys start TEST_, production PROD_
     — a prefix that contradicts the selected environment is flagged. */
  if ($route === 'admin/pay-test' && $method === 'POST') {
    need_admin($db);
    $cfg = cashfree_cfg($db);
    if ($cfg['appId'] === '' || $cfg['secret'] === '') jout(400, ['ok' => false, 'error' => 'Enter the Cashfree App ID and Secret Key first.']);
    $keyEnv = strpos($cfg['appId'], 'TEST_') === 0 ? 'sandbox'
            : (strpos($cfg['appId'], 'PROD_') === 0 ? 'production' : '');
    if ($keyEnv !== '' && $keyEnv !== $cfg['env'])
      jout(200, ['ok' => false, 'env' => $cfg['env'],
        'detail' => 'This looks like a ' . $keyEnv . ' key (Cashfree keys start ' . ($keyEnv === 'sandbox' ? 'TEST_' : 'PROD_') . ') but the environment is set to ' . $cfg['env'] . '. Switch the environment or paste the matching keys.']);
    $probe = 'shvprobe' . substr((string)time(), -6) . bin2hex(random_bytes(2));
    $r = cashfree_fetch_order($cfg, $probe);
    if (in_array($r['code'], [401, 403], true))
      jout(200, ['ok' => false, 'env' => $cfg['env'],
        'detail' => 'Cashfree rejected the App ID / Secret Key (HTTP ' . $r['code'] . '). Copy them fresh from Cashfree Merchant Dashboard → API Keys' . ($cfg['env'] === 'production' ? ' (production keys, not sandbox).' : ' (sandbox keys, not production).')]);
    if (in_array($r['code'], [200, 400, 404], true))
      jout(200, ['ok' => true, 'env' => $cfg['env'],
        'detail' => 'Credentials accepted by Cashfree (' . $cfg['env'] . '). Whitelist your domain in the Cashfree dashboard and keep the webhook URL below configured.']);
    jout(200, ['ok' => false, 'env' => $cfg['env'],
      'detail' => 'Cashfree could not be reached right now (HTTP ' . $r['code'] . ($r['err'] !== '' ? ' — ' . $r['err'] : '') . '). Check the server\'s outbound connectivity and retry.']);
  }

  /* v128 — Cashfree refund (admin-initiated). POST /pg/orders/{id}/refunds;
     Cashfree settles asynchronously — the customer status poller and the
     webhook advance the refund row, and the order flips to Refunded only
     once Cashfree reports refund_status SUCCESS. */
  if ($route === 'admin/refund' && $method === 'POST') {
    $u = need_admin($db);
    $b = body_json();
    $idx = null;
    foreach ($db['orders'] as $ii => $oo) if (($oo['id'] ?? '') === (string)($b['orderId'] ?? '')) { $idx = $ii; break; }
    if ($idx === null) jout(404, ['error' => 'Order not found']);
    $ord = &$db['orders'][$idx];
    if (($ord['gateway'] ?? '') !== 'cashfree' || !cashfree_ready($db))
      jout(400, ['error' => 'This order was not paid through Cashfree.']);
    $paid = (int)($ord['amountPaid'] ?? 0);
    if ($paid <= 0) jout(400, ['error' => 'No captured Cashfree payment to refund on this order.']);
    foreach ($ord['refunds'] ?? [] as $r) {
      if (in_array((string)($r['state'] ?? $r['status'] ?? ''), ['PENDING', 'ACTIVE', 'pending'], true))
        jout(400, ['error' => 'A refund for this order is still processing — wait for it to complete before starting another.']);
    }
    // money already committed to refunds (completed OR still settling)
    $committed = array_sum(array_map(fn($r) => in_array((string)($r['state'] ?? ''), ['FAILED'], true) ? 0 : (int)($r['amount'] ?? 0), $ord['refunds'] ?? []));
    $refundable = max(0, $paid - $committed);
    $want = isset($b['amount']) ? max(1, (int)round((float)$b['amount'])) : $refundable;
    if ($want > $refundable || $refundable <= 0) jout(400, ['error' => 'Refund amount exceeds the captured amount (' . $refundable . ').']);
    // Cashfree refunds key off the Cashfree order id WE created: the paid attempt
    $cfOrderId = '';
    foreach (array_reverse($ord['cfAttempts'] ?? []) as $a) { if (($a['lastState'] ?? '') === 'PAID') { $cfOrderId = (string)$a['cfOrderId']; break; } }
    if ($cfOrderId === '') {
      $all = $ord['cfAttempts'] ?? [];
      if ($all) $cfOrderId = (string)end($all)['cfOrderId'];
    }
    if ($cfOrderId === '') jout(400, ['error' => 'Cashfree order id missing — verify the payment first.']);
    $cfg = cashfree_cfg($db);
    $n = count($ord['refunds'] ?? []) + 1;
    $rfId = cashfree_sanitize_id($ord['id'], 34) . '-RF' . $n;   // refund_id: 3–40 chars
    $note = trim((string)($b['reason'] ?? 'Customer refund'));
    $note = substr($note !== '' ? $note : 'Customer refund', 0, 100);
    $res = cashfree_call($cfg, 'POST', '/pg/orders/' . rawurlencode($cfOrderId) . '/refunds', [
      'refund_id' => $rfId,
      'refund_amount' => (float)$want,
      'refund_note' => $note,
    ]);
    $j = $res['json'];
    if (!in_array($res['code'], [200, 201], true) || !is_array($j) || empty($j['refund_id'])) {
      audit_log($db, 'payment.cashfree-refund-fail', ['order' => $ord['id'], 'http' => $res['code'], 'resp' => $j, 'err' => $res['err']]);
      jout(502, ['error' => 'Cashfree did not accept the refund: ' . (is_array($j) ? (string)($j['message'] ?? 'HTTP ' . $res['code']) : ($res['err'] ?: 'no response'))]);
    }
    $state = strtoupper((string)($j['refund_status'] ?? 'PENDING'));
    $ord['refunds'][] = [
      'cfRefundId' => $rfId, 'cfRefundGatewayId' => (string)($j['cf_refund_id'] ?? ''),
      'cfOrderId' => $cfOrderId, 'amount' => $want,
      'reason' => substr((string)($b['reason'] ?? 'Customer refund'), 0, 160),
      'at' => now_iso(), 'state' => $state,
      'status' => $state === 'SUCCESS' ? 'accepted' : ($state === 'FAILED' ? 'failed' : 'pending'),
      'by' => ($u['name'] ?? 'admin'),
    ];
    if ($state === 'SUCCESS') {
      $refundedDone = array_sum(array_map(fn($r) => ($r['status'] ?? '') === 'accepted' ? (int)($r['amount'] ?? 0) : 0, $ord['refunds'] ?? []));
      $ord['paymentStatus'] = $refundedDone >= $paid && $paid > 0 ? 'Refunded' : 'Partially refunded';
      if ($ord['paymentStatus'] === 'Refunded') order_revoke_points($db, $ord);   // v137 (#16)
    }
    audit_log($db, 'payment.cashfree-refund', ['order' => $ord['id'], 'amount' => $want, 'refundId' => $rfId, 'state' => $state]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'order' => shv_public_order($ord)]);
  }


  /* ── catalogs (uploads) ── */
  if ($route === 'catalogs' && $method === 'GET') {
    $u0 = req_user($db);
    if (!partner_is_approved($db, $u0)) jout(200, ['catalogs' => [], 'gated' => true]);   // v83 — pending applicants stay gated
    $list = $db['catalogs'];
    usort($list, fn($a, $b) => ($b['featured'] ? 1 : 0) - ($a['featured'] ? 1 : 0) ?: strcmp($b['addedAt'], $a['addedAt']));
    jout(200, ['catalogs' => $list]);
  }
  if ($route === 'catalogs' && $method === 'POST') {
    need_admin($db);
    if (empty($_FILES['file'])) jout(400, ['error' => 'No file']);
    if (substr((string)@file_get_contents($_FILES['file']['tmp_name'], false, null, 0, 5), 0, 4) !== '%PDF') jout(400, ['error' => 'Catalogue must be a real PDF file']);
    $f = $_FILES['file'];
    if ($f['error'] !== UPLOAD_ERR_OK) jout(400, ['error' => 'Upload failed (code ' . $f['error'] . ')']);
    if (($f['size'] ?? 0) > 26214400) jout(400, ['error' => 'File too large (max 25 MB)']);
    $safe = substr(preg_replace('/[^\w.\-]+/', '_', (string)($f['name'] ?? 'catalog.pdf')), -80) ?: 'catalog.pdf';
    if (strtolower(pathinfo($safe, PATHINFO_EXTENSION)) !== 'pdf') $safe .= '.pdf';
    $name = 'cat_' . bin2hex(random_bytes(4)) . '_' . $safe;
    if (!is_dir($CAT_DIR)) mkdir($CAT_DIR, 0755, true);
    if (!move_uploaded_file($f['tmp_name'], $CAT_DIR . '/' . $name)) jout(500, ['error' => 'Could not save file — check uploads/catalogs permissions (755)']);
    $cat = ['id' => uid('cat'),
            'title' => mb_substr(trim((string)($_POST['title'] ?? $safe)), 0, 120) ?: 'Catalogue',
            'desc' => mb_substr(trim((string)($_POST['desc'] ?? '')), 0, 600),
            'category' => mb_substr(trim((string)($_POST['category'] ?? 'General')), 0, 40),
            'featured' => in_array(($_POST['featured'] ?? ''), ['true', 'on', '1'], true),
            'file' => '/uploads/catalogs/' . $name, 'size' => (int)$f['size'], 'addedAt' => now_iso(), 'downloads' => 0];
    $db['catalogs'][] = $cat; db_save($DB_FILE, $db);
    jout(200, $cat);
  }
  if (preg_match('#^catalogs/([\w-]+)$#', $route, $m)) {
    if ($method === 'PUT') {
      need_admin($db);
      $b = body_json();
      foreach ($db['catalogs'] as &$c) if ($c['id'] === $m[1]) {
        // v83 — bound text fields + a real boolean at the catalog edit door
        if (array_key_exists('title', $b)) $c['title'] = mb_substr(trim((string)$b['title']), 0, 120) ?: ($c['title'] ?? 'Catalogue');
        if (array_key_exists('desc', $b)) $c['desc'] = mb_substr(trim((string)$b['desc']), 0, 600);
        if (array_key_exists('category', $b)) $c['category'] = mb_substr(trim((string)$b['category']), 0, 40);
        if (array_key_exists('featured', $b)) $c['featured'] = in_array($b['featured'], [true, 'true', 'on', '1', 1], true);
        $cat = $c;
      }
      db_save($DB_FILE, $db); jout(200, $cat ?? ['error' => 'Not found']);
    }
    if ($method === 'DELETE') {
      need_admin($db);
      foreach ($db['catalogs'] as $i => $c) if ($c['id'] === $m[1]) {
        @unlink($ROOT . $c['file']);
        array_splice($db['catalogs'], $i, 1);
      }
      db_save($DB_FILE, $db); jout(200, ['ok' => true]);
    }
  }

  /* ── KYC ── */
  if ($route === 'kyc/check-gstin' && $method === 'POST') {
    rate_block($db, 'kycgst-ip', client_ip(), 24, 3600);
    jout(200, gstin_check((string)(body_json()['gstin'] ?? '')));
  }
  if ($route === 'kyc/gst-lookup' && $method === 'POST') {
    // 1 APITxT credit per real lookup (cached answers are free) — cap spend
    // per connection well below wallet-busting volume.
    rate_block($db, 'kycgst-ip', client_ip(), 24, 3600);
    $g = strtoupper(trim((string)(body_json()['gstin'] ?? '')));
    $chk = gstin_check($g);
    if (!$chk['valid']) jout(400, ['error' => $chk['reason']]);
    /* v87 — APITxT live verification first (same auth key as OTP SMS). */
    if (apitxt_key()) {
      $live = gst_live_lookup($db, $g);   // fresh answers self-persist via a locked merge
      if (($live['active'] ?? null) === true) {
        $info = $live['info'];
        jout(200, ['configured' => true, 'live' => true, 'verified' => true, 'gstin' => $g,
          'legalName' => $info['legalName'] ?: null, 'tradeName' => $info['tradeName'] ?: null,
          'businessType' => $info['businessType'] ?: null, 'registrationDate' => $info['registrationDate'] ?: null,
          'gstStatus' => $info['status'], 'address' => $info['address'] ?: null,
          'state' => $info['state'] ?: $chk['state'], 'district' => $info['district'] ?: null,
          'pincode' => $info['pincode'] ?: null, 'pan' => $chk['pan'], 'cached' => !empty($live['cached'])]);
      }
      if (($live['active'] ?? null) === false) {
        jout(200, ['configured' => true, 'live' => true, 'verified' => false, 'gstin' => $g,
          'gstStatus' => $live['status'] ?? 'not Active',
          'note' => 'This GSTIN is not Active in the GST register (' . ($live['status'] ?? 'unknown') . '). The partnership form needs an Active GSTIN.']);
      }
      // APITxT unreachable/out of credit — fall through to any legacy admin
      // key, then to checksum-only with a manual-review note.
      $apitxtNote = $live['note'] ?? 'GST service unreachable';
    }
    $cfg = $db['settings']['gstApi'] ?? [];
    if (empty($cfg['key'])) {
      jout(200, ['configured' => apitxt_key() ? true : false, 'live' => false, 'verified' => false, 'offline' => true,
        'gstin' => $g, 'state' => $chk['state'], 'pan' => $chk['pan'],
        'note' => $apitxtNote ?? 'Add a GST API key in Admin → Settings to auto-verify legal names online; the shop verifies manually at approval.']);
    }
    // v82 — SSRF guard: a custom endpoint must be an http(s) URL; file://,
    // gopher:// and internal addresses are never fetched with the API key.
    $gstUrl = (string)($cfg['url'] ?? 'https://api.mastersindia.co/v2/gstin/');
    if (!preg_match('#^https?://#i', $gstUrl) || filter_var($gstUrl, FILTER_VALIDATE_URL) === false)
      $gstUrl = 'https://api.mastersindia.co/v2/gstin/';
    $host = strtolower(parse_url($gstUrl, PHP_URL_HOST) ?? '');
    if (preg_match('#(^|\.)(local|internal|localhost)$#', $host) || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false && filter_var($host, FILTER_VALIDATE_IP))
      jout(200, ['configured' => true, 'verified' => false, 'note' => 'GST service endpoint not allowed — admin will verify manually']);
    $url = $gstUrl . '?gstin=' . urlencode($g);
    $ctx = stream_context_create(['http' => ['timeout' => 8, 'header' => 'Authorization: Bearer ' . $cfg['key'] . "\r\n"]]);
    $raw = @file_get_contents($url, false, $ctx);
    $j = $raw ? json_decode($raw, true) : null;
    $name = $j['legalName'] ?? $j['taxpayerName'] ?? $j['tradeNam'] ?? ($j['data']['legalName'] ?? ($j['data']['tradeNam'] ?? null));
    if ($name) jout(200, ['configured' => true, 'verified' => true, 'legalName' => trim((string)$name), 'gstin' => $g]);
    jout(200, ['configured' => true, 'verified' => false, 'note' => $apitxtNote ?? 'GST service unreachable — admin will verify manually']);
  }
  if ($route === 'kyc/send-otp' && $method === 'POST') {
    $b = body_json();
    $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    if (!preg_match('#^[6-9]\d{9}$#', $phone)) jout(400, ['error' => 'Enter a valid 10-digit Indian mobile']);
    rate_block($db, 'otp-send-ip', client_ip(), 14, 3600, 1800, 'Too many OTP requests from this connection — try again later.');
    rate_block($db, 'otp-send-phone', $phone, 8, 3600, 1800, 'Too many OTP requests for this number — try again in 30 minutes.');
    foreach (($db['otps'] ?? []) as $o) if (($o['phone'] ?? '') === $phone && time() - $o['at'] < 30) jout(429, ['error' => 'Wait 30 seconds between OTP requests']);
    /* v56 — like the retail login, any valid mobile number receives a code */
    $dest = otp_email_for_phone($db, $phone);
    $hasAccount = $dest !== '';
    $typed = strtolower(trim((string)($b['email'] ?? '')));
    $toNew = false;
    if ($dest === '' && filter_var($typed, FILTER_VALIDATE_EMAIL)) { $dest = $typed; $toNew = true; }

    $code = (string)otp_new_code();
    $db['otps'] = array_values(array_filter($db['otps'] ?? [], fn($o) => $o['exp'] > time() - 3600));
    $db['otps'][] = ['phone' => $phone, 'hash' => hash('sha256', 'shv' . $phone . $code), 'exp' => time() + 300, 'tries' => 0, 'at' => time(), 'verified' => false, 'email' => $dest];
    $d = otp_deliver($db, $phone, $code, $dest, 'verify', $hasAccount ? otp_name_for_phone($db, $phone) : '');
    db_save($DB_FILE, $db);
    if (empty($d['ok'])) jout(502, ['error' => 'The code could not be sent just now — please retry in a minute, or WhatsApp +91 89050 05921.', 'channel' => $d['channel'] ?? 'none', 'configured' => (bool)shivaa_sms_config()]);
    jout(200, ['ok' => true, 'sent' => true, 'via' => $d['channel'], 'masked' => $d['masked'],
               'devCode' => $d['devCode'] ?? null,
               'message' => 'A 4-digit code is on its way to ' . otp_dest_hint($d) . '.']);
  }
  if ($route === 'kyc/verify-otp' && $method === 'POST') {
    $b = body_json();
    $phone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    if (!preg_match('#^[6-9]\d{9}$#', $phone)) jout(400, ['error' => 'Enter a valid 10-digit Indian mobile']);
    rate_block($db, 'otp-try-ip', client_ip(), 40, 3600, 900, 'Too many code attempts from this connection — request a new code later.');
    rate_block($db, 'otp-try-phone', $phone, 18, 3600, 900, 'Too many code attempts for this number — request a new code later.');
    $found = null;
    for ($i = count($db['otps'] ?? []) - 1; $i >= 0; $i--) if ($db['otps'][$i]['phone'] === $phone && ($db['otps'][$i]['purpose'] ?? 'login') !== 'reset') { $found = $i; break; }
    if ($found === null) jout(400, ['error' => 'Request an OTP first']);
    $o = &$db['otps'][$found];
    if ($o['exp'] < time()) jout(400, ['error' => 'OTP expired — request a new one']);
    if ($o['tries'] >= 5) jout(429, ['error' => 'Too many attempts — request a new OTP']);
    $o['tries']++;
    if (!hash_equals((string)$o['hash'], hash('sha256', 'shv' . $phone . (string)($b['code'] ?? '')))) { db_save($DB_FILE, $db); jout(400, ['error' => 'Incorrect OTP']); }
    $o['verified'] = true; db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }

  /* ── SMS gateway admin tools (v33) ── */
  if ($route === 'sms/status' && $method === 'GET') {
    need_admin($db);
    $c = shivaa_sms_config();
    $mc = shivaa_mail_config();
    jout(200, ['configured' => (bool)$c, 'provider' => $c['provider'] ?? null, 'autofill' => (bool)($c['autofill'] ?? true), 'stats' => $db['sms'] ?? null,
               // v87 — the APITxT key doubles as the GST verification key
               'gst' => ['ready' => apitxt_key() !== null, 'provider' => 'apitxt',
                         'cached' => count($db['gstCache'] ?? [])],
               'email' => ['channel' => (bool)$c ? 'sms' : 'email', 'from' => $mc['from'], 'file' => is_file(__DIR__ . '/data/mail-config.json'),
                           'stats' => $db['mail'] ?? null]]);
  }
  if ($route === 'sms/test' && $method === 'POST') {
    need_admin($db);
    $phone = substr(preg_replace('/\D/', '', (string)(body_json()['phone'] ?? '')), -10);
    if (!preg_match('#^[6-9]\d{9}$#', $phone)) jout(400, ['error' => 'Enter a valid 10-digit Indian mobile']);
    $code = otp_new_code();  # v57: 4-digit PIN
    $r = shivaa_sms_send($phone, $code);
    shivaa_sms_log($db, $r); db_save($DB_FILE, $db);
    if ($r['mode'] === 'demo') jout(200, ['ok' => false, 'configured' => false, 'note' => 'No SMS gateway is configured, so one-time codes are being emailed instead. Use the email test to check that channel.']);
    jout($r['ok'] ? 200 : 502, ['ok' => $r['ok'], 'provider' => $r['provider'], 'error' => $r['error'], 'response' => cut500((string)$r['response']), 'hint' => $r['ok'] ? 'Check the phone for the SMS — if it arrived, you are live.' : 'Fix the error, then test again. See OTP-SETUP-GUIDE.md.']);
  }

  /* ── v48: send yourself a real code by email (admin only) ── */
  if ($route === 'mail/test' && $method === 'POST') {
    need_admin($db);
    $to = strtolower(trim((string)(body_json()['email'] ?? '')));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) jout(400, ['error' => 'Enter a valid email address']);
    $code = otp_new_code();  # v57: 4-digit PIN
    $r = shivaa_mail_send($to, $code, 'verify');
    $db['mail'] = $db['mail'] ?? ['sent' => 0, 'ok' => 0, 'lastErr' => null, 'lastAt' => null];
    $db['mail']['sent'] = (int)$db['mail']['sent'] + 1;
    if (!empty($r['ok'])) $db['mail']['ok'] = (int)$db['mail']['ok'] + 1;
    else $db['mail']['lastErr'] = cut500((string)($r['error'] ?? 'unknown'));
    $db['mail']['lastAt'] = now_iso(); $db['mail']['lastTo'] = $r['to'] ?? '';
    db_save($DB_FILE, $db);
    jout($r['ok'] ? 200 : 502, ['ok' => (bool)$r['ok'], 'sentTo' => $r['to'], 'from' => $r['from'] ?? '',
        'error' => $r['ok'] ? null : ($r['error'] ?? 'unknown'),
        'hint' => $r['ok'] ? 'Check that inbox (and the spam folder). When the mail arrives, codes work for every customer.'
                           : 'The host refused to hand the message over — see the error above, or set data/mail-config.json.']);
  }

  /* ── design selection → metal exchange (zero MC) ── */
  if ($route === 'metalexchange/order' && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    rate_block($db, 'mxorder-ip', client_ip(), 120, 3600);
    rate_block($db, 'mxorder-u', $u['id'] ?? '?', 120, 3600);
    $b = body_json();
    if (!is_array($b['items'] ?? null) || count($b['items']) > 100) jout(400, ['error' => 'Too many items (max 100).']);
    $factor = (float)($db['settings']['metalFactor'] ?? 0.92);
    $purity = $db['settings']['finePurity'] ?? '99.50%';
    $totalWeight = 0; $items = [];
    foreach (($b['items'] ?? []) as $it) {
      if (!is_array($it)) continue;
      foreach ($db['products'] as $prod) if ($prod['id'] === ($it['id'] ?? null) && !empty($prod['active'])) {
        $qty = (int)($it['qty'] ?? 1); if ($qty < 1) $qty = 1; elseif ($qty > 999) $qty = 999;
        $totalWeight += $prod['weightG'] * $qty;
        $items[] = ['productId' => $prod['id'], 'name' => $prod['name'], 'img' => $prod['images'][0] ?? null, 'qty' => $qty, 'weightG' => $prod['weightG'], 'lineWeight' => round($prod['weightG'] * $qty, 3)];
      }
    }
    if (!count($items)) jout(400, ['error' => 'No designs selected']);
    $ord = ['id' => biz_id('MX'), 'partnerId' => $u['partnerId'] ?? '', 'partnerName' => $u['name'],
            'items' => $items, 'totalWeightG' => round($totalWeight, 3), 'factor' => $factor,
            'fineGrams' => round($totalWeight * $factor, 2), 'purity' => $purity,
            'makingCharges' => 0, 'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 300), 'status' => 'New', 'createdAt' => now_iso()];
    $db['metalOrders'][] = $ord;
    shv_billing_emit_lead($db, 'metal_exchange', array_merge($ord, ['phone' => $u['phone'] ?? '', 'email' => $u['email'] ?? '']));
    db_save($DB_FILE, $db); jout(200, $ord);
  }
  if ($route === 'metalexchange/orders' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    $list = $db['metalOrders'] ?? [];
    if ($u['role'] !== 'admin') $list = array_values(array_filter($list, fn($o) => ($o['partnerId'] ?? '') === ($u['partnerId'] ?? '')));
    jout(200, ['orders' => array_reverse($list)]);
  }
  if (preg_match('#^metalexchange/orders/([\w-]+)$#', $route, $mMX) && $method === 'PUT') {
    $u = req_user($db); if (!$u || $u['role'] !== 'admin') jout(403, ['error' => 'Admin access required']);
    $mxSt = substr(trim((string)(body_json()['status'] ?? '')), 0, 40);
    if ($mxSt !== '' && !preg_match('/^[A-Za-z0-9 &\-\/\.]{1,40}$/', $mxSt)) jout(400, ['error' => 'Invalid status']);
    foreach ($db['metalOrders'] as &$o) if ($o['id'] === $mMX[1]) { if ($mxSt !== '') $o['status'] = $mxSt; $out = $o; }
    if (empty($out)) jout(404, ['error' => 'Order not found']);
    db_save($DB_FILE, $db); jout(200, $out);
  }
  /* ── custom design orders (image upload) ── */
  if ($route === 'customorder' && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    rate_block($db, 'custom-ip', client_ip(), 60, 3600);
    rate_block($db, 'custom-u', $u['id'] ?? '?', 60, 3600);
    $fields = $_POST; $file = null;
    if (!empty($_FILES['design']) && $_FILES['design']['error'] === UPLOAD_ERR_OK && $_FILES['design']['size'] < 8388608) {
      $ext = strtolower(pathinfo($_FILES['design']['name'], PATHINFO_EXTENSION));
      $magic = function(string $path): bool {
        // v82 — exact magic only; "RIFF" alone also matches WAV/AVI.
        $h = @fopen($path, 'rb'); if (!$h) return false;
        $head = fread($h, 12); fclose($h);
        if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return true;          // JPEG
        if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) return true;     // PNG
        if (strncmp($head, 'GIF8', 4) === 0) return true;                  // GIF
        if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') return true; // WebP
        return false;
      };
      if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif']) && $magic($_FILES['design']['tmp_name'])) {
        if (!is_dir(__DIR__ . '/uploads/designs')) mkdir(__DIR__ . '/uploads/designs', 0755, true);
        $name = 'design_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (move_uploaded_file($_FILES['design']['tmp_name'], __DIR__ . '/uploads/designs/' . $name)) $file = '/uploads/designs/' . $name;
      }
    }
    if (empty($fields['name']) || empty($fields['weight'])) jout(400, ['error' => 'Product name & weight required']);
    $w = (float)$fields['weight'];
    if ($w <= 0 || $w > 100000 || !is_finite($w)) jout(400, ['error' => 'Weight must be between 0 and 1,00,000 g.']);
    $melt = (float)($fields['melting'] ?? 0); $adv = (float)($fields['advance'] ?? 0);   // v84 — bounded
    if (!is_finite($melt) || $melt < 0 || $melt > 100000000 || !is_finite($adv) || $adv < 0 || $adv > 100000000) jout(400, ['error' => 'Melting/advance amounts out of range']);
    $ord = ['id' => biz_id('CO'), 'partnerId' => $u['partnerId'] ?? '', 'partnerName' => $u['name'],
            'name' => cut500($fields['name']), 'weightG' => round($w, 3), 'melting' => (int)round(max(0, $melt)),
            'advance' => (int)round(max(0, $adv)), 'size' => cut500($fields['size'] ?? ''), 'note' => cut500($fields['note'] ?? ''),
            'designImg' => $file, 'status' => 'New', 'createdAt' => now_iso()];
    $db['customOrders'][] = $ord;
    shv_billing_emit_lead($db, 'custom_order', array_merge($ord, ['phone' => $u['phone'] ?? '', 'email' => $u['email'] ?? '']));
    db_save($DB_FILE, $db); jout(200, $ord);
  }
  if ($route === 'customorder' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));
    $list = $db['customOrders'] ?? [];
    if ($u['role'] !== 'admin') $list = array_values(array_filter($list, fn($o) => ($o['partnerId'] ?? '') === ($u['partnerId'] ?? '')));
    jout(200, ['orders' => array_reverse($list)]);
  }

  /* ── bullion (jeweller-only) ── */
  if ($route === 'bullion' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    // v73 — opening/polling the desk also keeps the dollar/FX side fresh
    if (rates_stale($db)) { rates_refresh($db); db_save($DB_FILE, $db); }
    // v90 — the desk must open ALREADY in sync with the market: shadow-anchor
    // bullion_rows to the freshest tick snapshot (≤10 s old) without waiting
    // for the ~10 min rates refresh. In-memory only unless news refresh saves.
    $market = ['live' => false, 'hours' => mcx_hours_open(), 'at' => null, 'ageMs' => null];
    $lvTick = live_tick_quote($db, 10.0);
    if ($lvTick) {
      $mcxFresh = angel_mcx_from_tick($db, 10);
      if ($mcxFresh) {
        $db['rates']['mcx'] = $mcxFresh;
        $db['rates']['last']['source'] = 'live-mcx';
        $db['rates']['last']['gold24'] = (int)round($mcxFresh['goldPerG']);
        $db['rates']['last']['silver'] = round((float)$mcxFresh['silverPerG'], 1);
        $market = ['live' => true, 'hours' => mcx_hours_open(), 'at' => $lvTick['at'],
          'ageMs' => $lvTick['ageMs'], 'open' => $lvTick['open'], 'source' => $lvTick['source']];
      }
    }
    $out = bullion_rows($db);
    $out['market'] = $market;
    /* v60 — attach this jeweller's rate alerts / unfix requests with live reached state */
    $byKey = [];
    foreach ($out['rows'] as $rr) $byKey[$rr['key']] = $rr;
    $myAlerts = array_values(array_filter($db['bullionAlerts'] ?? [], fn($a) => ($a['userId'] ?? '') === $u['id'] && empty($a['removed'])));
    foreach ($myAlerts as &$al) {
      $rr = $byKey[$al['key']] ?? null;
      $now = $rr ? (float)($al['side'] === 'buy' ? $rr['buy'] : $rr['sell']) : 0;
      $al['rateNow'] = $now;
      $al['reached'] = $now > 0 && ($al['dir'] === 'below' ? $now <= (float)$al['target'] : $now >= (float)$al['target']);
    }
    unset($al);
    $out['alerts'] = array_reverse($myAlerts);
    $newsFresh = is_array($db['bullion']['newsCache'] ?? null) && (time() - (int)($db['bullion']['newsCache']['fetchedAt'] ?? 0)) < 2700;
    $out['news'] = bullion_news($db);
    /* v233 — the jeweller's practical layer: ₹ per FINE gram on every row
       (the only way to compare 995 against 999 against cash), the cheapest
       fine gram per metal, and the metal this desk still has open. */
    $out['desk'] = bullion_desk_view($out['rows']);
    $out['exposure'] = bullion_exposure($db, $u, $out['rows']);
    $myQuotes = [];
    foreach (($db['bullionQuotes'] ?? []) as $q0) {
      if ((string)($q0['partnerId'] ?? '') !== (string)($u['partnerId'] ?? '')) continue;
      $myQuotes[] = $q0;
    }
    $out['quotes'] = array_slice(array_reverse($myQuotes), 0, 12);
    /* v234 — the desk app opens on this jeweller's own rows */
    $out['watch'] = bullion_watch_of($db, $u);
    /* v234 — a quote is dead 90 seconds after it is written, so keeping a
       month of them only slows the board. Anything older than a day goes. */
    if (count($db['bullionQuotes'] ?? []) > 60) {
      $cut = time() - 86400;
      $db['bullionQuotes'] = array_values(array_filter($db['bullionQuotes'],
        fn($q) => strtotime((string)($q['createdAt'] ?? '')) >= $cut));
    }
    if (!$newsFresh) db_save($DB_FILE, $db);   // news cache refreshed (~every 45 min)
    jout(200, $out);
  }
  /* v233 — a firm quote the jeweller can show his counter: server-priced from
     the same board the order uses, valid for 90 seconds, numbered (BQ…). */
  if ($route === 'bullion/quote' && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));
    rate_block($db, 'bullionquote-u', $u['id'] ?? '?', 240, 3600);
    $b = body_json();
    $rows = bullion_rows($db)['rows'];
    $key = substr(trim((string)($b['metKey'] ?? '')), 0, 40);
    $row = null;
    foreach ($rows as $r0) if ((string)($r0['key'] ?? '') === $key) { $row = $r0; break; }
    if (!$row) jout(400, ['error' => 'Pick a metal from the board.']);
    $side = ((string)($b['side'] ?? 'buy')) === 'sell' ? 'sell' : 'buy';
    $rate = (float)($row[$side] ?? 0);
    if ($rate <= 0) jout(400, ['error' => 'This metal is not quoting on that side right now — refresh the board.']);
    $unit = ((string)($b['unit'] ?? 'g')) === 'kg' ? 'kg' : 'g';
    $qty = is_numeric($b['qty'] ?? null) ? (float)$b['qty'] : 0.0;
    if ($qty <= 0 || $qty > 1000 || !is_finite($qty))
      jout(400, ['error' => 'Quantity must be between 0 and 1000 ' . $unit]);
    $grams = $qty * ($unit === 'kg' ? 1000 : 1);
    $fine = bullion_purity_factor((string)($row['purity'] ?? ''));
    $amount = (int)round($rate * $grams);
    $tcs = $side === 'buy' ? (int)round($amount * 0.001) : 0;
    $q = ['id' => bullion_quote_no($db), 'userId' => $u['id'],
      'partnerId' => $u['partnerId'] ?? '', 'partnerName' => $u['name'],
      'metKey' => $key, 'metal' => mb_substr((string)($row['label'] ?? ''), 0, 40),
      'purity' => (string)($row['purity'] ?? ''), 'mode' => (string)($row['mode'] ?? ''),
      'side' => $side, 'qty' => round($qty, 3), 'unit' => $unit, 'grams' => round($grams, 3),
      'fineGrams' => $fine > 0 ? round($grams * $fine, 3) : 0.0,
      'rate' => $rate, 'amount' => $amount, 'tcs' => $tcs, 'total' => $amount + $tcs,
      'createdAt' => now_iso(), 'expiresAt' => date('c', time() + 90)];
    $db['bullionQuotes'] = array_slice(array_merge(is_array($db['bullionQuotes'] ?? null)
      ? $db['bullionQuotes'] : [], [$q]), -200);
    audit_log($db, 'bullion.quote', ['quote' => $q['id'], 'met' => $key, 'qty' => $qty,
      'unit' => $unit, 'by' => $u['name']]);
    db_save($DB_FILE, $db);
    jout(200, $q);
  }
  /* v69 — per-second tick (shared server micro-cache, one exchange call/sec).
     v74 — same response also carries the ~1 s live international spot. */
  if ($route === 'bullion/tick' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    $t = angel_tick($db);
    $t['spot'] = spot_tick($db, $t);
    if (!isset($t['ageMs']) && !empty($t['ts'])) $t['ageMs'] = (int)round((microtime(true) - (float)$t['ts']) * 1000);  // v90 feed latency
    $t['marketHours'] = mcx_hours_open();
    /* v235 — THE MILLISECOND DESK. The desk now shows, to the millisecond,
       how old the numbers on screen are, and how fast they are arriving. For
       that it needs three things the tick never carried:
         · nowMs      — the server's own clock, so a phone with a wrong clock
                        cannot advertise a freshness it does not have;
         · cacheAgeMs — age of the snapshot actually served (not of the fetch);
         · poll       — how often THIS snapshot is worth asking for. The desk
                        was polling every 800 ms against a 1 s cache, so one
                        request in five returned identical bytes. The hint is
                        derived from what the server can actually produce:
                        a push relay writes ~10 frames/s (250 ms is honest),
                        the Angel micro-cache turns over at 1 s, and a stale
                        snapshot must not be hammered at all. */
    $t['nowMs'] = (int)round(microtime(true) * 1000);
    $t['cacheAgeMs'] = isset($t['ageMs']) ? (int)$t['ageMs'] : (isset($t['ts']) ? max(0, (int)round((microtime(true) - (float)$t['ts']) * 1000)) : null);
    $served = (string)($t['servedFrom'] ?? '');
    $isStale = !empty($t['stale']);
    $pollMin = $served === 'relay-cache' || $served === 'relay-http' ? 250 : ($isStale ? 5000 : 1000);
    $pollMax = $isStale ? max(10000, (int)($t['delayMs'] ?? 0)) : 8000;
    $t['poll'] = ['minMs' => $pollMin, 'maxMs' => $pollMax,
      'why' => $isStale ? 'stale snapshot — backing off'
        : ($served === 'relay-cache' || $served === 'relay-http'
          ? 'push relay writes about ten frames a second'
          : 'exchange micro-cache turns over once a second')];
    jout(200, $t);
  }
  if ($route === 'bullion/cash' && $method === 'PUT') {
    $u = req_user($db); if (!$u || $u['role'] !== 'admin') jout(403, ['error' => 'Admin access required']);
    $b = body_json();
    if (!isset($db['bullion']['cash'])) $db['bullion'] = bullion_defaults();
    foreach ($db['bullion']['cash'] as $k => $c) $db['bullion']['prev'][$k] = ['buy' => $c['buy'], 'sell' => $c['sell']];
    foreach (($b['cash'] ?? []) as $k => $v) if (isset($db['bullion']['cash'][$k])) {
      // v84 — board prices drive B2B orders directly; a typo'd/negative/zero
      // digit quote must never reach the board (0 means "not quoting" and is
      // the only allowed non-positive value). Gold cash rows are ₹ per 10 g.
      foreach (['buy', 'sell'] as $__side) {
        $__v = (int)($v[$__side] ?? 0);
        if ($__v !== 0 && ($__v < 10000 || $__v > 50000000))
          jout(400, ['error' => 'Cash gold quote ₹' . $__v . ' is outside the sane range (₹10,000–₹5,00,00,000 per 10 g; 0 = closed)']);
      }
      $db['bullion']['cash'][$k]['buy'] = (int)($v['buy'] ?? 0);
      $db['bullion']['cash'][$k]['sell'] = (int)($v['sell'] ?? 0);
    }
    $db['bullion']['updatedAt'] = now_iso(); $db['bullion']['updatedBy'] = $u['name'];
    audit_log($db, 'bullion.cash-rates-set', ['by' => $u['name']]);
    db_save($DB_FILE, $db); jout(200, ['ok' => true] + bullion_rows($db));
  }
  /* v68 — RTGS board calibration: per-row factor / premium / spread / side */
  if ($route === 'bullion/rtgs' && $method === 'PUT') {
    $u = req_user($db); if (!$u || $u['role'] !== 'admin') jout(403, ['error' => 'Admin access required']);
    $b = body_json();
    $allowed = ['tdsGold9999', 'tdsGold995', 'silverChorsa', 'silverPeti', 'goldIndian',
      'goldRef9930', 'silverKachcha', 'silverPetiBulk', 'silverGrn999'];
    $db['bullion']['rtgs'] = is_array($db['bullion']['rtgs'] ?? null) ? $db['bullion']['rtgs'] : [];
    foreach (($b['rows'] ?? []) as $k => $v) {
      if (!in_array($k, $allowed, true) || !is_array($v)) continue;
      $factor = (float)($v['factor'] ?? 1); if ($factor < 0.5 || $factor > 1.2) continue;
      $prem = (float)($v['prem'] ?? 0); $spread = (float)($v['spread'] ?? 0);
      if ($prem < -50000 || $prem > 50000 || $spread < 0 || $spread > 50000) continue;
      $side = (string)($v['side'] ?? 'both');
      if (!in_array($side, ['both', 'buy', 'sell', 'off'], true)) $side = 'both';
      $db['bullion']['rtgs'][$k] = ['factor' => round($factor, 4),
        'prem' => round($prem, 1), 'spread' => round($spread, 1), 'side' => $side];
    }
    foreach (['bullionGoldDutyMult' => [0.8, 3.0], 'bullionSilverDutyMult' => [0.8, 3.0]] as $sk => $lim) {
      if (isset($b[$sk])) {
        $mv = (float)$b[$sk];
        if ($mv >= $lim[0] && $mv <= $lim[1]) $db['settings'][$sk] = round($mv, 4);
      }
    }
    $db['bullion']['updatedAt'] = now_iso();
    audit_log($db, 'bullion.rtgs-calibration', ['by' => $u['name']]);
    db_save($DB_FILE, $db); jout(200, ['ok' => true] + bullion_rows($db));
  }
  /* v60 — rate alerts & unfix requests from the bullion desk */
  if ($route === 'bullion/alert' && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    $b = body_json();
    $kind = ($b['kind'] ?? '') === 'unfix' ? 'unfix' : 'rate';
    // v84 — targets are per-gram board rates; bound them so a slip like
    // 700000 (one extra zero, per-10 g typing) can't render as "target hit".
    $tgt = (float)($b['target'] ?? 0);
    if ($kind === 'rate') {
      if ($tgt <= 0 || !is_finite($tgt)) jout(400, ['error' => 'Enter a target rate']);
      $tSilver = stripos((string)($b['key'] ?? ''), 'silver') !== false;
      if ($tgt < ($tSilver ? 10 : 100) || $tgt > ($tSilver ? 50000 : 500000)) jout(400, ['error' => 'Target rate is outside a sane per-gram range']);
    }
    if (count(array_filter($db['bullionAlerts'], fn($a) => ($a['userId'] ?? '') === $u['id'] && empty($a['removed']))) >= 25)
      jout(400, ['error' => 'You already have 25 active alerts — remove one first']);
    $al = ['id' => uid('ba'), 'userId' => $u['id'], 'partnerName' => $u['name'], 'kind' => $kind,
      'key' => substr((string)($b['key'] ?? ''), 0, 40), 'label' => substr((string)($b['label'] ?? ''), 0, 80),
      'side' => ($b['side'] ?? 'buy') === 'sell' ? 'sell' : 'buy',
      'dir' => ($b['dir'] ?? 'below') === 'above' ? 'above' : 'below',
      'target' => $kind === 'rate' ? $tgt : 0.0, 'note' => substr((string)($b['note'] ?? ''), 0, 200),
      'at' => now_iso(), 'removed' => false];
    $db['bullionAlerts'][] = $al;
    audit_log($db, 'bullion.alert', ['kind' => $kind, 'label' => $al['label'], 'target' => $al['target'], 'by' => $u['name']]);
    db_save($DB_FILE, $db); jout(200, $al);
  }
  if (preg_match('#^bullion/alert/([\w-]+)/remove$#', $route, $mBAR) && $method === 'POST') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    foreach ($db['bullionAlerts'] as &$a) if ($a['id'] === $mBAR[1] && (($a['userId'] ?? '') === $u['id'] || $u['role'] === 'admin')) $a['removed'] = true;
    unset($a); db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }
  if ($route === 'bullion/order' && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    rate_block($db, 'bullionorder-ip', client_ip(), 120, 3600);
    rate_block($db, 'bullionorder-u', $u['id'] ?? '?', 120, 3600);
    $b = body_json();
    $side = $b['side'] === 'buy' || $b['side'] === 'sell' ? $b['side'] : '';
    $unit = ($b['unit'] ?? 'kg') === 'g' ? 'g' : 'kg';
    $qty  = is_numeric($b['qty'] ?? null) ? (float)$b['qty'] : 0.0;
    if (!$side || empty($b['metal'])) jout(400, ['error' => 'side, metal & qty required']);
    if ($qty <= 0 || $qty > 1000 || !is_finite($qty)) jout(400, ['error' => 'Quantity must be between 0 and 1000 ' . $unit]);
    $rows = bullion_rows($db)['rows'];
    $br = null; foreach ($rows as $r0) if ($r0['key'] === ($b['metKey'] ?? '')) $br = $r0;
    // Server-authoritative: unknown board row or a non-tradable (zero/missing)
    // rate can never produce an order at 0 or at a client-supplied price.
    if (!$br || empty($br['buy']) || empty($br['sell'])) jout(400, ['error' => 'This metal is not quoting right now — please refresh the board.']);
    $rate = $side === 'buy' ? (float)$br['buy'] : (float)$br['sell'];
    if ($rate <= 0) jout(400, ['error' => 'Rate unavailable for this metal.']);
    // v84 — plausibility band as well as >0: a corrupted/mistyped board quote
    // (e.g. ₹1 per gram) must never become a binding bullion order. Board
    // rows are quoted per gram; bands widen as the metal market moves.
    $isSilverRow = stripos((string)($br['key'] ?? ''), 'silver') !== false;
    $rLo = $isSilverRow ? 10 : 100;     // silver ≥₹10/g, gold ≥₹100/g
    $rHi = $isSilverRow ? 50000 : 500000;  // absurd-upper guards only
    if ($rate < $rLo || $rate > $rHi) jout(400, ['error' => 'The quoted rate is outside a sane market range — refresh the board and retry, or confirm with the desk.']);
    $mult = $unit === 'kg' ? 1000 : 1;
    /* v233 — a quote, when one is supplied, must still be the desk's quote:
       same partner, same metal/side, unexpired, and the board may not have
       moved more than 0.2% since. A stale quote is refused with a sentence a
       jeweller can act on, never silently filled at a different price. */
    $quoteNo = substr(trim((string)($b['quoteNo'] ?? '')), 0, 32);
    $quote = null;
    if ($quoteNo !== '') {
      foreach (($db['bullionQuotes'] ?? []) as $q0) {
        if ((string)($q0['id'] ?? '') === $quoteNo
          && (string)($q0['partnerId'] ?? '') === (string)($u['partnerId'] ?? '')) { $quote = $q0; break; }
      }
      if (!$quote) jout(400, ['error' => 'That quote number is not on your desk — take a fresh quote.']);
      if (strtotime((string)($quote['expiresAt'] ?? '')) < time())
        jout(400, ['error' => 'Quote ' . $quoteNo . ' has expired (firm quotes hold for 90 seconds). Take a fresh quote.']);
      if ((string)($quote['metKey'] ?? '') !== (string)($b['metKey'] ?? '')
        || (string)($quote['side'] ?? '') !== $side)
        jout(400, ['error' => 'That quote was priced for a different metal or side. Take a fresh quote.']);
      $qRate = (float)($quote['rate'] ?? 0);
      if ($qRate > 0 && abs($rate - $qRate) / $qRate > 0.002)
        jout(409, ['error' => 'The board moved since quote ' . $quoteNo . ' — take a fresh quote to trade at the new rate.']);
    }
    /* v236 — the limit is checked against what this partner already owes, at
       the moment the deal is written. It is a refusal with numbers, never a
       silent trim: the jeweller is told the figure that would break it. */
    $pid = (string)($u['partnerId'] ?? '');
    $limit = (int)($db['partnerLimits'][$pid]['amount'] ?? 0);
    if ($limit > 0) {
      $amt = (int)round($rate * $qty * $mult);
      $newTotal = $amt + ($side === 'buy' ? (int)round($amt * 0.001) : 0);
      $owed = bullion_outstanding($db, $pid);
      if ($owed + $newTotal > $limit) {
        jout(400, ['error' => 'This deal would take your account to ₹' . number_format($owed + $newTotal)
          . ' against a limit of ₹' . number_format($limit) . ' — ₹' . number_format($owed)
          . ' is already outstanding. Settle a deal or ask the office to raise the limit.']);
      }
    }
    $ord = ['id' => biz_id('BL'), 'side' => $side, 'metKey' => (string)($b['metKey'] ?? ''), 'metal' => mb_substr((string)$b['metal'], 0, 40), 'mode' => $br['mode'] ?? '',
            'qty' => round($qty, 3), 'unit' => $unit, 'rate' => $rate,
            'purity' => (string)($br['purity'] ?? ''),   // v234 — a slip needs it
            'amount' => (int)round($rate * $qty * $mult), 'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 300),
            'quoteNo' => $quote ? (string)$quote['id'] : '',
            'qtyGrams' => round($qty * $mult, 3),
            'fineGrams' => round($qty * $mult * bullion_purity_factor((string)($br['purity'] ?? '')), 3),
            'partnerId' => $u['partnerId'] ?? '', 'partnerName' => $u['name'], 'status' => 'New', 'createdAt' => now_iso()];
    $db['bullionOrders'][] = $ord;
    audit_log($db, 'bullion.order', ['order' => $ord['id'], 'side' => $side, 'met' => $ord['metal'],
      'qty' => $ord['qty'], 'unit' => $unit, 'rate' => $rate, 'by' => $u['name']]);
    db_save($DB_FILE, $db); jout(200, $ord);
  }
  if (preg_match('#^bullion/orders/([\w-]+)$#', $route, $mBLO) && $method === 'PUT') {
    $u = req_user($db); if (!$u || $u['role'] !== 'admin') jout(403, ['error' => 'Admin access required']);
    $blSt = substr(trim((string)(body_json()['status'] ?? '')), 0, 40);
    if ($blSt !== '' && !preg_match('/^[A-Za-z0-9 &\-\/\.]{1,40}$/', $blSt)) jout(400, ['error' => 'Invalid status']);
    foreach ($db['bullionOrders'] as &$o) if ($o['id'] === $mBLO[1]) { if ($blSt !== '') $o['status'] = $blSt; $out = $o; }
    if (empty($out)) jout(404, ['error' => 'Order not found']);
    db_save($DB_FILE, $db); jout(200, $out);
  }
  if ($route === 'bullion/orders' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));   // v83 — approved partners only
    $list = $db['bullionOrders'] ?? [];
    if ($u['role'] !== 'admin') $list = array_values(array_filter($list, fn($o) => ($o['partnerId'] ?? '') === ($u['partnerId'] ?? '')));
    /* v236 — a counter remembers days and names, not deal numbers. Filters are
       applied here, on the server, so the same query answers in the app, in the
       SPA and in the CSV. Each deal also carries what is owed on it. */
    $qFrom = substr(trim((string)($_GET['from'] ?? '')), 0, 10);
    $qTo = substr(trim((string)($_GET['to'] ?? '')), 0, 10);
    $qTxt = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
    $qSt = mb_substr(trim((string)($_GET['status'] ?? '')), 0, 30);
    if ($qFrom !== '' || $qTo !== '' || $qTxt !== '' || $qSt !== '') {
      $list = array_values(array_filter($list, function ($o) use ($qFrom, $qTo, $qTxt, $qSt) {
        $day = substr((string)($o['createdAt'] ?? ''), 0, 10);
        if ($qFrom !== '' && $day < $qFrom) return false;
        if ($qTo !== '' && $day > $qTo) return false;
        if ($qSt !== '' && strcasecmp((string)($o['status'] ?? ''), $qSt) !== 0) return false;
        if ($qTxt !== '') {
          $hay = mb_strtolower(implode(' ', [(string)($o['id'] ?? ''), (string)($o['metal'] ?? ''),
            (string)($o['quoteNo'] ?? ''), (string)($o['note'] ?? ''), (string)($o['partnerName'] ?? '')]));
          if (mb_strpos($hay, mb_strtolower($qTxt)) === false) return false;
        }
        return true;
      }));
    }
    $out = [];
    foreach (array_reverse($list) as $o) {
      $o['paid'] = bullion_order_paid($o);
      $o['total'] = bullion_order_total($o);
      $o['due'] = bullion_order_due($o);
      $out[] = $o;
    }
    jout(200, ['orders' => $out, 'outstanding' => ((string)($u['role'] ?? '')) === 'admin' ? null : bullion_outstanding($db, (string)($u['partnerId'] ?? ''))]);
  }

  /* ── v234 · the desk app: day book, dealing slips, watchlist ─────────────
     Three endpoints, no new price source. The board still comes from
     bullion_rows(), quotes still come from bullion/quote — these only record
     what the counter did with them. */

  /* The day book: today's trades, what is settled (with slip numbers) and what
     is still open, marked to the live board. A partner sees his own book; an
     admin sees every partner's, which is how the office reconciles the day. */
  if ($route === 'bullion/daybook' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));
    $rows = bullion_rows($db)['rows'];
    $book = bullion_daybook($db, $u, $rows);
    $book['partner'] = ['firm' => (string)($u['name'] ?? ''), 'city' => (string)($u['city'] ?? '')];
    $book['isAdmin'] = ((string)($u['role'] ?? '')) === 'admin';
    jout(200, $book);
  }

  /* Settle an order — in full, or in tranches ("40 g aaj, 60 g kal"). Each
     settlement writes a numbered slip and the order keeps its own remaining
     grams, so no delivery can ever be counted twice. */
  if (preg_match('#^bullion/orders/([\w-]+)/settle$#', $route, $mBS) && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));
    $b = body_json();
    $idx = null;
    foreach (($db['bullionOrders'] ?? []) as $i0 => $o0) {
      if ((string)($o0['id'] ?? '') === $mBS[1]) { $idx = $i0; break; }
    }
    if ($idx === null) jout(404, ['error' => 'That deal is not on the book — refresh and try again.']);
    $o = $db['bullionOrders'][$idx];
    $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
    if (!$isAdmin && (string)($o['partnerId'] ?? '') !== (string)($u['partnerId'] ?? ''))
      jout(403, ['error' => 'That deal belongs to another jeweller.']);
    if (strtolower((string)($o['status'] ?? '')) === 'cancelled')
      jout(400, ['error' => 'Deal ' . $o['id'] . ' was cancelled — there is nothing to settle.']);
    $grams = bullion_order_grams($o);
    $settledBefore = bullion_order_settled($o);
    $remaining = round($grams - $settledBefore, 3);
    if ($remaining <= 0.0005)
      jout(400, ['error' => 'Deal ' . $o['id'] . ' is already settled in full.']);
    $ask = is_numeric($b['grams'] ?? null) ? (float)$b['grams'] : $remaining;
    if ($ask <= 0 || !is_finite($ask))
      jout(400, ['error' => 'Enter the grams delivered.']);
    if ($ask > $remaining + 0.0005)
      jout(400, ['error' => 'Only ' . rtrim(rtrim(number_format($remaining, 3, '.', ''), '0'), '.')
        . ' g is still open on ' . $o['id'] . '.']);
    $take = min($ask, $remaining);
    $fine = bullion_purity_factor((string)($o['purity'] ?? ''));
    /* orders written before v234 carry fineGrams but no purity string */
    if ($fine <= 0 && $grams > 0) $fine = (float)($o['fineGrams'] ?? 0) / $grams;
    $rate = (float)($o['rate'] ?? 0);
    $amount = (int)round($rate * $take);
    $tcs = ((string)($o['side'] ?? '')) === 'buy' ? (int)round($amount * 0.001) : 0;
    $slip = ['id' => bullion_slip_no($db), 'orderId' => (string)$o['id'],
      'partnerId' => (string)($o['partnerId'] ?? ''), 'partnerName' => (string)($o['partnerName'] ?? ''),
      'side' => (string)($o['side'] ?? ''), 'metal' => (string)($o['metal'] ?? ''),
      'purity' => (string)($o['purity'] ?? ''), 'metKey' => (string)($o['metKey'] ?? ''),
      'grams' => round($take, 3), 'fineGrams' => round($take * $fine, 3),
      'rate' => $rate, 'amount' => $amount, 'tcs' => $tcs, 'total' => $amount + $tcs,
      'quoteNo' => (string)($o['quoteNo'] ?? ''),
      'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 200),
      'by' => (string)($u['name'] ?? ''), 'byRole' => $isAdmin ? 'office' : 'desk',
      'at' => now_iso()];
    $db['bullionSlips'] = array_slice(array_merge(is_array($db['bullionSlips'] ?? null) ? $db['bullionSlips'] : [], [$slip]), -2000);
    $after = round($settledBefore + $take, 3);
    $db['bullionOrders'][$idx]['settlements'][] = $slip;
    $db['bullionOrders'][$idx]['settledGrams'] = $after;
    $db['bullionOrders'][$idx]['settledAt'] = now_iso();
    $db['bullionOrders'][$idx]['status'] = ($grams - $after) <= 0.0005 ? 'Settled' : 'Partly settled';
    audit_log($db, 'bullion.settle', ['order' => (string)$o['id'], 'slip' => $slip['id'],
      'grams' => $slip['grams'], 'by' => $u['name']]);
    db_save($DB_FILE, $db);
    jout(200, ['slip' => bullion_slip_view($slip, $db['bullionOrders'][$idx]),
      'order' => $db['bullionOrders'][$idx]]);
  }

  /* Cancel an order — the desk's own mistake, before any metal moved. */
  if (preg_match('#^bullion/orders/([\w-]+)/cancel$#', $route, $mBC) && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));
    $b = body_json();
    $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
    $hit = false;
    foreach ($db['bullionOrders'] as &$o1) {
      if ((string)($o1['id'] ?? '') !== $mBC[1]) continue;
      if (!$isAdmin && (string)($o1['partnerId'] ?? '') !== (string)($u['partnerId'] ?? ''))
        jout(403, ['error' => 'That deal belongs to another jeweller.']);
      if (bullion_order_settled($o1) > 0.0005)
        jout(400, ['error' => 'Metal has already been delivered against ' . $o1['id'] . ' — the office must reverse it.']);
      $o1['status'] = 'Cancelled';
      $o1['cancelReason'] = mb_substr(trim((string)($b['reason'] ?? '')), 0, 200);
      $o1['cancelledAt'] = now_iso();
      $o1['cancelledBy'] = (string)($u['name'] ?? '');
      $hit = true;
      $out = $o1;
      break;
    }
    unset($o1);
    if (!$hit) jout(404, ['error' => 'That deal is not on the book.']);
    audit_log($db, 'bullion.cancel', ['order' => $mBC[1], 'by' => $u['name'],
      'reason' => (string)($out['cancelReason'] ?? '')]);
    db_save($DB_FILE, $db);
    jout(200, $out);
  }

  /* The watchlist: the rows this desk actually trades. Saved per partner so a
     phone, a PC and the counter all open on the same four metals. */
  if ($route === 'bullion/watch' && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));
    $b = body_json();
    $rows = bullion_rows($db)['rows'];
    $valid = [];
    foreach ($rows as $r) $valid[(string)($r['key'] ?? '')] = 1;
    $keys = [];
    foreach ((array)($b['keys'] ?? []) as $k) {
      $k = substr(trim((string)$k), 0, 40);
      if ($k !== '' && isset($valid[$k]) && !in_array($k, $keys, true)) $keys[] = $k;
      if (count($keys) >= 12) break;
    }
    $pid = (string)($u['partnerId'] ?? '');
    $db['partnerWatch'][$pid] = $keys;
    audit_log($db, 'bullion.watch', ['partner' => $pid, 'keys' => implode(',', $keys)]);
    db_save($DB_FILE, $db);
    jout(200, ['watch' => $keys]);
  }

  /* ── v236 · THE COUNTER BOOK ──────────────────────────────────────────
     Money on a deal, the party ledger, the tax invoice, the rate-lock queue,
     the credit limit and the filters the book needed. No new price source:
     every number here is derived from a deal the desk already wrote. */

  /* Money against a deal. Cash, UPI, RTGS or cheque, each with the reference
     the bank will ask for. Overpaying is refused with the figure still due. */
  if (preg_match('#^bullion/orders/([\w-]+)/pay$#', $route, $mBP) && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));
    $b = body_json();
    $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
    $amount = is_numeric($b['amount'] ?? null) ? (int)round((float)$b['amount']) : 0;
    if ($amount <= 0) jout(400, ['error' => 'Enter the amount received.']);
    if ($amount > 500000000) jout(400, ['error' => 'That amount is outside a sane range for one receipt.']);
    $mode = strtolower(trim((string)($b['mode'] ?? 'cash')));
    if (!in_array($mode, ['cash', 'upi', 'rtgs', 'cheque'], true)) $mode = 'cash';
    $ref = mb_substr(trim((string)($b['ref'] ?? '')), 0, 60);
    if (in_array($mode, ['upi', 'rtgs', 'cheque'], true) && $ref === '')
      jout(400, ['error' => 'A ' . strtoupper($mode) . ' receipt needs its reference (UTR / cheque no.).']);
    $idx = null;
    foreach (($db['bullionOrders'] ?? []) as $i1 => $o1) {
      if ((string)($o1['id'] ?? '') !== $mBP[1]) continue;
      if (!$isAdmin && (string)($o1['partnerId'] ?? '') !== (string)($u['partnerId'] ?? ''))
        jout(403, ['error' => 'That deal belongs to another jeweller.']);
      $idx = $i1; break;
    }
    if ($idx === null) jout(404, ['error' => 'That deal is not on the book.']);
    $o = $db['bullionOrders'][$idx];
    if (strtolower((string)($o['status'] ?? '')) === 'cancelled')
      jout(400, ['error' => 'Deal ' . $o['id'] . ' was cancelled — there is nothing to pay on it.']);
    $due = bullion_order_due($o);
    if ($due <= 0) jout(400, ['error' => 'Deal ' . $o['id'] . ' is already fully paid.']);
    if ($amount > $due)
      jout(400, ['error' => 'Only ₹' . number_format($due) . ' is outstanding on ' . $o['id'] . ' — enter that or less.']);
    $pay = ['id' => 'BP' . date('ymd') . '-' . substr(bin2hex(random_bytes(3)), 0, 5),
      'amount' => $amount, 'mode' => $mode, 'ref' => $ref,
      'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 160),
      'by' => (string)($u['name'] ?? ''), 'byRole' => $isAdmin ? 'office' : 'desk',
      'at' => now_iso()];
    $db['bullionOrders'][$idx]['payments'][] = $pay;
    $left = bullion_order_due($db['bullionOrders'][$idx]);
    $db['bullionOrders'][$idx]['paidAt'] = $left === 0 ? now_iso() : ($db['bullionOrders'][$idx]['paidAt'] ?? null);
    audit_log($db, 'bullion.pay', ['order' => (string)$o['id'], 'amount' => $amount,
      'mode' => $mode, 'by' => $u['name']]);
    db_save($DB_FILE, $db);
    $after = $db['bullionOrders'][$idx];
    $after['paid'] = bullion_order_paid($after);
    $after['total'] = bullion_order_total($after);
    $after['due'] = $left;
    jout(200, ['payment' => $pay, 'order' => $after,
      'outstanding' => bullion_outstanding($db, (string)($o['partnerId'] ?? ''))]);
  }

  /* The party ledger — deals in a window, what was paid, what is left, and an
     opening balance that carries what was already owed when the window began. */
  if ($route === 'bullion/ledger' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));
    $from = substr(trim((string)($_GET['from'] ?? '')), 0, 10);
    $to = substr(trim((string)($_GET['to'] ?? '')), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = date('Y-m-d');
    if ($from > $to) { $t0 = $from; $from = $to; $to = $t0; }
    $led = bullion_ledger($db, $u, $from, $to);
    $led['partner'] = ['firm' => (string)($u['name'] ?? ''), 'city' => (string)($u['city'] ?? ''),
      'gstin' => (string)($u['gstin'] ?? '')];
    $led['isAdmin'] = ((string)($u['role'] ?? '')) === 'admin';
    jout(200, $led);
  }

  /* A dealing slip as a GST tax invoice. Built from the slip, printed by the
     app; the server owns the numbers and the words. */
  if (preg_match('#^bullion/slips/([\w-]+)/invoice$#', $route, $mBI) && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));
    $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
    $slip = null;
    foreach (($db['bullionSlips'] ?? []) as $s1) {
      if ((string)($s1['id'] ?? '') !== $mBI[1]) continue;
      if (!$isAdmin && (string)($s1['partnerId'] ?? '') !== (string)($u['partnerId'] ?? ''))
        jout(403, ['error' => 'That slip belongs to another jeweller.']);
      $slip = $s1; break;
    }
    if (!$slip) jout(404, ['error' => 'No slip with that number.']);
    jout(200, bullion_invoice($db, $u, bullion_slip_view($slip)));
  }

  /* Alerts that have been reached and not yet announced, claimed once. The
     service worker and the page both call this; whoever asks first gets the
     alert and the other never repeats it. */
  if ($route === 'bullion/alerts/claim' && $method === 'POST') {
    $u = require_partner_approved($db, req_user($db));
    $rows = bullion_rows($db)['rows'];
    $byKey = []; foreach ($rows as $r2) $byKey[(string)($r2['key'] ?? '')] = $r2;
    $out = [];
    foreach ($db['bullionAlerts'] as $i2 => $a2) {
      if ((string)($a2['userId'] ?? '') !== (string)($u['id'] ?? '')) continue;
      if (!empty($a2['removed']) || !empty($a2['notifiedAt'])) continue;
      $cur = 0.0;
      if ((string)($a2['kind'] ?? 'rate') === 'rate') {
        $row = $byKey[(string)($a2['key'] ?? '')] ?? null;
        if ($row) $cur = (float)(((string)($a2['side'] ?? 'buy')) === 'sell' ? ($row['sell'] ?? 0) : ($row['buy'] ?? 0));
      }
      $target = (float)($a2['target'] ?? 0);
      if ($cur <= 0 || $target <= 0) continue;
      $hit = ((string)($a2['dir'] ?? 'below')) === 'below' ? $cur <= $target : $cur >= $target;
      if (!$hit) continue;
      $db['bullionAlerts'][$i2]['notifiedAt'] = now_iso();
      $out[] = ['id' => (string)($a2['id'] ?? ''), 'label' => (string)($a2['label'] ?? ''),
        'kind' => (string)($a2['kind'] ?? 'rate'), 'target' => $target, 'now' => $cur,
        'dir' => (string)($a2['dir'] ?? 'below')];
    }
    if ($out) db_save($DB_FILE, $db);
    jout(200, ['alerts' => $out]);
  }

  /* Rate-lock (unfix) requests. The board says "on request"; this is the
     request — a queue the office works through, with a status the jeweller sees
     instead of a promise nobody is holding. */
  if ($route === 'bullion/unfix' && $method === 'GET') {
    $u = require_partner_approved($db, req_user($db));
    $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
    $out = [];
    foreach (($db['bullionAlerts'] ?? []) as $a3) {
      if ((string)($a3['kind'] ?? '') !== 'unfix' || !empty($a3['removed'])) continue;
      if (!$isAdmin && (string)($a3['userId'] ?? '') !== (string)($u['id'] ?? '')) continue;
      $out[] = ['id' => (string)($a3['id'] ?? ''), 'partnerName' => (string)($a3['partnerName'] ?? ''),
        'label' => (string)($a3['label'] ?? ''), 'key' => (string)($a3['key'] ?? ''),
        'qty' => (string)($a3['qty'] ?? ''), 'note' => (string)($a3['note'] ?? ''),
        'at' => (string)($a3['at'] ?? ''), 'status' => (string)($a3['status'] ?? 'open'),
        'resolvedAt' => (string)($a3['resolvedAt'] ?? ''), 'resolvedBy' => (string)($a3['resolvedBy'] ?? '')];
    }
    jout(200, ['requests' => array_reverse($out), 'isAdmin' => $isAdmin]);
  }
  if (preg_match('#^bullion/unfix/([\w-]+)/resolve$#', $route, $mBU) && $method === 'POST') {
    $u = req_user($db);
    if (!$u || (string)($u['role'] ?? '') !== 'admin') jout(403, ['error' => 'Only the office can answer a rate-lock request.']);
    $b = body_json();
    $status = strtolower(trim((string)($b['status'] ?? 'answered')));
    if (!in_array($status, ['answered', 'declined', 'open'], true)) $status = 'answered';
    $hitU = false;
    foreach ($db['bullionAlerts'] as &$a4) {
      if ((string)($a4['id'] ?? '') !== $mBU[1] || (string)($a4['kind'] ?? '') !== 'unfix') continue;
      $a4['status'] = $status;
      $a4['answer'] = mb_substr(trim((string)($b['note'] ?? '')), 0, 240);
      $a4['resolvedAt'] = $status === 'open' ? '' : now_iso();
      $a4['resolvedBy'] = (string)($u['name'] ?? '');
      $hitU = true; break;
    }
    unset($a4);
    if (!$hitU) jout(404, ['error' => 'No rate-lock request with that number.']);
    audit_log($db, 'bullion.unfix.resolve', ['request' => $mBU[1], 'status' => $status, 'by' => $u['name']]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'status' => $status]);
  }

  /* The credit limit: the office sets it, the jeweller can read it. */
  if ($route === 'bullion/limit') {
    $u = require_partner_approved($db, req_user($db));
    $isAdmin = ((string)($u['role'] ?? '')) === 'admin';
    if ($method === 'GET') {
      $pid = (string)($u['partnerId'] ?? '');
      $lim = (int)($db['partnerLimits'][$pid]['amount'] ?? 0);
      $owed = bullion_outstanding($db, $pid);
      jout(200, ['limit' => $lim, 'outstanding' => $owed,
        'available' => $lim > 0 ? max(0, $lim - $owed) : null,
        'usedPct' => $lim > 0 ? (int)round($owed / $lim * 100) : 0]);
    }
    if ($method === 'PUT') {
      if (!$isAdmin) jout(403, ['error' => 'Only the office can set a credit limit.']);
      $b = body_json();
      $pid = substr(trim((string)($b['partnerId'] ?? '')), 0, 60);
      if ($pid === '') jout(400, ['error' => 'Which jeweller?']);
      $amt = is_numeric($b['amount'] ?? null) ? (int)round((float)$b['amount']) : -1;
      if ($amt < 0 || $amt > 1000000000) jout(400, ['error' => 'A limit between ₹0 (no limit) and ₹100 crore.']);
      if ($amt === 0) unset($db['partnerLimits'][$pid]);
      else $db['partnerLimits'][$pid] = ['amount' => $amt, 'setBy' => (string)($u['name'] ?? ''), 'at' => now_iso()];
      audit_log($db, 'bullion.limit', ['partner' => $pid, 'amount' => $amt, 'by' => $u['name']]);
      db_save($DB_FILE, $db);
      jout(200, ['ok' => true, 'partnerId' => $pid, 'limit' => $amt]);
    }
  }

  /* v187 — private, admin-only business-card streaming. Partner IDs are
     bound through the authenticated DB row; callers never supply a path. */
  if (preg_match('#^admin/partners/([A-Za-z0-9_-]+)/business-card$#', $route, $mKycCard) && $method === 'GET') {
    need_admin($db);
    $partner = null;
    foreach (($db['partners'] ?? []) as $pRow) if ((string)($pRow['id'] ?? '') === $mKycCard[1]) { $partner = $pRow; break; }
    if (!$partner) jout(404, ['error' => 'Partner not found']);
    $ref = (string)($partner['kyc']['businessCard'] ?? '');
    if ($ref === '') jout(404, ['error' => 'Business card not found']);
    if (str_starts_with($ref, 'private-kyc:') && shv_kyc_private_dir() === null)
      jout(503, ['error' => 'Private KYC storage is unavailable']);
    $doc = shv_kyc_resolve_ref($ref);
    if ($doc === null) jout(404, ['error' => 'Business card not found or unsupported']);
    $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
             'gif' => 'image/gif', 'pdf' => 'application/pdf'][$doc['ext']];
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="business-card.' . $doc['ext'] . '"');
    header('Content-Length: ' . (int)$doc['size']);
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; sandbox; object-src 'none'; base-uri 'none'; frame-ancestors 'none'");
    readfile($doc['path']);
    exit;
  }

  /* v187 — one-time admin migration. The public directory is denied at the
     web-server layer immediately; this route copies each legacy file to the
     private sibling, verifies bytes, saves its new reference, then unlinks
     the old copy. If DB persistence fails, old files are left in place. */
  if ($route === 'admin/kyc/migrate-business-cards' && $method === 'POST') {
    $adminKyc = need_admin($db);
    rate_block($db, 'kyc-migrate-u', (string)($adminKyc['id'] ?? '?'), 10, 3600);
    if (shv_kyc_private_dir() === null) jout(503, ['error' => 'Private KYC storage is unavailable; legacy records were not changed.']);
    $migrated = 0; $missing = 0; $invalid = 0; $failed = 0; $cleanupPending = 0; $oldFiles = [];
    foreach (array_keys($db['partners'] ?? []) as $pi) {
      $ref = (string)($db['partners'][$pi]['kyc']['businessCard'] ?? '');
      if (!str_starts_with($ref, '/uploads/kyc/')) continue;
      if (!preg_match('#\\A/uploads/kyc/card_[a-f0-9]{10}\\.(?:jpe?g|png|webp|gif|pdf)\\z#i', $ref)) { $invalid++; continue; }
      $source = shv_kyc_legacy_path($ref);
      if ($source === null) { $missing++; continue; }
      $size = @filesize($source);
      $head = (string)@file_get_contents($source, false, null, 0, 12);
      $ext = shv_kyc_detect_ext($head);
      if ($size === false || $size < 1 || $size > 8388608 || $ext === null) { $invalid++; continue; }
      $newRef = shv_kyc_migrate_copy($source, $ext);
      if ($newRef === null) { $failed++; continue; }
      $db['partners'][$pi]['kyc']['businessCard'] = $newRef;
      $oldFiles[] = $source;
      $migrated++;
    }
    if ($migrated > 0) {
      audit_log($db, 'partner.kyc-card-migration', ['migrated' => $migrated, 'by' => $adminKyc['id'] ?? 'admin']);
      db_save($DB_FILE, $db);
      foreach ($oldFiles as $oldFile) if (is_file($oldFile) && !@unlink($oldFile)) $cleanupPending++;
    }
    jout(200, ['ok' => true, 'migrated' => $migrated, 'missing' => $missing,
      'invalid' => $invalid, 'failed' => $failed, 'cleanupPending' => $cleanupPending]);
  }

  /* ── partners (full KYC) ── */
  if ($route === 'partners/apply' && $method === 'POST') {
    // v101 — multipart submissions carry the optional business-card upload;
    // JSON submissions (no card) keep working unchanged. v187 inspects, but
    // does not persist, the temporary upload until OTP/GST/duplicate checks pass.
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 10 * 1024 * 1024) jout(413, ['error' => 'Request too large']);
    $b = !empty($_POST) ? $_POST : body_json();
    $cardUpload = null;
    if (array_key_exists('businessCard', $_FILES ?? [])) {
      $cf = $_FILES['businessCard'];
      if (!is_array($cf)) jout(400, ['error' => 'Business-card upload is invalid']);
      $uploadError = (int)($cf['error'] ?? UPLOAD_ERR_NO_FILE);
      if ($uploadError !== UPLOAD_ERR_NO_FILE) {
        if ($uploadError !== UPLOAD_ERR_OK) jout(400, ['error' => 'Business-card upload failed']);
        $tmp = (string)($cf['tmp_name'] ?? '');
        $size = $tmp !== '' && is_file($tmp) ? @filesize($tmp) : false;
        if ($size === false || $size < 1 || $size > 8388608 || (isset($cf['size']) && (int)$cf['size'] !== $size))
          jout(400, ['error' => 'Business card must be under 8 MB']);
        $head = (string)@file_get_contents($tmp, false, null, 0, 12);
        $ext = shv_kyc_detect_ext($head);
        if ($ext === null) jout(400, ['error' => 'Business card must be a real JPG / PNG / WEBP / GIF image or PDF']);
        $cardUpload = ['tmp' => $tmp, 'ext' => $ext];
      }
    }
    rate_block($db, 'partnerapply-ip', client_ip(), 10, 3600);
    if (empty($b['firm']) || empty($b['email']) || empty($b['phone']) || empty($b['password'])) jout(400, ['error' => 'Firm, email, phone & password required']);
    if (strlen((string)$b['password']) < 8) jout(400, ['error' => 'Password must be at least 8 characters']);
    if (!filter_var((string)$b['email'], FILTER_VALIDATE_EMAIL) || strlen((string)$b['email']) > 190) jout(400, ['error' => 'Enter a valid email']);
    // OTP proof first — never spend the external GST lookup on an unverified caller.
    $applyPhone = substr(preg_replace('/\D/', '', (string)$b['phone']), -10);
    $otpOk = false;
    foreach (($db['otps'] ?? []) as $o) if ($o['phone'] === $applyPhone && ($o['purpose'] ?? 'login') !== 'reset' && !empty($o['verified']) && empty($o['consumedByLogin']) && $o['exp'] > time() - 3600) $otpOk = true;
    if (!$otpOk) jout(400, ['error' => 'Verify your phone with OTP first']);
    $gstRaw = strtoupper(trim((string)($b['gstin'] ?? '')));
    $gst = gstin_check($gstRaw);
    if (!$gst['valid']) jout(400, ['error' => 'GSTIN invalid: ' . $gst['reason']]);
    // v87 — authoritative live re-check (the form verified first, so this is
    // normally a cache hit and spends no extra credit). A number the GST
    // register says is not Active can never become a partner application;
    // if the verification service is down, fall through to manual approval
    // (applications stay 'pending' until the shop approves anyway).
    $gstLive = gst_live_lookup($db, $gstRaw);
    if (($gstLive['active'] ?? null) === false) {
      jout(400, ['error' => 'This GSTIN is ' . ($gstLive['status'] ?? 'not Active') . ' in the GST register — an Active GSTIN is required for partnership.']);
    }
    // A cache miss waited on an external HTTP call without the global write
    // lock — restart from disk so concurrent saves during that wait survive.
    if (empty($gstLive['cached'])) $db = db_load($DB_FILE);
    $gstInfo = ($gstLive['active'] ?? null) === true ? ($gstLive['info'] ?? null) : null;
    foreach ($db['users'] as $u) if (strtolower($u['email']) === strtolower((string)$b['email'])) jout(409, ['error' => 'Email already registered — login instead']);
    // v83 — one account per mobile: a second user on the same number would
    // split OTP logins (the login door finds only the first match).
    foreach ($db['users'] as $u) if (substr(preg_replace('/\D/', '', (string)($u['phone'] ?? '')), -10) === $applyPhone)
      jout(409, ['error' => 'This mobile is already registered — sign in and ask the shop to upgrade your account to a jeweller partner.']);
    // v83 — one application per GSTIN (a rejected firm must not re-apply silently)
    foreach (($db['partners'] ?? []) as $pExist) {
      if (strtoupper((string)($pExist['kyc']['gstin'] ?? '')) === $gstRaw)
        jout(409, ['error' => 'An application already exists for this GSTIN.']);
    }
    $businessCard = null;
    if ($cardUpload !== null) {
      $businessCard = shv_kyc_store_upload($cardUpload['tmp'], $cardUpload['ext']);
      if ($businessCard === null)
        jout(503, ['error' => 'Secure business-card storage is unavailable; application was not saved.']);
    }
    $kycRec = ['gstin' => $gstRaw, 'gstinValid' => true, 'gstinState' => $gst['state'],
      'pan' => $gst['pan'], 'ownerPan' => strtoupper((string)($b['ownerPan'] ?? '')),
      'otpVerified' => true, 'at' => now_iso()];
    if ($businessCard) $kycRec['businessCard'] = $businessCard;   // v101 optional KYC document
    if ($gstInfo) {   // v87 — government-record snapshot captured at application time
      $kycRec += [
        'gstinLiveVerified' => true, 'gstStatus' => $gstInfo['status'],
        'legalName' => $gstInfo['legalName'], 'tradeName' => $gstInfo['tradeName'],
        'businessType' => $gstInfo['businessType'], 'registrationDate' => $gstInfo['registrationDate'],
        'gstAddress' => $gstInfo['address'], 'gstDistrict' => $gstInfo['district'],
        'gstPincode' => $gstInfo['pincode'], 'gstVerifiedAt' => now_iso()];
    } else {
      $kycRec['gstinLiveVerified'] = false;   // checksum passed; live service was unreachable → manual review
    }
    // v88 — keep the registered principal place of business as a top-level
    // postal address (future invoices/pickup lists read it without digging KYC).
    $gstPostal = '';
    if ($gstInfo) {
      $gstPostal = trim(implode(', ', array_filter([
        $gstInfo['address'] !== '' ? $gstInfo['address'] : null,
        $gstInfo['district'] !== '' ? $gstInfo['district'] : null,
        $gstInfo['state'] !== '' ? $gstInfo['state'] : null,
        $gstInfo['pincode'] !== '' ? $gstInfo['pincode'] : null,
      ])), " ,");
    }
    $pr = ['id' => uid('pt'), 'firm' => mb_substr(trim((string)$b['firm']), 0, 120), 'contactPerson' => mb_substr(trim((string)($b['contactPerson'] ?? '')), 0, 80), 'city' => mb_substr(trim((string)($b['city'] ?? $gst['state'])), 0, 60),
           'phone' => substr(preg_replace('/\D/', '', (string)$b['phone']), -12), 'email' => strtolower((string)$b['email']),
           'address' => mb_substr($gstPostal, 0, 300),
           'pincode' => $gstInfo ? mb_substr((string)$gstInfo['pincode'], 0, 10) : '',
           'kyc' => $kycRec,
           'message' => mb_substr(trim((string)($b['message'] ?? '')), 0, 500), 'status' => 'pending', 'appliedAt' => now_iso()];
    $db['partners'][] = $pr;
    $u = ['id' => uid('u'), 'name' => $pr['firm'], 'email' => $pr['email'], 'phone' => $pr['phone'],
          'passHash' => pw_hash((string)$b['password']), 'role' => 'partner', 'partnerId' => $pr['id'],
          'loyaltyPoints' => 0, 'wishlist' => [], 'createdAt' => now_iso()];
    $db['users'][] = $u;
    otp_consume_verified($db, $applyPhone);   // v83 — burn the verification code
    shv_billing_emit_customer($db, $u, 'customer.created');
    shv_billing_emit_lead($db, 'partner_application', $pr);
    $tk = issue_token($db, $u);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'id' => $pr['id'], 'token' => $tk, 'user' => pub_user($u)]);
  }
  if ($route === 'partners' && $method === 'GET') { need_admin($db); jout(200, ['partners' => $db['partners']]); }
  /* ── v30: admin sets/ resets any user's portal password ── */
  if (preg_match('#^users/([\w-]+)/password$#', $route, $m) && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    if (strlen((string)($b['password'] ?? '')) < 8) jout(400, ['error' => 'Password must be at least 8 characters']);
    $target = null; $ti = -1;
    foreach ($db['users'] as $i => $u) if ($u['id'] === $m[1]) { $target = $u; $ti = $i; break; }
    if (!$target) jout(404, ['error' => 'User not found']);
    $db['users'][$ti]['passHash'] = pw_hash((string)$b['password']);
    unset($db['users'][$ti]['salt']);
    /* Kill every live session for THAT user so the new password takes effect.
       db['tokens'] is keyed by the token string, so rebuild it key-for-key —
       array_values() here would have signed out every other user on the site. */
    $kept = [];
    foreach (($db['tokens'] ?? []) as $tk => $t) if (($t['userId'] ?? '') !== $m[1]) $kept[$tk] = $t;
    $db['tokens'] = $kept;
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'email' => $target['email']]);
  }
  if (preg_match('#^partners/([\w-]+)$#', $route, $m) && $method === 'PUT') {
    need_admin($db);
    $st = body_json()['status'] ?? null;
    // v82 — fixed partner workflow; anything else (markup, typos) is rejected
    if ($st !== null && !in_array((string)$st, ['pending','approved','rejected','suspended'], true))
      jout(400, ['error' => 'Unknown partner status']);
    foreach ($db['partners'] as &$pr) if ($pr['id'] === $m[1]) {
      $pr['status'] = $st ?: $pr['status'];
      if ($pr['status'] === 'approved' && empty($pr['joined'])) {
        $pr['joined'] = now_iso();
        foreach ($db['users'] as &$u) if (strtolower($u['email']) === strtolower($pr['email'])) { $u['role'] = 'partner'; $u['partnerId'] = $pr['id']; }
        // v169: approval grants access, NOT fictional sales or Paid settlements.
        unset($u);
      }
      $out = $pr;
    }
    unset($pr);
    if (empty($out)) jout(404, ['error' => 'Partner not found']);
    db_save($DB_FILE, $db); jout(200, $out);
  }

  /* v88 — admin: stream the official GST certificate PDF (Form GST REG-06).
     GET so the browser can open it directly; it never mutates db.json —
     the only side effect is a cached PDF inside the private data/ tree.
     Admin token required; the token is sent via fetch + blob client-side. */
  if ($route === 'admin/gst-certificate' && $method === 'GET') {
    need_admin($db);
    $g = strtoupper(trim((string)($_GET['gstin'] ?? '')));
    $chk = gstin_check($g);
    if (!$chk['valid']) jout(400, ['error' => 'GSTIN invalid: ' . $chk['reason']]);
    $cert = apitxt_gst_certificate($g);
    if (empty($cert['ok'])) jout(502, ['error' => $cert['error'] ?? 'Certificate unavailable']);
    // nosniff + private: the PDF is government identity evidence, not public.
    header_remove('X-Frame-Options');   // allow the admin viewer iframe to embed it
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="GST-REG-06-' . $g . '.pdf"');
    header('Content-Length: ' . strlen($cert['pdf']));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    echo $cert['pdf'];
    exit;
  }

  /* v88 — admin: force a fresh live re-verification of an application's
     GSTIN (spends 1 APITxT credit) and refresh the stored KYC snapshot,
     including applications that originally arrived checksum-only. */
  if ($route === 'admin/gst-reverify' && $method === 'POST') {
    $admU = need_admin($db);
    $b = body_json();
    $g = strtoupper(trim((string)($b['gstin'] ?? '')));
    $chk = gstin_check($g);
    if (!$chk['valid']) jout(400, ['error' => 'GSTIN invalid: ' . $chk['reason']]);
    rate_block($db, 'gstreverify-u', $admU['id'] ?? '?', 60, 3600);
    $live = gst_live_lookup($db, $g, false);   // bypass cache → fresh credit-spending call
    // A cache miss waited on an external HTTP call without the global write
    // lock — restart from disk so concurrent saves during that wait survive.
    if (empty($live['cached'])) $db = db_load($DB_FILE);
    if (($live['active'] ?? null) !== true) {
      jout(200, ['ok' => false, 'gstin' => $g, 'gstStatus' => $live['status'] ?? null,
        'note' => $live['note'] ?? ('GSTIN is ' . ($live['status'] ?? 'not Active') . ' in the register.')]);
    }
    $info = $live['info'];
    $snap = [
      'gstinValid' => true, 'gstinState' => $info['state'] ?: $chk['state'],
      'gstinLiveVerified' => true, 'gstStatus' => $info['status'],
      'legalName' => $info['legalName'], 'tradeName' => $info['tradeName'],
      'businessType' => $info['businessType'], 'registrationDate' => $info['registrationDate'],
      'gstAddress' => $info['address'], 'gstDistrict' => $info['district'],
      'gstPincode' => $info['pincode'], 'pan' => $chk['pan'], 'gstVerifiedAt' => now_iso()];
    $updated = 0;
    foreach ($db['partners'] as &$pRow) {
      if (strtoupper((string)($pRow['kyc']['gstin'] ?? '')) === $g) {
        $pRow['kyc'] = array_merge(is_array($pRow['kyc'] ?? null) ? $pRow['kyc'] : ['gstin' => $g, 'otpVerified' => true], $snap);
        $postal = trim(implode(', ', array_filter([
          $info['address'] !== '' ? $info['address'] : null,
          $info['district'] !== '' ? $info['district'] : null,
          $info['state'] !== '' ? $info['state'] : null,
          $info['pincode'] !== '' ? $info['pincode'] : null,
        ])), " ,");
        if ($postal !== '') $pRow['address'] = mb_substr($postal, 0, 300);
        if ($info['pincode'] !== '') $pRow['pincode'] = mb_substr((string)$info['pincode'], 0, 10);
        $updated++;
      }
    }
    unset($pRow);
    audit_log($db, 'gst.reverify', ['gstin' => $g, 'updated' => $updated, 'by' => $admU['id'] ?? 'admin']);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'gstin' => $g, 'snapshot' => $snap, 'updatedApplications' => $updated]);
  }

  if ($route === 'partners/me' && $method === 'GET') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Login required']);
    // v81 — never fall back to the first partner record: a non-partner
    // account must not inherit another jeweller's profile/settlements.
    if (($u['role'] ?? '') !== 'partner' && ($u['role'] ?? '') !== 'admin') jout(403, ['error' => 'Jeweller partners only']);
    $pid = $u['partnerId'] ?? '';
    $pr = null; foreach ($db['partners'] as $x) if ($x['id'] === $pid) $pr = $x;
    $set = array_values(array_filter($db['settlements'], fn($s) => $s['partnerId'] === $pid));
    jout(200, ['partner' => $pr, 'settlements' => $set]);
  }

  /* ── leads / services / misc ── */
  if ($route === 'services' && $method === 'POST') {
    rate_block($db, 'service-ip', client_ip(), 30, 3600);
    $b = body_json();
    if (empty($b['name']) || empty($b['phone'])) jout(400, ['error' => 'Name & phone required']);
    if (!is_string($b['name'] ?? null) || mb_strlen(trim((string)$b['name'])) > 80) jout(400, ['error' => 'Name too long']);
    $phoneRaw = preg_replace('/\D/', '', (string)$b['phone']);
    // v84 — same mobile-number grammar as checkout addresses (Indian mobile)
    if (strlen($phoneRaw) > 10 && in_array(substr($phoneRaw, 0, strlen($phoneRaw) - 10), ['91', '0', '0091'], true)) $phoneRaw = substr($phoneRaw, -10);
    if (!preg_match('/^[6-9]\d{9}$/', $phoneRaw)) jout(400, ['error' => 'Enter a valid 10-digit mobile number']);
    $phone = $phoneRaw;
    $su = req_user($db);
    if ($su) rate_block($db, 'service-u', $su['id'] ?? '?', 30, 3600);
    $sEmail = trim((string)($b['email'] ?? ''));
    if ($sEmail !== '' && !filter_var($sEmail, FILTER_VALIDATE_EMAIL)) jout(400, ['error' => 'Enter a valid email address']);
    $rec = ['id' => uid('sr'), 'type' => mb_substr(trim((string)($b['type'] ?? '')), 0, 40), 'name' => mb_substr(trim((string)$b['name']), 0, 80), 'phone' => $phone,
            'userId' => $su['id'] ?? '', 'orderId' => substr((string)($b['orderId'] ?? ''), 0, 24),
            'email' => mb_substr($sEmail, 0, 120), 'details' => mb_substr(trim((string)($b['details'] ?? '')), 0, 1000), 'budget' => mb_substr(trim((string)($b['budget'] ?? '')), 0, 30),
            'status' => 'new', 'history' => [['s' => 'Booked', 't' => now_iso()]], 'createdAt' => now_iso()];
    $db['serviceRequests'][] = $rec;
    shv_billing_emit_lead($db, 'service_request', $rec);
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'request' => $rec]);
  }
  if ($route === 'services/mine' && $method === 'GET') {
    $su = req_user($db);
    if (!$su) jout(401, ['error' => 'Login required']);
    // v84 — phone fallback is an exact 10-digit match only, and only when
    // BOTH sides actually have a phone ('' === '' used to leak every
    // no-phone request to every no-phone account).
    $myPhone = substr(preg_replace('/\D/', '', (string)($su['phone'] ?? '')), -10);
    $mine = array_values(array_filter($db['serviceRequests'], function ($r) use ($su, $myPhone) {
      if (($r['userId'] ?? '') === $su['id']) return true;
      if ($myPhone === '') return false;
      $rPhone = substr(preg_replace('/\D/', '', (string)($r['phone'] ?? '')), -10);
      return $rPhone !== '' && $rPhone === $myPhone;
    }));
    jout(200, ['requests' => array_reverse($mine)]);
  }
  if (preg_match('#^services/([\w-]+)/status$#', $route, $mS)) {
    // v84 — state changes never happen on GET (a shared link / prefetch
    // could otherwise advance a care request's workflow).
    if ($method !== 'PUT') { header('Allow: PUT'); jout(405, ['error' => 'Method not allowed']); }
    need_admin($db);
    $b = body_json();
    foreach ($db['serviceRequests'] as $si => $sr) if ($sr['id'] === $mS[1]) {
      $st = trim(substr((string)($b['status'] ?? ''), 0, 30));
      // v82 — fixed workflow vocabulary; blocks stored markup even from an admin session
      if ($st !== '' && !in_array($st, ['new','contacted','quoted','won','closed','Confirmed','Picked up','At karigar','Ready','Delivered'], true))
        jout(400, ['error' => 'Unknown service status']);
      if ($st) { $db['serviceRequests'][$si]['status'] = $st; $db['serviceRequests'][$si]['history'][] = ['s' => $st, 't' => now_iso()]; }
      db_save($DB_FILE, $db); jout(200, ['ok' => true, 'request' => $db['serviceRequests'][$si]]);
    }
    jout(404, ['error' => 'Request not found']);
  }
  if ($route === 'services' && $method === 'GET') { need_admin($db); jout(200, ['requests' => array_reverse($db['serviceRequests'])]); }
  if ($route === 'ev' && $method === 'POST') {
    pub_rate($db, $DB_FILE, 'ev', 240);
    $b = body_json();
    $ev = (string)($b['ev'] ?? '');
    if (in_array($ev, ['view', 'cart', 'checkout'], true)) {
      $db['events'][] = ['t' => now_iso(), 'ev' => $ev, 'p' => substr((string)($b['p'] ?? ''), 0, 60)];
      if (count($db['events']) > 5000) $db['events'] = array_slice($db['events'], -5000);
      db_save($DB_FILE, $db);
    }
    jout(200, ['ok' => true]);
  }
  if ($route === 'carts/abandon' && $method === 'POST') {
    pub_rate($db, $DB_FILE, 'cart', 10);
    $b = body_json();
    $items = array_slice(array_map(fn($i) => ['n' => substr((string)($i['n'] ?? ''), 0, 60), 'q' => max(1, (int)($i['q'] ?? 1))], (array)($b['items'] ?? [])), 0, 12);
    if (!$items) jout(400, ['error' => 'empty cart']);
    $acPhone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);   // v84 — valid mobiles only
    $acRec = ['id' => uid('ac'), 'items' => $items,
              'total' => max(0, min(1000000000, (float)($b['total'] ?? 0))),
              'phone' => preg_match('/^[6-9]\d{9}$/', $acPhone) ? $acPhone : '', 'at' => now_iso()];
    $db['carts'][] = $acRec;
    if (count($db['carts']) > 200) $db['carts'] = array_slice($db['carts'], -200);
    if ($acRec['phone'] !== '') shv_billing_emit_lead($db, 'abandoned_cart', $acRec);
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }
  if ($route === 'admin/carts' && $method === 'GET') {
    need_admin($db);
    jout(200, ['carts' => array_reverse(array_slice($db['carts'] ?? [], -30))]);
  }
  if ($route === 'admin/order-meta' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    foreach ($db['orders'] as $i => $ord) if (($ord['id'] ?? '') === (string)($b['orderId'] ?? '')) {
      foreach (['huid', 'courier', 'awb', 'insuredValue', 'ewaybill', 'dispatchNote', 'actualWeightG', 'weightNote'] as $k)
        if (isset($b[$k])) $db['orders'][$i][$k] = substr((string)$b[$k], 0, 120);
      db_save($DB_FILE, $db); jout(200, ['ok' => true]);
    }
    jout(404, ['error' => 'Order not found']);
  }

  /* ══════════════════════════════════════════════════════════════════════
     v176 · PURGE THE FAILED-PAYMENT TEST ORDERS

     Owner's report: "when i was deploying the payment gateway integration I
     was trying sales without actually paying and its showing in sales in my
     dashboard … first Delete all the sales data, don't touch b2b and b2c
     customers."

     A failed / dropped / abandoned Cashfree attempt never marks the order
     Failed — it just leaves the row sitting at paymentStatus 'Awaiting
     payment', and the dashboard used to count it as a sale at full total.
     This endpoint removes those rows.

     SAFETY, in the order it matters:
       1. Admin token required (need_admin).
       2. A timestamped backup of the FULL db.json is written to data/
          (web-denied by .htaccess) BEFORE anything is removed. The purge
          is fully reversible by restoring that file.
       3. Only db['orders'] is ever touched. users (B2B + B2C customers),
          partners, products, settlements, reviews, coupons, catalogs and
          every other collection are byte-identical afterwards.
       4. The default scope 'unpaid' removes ONLY orders where no money was
          ever received — Paid, Partially paid and Pending (COD) orders are
          never touched, because that money is real.
       5. GET = a dry-run preview (nothing is written). POST = the real
          delete, and only with the exact confirmation phrase.

     Returns a per-reason breakdown so the owner can see exactly what went.
     ══════════════════════════════════════════════════════════════════════ */
  if (($route === 'admin/purge-unpaid' && $method === 'GET')
      || ($route === 'admin/purge-unpaid' && $method === 'POST')) {
    $adminUser = need_admin($db);
    $b = $method === 'POST' ? body_json() : [];
    /* v177 — the preview is scope-honest. v176 read the scope only from the
       POST body, so the GET preview (the UI calls it with ?scope=) ALWAYS
       answered 'unpaid': with "every order" selected the owner saw a partial
       preview, the short phrase and no all-sales warning, and the button that
       followed would delete less than the dropdown promised. GET now reads
       the query string, POST the body, and both validate to the two scopes. */
    $scopeRaw = $method === 'POST' ? ($b['scope'] ?? 'unpaid') : ($_GET['scope'] ?? 'unpaid');
    $scope = (string)$scopeRaw === 'all' ? 'all' : 'unpaid';
    // 'unpaid' needs a short phrase; 'all' (which also removes paid orders)
    // needs a longer one so a stray click can never wipe real sales.
    $needPhrase = $scope === 'all' ? 'DELETE ALL SALES' : 'DELETE UNPAID';
    $confirmed  = hash_equals($needPhrase, strtoupper(trim((string)($b['confirm'] ?? ''))));

    $all = is_array($db['orders'] ?? null) ? $db['orders'] : [];
    $doomed = [];
    foreach ($all as $i => $o) {
      if (!is_array($o)) continue;
      if ($scope === 'all') { $doomed[$i] = $o; continue; }
      // v176 — an order survives unless its payment genuinely never completed
      if (order_is_unpaid_attempt($o)) $doomed[$i] = $o;
    }

    $sample = [];
    $byStatus = [];
    $byMethod = [];
    $value = 0;
    foreach ($doomed as $o) {
      $value += (int)($o['total'] ?? 0);
      $ps = (string)($o['paymentStatus'] ?? '—');
      $byStatus[$ps] = ($byStatus[$ps] ?? 0) + 1;
      $pm = (string)($o['paymentMethod'] ?? '—');
      $byMethod[$pm] = ($byMethod[$pm] ?? 0) + 1;
      if (count($sample) < 25) $sample[] = [
        'id' => (string)($o['id'] ?? ''), 'at' => (string)($o['createdAt'] ?? ''),
        'total' => (int)($o['total'] ?? 0), 'status' => (string)($o['status'] ?? ''),
        'paymentStatus' => $ps, 'paymentMethod' => $pm,
        /* v177 — a legacy row whose `address` is a scalar used to raise a
           PHP 8 TypeError here and 500 the whole preview. */
        'name' => is_array($o['address'] ?? null) ? (string)($o['address']['name'] ?? '') : (string)($o['userName'] ?? '')];
    }
    $keep = count($all) - count($doomed);
    $preview = [
      'scope' => $scope, 'needsPhrase' => $needPhrase, 'confirmed' => $confirmed,
      'totalOrders' => count($all), 'wouldDelete' => count($doomed), 'wouldKeep' => $keep,
      'valueRemoved' => $value, 'byPaymentStatus' => $byStatus, 'byMethod' => $byMethod,
      'sample' => $sample,
    ];
    if ($method === 'GET') { jout(200, ['ok' => true, 'preview' => true] + $preview); }
    if (!$confirmed) jout(400, ['error' => 'Type the confirmation phrase ' . $needPhrase . ' to run the delete.',
                                'needsPhrase' => $needPhrase] + $preview);
    if (count($doomed) === 0) jout(200, ['ok' => true, 'deleted' => 0, 'kept' => count($all),
      'note' => 'Nothing to remove — every order on the shop has money behind it.'] + $preview);

    /* 1) BACKUP FIRST — full database, timestamped, inside web-denied data/ */
    $bkDir = __DIR__ . '/data/backups';
    if (!is_dir($bkDir)) @mkdir($bkDir, 0755, true);
    $bkName = 'db-before-purge-' . date('Ymd-His') . '.json';
    $bkPath = $bkDir . '/' . $bkName;
    /* v177 — two purges inside the same second used to collide on the name
       and the second backup would silently overwrite the first — deleting
       through a backup that no longer exists. Make the name unique BEFORE
       writing, so every purge keeps its own snapshot. */
    for ($bkN = 2; file_exists($bkPath); $bkN++) {
      $bkName = 'db-before-purge-' . date('Ymd-His') . '-' . $bkN . '.json';
      $bkPath = $bkDir . '/' . $bkName;
    }
    /* v177 — v176 passed two json_encode() flags that do not exist in PHP
       (a typo of the UNESCAPED pair): every confirmed purge threw
       "Undefined constant" and 500'd AFTER the owner typed the phrase, so
       the delete could never run and the backup never happened. db_save()
       itself uses the real flags; the backup does too. */
    $bkJson = json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($bkJson === false || @file_put_contents($bkPath, $bkJson, LOCK_EX) === false)
      jout(500, ['error' => 'Could not write the safety backup — nothing was deleted. Check that data/ is writable (755).']);
    @chmod($bkPath, 0644);
    // keep the last 10 purge backups so the folder can never grow unbounded
    $oldBks = glob($bkDir . '/db-before-purge-*.json') ?: [];
    if (count($oldBks) > 10) {
      sort($oldBks);   // oldest first (timestamped names)
      foreach (array_slice($oldBks, 0, count($oldBks) - 10) as $f) @unlink($f);
    }

    /* 2) DELETE — db['orders'] only, rebuilt by index so nothing else shifts */
    $removed = [];
    foreach (array_reverse(array_keys($doomed), true) as $i) {
      $removed[] = ['id' => (string)($all[$i]['id'] ?? ''), 'total' => (int)($all[$i]['total'] ?? 0),
                    'paymentStatus' => (string)($all[$i]['paymentStatus'] ?? '')];
      array_splice($db['orders'], (int)$i, 1);
    }
    $db['orders'] = array_values($db['orders']);
    /* v177 — the admin identity comes from need_admin() above, which already
       validated it; re-reading req_user() mid-route could warn if the bearer
       token expired inside this very request. */
    audit_log($db, 'sales.purge-unpaid', [
      'scope' => $scope, 'deleted' => count($removed), 'kept' => count($db['orders']),
      'valueRemoved' => $value, 'backup' => 'data/backups/' . $bkName,
      'by' => (string)($adminUser['name'] ?? 'admin')]);
    db_save($DB_FILE, $db);
    /* v177 — the success note tells the truth about what survived. The v176
       wording claimed "every paid order was untouched" even for a scope=all
       reset, in which the paid orders were exactly what went. */
    $survivors = $scope === 'all'
      ? 'The order book was reset, paid and COD orders included. B2B and B2C customers, partners, products, reviews and coupons were untouched.'
      : 'B2B and B2C customers, partners, products, reviews, coupons and every paid, partially-paid, COD and refunded order were untouched.';
    jout(200, ['ok' => true, 'deleted' => count($removed), 'kept' => count($db['orders']),
      'valueRemoved' => $value, 'byPaymentStatus' => $byStatus, 'byMethod' => $byMethod,
      'backup' => 'data/backups/' . $bkName, 'removed' => array_reverse($removed),
      'note' => 'Deleted ' . count($removed) . ' order' . (count($removed) === 1 ? '' : 's')
        . ' worth ₹' . number_format($value) . '. ' . $survivors
        . ' A full backup is saved at data/backups/' . $bkName . '.']);
  }
  if ($route === 'admin/gold-purchases' && $method === 'GET') {
    need_admin($db);
    jout(200, ['purchases' => array_reverse($db['goldPurchases'] ?? [])]);
  }
  if ($route === 'admin/gold-purchases' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $wt = (float)($b['weightG'] ?? 0);
    if ($wt <= 0 || $wt > 1000000 || !is_finite($wt)) jout(400, ['error' => 'Enter a valid weight in grams']);
    $rate = (float)($b['ratePerG'] ?? 0);
    if ($rate <= 0 || $rate > 1000000 || !is_finite($rate)) jout(400, ['error' => 'Enter the rate per gram paid']);
    $ded = max(0, min($wt * $rate, (float)($b['deductions'] ?? 0)));   // v82 — never a negative/overflowing payout
    $rec = [
      'id' => uid('gp'), 'createdAt' => now_iso(),
      'sellerName' => substr(trim((string)($b['sellerName'] ?? '')), 0, 120),
      'sellerPhone' => substr(preg_replace('/\D/', '', (string)($b['sellerPhone'] ?? '')), -10),
      'idDoc' => substr(trim((string)($b['idDoc'] ?? '')), 0, 60),
      'weightG' => round($wt, 3), 'purity' => in_array($b['purity'] ?? '', ['24K','22K','18K','14K','925','other'], true) ? $b['purity'] : '22K',
      'ratePerG' => round($rate, 2), 'deductions' => round($ded),
      'amount' => (int)round($wt * $rate - $ded),
      'settledAs' => in_array($b['settledAs'] ?? '', ['cash','bank','exchange','credit'], true) ? $b['settledAs'] : 'cash',
      'note' => substr(trim((string)($b['note'] ?? '')), 0, 300),
    ];
    if ($rec['sellerName'] === '') jout(400, ['error' => 'Seller name required for the register']);
    $db['goldPurchases'][] = $rec;
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'purchase' => $rec]);
  }

  if ($route === 'admin/rate-alerts' && $method === 'GET') {
    need_admin($db);
    $alerts = array_reverse($db['rateAlerts'] ?? []);
    $live = current_rates($db);
    // tag alerts whose target has been reached so the counter can act today
    foreach ($alerts as &$a) {
      $cur = (float)($live[$a['metal'] ?? 'gold22'] ?? 0);
      $a['currentRate'] = $cur;
      $a['reached'] = $cur > 0 && (float)($a['target'] ?? 0) >= $cur ? 1 : 0;
    }
    unset($a);
    jout(200, ['alerts' => array_slice($alerts, 0, 300)]);
  }

  /* ════════ v59 · karigar (craftsman) job-work book ════════
     Metal issued by weight/purity is reconciled on return: wastage is
     agreed up front and the job charge + advances are tracked as a ledger. */
  if ($route === 'admin/karigars' && $method === 'GET') {
    need_admin($db);
    jout(200, ['karigars' => $db['karigars'], 'jobs' => array_reverse($db['jobWork'])]);
  }
  if ($route === 'admin/karigars' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $name = trim((string)($b['name'] ?? ''));
    if ($name === '') jout(400, ['error' => 'Karigar name required']);
    $rec = ['id' => uid('kg'), 'name' => substr($name, 0, 120),
            'phone' => substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10),
            'speciality' => substr(trim((string)($b['speciality'] ?? '')), 0, 120),
            'note' => substr(trim((string)($b['note'] ?? '')), 0, 300), 'createdAt' => now_iso()];
    $db['karigars'][] = $rec; db_save($DB_FILE, $db); jout(200, ['ok' => true, 'karigar' => $rec]);
  }
  if ($route === 'admin/job-work' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    if (empty($b['karigarId'])) jout(400, ['error' => 'Pick the karigar']);
    $kg = null; foreach ($db['karigars'] as $k) if ($k['id'] === $b['karigarId']) $kg = $k;
    if (!$kg) jout(400, ['error' => 'Karigar not found']);
    $wt = (float)($b['weightOut'] ?? 0);
    if ($wt <= 0 || $wt > 1000000 || !is_finite($wt)) jout(400, ['error' => 'Enter metal weight issued (g)']);
    // v84 — bounded money/percent inputs (a typo used to land ₹1e300 in the ledger)
    $wp = (float)($b['wastagePct'] ?? 8);
    if (!is_finite($wp) || $wp < 0 || $wp > 100) jout(400, ['error' => 'Wastage % must be between 0 and 100']);
    $jc = (int)round((float)($b['jobCharge'] ?? 0));
    if ($jc < 0 || $jc > 100000000) jout(400, ['error' => 'Job charge out of range']);
    $adv = (int)round((float)($b['advance'] ?? 0));
    if ($adv < 0 || $adv > 100000000) jout(400, ['error' => 'Advance out of range']);
    $due = substr((string)($b['dueDate'] ?? ''), 0, 10);
    if ($due !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) jout(400, ['error' => 'Invalid due date']);
    $rec = ['id' => uid('jw'), 'karigarId' => $b['karigarId'], 'karigarName' => $kg['name'],
      'itemDesc' => substr(trim((string)($b['itemDesc'] ?? 'Job work')), 0, 200),
      'orderId' => substr(trim((string)($b['orderId'] ?? '')), 0, 24),
      'weightOut' => round($wt, 3), 'purity' => in_array($b['purity'] ?? '', ['24K', '22K', '18K', '14K', '925'], true) ? $b['purity'] : '22K',
      'wastagePct' => round($wp, 2),
      'jobCharge' => $jc,
      'advance' => $adv,
      'dueDate' => $due,
      'note' => substr(trim((string)($b['note'] ?? '')), 0, 300),
      'weightBack' => null, 'status' => 'with karigar',
      'createdAt' => now_iso(), 'history' => [['s' => 'Metal issued', 't' => now_iso()]]];
    $db['jobWork'][] = $rec;
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'job' => $rec]);
  }
  if (preg_match('#^admin/job-work/([\w-]+)$#', $route, $mJW) && $method === 'PUT') {
    need_admin($db);
    $b = body_json();
    foreach ($db['jobWork'] as $ji => $j) if ($j['id'] === $mJW[1]) {
      if (isset($b['weightBack'])) {
        $wb = (float)$b['weightBack'];
        if (!is_finite($wb) || $wb < 0 || $wb > 1000000) jout(400, ['error' => 'Returned weight out of range']);
        if ($wb > 0) $db['jobWork'][$ji]['weightBack'] = round($wb, 3);
      }
      if (!empty($b['status'])) {
        $jst = substr(trim((string)$b['status']), 0, 30);
        if (!preg_match('/^[A-Za-z0-9 &\-\.\/]{1,30}$/', $jst)) jout(400, ['error' => 'Invalid status']);
        $db['jobWork'][$ji]['status'] = $jst; $db['jobWork'][$ji]['history'][] = ['s' => $jst, 't' => now_iso()];
      }
      if (isset($b['extraCharge'])) {
        $ec = (int)round((float)$b['extraCharge']);
        if ($ec < -100000000 || $ec > 100000000) jout(400, ['error' => 'Extra charge out of range']);
        $db['jobWork'][$ji]['extraCharge'] = $ec;
      }
      if (isset($b['paid'])) {
        $pd = (int)round((float)$b['paid']);
        if (!is_finite((float)$b['paid']) || $pd < -100000000 || $pd > 100000000) jout(400, ['error' => 'Payment out of range']);
        $db['jobWork'][$ji]['advance'] = (int)($db['jobWork'][$ji]['advance'] ?? 0) + $pd;
        $db['jobWork'][$ji]['history'][] = ['s' => 'Paid ₹' . $pd, 't' => now_iso()];
      }
      db_save($DB_FILE, $db); jout(200, ['ok' => true, 'job' => $db['jobWork'][$ji]]);
    }
    jout(404, ['error' => 'Job not found']);
  }

  /* ════════ v59 · daily cash book + day-close ════════ */
  if ($route === 'admin/cashbook' && $method === 'GET') {
    need_admin($db);
    $day = substr((string)($_GET['date'] ?? date('Y-m-d')), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) jout(400, ['error' => 'Invalid date']);
    $rows = array_values(array_filter($db['cashbook'], fn($r) => substr((string)($r['at'] ?? ''), 0, 10) === $day));
    // system-derived figures: money that came IN the shop on $day, old-gold out
    /* v176 — same defect as admin/stats: this summed every non-cancelled
       order's total into the day's sales, so a failed Cashfree test attempt
       appeared as money taken.
       v177 — go one step further and count on the day the money actually
       arrived, from the order's own payment ledger (v60: every accepted
       payment is a row with `at` + `status`):
         · online / WhatsApp / UPI rows count on their receipt day
           (`approvedAt` for a proof the owner confirms a day later, else `at`);
         · COD counts when the cash is in hand — the day its ledger row was
           written (marking a COD order Paid stamps the row), never before.
           v176 filtered on the ORDER's creation day with money_received()
           excluding COD, so the COD tile read ₹0 even on the day the cash
           was collected;
         · legacy pre-ledger rows (money recorded only as amountPaid) fall
           back to paidAt, then createdAt;
         · Cancelled orders are excluded, as before.
       No order is counted twice: a row is either ledger-backed or legacy. */
    $orderSales = 0; $onlineSales = 0; $codSales = 0; $waSales = 0;
    foreach ($db['orders'] as $o) {
      if (!is_array($o)) continue;
      if (($o['status'] ?? '') === 'Cancelled') continue;
      $method = (string)($o['paymentMethod'] ?? '');
      $addBucket = function (int $amt) use (&$orderSales, &$onlineSales, &$codSales, &$waSales, $method): void {
        if ($amt <= 0) return;
        $orderSales += $amt;
        if ($method === 'COD') $codSales += $amt;
        elseif ($method === 'WhatsApp') $waSales += $amt;
        else $onlineSales += $amt;
      };
      $ledger = is_array($o['payments'] ?? null) ? $o['payments'] : [];
      if ($ledger) {
        foreach ($ledger as $p) {
          if (!is_array($p) || ($p['status'] ?? '') !== 'approved') continue;
          $d = substr((string)($p['approvedAt'] ?? $p['at'] ?? ''), 0, 10);
          if ($d !== $day) continue;
          $addBucket((int)($p['amount'] ?? 0));
        }
      } else {
        $d = substr((string)($o['paidAt'] ?? $o['createdAt'] ?? ''), 0, 10);
        if ($d !== $day) continue;
        $addBucket(min((int)($o['amountPaid'] ?? 0), (int)($o['total'] ?? 0)));
      }
    }
    $goldPaid = 0;
    foreach ($db['goldPurchases'] as $g) if (substr((string)($g['createdAt'] ?? ''), 0, 10) === $day) $goldPaid += (int)$g['amount'];
    jout(200, ['date' => $day, 'rows' => array_reverse($rows),
      'orderSales' => $orderSales, 'onlineSales' => $onlineSales, 'codSales' => $codSales, 'waSales' => $waSales,
      'oldGoldOut' => $goldPaid]);
  }
  if ($route === 'admin/cashbook' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $amt = round((float)($b['amount'] ?? 0), 2);
    if ($amt <= 0 || !is_finite($amt) || $amt > 1e9) jout(400, ['error' => 'Enter a valid amount']);
    $head = substr(trim((string)($b['head'] ?? '')), 0, 120);
    if ($head === '') jout(400, ['error' => 'Enter a note (head)']);
    $cbAt = now_iso();   // v84 — back-date allowed, but only as a real timestamp
    if (!empty($b['at'])) {
      $cbAtRaw = substr(trim((string)$b['at']), 0, 19);
      if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?)?$/', $cbAtRaw)) $cbAt = $cbAtRaw;
      else jout(400, ['error' => 'Entry time must be YYYY-MM-DD']);
    }
    $rec = ['id' => uid('cb'), 'kind' => in_array($b['kind'] ?? '', ['in', 'out'], true) ? $b['kind'] : 'out',
      'head' => $head, 'amount' => $amt,
      'mode' => in_array($b['mode'] ?? '', ['cash', 'upi', 'bank'], true) ? $b['mode'] : 'cash',
      'at' => $cbAt,
      'by' => req_user($db)['name'] ?? ''];
    $db['cashbook'][] = $rec;
    if (count($db['cashbook']) > 5000) $db['cashbook'] = array_slice($db['cashbook'], -5000);
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'row' => $rec]);
  }
  if ($route === 'admin/cashbook/day-close' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $day = substr((string)($b['date'] ?? date('Y-m-d')), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) jout(400, ['error' => 'Invalid date']);
    $openCash = (float)($b['openingCash'] ?? 0); $closeCash = (float)($b['closingCash'] ?? 0);   // v84
    if (!is_finite($openCash) || !is_finite($closeCash) || $openCash < 0 || $closeCash < 0 || $openCash > 1e12 || $closeCash > 1e12)
      jout(400, ['error' => 'Cash counts must be between ₹0 and ₹100 crore']);
    $close = ['day' => $day, 'openingCash' => $openCash, 'closingCash' => $closeCash,
              'note' => substr((string)($b['note'] ?? ''), 0, 400), 'at' => now_iso(), 'by' => req_user($db)['name'] ?? ''];
    $found = false;
    foreach ($db['cashbook'] as $ci => $r) if (($r['kind'] ?? '') === 'day-close' && substr((string)($r['at'] ?? ''), 0, 10) === $day) { $db['cashbook'][$ci] = ['id' => $r['id'], 'kind' => 'day-close'] + $close; $found = true; }
    if (!$found) $db['cashbook'][] = ['id' => uid('cb'), 'kind' => 'day-close'] + $close;
    audit_log($db, 'cashbook.day-closed', ['day' => $day]);
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }

  /* ════════════════════════════════════════════════════════════════
     v60 · refunds / exchanges / COD confirmation
     ════════════════════════════════════════════════════════════════ */
  $find_order_for_routes = function (string $id) use ($db) {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Login required']);
    foreach ($db['orders'] as $idx => $o) if (($o['id'] ?? '') === $id) {
      if ($o['userId'] !== $u['id'] && ($u['role'] ?? '') !== 'admin') jout(403, ['error' => 'Not your order']);
      return [$idx, $o, $u];
    }
    jout(404, ['error' => 'Order not found']);
  };
  if (preg_match('#^orders/([\w-]+)/cod-confirm$#', $route, $mCC) && $method === 'POST') {
    [$idx, $ccO] = $find_order_for_routes($mCC[1]);
    // v84 — the COD promise is meaningless (and misleading in the cashbook)
    // for an online-paid or cancelled order.
    if (($ccO['paymentMethod'] ?? '') !== 'COD') jout(400, ['error' => 'This order is not cash-on-delivery.']);
    if (($ccO['status'] ?? '') === 'Cancelled') jout(400, ['error' => 'This order was cancelled.']);
    $db['orders'][$idx]['codConfirmed'] = true;
    $db['orders'][$idx]['codConfirmedAt'] = now_iso();
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'order' => shv_public_order($db['orders'][$idx])]);
  }
  if (preg_match('#^orders/([\w-]+)/refund-request$#', $route, $mRR) && $method === 'POST') {
    $b = body_json();
    [$idx, $o] = $find_order_for_routes($mRR[1]);
    $kind = in_array($b['kind'] ?? 'refund', ['refund', 'exchange'], true) ? $b['kind'] : 'refund';
    if (empty($b['reason'])) jout(400, ['error' => 'Tell us the reason in a line']);
    foreach ($db['refundRequests'] ?? [] as $rr) if (($rr['orderId'] ?? '') === $o['id'] && in_array($rr['status'] ?? '', ['requested', 'approved'], true))
      jout(400, ['error' => 'A request for this order is already open — the shop will respond shortly.']);
    $rec = ['id' => uid('rf'), 'orderId' => $o['id'], 'userId' => $o['userId'], 'userName' => $o['userName'],
      'kind' => $kind, 'reason' => substr((string)$b['reason'], 0, 400),
      'items' => array_slice((array)($b['items'] ?? []), 0, 20),
      'status' => 'requested', 'createdAt' => now_iso(), 'history' => [['s' => 'Requested', 't' => now_iso()]]];
    $db['refundRequests'][] = $rec;
    audit_log($db, 'refund.requested', ['order' => $o['id'], 'kind' => $kind]);
    db_save($DB_FILE, $db); jout(200, ['ok' => true, 'request' => $rec]);
  }
  if ($route === 'refunds/mine' && $method === 'GET') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    jout(200, ['requests' => array_reverse(array_values(array_filter($db['refundRequests'], fn($r) => $r['userId'] === $u['id'])))]);
  }
  if ($route === 'admin/refunds' && $method === 'GET') {
    need_admin($db);
    jout(200, ['requests' => array_reverse($db['refundRequests']), 'orders' => $db['orders']]);
  }
  if (preg_match('#^admin/refund/([\w-]+)$#', $route, $mRD) && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    foreach ($db['refundRequests'] as $ri => $r) if ($r['id'] === $mRD[1]) {
      $decision = in_array($b['decision'] ?? '', ['approve', 'reject'], true) ? $b['decision'] : 'reject';
      $db['refundRequests'][$ri]['status'] = $decision === 'approve' ? ($r['kind'] === 'exchange' ? 'exchanged' : 'refunded') : 'rejected';
      $db['refundRequests'][$ri]['note'] = substr((string)($b['note'] ?? ''), 0, 300);
      $db['refundRequests'][$ri]['decidedAt'] = now_iso();
      $db['refundRequests'][$ri]['history'][] = ['s' => ucfirst($db['refundRequests'][$ri]['status']), 't' => now_iso()];
      if ($decision === 'approve') {
        $amt = (int)round((float)($b['amount'] ?? 0));
        $mode = in_array($b['mode'] ?? '', ['cash', 'upi', 'bank', 'exchange'], true) ? $b['mode'] : 'upi';
        foreach ($db['orders'] as $oi => $oo) if ($oo['id'] === $r['orderId']) {
          if ($r['kind'] === 'refund') {
            $db['orders'][$oi]['paymentStatus'] = 'Refunded';
            $cnSeq = (int)($db['settings']['creditNoteSeq'] ?? 0) + 1;
            $db['settings']['creditNoteSeq'] = $cnSeq;
            $cnNo = 'CN/' . date('y') . '/' . str_pad((string)$cnSeq, 4, '0', STR_PAD_LEFT);
            $db['orders'][$oi]['creditNote'] = $cnNo;
            // default the refunded amount to whatever was actually paid
            $paidCap = (int)($oo['amountPaid'] ?? 0);
            if ($amt <= 0) $amt = $paidCap;
            // v82 — never refund beyond order value; v84 — a CASH refund can
            // never exceed money actually received (a COD order that was
            // never paid must not generate a cashbook outflow).
            $amt = max(0, min((int)($oo['total'] ?? 0), $amt));
            if ($mode !== 'exchange' && $amt > $paidCap) $amt = $paidCap;
            $db['refundRequests'][$ri]['amount'] = $amt; $db['refundRequests'][$ri]['mode'] = $mode; $db['refundRequests'][$ri]['creditNote'] = $cnNo;
            if ($amt > 0 && $mode !== 'exchange') {
              $db['cashbook'][] = ['id' => uid('cb'), 'kind' => 'out', 'head' => 'Refund ' . $oo['id'] . ' (' . $cnNo . ')',
                'amount' => $amt, 'mode' => $mode, 'at' => now_iso(), 'by' => req_user($db)['name'] ?? ''];
              if (count($db['cashbook']) > 5000) $db['cashbook'] = array_slice($db['cashbook'], -5000);
            }
          } else {
            $db['orders'][$oi]['exchangedAt'] = now_iso();
          }
        }
      }
      audit_log($db, 'refund.' . $decision, ['request' => $r['id'], 'order' => $r['orderId']]);
      db_save($DB_FILE, $db); jout(200, ['ok' => true, 'request' => $db['refundRequests'][$ri]]);
    }
    jout(404, ['error' => 'Request not found']);
  }

  /* ════════════════════════════════════════════════════════════════
     v60 · reviews with photos, verified-purchase badge, owner replies
     ════════════════════════════════════════════════════════════════ */
  if ($route === 'reviews/photo' && $method === 'POST') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Login required']);
    rate_block($db, 'review-ip', client_ip(), 40, 3600);
    rate_block($db, 'review-u', $u['id'] ?? '?', 20, 3600);
    $pid = (string)($_POST['productId'] ?? '');
    $text = trim((string)($_POST['text'] ?? ''));
    if ($pid === '' || $text === '') jout(400, ['error' => 'productId & text required']);
    if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $pid)) jout(400, ['error' => 'Invalid product.']);
    $prodExists = array_key_exists($pid, campaign_studs_catalog()); foreach ($db['products'] as $pe) if (($pe['id'] ?? '') === $pid) { $prodExists = true; break; }
    if (!$prodExists) jout(404, ['error' => 'Product not found.']);
    $photos = [];
    if (!empty($_FILES['photos'])) {
      if (!is_dir(__DIR__ . '/uploads/reviews')) @mkdir(__DIR__ . '/uploads/reviews', 0755, true);
      $files = is_array($_FILES['photos']['name']) ? $_FILES['photos'] : ['name' => [$_FILES['photos']['name']], 'tmp_name' => [$_FILES['photos']['tmp_name']], 'error' => [$_FILES['photos']['error']], 'size' => [$_FILES['photos']['size']]];
      foreach ($files['name'] as $fi => $fname) {
        if (($files['error'][$fi] ?? 1) !== UPLOAD_ERR_OK) continue;
        if (($files['size'][$fi] ?? 0) > 6291456) continue;
        $ext = strtolower(pathinfo((string)$fname, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) $ext = 'jpg';
        $head = (string)@file_get_contents($files['tmp_name'][$fi], false, null, 0, 12);
        $isImage = substr($head, 0, 3) === "\xFF\xD8\xFF" || substr($head, 0, 8) === "\x89PNG\r\n\x1a\n" || (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP');
        if (!$isImage) continue;
        $nm = 'rv_' . bin2hex(random_bytes(5)) . '.' . $ext;
        if (@move_uploaded_file($files['tmp_name'][$fi], __DIR__ . '/uploads/reviews/' . $nm)) $photos[] = '/uploads/reviews/' . $nm;
        if (count($photos) >= 3) break;
      }
    }
    // verified purchase: any non-cancelled order containing this product
    $verified = false;
    foreach ($db['orders'] as $oo) {
      if ($oo['userId'] !== $u['id'] || ($oo['status'] ?? '') === 'Cancelled') continue;
      foreach (($oo['items'] ?? []) as $it) if (($it['productId'] ?? '') === $pid) { $verified = true; break 2; }
    }
    $rv = ['id' => uid('rv'), 'productId' => $pid, 'userId' => $u['id'], 'userName' => $u['name'],
      'verified' => $verified, 'photos' => $photos,
      'rating' => clampn((int)($_POST['rating'] ?? 5), 1, 5), 'text' => cut500($text), 'createdAt' => now_iso()];
    // Replace (not stack) this customer's earlier review of the same product.
    $replaced = false;
    foreach ($db['reviews'] as $ri => $ro) if (($ro['userId'] ?? '') === $u['id'] && ($ro['productId'] ?? '') === $pid) {
      $rv['id'] = $ro['id']; $rv['createdAt'] = $ro['createdAt'] ?? now_iso();
      $rv['photos'] = $photos ?: ($ro['photos'] ?? []); $rv['verified'] = $verified || ($ro['verified'] ?? false);
      $db['reviews'][$ri] = $rv; $replaced = true; break;
    }
    if (!$replaced) $db['reviews'][] = $rv;
    foreach ($db['products'] as &$pr) if ($pr['id'] === $pid) {
      $rs = array_values(array_filter($db['reviews'], fn($x) => $x['productId'] === $pr['id']));
      $pr['rating'] = round(array_sum(array_column($rs, 'rating')) / max(1, count($rs)), 1);
      $pr['reviews'] = count($rs);
    }
    unset($pr);
    db_save($DB_FILE, $db); jout(200, $rv);
  }
  if (preg_match('#^admin/reviews/([\w-]+)/reply$#', $route, $mRV) && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    foreach ($db['reviews'] as $ri => $rv) if ($rv['id'] === $mRV[1]) {
      $db['reviews'][$ri]['reply'] = substr((string)($b['reply'] ?? ''), 0, 600);
      $db['reviews'][$ri]['replyAt'] = now_iso();
      db_save($DB_FILE, $db); jout(200, ['ok' => true, 'review' => $db['reviews'][$ri]]);
    }
    jout(404, ['error' => 'Review not found']);
  }
  if ($route === 'admin/review-asks' && $method === 'GET') {
    need_admin($db);
    $cut = time() - 6 * 86400;   // delivered at least ~6 days ago
    $reviewedPids = [];
    foreach ($db['reviews'] as $rv) $reviewedPids[$rv['userId'] . '|' . $rv['productId']] = true;
    $asks = [];
    foreach ($db['orders'] as $o) {
      if (($o['status'] ?? '') !== 'Delivered') continue;
      if (strtotime((string)($o['createdAt'] ?? 'now')) > $cut) continue;   // needs ~6 days post-delivery
    
      $delivAt = $o['deliveredAt'] ?? '';
      foreach (($o['timeline'] ?? []) as $tl) if (($tl['s'] ?? $tl['status'] ?? '') === 'Delivered') $delivAt = $tl['t'] ?? $tl['at'] ?? $delivAt;
      $delivered = strtotime((string)$delivAt);
      if ($delivered === false || $delivered > $cut) continue;
      foreach (($o['items'] ?? []) as $it) {
        if (empty($reviewedPids[($o['userId'] ?? '') . '|' . ($it['productId'] ?? '')])) {
          $asks[] = ['orderId' => $o['id'], 'userName' => $o['userName'], 'phone' => ($o['address']['phone'] ?? $o['phone'] ?? ''),
            'productId' => $it['productId'], 'name' => $it['name'], 'deliveredAt' => $delivAt];
          $reviewedPids[($o['userId'] ?? '') . '|' . ($it['productId'] ?? '')] = true;
        }
      }
      if (count($asks) >= 40) break;
    }
    jout(200, ['asks' => $asks]);
  }

  if ($route === 'admin/reviews' && $method === 'GET') {
    need_admin($db);
    $pmap = [];
    foreach ($db['products'] as $pr) $pmap[$pr['id']] = $pr['name'] ?? '';
    foreach (campaign_studs_catalog() as $cid => $cp) if (empty($pmap[$cid])) $pmap[$cid] = $cp['name'];
    $rows = array_map(fn($r) => $r + ['productName' => $pmap[$r['productId']] ?? ''], array_reverse($db['reviews'] ?? []));
    jout(200, ['reviews' => $rows]);
  }

  if ($route === 'referrals/stats' && $method === 'GET') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    $code = (string)($u['referralCode'] ?? '');
    $friends = $code === '' ? [] : array_values(array_filter($db['users'], fn($x) => ($x['referredBy'] ?? '') === $code && ($x['id'] ?? '') !== $u['id']));
    $completed = 0; $reward = 0;
    foreach ($friends as $f) {
      $hasOrder = (bool)array_filter($db['orders'], fn($o) => $o['userId'] === $f['id'] && ($o['status'] ?? '') !== 'Cancelled' && ($o['paymentStatus'] ?? '') === 'Paid');
      if ($hasOrder) { $completed++; $reward += (int)($db['settings']['referralReward'] ?? 250); }
    }
    jout(200, ['code' => $code, 'signedUp' => count($friends), 'completed' => $completed,
      'reward' => $reward, 'perFriend' => (int)($db['settings']['referralReward'] ?? 250)]);
  }

  /* ════════════════════════════════════════════════════════════════
     v60 · Swarna Nidhi digital passbook
     ════════════════════════════════════════════════════════════════ */
  if ($route === 'savings' && $method === 'POST') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    $b = body_json();
    foreach ($db['savingsPlans'] as $p) if ($p['userId'] === $u['id'] && $p['status'] === 'active') jout(400, ['error' => 'You already have an active Swarna Nidhi plan. Close or redeem it before starting another.']);
    $amt = (int)round((float)($b['monthlyAmount'] ?? 0));
    if ($amt < 500) jout(400, ['error' => 'Monthly instalment must be at least ₹500']);
    if ($amt > 1000000) jout(400, ['error' => 'Monthly instalment is above the ₹10,00,000 online limit — set this up at the shop.']);
    /* v233 — the plan gets the number the customer will actually quote, and a
       request log so the desk can see what was asked and when. */
    $plan = ['id' => uid('sp'), 'planNo' => savings_next_no($db),
      'userId' => $u['id'], 'userName' => $u['name'], 'phone' => $u['phone'] ?? '',
      'monthlyAmount' => $amt, 'status' => 'active', 'installments' => [], 'requests' => [],
      'startedAt' => now_iso(), 'createdAt' => now_iso()];
    $db['savingsPlans'][] = $plan;
    audit_log($db, 'savings.opened', ['plan' => $plan['planNo'], 'amount' => $amt]);
    shv_billing_emit_lead($db, 'savings_plan', $plan);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'plan' => $plan, 'view' => savings_view($plan, current_rates($db))]);
  }
  if ($route === 'savings/mine' && $method === 'GET') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    $live = current_rates($db);
    $plans = array_values(array_filter($db['savingsPlans'], fn($p) => $p['userId'] === $u['id']));
    $plans = array_map(fn($p) => array_merge($p, savings_view($p, $live)), array_reverse($plans));
    jout(200, ['plans' => $plans]);
  }
  /* v233 — every customer can trace a plan without a login: plan number +
     last 4 digits of the mobile on the plan. Minimised payload, rate-limited
     per connection because a short plan number is guessable by design. */
  if ($route === 'savings/track' && $method === 'POST') {
    rate_block($db, 'savings-track-ip', client_ip(), 30, 3600, 900,
      'Too many plan lookups from this connection — please wait a few minutes.');
    $b = body_json();
    $want = strtoupper((string)preg_replace('/[^A-Za-z0-9-]/', '', (string)($b['plan'] ?? '')));
    $contact = (string)preg_replace('/\D/', '', (string)($b['contact'] ?? ''));
    if (strlen($want) < 5) jout(400, ['error' => 'Enter your plan number (for example SN26-0001).']);
    if (strlen($contact) < 4) jout(400, ['error' => 'Enter the last 4 digits of the mobile number on the plan.']);
    $hit = null;
    foreach (($db['savingsPlans'] ?? []) as $p) {
      $no = savings_plan_no($p);
      if (strcasecmp($no, $want) === 0 || strcasecmp((string)($p['id'] ?? ''), $want) === 0) { $hit = $p; break; }
    }
    if (!$hit) jout(404, ['error' => 'No plan with that number. Check the number printed on your receipt.']);
    $phone = (string)preg_replace('/\D/', '', (string)($hit['phone'] ?? ''));
    if (strlen($phone) < 4 || substr($phone, -4) !== substr($contact, -4)) {
      jout(403, ['error' => 'That mobile number does not match this plan. Ask the store to update it if it changed.']);
    }
    jout(200, ['ok' => true, 'plan' => savings_track_view(savings_view($hit, current_rates($db)),
      (string)($hit['userName'] ?? ''))]);
  }
  /* v233 — a customer can ASK for redemption / refund / transfer; the desk
     still performs it. One pending request at a time, logged forever. */
  if ($route === 'savings/request' && $method === 'POST') {
    $u = req_user($db); if (!$u) jout(401, ['error' => 'Login required']);
    $b = body_json();
    $kind = (string)($b['kind'] ?? '');
    if (!in_array($kind, ['redeem', 'close', 'transfer', 'query'], true))
      jout(400, ['error' => 'Choose what you need: redeem, close, transfer or a question.']);
    $note = mb_substr(trim((string)($b['note'] ?? '')), 0, 300);
    $target = (string)($b['planId'] ?? '');
    $found = -1;
    foreach ($db['savingsPlans'] as $pi => $p) {
      if (($p['userId'] ?? '') !== $u['id']) continue;
      if ($target !== '' && (string)($p['id'] ?? '') !== $target && strcasecmp(savings_plan_no($p), $target) !== 0) continue;
      if (($p['status'] ?? 'active') !== 'active') continue;
      $found = $pi; break;
    }
    if ($found < 0) jout(404, ['error' => 'No active Swarna Nidhi plan to act on.']);
    foreach (($db['savingsPlans'][$found]['requests'] ?? []) as $rq) {
      if ((string)($rq['status'] ?? '') === 'pending')
        jout(400, ['error' => 'You already have a request open on this plan — the desk will call you.']);
    }
    $req = ['id' => uid('sr'), 'kind' => $kind, 'note' => $note, 'at' => now_iso(),
      'by' => 'customer', 'status' => 'pending'];
    $db['savingsPlans'][$found]['requests'][] = $req;
    if (empty($db['savingsPlans'][$found]['planNo']))
      $db['savingsPlans'][$found]['planNo'] = savings_plan_no($db['savingsPlans'][$found]);
    audit_log($db, 'savings.request', ['plan' => savings_plan_no($db['savingsPlans'][$found]), 'kind' => $kind]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'request' => $req,
      'plan' => savings_view($db['savingsPlans'][$found], current_rates($db))]);
  }
  if ($route === 'admin/savings' && $method === 'GET') {
    need_admin($db);
    $live = current_rates($db);
    $plans = array_map(function ($p) use ($live) {
      $v = savings_view($p, $live);
      $out = array_merge($p, $v);
      /* the legacy keys every admin surface already reads */
      $out['paidMonths'] = $v['monthsPaid'];
      $out['contributed'] = $v['contributed'];
      $out['bonus'] = $v['bonus'];
      $out['buyingPower'] = $v['buyingPower'];
      $out['indicativeGrams22'] = $v['indicativeGrams'];
      return $out;
    }, array_reverse($db['savingsPlans']));
    jout(200, ['plans' => $plans, 'seq' => (int)($db['savingsSeq'] ?? 0)]);
  }
  /* v233 — the desk opens a plan for a walk-in member (mobile lookup), so the
     passbook works for the customer who never fills an online form. */
  if ($route === 'admin/savings/open' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    $phone = (string)preg_replace('/\D/', '', (string)($b['phone'] ?? ''));
    $amt = (int)round((float)($b['monthlyAmount'] ?? 0));
    if (strlen($phone) < 10) jout(400, ['error' => 'Enter the customer\'s 10-digit registered mobile.']);
    if ($amt < 500 || $amt > 1000000) jout(400, ['error' => 'Monthly instalment must be between ₹500 and ₹10,00,000.']);
    $target = null;
    foreach (($db['users'] ?? []) as $row) {
      if ((string)preg_replace('/\D/', '', (string)($row['phone'] ?? '')) === $phone) { $target = $row; break; }
    }
    if (!$target) jout(404, ['error' => 'No Shivaa account on that mobile. Ask the customer to sign in once, then open the plan.']);
    foreach (($db['savingsPlans'] ?? []) as $p0) {
      if (($p0['userId'] ?? '') === $target['id'] && ($p0['status'] ?? 'active') === 'active')
        jout(400, ['error' => 'This customer already has an active plan (' . savings_plan_no($p0) . ').']);
    }
    $plan = ['id' => uid('sp'), 'planNo' => savings_next_no($db),
      'userId' => $target['id'], 'userName' => $target['name'] ?? '', 'phone' => $target['phone'] ?? '',
      'monthlyAmount' => $amt, 'status' => 'active', 'installments' => [], 'requests' => [],
      'startedAt' => now_iso(), 'createdAt' => now_iso(), 'openedBy' => req_user($db)['name'] ?? 'desk'];
    $db['savingsPlans'][] = $plan;
    audit_log($db, 'savings.opened-by-desk', ['plan' => $plan['planNo'], 'user' => $target['id'], 'amount' => $amt]);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'plan' => $plan, 'view' => savings_view($plan, current_rates($db))]);
  }
  if (preg_match('#^admin/savings/([\w-]+)/(installment|redeem|close)$#', $route, $mSP) && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    foreach ($db['savingsPlans'] as $pi => $p) if ($p['id'] === $mSP[1]) {
      if ($mSP[2] === 'installment') {
        if ($p['status'] !== 'active') jout(400, ['error' => 'Plan is not active']);
        $amt = (int)round((float)($b['amount'] ?? $p['monthlyAmount']));
        if ($amt <= 0) jout(400, ['error' => 'Enter the instalment amount']);
        if ($amt > 10000000 || !is_finite((float)($b['amount'] ?? $p['monthlyAmount']))) jout(400, ['error' => 'Instalment amount is outside the allowed range (max ₹10,00,000).']);
        $atIso = now_iso();
        if (!empty($b['at'])) {
          $atRaw = substr(trim((string)$b['at']), 0, 19);
          // v84 — back-date is allowed for shop-bookkeeping, but it has to be
          // a real calendar timestamp (never arbitrary stored text).
          if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?)?$/', $atRaw)) $atIso = $atRaw;
          else jout(400, ['error' => 'Installment date must be YYYY-MM-DD']);
        }
        /* v233 — the receipt number is minted with the money, not derived
           later: SN26-0001-03 can be searched by the desk and by the customer,
           and the grams it bought are frozen at this receipt's own rate. */
        $planNo = (string)($db['savingsPlans'][$pi]['planNo'] ?? '');
        if ($planNo === '') {
          $planNo = savings_plan_no($db['savingsPlans'][$pi]);
          $db['savingsPlans'][$pi]['planNo'] = $planNo;
        }
        $seq = count($db['savingsPlans'][$pi]['installments']) + 1;
        $rate22 = (float)(current_rates($db)['gold22'] ?? 0);
        $inst = ['id' => uid('si'), 'receiptNo' => savings_receipt_no($planNo, $seq),
          'amount' => $amt, 'mode' => in_array($b['mode'] ?? '', ['cash', 'upi', 'bank'], true) ? $b['mode'] : 'upi',
          'at' => $atIso,
          'rate22' => $rate22, 'grams' => $rate22 > 0 ? round($amt / $rate22, 4) : 0.0,
          'status' => 'approved', 'by' => req_user($db)['name'] ?? ''];
        $db['savingsPlans'][$pi]['installments'][] = $inst;
        $months = count($db['savingsPlans'][$pi]['installments']);
        if ($months >= 11) $db['savingsPlans'][$pi]['bonusUnlockedAt'] = now_iso();
        audit_log($db, 'savings.installment', ['plan' => $planNo, 'receipt' => $inst['receiptNo'], 'amount' => $amt]);
        db_save($DB_FILE, $db);
        $live233 = current_rates($db);
        jout(200, ['ok' => true, 'installment' => $inst, 'months' => $months,
          'plan' => savings_view($db['savingsPlans'][$pi], $live233),
          'receipt' => savings_view($db['savingsPlans'][$pi], $live233)['receipts'][$months - 1] ?? null]);
      }
      if ($mSP[2] === 'redeem') {
        $db['savingsPlans'][$pi]['status'] = 'redeemed';
        $db['savingsPlans'][$pi]['redeemedAt'] = now_iso();
        $db['savingsPlans'][$pi]['redeemNote'] = substr((string)($b['note'] ?? ''), 0, 300);
        $db['savingsPlans'][$pi]['redeemOrderId'] = substr((string)($b['orderId'] ?? ''), 0, 24);
        savings_close_requests($db, $pi);
        audit_log($db, 'savings.redeemed', ['plan' => savings_plan_no($db['savingsPlans'][$pi])]);
        db_save($DB_FILE, $db);
        jout(200, ['ok' => true, 'plan' => array_merge($db['savingsPlans'][$pi],
          savings_view($db['savingsPlans'][$pi], current_rates($db)))]);
      }
      if ($mSP[2] === 'close') {
        $db['savingsPlans'][$pi]['status'] = 'closed-refund';
        $db['savingsPlans'][$pi]['closedAt'] = now_iso();
        $db['savingsPlans'][$pi]['closeNote'] = substr((string)($b['note'] ?? ''), 0, 300);
        savings_close_requests($db, $pi);
        audit_log($db, 'savings.closed', ['plan' => savings_plan_no($db['savingsPlans'][$pi])]);
        db_save($DB_FILE, $db);
        jout(200, ['ok' => true, 'plan' => array_merge($db['savingsPlans'][$pi],
          savings_view($db['savingsPlans'][$pi], current_rates($db)))]);
      }
    }
    jout(404, ['error' => 'Plan not found']);
  }

  /* ════════════════════════════════════════════════════════════════
     v60 · reports, audit log, DPDP customer data
     ════════════════════════════════════════════════════════════════ */
  if ($route === 'admin/reports' && $method === 'GET') {
    need_admin($db);
    $from = substr((string)($_GET['from'] ?? date('Y-m-01')), 0, 10);
    $to = substr((string)($_GET['to'] ?? date('Y-m-d')), 0, 10);
    // v83 — strict calendar-shaped range (values flow into CSV/print output)
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)
      || !strtotime($from) || !strtotime($to)) jout(400, ['error' => 'Invalid date range']);
    // order timestamps are ISO (…T…); compare as ISO so "today" is never excluded
    $inRange = fn($t) => $t >= $from . 'T00:00:00' && $t <= $to . 'T23:59:59';
    $os = array_values(array_filter($db['orders'], fn($o) => $inRange((string)($o['createdAt'] ?? ''))));
    $valid = array_filter($os, fn($o) => ($o['status'] ?? '') !== 'Cancelled');
    $orders = count($valid); $revenue = 0; $tax = 0; $metal = 0; $making = 0; $stones = 0; $shipping = 0; $prepaidDisc = 0;
    $byMethod = []; $bestsellers = [];
    /* v176 — "how can you show sales even if the payment is failed."
       This loop used to add EVERY non-cancelled order's total to revenue, so
       the gateway tests the owner ran while deploying Cashfree — which leave
       the order parked at 'Awaiting payment' — were reported as real sales.
       Revenue now comes from order_money_received(): money the shop actually
       holds. The order COUNT still reports every order placed, and the paid /
       unpaid split is exposed so the dashboard can show it honestly. */
    $paidOrders = 0; $unpaidOrders = 0; $pendingAmount = 0;
    foreach ($valid as $o) {
      $received = order_money_received($o);
      if ($received > 0) $paidOrders++; else { $unpaidOrders++; $pendingAmount += (int)($o['total'] ?? 0); }
      $revenue += $received;
      $taxable = round($received / 1.03);
      $tax += (int)round($received - $taxable);
      foreach (($o['items'] ?? []) as $it) {
        $making += (int)($it['makingCharge'] ?? 0) * (int)($it['qty'] ?? 1);
        $stones += (int)($it['stoneValue'] ?? 0) * (int)($it['qty'] ?? 1);
        $metal += ((int)($it['unitPrice'] ?? 0) * (int)($it['qty'] ?? 1)) - (int)($it['makingCharge'] ?? 0) * (int)($it['qty'] ?? 1) - (int)($it['gst'] ?? 0) * (int)($it['qty'] ?? 1);
        $key = $it['productId'] ?? $it['name'];
        $bestsellers[$key] = ($bestsellers[$key] ?? ['name' => $it['name'], 'qty' => 0, 'value' => 0]);
        $bestsellers[$key]['qty'] += (int)($it['qty'] ?? 1);
        $bestsellers[$key]['value'] += (int)($it['unitPrice'] ?? 0) * (int)($it['qty'] ?? 1);
      }
      $shipping += (int)($o['shipping'] ?? 0);
      $prepaidDisc += (int)($o['prepaidDiscount'] ?? 0);
      $m = $o['paymentMethod'] ?? 'Other';
      $byMethod[$m] = $byMethod[$m] ?? ['n' => 0, 'value' => 0];
      $byMethod[$m]['n']++; $byMethod[$m]['value'] += $received;
    }
    uasort($bestsellers, fn($a, $b) => $b['qty'] <=> $a['qty']);
    $refunds = array_values(array_filter($db['refundRequests'], fn($r) => ($r['status'] ?? '') === 'refunded' && $inRange((string)($r['decidedAt'] ?? ''))));
    $refundAmt = array_sum(array_map(fn($r) => (int)($r['amount'] ?? 0), $refunds));
    $goldBuys = array_values(array_filter($db['goldPurchases'], fn($g) => $inRange((string)($g['createdAt'] ?? ''))));
    $lowStock = array_values(array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'sku' => $p['sku'] ?? '', 'stock' => $p['stock'] ?? 0, 'weight' => $p['weightG'] ?? null],
      array_filter($db['products'], fn($p) => (!array_key_exists('active', $p) || !empty($p['active'])) && (int)($p['stock'] ?? 0) <= 3)));
    // tagged pieces whose real weight was never entered (assumed weights)
    $assumedWt = count(array_filter($db['products'], fn($p) => empty($p['weightG'])));
    $metalOutMap = [];
    foreach ($db['jobWork'] as $j) if (($j['status'] ?? '') !== 'returned' && ($j['status'] ?? '') !== 'cancelled') {
      $kn = (string)($j['karigarName'] ?? $j['karigar'] ?? 'Karigar');
      $metalOutMap[$kn] = $metalOutMap[$kn] ?? ['jobs' => 0, 'grams' => 0.0];
      $metalOutMap[$kn]['jobs']++;
      $metalOutMap[$kn]['grams'] += max(0, (float)($j['weightOut'] ?? 0) - (float)($j['weightBack'] ?? 0));
    }
    $proofPending = count(array_filter($db['orders'], fn($o) => ($o['paymentStatus'] ?? '') === 'Proof submitted'));
    jout(200, [
      'range' => [$from, $to], 'orders' => $orders, 'revenue' => $revenue, 'tax' => $tax,
      /* v176 — paid/unpaid split so the owner can see exactly how much of the
         order book has money behind it (failed gateway tests sit in unpaid). */
      'paidOrders' => $paidOrders, 'unpaidOrders' => $unpaidOrders, 'pendingAmount' => $pendingAmount,
      'cgst' => intdiv($tax, 2), 'sgst' => $tax - intdiv($tax, 2),
      'metalValue' => max(0, $metal), 'makingRevenue' => $making, 'stoneValue' => $stones, 'shipping' => $shipping,
      'prepaidDiscount' => $prepaidDisc, 'byMethod' => $byMethod,
      'bestsellers' => array_slice(array_values($bestsellers), 0, 12),
      'refunds' => ['count' => count($refunds), 'amount' => $refundAmt],
      'oldGold' => ['count' => count($goldBuys), 'amount' => array_sum(array_map(fn($g) => (int)$g['amount'], $goldBuys))],
      'lowStock' => $lowStock, 'assumedWeights' => $assumedWt, 'metalOutWithKarigars' => $metalOutMap,
      'proofPending' => $proofPending,
    ]);
  }
  /* v184 · read-only Cashfree settlement report. It never saves the local
     database or changes an order/payment; the admin explicitly fetches each
     cursor page. This call uses the documented v2026 event-reconciliation
     endpoint without changing the standard checkout client's v2023-08-01 setting. */
  if ($route === 'admin/payments/settlements' && $method === 'GET') {
    need_admin($db);
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    if (!cashfree_reconciliation_date_valid($from) || !cashfree_reconciliation_date_valid($to))
      jout(400, ['error' => 'Choose valid settlement dates in YYYY-MM-DD format.']);
    $tz = new DateTimeZone('Asia/Kolkata');
    $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    if ($to < $from || $to > $today)
      jout(400, ['error' => 'The settlement range must be ordered and cannot include a future date.']);
    $fromAt = new DateTimeImmutable($from . ' 00:00:00', $tz);
    $toAt = new DateTimeImmutable($to . ' 23:59:59', $tz);
    if ((int)$fromAt->diff($toAt)->format('%a') + 1 > 31)
      jout(400, ['error' => 'Choose a settlement range of 31 days or less.']);
    $cursor = trim((string)($_GET['cursor'] ?? ''));
    if (strlen($cursor) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $cursor))
      jout(400, ['error' => 'Invalid settlement page cursor.']);

    $cfg = cashfree_cfg($db);
    if ($cfg['appId'] === '' || $cfg['secret'] === '')
      jout(503, ['error' => 'Cashfree API credentials are not configured; no settlement request was made.']);
    $cfg['apiVersion'] = '2026-01-01';
    $res = cashfree_call($cfg, 'POST', '/pg/settlement/recon', cashfree_settlement_recon_payload($from, $to, $cursor));
    $http = (int)($res['code'] ?? 0);
    if ($http < 200 || $http >= 300)
      jout(502, ['error' => 'Cashfree settlements could not be fetched (HTTP ' . ($http ?: 'no response') . '). No local data was changed.', 'upstreamStatus' => $http]);
    $json = is_array($res['json'] ?? null) ? $res['json'] : [];
    $page = cashfree_settlement_recon_response($json);
    if ($page === null)
      jout(502, ['error' => 'Cashfree returned an unexpected settlement response. No local data was changed.']);
    $next = $page['cursor'];
    $comparison = cashfree_settlement_recon_compare($db, $page['data']);
    jout(200, [
      'readOnly' => true, 'range' => [$from, $to], 'dateBasis' => 'Settlement processed time (IST)',
      'limit' => 10, 'rows' => $comparison['rows'], 'summary' => $comparison['summary'],
      'cursor' => $next, 'hasMore' => $next !== '',
    ]);
  }
  if ($route === 'admin/audit' && $method === 'GET') {
    need_admin($db);
    jout(200, ['log' => array_slice(array_reverse($db['auditLog']), 0, 300)]);
  }
  if (preg_match('#^admin/user-data/([\w@.\-]+)$#', $route, $mUD) && $method === 'GET') {
    need_admin($db);
    $q = $mUD[1];
    $u = null;
    foreach ($db['users'] as $x) if ($x['id'] === $q || $x['email'] === $q || ($x['phone'] ?? '') === $q) { $u = $x; break; }
    if (!$u) jout(404, ['error' => 'Customer not found']);
    jout(200, ['user' => pub_user($u),
      'orders' => array_map('shv_public_order', array_values(array_filter($db['orders'], fn($o) => $o['userId'] === $u['id']))),
      'reviews' => array_values(array_filter($db['reviews'], fn($r) => ($r['userId'] ?? '') === $u['id'])),
      'plans' => array_values(array_filter($db['savingsPlans'], fn($p) => $p['userId'] === $u['id'])),
      'serviceRequests' => array_values(array_filter($db['serviceRequests'], fn($s) => ($s['phone'] ?? '') === ($u['phone'] ?? '')))]);
  }
  if (preg_match('#^admin/user-data/([\w@.\-]+)/anonymize$#', $route, $mAN) && $method === 'POST') {
    need_admin($db);
    foreach ($db['users'] as $ui => $x) if ($x['id'] === $mAN[1] || ($x['email'] ?? '') === $mAN[1] || ($x['phone'] ?? '') === $mAN[1]) {
      if (($x['role'] ?? '') === 'admin') jout(400, ['error' => 'Cannot anonymize an admin account']);
      if (($x['role'] ?? '') === 'partner') jout(400, ['error' => 'Suspend the partner in the B2B screen instead of anonymising the account.']);  // v86
      $db['users'][$ui]['name'] = 'Deleted customer'; $db['users'][$ui]['email'] = 'deleted+' . $x['id'] . '@privacy.local';
      $db['users'][$ui]['phone'] = ''; $db['users'][$ui]['anonymizedAt'] = now_iso();
      // v86 — DPDP erasure must also clear direct identifiers, not just name/phone
      $db['users'][$ui]['addresses'] = [];
      $db['users'][$ui]['profile'] = ['erased' => true];
      $db['users'][$ui]['wishlist'] = [];
      unset($db['users'][$ui]['referralCode'], $db['users'][$ui]['referredBy']);
      // drop any saved one-tap login for this device-agnostic account (tokens keyed by token)
      $keptT = [];
      foreach (($db['tokens'] ?? []) as $tk => $t) if (($t['userId'] ?? '') !== $x['id']) $keptT[$tk] = $t;
      $db['tokens'] = $keptT;
      /* v229 — $x is the pre-erasure copy, so the mobile is still readable
         here; it is the only way to find this person's in-store bills. */
      $billsWipedAN = bills_anonymize($db, (string)$x['id'],
        substr(preg_replace('/\D/', '', (string)($x['phone'] ?? '')), -10));
      audit_log($db, 'user.anonymized', ['user' => $x['id'], 'storeBillsAnonymized' => $billsWipedAN]);
      db_save($DB_FILE, $db); jout(200, ['ok' => true]);
    }
    jout(404, ['error' => 'Customer not found']);
  }

  if ($route === 'admin/khata' && $method === 'GET') {
    need_admin($db);
    jout(200, ['partners' => $db['partners'], 'khata' => $db['khata'] ?? []]);
  }
  if ($route === 'admin/khata' && $method === 'POST') {
    need_admin($db);
    $b = body_json();
    if (empty($b['partnerId'])) jout(400, ['error' => 'partnerId required']);
    $khPartner = null; foreach (($db['partners'] ?? []) as $__kp) if (($__kp['id'] ?? '') === (string)$b['partnerId']) $khPartner = $__kp;
    if (!$khPartner) jout(400, ['error' => 'Unknown partner']);   // v84 — no orphan ledger rows
    $khUnit = ($b['unit'] ?? 'rs') === 'g' ? 'g' : 'rs';
    $khAmt = (float)($b['amt'] ?? 0);
    $khCap = $khUnit === 'g' ? 1000000 : 100000000000;   // 1 t gold / ₹100 cr per line
    if (!is_finite($khAmt) || abs($khAmt) > $khCap) jout(400, ['error' => 'Amount out of range']);
    $db['khata'][] = ['id' => uid('kh'), 'partnerId' => (string)$b['partnerId'],
                      'type' => in_array($b['type'] ?? '', ['debit', 'credit', 'note'], true) ? $b['type'] : 'note',
                      'amt' => $khUnit === 'g' ? round($khAmt, 3) : (int)round($khAmt), 'unit' => $khUnit,
                      'note' => substr((string)($b['note'] ?? ''), 0, 140), 'at' => now_iso()];
    if (count($db['khata']) > 3000) $db['khata'] = array_slice($db['khata'], -3000);
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }
  if ($route === 'newsletter' && $method === 'POST') {
    pub_rate($db, $DB_FILE, 'newsletter', 10);
    $b = body_json();
    $nlEmail = strtolower(trim((string)($b['email'] ?? '')));
    if (!filter_var($nlEmail, FILTER_VALIDATE_EMAIL) || strlen($nlEmail) > 190) jout(400, ['error' => 'Valid email required']);
    if (!in_array($nlEmail, array_column($db['newsletter'], 'email'))) {
      $nlRec = ['email' => $nlEmail, 'at' => now_iso()];
      $db['newsletter'][] = $nlRec;
      shv_billing_emit_lead($db, 'newsletter', $nlRec, true);
    }
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }
  if ($route === 'contact' && $method === 'POST') {
    pub_rate($db, $DB_FILE, 'contact', 10);
    $b = body_json();
    if (empty($b['name']) || empty($b['message'])) jout(400, ['error' => 'Name & message required']);
    $cName = trim((string)$b['name']); $cMsg = trim((string)$b['message']);
    if (mb_strlen($cName) > 80) jout(400, ['error' => 'Name too long']);
    if (mb_strlen($cMsg) < 2 || mb_strlen($cMsg) > 3000) jout(400, ['error' => 'Message must be 2–3000 characters']);
    $cEmail = !empty($b['email']) && filter_var((string)$b['email'], FILTER_VALIDATE_EMAIL) ? mb_substr(strtolower(trim((string)$b['email'])), 0, 190) : '';
    $cPhone = substr(preg_replace('/\D/', '', (string)($b['phone'] ?? '')), -10);
    $cmRec = ['id' => uid('cm'), 'name' => mb_substr($cName, 0, 80),
      'phone' => preg_match('/^[6-9]\d{9}$/', $cPhone) ? $cPhone : '',   // v84 — only real mobiles are stored
      'email' => $cEmail, 'message' => mb_substr($cMsg, 0, 3000), 'at' => now_iso(), 'read' => false];
    $db['contactMsgs'][] = $cmRec;
    shv_billing_emit_lead($db, 'contact', $cmRec);
    db_save($DB_FILE, $db); jout(200, ['ok' => true]);
  }
  if ($route === 'reviews' && $method === 'GET') {
    /* v50: latest public reviews for the homepage proof wall & Saathi bot */
    jout(200, ['reviews' => array_slice(array_reverse($db['reviews']), 0, 12)]);
  }
  if ($route === 'reviews' && $method === 'POST') {
    $u = req_user($db);
    if (!$u) jout(401, ['error' => 'Login required']);
    rate_block($db, 'review-ip', client_ip(), 40, 3600);
    rate_block($db, 'review-u', $u['id'] ?? '?', 20, 3600);
    $b = body_json();
    if (empty($b['productId']) || trim((string)($b['text'] ?? '')) === '') jout(400, ['error' => 'productId & text required']);
    $pid = (string)$b['productId'];
    if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $pid)) jout(400, ['error' => 'Invalid product.']);
    $prodExists = array_key_exists($pid, campaign_studs_catalog()); foreach ($db['products'] as $pe) if (($pe['id'] ?? '') === $pid) { $prodExists = true; break; }
    if (!$prodExists) jout(404, ['error' => 'Product not found.']);
    $rv = ['id' => uid('rv'), 'productId' => $pid, 'userId' => $u['id'], 'userName' => $u['name'],
           'rating' => clampn((int)($b['rating'] ?? 5), 1, 5), 'text' => cut500((string)$b['text']), 'createdAt' => now_iso()];
    // One review per customer per product — a repeat post replaces the old one.
    $replaced = false;
    foreach ($db['reviews'] as $ri => $ro) if (($ro['userId'] ?? '') === $u['id'] && ($ro['productId'] ?? '') === $pid) {
      $rv['id'] = $ro['id']; $rv['createdAt'] = $ro['createdAt'] ?? now_iso(); $rv['verified'] = $ro['verified'] ?? false; $rv['photos'] = $ro['photos'] ?? [];
      $db['reviews'][$ri] = $rv; $replaced = true; break;
    }
    if (!$replaced) $db['reviews'][] = $rv;
    foreach ($db['products'] as &$pr) if ($pr['id'] === $pid) {
      $rs = array_values(array_filter($db['reviews'], fn($r) => $r['productId'] === $pr['id']));
      $pr['rating'] = round(array_sum(array_column($rs, 'rating')) / max(1, count($rs)), 1);
      $pr['reviews'] = count($rs);
    }
    db_save($DB_FILE, $db); jout(200, $rv);
  }

  /* v61 — test the official MCX (Angel One) connection from admin Settings */
  if ($route === 'admin/feed-test' && $method === 'GET') {
    need_admin($db);
    $s = $db['settings'];
    /* v63 — contract tokens auto-resolve from the instrument master; only
       the four credentials are strictly required. */
    $need = ['angelApiKey' => 'SmartAPI key', 'angelClient' => 'client code', 'angelMpin' => 'MPIN',
      'angelTotpSecret' => 'TOTP secret'];
    $missing = [];
    foreach ($need as $k => $label) if (empty($s[$k])) $missing[] = $label;
    if (empty($s['angelEnabled'])) { jout(200, ['ok' => false, 'reason' => 'MCX feed is switched off — tick "Enable official MCX feed"']); }
    if ($missing) { jout(200, ['ok' => false, 'reason' => 'missing: ' . implode(', ', $missing)]); }
    $mcx = angel_ltp($db);
    db_save($DB_FILE, $db);
    if ($mcx) jout(200, ['ok' => true, 'mcx' => $mcx]);
    $err = $db['angelSession']['lastError'] ?? 'login/quote failed (check credentials & market session)';
    jout(200, ['ok' => false, 'reason' => $err, 'debug' => $db['angelSession']['debug'] ?? null]);
  }

  /* v73 — live external-source diagnostic: probes every dollar/FX provider
     in parallel from THIS server and reports status per host, so the owner
     can see exactly what Hostinger's firewall allows. */
  if ($route === 'admin/net-test' && $method === 'GET') {
    need_admin($db);
    $spot = spot_resolve($db, true);
    // outbound IP for whitelist checks (best-effort, two mirrors)
    $ipProbe = spot_probe_multi([
      'ipify' => 'https://api.ipify.org?format=json',
      'ifconfig' => 'https://ifconfig.me/ip',
    ], 5);
    $ip = trim((string)($ipProbe['ipify']['body'] ?? ($ipProbe['ifconfig']['body'] ?? '')));
    if (strlen($ip) > 64) $ip = substr($ip, 0, 64);
    db_save($DB_FILE, $db);
    jout(200, [
      'ok' => true,
      'resolved' => [
        'goldUsd' => $spot['gold']['price'], 'goldSrc' => $spot['gold']['src'],
        'silverUsd' => $spot['silver']['price'], 'silverSrc' => $spot['silver']['src'],
        'usdInr' => $spot['inr']['price'], 'inrSrc' => $spot['inr']['src'],
      ],
      'providers' => $spot['diag'],
      'curlMulti' => function_exists('curl_multi_init'),
      'outboundIp' => $ip,
      'php' => PHP_VERSION,
      'lastStamp' => $db['rates']['last']['t'] ?? null,
      'stampSource' => $db['rates']['last']['source'] ?? null,
      'stampInr' => $db['rates']['last']['usdInr'] ?? null,
    ]);
  }

  /* ── settings / stats / users ── */
  if ($route === 'settings' && $method === 'GET') {
    jout(200, shv_settings_for_user($db, req_user($db)));
  }
  /* v103 — owner-supplied GST registration certificate shown on the Trust
     page. Admin-only multipart upload with magic-byte validation; the public
     /api/trust endpoint allowlists exactly one document of this one type. */
  if ($route === 'admin/trust-certificate' && $method === 'POST') {
    need_admin($db);
    if (empty($_FILES['file'])) jout(400, ['error' => 'No file']);
    $cf = $_FILES['file'];
    if (($cf['error'] ?? 1) !== UPLOAD_ERR_OK) jout(400, ['error' => 'Upload failed (code ' . (int)($cf['error'] ?? 1) . ')']);
    if (($cf['size'] ?? 0) > 8388608) jout(400, ['error' => 'Certificate must be under 8 MB']);
    $head = (string)@file_get_contents($cf['tmp_name'], false, null, 0, 12);
    $isPdf = strncmp($head, '%PDF-', 5) === 0;
    $isJpg = strncmp($head, "\xFF\xD8\xFF", 3) === 0;
    $isPng = strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0;
    $isWebp = strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP';
    if (!$isPdf && !$isJpg && !$isPng && !$isWebp) jout(400, ['error' => 'Certificate must be a real PDF, JPG, PNG or WEBP file']);
    $extMap = ['pdf' => 'pdf', 'jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp'];
    if ($isPdf) $ext = 'pdf';
    elseif ($isJpg) $ext = 'jpg';
    elseif ($isPng) $ext = 'png';
    else $ext = 'webp';
    // remove the previous certificate first
    $old = $db['settings']['gstCert']['file'] ?? null;
    if (is_string($old) && preg_match('#\A/uploads/trust/[A-Za-z0-9._-]{1,90}\z#', $old) && is_file(__DIR__ . $old)) @unlink(__DIR__ . $old);
    if (!is_dir(__DIR__ . '/uploads/trust')) @mkdir(__DIR__ . '/uploads/trust', 0755, true);
    $name = 'gst_' . bin2hex(random_bytes(5)) . '.' . $ext;
    if (!move_uploaded_file($cf['tmp_name'], __DIR__ . '/uploads/trust/' . $name)) jout(500, ['error' => 'Could not save — check uploads/trust permissions (755)']);
    $db['settings']['gstCert'] = ['type' => 'gst-registration', 'file' => '/uploads/trust/' . $name, 'at' => now_iso()];
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true, 'cert' => $db['settings']['gstCert']]);
  }
  if ($route === 'admin/trust-certificate' && $method === 'DELETE') {
    need_admin($db);
    $old = $db['settings']['gstCert']['file'] ?? null;
    if (is_string($old) && preg_match('#\A/uploads/trust/[A-Za-z0-9._-]{1,90}\z#', $old) && is_file(__DIR__ . $old)) @unlink(__DIR__ . $old);
    unset($db['settings']['gstCert']);
    db_save($DB_FILE, $db);
    jout(200, ['ok' => true]);
  }

  if ($route === 'settings' && $method === 'PUT') {
    need_admin($db);
    $setBody = body_json();
    // v80: validate relay URL fields (must be http/https; prevents stored junk)
    foreach (['angelRelayUrl', 'angelRelayStreamUrl'] as $rk) {
      if (array_key_exists($rk, $setBody)) {
        $rv = trim((string)$setBody[$rk]);
        if ($rv !== '' && !preg_match('#^https?://#i', $rv)) jout(400, ['error' => $rk . ' must start with https://']);
        $setBody[$rk] = $rv;
      }
    }
    if (array_key_exists('angelRelayKey', $setBody)) {
      $setBody['angelRelayKey'] = trim((string)$setBody['angelRelayKey']);
      if (strlen($setBody['angelRelayKey']) > 128) jout(400, ['error' => 'Relay key too long']);
    }
    // v82 — every public-facing link setting must be a real http(s) URL, so
    // a stored javascript:/data: URL can never reach an href on the storefront.
    foreach (['googleReviewUrl', 'drawStreamUrl'] as $lk) {
      if (array_key_exists($lk, $setBody)) {
        $lv = trim((string)$setBody[$lk]);
        if ($lv !== '' && !preg_match('#^https?://[A-Za-z0-9.\-]+#i', $lv)) jout(400, ['error' => $lk . ' must be a full https:// link']);
        $setBody[$lk] = mb_substr($lv, 0, 500);
      }
    }
    // v83 — contact/payment identifiers must keep a safe charset; they get
    // concatenated into wa.me / upi:// URIs and printed on invoices, so a
    // quote, space-URL payload or markup there is either rejected or stripped.
    if (array_key_exists('whatsapp', $setBody)) {
      $waDigits = preg_replace('/\D/', '', (string)$setBody['whatsapp']);
      if (strlen($waDigits) > 15) jout(400, ['error' => 'WhatsApp number must be digits with optional country code']);
      $setBody['whatsapp'] = $waDigits;   // concatenated into wa.me URLs — digits only
    }
    if (array_key_exists('phone', $setBody)) {
      // display number: allow phone punctuation but never quotes/markup
      $ph = trim((string)$setBody['phone']);
      if ($ph !== '' && !preg_match('#^[0-9 +()\-]{7,20}$#', $ph)) jout(400, ['error' => 'Phone contains invalid characters']);
      $setBody['phone'] = $ph;
    }
    if (array_key_exists('upiId', $setBody)) {
      $upi = trim((string)$setBody['upiId']);
      if ($upi !== '' && !preg_match('/^[A-Za-z0-9._-]{2,40}@[A-Za-z0-9]{2,20}$/', $upi))
        jout(400, ['error' => 'UPI ID looks like name@bank — letters, digits, dot, dash only']);
      $setBody['upiId'] = $upi;
    }
    if (array_key_exists('gstin', $setBody)) {
      $g = strtoupper(trim((string)$setBody['gstin']));
      if ($g !== '' && !gstin_check($g)['valid']) jout(400, ['error' => 'Shop GSTIN is not a valid 15-character GSTIN']);
      $setBody['gstin'] = $g;
    }
    if (array_key_exists('announcements', $setBody)) {
      $an = is_array($setBody['announcements']) ? array_slice($setBody['announcements'], 0, 12) : [];
      $setBody['announcements'] = array_values(array_map(fn($a) => mb_substr(trim((string)$a), 0, 200), $an));
    }
    // v84 — money/percent settings feed order totals and board maths. Cast
    // them to numbers inside sane bands (a mistyped "1OO"/null/array used to
    // silently zero shipping or inflate discounts through PHP's type juggling).
    $numRules = [
      'shippingFee' => [0, 100000, 'int'], 'freeShipAbove' => [0, 100000000, 'int'],
      'prepaidPct' => [0, 50, 'float'], 'codFeePct' => [0, 50, 'float'],
      /* v135 (#8) — the COD ceiling the server now enforces at order time */
      'codMaxAmount' => [0, 100000000, 'int'],
      'referralReward' => [0, 1000000, 'int'], 'bullionGoldPremium' => [0, 100000, 'int'],
      'bullionSilverPremium' => [0, 100000, 'int'], 'metalFactor' => [0.5, 1.2, 'float'],
      /* v119 — the 22K retail premium the whole rate card is built on.
         v156 — gold24Premium joins it: the 24K line now carries the SAME
         ₹398/g figure (owner: "add the same premium as the 22 karat"). */
      'gold22Premium' => [0, 100000, 'int'], 'gold24Premium' => [0, 100000, 'int'], 'jaipurPremium' => [0, 100000, 'int'],
      /* v229 — the Shivaa Black member percentage. Whole number, 0-40: 0 is
         'the benefit is off' (cards are kept), 40 is the ceiling beyond which
         a typo would give away the making charges entirely. */
      'blackDiscountPct' => [0, 40, 'int'],
    ];
    foreach ($numRules as $nk => [$lo, $hi, $cast]) {
      if (array_key_exists($nk, $setBody)) {
        $nv = $setBody[$nk];
        if (is_array($nv) || (is_string($nv) && !is_numeric(trim($nv))) || !is_numeric($nv))
          jout(400, ['error' => $nk . ' must be a number']);
        $nv = (float)$nv;
        if (!is_finite($nv) || $nv < $lo || $nv > $hi) jout(400, ['error' => $nk . ' is outside its allowed range (' . $lo . '–' . $hi . ')']);
        $setBody[$nk] = $cast === 'int' ? (int)round($nv) : round($nv, 4);
      }
    }
    if (array_key_exists('invoiceSeq', $setBody)) {
      if (!is_numeric($setBody['invoiceSeq']) || (int)$setBody['invoiceSeq'] < 0)
        jout(400, ['error' => 'invoiceSeq must be a non-negative whole number']);
      $setBody['invoiceSeq'] = (int)$setBody['invoiceSeq'];
    }
    // scalar-only keys must never silently accept arrays/objects (they feed
    // string contexts: UPI URIs, invoice lines, SMS messages)
    foreach (['upiName', 'shopName', 'address', 'finePurity', 'payProvider', 'guestCheckout'] as $sk) {
      if (array_key_exists($sk, $setBody) && !is_scalar($setBody[$sk])) jout(400, ['error' => $sk . ' must be text']);
    }
    // v128 — only demo + Cashfree can be selected; every other gateway has
    // been removed from the website.
    if (array_key_exists('payProvider', $setBody) && !in_array((string)$setBody['payProvider'], ['demo', 'cashfree'], true))
      jout(400, ['error' => 'Unknown payment provider']);
    if (array_key_exists('cfAppId', $setBody)) {
      $v = trim((string)$setBody['cfAppId']);
      if ($v !== '' && !preg_match('/^[A-Za-z0-9_\-]{6,80}$/', $v))
        jout(400, ['error' => 'Cashfree App ID looks invalid — copy it exactly from Cashfree Merchant Dashboard → API Keys (whitespace trimmed).']);
      $setBody['cfAppId'] = $v;
    }
    if (array_key_exists('cfSecretKey', $setBody)) {
      $v = trim((string)$setBody['cfSecretKey']);
      if ($v === '') { unset($setBody['cfSecretKey']); }   // blank never wipes the saved secret
      elseif (!preg_match('/^[^\s]{16,160}$/', $v))
        jout(400, ['error' => 'Cashfree Secret Key looks invalid (paste the full secret key from API Keys — no spaces).']);
      else $setBody['cfSecretKey'] = $v;
    }
    if (array_key_exists('cfEnv', $setBody) && !in_array((string)$setBody['cfEnv'], ['sandbox', 'production'], true))
      jout(400, ['error' => 'Cashfree environment must be sandbox or production.']);
    // v139 — One Click Checkout switches are strict booleans; anything else is
    // a mistake in the admin form, not a value to store.
    /* v166 — forceLatestVersion joins the strict booleans: it decides whether a
       shopper's device moves itself to the newest release, so a typo must be
       refused rather than stored as a truthy string. */
    /* v184 — amritaPage joins the strict booleans. It is the switch that makes
       one private page exist at all, so a typo must be refused, never stored
       as a truthy string that quietly puts the page live. */
    foreach (['cfOcc', 'cfOccAddress', 'cfOccAuth', 'guestCheckout', 'forceLatestVersion', 'amritaPage', 'bannerOfferOn'] as $occKey) {
      if (array_key_exists($occKey, $setBody)) {
        $v = $setBody[$occKey];
        if (is_bool($v)) continue;
        if (in_array($v, [1, '1', true, 'true', 'on', 'yes'], true)) { $setBody[$occKey] = true; continue; }
        if (in_array($v, [0, '0', false, 'false', 'off', 'no', '', null], true)) { $setBody[$occKey] = false; continue; }
        jout(400, ['error' => 'One Click Checkout settings must be true or false.']);
      }
    }
    // v188 — the banner offer's coupon code: letters and digits only, 3-24 chars
    if (array_key_exists('bannerOfferCode', $setBody)) {
      $bc = strtoupper(trim((string)$setBody['bannerOfferCode']));
      if ($bc !== '' && !preg_match('/^[A-Z0-9]{3,24}$/', $bc)) jout(400, ['error' => 'Banner offer code: 3-24 letters or digits, no spaces.']);
      $setBody['bannerOfferCode'] = $bc;
    }
    // v152 — the retired verification vendor's key: wiped with the other legacy creds.
    // v128 — fresh start: wipe every legacy gateway credential (PayU / PhonePe /
    // Razorpay) out of the stored settings the first time settings are saved.
    foreach (['tcAppKey', 'payuKey', 'payuSalt', 'payuEnv', 'ppClientId', 'ppClientSecret',
              'ppClientVersion', 'ppWebhookSecret', 'ppWebhookUser', 'ppWebhookPass',
              'ppEnv', 'rzpKeyId', 'rzpKeySecret'] as $legacyKey) {
      unset($db['settings'][$legacyKey], $setBody[$legacyKey]);
    }
    if (array_key_exists('siteBaseUrl', $setBody)) {
      $v = rtrim(trim((string)$setBody['siteBaseUrl']), '/');
      if ($v !== '' && !filter_var($v, FILTER_VALIDATE_URL))
        jout(400, ['error' => 'Site base URL must look like https://yourshop.com (no trailing slash).']);
      $setBody['siteBaseUrl'] = $v;
    }
    /* v253 — Billing Software two-way sync settings (write-only HMAC secret,
       SSRF-checked HTTPS URLs, and 5 explicit boolean sync toggles). */
    foreach (['billingAppUrl' => 'Billing software URL', 'billingWebhookUrl' => 'Billing webhook URL'] as $buk => $buLbl) {
      if (array_key_exists($buk, $setBody)) {
        $bv = shv_billing_validate_url((string)$setBody[$buk], $buLbl);
        if (empty($bv['ok'])) jout(400, ['error' => (string)$bv['error']]);
        $setBody[$buk] = $buk === 'billingAppUrl' ? rtrim((string)$bv['url'], '/') : (string)$bv['url'];
      }
    }
    if (!empty($setBody['billingSyncClear'])) {
      unset($db['settings']['billingSyncSecret'], $setBody['billingSyncSecret'], $setBody['billingSyncClear']);
    } elseif (array_key_exists('billingSyncSecret', $setBody)) {
      $bs = trim((string)$setBody['billingSyncSecret']);
      if ($bs === '' || $bs === '••••') {
        unset($setBody['billingSyncSecret']); // blank preserves the saved secret
      } elseif (!preg_match('/^[A-Za-z0-9_\-]{16,128}$/', $bs)) {
        jout(400, ['error' => 'Billing sync key must be 16–128 chars (letters, digits, dash, underscore) — use Generate Key for a secure one.']);
      } else {
        $setBody['billingSyncSecret'] = $bs;
      }
    }
    unset($setBody['billingSyncClear'], $setBody['billingSyncConfigured']);
    foreach (['billingPushCustomers', 'billingPushLeads', 'billingPushOrders', 'billingAcceptBills', 'billingAcceptStock'] as $bFlag) {
      if (array_key_exists($bFlag, $setBody)) {
        $fv = $setBody[$bFlag];
        if (is_bool($fv)) continue;
        if (in_array($fv, [1, '1', 'true', 'on', 'yes'], true)) { $setBody[$bFlag] = true; continue; }
        if (in_array($fv, [0, '0', 'false', 'off', 'no', '', null], true)) { $setBody[$bFlag] = false; continue; }
        jout(400, ['error' => $bFlag . ' must be true or false.']);
      }
    }
    foreach ($setBody as $k => $v) $db['settings'][$k] = $v;
    audit_log($db, 'settings.updated', ['keys' => implode(',', array_keys($setBody))]);
    db_save($DB_FILE, $db); jout(200, shv_settings_for_user($db, ['role' => 'admin']));
  }
  /* ── custom pages (owner-managed) ── */
  if ($route === 'pages' && $method === 'GET') {
    $list = array_values(array_filter($db['pages'] ?? [], fn($x) => !empty($x['published'])));
    if (!empty($_GET['slug'])) { foreach ($list as $pg) if ($pg['slug'] === $_GET['slug']) jout(200, $pg); jout(200, ['error' => 'Not found']); }
    jout(200, ['pages' => array_map(fn($x) => ['title' => $x['title'], 'slug' => $x['slug'], 'updatedAt' => $x['updatedAt'] ?? ''], $list)]);
  }
  if ($route === 'pages' && $method === 'POST') {
    $b = body_json();
    $u2 = req_user($db); if (!$u2 || $u2['role'] !== 'admin') jout(403, ['error' => 'Admin access required']);
    if (empty($b['title']) || empty($b['slug'])) jout(400, ['error' => 'Title & web address required']);
    $slug = trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower(trim((string)$b['slug']))), '-');
    if (strlen($slug) > 60 || $slug === '') jout(400, ['error' => 'Invalid web address']);
    foreach (($db['pages'] ?? []) as $x) if ($x['slug'] === $slug) jout(409, ['error' => 'A page with this address already exists']);
    $pg = ['id' => uid('pg'), 'title' => cut500($b['title']), 'slug' => $slug,
           'body' => function_exists('mb_substr') ? mb_substr((string)($b['body'] ?? ''), 0, 20000) : substr((string)($b['body'] ?? ''), 0, 20000),
           'published' => ($b['published'] ?? true) !== false, 'updatedAt' => now_iso()];
    $db['pages'][] = $pg; db_save($DB_FILE, $db); jout(200, $pg);
  }
  if (preg_match('#^pages/([\w-]+)$#', $route, $mPG) && $method !== 'GET') {
    $u2 = req_user($db); if (!$u2 || $u2['role'] !== 'admin') jout(403, ['error' => 'Admin access required']);
    $found = false; $out = ['error' => 'Method'];
    foreach (($db['pages'] ?? []) as $i => $x) if ($x['slug'] === $mPG[1]) {
      $found = true;
      if ($method === 'PUT') {
        $b = body_json();
        if (!empty($b['title'])) $db['pages'][$i]['title'] = cut500($b['title']);
        if (isset($b['body'])) $db['pages'][$i]['body'] = function_exists('mb_substr') ? mb_substr((string)$b['body'], 0, 20000) : substr((string)$b['body'], 0, 20000);
        if (isset($b['published'])) $db['pages'][$i]['published'] = !empty($b['published']);
        $db['pages'][$i]['updatedAt'] = now_iso();
        $out = $db['pages'][$i];
      } elseif ($method === 'DELETE') { array_splice($db['pages'], $i, 1); $out = ['ok' => true]; }
    }
    if (!$found) jout(404, ['error' => 'Page not found']);
    db_save($DB_FILE, $db); jout(200, $out);
  }

  if ($route === 'admin/stats' && $method === 'GET') {
    need_admin($db);
    /* v176 — "how can you show sales even if the payment is failed."
       This used to sum every non-cancelled order's total into revenue, so the
       Cashfree gateway tests the owner ran during deployment — each one parked
       at paymentStatus 'Awaiting payment' after the payment failed or was
       dropped — inflated the dashboard's revenue, AOV and byDay chart.
       Revenue is now order_money_received() only: money the shop actually has.
       The paid/unpaid split is returned so the dashboard stays honest. */
    $liveOrders = array_values(array_filter($db['orders'], fn($o) => ($o['status'] ?? '') !== 'Cancelled'));
    $rev = array_sum(array_map('order_money_received', $liveOrders));
    $paidCount = count(array_filter($liveOrders, 'order_is_paid_sale'));
    $unpaidCount = count($liveOrders) - $paidCount;
    $byDay = [];
    foreach ($liveOrders as $o) {
      $received = order_money_received($o);
      if ($received <= 0) continue;   // an unpaid attempt is not a sale — keep it out of the chart
      /* v177 — a legacy row without createdAt used to hit PHP 8
         "undefined array key" + substr(null) here and 500 the whole
         dashboard. Cast, skip, and keep charting the rest. */
      $d = substr((string)($o['createdAt'] ?? ''), 0, 10);
      if ($d === '') continue;
      $byDay[$d] = ($byDay[$d] ?? 0) + $received;
    }
    $low = [];
    foreach ($db['products'] as $p) if (($p['stock'] ?? 0) <= 3) $low[] = ['name' => $p['name'], 'stock' => $p['stock']];
    $customers = count(array_filter($db['users'], fn($u) => $u['role'] === 'customer'));
    jout(200, ['revenue' => $rev, 'orders' => count($db['orders']), 'customers' => $customers,
               'products' => count($db['products']),
               'paidOrders' => $paidCount, 'unpaidOrders' => $unpaidCount,
               'partners' => count(array_filter($db['partners'], fn($x) => $x['status'] === 'approved')),
               'pendingPartners' => count(array_filter($db['partners'], fn($x) => $x['status'] === 'pending')),
               'serviceRequests' => count(array_filter($db['serviceRequests'], fn($s) => $s['status'] === 'new')),
               'aov' => $paidCount ? (int)round($rev / $paidCount) : 0,
               'byDay' => $byDay, 'newsletter' => count($db['newsletter']), 'lowStock' => $low,
               'signIns' => array_reverse(array_slice($db['securityLog'] ?? [], -6)),
               'referrals' => count(array_filter($db['users'], fn($u) => !empty($u['referredBy']))),
               'abandonedCarts' => count($db['carts'] ?? []),
               'funnel' => (function () use ($db) {
                 $cut = date('c', time() - 7 * 86400);
                 $f = ['view' => 0, 'cart' => 0, 'checkout' => 0];
                 foreach (($db['events'] ?? []) as $e)
                   if (($e['t'] ?? '') >= $cut && isset($f[$e['ev'] ?? ''])) $f[$e['ev']]++;
                 return $f;
               })()]);
  }
  /* v52: one-tap full-database backup for the owner (admin token required;
     session tokens are stripped so the file can't be used to hijack a login). */
  if ($route === 'admin/backup' && $method === 'GET') {
    need_admin($db);
    $bk = $db; unset($bk['tokens'], $bk['loginfails']);
    jout(200, ['at' => now_iso(), 'backup' => $bk]);
  }
  if ($route === 'admin/users' && $method === 'GET') {
    need_admin($db);
    jout(200, ['users' => array_map('pub_user', $db['users'])]);
  }

  /* ─────────────────────────────────────────────────────────────
     BHAI DOOJ GOLD FINALE · scored quiz entries (deck-compliant)
     One entry per person (the logged-in user) across the purchase
     route and the free no-purchase route. The server owns the
     question bank and re-scores submissions, so a client can never
     self-certify an entry. Entries land in db['finaleEntries'] for
     the CA-witnessed draw / admin export.
     ───────────────────────────────────────────────────────────── */
  if (($route === 'finale/quiz' && $method === 'GET') || ($route === 'finale/entry' && $method === 'GET') ||
      ($route === 'finale/entry' && $method === 'POST') || ($route === 'finale/entries' && $method === 'GET') ||
      ($route === 'finale/count' && $method === 'GET')) {
    $FE_OPEN  = strtotime('2026-09-01T00:00:00+05:30'); // ← set the official entries-open date here before public launch
    $FE_CLOSE = strtotime('2026-12-20T23:59:59+05:30'); // entries close ~18–20 Dec 2026
    $FE_END   = strtotime('2027-01-01T00:00:00+05:30'); // module auto-expiry (1 Jan 2027)
    $FE_PASS  = 4; $FE_MAX  = 5; $FE_DAILY_ATTEMPTS = 5;

    $FE_QUIZ = [
      ['id' => 'q1', 'q' => 'Which statement about BIS hallmarking on gold jewellery in India is correct?',
       'opts' => ['Hallmarking is voluntary in every state of India',
                  'Every hallmarked piece carries a unique 6-character HUID code',
                  'The HUID printed on the tag states the making charge',
                  'Hallmarking is done only for silver, not gold'], 'a' => 1],
      ['id' => 'q2', 'q' => 'A piece stamped “916” is gold of which purity?',
       'opts' => ['18 karat', '20 karat', '22 karat', '24 karat'], 'a' => 2],
      ['id' => 'q3', 'q' => 'On shivaa.in, making charges are shown:',
       'opts' => ['Only after checkout on WhatsApp',
                  'Openly on every piece, before you pay',
                  'On the invoice after delivery',
                  'Only to B2B partners'], 'a' => 1],
      ['id' => 'q4', 'q' => 'The price you pay for a piece on shivaa.in is based on:',
       'opts' => ['A fixed national rate set every January',
                  'Yesterday’s closing rate',
                  'The live Shivaa gold / silver rate at the time you buy',
                  'The rate on the day the piece was made'], 'a' => 2],
      ['id' => 'q5', 'q' => 'Sterling silver marked “925” means the piece is:',
       'opts' => ['92.5% silver with the rest alloy for strength',
                  '99.9% pure silver',
                  '92.5% silver-plated over copper',
                  'A silver-toned imitation'], 'a' => 0],
    ];

    $now = time();
    $is_open  = $now >= $FE_OPEN && $now <= $FE_END;   // campaign marketing live
    $accepting = $now <= $FE_CLOSE;                    // entries being accepted
    $u = req_user($db);

    function finale_entry_for(array $db, string $userId): ?array {
      foreach ($db['finaleEntries'] as $e) if (($e['userId'] ?? '') === $userId && ($e['status'] ?? '') === 'Entered') return $e;
      return null;
    }
    if (!function_exists('finale_qualifies')) {
      function finale_qualifies(array $items): bool {
        $CAMPAIGN_SKUS = ['SHV-MST-01', 'SHV-MST-02', 'SHV-MST-03', 'SHV-LST-01', 'SHV-LST-02', 'SHV-LST-03', 'p_stud_m1', 'p_stud_m2', 'p_stud_m3', 'p_stud_w1', 'p_stud_w2', 'p_stud_w3'];
        foreach ($items as $it) {
          $id = (string)($it['id'] ?? $it['productId'] ?? '');
          $sku = (string)($it['sku'] ?? '');
          $isCamp = !empty($it['isCampaignStud']) || !empty($it['campaignStud']);
          if (in_array($id, $CAMPAIGN_SKUS, true) || in_array($sku, $CAMPAIGN_SKUS, true) || $isCamp) return true;
        }
        return false;
      }
    }
    function finale_public_entry(array $e): array {
      return ['id' => $e['id'], 'route' => $e['route'], 'orderId' => $e['orderId'] ?? null,
              'score' => $e['score'], 'total' => $e['total'], 'status' => $e['status'],
              'createdAt' => $e['createdAt']];
    }
    function finale_daily_attempts(array &$db, string $userId): int {
      $a = $db['finaleAttempts'][$userId] ?? null;
      if (is_array($a) && !empty($a['submitted'])) return 1;
      return 0;
    }

    $b = body_json();
    $pin = (string)($b['pin'] ?? ($_GET['pin'] ?? ''));
    $order_id_req = trim((string)($b['orderId'] ?? ($_GET['orderId'] ?? '')));
    if (!$u && !empty($order_id_req) && !empty($pin)) {
      foreach ($db['orders'] as $o) {
        if ($o['id'] === $order_id_req && ($o['guest'] ?? false) === true && hash_equals(shv_guest_pin($o), $pin)) {
          $u = [
            'id' => 'guest_' . $o['id'],
            'name' => (string)($o['address']['name'] ?? 'Valued Customer'),
            'phone' => (string)($o['address']['phone'] ?? ''),
            'email' => '',
            'role' => 'guest'
          ];
          break;
        }
      }
    }

    if ($route === 'finale/quiz' && $method === 'GET') {
      if (!$u) jout(401, ['error' => 'Login required']);
      $my = finale_entry_for($db, $u['id']);
      $attempt = $db['finaleAttempts'][$u['id']] ?? null;
      $alreadySubmitted = is_array($attempt) && !empty($attempt['submitted']);
      jout(200, [
        'open' => $is_open, 'accepting' => $accepting,
        'reason' => !$is_open ? 'The Gold Biscuit Campaign has concluded. Thank you for being part of it.'
                   : (!$accepting ? 'Entries closed — the CA-witnessed live draw takes place on draw night.' : ''),
        'passMark' => $FE_PASS, 'total' => $FE_MAX,
        'alreadySubmitted' => $alreadySubmitted,
        'attemptsLeft' => $alreadySubmitted ? 0 : 1,
        'questions' => array_map(fn($q) => ['id' => $q['id'], 'q' => $q['q'], 'opts' => $q['opts']], $FE_QUIZ),
        'entry' => $my ? finale_public_entry($my) : null,
      ]);
    }

    if ($route === 'finale/entry' && $method === 'GET') {
      if (!$u) jout(401, ['error' => 'Login required']);
      $my = finale_entry_for($db, $u['id']);
      jout(200, ['entry' => $my ? finale_public_entry($my) : null]);
    }

    if ($route === 'finale/entry' && $method === 'POST') {
      if (!$u) jout(401, ['error' => 'Login required']);
      if (!$is_open) jout(403, ['error' => 'The Gold Biscuit Campaign has concluded. Thank you for being part of it.']);
      if (!$accepting) jout(403, ['error' => 'Entries closed — the CA-witnessed live draw takes place on draw night.']);
      $route_type = ($b['route'] ?? '') === 'free' ? 'free' : 'purchase';
      $order_id = $route_type === 'purchase' ? trim((string)($b['orderId'] ?? '')) : null;

      // one full submission EVER per person (strict single-attempt rule)
      $existingAttempt = $db['finaleAttempts'][$u['id']] ?? null;
      if (is_array($existingAttempt) && !empty($existingAttempt['submitted'])) {
        jout(403, ['error' => 'You have already submitted your quiz attempt. Strictly one submission is permitted.', 'alreadySubmitted' => true]);
      }
      $existing = finale_entry_for($db, $u['id']);
      if ($existing) jout(200, ['already' => true, 'entry' => finale_public_entry($existing)]);

      // eligibility self-declarations (age 18+, India, not TN/WB where void, no insiders)
      $chk = $b['checks'] ?? [];
      foreach (['age18', 'notExcluded', 'notInsider'] as $k) {
        if (empty($chk[$k])) jout(400, ['error' => 'Please confirm the eligibility statements before taking the quiz.']);
      }

      // purchase route: the order must exist, belong to this user and qualify
      if ($route_type === 'purchase') {
        if (!$order_id) jout(400, ['error' => 'Order reference missing.']);
        $ord = null; foreach ($db['orders'] as $o) if ($o['id'] === $order_id) $ord = $o;
        if (!$ord) jout(404, ['error' => 'Order not found.']);
        $isOwner = (($ord['userId'] ?? '') === $u['id']) || ($u['id'] === 'guest_' . $ord['id']);
        if (!$isOwner) jout(403, ['error' => 'This order does not belong to your account.']);
        $ost = (string)($ord['status'] ?? '');
        $pst = (string)($ord['paymentStatus'] ?? '');
        if (in_array($ost, ['Cancelled', 'Returned', 'Refunded'], true))
          jout(400, ['error' => 'Cancelled orders are not eligible for the draw.']);
        $paid = str_contains($pst, 'Paid') || $pst === 'Proof submitted'
             || in_array($ost, ['Shipped', 'Delivered', 'Confirmed'], true);
        if (!$paid) jout(400, ['error' => 'This order can be used once its payment is confirmed.']);
        if (!finale_qualifies($ord['items'] ?? [])) jout(400, ['error' => 'This order does not qualify — only orders containing one of the 6 exclusive 22K Gold Campaign Ear Studs qualify for the 10g Gold Biscuit draw.']);
      }

      // server-side scoring against the canonical bank
      $answers = is_array($b['answers'] ?? null) ? $b['answers'] : [];
      $got = []; foreach ($answers as $ans) if (is_array($ans) && isset($ans['id'], $ans['c'])) $got[(string)$ans['id']] = (int)$ans['c'];
      $score = 0; $missing = [];
      foreach ($FE_QUIZ as $qq) {
        if (!array_key_exists($qq['id'], $got) || $got[$qq['id']] < 0 || $got[$qq['id']] >= count($qq['opts'])) { $missing[] = $qq['id']; continue; }
        if ($got[$qq['id']] === $qq['a']) $score++;
      }
      if ($missing) jout(400, ['error' => 'Please answer every question.']);

      // Record strict single submission
      $day = gmdate('Y-m-d', time() + 19800);
      $db['finaleAttempts'][$u['id']] = [
        'submitted' => true,
        'count' => 1,
        'day' => $day,
        'score' => $score,
        'total' => $FE_MAX,
        'orderId' => $order_id,
        'submittedAt' => now_iso()
      ];
      $passed = $score >= $FE_PASS;
      $entry = [
        'id' => uid('fe'), 'userId' => $u['id'], 'route' => $route_type, 'orderId' => $order_id,
        'name' => (string)($u['name'] ?? ''), 'phone' => (string)($u['phone'] ?? ''),
        'email' => (string)($u['email'] ?? ''),
        'score' => $score, 'total' => $FE_MAX, 'passed' => $passed, 'status' => 'Entered',
        'checks' => ['age18' => true, 'notExcluded' => true, 'notInsider' => true],
        'answers' => $got, 'createdAt' => now_iso(), 'source' => 'site-quiz'
      ];
      $db['finaleEntries'][] = $entry;
      db_save($DB_FILE, $db);
      jout(200, [
        'submitted' => true,
        'passed' => $passed,
        'score' => $score,
        'total' => $FE_MAX,
        'passMark' => $FE_PASS,
        'entry' => finale_public_entry($entry),
        'attemptsLeft' => 0
      ]);
    }

    if ($route === 'finale/count' && $method === 'GET') {
    jout(200, ['count' => count(array_filter($db['finaleEntries'], fn($e) => ($e['status'] ?? '') === 'Entered'))]);
  }
  if ($route === 'finale/entries' && $method === 'GET') {
      need_admin($db);
      $list = array_reverse(array_values($db['finaleEntries']));
      jout(200, ['entries' => array_map(function ($e) {
        return ['id' => $e['id'], 'name' => $e['name'] ?? '', 'phone' => $e['phone'] ?? '',
                'email' => $e['email'] ?? '', 'route' => $e['route'], 'orderId' => $e['orderId'] ?? null,
                'score' => $e['score'], 'total' => $e['total'], 'status' => $e['status'],
                'createdAt' => $e['createdAt']];
      }, $list), 'entered' => count(array_filter($db['finaleEntries'], fn($e) => ($e['status'] ?? '') === 'Entered'))]);
    }
  }

  /* ── v107 · honest delivery channel for the Passport sheet (public, tiny) ── */
  if ($route === 'auth/delivery' && $method === 'GET') {
    rate_block($db, 'delivery', client_ip(), 120, 3600);
    $c = shivaa_sms_config();
    jout(200, ['channel' => $c ? 'sms' : 'email', 'configured' => (bool)$c, 'provider' => $c['provider'] ?? null]);
  }

  /* ── v107 · SMS gateway wizard: read (masked) / write data/sms-config.json ──
     Admin-only. GET never returns a full key; PUT validates, writes 0600 and
     is the ONLY supported writer besides File Manager. Deleting = provider "". */
  if ($route === 'sms/config' && $method === 'GET') {
    need_admin($db);
    $file = __DIR__ . '/data/sms-config.json';
    $raw = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    $mask = function ($v) { $v = (string)$v; return $v === '' ? '' : (strlen($v) <= 4 ? str_repeat('•', strlen($v)) : str_repeat('•', strlen($v) - 4) . substr($v, -4)); };
    $keyOf = is_array($raw) ? ($raw['authkey'] ?? $raw['key'] ?? $raw['token'] ?? '') : '';
    jout(200, [
      'exists' => is_array($raw),
      'writable' => is_writable(dirname($file)),
      'config' => is_array($raw) ? [
        'provider' => (string)($raw['provider'] ?? ''),
        'key' => $mask($keyOf),
        'sender' => (string)($raw['sender_id'] ?? $raw['sender'] ?? $raw['from'] ?? ''),
        'entityId' => (string)($raw['entity_id'] ?? ''),
        'templateId' => (string)($raw['template_id'] ?? ''),
        'domain' => (string)($raw['domain'] ?? 'shivaa.in'),
        'autofill' => (bool)($raw['autofill'] ?? true),
        'message' => (string)($raw['message'] ?? ''),
        'url' => (string)($raw['url'] ?? ''),
        'method' => (string)($raw['method'] ?? ''),
      ] : null,
      'stats' => $db['sms'] ?? null,
      'devMarker' => is_file(__DIR__ . '/data/.otp-dev-mode'),
      'providers' => ['msg91', 'fast2sms', 'apitxt', 'textlocal', 'custom'],
    ]);
  }
  if ($route === 'sms/config' && $method === 'PUT') {
    need_admin($db);
    $b = body_json();
    $provider = strtolower(trim((string)($b['provider'] ?? '')));
    if (!in_array($provider, ['msg91', 'fast2sms', 'apitxt', 'textlocal', 'custom', ''], true)) {
      jout(400, ['error' => 'Unknown provider — pick one from the list']);
    }
    $file = __DIR__ . '/data/sms-config.json';
    if ($provider === '') {
      if (is_file($file)) @unlink($file);
      jout(200, ['ok' => true, 'exists' => false, 'note' => 'Gateway removed — codes fall back to email until you add one.']);
    }
    $key = trim((string)($b['key'] ?? ''));
    if (strpos($key, '•') !== false) $key = '';      // masked echo → refuse
    /* v107 — the wizard shows a masked key; saving other fields must not wipe
       the stored one. Same provider + empty key ⇒ reuse the existing secret. */
    if ($key === '' && is_file($file)) {
      $old = json_decode((string)file_get_contents($file), true);
      if (is_array($old) && ($old['provider'] ?? '') === $provider) {
        $key = (string)($old['authkey'] ?? $old['key'] ?? $old['token'] ?? '');
      }
    }
    if (strlen($key) < 8) jout(400, ['error' => 'Paste the full API key from your gateway dashboard (the saved one is masked on purpose)']);
    $cfg = ['provider' => $provider];
    $keyField  = ['msg91' => 'authkey', 'fast2sms' => 'key', 'apitxt' => 'authkey', 'textlocal' => 'key', 'custom' => ''];
    $sendField = ['fast2sms' => 'sender_id', 'textlocal' => 'sender', 'msg91' => 'sender_id'];
    if ($keyField[$provider] !== '') $cfg[$keyField[$provider]] = substr($key, 0, 128);
    $sender = substr(preg_replace('/[^A-Za-z0-9+ ]/', '', (string)($b['sender'] ?? '')), 0, 16);
    if ($sender !== '' && isset($sendField[$provider])) $cfg[$sendField[$provider]] = $sender;
    $tpl = preg_replace('/[^A-Za-z0-9]/', '', (string)($b['templateId'] ?? ''));
    if ($tpl !== '') $cfg['template_id'] = $tpl;
    $ent = preg_replace('/[^A-Za-z0-9]/', '', (string)($b['entityId'] ?? ''));
    if ($ent !== '') $cfg['entity_id'] = $ent;
    $dom = preg_replace('/[^a-z0-9.\-]/', '', strtolower((string)($b['domain'] ?? 'shivaa.in')));
    $cfg['domain'] = $dom !== '' ? substr($dom, 0, 60) : 'shivaa.in';
    $cfg['autofill'] = (bool)($b['autofill'] ?? true);
    $msg = trim((string)($b['message'] ?? ''));
    if ($msg !== '') $cfg['message'] = substr($msg, 0, 160);
    if ($provider === 'custom') {
      $url = filter_var((string)($b['url'] ?? ''), FILTER_VALIDATE_URL);
      if (!$url) jout(400, ['error' => 'Custom provider needs a full https:// URL with {phone} and {msg} placeholders']);
      $cfg['url'] = substr($url, 0, 300);
      $cfg['method'] = strtoupper((string)($b['method'] ?? 'POST')) === 'GET' ? 'GET' : 'POST';
    }
    if (!is_writable(dirname($file))) jout(500, ['error' => 'data/ is not writable by PHP — set the folder to 755 in File Manager, then retry']);
    $ok = @file_put_contents($file, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    if ($ok === false) jout(500, ['error' => 'Could not write data/sms-config.json']);
    @chmod($file, 0600);
    jout(200, ['ok' => true, 'exists' => true, 'note' => 'Saved. Now send a test SMS to your own mobile — the raw gateway reply appears under the form.']);
  }

  if ($changed) db_save($DB_FILE, $db);
  jout(404, ['error' => 'Unknown API']);
} catch (Throwable $e) {
  // v82 — never send exception internals (file paths, gateway errors,
  // credential fragments) to the browser; record them in a server-side log
  // inside the data/ folder (web-denied) and return a generic message.
  $line = '[' . date('c') . '] ' . $method . ' /' . $route . ' :: '
        . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
  $logFile = __DIR__ . '/data/error-log.txt';
  // v83 — bound the log at ~256 KB: a flood of failures must not fill the disk.
  if (is_file($logFile) && @filesize($logFile) > 262144) {
    @file_put_contents($logFile, substr((string)@file_get_contents($logFile), -131072) . $line, LOCK_EX);
  } else {
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
  }
  jout(500, ['error' => 'Something went wrong on our side — please retry in a moment, or WhatsApp +91 89050 05921.']);
}
