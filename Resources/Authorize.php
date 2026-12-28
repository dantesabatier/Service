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

        html {
            color-scheme: light;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 2rem 1.5rem;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: #ffffff;
            color: #16181d;
            line-height: 1.5;
        }

        main {
            width: 100%;
            max-width: 27rem;
        }

        .server {
            margin: 0 0 1.5rem;
            padding-bottom: 0.9rem;
            border-bottom: 2px solid #16181d;
            font-weight: 650;
            overflow-wrap: anywhere;
        }

        h1 {
            margin: 0 0 0.75rem;
            font-size: 1.75rem;
            font-weight: 650;
            line-height: 1.2;
            letter-spacing: -0.02em;
            overflow-wrap: anywhere;
            text-wrap: balance;
        }

        p {
            margin: 0 0 1.25rem;
        }

        dl {
            display: grid;
            grid-template-columns: auto 1fr;
            gap: 0.35rem 1.25rem;
            margin: 0 0 1.5rem;
        }

        dt {
            color: #4b515c;
        }

        dd {
            margin: 0;
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .notice {
            padding: 0.75rem 1rem;
            border-radius: 6px;
            background: #fff4d6;
            color: #5c3d00;
        }

        .error {
            background: #fdeaea;
            color: #8f1414;
        }

        label {
            display: block;
            margin-bottom: 0.35rem;
            font-weight: 500;
        }

        input {
            width: 100%;
            min-height: 2.75rem;
            margin-bottom: 1rem;
            padding: 0.5rem 0.75rem;
            font: inherit;
            color: inherit;
            background: #ffffff;
            border: 1px solid #767c88;
            border-radius: 6px;
        }

        .actions {
            display: flex;
            flex-flow: row-reverse wrap;
            gap: 0.75rem;
            margin-top: 0.5rem;
        }

        button {
            flex: 1 0 auto;
            min-height: 2.75rem;
            padding: 0.5rem 1.1rem;
            font: inherit;
            font-weight: 600;
            color: inherit;
            background: #ffffff;
            border: 1px solid #767c88;
            border-radius: 6px;
            cursor: pointer;
        }

        button.primary {
            flex-grow: 3;
            color: #ffffff;
            background: #16181d;
            border-color: #16181d;
        }

        input:focus-visible, button:focus-visible {
            outline: 3px solid #1f6feb;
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
    <p class="notice error" id="error" role="alert"><?= htmlspecialchars($error) ?></p>
    <?php endif ?>
    <form method="post" action="<?= htmlspecialchars($action) ?>">
        <?php foreach ($fields as $name => $value): ?>
        <input type="hidden" name="<?= htmlspecialchars($name) ?>" value="<?= htmlspecialchars($value) ?>">
        <?php endforeach ?>
        <label for="username"><?= htmlspecialchars($labels["username"]) ?></label>
        <input id="username" name="username" value="<?= htmlspecialchars($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required<?= $error === null ? "" : " aria-describedby=\"error\"" ?><?= $username === "" ? " autofocus" : "" ?>>
        <label for="password"><?= htmlspecialchars($labels["password"]) ?></label>
        <input id="password" name="password" type="password" autocomplete="current-password" required<?= $error === null ? "" : " aria-describedby=\"error\"" ?><?= $username === "" ? "" : " autofocus" ?>>
        <div class="actions">
            <button class="primary"><?= htmlspecialchars($labels["allow"]) ?></button>
            <button name="decision" value="<?= htmlspecialchars($denyDecision) ?>" formnovalidate><?= htmlspecialchars($labels["deny"]) ?></button>
        </div>
    </form>
    <?php endif ?>
</main>
</body>
</html>
