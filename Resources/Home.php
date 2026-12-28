<?php /** @noinspection PhpUndefinedVariableInspection */ ?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($language) ?>">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($title ?? $message) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style><?= $styles ?></style>
</head>
<body>
<main>
    <h1><?= htmlspecialchars($title ?? $message) ?></h1>
    <?php if ($title !== null): ?>
    <p><?= htmlspecialchars($message) ?></p>
    <?php endif ?>
</main>
<?php if ($release !== null || $copyright !== null): ?>
<footer>
    <?php if ($release !== null): ?>
    <span><?= htmlspecialchars($release) ?></span>
    <?php endif ?>
    <?php if ($copyright !== null): ?>
    <span><?= htmlspecialchars($copyright) ?></span>
    <?php endif ?>
</footer>
<?php endif ?>
</body>
</html>
