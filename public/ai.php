<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$unit  = Unit::id();
$audit = aiAudit();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::checkToken($_POST['_t'] ?? null)) {
    if (($_POST['do'] ?? '') === 'run') {
        set_time_limit(0);
        $r = AiRecall::runAudit($unit ?: null, [], (int)($_POST['max'] ?? 8),
            'Audit ' . Unit::name() . ' ' . date('j M, H:i'));
        $msg = $r['ok']
            ? sprintf('Audit finished: %d answer(s) collected. Every one is stored in full.', $r['answers'])
            : 'Nothing was collected. ' . implode(' ', $r['errors']);
        $tone = $r['ok'] ? 'good' : 'bad';
        if ($r['audit_id']) { header('Location: ai.php?audit=' . $r['audit_id']); exit; }
    }
}

$s = $audit ? AiRecall::summary((int)$audit['id']) : null;
$board = $audit ? AiRecall::leaderboard((int)$audit['id']) : [];
// Conglomerates by their arm in this unit: 'Akij Ispat', not 'Akij'.
$arms = BrandRegistry::arms($unit);
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;

shell_head('AI visibility', 'ai.php', ['AI Recall']);
aiNav('ai.php', $audit);
?>

<h1>AI visibility — <?= e(Unit::name()) ?></h1>
<p class="lede">
  A growing share of "which cement should I buy" never reaches a search results page.
  ChatGPT, Gemini, Copilot and Perplexity answer it directly, name two or three brands, and
  the buyer never sees a tenth link. This measures whether we are one of those brands.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>
<?php aiReadiness($audit); ?>

<?php if (!$audit): ?>
  <?php card_open('No audit yet', ''); ?>
    <p class="muted" style="max-width:80ch">
      An audit asks every tracked question to every switched-on engine, stores the full answer,
      and works out which companies were named and how. Add an API key on
      <a href="setup.php">Setup</a> — one engine is enough to start — then run the first audit
      from the button above.
    </p>
  <?php card_close(); ?>
<?php else: ?>

<div class="grid g4">
  <?php
  // The headline is THIS unit's own brands, strictly. The group figure
  // stays visible underneath so nobody loses it -- but it is never
  // again the number in big type on a unit's screen: that is how A1
  // Polymer wore Anwar Ispat's visibility as its own.
  $kpiSub = (int)$s['named_unit'] > 0
      ? 'Named ' . e(Unit::name()) . ' in ' . (int)$s['named_unit'] . ' of '
        . (int)$s['answers'] . ' answers'
        . ((int)$s['rank'] > 0 ? ' · rank ' . (int)$s['rank'] . ' of ' . (int)$s['brands'] : '')
      : 'No answer named ' . e(Unit::name()) . '\'s own brands — none, not hidden';
  if (abs((float)$s['visibility'] - (float)$s['visibility_unit']) >= 0.05) {
      $kpiSub .= ' · any Anwar brand: ' . pct($s['visibility']);
  }
  kpi('Our visibility', pct($s['visibility_unit']), '', $kpiSub);
  kpi('Recommended', (string)(int)$s['recommended'], '',
      'Times an engine actually recommended us, not just listed us');
  kpi('Average position', $s['avg_pos'] === null ? '—' : number_format((float)$s['avg_pos'], 1), '',
      'Where we appear among the brands named');
  kpi('Share of citations', pct($s['cit_share']), '',
      (int)$s['cit_ours'] . ' of ' . (int)$s['cit_total'] . ' pages the engines quoted were ours');
  ?>
</div>

<div class="grid g2">
  <?php card_open('Who the engines name', 'share of answers naming each company'); ?>
    <?= Chart::rankBars(array_map(static fn($r) => [
        'label'  => $bn($r['brand_id'], $r['brand_name']),
        'value'  => (float)$r['visibility'],
        'is_own' => (int)$r['is_ours'] === 1,
        'sub'    => (int)$r['answers_named'] . ' of ' . (int)$r['answers_total'] . ' answers'
                  . ((int)$r['recommended'] > 0 ? ' · ' . (int)$r['recommended'] . ' recommended' : ''),
        'href'   => 'ai-answers.php?audit=' . (int)$audit['id'] . '&brand=' . (int)$r['brand_id'],
    ], array_slice($board, 0, 14)), ['format' => 'pct',
        'empty' => 'No company was named in this audit.']) ?>
  <?php card_close(); ?>

  <?php card_open('How we were spoken of', 'listed is not the same as recommended'); ?>
    <div class="strip">
      <?php
      $tot = max(1, (int)$s['recommended'] + (int)$s['listed'] + (int)$s['warned']);
      miniStat('Recommended', (string)(int)$s['recommended'],
          '<span class="chip chip--up">' . pct(round(100 * (int)$s['recommended'] / $tot)) . '</span>');
      miniStat('Just listed', (string)(int)$s['listed']);
      miniStat('Warned against', (string)(int)$s['warned'],
          (int)$s['warned'] > 0 ? '<span class="chip chip--down">check these</span>' : '');
      ?>
    </div>
    <?= Chart::donut([
        ['label' => 'Recommended',    'value' => (int)$s['recommended'], 'colour' => Chart::POS],
        ['label' => 'Just listed',    'value' => (int)$s['listed'],      'colour' => Chart::NEUTRAL],
        ['label' => 'Warned against', 'value' => (int)$s['warned'],      'colour' => Chart::NEG],
    ], 'recommended', pct(round(100 * (int)$s['recommended'] / $tot))) ?>
    <?= Chart::legend([
        ['name' => 'Recommended',    'colour' => Chart::POS],
        ['name' => 'Just listed',    'colour' => Chart::NEUTRAL],
        ['name' => 'Warned against', 'colour' => Chart::NEG],
    ]) ?>
    <p class="muted" style="font-size:11.5px;margin-top:10px">
      Being in a table of eleven suppliers is not the same as being the one the engine tells
      somebody to buy. A portal that counts both as visibility flatters itself.
    </p>
  <?php card_close(); ?>
