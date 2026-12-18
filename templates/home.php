<div class="kpis">
  <div><b><?= $counts['products'] ?></b>products</div>
  <div><b><?= $counts['waiting'] ?></b>waiting for review<?= $counts['blocked'] ? ", {$counts['blocked']} blocked" : '' ?></div>
  <div><b><?= $counts['approved'] ?></b>approved</div>
  <div><b><?= $counts['live'] ?></b>live on shop</div>
</div>
<section class="card">
  <div class="buttons" style="margin-bottom:10px">
    <?php if ($counts['todo']): ?>
      <form method="post" class="inline"><?= csrf_field() ?><button name="action" value="write_all">Write copy for <?= $counts['todo'] ?> product<?= $counts['todo'] === 1 ? '' : 's' ?> without copy</button></form>
    <?php endif; ?>
    <?php if ($queue): ?><a href="<?= url(['page' => 'product', 'id' => $queue[0]['id']]) ?>">Start reviewing (<?= count($queue) ?>) →</a><?php endif; ?>
  </div>
  <table class="list">
    <tr><th>Client</th><th>Product</th><th>SKU</th><th>Status</th><th></th></tr>
    <?php foreach ($products as $p): ?>
      <tr><td><?= h($p['brand_name']) ?></td><td><a href="<?= url(['page' => 'product', 'id' => $p['id']]) ?>"><?= h($p['name']) ?></a></td><td class="muted"><?= h($p['sku']) ?></td><td><?= badge($p) ?></td><td><a href="<?= url(['page' => 'product', 'id' => $p['id']]) ?>">Open →</a></td></tr>
    <?php endforeach; ?>
  </table>
</section>
<p class="muted small">Fictional clients with different rules: an outdoor clothing brand (no hype words), a food brand (no health claims, allergens required), a skincare brand (no medical claims) and a toy brand (no safety promises, safety warnings required). Add your own under Clients. Use Import to load a whole product range from a CSV.</p>
