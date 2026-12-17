<?php

/**
 * Upload-Seite, eingebunden aus Upload::respond().
 *
 * @var ContentMcp\Upload $this
 * @var list<array<string, mixed>> $uploaded
 * @var list<string> $errors
 * @var bool $form
 */

?><!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dateien hochladen – <?= rex_escape(rex::getServerName()) ?></title>
    <style nonce="<?= rex_response::getNonce() ?>">
        body { max-width: 36rem; margin: 3rem auto; padding: 0 1rem; font: 1rem/1.5 system-ui, sans-serif; color: #222; }
        h1 { font-size: 1.4rem; }
        input { display: block; box-sizing: border-box; width: 100%; padding: 3rem 1rem; border: 2px dashed #999; }
        button { margin-top: 1rem; padding: .6rem 1.4rem; font: inherit; }
        .error { color: #a00; }
    </style>
</head>
<body>
    <h1>Dateien hochladen – <?= rex_escape(rex::getServerName()) ?></h1>
    <?php if ([] !== $uploaded): ?>
        <p>Hochgeladen:</p>
        <ul>
            <?php foreach ($uploaded as $file): ?>
                <li><?= rex_escape($file['original_name']) ?></li>
            <?php endforeach ?>
        </ul>
        <p>Sag jetzt im Chat Bescheid, dass die Dateien da sind.</p>
    <?php endif ?>
    <?php foreach ($errors as $error): ?>
        <p class="error"><?= rex_escape($error) ?></p>
    <?php endforeach ?>
    <?php if ($form): ?>
        <form method="post" enctype="multipart/form-data">
            <label for="files">Bilder oder PDF auswählen oder hier hineinziehen, höchstens <?= rex_escape(rex_formatter::bytes($this->maxBytes())) ?> pro Datei:</label>
            <input type="file" id="files" name="files[]" multiple required accept=".<?= implode(',.', self::EXTENSIONS) ?>">
            <button type="submit">Hochladen</button>
        </form>
    <?php endif ?>
</body>
</html>
