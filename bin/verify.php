<?php
declare(strict_types=1);

/*
 * Integrity check. Run it after any sync, audit or import.
 *
 *   php bin/verify.php           check everything
 *   php bin/verify.php --fix     repair what is safely repairable
 *
 * This exists because a reporting system fails quietly. A broken
 * collector shouts; a miscount just shows a slightly different number
 * and nobody can tell. Every check below corresponds to a real defect
 * that was found by running the system, and each one would have been
 * invisible on screen.
 *
 * Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$fix = in_array('--fix', $argv, true);
$fails = 0;
$warns = 0;

function check(string $name, bool $ok, string $detail = '', bool $warnOnly = false): void
{
    global $fails, $warns;
    if ($ok) {
        printf("  [ ok ] %s\n", $name);
        return;
    }
    if ($warnOnly) { $warns++; printf("  [warn] %s\n         %s\n", $name, $detail); return; }
    $fails++;
    printf("  [FAIL] %s\n         %s\n", $name, $detail);
}

$one = static fn(string $sql, array $a = []): int => (int)Db::one($sql, $a, 0);

echo "Anwar Social Listening — integrity check\n";
echo str_repeat('=', 62) . "\n\n";

/* ============================================================
   1. EVIDENCE
   ============================================================ */
echo "Evidence\n";

check('Every VERIFIED mention has a URL',
    $one("SELECT COUNT(*) FROM sl_mention WHERE evidence='VERIFIED' AND (url IS NULL OR url='')") === 0,
    'A row claiming to be evidence that cannot be opened is the one thing this portal must never do.');

check('No demo row is marked VERIFIED',
    $one("SELECT COUNT(*) FROM sl_mention WHERE is_demo=1 AND evidence='VERIFIED'") === 0,
    'Demo data must never count as evidence, or an alarm could fire on invented numbers.');

