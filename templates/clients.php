<div class="buttons" style="margin-bottom:14px">
  <a href="?page=client&amp;id=new"><button type="button">+ Add a client</button></a>
  <span class="muted">Each client has a brand voice and its own rules. One tool, every client.</span>
</div>
<div class="cols2">
<?php foreach ($brands as $b): $count = count(array_filter($products, fn($p) => (int)$p['brand_id'] === (int)$b['id'])); ?>
  <section class="card">
    <div class="row"><h3><?= h($b['name']) ?></h3><span class="muted small"><?= h($b['sector']) ?></span></div>
    <p><?= h($b['voice']) ?></p>
    <h4>Blocked words (<?= ($b['rules']['banned_severity'] ?? 'fail') === 'warn' ? 'warning' : 'must fix' ?>)</h4>
    <p class="muted"><?= h(implode(', ', $b['rules']['banned'] ?? []) ?: 'None') ?></p>
    <?php foreach ($b['rules']['required_if_fact'] ?? [] as $q): ?><p class="muted small">Must mention <b><?= h($q['fact']) ?></b> when the facts list them.</p><?php endforeach; ?>
    <p class="muted small"><?= $count ?> product<?= $count === 1 ? '' : 's' ?></p>
    <p class="muted small">Template columns: <?= h(implode(', ', $b['template_columns'])) ?></p>
    <div class="buttons"><a href="<?= url(['page' => 'client', 'id' => $b['id']]) ?>">Edit voice and rules →</a><a href="<?= url(['page' => 'template', 'id' => $b['id']]) ?>">⬇ Product template</a></div>
  </section>
<?php endforeach; ?>
</div>
