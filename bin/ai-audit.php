<?php
declare(strict_types=1);

/*
 * Ask every tracked question to every connected engine.
 *
 *   php bin/ai-audit.php                     all four units, all questions
 *   php bin/ai-audit.php --unit=3            one unit
 *   php bin/ai-audit.php --max=8             cap the questions (cheap smoke test)
 *   php bin/ai-audit.php --engines=deepseek,gemini
 *   php bin/ai-audit.php --dry-run           what it would ask, and what it would cost
 *   php bin/ai-audit.php --reclassify        redecide "ours" on stored audits, ask nothing
 *   php bin/ai-audit.php --reparse           re-read stored answers against today's register
 *
 * WHY THIS EXISTS
 * ---------------
 * An audit could only be started by clicking "+ New audit" in the
 * browser, which means it only ever ran when somebody was watching, on
 * whichever unit they happened to be looking at, with whatever the
 * dropdown defaulted to -- 8 questions of 35. That is how three of the
 * four units ended up with one thin DeepSeek-only audit each while
 * Gemini, which has a working key, had never been asked anything.
 *
 * A trend needs runs at a regular interval, and the Audits screen plots
 * exactly that, so this has to be schedulable:
 *
 *   0 6 * * 1  php /var/www/html/bin/ai-audit.php
 *
 * Weekly is the right cadence. These models are non-deterministic and
 * personalised; a daily run mostly measures their sampling temperature,
 * and each run costs real money per engine per question.
 *
 * COST
 * ----
 * Questions x engines calls. 35 questions across 3 engines is 105 calls
 * per unit, 420 for all four. On DeepSeek and Gemini Flash that is a
 * few US cents; --dry-run prints the call count before you spend it.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$say = static fn(string $s) => print(date('H:i:s') . '  ' . $s . "\n");

if (!Db::installed()) { fwrite(STDERR, "Schema missing.\n"); exit(1); }
if (!Db::one("SELECT COUNT(*) FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'sl_ai_audit'", [], 0)) {
    fwrite(STDERR, "Run database/005_ai_recall.sql and 006_ai_questions.sql first.\n");
    exit(1);
}

/* ---------------- --reclassify: no engine needed ---------------- */
//
// Before the engine check, deliberately: reattributing answers we
// already hold does not need a working key, and after a key expires is
// exactly when somebody may want to fix the brand register.
// --reparse: re-read stored answers against today's register. Also
// before the engine check, and for a stronger reason than --reclassify:
// this exists precisely for the case where a key has run out and
// somebody wants yesterday's answers re-scored after fixing a brand
// name. It asks no engine anything.
if (isset($opt['reparse'])) {
    $unit = isset($opt['unit']) ? (int)$opt['unit'] : null;
    $r = AiRecall::reparse($unit);
    $say(sprintf('re-read %d answer(s) across %d audit(s); %d new brand mention(s)',
        $r['answers'], $r['audits'], $r['brands_added']));
    foreach (Db::rows("SELECT id, sbu_id, label, visibility FROM sl_ai_audit
                        WHERE state='MEASURED' ORDER BY sbu_id, id") as $a) {
        $say(sprintf('  unit %s  audit %d  visibility %s  %s',
            $a['sbu_id'] ?? '-', (int)$a['id'],
            $a['visibility'] === null ? 'n/a' : $a['visibility'] . '%', $a['label']));
    }
    exit(0);
}

if (isset($opt['reclassify'])) {
    $r = AiRecall::reclassify();
    $say(sprintf('reclassified %d brand mention(s) across %d answer(s) and %d audit(s)',
        $r['mentions'], $r['answers'], $r['audits']));
    foreach (Db::rows("SELECT id, sbu_id, label, visibility FROM sl_ai_audit
                        WHERE state='MEASURED' ORDER BY sbu_id, id") as $a) {
        $say(sprintf('  unit %s  audit %d  visibility %s  %s',
            $a['sbu_id'] ?? '-', (int)$a['id'],
            $a['visibility'] === null ? 'n/a' : $a['visibility'] . '%', $a['label']));
    }
    exit(0);
}

$codes = isset($opt['engines']) && is_string($opt['engines'])
    ? array_values(array_filter(array_map('trim', explode(',', $opt['engines']))))
    : [];
$max   = (int)($opt['max'] ?? 0);
$units = isset($opt['unit'])
    ? [(int)$opt['unit']]
    : array_map('intval', array_column(
        Db::rows("SELECT DISTINCT sbu_id FROM sl_market WHERE sbu_id IS NOT NULL ORDER BY sbu_id"), 'sbu_id'));

/* ---------------- which engines are actually usable ---------------- */

$engines = AiEngine::active();
if ($codes) {
    $engines = array_values(array_filter($engines,
        static fn($e) => in_array((string)$e['code'], $codes, true)));
}
if (!$engines) {
    fwrite(STDERR, "No answer engine is switched on. Add an API key on Setup, or check --engines.\n");
    fwrite(STDERR, "Engines on file:\n");
    foreach (AiEngine::all() as $e) {
        fwrite(STDERR, sprintf("  %-12s %-9s %s\n", $e['code'], $e['status'],
            trim((string)$e['last_error']) !== '' ? 'last error: ' . $e['last_error'] : ''));
    }
    exit(1);
}
$say(count($engines) . ' engine(s): ' . implode(', ', array_column($engines, 'code')));

/* ---------------- --dry-run: cost before spend ---------------- */

if (isset($opt['dry-run'])) {
    $total = 0;
    foreach ($units as $u) {
        $sql = "SELECT COUNT(*) FROM sl_ai_question WHERE status='ACTIVE' AND (sbu_id IS NULL OR sbu_id = ?)";
        $q = (int)Db::one($sql, [$u], 0);
        if ($max > 0) $q = min($q, $max);
        $calls = $q * count($engines);
        $total += $calls;
        $say(sprintf('unit %d: %d question(s) x %d engine(s) = %d call(s)',
            $u, $q, count($engines), $calls));
    }
    $say("$total call(s) in total. Nothing was asked.");
    exit(0);
}

/* ---------------- run ---------------- */

// Two audits writing answers at once would interleave into one run's
// figures and double somebody's visibility. Same guard as the sweep.
$lockFile = SL_ROOT . '/storage/.aiaudit.lock';
if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0770, true);
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) { $say('already running'); exit(0); }

