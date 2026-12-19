<?php
declare(strict_types=1);

/*
 * JSON, for the weekly report and for anything that wants to chart this
 * data elsewhere.
 *
 *   api.php?r=summary
 *   api.php?r=sov&market=12&month=2026-12[&platform=YOUTUBE]
 *   api.php?r=brand&id=7
 *   api.php?r=channels[&platform=YOUTUBE][&access=UNRESOLVED]
 *   api.php?r=coverage
 *   api.php?r=health
 *
 * Auth is either a signed-in session or ?token=, matching the pattern
 * the marketing app's rest.php already uses so a scheduled job can read
 * this without a browser.
 *
 * Every response carries a `provenance` block. That is not decoration:
 * a figure leaving this portal loses the badges the HTML screens put
 * next to it, and a reach number that arrives in a spreadsheet with no
 * note about how it was obtained will be read as measured. The block is
 * what stops that.
 */

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/** Answer and stop. Always JSON, even for a failure -- a caller that
 *  gets HTML back from an API endpoint cannot report what went wrong. */
function out(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/* ---------------- auth ---------------- */
$token = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''));
$expected = Env::get('API_TOKEN', '');
$authed = false;

if ($token !== '' && $expected !== '' && hash_equals($expected, $token)) {
    $authed = true;
} else {
    // Fall back to a browser session.
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('SLSESS');
        session_start();
    }
    Auth::boot();
    $authed = Auth::check();
}

if (!$authed) {
    out(['ok' => false, 'error' => 'Not authorised. Sign in, or pass ?token= matching API_TOKEN in .env.'], 401);
}

if (!Db::installed()) {
    out(['ok' => false, 'error' => 'The schema is not in place. Run database/001_schema.sql.'], 503);
}

$scope = Auth::check() ? Auth::scope() : [];     // a token sees everything

/** The block that travels with every figure. */
function provenance(array $platforms = ['FACEBOOK', 'YOUTUBE', 'INSTAGRAM']): array
{
    $p = [];
    foreach ($platforms as $plat) {
        $p[$plat] = [
            'confidence' => ReachModel::confidence($plat),
            'note'       => ReachModel::caveat($plat),
        ];
    }
    return [
        'reach_measured_for' => 'Anwar channels only. Read from the account\'s own insights.',
        'reach_estimated_for' => 'Every competitor. No platform publishes a rival\'s reach; these '
                              . 'figures are modelled from public engagement and must not be '
                              . 'reported as measured.',
        'engagement' => 'Measured for all brands, ours and theirs. Public on every platform.',
        'per_platform' => $p,
    ];
}

$r = (string)($_GET['r'] ?? 'summary');

switch ($r) {

case 'summary':
    $month = date('Y-m-01');
    out([
        'ok' => true,
        'generated_at' => date('c'),
        'month' => substr($month, 0, 7),
        'registry' => BrandRegistry::summary($scope),
        'markets' => array_map(static fn($m) => [
            'id' => (int)$m['id'],
            'name' => $m['name'],
            'brands' => (int)$m['brands'],
            'tracked' => (int)$m['brands_tracked'],
            'coverage_pct' => $m['coverage_pct'] === null ? null : (float)$m['coverage_pct'],
        ], BrandRegistry::markets($scope)),
        'provenance' => provenance(),
    ]);

case 'sov':
    $marketId = (int)($_GET['market'] ?? 0);
    if (!$marketId) out(['ok' => false, 'error' => 'market is required.'], 400);
    $market = BrandRegistry::market($marketId);
    if (!$market) out(['ok' => false, 'error' => 'No such market.'], 404);
    if ($scope && $market['sbu_id'] !== null && !in_array((int)$market['sbu_id'], $scope, true)) {
        out(['ok' => false, 'error' => 'That market belongs to another business unit.'], 403);
    }

    $month = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}/', (string)$_GET['month'])
           ? date('Y-m-01', strtotime((string)$_GET['month'] . '-01'))
           : date('Y-m-01');
    $platform = strtoupper((string)($_GET['platform'] ?? 'ALL'));
    $rows = ShareOfVoice::table($marketId, $month, $platform);

    out([
        'ok' => true,
        'market' => ['id' => $marketId, 'name' => $market['name'],
                     'coverage_pct' => $market['coverage_pct'] === null ? null : (float)$market['coverage_pct'],
                     'brands_untracked' => (int)($market['brands_blind'] ?? 0)],
        'month' => substr($month, 0, 7),
        'platform' => $platform,
        // The caveat is a field, not a footnote, so a consumer cannot
        // drop it by accident.
        'warning' => ShareOfVoice::warning(
            $market['coverage_pct'] === null ? null : (float)$market['coverage_pct'],
            (int)($market['brands_blind'] ?? 0)),
        'rows' => array_map(static fn($x) => [
            'brand_id' => (int)$x['brand_id'],
            'brand' => $x['brand_name'],
            'company' => $x['company'],
            'is_anwar' => $x['kind'] === 'OWN',
            'followers' => $x['followers'] === null ? null : (int)$x['followers'],
            'posts' => (int)$x['posts'],
            'engagement' => (int)$x['engagement'],
            'engagement_share_pct' => $x['sov_pct'] === null ? null : (float)$x['sov_pct'],
            'reach_measured' => $x['reach_known'] === null ? null : (int)$x['reach_known'],
            'reach_estimated' => $x['reach_est'] === null ? null : (int)$x['reach_est'],
            'reach_share_pct' => $x['reach_sov_pct'] === null ? null : (float)$x['reach_sov_pct'],
        ], $rows),
        'provenance' => provenance(),
    ]);

