<section class="card">
  <h2>Import a product range</h2>
  <p>Upload a CSV with the columns <b>client</b>, <b>sku</b>, <b>name</b> and <b>facts</b> (facts separated by <code>|</code>). A client's WooCommerce product export can be turned into this in a spreadsheet.</p>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <label>CSV file<input type="file" name="csv" accept=".csv,text/csv"></label>
    <div class="buttons">
      <button name="action" value="import_preview">Preview</button>
      <button name="action" value="import_sample" class="ghost" formnovalidate>Use the sample file (4 products)</button>
      <a href="?page=sample_csv">Download the sample file</a>
    </div>
  </form>
</section>
<?php if ($rows !== null): $ok = count(array_filter($rows, fn($r) => $r['problem'] === '')); ?>
<section class="card">
  <h3>Preview</h3>
  <table>
    <tr><th>Client</th><th>SKU</th><th>Name</th><th>Facts</th><th></th></tr>
    <?php foreach ($rows as $r): ?>
      <tr><td><?= h($r['client']) ?></td><td><?= h($r['sku']) ?></td><td><?= h($r['name']) ?></td><td class="muted small"><?= nl2br(h($r['facts'])) ?></td>
        <td><?= $r['problem'] ? '<span class="badge red">' . h($r['problem']) . '</span>' : '<span class="badge green">Ready</span>' ?></td></tr>
    <?php endforeach; ?>
  </table>
  <form method="post" class="buttons" style="margin-top:12px">
    <?= csrf_field() ?>
    <button name="action" value="import_confirm" <?= $ok ? '' : 'disabled' ?>>Import <?= $ok ?> product<?= $ok === 1 ? '' : 's' ?></button>
    <?php if (count($rows) - $ok): ?><span class="muted"><?= count($rows) - $ok ?> row(s) will be skipped.</span><?php endif; ?>
  </form>
</section>
<?php endif; ?>
