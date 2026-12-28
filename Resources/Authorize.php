<?php /** @noinspection PhpUndefinedVariableInspection */ ?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($language) ?>">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($title) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <style nonce="<?= htmlspecialchars($nonce) ?>">
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 1.5rem;
            font-family: "Inter", "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: #0f0f12;
            color: #d1d1d1;
            line-height: 1.5;
        }

        main {
            width: 100%;
            max-width: 26rem;
            padding: 2rem;
            background: #16161a;
            border: 1px solid #33333a;
            border-radius: 12px;
        }

        .server {
            margin: 0 0 0.5rem;
            color: #a1a1aa;
            font-size: 0.9rem;
        }

        h1 {
            margin: 0 0 0.75rem;
            color: #ffffff;
            font-size: 1.4rem;
            font-weight: 600;
            line-height: 1.3;
            overflow-wrap: anywhere;
        }

        p {
            margin: 0 0 1.25rem;
        }

        dl {
            display: grid;
            grid-template-columns: auto 1fr;
            gap: 0.4rem 1rem;
            margin: 0 0 1.25rem;
            padding: 0.9rem 1rem;
            background: #0f0f12;
            border: 1px solid #2a2a30;
            border-radius: 8px;
        }

        dt {
            color: #a1a1aa;
        }

        dd {
            margin: 0;
            color: #ffffff;
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .notice {
            padding: 0.75rem 1rem;
            border-radius: 8px;
            border: 1px solid #854d0e;
            background: #241a08;
            color: #fde68a;
            font-size: 0.92rem;
        }

        .error {
            border-color: #991b1b;
            background: #2a1010;
            color: #fecaca;
        }

        label {
            display: block;
            margin-bottom: 0.3rem;
            color: #e4e4e7;
        }

        input {
            width: 100%;
            margin-bottom: 1rem;
            padding: 0.65rem 0.75rem;
            font: inherit;
            color: #ffffff;
            background: #0f0f12;
            border: 1px solid #6e6e77;
            border-radius: 8px;
        }

        .actions {
            display: flex;
            flex-direction: row-reverse;
            gap: 0.75rem;
            margin-top: 0.5rem;
        }

        button {
            padding: 0.65rem 1rem;
            font: inherit;
            font-weight: 600;
            color: #ffffff;
            background: transparent;
            border: 1px solid #6e6e77;
            border-radius: 8px;
            cursor: pointer;
        }

        button.primary {
            flex: 1;
            background: #4f46e5;
            border-color: #4f46e5;
        }

        input:focus-visible, button:focus-visible {
            outline: 2px solid #a5b4fc;
            outline-offset: 2px;
        }
    </style>
</head>
<body>
<main>
    <p class="server"><?= htmlspecialchars($serverName) ?></p>
    <h1><?= htmlspecialchars($title) ?></h1>
    <p><?= htmlspecialchars($message) ?></p>
    <?php if (isset($fields)): ?>
    <dl>
        <dt><?= htmlspecialchars($labels["client"]) ?></dt>
        <dd><?= htmlspecialchars($clientHost) ?></dd>
        <dt><?= htmlspecialchars($labels["redirect"]) ?></dt>
        <dd><?= htmlspecialchars($redirectHost) ?></dd>
    </dl>
    <?php if ($warning !== null): ?>
    <p class="notice"><?= htmlspecialchars($warning) ?></p>
    <?php endif ?>
    <?php if ($error !== null): ?>
    <p class="notice error" role="alert"><?= htmlspecialchars($error) ?></p>
    <?php endif ?>
    <form method="post" action="<?= htmlspecialchars($action) ?>">
        <?php foreach ($fields as $name => $value): ?>
        <input type="hidden" name="<?= htmlspecialchars($name) ?>" value="<?= htmlspecialchars($value) ?>">
        <?php endforeach ?>
        <label for="username"><?= htmlspecialchars($labels["username"]) ?></label>
        <input id="username" name="username" value="<?= htmlspecialchars($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required<?= $username === "" ? " autofocus" : "" ?>>
        <label for="password"><?= htmlspecialchars($labels["password"]) ?></label>
        <input id="password" name="password" type="password" autocomplete="current-password" required<?= $username === "" ? "" : " autofocus" ?>>
        <div class="actions">
            <button class="primary"><?= htmlspecialchars($labels["allow"]) ?></button>
            <button name="decision" value="<?= htmlspecialchars($denyDecision) ?>" formnovalidate><?= htmlspecialchars($labels["deny"]) ?></button>
        </div>
    </form>
    <?php endif ?>
</main>
</body>
</html>
