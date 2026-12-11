<?php

declare(strict_types=1);

use SqlToMigration\Generate\ConversionResult;
use SqlToMigration\Generate\SchemaConverter;

require __DIR__ . '/../bootstrap.php';

const MAX_BYTES = 524288;

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * A small PHP highlighter, enough to make the generated migration readable
 * without pulling in a library.
 */
function highlight(string $code): string
{
    $classes = [
        T_OPEN_TAG => 'tok-tag',
        T_VARIABLE => 'tok-var',
        T_CONSTANT_ENCAPSED_STRING => 'tok-str',
        T_COMMENT => 'tok-comment',
        T_DOC_COMMENT => 'tok-comment',
        T_OBJECT_OPERATOR => 'tok-op',
        T_DOUBLE_COLON => 'tok-op',
        T_STRING => 'tok-name',
        T_RETURN => 'tok-kw',
        T_PUBLIC => 'tok-kw',
        T_FUNCTION => 'tok-kw',
        T_CLASS => 'tok-kw',
        T_NEW => 'tok-kw',
        T_USE => 'tok-kw',
        T_NAMESPACE => 'tok-kw',
    ];

    $html = '';

    foreach (token_get_all($code) as $token) {
        if (is_array($token)) {
            [$id, $text] = $token;
            $class = $classes[$id] ?? null;
            $html .= $class === null ? e($text) : sprintf('<span class="%s">%s</span>', $class, e($text));
            continue;
        }

        $html .= e($token);
    }

    return $html;
}

$sql = '';
$result = null;
$error = null;
$fileName = null;
$examplePath = is_file(__DIR__ . '/../examples/shop.sql')
    ? __DIR__ . '/../examples/shop.sql'
    : __DIR__ . '/examples/shop.sql';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sql = isset($_POST['sql']) && is_string($_POST['sql']) ? $_POST['sql'] : '';

    if (isset($_FILES['file']) && is_array($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $uploaded = $_FILES['file'];
        if (($uploaded['size'] ?? 0) > MAX_BYTES) {
            $error = 'That file is larger than 512 KB. Split the dump and convert it in parts.';
        } else {
            $contents = file_get_contents((string) $uploaded['tmp_name']);
            if ($contents !== false) {
                $sql = $contents;
                $fileName = basename((string) $uploaded['name']);
            }
        }
    }

    if ($error === null && strlen($sql) > MAX_BYTES) {
        $error = 'That SQL is larger than 512 KB. Split the dump and convert it in parts.';
    }

    if ($error === null && trim($sql) === '') {
        $error = 'Paste a CREATE TABLE statement or drop a .sql file first.';
    }

    if ($error === null) {
        $result = (new SchemaConverter())->convert($sql);
    }
} elseif (isset($_GET['example'])) {
    $sql = (string) file_get_contents($examplePath);
    $result = (new SchemaConverter())->convert($sql);
}

if ($result instanceof ConversionResult && ($_POST['format'] ?? '') === 'zip') {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('The zip extension is not available on this server.');
    }

    $zip = new ZipArchive();
    $path = tempnam(sys_get_temp_dir(), 'migrations');
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach ($result->migrations as $migration) {
        $zip->addFromString($migration['filename'], $migration['code']);
    }

    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="laravel-migrations.zip"');
    header('Content-Length: ' . (string) filesize($path));
    readfile($path);
    unlink($path);
    exit;
}

$tables = $result instanceof ConversionResult ? count($result->migrations) : 0;
$zipAvailable = class_exists('ZipArchive');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>SQL to Migration - MySQL CREATE TABLE into Laravel migrations</title>
<meta name="description" content="Paste a MySQL dump and get Laravel migrations back: types, defaults, indexes, foreign keys and table options, in dependency order." />
<link rel="stylesheet" href="style.css" />
</head>
<body>
<header class="topbar">
    <div class="brand">
        <span class="mark" aria-hidden="true">M</span>
        <div>
            <h1>SQL to Migration</h1>
            <p class="tagline">MySQL <code>CREATE TABLE</code> in, Laravel migrations out.</p>
        </div>
    </div>
    <a class="ghost-button" href="https://github.com/mostafawebdev/sql-to-migration" rel="noopener">Source on GitHub</a>
