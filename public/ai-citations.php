<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
require __DIR__ . '/_ai_nav.php';
Auth::require();

$audit = aiAudit();
$doms  = $audit ? AiRecall::citationsByDomain((int)$audit['id'], 60) : [];
$s     = $audit ? AiRecall::summary((int)$audit['id']) : null;

$byOwner = ['OURS' => 0, 'RIVAL' => 0, 'OTHER' => 0];
foreach ($doms as $d) $byOwner[$d['owner']] = ($byOwner[$d['owner']] ?? 0) + (int)$d['cited'];

$arms = BrandRegistry::arms(Unit::id());
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;
shell_head('Citations', 'ai-citations.php', ['AI Recall']);
aiNav('ai-citations.php', $audit);
?>

<h1>Citations — <?= e(Unit::name()) ?></h1>
<p class="lede">
  Which pages the engines read before answering. The most directly actionable screen here:
  if eleven answers quote a rival's site and none quote ours, that is a content gap with a
  name and a URL, not a vague instruction to do more SEO.
</p>

<?php aiReadiness($audit); ?>

<?php if (!$doms): ?>
  <?php card_open('No citations', ''); ?>
    <p class="muted" style="max-width:80ch">
      None of the answers quoted a URL. That is normal and not a fault: only <strong>browsing</strong>
      engines cite sources. ChatGPT, Gemini, DeepSeek and Claude answer from training data unless
      search is enabled on the account, so they name brands without links.
      <strong>Perplexity is the one to add</strong> if this screen matters to you — it cites
      every answer, which is what makes the gap analysis below possible.
    </p>
  <?php card_close(); ?>
<?php else: ?>

<div class="grid g4">
  <?php
  kpi('Pages quoted', (string)array_sum(array_column($doms, 'cited')), '',
      count($doms) . ' distinct site(s)');
  kpi('Our share', pct($s['cit_share']), '',
      (int)$s['cit_ours'] . ' of ' . (int)$s['cit_total'] . ' citations were ours',
      );
  kpi('Rival sites quoted', (string)($byOwner['RIVAL'] ?? 0), '', 'Citations pointing at a tracked rival');
  kpi('Everything else', (string)($byOwner['OTHER'] ?? 0), '', 'Directories, press, marketplaces');
  ?>
</div>

<?php card_open('Sites the engines read', 'most quoted first'); ?>
  <?= Chart::rankBars(array_map(static fn($d) => [
      'label'  => $d['domain'],
      'value'  => (int)$d['cited'],
      'is_own' => $d['owner'] === 'OURS',
      'colour' => $d['owner'] === 'OURS' ? Chart::SERIES[0]
                : ($d['owner'] === 'RIVAL' ? Chart::NEG : Chart::NEUTRAL),
      'sub'    => $d['owner'] === 'RIVAL' && $d['brand_name'] ? $bn($d['brand_id'] ?? 0, $d['brand_name'])
                : ($d['owner'] === 'OURS' ? 'ours' : ''),
  ], array_slice($doms, 0, 20))) ?>
  <?= Chart::legend([
      ['name' => 'Ours',   'colour' => Chart::SERIES[0]],
      ['name' => 'Rival',  'colour' => Chart::NEG],
      ['name' => 'Other',  'colour' => Chart::NEUTRAL],
  ]) ?>
<?php card_close(); ?>

<?php card_open('Every site', ''); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Site</th><th>Whose</th><th>Brand</th><th class="n">Citations</th>
                 <th class="n">Answers</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($doms as $d): ?>
        <tr<?= $d['owner'] === 'OURS' ? ' class="is-own"' : '' ?>>
          <td><strong><?= e((string)$d['domain']) ?></strong></td>
          <td><?php
            echo match ($d['owner']) {
                'OURS'  => '<span class="pill pill--pos">Ours</span>',
                'RIVAL' => '<span class="pill pill--neg">Rival</span>',
                default => '<span class="pill">Other</span>',
            }; ?></td>
          <td class="muted" style="font-size:12px"><?= ($d['brand_name'] ?? '') === '' ? '—' : e($bn($d['brand_id'] ?? 0, $d['brand_name'])) ?></td>
          <td class="n"><strong><?= (int)$d['cited'] ?></strong></td>
          <td class="n"><?= (int)$d['answers'] ?></td>
          <td><a href="https://<?= e((string)$d['domain']) ?>" target="_blank" rel="noopener noreferrer" class="ev">Visit</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="muted" style="font-size:11.5px;margin-top:11px">
    A site quoted repeatedly for rivals and never for us is a listing to go and get. That is
    what the <a href="ai-actions.php?audit=<?= (int)$audit['id'] ?>">Actions</a> screen turns
    this table into.
  </p>
<?php card_close(); ?>

<?php endif; ?>
<?php shell_foot();
