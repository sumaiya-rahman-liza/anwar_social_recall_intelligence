<?php
declare(strict_types=1);

/*
 * The Advisor -- what all the data says to do next, with its
 * reasoning attached.
 *
 * Three sections. Projections: trend lines through our own weekly
 * numbers, extended one step, each carrying how many points it is
 * drawn on and how well the line fits -- "at this pace" is a claim
 * about the pace, never a promise. Findings: every exception the
 * sweep rules can see, graded Do-now / Watch / Note, each with the
 * method that produced it, because the owner's standing instruction
 * is that NOTHING on this portal goes unclarified. And the ledger
 * controls: done and dismissed stay that way, in the database.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$unit = Unit::id();
$msg = ''; $tone = 'good';

// Links, not buttons, for state changes here -- same reasoning as
// Website watch: endpoint security on the office machines eats form
// button clicks, and marking a finding done is idempotent.
if (isset($_GET['mark'], $_GET['as'])) {
    if (!Auth::checkToken((string)($_GET['t'] ?? ''))) {
        $msg = 'The link expired. Reload and try again.'; $tone = 'bad';
    } else {
        Advisor::setStatus((int)$_GET['mark'], strtoupper((string)$_GET['as']));
        header('Location: advisor.php');
        exit;
    }
}
if (isset($_GET['sweep'])) {
    if (Auth::checkToken((string)($_GET['t'] ?? ''))) {
        set_time_limit(120);
        $r = Advisor::sweep();
        header('Location: advisor.php?swept=' . (int)$r['written']);
        exit;
    }
}
if (isset($_GET['swept'])) {
    $msg = 'Re-derived just now: ' . (int)$_GET['swept'] . ' finding(s) written or refreshed.';
}

Advisor::freshen();
$findings = Advisor::open($unit);
$proj = Advisor::projections($unit);

$bySev = ['ACT' => [], 'WATCH' => [], 'INFO' => []];
foreach ($findings as $f) $bySev[(string)$f['severity']][] = $f;

$sevMeta = [
    'ACT'   => ['Do now',  'each one is costing something today'],
    'WATCH' => ['Watch',   'drifting the wrong way, not yet on fire'],
    'INFO'  => ['Notes',   'clarifications and switched-off capability'],
];

shell_head('Advisor', 'advisor.php', ['']);
?>

<h1>Advisor — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Everything the collected data can say about what to do next, with the reasoning shown on
  every line. Findings are re-derived from the database at least every six hours and live in
  it — mark one done or dismissed and it stays that way.
</p>

<?php notice($msg, $tone); ?>

<div class="toolbar">
  <span class="muted" style="font-size:11.5px">
    <?= count($bySev['ACT']) ?> to act on · <?= count($bySev['WATCH']) ?> to watch
    · <?= count($bySev['INFO']) ?> note(s)
  </span>
  <span class="toolbar__sp"></span>
  <a class="btn btn--ghost btn--sm" href="advisor.php?sweep=1&t=<?= e(Auth::token()) ?>"
     onclick="this.textContent='Re-deriving…'">Re-derive now</a>
</div>

<?php card_open('Where the current pace leads', 'a line through recent weeks, extended one step — not a promise'); ?>
  <div class="strip">
    <?php
    $fmt = static function (?array $p, string $what, string $unitWord): string {
        if ($p === null) return 'Not enough weeks on file to draw a line for ' . $what . '.';
        $dir = $p['slope'] > 0 ? 'rising' : ($p['slope'] < 0 ? 'falling' : 'flat');
        return sprintf('%s: last %s %s, trend %s — next %s ≈ %s on the current line.',
            $what, $unitWord, number_format((float)$p['last']), $dir,
            $unitWord, number_format($p['next']));
    };
    miniStat('Our engagement', $proj['ours'] === null ? '—' : num((int)$proj['ours']['next']),
        $proj['ours'] === null ? '' : ($proj['ours']['slope'] >= 0
            ? '<span class="chip chip--up">trend rising</span>'
            : '<span class="chip chip--down">trend falling</span>'));
    miniStat('Rivals\' engagement', $proj['rivals'] === null ? '—' : num((int)$proj['rivals']['next']),
        $proj['rivals'] === null ? '' : ($proj['rivals']['slope'] > 0
            ? '<span class="chip chip--down">they are accelerating</span>'
            : '<span class="chip chip--up">they are slowing</span>'));
    miniStat('AI visibility, next audit',
        $proj['visibility'] === null ? '—' : pct(round($proj['visibility']['next'], 1)),
        $proj['visibility'] === null ? '' : ($proj['visibility']['slope'] >= 0
            ? '<span class="chip chip--up">on an upward line</span>'
            : '<span class="chip chip--down">on a downward line</span>'));
    ?>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:10px">
    <strong>How these are made, in full:</strong> a least-squares line through
    <?= $proj['ours'] ? (int)$proj['ours']['points'] : '—' ?> complete week(s) of measured
    engagement (and the last <?= $proj['visibility'] ? (int)$proj['visibility']['points'] : '—' ?>
    audits for visibility), extended one step. Fit quality R²:
    ours <?= $proj['ours'] ? number_format($proj['ours']['r2'], 2) : '—' ?>,
    rivals <?= $proj['rivals'] ? number_format($proj['rivals']['r2'], 2) : '—' ?>,
    visibility <?= $proj['visibility'] ? number_format($proj['visibility']['r2'], 2) : '—' ?>
    — near 1 means the line explains the movement; near 0 means the series is noisy and the
    projection is weak. Engines are non-deterministic and weeks are lumpy: treat every figure
    here as a direction, never a destination.
  </p>
<?php card_close(); ?>

<?php foreach ($sevMeta as $sev => [$heading, $hint]): $rows = $bySev[$sev]; ?>
  <?php card_open($heading . ' (' . count($rows) . ')', $hint); ?>
    <?php if (!$rows): ?>
      <p class="muted"><?= $sev === 'ACT'
          ? 'Nothing is on fire. That is a finding too.'
          : 'Nothing here right now.' ?></p>
    <?php else: ?>
      <div class="tbl-wrap">
        <table class="tbl">
          <thead><tr><th>Finding</th><th>Found</th><th></th><th></th></tr></thead>
          <tbody>
          <?php foreach ($rows as $f): ?>
            <tr>
              <td style="max-width:72ch">
                <strong><?= e((string)$f['title']) ?></strong>
                <?php if ($f['sbu_id'] === null): ?><span class="pill">whole group</span><?php endif; ?>
                <br><span style="font-size:12.5px"><?= e((string)$f['detail']) ?></span>
                <br><span class="muted" style="font-size:11px">How this was derived:
                  <?= e((string)$f['method']) ?></span>
              </td>
              <td class="muted" style="white-space:nowrap;font-size:11.5px"><?= e(ago((string)$f['found_at'])) ?></td>
              <td><?php if ($f['href']): ?><a href="<?= e((string)$f['href']) ?>"><strong>Open →</strong></a><?php endif; ?></td>
              <td style="white-space:nowrap;font-size:11.5px">
                <a href="advisor.php?mark=<?= (int)$f['id'] ?>&as=done&t=<?= e(Auth::token()) ?>">Done</a> ·
                <a class="muted" href="advisor.php?mark=<?= (int)$f['id'] ?>&as=dismissed&t=<?= e(Auth::token()) ?>">Dismiss</a>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php card_close(); ?>
<?php endforeach; ?>

<?php notice('<strong>The standing rule this screen enforces:</strong> nothing in this portal '
  . 'stays unclarified. Every finding above names its method; every projection carries its fit '
  . 'quality; an absence ("no audit on file") is stated rather than left blank. If you ever see '
  . 'a number here whose origin is not written next to it, that is itself a bug — report it.',
  'info'); ?>

<?php shell_foot();