</div>

<?php
// Engine by engine: the engines genuinely diverge, and divergence says
// which one's training data knows the brand -- i.e. where GEO effort
// lands first. "Named {unit}" matches the headline; "any Anwar" is the
// family read, kept beside it so the kinder figure never swallows the
// strict one.
$eng = AiRecall::byEngine((int)$audit['id']);
if ($eng): ?>
<?php card_open('Engine by engine — ours vs others', 'who each answer engine reaches for'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Engine</th><th class="n">Answers</th>
        <th class="n">Named <?= e(Unit::name()) ?></th><th class="n">Named any Anwar</th>
        <th class="n">Recommended us</th><th>Most named rival</th>
      </tr></thead>
      <tbody>
      <?php foreach ($eng as $r):
        $tot = max(1, (int)$r['answers']); ?>
        <tr>
          <td><strong><?= e((string)$r['name']) ?></strong></td>
          <?php if ((int)$r['answers'] === 0): ?>
            <td class="n">0</td>
            <td colspan="4" class="muted"><?= e((string)$r['note']) ?></td>
          <?php else: ?>
            <td class="n"><?= (int)$r['answers'] ?></td>
            <td class="n"><strong><?= (int)$r['ours_unit'] ?></strong>
                <span class="muted">(<?= pct(round(100 * (int)$r['ours_unit'] / $tot, 1)) ?>)</span></td>
            <td class="n"><?= (int)$r['ours'] ?>
                <span class="muted">(<?= pct(round(100 * (int)$r['ours'] / $tot, 1)) ?>)</span></td>
            <td class="n"><?= (int)$r['ours_rec'] ?: '—' ?></td>
            <td><?= $r['top_rival'] === null ? '—'
                  : e((string)$r['top_rival']) . ' <span class="muted">(' . (int)$r['top_rival_n']
                    . ' of ' . (int)$r['answers'] . ')</span>' ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:8px">
    "Named <?= e(Unit::name()) ?>" counts this unit's own brands alone and is the headline
    figure. "Named any Anwar" counts every Anwar Group brand — the family read, kept beside
    it for context.
  </p>
<?php card_close(); ?>
<?php endif; ?>

<?php card_open('Every company in this audit', 'the authoritative table'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Company</th><th>Whose</th><th class="n">Visibility</th><th class="n">Share of voice</th>
        <th class="n">Avg. position</th><th class="n">Recommended</th><th class="n">Win rate</th>
        <th class="n">Warned</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($board as $r):
        $own   = (int)$r['is_ours'] === 1;
        $group = !empty($r['is_group']); ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td><strong><?= e($bn($r['brand_id'], $r['brand_name'])) ?></strong></td>
          <td><?= $own ? '<span class="pill pill--pos">you</span>'
                 : ($group ? '<span class="pill pill--neu">Anwar Group</span>'
                           : '<span class="pill">Competitor</span>') ?></td>
          <td class="n"><strong><?= pct($r['visibility']) ?></strong></td>
          <td class="n"><?= pct($r['sov']) ?></td>
          <td class="n"><?= $r['avg_position'] === null ? '—' : number_format((float)$r['avg_position'], 1) ?></td>
          <td class="n"><?= (int)$r['recommended'] ?></td>
          <td class="n"><?= pct($r['win_rate']) ?></td>
          <td class="n"><?= (int)$r['warned'] ?: '—' ?></td>
          <td><a href="ai-answers.php?audit=<?= (int)$audit['id'] ?>&brand=<?= (int)$r['brand_id'] ?>">Read →</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$board): ?><tr><td colspan="9" class="muted">No company was named in this audit.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php notice('<strong>What this is and is not.</strong> These engines are non-deterministic and '
    . 'personalised: this measures what they said to us, from one place, with no chat history, at '
    . 'one moment. It is a sample, not a census — which is why every figure here carries the number '
    . 'of answers behind it, and why a trend across audits is worth more than any single run.', 'info'); ?>
<?php card_close(); ?>

<?php endif; ?>
<?php shell_foot();
