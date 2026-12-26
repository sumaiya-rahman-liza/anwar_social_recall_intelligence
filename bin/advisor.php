<?php
declare(strict_types=1);

/*
 * Re-derive every Advisor finding, from the command line.
 *
 *   php bin/advisor.php
 *
 * Scheduled at the tail of the Saturday batch (21:00 Dhaka), after
 * the sync, the website watch and the AI audit have all written
 * their week -- so the findings ledger always reflects the freshest
 * data a reader will see on Sunday. The Advisor screen also
 * re-derives on view when its newest finding is older than six
 * hours; this run just guarantees the batch ends with the ledger
 * current.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$say = static fn(string $s) => print(date('H:i:s') . '  ' . $s . "\n");

if (!Db::installed()) { fwrite(STDERR, "Schema missing.\n"); exit(1); }
if (!Db::one("SELECT COUNT(*) FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'sl_insight'", [], 0)) {
    fwrite(STDERR, "Run database/016_insights.sql first.\n");
    exit(1);
}

$r = Advisor::sweep();
$say($r['written'] . ' finding(s) written or refreshed.');
