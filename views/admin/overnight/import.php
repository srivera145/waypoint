<?php
use EchoDial\Deck\Deck;
use Keel\App\Services\Overnight\OvernightImporter;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$report = $report ?? null;
$csv = (string) ($csv ?? '');
$problem = $report['problem'] ?? null;
$rejected = $report['rejected'] ?? [];
?>
<!DOCTYPE html>
<html <?= Deck::htmlAttributes(lang: 'en') ?> <?= Deck::theme(mode: Theme::serverPreference()) ?>>
<head>
<?php require __DIR__ . '/../../partials/head.php'; ?>
</head>
<body>
    <span id="top" tabindex="-1"></span>

    <main class="container app-page stack stack-6">
        <header class="bar">
            <div class="stack stack-2">
                <nav aria-label="Breadcrumb">
                    <ol class="breadcrumb">
                        <li><a href="/dashboard">Home</a></li>
                        <li><a href="/admin/overnight">Overnight stops</a></li>
                        <li><span aria-current="page">Import</span></li>
                    </ol>
                </nav>
                <h1 class="h2">Import overnight stops</h1>
                <p class="text-muted">One stop per row. The first row names the columns: <code><?= implode('</code>, <code>', OvernightImporter::REQUIRED) ?></code> are required; <code><?= implode('</code>, <code>', OvernightImporter::OPTIONAL) ?></code> are optional. A row with the same name as a stop within 150 m updates it.</p>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../../partials/theme-toggle.php'; ?>
        </header>

        <?php if (is_string($problem)): ?>
        <div class="alert alert-bad" role="alert">
            <?= Deck::icon('alert-circle') ?>
            <div class="alert-body">
                <p class="alert-title">Nothing was imported.</p>
                <p><?= htmlspecialchars($problem) ?></p>
            </div>
        </div>
        <?php elseif ($report !== null): ?>
        <div class="alert <?= $rejected === [] ? 'alert-good' : 'alert-warn' ?>" role="status" data-import-report>
            <?= Deck::icon($rejected === [] ? 'check-circle' : 'alert-triangle') ?>
            <div class="alert-body">
                <p class="alert-title nums">Added <?= (int) $report['created'] ?>, updated <?= (int) $report['updated'] ?>, unchanged <?= (int) $report['unchanged'] ?><?= $rejected !== [] ? ', ' . count($rejected) . ' not imported' : '' ?>.</p>
                <?php if ($report['ignored_columns'] !== []): ?>
                <p>Columns ignored: <?= htmlspecialchars(implode(', ', $report['ignored_columns'])) ?>.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($rejected !== []): ?>
        <section class="stack stack-3" aria-labelledby="import-rejected">
            <h2 class="h5" id="import-rejected">Rows not imported</h2>
            <p class="text-sm text-muted">Fix these and import the file again: rows already imported are matched, not added twice.</p>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col" class="nums">Row</th><th scope="col">Name</th><th scope="col">What to fix</th></tr></thead>
                    <tbody>
                        <?php foreach ($rejected as $row): ?>
                        <tr data-rejected-row="<?= (int) $row['row'] ?>">
                            <td class="nums"><?= (int) $row['row'] ?></td>
                            <td><?= htmlspecialchars($row['name'] !== '' ? $row['name'] : '(no name)') ?></td>
                            <td><?= htmlspecialchars(implode(' ', $row['errors'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <form method="POST" action="/admin/overnight/import" enctype="multipart/form-data" class="card" novalidate>
            <?= Csrf::field() ?>
            <div class="card-body stack stack-4">
                <div class="field">
                    <label class="label" for="overnight-file">CSV file</label>
                    <input type="file" class="input" id="overnight-file" name="csv_file" accept=".csv,text/csv">
                </div>
                <div class="field">
                    <label class="label" for="overnight-text">Or paste the CSV</label>
                    <textarea class="textarea nums" id="overnight-text" name="csv_text" rows="8" spellcheck="false"><?= htmlspecialchars($csv) ?></textarea>
                    <p class="help">Up to <?= number_format(OvernightImporter::MAX_ROWS) ?> rows. rv_hookups and reservable are yes, no or unknown; hookup_types is any of 30A, 50A, water, sewer, separated by semicolons; last_verified is YYYY-MM-DD.</p>
                </div>
            </div>
            <div class="card-footer cluster">
                <a class="btn" href="/admin/overnight">Back</a>
                <button type="submit" class="btn btn-primary push">Import</button>
            </div>
        </form>
    </main>
</body>
</html>