case 'brand':
    $id = (int)($_GET['id'] ?? 0);
    $b = $id ? BrandRegistry::brand($id) : null;
    if (!$b) out(['ok' => false, 'error' => 'No such brand.'], 404);
    if ($b['kind'] === 'OWN' && $scope && $b['sbu_id'] !== null
        && !in_array((int)$b['sbu_id'], $scope, true)) {
        out(['ok' => false, 'error' => 'That brand belongs to another business unit.'], 403);
    }
    out([
        'ok' => true,
        'brand' => ['id' => (int)$b['id'], 'name' => $b['name'], 'company' => $b['company'],
                    'is_anwar' => $b['kind'] === 'OWN', 'tier' => $b['tier'],
                    'data_quality_note' => $b['notes']],
        'channels' => array_map(static fn($c) => [
            'platform' => $c['platform'],
            'access' => $c['access'],
            'tracked' => $c['access'] !== 'UNRESOLVED',
            'verified' => (bool)$c['verified'],
            'handle' => $c['handle'],
            'url' => $c['url'],
            'followers' => $c['followers'] === null ? null : (int)$c['followers'],
            'lifetime_views' => $c['lifetime_views'] === null ? null : (int)$c['lifetime_views'],
            'last_sync_at' => $c['last_sync_at'],
            'last_error' => $c['last_error'],
        ], BrandRegistry::channels($id)),
        'provenance' => provenance(),
    ]);

case 'channels':
    $platform = isset($_GET['platform']) ? strtoupper((string)$_GET['platform']) : null;
    $access   = isset($_GET['access']) ? strtoupper((string)$_GET['access']) : null;
    out([
        'ok' => true,
        'channels' => array_map(static fn($c) => [
            'channel_id' => (int)$c['channel_id'],
            'brand' => $c['brand_name'],
            'is_anwar' => $c['brand_kind'] === 'OWN',
            'platform' => $c['platform'],
            'access' => $c['access'],
            'handle' => $c['handle'],
            'followers' => $c['followers'] === null ? null : (int)$c['followers'],
            'last_sync_at' => $c['last_sync_at'],
        ], BrandRegistry::channels(null, $platform, $access)),
    ]);

case 'coverage':
    out([
        'ok' => true,
        'note' => 'Coverage is the share of each market\'s brands we hold an account for. '
                . 'Read it before quoting any share-of-voice figure: a share computed over '
                . 'half a market is a share of half a market.',
        'markets' => Db::rows("SELECT * FROM sl_v_coverage ORDER BY coverage_pct"),
        'untracked' => array_map(static fn($g) => [
            'brand' => $g['brand_name'], 'platform' => $g['platform'],
            'competitor_data_available' => $g['rival_grade'],
        ], BrandRegistry::gaps($scope)),
    ]);

case 'health':
    out([
        'ok' => true,
        'collectors' => SyncRunner::health(),
        'marketing_db' => Db::mkt() !== null ? 'reachable' : Db::mktReason(),
        'reach_models' => Db::rows("SELECT platform, k_engagement, k_follower, sample_n, r2,
                                           calibrated_at, note
                                      FROM sl_reach_model WHERE is_current = 1 ORDER BY platform"),
        'recent_runs' => SyncRunner::recentRuns(5),
    ]);

default:
    out(['ok' => false, 'error' => "Unknown route '$r'.",
         'routes' => ['summary', 'sov', 'brand', 'channels', 'coverage', 'health']], 400);
}
