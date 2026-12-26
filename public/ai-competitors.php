<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$audit = aiAudit();
$board = $audit ? AiRecall::leaderboard((int)$audit['id']) : [];
$s     = $audit ? AiRecall::summary((int)$audit['id']) : null;

shell_head('AI competitors', 'ai-competitors.php', ['AI Recall']);
aiNav('ai-competitors.php', $audit);
$arms = BrandRegistry::arms(Unit::id());
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;
?>

<h1>AI competitors — <?= e(Unit::name()) ?></h1>
<p class="lede">Who the answer engines put in front of a buyer, and how they speak about each.</p>

<?php aiReadiness($audit); ?>

<?php if ($audit && $board): ?>

<div class="grid g4">
  <?php
  $lead = $board[0] ?? null;
  kpi('Your visibility', pct($s['visibility_unit']), '',
      ((int)$s['named_unit'] > 0
        ? 'rank ' . (int)$s['rank'] . ' of ' . count($board)
        : 'No answer named ' . e(Unit::name()) . '\'s own brands')
      . (abs((float)$s['visibility'] - (float)$s['visibility_unit']) >= 0.05
        ? ' · any Anwar brand: ' . pct($s['visibility']) : ''));
  kpi('Most visible', $lead ? e($bn($lead['brand_id'], $lead['brand_name'])) : '—', '',
      $lead ? pct($lead['visibility']) . ' of answers named them' : '');
  kpi('Your win rate', pct($s['win_rate']), '',
      'Of the answers naming you, how many recommended you');
  kpi('Companies named', (string)count($board), '', 'Across this audit');
  ?>
</div>

<div class="grid g2">
  <?php card_open('Visibility', 'share of answers naming each company'); ?>
    <?= Chart::rankBars(array_map(static fn($r) => [
        'label'  => $bn($r['brand_id'], $r['brand_name']),
        'value'  => (float)$r['visibility'],
        'is_own' => (int)$r['is_ours'] === 1,
        'sub'    => (int)$r['answers_named'] . ' of ' . (int)$r['answers_total'] . ' answers',
    ], array_slice($board, 0, 14)), ['format' => 'pct']) ?>
  <?php card_close(); ?>

  <?php card_open('How each company was spoken of', 'recommended, listed, warned against'); ?>
    <?= Chart::stackedBars(array_map(static fn($r) => [
        'label' => $bn($r['brand_id'], $r['brand_name']),
        'segments' => [
            [(int)$r['recommended'], Chart::POS,     'Recommended'],
            [(int)$r['listed'],      Chart::NEUTRAL, 'Just listed'],
            [(int)$r['warned'],      Chart::NEG,     'Warned against'],
        ],
        'note' => (string)(int)$r['answers_named'],
    ], array_slice($board, 0, 14)), ['percent' => true]) ?>
    <?= Chart::legend([
        ['name' => 'Recommended',    'colour' => Chart::POS],
        ['name' => 'Just listed',    'colour' => Chart::NEUTRAL],
        ['name' => 'Warned against', 'colour' => Chart::NEG],
    ]) ?>
    <p class="muted" style="font-size:11.5px;margin-top:10px">
      A long green bar is a company the engines actively push. A long grey one is a company
      they merely tabulate — present, but not the answer.
    </p>
  <?php card_close(); ?>
</div>

<?php card_open('All companies', 'the authoritative table'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Company</th><th class="n">Visibility</th><th class="n">Share of voice</th>
        <th class="n">Position</th><th class="n">Win rate</th><th class="n">Recommended</th>
        <th class="n">Listed</th><th class="n">Warned</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($board as $r):
        $own = (int)$r['is_ours'] === 1;
        // A sister Anwar brand is neither you nor a rival, and labelling
        // it either way misleads: "you" inflated this unit's reading,
        // and nothing at all filed Anwar Ispat among Polymer's
        // competitors.
        $group = !empty($r['is_group']); ?>
        <tr<?= $own ? ' class="is-own"' : '' ?>>
          <td><strong><?= e($bn($r['brand_id'], $r['brand_name'])) ?></strong>
            <?= $own ? ' <span class="pill pill--pos">you</span>'
                : ($group ? ' <span class="pill pill--neu">Anwar Group</span>' : '') ?></td>
          <td class="n"><strong><?= pct($r['visibility']) ?></strong></td>
          <td class="n"><?= pct($r['sov']) ?></td>
          <td class="n"><?= $r['avg_position'] === null ? '—' : number_format((float)$r['avg_position'], 1) ?></td>
          <td class="n"><?= pct($r['win_rate']) ?></td>
          <td class="n"><?= (int)$r['recommended'] ?></td>
          <td class="n"><?= (int)$r['listed'] ?></td>
          <td class="n"><?= (int)$r['warned'] ?: '—' ?></td>
          <td><a href="ai-answers.php?audit=<?= (int)$audit['id'] ?>&brand=<?= (int)$r['brand_id'] ?>">Read →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php else: ?>
  <?php card_open('Nothing measured yet', ''); ?>
    <p class="muted">Run an audit from the button above once an engine is connected.</p>
  <?php card_close(); ?>
<?php endif; ?>

<?php shell_foot();
