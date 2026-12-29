<?php
declare(strict_types=1);

/*
 * The Fanpage Karma back door for robots.
 *
 * watch.php's import form is for a person with a browser and a login.
 * This endpoint is for the morning automation on the office machine:
 * it exports the FPK dashboard with the user's own session, then
 * POSTs the CSVs here with the same API_TOKEN the YouTube relay and
 * the agent doorbell already use. Same parser, same tables -- only
 * the courier changed.
 *
 *   POST ?token=<API_TOKEN>
 *     multipart: one or many files under csv[] (or any file fields)
 *     or raw body: a single CSV with Content-Type text/csv
 *
 * Answers JSON with one importFpkCsv() result per file.
 */

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

header('Content-Type: application/json');

$token = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''));
$expected = Env::get('API_TOKEN', '');
if ($expected === '' || !hash_equals($expected, $token)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not authorised.']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only.']);
    exit;
}

$results = [];

foreach ($_FILES as $field => $file) {
    $names = is_array($file['name']) ? $file['name'] : [$file['name']];
    $tmps  = is_array($file['tmp_name']) ? $file['tmp_name'] : [$file['tmp_name']];
    $errs  = is_array($file['error']) ? $file['error'] : [$file['error']];
    foreach ($names as $i => $name) {
        if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            continue;
        }
        $csv = (string)file_get_contents($tmps[$i]);
        $results[$name !== '' ? $name : $field . '#' . $i] = FbWatch::importFpkCsv($csv);
    }
}

if ($results === []) {
    $raw = (string)file_get_contents('php://input');
    if (trim($raw) !== '') {
        $results['body'] = FbWatch::importFpkCsv($raw);
    }
}

if ($results === []) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No CSV received. Send files as csv[] or a raw text/csv body.']);
    exit;
}

echo json_encode(['ok' => true, 'imported' => $results]);
