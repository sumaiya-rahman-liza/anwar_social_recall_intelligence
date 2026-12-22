<?php
declare(strict_types=1);

/*
 * The gap board -- which buyer questions we win, which a rival owns,
 * and which nobody holds yet.
 *
 * A visibility percentage says how often we appear; it does not say
 * WHERE we lose. This screen sorts every question in the audit into
 * four buckets, costliest first, so the content team reads it as a
 * work queue rather than a score: fix the questions a rival owns,
 * then the ones we are invisible on, and take the open ground first
 * because nobody defends it.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$audit = aiAudit();
$board = $audit ? AiRecall::gapBoard((int)$audit['id']) : [];

$buckets = ['RIVAL_PICKED' => [], 'ABSENT' => [], 'OPEN' => [], 'WIN' => []];
foreach ($board as $r) $buckets[$r['bucket']][] = $r;

$pill = static fn(string $b): string => match ($b) {
    'WIN'          => '<span class="pill pill--pos">We are the pick</span>',
    'RIVAL_PICKED' => '<span class="pill pill--neg">Rival picked</span>',
    'ABSENT'       => '<span class="pill pill--neg">Not named</span>',
    default        => '<span class="pill pill--neu">Open ground</span>',
};

shell_head('AI gaps', 'ai-gaps.php', ['AI Recall']);
aiNav('ai-gaps.php', $audit);
?>

<h1>Where we lose — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Every tracked question, sorted by who owns its answer. A question where an engine
  recommends a rival is a buyer already sent elsewhere; a question where nobody is
  recommended is ground no one defends — the cheapest kind to take.
</p>

<?php aiReadiness($audit); ?>

<?php if (!$audit): ?>
  <?php card_open('No audit yet', ''); ?>
    <p class="muted" style="max-width:80ch">
      Run an audit from the button above and every tracked question will be sorted here
      into wins, losses and open ground.
    </p>
  <?php card_close(); ?>
<?php elseif (!$board): ?>
  <?php card_open('Nothing to sort yet', ''); ?>
    <p class="muted" style="max-width:80ch">
      This audit holds no parsed answers. Open <a href="ai-audits.php">Audits</a> to see
      what the run collected.
    </p>
  <?php card_close(); ?>
<?php else: ?>

<div class="grid g4">
  <?php
  kpi('A rival is picked', (string)count($buckets['RIVAL_PICKED']), '',
      'Questions where an engine recommends a competitor and never us');
  kpi('We are not named', (string)count($buckets['ABSENT']), '',
      'Rivals appear, ' . e(Unit::name()) . ' does not — invisible to the buyer');
  kpi('Open ground', (string)count($buckets['OPEN']), '',
      'No company is recommended — the cheapest questions to take');
  kpi('We are the pick', (string)count($buckets['WIN']), '',
      'Questions where an engine recommends ' . e(Unit::name()));
  ?>
</div>

<?php card_open('Every question, costliest first', 'what an engine told a buyer who asked'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr>
        <th>Standing</th><th>Question</th><th>Topic</th><th>Lang</th>
        <th class="n">Answers</th><th class="n">Named us</th>
        <th>Who the engines pick</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($board as $r): ?>
        <tr<?= $r['bucket'] === 'WIN' ? ' class="is-own"' : '' ?>>
          <td><?= $pill((string)$r['bucket']) ?></td>
          <td style="max-width:52ch"><?= e((string)$r['text']) ?></td>
          <td style="font-size:11.5px"><?= $r['topic'] ? '<span class="pill">' . e((string)$r['topic']) . '</span>' : '—' ?></td>
          <td class="muted" style="font-size:11.5px"><?= e((string)$r['lang']) ?></td>
          <td class="n"><?= (int)$r['answers'] ?></td>
          <td class="n"><?= (int)$r['named_unit'] ?: '—' ?></td>
          <td style="font-size:12px">
            <?php if ((int)$r['our_rec'] > 0): ?>
              <strong><?= e(Unit::name()) ?></strong>
              <span class="muted">(<?= (int)$r['our_rec'] ?> of <?= (int)$r['answers'] ?>)</span>
            <?php elseif ($r['top_rival'] !== null && (int)$r['rival_rec'] > 0): ?>
              <strong><?= e((string)$r['top_rival']) ?></strong>
              <span class="muted">(<?= (int)$r['rival_rec'] ?> rival pick(s))</span>
            <?php elseif ($r['top_rival'] !== null): ?>
              <span class="muted"><?= e((string)$r['top_rival']) ?> named, nobody picked</span>
            <?php else: ?>
              <span class="muted">nobody</span>
            <?php endif; ?>
          </td>
          <td><a href="ai-answers.php?audit=<?= (int)$audit['id'] ?>">Read →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php notice('<strong>How to read this as a work queue.</strong> "Rival picked" questions need '
    . 'content that beats what the engines currently quote — see Citations for whose pages they '
    . 'read. "Not named" questions need the brand to exist where engines look at all. '
    . '"Open ground" needs one good page per question: no rival defends those yet. '
    . 'The buckets are scoped to ' . e(Unit::name()) . ' — a sister Anwar brand being named '
    . 'does not count as us.', 'info'); ?>
<?php card_close(); ?>

<?php endif; ?>
<?php shell_foot();
