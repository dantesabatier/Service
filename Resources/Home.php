<?php /** @noinspection PhpUndefinedVariableInspection */ ?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($language) ?>">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars((string)$title) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style nonce="<?= htmlspecialchars($nonce) ?>">
        * {
            box-sizing: border-box;
        }

        html {
            color-scheme: light;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            padding: clamp(1.5rem, 5vw, 4rem);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: #ffffff;
            color: #16181d;
            line-height: 1.5;
        }

        main {
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
            padding-bottom: clamp(1.5rem, 4vw, 3rem);
        }

        h1 {
            margin: 0;
            font-size: clamp(2.75rem, 10vw, 8rem);
            font-weight: 650;
            line-height: 1;
            letter-spacing: -0.035em;
            overflow-wrap: anywhere;
            text-wrap: balance;
        }

        p {
            margin: 1.25rem 0 0;
            color: #4b515c;
            font-size: 1.25rem;
        }

        footer {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 0.25rem 2rem;
            padding-top: 1.25rem;
            border-top: 2px solid #16181d;
            color: #4b515c;
            font-size: 0.95rem;
        }
    </style>
</head>
<body>
<main>
    <h1><?= htmlspecialchars((string)$title) ?></h1>
    <p><?= htmlspecialchars($message) ?></p>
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
