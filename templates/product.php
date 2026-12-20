<?php
$d = $drafts[0] ?? null;
$canEdit = $d && $d['status'] === 'draft' && !$choice;
$icon = ['pass' => '✓', 'warn' => '!', 'fail' => '✕'];
$pid = (int)$product['id'];
?>
<div class="row" style="justify-content:space-between;margin-bottom:12px">
  <p class="crumb" style="margin:0"><a href="?">← All products</a></p>
  <?php if ($next): ?><a href="<?= url(['page' => 'product', 'id' => $next['id']]) ?>">Next to review: <?= h($next['name']) ?> →</a><?php endif; ?>
</div>
<div class="cols">
  <aside>
    <section class="card">
      <h3><?= h($product['name']) ?></h3>
      <p class="muted"><?= h($product['sku']) ?> · <?= h($brand['name']) ?></p>
      <h4>Product facts</h4><pre><?= h($product['facts']) ?></pre>
    </section>
    <section class="card">
      <h4>Brand voice</h4><p><?= h($brand['voice']) ?></p>
      <h4>Blocked words (<?= ($brand['rules']['banned_severity'] ?? 'fail') === 'warn' ? 'warning' : 'must fix' ?>)</h4>
      <p class="muted"><?= h(implode(', ', $brand['rules']['banned'] ?? []) ?: 'None') ?></p>
      <p class="muted small"><?= h($brand['rules']['banned_reason'] ?? '') ?></p>
      <a class="small" href="<?= url(['page' => 'client', 'id' => $brand['id']]) ?>">Edit <?= h(poss($brand['name'])) ?> rules →</a>
    </section>
  </aside>
  <div>

  <?php if ($choice): ?>
    <section class="card">
      <h3>Pick a version</h3>
      <p class="muted"><?= $choice['source'] === 'claude' ? 'Claude wrote two versions' : 'Two saved sample versions (written in advance)' ?> in <?= h(poss($brand['name'])) ?> voice. Both have been checked.</p>
      <?php if ($choice['source'] === 'demo' && $product['sku'] === 'CW-NIGHT-50'): ?>
        <p class="note">The descriptive sample deliberately includes a medical claim, so you can see the checks block it and try "Suggest a fix".</p>
      <?php endif; ?>
      <div class="choices">
      <?php foreach ($choice['variants'] as $key => $v): $flags = Highlight::flags($v['checks']); ?>
        <div class="choice">
          <div class="row" style="margin:0"><h4><?= h(Prompt::VARIANTS[$key]) ?></h4><?= resultBadge($v['result']) ?></div>
          <p class="lead"><?= Highlight::html($v['copy']['short_description'], $flags) ?></p>
          <div class="desc"><?= Highlight::html($v['copy']['description'], $flags) ?></div>
          <?php foreach ($v['checks'] as $c): if ($c['status'] === 'pass') continue; ?>
            <p class="small" style="margin:0;color:var(--<?= $c['status'] === 'fail' ? 'red' : 'amber' ?>)"><?= $icon[$c['status']] ?> <?= h($c['label']) ?>: <?= h($c['detail']) ?></p>
          <?php endforeach; ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="product_id" value="<?= $pid ?>"><input type="hidden" name="variant" value="<?= h($key) ?>"><button name="action" value="choose">Use this version</button></form>
        </div>
      <?php endforeach; ?>
      </div>
    </section>

  <?php elseif (!$d): ?>
    <section class="card"><p>No copy written yet.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="product_id" value="<?= $pid ?>"><button name="action" value="generate">Write copy</button></form></section>

  <?php else:
    $flags = Highlight::flags($d['checks']);
    $withFlags = array_filter(Checks::FIELDS, fn($f) => Highlight::fieldHasFlag($d['copy'][$f] ?? '', $flags));
    $source = ['claude' => 'Written by Claude', 'demo' => 'Saved sample', 'manual' => 'Written by hand'][$d['source']] ?? $d['source'];
  ?>
    <section class="card">
      <div class="row"><h3>Version <?= (int)$d['version'] ?></h3>
        <?= badge(['choosing' => 0, 'status' => $d['status'], 'result' => $d['result'], 'sent_at' => $sent['created_at'] ?? null]) ?>
        <span class="muted small"><?= h($source) ?><?= $d['variant'] ? ' (' . h(strtolower(Prompt::VARIANTS[$d['variant']])) . ')' : '' ?><?= $d['edited'] ? ', edited' . ($d['note'] ? ' (' . h($d['note']) . ')' : ' by a person') : '' ?> · <?= h($d['created_at']) ?></span></div>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="product_id" value="<?= $pid ?>">
        <?php foreach (Checks::FIELDS as $f): ?>
          <label><?= h(Checks::LABELS[$f]) ?>
            <?php if (str_starts_with($f, 'meta')): ?><span class="hint"><?= mb_strlen($d['copy'][$f] ?? '') ?> characters</span><?php endif; ?>
            <textarea name="<?= $f ?>" rows="<?= $f === 'description' ? 11 : (in_array($f, ['title', 'meta_title']) ? 1 : 2) ?>" <?= $canEdit ? '' : 'readonly' ?>><?= h($d['copy'][$f] ?? '') ?></textarea></label>
        <?php endforeach; ?>
        <div class="buttons">
        <?php if ($canEdit): ?>
          <button name="action" value="approve" <?= Checks::canApprove($d['checks']) ? '' : 'disabled title="Fix the failed checks first"' ?>>✓ Approve</button>
          <button name="action" value="save" class="ghost">Save changes and re-check</button>
          <button name="action" value="generate" class="ghost">Reject and rewrite</button>
        <?php elseif ($d['status'] === 'approved'): ?>
          <span class="muted">Approved <?= h($d['reviewed_at']) ?>.<?= $sent ? ' Sent to the shop ' . h($sent['created_at']) . '.' : '' ?></span>
          <button name="action" value="send"><?= $sent ? 'Send again' : 'Send to shop' ?></button>
          <a class="btnlink" href="?page=export">Export CSV</a>
          <button name="action" value="revise" class="ghost">Make changes</button>
        <?php endif; ?>
        </div>
      </form>
    </section>

    <?php if ($sent): ?>
    <section class="card">
      <h3><?= $sent['simulated'] ? 'Sent to the shop (simulated)' : 'Sent to the shop' ?></h3>
      <p class="muted small"><?= $sent['simulated'] ? "No WooCommerce keys are set in .env, so this request was built and logged but not sent. In the simulation, the four built-in products are already in the shop; imported and new products aren't." : h($sent['response']) ?></p>
      <p class="small"><?= !empty($sent['request']['created']) ? '<b>New product:</b> created as a hidden draft, so the client adds the price, photos and stock in WooCommerce, then publishes it.' : '<b>Existing product:</b> its title, descriptions and SEO fields are updated.' ?></p>
      <div class="code"><?= h(($sent['request']['lookup'] ?? '') . "\n\n" . $sent['request']['method'] . ' ' . $sent['request']['url'] . "\n\n" . json_encode($sent['request']['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></div>
    </section>
    <?php endif; ?>

    <section class="card">
      <div class="row" style="justify-content:space-between;margin:0"><h3>Checks</h3>
        <?php if ($canEdit && ($withFlags || Copywriter::lengthProblems($d['checks']))): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="product_id" value="<?= $pid ?>"><button name="action" value="fix" class="ghost">Suggest a fix</button></form><?php endif; ?>
      </div>
      <ul class="checks">
        <?php foreach ($d['checks'] as $c): ?><li class="<?= h($c['status']) ?>"><span class="ic"><?= $icon[$c['status']] ?></span><b><?= h($c['label']) ?></b> <?= h($c['detail']) ?></li><?php endforeach; ?>
      </ul>
      <?php if ($withFlags): ?>
        <h4>Where the problems are</h4>
        <?php foreach ($withFlags as $f): ?><p class="small muted" style="margin:8px 0 0"><?= h(Checks::LABELS[$f]) ?></p><div class="hl"><?= Highlight::html($d['copy'][$f], $flags) ?></div><?php endforeach; ?>
      <?php endif; ?>
    </section>

    <div class="cols2">
      <section class="card"><h4>Shop preview</h4><div class="shop"><h3><?= h($d['copy']['title']) ?></h3><p class="lead"><?= h($d['copy']['short_description']) ?></p><?= toHtml($d['copy']['description']) ?></div></section>
      <section class="card"><h4>Google preview</h4><div class="serp"><span class="u"><?= h(shopDomain($brand)) ?> › products</span><span class="t"><?= h(mb_strimwidth($d['copy']['meta_title'], 0, 63, '…')) ?></span><span class="d"><?= h(mb_strimwidth($d['copy']['meta_description'], 0, 163, '…')) ?></span></div></section>
    </div>

    <?php if (count($drafts) > 1): ?>
    <section class="card"><h4>History</h4>
      <table><tr><th>Version</th><th>Status</th><th>Checks</th><th>Source</th><th>Created</th></tr>
      <?php foreach ($drafts as $x): ?>
        <tr><td><?= (int)$x['version'] ?></td><td><?= h($x['status']) ?></td><td><?= h($x['result']) ?></td><td><?= h($x['source']) ?><?= $x['variant'] ? ', ' . h(strtolower(Prompt::VARIANTS[$x['variant']])) : '' ?><?= $x['edited'] ? ' (' . h($x['note'] ?: 'edited') . ')' : '' ?></td><td><?= h($x['created_at']) ?></td></tr>
      <?php endforeach; ?></table>
    </section>
    <?php endif; ?>
  <?php endif; ?>
  </div>
</div>