</header>

<main>
    <p class="notice">Nothing is stored. The SQL is converted in memory and never written to disk or a database.</p>

    <form class="panel convert" method="post" action="index.php" enctype="multipart/form-data">
        <div class="panel-head">
            <h2>Your SQL</h2>
            <div class="head-actions">
                <a class="linkish" href="index.php?example=1">Load the example schema</a>
            </div>
        </div>
        <label class="visually-hidden" for="sql">MySQL SQL</label>
        <textarea id="sql" name="sql" spellcheck="false" placeholder="CREATE TABLE `users` (&#10;  `id` bigint unsigned NOT NULL AUTO_INCREMENT,&#10;  `email` varchar(191) NOT NULL,&#10;  PRIMARY KEY (`id`)&#10;) ENGINE=InnoDB;"><?= e($sql) ?></textarea>
        <div class="convert-actions">
            <label class="file-field">
                <span>or upload a .sql file</span>
                <input type="file" name="file" accept=".sql,text/plain" />
            </label>
            <button class="primary" type="submit">Convert</button>
        </div>
        <?php if ($error !== null): ?>
            <p class="error" role="alert"><?= e($error) ?></p>
        <?php endif; ?>
    </form>

    <?php if ($result instanceof ConversionResult): ?>
        <?php if ($result->isEmpty()): ?>
            <section class="panel">
                <div class="panel-head"><h2>Nothing to convert</h2></div>
                <div class="empty">
                    <?php foreach ($result->warnings as $warning): ?>
                        <p><?= e($warning) ?></p>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php else: ?>
            <section class="summary">
                <div>
                    <strong><?= $tables ?></strong> migration<?= $tables === 1 ? '' : 's' ?>
                    <span class="dot">&middot;</span>
                    <?= count($result->tableNames()) ?> table<?= count($result->tableNames()) === 1 ? '' : 's' ?>
                    <span class="dot">&middot;</span>
                    <?= $result->statements ?> statement<?= $result->statements === 1 ? '' : 's' ?> read,
                    <?= $result->skippedStatements ?> skipped
                    <?php if ($fileName !== null): ?>
                        <span class="dot">&middot;</span> from <?= e($fileName) ?>
                    <?php endif; ?>
                </div>
                <form method="post" action="index.php">
                    <input type="hidden" name="sql" value="<?= e($sql) ?>" />
                    <input type="hidden" name="format" value="zip" />
                    <button class="secondary" type="submit" <?= $zipAvailable ? '' : 'disabled title="The zip extension is off on this server"' ?>>Download all as .zip</button>
                </form>
            </section>

            <?php if ($result->warnings !== []): ?>
                <section class="panel notes">
                    <div class="panel-head"><h2>Worth knowing</h2></div>
                    <ul>
                        <?php foreach ($result->warnings as $warning): ?>
                            <li><?= e($warning) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php foreach ($result->migrations as $migration): ?>
                <section class="panel migration">
                    <div class="panel-head">
                        <h2><?= e($migration['filename']) ?></h2>
                        <div class="head-actions">
                            <button class="secondary copy" type="button" data-target="code-<?= e($migration['table']) ?>">Copy</button>
                        </div>
                    </div>
                    <pre id="code-<?= e($migration['table']) ?>"><code><?= highlight($migration['code']) ?></code></pre>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>
</main>

<footer>
    <span>Built by Mostafa Ahmed. MIT licensed.</span>
    <span>Order follows the foreign keys: a table is created after the tables it points at.</span>
</footer>

<script>
document.querySelectorAll('.copy').forEach(function (button) {
    button.addEventListener('click', function () {
        var code = document.getElementById(button.dataset.target);
        if (!code) return;
        var text = code.innerText;
        var done = function () {
            button.textContent = 'Copied';
            setTimeout(function () { button.textContent = 'Copy'; }, 1600);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () {});
            return;
        }
        var range = document.createRange();
        range.selectNodeContents(code);
        var selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        done();
    });
});
</script>
</body>
</html>
