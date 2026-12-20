<?php
declare(strict_types=1);

/*
 * The office end of the bridge. Run this on the marketing box (the one
 * whose PHP can read aop_mkt on 192.168.100.33):
 *
 *   php tools/bridge_push.php \
 *       --endpoint=https://174.138.29.159.nip.io/import.php \
 *       --token=<API_TOKEN from the portal's .env>
 *
 * It reads the marketing app's own database and pushes the rows the
 * portal mirrors -- the five Facebook Pages' posts, their TRUE reach,
 * the classified comments, and the staff logins -- as gzipped INSERTs
 * to the portal's import endpoint. Nothing is ever deleted remotely;
 * every push converges on INSERT IGNORE.
 *
 * Schedule it hourly on the marketing box (Windows Task Scheduler) and
 * the cloud portal carries real own-page numbers within one hour of the
 * marketing app collecting them.
 *
 * Config comes from the marketing app's .env (DB_*, MKT_*), so this
 * file holds no credentials of its own.
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}

$say = static function (string $s) { fwrite(STDOUT, $s . PHP_EOL); };

$endpoint = (string)($opt['endpoint'] ?? '');
$token    = (string)($opt['token'] ?? '');
$days     = (int)($opt['days'] ?? 120);
$envPath  = (string)($opt['env'] ?? dirname(__DIR__) . '/../../marketing/.env');

if ($endpoint === '' || $token === '') {
    fwrite(STDERR, "Usage: php tools/bridge_push.php --endpoint=URL --token=API_TOKEN [--days=120] [--env=/path/to/marketing/.env]\n");
    exit(2);
}

$env = [];
if (is_readable($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $eq = strpos($line, '=');
        if ($eq === false) continue;
        $env[trim(substr($line, 0, $eq))] = trim(substr($line, $eq + 1), " \t\"'");
    }
} else {
    fwrite(STDERR, "Cannot read {$envPath}\n");
    exit(2);
}

$host = $env['MKT_DB_HOST'] ?? ($env['DB_HOST'] ?? '127.0.0.1');
$port = (int)($env['MKT_DB_PORT'] ?? ($env['DB_PORT'] ?? 3306));
$name = $env['MKT_DB_NAME'] ?? ($env['DB_NAME'] ?? 'aop_mkt');
$user = $env['MKT_DB_USER'] ?? ($env['DB_USER'] ?? 'root');
$pass = $env['MKT_DB_PASS'] ?? ($env['DB_PASS'] ?? '');

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
        $user, $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
} catch (Throwable $e) {
    fwrite(STDERR, "aop_mkt unreachable: " . $e->getMessage() . "\n");
    exit(1);
}

// Fixed column lists for the shared office tables: only what the
// portal actually reads, so a wider office schema cannot collide
// with the portal's own stand-in columns. These converge with
// REPLACE -- the office copy is the one that must win.
$fixedTables = [
    'users'     => ['id', 'staff_id', 'full_name', 'password_hash', 'role_id',
                    'division_id', 'sbu_id', 'is_super_admin', 'approval_status', 'status'],
    'sbu'       => ['id', 'code', 'name', 'short_name', 'logo_file', 'accent',
                    'code_prefix', 'status', 'sort_order'],
    'roles'     => ['id', 'name'],
    'divisions' => ['id', 'code', 'name', 'is_national'],
];

// dm_* tables are mirrored whole, and the portal's stand-in needs
// their schema too, so SHOW CREATE TABLE goes along with the rows.
$mirrorTables = [
    'dm_pages'      => null,
    'dm_posts'      => 'created_time',
    'dm_post_stats' => 'snap_date',
    'dm_page_stats' => 'snap_date',
    'dm_comments'   => 'created_time',
];

$sqlOut = '';
$rows = 0;
$byTable = [];

foreach ($fixedTables as $tbl => $cols) {
    if (!$pdo->query("SHOW TABLES LIKE '{$tbl}'")->fetchColumn()) {
        $say("skip {$tbl} (absent)");
        continue;
    }
    $n = 0;
    $sel = $pdo->query("SELECT `" . implode('`,`', $cols) . "` FROM `{$tbl}`");
    while ($row = $sel->fetch(PDO::FETCH_NUM)) {
        $vals = [];
        foreach ($row as $v) {
            $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
        }
        $sqlOut .= "REPLACE INTO `{$tbl}` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', $vals) . ");\n";
        $n++;
    }
    $say("{$tbl}: {$n} row(s)");
    $rows += $n;
    $byTable[$tbl] = $n;
}

foreach ($mirrorTables as $tbl => $dateCol) {
    if (!$pdo->query("SHOW TABLES LIKE '{$tbl}'")->fetchColumn()) {
        $say("skip {$tbl} (absent)");
        continue;
    }

    $create = $pdo->query("SHOW CREATE TABLE `{$tbl}`")->fetch(PDO::FETCH_NUM)[1];
    $create = preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', (string)$create, 1);
    if (preg_match('/AUTO_INCREMENT=\d+/', $create)) {
        $create = preg_replace('/\s*AUTO_INCREMENT=\d+/', '', $create);
    }
    $sqlOut .= $create . ";\n";

    $cols = [];
    foreach ($pdo->query("DESCRIBE `{$tbl}`") as $f) $cols[] = $f['Field'];
    if (!$cols) { $say("skip {$tbl} (no columns)"); continue; }

    $where = '';
    if ($dateCol !== null) {
        $where = " WHERE `{$dateCol}` >= (NOW() - INTERVAL {$days} DAY)";
    }

    $sel = $pdo->query("SELECT `" . implode('`,`', $cols) . "` FROM `{$tbl}`{$where}");
    $n = 0;
    while ($row = $sel->fetch(PDO::FETCH_NUM)) {
        $vals = [];
        foreach ($row as $v) {
            $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
        }
        $sqlOut .= "INSERT IGNORE INTO `{$tbl}` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', $vals) . ");\n";
        $n++;
    }
    $say("{$tbl}: {$n} row(s)");
    $rows += $n;
    $byTable[$tbl] = $n;
}

if ($rows === 0) {
    $say('nothing to push; not contacting the portal');
    exit(0);
}

$body = (string)gzencode($sqlOut, 6);
$ch = curl_init(rtrim($endpoint, '/') . '/?token=' . rawurlencode($token));
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: gzip'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 120,
    CURLOPT_CONNECTTIMEOUT => 20,
]);
$resp = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

if ($resp === false) {
    fwrite(STDERR, "push failed: {$err}\n");
    exit(1);
}

$j = json_decode((string)$resp, true);
if ($code !== 200 || !($j['ok'] ?? false)) {
    fwrite(STDERR, "portal rejected the push (HTTP {$code}): " . ($j['error'] ?? mb_substr((string)$resp, 0, 200)) . "\n");
    exit(1);
}

$say(sprintf('pushed %d row(s) in %d statement(s); portal applied %d', $rows, count($byTable), (int)$j['rows']));
exit(0);
