<?php
// Figures for the agency: approval rates, the checks that catch the AI most, and time saved.
$approved = array_values(array_filter($products, fn($p) => $p['status'] === 'approved'));
$latestById = [];
foreach ($drafts as $d) {
    if (!isset($latestById[$d['product_id']]) || $d['version'] > $latestById[$d['product_id']]['version']) $latestById[$d['product_id']] = $d;
}
$edited = count(array_filter($approved, fn($p) => !empty($latestById[$p['id']]['edited'])));
$ai = array_values(array_filter($drafts, fn($d) => !$d['edited']));
$flagged = [];
foreach ($ai as $d) foreach ($d['checks'] as $c) if ($c['status'] !== 'pass') $flagged[$c['label']] = ($flagged[$c['label']] ?? 0) + 1;
arsort($flagged);
$chosen = ['Descriptive' => 0, 'Short and punchy' => 0];
foreach ($ai as $d) if ($d['variant']) $chosen[Prompt::VARIANTS[$d['variant']]]++;
$hours = count($approved) * (25 - 5) / 60;
$queueIds = array_column($queue, 'id');
$bars = function (array $rows): string {
    if (!$rows) return '<p class="muted">Nothing yet.</p>';
    $max = max(1, ...array_values($rows)); $out = '<div class="bars">';
    foreach ($rows as $k => $n) $out .= '<div><span class="l">' . h((string)$k) . '</span><span class="b" style="width:' . round($n / $max * 200) . 'px"></span>' . $n . '</div>';
    return $out . '</div>';
};
?>
<div class="kpis">
  <div><b><?= count($approved) ?>/<?= count($products) ?></b>products approved</div>
  <div><b><?= $approved ? round($edited / count($approved) * 100) : 0 ?>%</b>edited by a person before approval</div>
  <div><b><?= $ai ? round(count(array_filter($ai, fn($d) => $d['result'] === 'fail')) / count($ai) * 100) : 0 ?>%</b>of AI drafts blocked by checks</div>
  <div><b><?= number_format($hours, 1) ?> h</b>estimated time saved</div>
</div>
<div class="cols2">
  <section class="card"><h3>By client</h3>
    <table><tr><th>Client</th><th>Products</th><th>Approved</th><th>To review</th></tr>
    <?php foreach ($brands as $b): $bp = array_filter($products, fn($p) => (int)$p['brand_id'] === (int)$b['id']); ?>
      <tr><td><?= h($b['name']) ?></td><td><?= count($bp) ?></td><td><?= count(array_filter($bp, fn($p) => $p['status'] === 'approved')) ?></td><td><?= count(array_filter($bp, fn($p) => in_array($p['id'], $queueIds))) ?></td></tr>
    <?php endforeach; ?></table>
  </section>
  <section class="card"><h3>Checks that flag AI drafts most</h3><?= $bars($flagged) ?>
    <p class="muted small">Counted on AI-written drafts before anyone edits them. A check that keeps failing for one client means their prompt needs work.</p></section>
</div>
<div class="cols2">
  <section class="card"><h3>Version chosen</h3><?= $bars($chosen) ?><p class="muted small">Shows each client's preferred style over time, so the default can be tuned.</p></section>
  <section class="card"><h3>About the time estimate</h3><p class="muted">Assumes about 25 minutes to write a product's copy and SEO text by hand, and about 5 minutes to review and approve an AI draft, so roughly 20 minutes saved per approved product. These are assumptions: swap in the agency's own figures.</p></section>
</div>
