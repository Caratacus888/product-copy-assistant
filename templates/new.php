<section class="card narrow">
  <h2>Add a product</h2>
  <?php if (!$live): ?><p class="note">Demo mode: copy for new products needs an API key in <code>.env</code>.</p><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label>Client<select name="brand_id" required><?php foreach ($brands as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['name']) ?> (<?= h($b['sector']) ?>)</option><?php endforeach; ?></select></label>
    <label>SKU<input name="sku" required placeholder="e.g. FS-WOOL-JMP"></label>
    <label>Product name<input name="name" required placeholder="e.g. Coniston Wool Jumper"></label>
    <label>Product facts <span class="hint">One per line. Only what's true: the AI is told to use nothing else.</span>
      <textarea name="facts" rows="8" required placeholder="Material: 100% British lambswool&#10;Fit: relaxed, chunky knit&#10;Sizes: S to XL&#10;Care: hand wash cold"></textarea></label>
    <button>Add product</button>
  </form>
</section>
