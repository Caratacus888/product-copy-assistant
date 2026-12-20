<section class="card">
  <h2>1. Send the client a template</h2>
  <p>Each client gets a spreadsheet with a column for every fact their products usually have. It opens in Excel or Google Sheets; they fill in one product per row and save it as CSV.</p>
  <div class="buttons"><?php foreach ($brands as $b): ?><a class="btnlink" href="<?= url(['page' => 'template', 'id' => $b['id']]) ?>">⬇ <?= h($b['name']) ?> template</a><?php endforeach; ?></div>
</section>
<section class="card">
  <h2>2. Import the filled-in file</h2>
  <p>Each column becomes a product fact, e.g. <i>Allergens: mustard</i>. Files with a <b>client</b> column (like the sample file) can mix clients.</p>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <label>Client<select name="client_id"><option value="0">Use the client column in the file</option><?php foreach ($brands as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$clientId === (int)$b['id'] ? 'selected' : '' ?>><?= h($b['name']) ?></option><?php endforeach; ?></select></label>
    <label>CSV file <span class="hint">In Excel, use Save As and choose CSV, not .xlsx.</span><input type="file" name="csv" accept=".csv,text/csv"></label>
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
