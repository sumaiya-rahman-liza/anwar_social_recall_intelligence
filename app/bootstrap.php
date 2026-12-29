<?php
declare(strict_types=1);

/*
 * Anwar Social Listening -- one entry point for every script.
 *
 *   public/*.php   require this, get a session and a signed-in user
 *   bin/*.php      require this with NO_SESSION_REQUEST defined
 *
 * Raw PHP and explicit requires, no Composer -- the same house rule
 * the marketing app follows, for the same reason: the server is
 * reached by FTP only, so anything that needs a `composer install`
 * cannot be installed.
 */

if (!defined('SL_ROOT')) {
    define('SL_ROOT', dirname(__DIR__));
}

mb_internal_encoding('UTF-8');
date_default_timezone_set('Asia/Dhaka');

// APP_DEBUG=true on the marketing box prints PHP warnings into the
// response body, which breaks every JSON endpoint it touches. This
// portal never does that: warnings go to the log, and a JSON route
// that fails answers with JSON.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', SL_ROOT . '/storage/logs/php-error.log');
error_reporting(E_ALL);

require __DIR__ . '/Core/Env.php';
require __DIR__ . '/Core/Db.php';
require __DIR__ . '/Core/Crypto.php';
require __DIR__ . '/Core/Http.php';
require __DIR__ . '/Core/Mailer.php';
require __DIR__ . '/Core/GoogleToken.php';
require __DIR__ . '/Core/Auth.php';
require __DIR__ . '/Core/Unit.php';
require __DIR__ . '/Templates/Chart.php';
require __DIR__ . '/Listen/BrandRegistry.php';
require __DIR__ . '/Listen/ReachModel.php';
require __DIR__ . '/Listen/ShareOfVoice.php';
require __DIR__ . '/Listen/Insights.php';
require __DIR__ . '/Listen/AlertEngine.php';
require __DIR__ . '/Listen/AiEngine.php';
require __DIR__ . '/Listen/AiRecall.php';
require __DIR__ . '/Listen/CompetitorDiscovery.php';
require __DIR__ . '/Listen/Collectors/Collector.php';
require __DIR__ . '/Listen/Collectors/YouTubeCollector.php';
require __DIR__ . '/Listen/Collectors/YouTubeListenCollector.php';
require __DIR__ . '/Listen/Collectors/YouTubeFeedCollector.php';
require __DIR__ . '/Listen/Collectors/NewsCollector.php';
require __DIR__ . '/Listen/Collectors/FacebookOwnCollector.php';
require __DIR__ . '/Listen/Collectors/FacebookPublicCollector.php';
require __DIR__ . '/Listen/Collectors/InstagramCollector.php';
require __DIR__ . '/Listen/Collectors/ManualCollector.php';
require __DIR__ . '/Listen/Collectors/MktBridgeCollector.php';
require __DIR__ . '/Listen/SiteWatch.php';
require __DIR__ . '/Listen/Advisor.php';
require __DIR__ . '/Listen/ReplyAgent.php';
require __DIR__ . '/Listen/FbWatch.php';
require __DIR__ . '/Listen/SyncRunner.php';

Env::load(SL_ROOT . '/.env');
// Local overrides, if present. Keys kept landing in .env.local and
// nothing read it; see Env::load() for the layering rules.
Env::load(SL_ROOT . '/.env.local');

// A strict script policy, for an unusual reason as much as the usual
// one. Endpoint security on the office machines (Kaspersky) MITMs the
// TLS and injects its own script into every page -- and on this
// portal that script was EATING CLICKS: Read now, Search, Track this
// site would randomly do nothing, with no error anywhere. With this
// header the browser refuses any script that is not ours, injected or
// otherwise, and the clicks reach the page again. 'unsafe-inline'
// because the shell's own script is inline; img-src https: because
// site profiles show rivals' logos from their own domains.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; "
         . "style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; "
         . "connect-src 'self'; frame-ancestors 'self'; form-action 'self'");
}

if (!defined('NO_SESSION_REQUEST')) {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('SLSESS');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => (($_SERVER['HTTPS'] ?? '') === 'on'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
    Auth::boot();
}
