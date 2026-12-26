<?php
declare(strict_types=1);

/*
 * The evidence screen for AI Recall.
 *
 * Every percentage in this half of the portal is derived from these
 * rows, and here they are in full, exactly as the engine wrote them.
 * A figure nobody believes is checked by reading what was said.
 */

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$audit  = aiAudit();
$filter = in_array($_GET['f'] ?? '', ['ALL', 'OURS', 'NOT', 'NOBODY'], true) ? $_GET['f'] : 'ALL';
$brandId = (int)($_GET['brand'] ?? 0);

$answers = $audit ? AiRecall::answers((int)$audit['id'], $filter, 150) : [];
$arms = BrandRegistry::arms(Unit::id());
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;


if ($brandId > 0 && $answers) {
    $keep = Db::rows("SELECT DISTINCT answer_id FROM sl_ai_brand_mention
                       WHERE audit_id = ? AND brand_id = ?", [(int)$audit['id'], $brandId]);
    $ids = array_flip(array_map('intval', array_column($keep, 'answer_id')));
    $answers = array_values(array_filter($answers, static fn($a) => isset($ids[(int)$a['id']])));
}

$sel = (int)($_GET['a'] ?? 0);
$current = null;
foreach ($answers as $a) if ((int)$a['id'] === $sel) { $current = $a; break; }
$current ??= $answers[0] ?? null;

$counts = ['ALL' => 0, 'OURS' => 0, 'NOT' => 0, 'NOBODY' => 0];
if ($audit) {
    $c = Db::row("SELECT COUNT(*) a, SUM(named_ours) o, SUM(named_any = 0) n
                    FROM sl_ai_answer WHERE audit_id = ? AND ok = 1", [(int)$audit['id']]) ?: [];
    $counts['ALL']    = (int)($c['a'] ?? 0);
    $counts['OURS']   = (int)($c['o'] ?? 0);
    $counts['NOT']    = $counts['ALL'] - $counts['OURS'];
    $counts['NOBODY'] = (int)($c['n'] ?? 0);
}

$lnk = static fn(array $o): string => 'ai-answers.php?' . http_build_query(array_filter(array_merge(
    ['audit' => $audit['id'] ?? null, 'f' => $filter, 'brand' => $brandId ?: null], $o)));

shell_head('Answers', 'ai-answers.php', ['AI Recall']);
aiNav('ai-answers.php', $audit);
?>

<h1>Answers — <?= e(Unit::name()) ?></h1>
<p class="lede">
  What the engines actually said, stored verbatim. Every figure in this section is derived
  from these, so anything you doubt can be checked by reading it.
</p>

<?php aiReadiness($audit); ?>

<?php if (!$answers): ?>
  <?php card_open('No answers', ''); ?>
    <p class="muted">Nothing collected for this filter. Run an audit, or widen the filter.</p>
  <?php card_close(); ?>
<?php else: ?>

<div class="toolbar">
  <div class="tabs">
    <a href="<?= e($lnk(['f' => 'ALL'])) ?>"    class="<?= $filter === 'ALL' ? 'is-active' : '' ?>">All <?= $counts['ALL'] ?></a>
    <a href="<?= e($lnk(['f' => 'OURS'])) ?>"   class="<?= $filter === 'OURS' ? 'is-active' : '' ?>">Named Anwar <?= $counts['OURS'] ?></a>
    <a href="<?= e($lnk(['f' => 'NOT'])) ?>"    class="<?= $filter === 'NOT' ? 'is-active' : '' ?>">Did not <?= $counts['NOT'] ?></a>
    <a href="<?= e($lnk(['f' => 'NOBODY'])) ?>" class="<?= $filter === 'NOBODY' ? 'is-active' : '' ?>">Nobody named <?= $counts['NOBODY'] ?></a>
  </div>
  <?php if ($brandId): ?>
    <span class="toolbar__sp"></span>
    <a class="btn btn--ghost btn--sm" href="<?= e($lnk(['brand' => null])) ?>">Clear brand filter</a>
  <?php endif; ?>
</div>

<div class="reply" style="grid-template-columns:300px 1fr 250px">

  <div class="qlist">
    <?php foreach ($answers as $a): ?>
      <a class="qitem<?= $current && (int)$a['id'] === (int)$current['id'] ? ' is-active' : '' ?>"
         href="<?= e($lnk(['a' => (int)$a['id']])) ?>">
        <span class="qitem__top">
          <span class="qitem__who"><?= e((string)($a['engine_name'] ?? $a['engine'])) ?></span>
          <span class="qitem__when"><?= e((string)$a['lang']) ?></span>
        </span>
        <span class="qitem__txt"><?= e(mb_substr((string)$a['question'], 0, 100)) ?></span>
        <span class="kan__meta">
          <?= (int)($a['named_unit'] ?? 0) === 1
              ? '<span class="pill pill--pos">Named us</span>'
              : ((int)$a['named_ours'] === 1
                  ? '<span class="pill pill--neu">Anwar Group</span>'
                  : ((int)$a['named_any'] === 0
                      ? '<span class="pill">Nobody</span>'
                      : '<span class="pill pill--neg">Not us</span>')) ?>
          <?php if ($a['topic']): ?><span class="pill"><?= e((string)$a['topic']) ?></span><?php endif; ?>
        </span>
      </a>
    <?php endforeach; ?>
  </div>

  <div>
    <?php if ($current): ?>
    <div class="post">
      <div class="post__hd">
        <span class="post__av" style="background:<?= e((string)($current['accent'] ?: '#64748b')) ?>;color:#fff">
          <?= e(mb_strtoupper(mb_substr((string)($current['engine_name'] ?? $current['engine']), 0, 2))) ?>
        </span>
        <div>
          <strong style="font-size:13px"><?= e((string)($current['engine_name'] ?? $current['engine'])) ?></strong>
          <div class="muted" style="font-size:11.5px">
            <?= (int)$current['latency_ms'] ?> ms
            <?php if ($current['tokens_out']): ?> · <?= (int)$current['tokens_out'] ?> tokens out<?php endif; ?>
          </div>
        </div>
      </div>
      <p class="muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;margin:0 0 4px">The question asked</p>
      <p class="post__body" style="font-weight:620"><?= e((string)$current['question']) ?></p>
      <p class="muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;margin:14px 0 4px">What the engine answered</p>
      <div class="airesp"><?= nl2br(e((string)$current['body'])) ?></div>
    </div>
    <?php endif; ?>
  </div>

  <div>
    <?php if ($current):
      $named = AiRecall::answerBrands((int)$current['id']);
      $cits = Db::rows("SELECT * FROM sl_ai_citation WHERE answer_id = ? ORDER BY owner DESC, domain",
          [(int)$current['id']]); ?>
    <div class="sidebox">
      <h3>Companies named</h3>
      <?php if (!$named): ?>
        <p class="muted" style="font-size:12px;margin:0">
          None of the companies we track. That is an opening, not a loss.
        </p>
      <?php else: ?>
        <div class="kvs">
          <?php foreach ($named as $b): ?>
            <div class="kv">
              <span><?= (int)$b['rank_pos'] ?>. <strong style="color:<?= (int)$b['is_ours'] ? 'var(--series-1)' : 'var(--ink)' ?>">
                <?= e($bn($b['brand_id'], $b['brand_name'])) ?></strong></span>
              <span><?= stancePill((string)$b['stance']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="sidebox">
      <h3>Pages the engine read</h3>
      <?php if (!$cits): ?>
        <p class="muted" style="font-size:12px;margin:0">
          No URLs quoted. Only browsing engines cite sources; the rest answer from training data.
        </p>
      <?php else: ?>
        <ul class="rail">
          <?php foreach (array_slice($cits, 0, 12) as $c): ?>
            <li>
              <a href="<?= e((string)$c['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e((string)$c['domain']) ?></a>
              <?= $c['owner'] === 'OURS' ? ' <span class="pill pill--pos">ours</span>'
                  : ($c['owner'] === 'RIVAL' ? ' <span class="pill pill--neg">rival</span>' : '') ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php shell_foot();
