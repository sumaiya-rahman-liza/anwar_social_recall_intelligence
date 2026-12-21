<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$f     = Insights::filter($_GET, $scope);

$hashtags = Insights::hashtags($f, 10);
$kwSent   = Insights::keywordSentiment($f, 6);
$spikes   = Insights::spikes($f, 5);
$topics   = Insights::byTaxonomy($f, 'TOPIC');
$keywords = Insights::keywords($f, 45);
$demoN    = Insights::demoCount($f);

$topKw = $kwSent[0] ?? null;

shell_head('Trends', 'trends.php', ['Intelligence']);
?>

<h1>Trends — <?= e(Unit::name()) ?></h1>
<p class="lede">
  What the market is bringing up on its own — the words, hashtags and topics moving fastest,
  and the days a subject suddenly got loud.
</p>

<?php oursStrip(Insights::oursVsRivals($f)); ?>

<?php filterBar($f); ?>
<?php emptyHint($f, 'mentions', count($topics)); ?>
<?php demoBanner($demoN, $f); ?>

<div class="grid g2">

  <?php card_open('Top hashtags used', ''); ?>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>Hashtag</th><th>Sentiment</th><th class="n">Mentions</th><th class="n">% of all</th></tr></thead>
        <tbody>
        <?php foreach ($hashtags as $h): ?>
          <tr>
            <td><a href="search.php?tab=new&prefill=<?= rawurlencode((string)$h['tag']) ?>"><strong><?= e((string)$h['tag']) ?></strong></a></td>
            <td><?= sentimentPill((string)$h['sentiment']) ?></td>
            <td class="n"><?= num($h['n']) ?></td>
            <td class="n"><?= pct($h['pct']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$hashtags): ?>
          <tr><td colspan="4" class="muted">No hashtags in this period. Bangladeshi construction
            groups use them sparingly — the word cloud below is usually the better signal.</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  <?php card_close(); ?>

  <?php card_open('Keyword mentions and sentiment', 'the words doing the most work'); ?>
    <?php if ($topKw): ?>
      <div class="strip">
        <?php
        miniStat('Top keyword', e((string)$topKw['label']),
            '<span class="chip chip--flat">' . num($topKw['weight']) . ' mentions</span>');
        miniStat('Its negative share', pct($topKw['neg_pct']),
            $topKw['neg_pct'] > 20 ? '<span class="chip chip--down">watch</span>' : '');
        ?>
      </div>
    <?php endif; ?>
    <?= Chart::stackedBars($kwSent, ['percent' => true]) ?>
    <?= Chart::legend([['name'=>'Positive','colour'=>Chart::POS],['name'=>'Neutral','colour'=>Chart::NEU],['name'=>'Negative','colour'=>Chart::NEG]]) ?>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      Bars are each word's own sentiment split, so a short bar and a long bar are comparable.
      Bangla and English are counted together — this market switches mid-sentence.
    </p>
  <?php card_close(); ?>
</div>

<?php card_open('Engagement spikes', 'one bubble per topic per day; area is the mention count'); ?>
  <?php if ($spikes['biggest']): ?>
    <div class="strip">
      <?php
      miniStat('Biggest spike', e((string)$spikes['biggest']['topic']),
          '<span class="chip chip--flat">' . e(date('M j', strtotime($spikes['biggest']['d']))) . ' · '
          . num($spikes['biggest']['eng']) . '</span>');
      ?>
    </div>
  <?php endif; ?>
  <?= Chart::bubbles($spikes['points'], $spikes['labels'], $spikes['series'], ['height' => 250]) ?>
  <p class="muted" style="font-size:11.5px;margin:10px 0 0">
    A tall bubble is a day a topic got unusually engaging; a wide one is a day many people
    raised it. Tall and narrow usually means one post went off — worth opening.
  </p>
<?php card_close(); ?>

<div class="grid g2">
  <?php card_open('Trending topics', 'sized by mention volume'); ?>
    <?= Chart::wordcloud(array_map(static fn($t) => [
        'text' => $t['name'], 'weight' => (int)$t['mentions'],
        'sentiment' => (int)$t['neg'] > (int)$t['pos'] ? 'NEG' : ((int)$t['pos'] > (int)$t['neg'] ? 'POS' : 'NEU'),
    ], $topics), 20) ?>
  <?php card_close(); ?>

  <?php card_open('Trending keywords', 'raw words from what people wrote'); ?>
    <?= Chart::wordcloud($keywords, 45) ?>
    <p class="muted" style="font-size:11.5px;margin:10px 0 0">
      Green leans positive, red negative. Bangla stop words are filtered, which is why
      this reads as nouns rather than grammar.
    </p>
  <?php card_close(); ?>
</div>

<?php card_open('Topics ranked', 'with their sentiment split'); ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Topic</th><th class="n">Mentions</th><th class="n">Engagement</th>
                 <th class="n">Positive</th><th class="n">Negative</th><th>Split</th></tr></thead>
      <tbody>
      <?php foreach ($topics as $t):
        $m = max(1, (int)$t['mentions']); ?>
        <tr>
          <td><a href="mentions.php?<?= e(fq($f, ['topic' => [$t['code']]])) ?>"><?= e((string)$t['name']) ?></a></td>
          <td class="n"><?= num($t['mentions']) ?></td>
          <td class="n"><?= num($t['engagement']) ?></td>
          <td class="n"><?= pct(round(100 * (int)$t['pos'] / $m, 1)) ?></td>
          <td class="n"><?= pct(round(100 * (int)$t['neg'] / $m, 1)) ?></td>
          <td style="min-width:150px">
            <?= Chart::stackedBars([[
                'label' => '', 'note' => '',
                'segments' => [
                    [(int)$t['pos'], Chart::POS, 'Positive'],
                    [(int)$t['neu'], Chart::NEU, 'Neutral'],
                    [(int)$t['neg'], Chart::NEG, 'Negative'],
                ]]], ['percent' => true]) ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php card_close(); ?>

<?php shell_foot();