$failed = 0;
try {
    foreach ($units as $u) {
        $name = (string)Db::one("SELECT name FROM sl_market WHERE sbu_id = ? LIMIT 1", [$u], '') ?: "unit $u";
        $say("---- business unit $u ----");

        // Isolated per unit. runAudit() already survives a dead engine
        // and a bad answer, but a database hiccup or an out-of-memory
        // parse would otherwise abandon every unit after this one -- and
        // the later units are not the ones with the problem.
        try {
            $r = AiRecall::runAudit($u, $codes, $max,
                sprintf('Scheduled audit, unit %d, %s', $u, date('j M Y')));
        } catch (Throwable $e) {
            $failed++;
            $say('  FAILED: ' . $e->getMessage() . ' — carrying on with the next unit');
            Db::run("UPDATE sl_ai_audit SET state='FAILED', finished_at=NOW()
                      WHERE sbu_id = ? AND state='RUNNING'", [$u]);
            continue;
        }

        if (!$r['ok']) {
            $failed++;
            $say('  FAILED: ' . (implode('; ', array_slice($r['errors'], 0, 3)) ?: 'no answers collected'));
            continue;
        }

        $a = Db::row("SELECT visibility, questions_n FROM sl_ai_audit WHERE id = ?", [$r['audit_id']]) ?: [];
        $say(sprintf('  audit %d: %d answer(s) to %d question(s), visibility %s',
            $r['audit_id'], $r['answers'], (int)($a['questions_n'] ?? 0),
            $a['visibility'] === null ? 'n/a' : $a['visibility'] . '%'));

        // Errors are per call, so a run can be 95% fine and still have
        // a handful. Showing the first few is more use than a count.
        foreach (array_slice(array_unique($r['errors']), 0, 5) as $e) echo "  ! $e\n";
    }

    $say($failed > 0 ? "$failed unit(s) collected nothing" : 'all units measured');
    exit($failed > 0 ? 2 : 0);

} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
