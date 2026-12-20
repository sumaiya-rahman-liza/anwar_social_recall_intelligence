<?php
declare(strict_types=1);

/*
 * The collection relay: real YouTube rows from a network YouTube
 * allows, into the cloud portal.
 *
 * YouTube serves its public channel feeds from residential/office
 * networks but answers 503 to datacenter IPs -- which the cloud
 * portal runs on. So the collection runs where it is allowed (the
 * office, or this machine) and the rows are mirrored here:
 *
 *   docker exec anwar-social-listening-app-1 \
 *     php tools/relay_push.php \
 *       --endpoint=https://174.138.29.159.nip.io/import.php \
 *       --token=<API_TOKEN>
 *
 * Only real YouTube rows travel: linked channel rows, their videos,
 * their metrics and their VERIFIED mentions. Demo rows never do.
 * The portal converges with INSERT IGNORE / REPLACE, so it can be
 * run hourly and changes nothing it has already.
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$say = static fn(string $s) => fwrite(STDOUT, $s . PHP_EOL);

$endpoint = (string)($opt['endpoint'] ?? '');
$token    = (string)($opt['token'] ?? '');
if ($endpoint === '' || $token === '') {
    fwrite(STDERR, "Usage: php tools/relay_push.php --endpoint=URL --token=API_TOKEN\n");
    exit(2);
}

$host = (string)($opt['dbhost'] ?? getenv('DB_HOST') ?: 'db');
$port = (int)($opt['dbport'] ?? getenv('DB_PORT') ?: 3306);
$name = (string)($opt['dbname'] ?? getenv('DB_NAME') ?: 'anwar_social');
$user = (string)($opt['dbuser'] ?? getenv('DB_USER') ?: 'anwar');
$pass = (string)($opt['dbpass'] ?? getenv('DB_PASS') ?: '');

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
        $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    fwrite(STDERR, "local DB unreachable: " . $e->getMessage() . "\n");
    exit(1);
}

$sqlOut = '';
$rows = 0;
$byTable = [];

$emit = static function (string $tbl, array $cols, array $row, bool $replace) use (&$sqlOut, &$rows, &$byTable): void {
    $vals = [];
    foreach ($row as $v) {
        $vals[] = $v === null ? 'NULL' : "'" . str_replace(
            ["\\", "'"], ["\\\\", "\\'"], (string)$v) . "'";
    }
    $verb = $replace ? 'REPLACE INTO' : 'INSERT IGNORE INTO';
    $sqlOut .= "{$verb} `{$tbl}` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', $vals) . ");\n";
    $rows++;
    $byTable[$tbl] = ($byTable[$tbl] ?? 0) + 1;
};

$colsOf = static function (PDO $pdo, string $tbl): array {
    $cols = [];
    foreach ($pdo->query("DESCRIBE `{$tbl}`") as $f) $cols[] = $f['Field'];
    return $cols;
};

// 1. Linked YouTube channels, wholesale (the cloud copy must match).
$chCols = $colsOf($pdo, 'sl_channel');
$sel = $pdo->query("SELECT `" . implode('`,`', $chCols) . "` FROM sl_channel
                     WHERE platform='YOUTUBE' AND external_id <> ''");
$ids = [];
foreach ($sel as $row) {
    $emit('sl_channel', $chCols, $row, true);
    $ids[] = (int)$row['id'];
}
$say('channels: ' . count($ids));
if (!$ids) {
    $say('no linked YouTube channels locally; nothing to relay');
    exit(0);
}

// 2. Their videos.
$ctCols = $colsOf($pdo, 'sl_content');
$ph = implode(',', array_fill(0, count($ids), '?'));
$sel = $pdo->prepare("SELECT `" . implode('`,`', $ctCols) . "` FROM sl_content
                       WHERE platform='YOUTUBE' AND channel_id IN ({$ph})");
$sel->execute($ids);
$contentIds = [];
foreach ($sel as $row) {
    $emit('sl_content', $ctCols, $row, false);
    $contentIds[] = (int)$row['id'];
}
$say('videos: ' . count($contentIds));

// 3. Their metrics.
if ($contentIds) {
    $mCols = $colsOf($pdo, 'sl_content_metric');
    $ph2 = implode(',', array_fill(0, count($contentIds), '?'));
    $sel = $pdo->prepare("SELECT `" . implode('`,`', $mCols) . "` FROM sl_content_metric
                           WHERE content_id IN ({$ph2})");
    $sel->execute($contentIds);
    foreach ($sel as $row) $emit('sl_content_metric', $mCols, $row, false);
    $say('metrics: ' . ($byTable['sl_content_metric'] ?? 0));
}

// 4. Their VERIFIED mentions (never demo rows).
$mCols = $colsOf($pdo, 'sl_mention');
$sel = $pdo->query("SELECT `" . implode('`,`', $mCols) . "` FROM sl_mention
                     WHERE platform='YOUTUBE' AND source_kind='YT_FEED' AND is_demo=0");
foreach ($sel as $row) $emit('sl_mention', $mCols, $row, false);
$say('mentions: ' . ($byTable['sl_mention'] ?? 0));

if ($rows === 0) { $say('nothing to relay'); exit(0); }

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

if ($resp === false) { fwrite(STDERR, "relay failed: {$err}\n"); exit(1); }
$j = json_decode((string)$resp, true);
if ($code !== 200 || !($j['ok'] ?? false)) {
    fwrite(STDERR, "portal rejected the relay (HTTP {$code}): " . ($j['error'] ?? mb_substr((string)$resp, 0, 200)) . "\n");
    exit(1);
}
$say(sprintf('relayed %d row(s) (%s); portal applied %d', $rows, implode(', ', array_map(
    static fn($t, $n) => "{$t}:{$n}", array_keys($byTable), $byTable)), (int)$j['rows']));
exit(0);
