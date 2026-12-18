<?php $r = $brand['rules'] ?? []; $req = ($r['required_if_fact'] ?? [])[0]['fact'] ?? ''; ?>
<p class="crumb"><a href="?page=clients">← All clients</a></p>
<section class="card narrow">
  <h2><?= $brand ? 'Edit ' . h($brand['name']) : 'Add a client' ?></h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_client"><input type="hidden" name="brand_id" value="<?= (int)($brand['id'] ?? 0) ?>">
    <label>Client name<input name="name" required value="<?= h($brand['name'] ?? '') ?>" placeholder="e.g. Tarn Coffee Roasters"></label>
    <label>Sector<input name="sector" required value="<?= h($brand['sector'] ?? '') ?>" placeholder="e.g. Speciality coffee"></label>
    <label>Brand voice <span class="hint">How they sound. This goes straight into the AI's instructions.</span>
      <textarea name="voice" rows="4" required placeholder="Friendly and knowledgeable, like a barista who loves their job. British spelling."><?= h($brand['voice'] ?? '') ?></textarea></label>
    <label>Blocked words <span class="hint">Separated by commas</span>
      <textarea name="banned" rows="3" placeholder="e.g. healthy, boosts, best in the world"><?= h(implode(', ', $r['banned'] ?? [])) ?></textarea></label>
    <label>If a blocked word is used<select name="severity">
      <option value="fail" <?= ($r['banned_severity'] ?? 'fail') !== 'warn' ? 'selected' : '' ?>>Block it (must be fixed before approval)</option>
      <option value="warn" <?= ($r['banned_severity'] ?? '') === 'warn' ? 'selected' : '' ?>>Warn only (a person decides)</option></select></label>
    <label>Why these words are blocked <span class="hint">Shown to reviewers</span><input name="reason" value="<?= h($r['banned_reason'] ?? '') ?>" placeholder="e.g. Food copy can't make health claims."></label>
    <label class="chk"><input type="checkbox" name="no_exclamation" value="1" <?= !empty($r['no_exclamation']) ? 'checked' : '' ?>> No exclamation marks</label>
    <label>Required mention <span class="hint">Optional. If the facts have this line, the copy must mention it (e.g. allergens)</span><input name="required_fact" value="<?= h($req) ?>" placeholder="e.g. allergens"></label>
    <label>Template columns <span class="hint">The facts this client's products usually have, separated by commas. Used for their import spreadsheet.</span><input name="template_columns" value="<?= h(implode(', ', $brand['template_columns'] ?? Importer::DEFAULT_COLUMNS)) ?>"></label>
    <button><?= $brand ? 'Save and re-check drafts' : 'Add client' ?></button>
  </form>
</section>
