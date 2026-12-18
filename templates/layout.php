<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Product copy assistant</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<header>
  <div><h1><a href="?">Product copy assistant</a></h1><p>AI writes product copy in each client's brand voice. Fixed checks and a person decide what goes live.</p></div>
  <nav><a href="?">Products</a><a href="?page=import">Import</a><a href="?page=clients">Clients</a><a href="?page=data">Data</a><a href="?page=new">+ Add product</a><a href="?page=export">Export CSV</a></nav>
</header>
<?php if (!$live): ?><div class="mode">Demo mode: no API key set, so the sample products use saved copy. Add <code>ANTHROPIC_API_KEY</code> to <code>.env</code> to write copy live with Claude.</div><?php endif; ?>
<main>
<?php if ($flash): ?><p class="flash <?= h($flash[1]) ?>"><?= h($flash[0]) ?></p><?php endif; ?>
<?= $content ?>
</main>
</body>
</html>
