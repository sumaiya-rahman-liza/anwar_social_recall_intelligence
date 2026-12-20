<?php
declare(strict_types=1);

/*
 * The office bridge: real own-Facebook data into this portal.
 *
 * The marketing app on the office network holds the five Anwar
 * Facebook Pages' posts, true reach and classified comments in
 * aop_mkt (dm_* tables). That database is not reachable from the
 * cloud, so tools/bridge_push.php -- run on the office box, where
 * aop_mkt IS reachable -- posts those rows here, and this endpoint
 * applies them to the local aop_mkt stand-in that this portal reads.
 *
 *   POST ?token=<API_TOKEN>
 *   Content-Encoding: gzip
 *   body: lines of "INSERT [IGNORE] INTO `table` VALUES (...);"
 *
 * Deliberately narrow:
 *   - Only whitelisted tables are accepted, and only INSERTs. A
 *     payload that tries anything else is rejected whole.
 *   - Token auth only; nothing here trusts a session.
 *   - Rows are INSERT IGNORE'd, so a repeated push converges instead
 *     of doubling.
 */

require __DIR__ . '/../app/bootstrap.php';

header('Content-Type: application/json');

$token = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''));
$expected = Env::get('API_TOKEN', '');
if ($expected === '' || !hash_equals($expected, $token)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not authorised. Set API_TOKEN in .env and pass ?token= the same value.']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only.']);
    exit;
}

$raw = (string)file_get_contents('php://input');
if ($raw === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Empty body.']);
    exit;
}

$sql = @gzdecode($raw);
if ($sql === false) {
    // Accept an uncompressed body too, for testing by hand.
    $sql = $raw;
}

$whitelist = [
    'users' => true, 'sbu' => true, 'roles' => true, 'divisions' => true,
    'dm_pages' => true, 'dm_posts' => true, 'dm_post_stats' => true,
    'dm_page_stats' => true, 'dm_comments' => true,
    // The collection relay (tools/relay_push.php) mirrors these: real
    // YouTube posts collected where YouTube allows the collector's IP.
    'sl_channel' => true, 'sl_content' => true, 'sl_content_metric' => true, 'sl_mention' => true,
];

// REPLACE is allowed only here, where the office/local copy must win
// wholesale. dm_* rows converge with INSERT IGNORE instead.
$replaceable = ['users', 'sbu', 'roles', 'divisions', 'sl_channel'];

// The dm_* stand-in tables do not exist on a fresh install, so the
// pusher ships their CREATE TABLE IF NOT EXISTS along with the rows.
// Only these five may be created, only with IF NOT EXISTS, and no
// DROP/ALTER/DELETE is ever accepted.
$creatable = ['dm_pages', 'dm_posts', 'dm_post_stats', 'dm_page_stats', 'dm_comments'];

// Split into statements and refuse anything that is not an INSERT
// (or a REPLACE into the shared office tables) or a whitelisted
// CREATE TABLE IF NOT EXISTS. This is the entire security model.
$stmts = [];
foreach (preg_split('/;\s*\r?\n/', $sql) as $part) {
    $part = trim($part);
    if ($part === '') continue;

    if (preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([a-z_]+)`?/i', $part, $m)) {
        $tbl = strtolower($m[1]);
        if (!in_array($tbl, $creatable, true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => "Rejected: may not create table: {$tbl}"]);
            exit;
        }
        $stmts[] = [$tbl, $part];
        continue;
    }

    if (preg_match('/^(?:INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO)\s+`?([a-z_]+)`?/i', $part, $m)) {
        $tbl = strtolower($m[1]);
        if (!isset($whitelist[$tbl])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => "Rejected: table not whitelisted: {$tbl}"]);
            exit;
        }
        $isReplace = stripos($part, 'REPLACE') === 0;
        if ($isReplace && !in_array($tbl, $replaceable, true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => "Rejected: REPLACE is not allowed into {$tbl}"]);
            exit;
        }
        $stmts[] = [$tbl, $part];
        continue;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Rejected: statement is neither INSERT nor a whitelisted CREATE: ' . mb_substr($part, 0, 80)]);
    exit;
}

$mkt = Db::mkt();
if ($mkt === null) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Local aop_mkt stand-in is not reachable: ' . Db::mktReason()]);
    exit;
}

// sl_* tables live in the portal's own database; everything else
// (users/sbu/roles/divisions/dm_*) in the aop_mkt stand-in.
$portal = Db::pdo();

$applied = 0;
$byTable = [];
try {
    $portal->beginTransaction();
    $mkt->beginTransaction();
    foreach ($stmts as [$tbl, $stmt]) {
        $conn = str_starts_with($tbl, 'sl_') ? $portal : $mkt;
        $n = $conn->exec($stmt);
        if ($n === false) {
            $err = implode(' ', $conn->errorInfo());
            throw new RuntimeException("{$tbl}: {$err}");
        }
        $applied += $n;
        $byTable[$tbl] = ($byTable[$tbl] ?? 0) + $n;
    }
    $portal->commit();
    $mkt->commit();
} catch (Throwable $e) {
    if ($portal->inTransaction()) $portal->rollBack();
    if ($mkt->inTransaction()) $mkt->rollBack();
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

echo json_encode(['ok' => true, 'rows' => $applied, 'tables' => $byTable]);
