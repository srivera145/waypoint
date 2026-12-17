<?php
use EchoDial\Deck\Deck;
use Keel\App\Controllers\FactAdminController;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$facts = $facts ?? [];
$counts = $counts ?? ['active' => 0, 'retired' => 0, 'flagged' => 0];
$query = (string) ($query ?? '');
$filter = (string) ($filter ?? '');
$today = gmdate('Y-m-d');
$pageLink = static fn (int $page): string => '/admin/facts?' . http_build_query(array_filter(['q' => $query, 'filter' => $filter, 'page' => $page > 1 ? $page : null]));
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
                        <li><span aria-current="page">Fun facts</span></li>
                    </ol>
                </nav>
                <h1 class="h2">Fun facts</h1>
                <p class="text-muted">Discovery's facts about states, towns and landmarks, written by AI and shared by every driver. Each "that's wrong" from a different driver is a flag; three retire a fact.</p>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../../partials/theme-toggle.php'; ?>
        </header>

        <?php if (is_string($status ?? null)): ?>
        <div class="alert alert-good" role="status">
            <?= Deck::icon('check-circle') ?>
            <p><?= htmlspecialchars($status) ?></p>
        </div>
        <?php endif; ?>

        <div class="cluster cluster-tight" data-fact-counts>
            <span class="badge badge-good nums"><?= (int) $counts['active'] ?> active</span>
            <span class="badge badge-bad nums"><?= (int) $counts['flagged'] ?> flagged</span>
            <span class="badge nums"><?= (int) $counts['retired'] ?> retired</span>
        </div>

        <form method="GET" action="/admin/facts" class="cluster" role="search">
            <div class="field grow">
                <label class="label sr-only" for="facts-q">Search</label>
                <input type="search" class="input" id="facts-q" name="q" value="<?= htmlspecialchars($query) ?>" placeholder="Place or text">
            </div>
            <div class="field">
                <label class="label sr-only" for="facts-filter">Show</label>
                <select class="select" id="facts-filter" name="filter">
                    <?php foreach (FactAdminController::FILTERS as $value => $label): ?>
                    <option value="<?= $value ?>"<?= $filter === $value ? ' selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn">Search</button>
        </form>

        <section class="stack stack-3" aria-label="Facts">
            <p class="text-sm text-muted nums"><?= (int) ($total ?? 0) ?> <?= (int) ($total ?? 0) === 1 ? 'fact' : 'facts' ?></p>

            <?php if ($facts === []): ?>
            <p class="text-sm text-muted">None.</p>
            <?php endif; ?>

            <?php foreach ($facts as $fact): ?>
            <?php $expired = $fact['expires_at'] !== null && $fact['expires_at'] <= $today; ?>
            <article class="card" data-fact="<?= (int) $fact['id'] ?>">
                <div class="card-body stack stack-2">
                    <div class="cluster cluster-tight">
                        <span class="badge <?= $fact['status'] === 'active' ? ($fact['flag_count'] > 0 ? 'badge-warn' : 'badge-good') : '' ?>"><?= htmlspecialchars(ucfirst($fact['status'])) ?></span>
                        <span class="badge nums" title="Flags"><?= (int) $fact['flag_count'] ?> <?= (int) $fact['flag_count'] === 1 ? 'flag' : 'flags' ?></span>
                        <?php if ($fact['time_sensitive']): ?>
                        <span class="badge <?= $expired ? 'badge-bad' : 'badge-warn' ?> nums"><?= $expired ? 'Expired' : 'Expires' ?> <?= htmlspecialchars((string) $fact['expires_at']) ?></span>
                        <?php endif; ?>
                        <span class="text-sm text-muted">#<?= (int) $fact['id'] ?> · <?= htmlspecialchars($fact['place_name']) ?> · <?= htmlspecialchars(str_replace('_', ' ', $fact['category'])) ?> · said <?= (int) $fact['times_used'] ?>×</span>
                    </div>
                    <p><?= htmlspecialchars($fact['fact']) ?></p>
                    <p class="text-sm text-muted"><?= htmlspecialchars($fact['place_ref']) ?> · confidence <?= number_format($fact['confidence'], 2) ?> · <?= htmlspecialchars($fact['model']) ?></p>
                    <div class="cluster cluster-tight">
                        <a class="btn btn-sm" href="/admin/facts/<?= (int) $fact['id'] ?>/edit"><?= Deck::icon('edit-sm', 'icon icon-sm') ?> Edit</a>
                        <?php if ($fact['status'] !== 'retired'): ?>
                        <form method="POST" action="/admin/facts/<?= (int) $fact['id'] ?>/retire">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-sm btn-danger">Retire</button>
                        </form>
                        <?php endif; ?>
                        <?php if ($fact['status'] !== 'active' || $fact['flag_count'] > 0): ?>
                        <form method="POST" action="/admin/facts/<?= (int) $fact['id'] ?>/reactivate">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-sm btn-soft"><?= $fact['status'] === 'active' ? 'Clear flags' : 'Reactivate' ?></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>

            <?php if (($pages ?? 1) > 1): ?>
            <nav class="cluster" aria-label="Pages">
                <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= htmlspecialchars($pageLink($page - 1)) ?>">Previous</a><?php endif; ?>
                <span class="text-sm text-muted nums">Page <?= (int) $page ?> of <?= (int) $pages ?></span>
                <?php if ($page < $pages): ?><a class="btn btn-sm" href="<?= htmlspecialchars($pageLink($page + 1)) ?>">Next</a><?php endif; ?>
            </nav>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