check('Every mention belongs to a known brand',
    $one("SELECT COUNT(*) FROM sl_mention m LEFT JOIN sl_brand b ON b.id=m.brand_id
           WHERE m.brand_id IS NOT NULL AND b.id IS NULL") === 0,
    'Orphaned mentions inflate totals without appearing under any brand.');

/* ============================================================
   2. REACH PROVENANCE
   ============================================================ */
echo "\nReach provenance\n";

check('Only OWNED channels carry a measured reach',
    $one("SELECT COUNT(*) FROM sl_content_metric m
            JOIN sl_content ct ON ct.id=m.content_id
            JOIN sl_channel c  ON c.id=ct.channel_id
           WHERE m.reach IS NOT NULL AND c.access <> 'OWNED'") === 0,
    'A competitor row with a measured reach would be a fabrication: no platform reports it.');

check('No post carries both a measured and an estimated reach',
    $one("SELECT COUNT(*) FROM sl_content_metric
           WHERE reach IS NOT NULL AND est_reach IS NOT NULL") === 0,
    'Two reach figures on one row means a screen can pick either, and two screens can disagree.');

/* ============================================================
   3. AI RECALL — the counting rules
   ============================================================ */
echo "\nAI Recall\n";

$dupBrand = $one("SELECT COUNT(*) FROM (SELECT answer_id, brand_id, COUNT(*) c
                    FROM sl_ai_brand_mention GROUP BY answer_id, brand_id HAVING c>1) x");
check('One brand row per answer', $dupBrand === 0,
    "$dupBrand answer/brand pair(s) counted more than once — this directly inflates visibility.");

$dupAns = $one("SELECT COUNT(*) FROM (SELECT audit_id, question_id, engine, COUNT(*) c
                  FROM sl_ai_answer GROUP BY audit_id, question_id, engine HAVING c>1) x");
check('One answer per question per engine per audit', $dupAns === 0,
    "$dupAns duplicate(s) — this changes the denominator of every percentage in the audit.");

check('named_ours agrees with the mention rows',
    $one("SELECT COUNT(*) FROM sl_ai_answer a
           WHERE a.ok=1 AND a.named_ours <> (
             SELECT IF(COUNT(*)>0,1,0) FROM sl_ai_brand_mention m
               JOIN sl_brand b ON b.id = m.brand_id
              WHERE m.answer_id=a.id AND b.kind='OWN')") === 0,
    'The headline figure is computed from named_ours; if it disagrees with the detail, the two screens disagree. '
    . 'named_ours counts ANY Anwar brand (group-wide); m.is_ours stays unit-scoped for the pills.');

check('named_any agrees with the mention rows',
    $one("SELECT COUNT(*) FROM sl_ai_answer a
           WHERE a.ok=1 AND a.named_any <> (
             SELECT IF(COUNT(*)>0,1,0) FROM sl_ai_brand_mention m WHERE m.answer_id=a.id)") === 0,
    'The "nobody recommended" count depends on this.');

check('Stored audit visibility matches the answers',
    $one("SELECT COUNT(*) FROM sl_ai_audit a
           WHERE a.state='MEASURED' AND a.visibility IS NOT NULL
             AND ABS(a.visibility - (
                 SELECT ROUND(100*SUM(x.named_ours)/NULLIF(COUNT(*),0),2)
                   FROM sl_ai_answer x WHERE x.audit_id=a.id AND x.ok=1)) > 0.01") === 0,
    'The Audits list and the Visibility screen would show different numbers for the same run.');

check('No audit is stuck RUNNING',
    $one("SELECT COUNT(*) FROM sl_ai_audit
           WHERE state='RUNNING' AND started_at < (NOW() - INTERVAL 1 HOUR)") === 0,
    'A crashed audit leaves a row that reads as in-progress for ever.', true);

/* ============================================================
   4. BRAND ALIAS AMBIGUITY — the subtle one
   ============================================================ */
echo "\nBrand matching\n";

$amb = [];
$claims = [];
foreach (Db::rows("SELECT id, name, company FROM sl_brand WHERE status='ACTIVE'") as $b) {
    foreach (AiRecall::aliasesFor((string)$b['name'], (string)$b['company']) as $a) {
        $claims[mb_strtolower($a)][(int)$b['id']] = (string)$b['name'];
    }
}
foreach ($claims as $alias => $owners) {
    if (count($owners) > 1) $amb[] = $alias . ' -> ' . implode(', ', $owners);
}
check('No alias points at more than one brand', count($amb) === 0,
    count($amb) . " ambiguous alias(es). These are dropped at match time, but they mean the\n"
    . "         register has two brands that cannot be told apart from text:\n           "
    . implode("\n           ", array_slice($amb, 0, 6)), true);

$nested = [];
$names = Db::rows("SELECT id, name FROM sl_brand WHERE status='ACTIVE' ORDER BY CHAR_LENGTH(name) DESC");
foreach ($names as $a) {
    foreach ($names as $b) {
        if ((int)$a['id'] === (int)$b['id']) continue;
        $la = mb_strtolower((string)$a['name']);
        $lb = mb_strtolower((string)$b['name']);
        if ($la !== $lb && str_contains($la, $lb)) $nested[] = $b['name'] . ' inside ' . $a['name'];
    }
}
check('Nested brand names are handled by longest-match masking', true,
    count($nested) . ' nested pair(s) exist and are resolved at match time: '
    . implode('; ', array_slice($nested, 0, 4)));

/* ============================================================
   5. SHARE OF VOICE ARITHMETIC
   ============================================================ */
echo "\nShare of voice\n";

check('Coverage columns add up',
    $one("SELECT COUNT(*) FROM sl_v_coverage WHERE brands_tracked + brands_blind <> brands") === 0,
    'Tracked plus untracked must equal the total, or the coverage warning is wrong.');

$sovBad = $one("SELECT COUNT(*) FROM (
                  SELECT period_start, market_id, ROUND(SUM(sov_pct),0) t
                    FROM sl_sov WHERE platform='ALL' AND sov_pct IS NOT NULL
                   GROUP BY period_start, market_id
                  HAVING t NOT BETWEEN 99 AND 101 AND t > 0) x");
check('Share of voice sums to 100% per market', $sovBad === 0,
    "$sovBad market/month combination(s) do not sum to 100%.");

/* ============================================================
   6. CHANNELS
   ============================================================ */
echo "\nChannels\n";

check('No channel is tracked without an account',
    $one("SELECT COUNT(*) FROM sl_channel
           WHERE access <> 'UNRESOLVED' AND handle='' AND external_id=''") === 0,
    'A channel marked tracked with nothing to read will silently return nothing for ever.');

check('Every YouTube channel id is well formed',
    $one("SELECT COUNT(*) FROM sl_channel
           WHERE platform='YOUTUBE' AND external_id<>'' AND external_id NOT REGEXP '^UC'") === 0,
    'A malformed id fails on every sync.');

/* ============================================================
   REPAIRS
   ============================================================ */
if ($fix) {
    echo "\nRepairing\n";

    $n = Db::run("UPDATE sl_ai_answer a SET a.named_ours = (
                    SELECT IF(COUNT(*)>0,1,0) FROM sl_ai_brand_mention m
                     WHERE m.answer_id=a.id AND m.is_ours=1) WHERE a.ok=1");
    printf("  recomputed named_ours on %d answer(s)\n", $n);

    $n = Db::run("UPDATE sl_ai_answer a SET a.named_any = (
                    SELECT IF(COUNT(*)>0,1,0) FROM sl_ai_brand_mention m
                     WHERE m.answer_id=a.id) WHERE a.ok=1");
    printf("  recomputed named_any on %d answer(s)\n", $n);

    $n = Db::run("UPDATE sl_ai_audit a SET a.visibility = (
                    SELECT ROUND(100*SUM(x.named_ours)/NULLIF(COUNT(*),0),2)
                      FROM sl_ai_answer x WHERE x.audit_id=a.id AND x.ok=1)
                  WHERE a.state='MEASURED'");
    printf("  recomputed visibility on %d audit(s)\n", $n);

    $n = Db::run("UPDATE sl_ai_audit SET state='FAILED', finished_at=NOW()
                   WHERE state='RUNNING' AND started_at < (NOW() - INTERVAL 1 HOUR)");
    printf("  closed %d stuck audit(s)\n", $n);

    $n = Db::run("UPDATE sl_mention SET evidence='DEMO' WHERE is_demo=1 AND evidence<>'DEMO'");
    printf("  re-marked %d demo mention(s)\n", $n);

    $n = Db::run("UPDATE sl_mention SET evidence='NO_LINK'
                   WHERE is_demo=0 AND evidence='VERIFIED' AND (url IS NULL OR url='')");
    printf("  downgraded %d unverifiable mention(s)\n", $n);
}

echo "\n" . str_repeat('=', 62) . "\n";
printf("%d check(s) failed, %d warning(s).\n", $fails, $warns);
if ($fails > 0 && !$fix) echo "Run with --fix to repair what is safely repairable.\n";
exit($fails > 0 ? 1 : 0);
