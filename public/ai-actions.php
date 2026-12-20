<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$audit   = aiAudit();
$actions = $audit ? AiRecall::actions((int)$audit['id'], 30) : [];
$s       = $audit ? AiRecall::summary((int)$audit['id']) : null;

/* Why we lose: the three ways a question goes against us. */
$why = ['named_not_picked' => 0, 'not_in_running' => 0, 'nobody' => 0];
if ($audit) {
    $r = Db::row(
        "SELECT
           SUM(a.named_ours = 1 AND NOT EXISTS (
                 SELECT 1 FROM sl_ai_brand_mention m
                  WHERE m.answer_id = a.id AND m.is_ours = 1 AND m.stance = 'RECOMMENDED')) AS named_not_picked,
           SUM(a.named_ours = 0 AND a.named_any = 1) AS not_in_running,
           SUM(a.named_any = 0)                      AS nobody
         FROM sl_ai_answer a WHERE a.audit_id = ? AND a.ok = 1", [(int)$audit['id']]) ?: [];
    $why['named_not_picked'] = (int)($r['named_not_picked'] ?? 0);
    $why['not_in_running']   = (int)($r['not_in_running'] ?? 0);
    $why['nobody']           = (int)($r['nobody'] ?? 0);
}

shell_head('AI actions', 'ai-actions.php', ['AI Recall']);
aiNav('ai-actions.php', $audit);
?>

<h1>AI actions — <?= e(Unit::name()) ?></h1>
<p class="lede">
  What to do about it. Every line below points at a specific gap this audit found, with the
  number behind it, so it can be argued with rather than just accepted.
</p>

<?php aiReadiness($audit); ?>

<?php if ($audit): ?>
<div class="grid g4">
  <?php
  kpi('Named but not picked', (string)$why['named_not_picked'], '',
      'The engine knew us and chose somebody else');
  kpi('Not in the running', (string)$why['not_in_running'], '',
      'It named companies, none of them ours');
  kpi('Nobody recommended', (string)$why['nobody'], '',
      'It named none of the tracked companies — an open field');
  kpi('Actions to take', (string)count($actions), '', 'Derived from this audit');
  ?>
</div>

<?php card_open(count($actions) . ' action(s)', 'most important first'); ?>
  <?php if (!$actions): ?>
    <p class="muted">Nothing to suggest from this audit yet.</p>
  <?php else: ?>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>Priority</th><th>Action</th><th>Why</th><th>Team</th><th>Effort</th></tr></thead>
        <tbody>
        <?php foreach ($actions as $a): ?>
          <tr>
            <td><span class="pill pill--<?= $a['priority'] === 'High' ? 'neg' : ($a['priority'] === 'Medium' ? 'neu' : '') ?>">
              <?= e((string)$a['priority']) ?></span></td>
            <td style="max-width:40ch"><strong><?= e((string)$a['title']) ?></strong></td>
            <td class="muted" style="max-width:52ch"><?= e((string)$a['why']) ?></td>
            <td style="font-size:12px"><?= e((string)$a['team']) ?></td>
            <td class="muted" style="font-size:11.5px"><?= e((string)$a['effort']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php notice('<strong>Why these and not "do more SEO".</strong> An answer engine picks brands it '
    . 'has read about on sites it trusts. So the two levers are: be on the pages it already reads '
    . '(the listings above), and give it something to read on our own site for the questions it '
    . 'currently answers with somebody else. Both are specific, and both are checkable on the '
    . 'next audit.', 'info'); ?>
<?php card_close(); ?>
<?php endif; ?>

<?php shell_foot();
