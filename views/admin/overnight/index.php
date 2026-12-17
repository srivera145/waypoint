<?php
use EchoDial\Deck\Deck;
use Keel\App\Models\OvernightStop;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$stops = $stops ?? [];
$counts = $counts ?? [];
$pending = $pending ?? [];
$query = (string) ($query ?? '');
$filter = (string) ($filter ?? '');
$page = (int) ($page ?? 1);
$pages = (int) ($pages ?? 1);
$hookupBadges = [OvernightStop::YES => 'badge-good', OvernightStop::NO => 'badge-bad', OvernightStop::UNKNOWN => ''];
$hookupLabels = [OvernightStop::YES => 'RV hookups: yes', OvernightStop::NO => 'RV hookups: no', OvernightStop::UNKNOWN => 'RV hookups: unknown'];
$pageLink = static fn (int $to): string => '/admin/overnight?' . http_build_query(array_filter(['q' => $query, 'status' => $filter, 'page' => $to > 1 ? $to : null]));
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
                        <li><span aria-current="page">Overnight stops</span></li>
                    </ol>
                </nav>
                <h1 class="h2">Overnight stops</h1>
                <p class="text-muted">Places to stop for the night that drivers find from the driving view. Add only what Waypoint may use: your own checks, an operator's permission, or open data. Never copy from a company's website against its terms.</p>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../../partials/theme-toggle.php'; ?>
        </header>

        <?php if (is_string($status ?? null)): ?>
        <div class="alert alert-good" role="status">
            <?= Deck::icon('check-circle') ?>
            <p><?= htmlspecialchars($status) ?></p>
        </div>
        <?php endif; ?>

        <div class="cluster">
            <a class="btn btn-primary" href="/admin/overnight/create"><?= Deck::icon('plus') ?> Add a stop</a>
            <a class="btn" href="/admin/overnight/import"><?= Deck::icon('upload') ?> Import a CSV</a>
        </div>

        <section class="stack stack-3" aria-labelledby="overnight-counts">
            <h2 class="h5" id="overnight-counts">By brand</h2>
            <?php if ($counts === []): ?>
            <p class="text-sm text-muted">No stops yet.</p>
            <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Brand</th><th scope="col" class="nums">Hookups yes</th><th scope="col" class="nums">No</th><th scope="col" class="nums">Unknown</th></tr></thead>
                    <tbody>
                        <?php foreach ($counts as $brand => $row): ?>
                        <tr>
                            <th scope="row"><?= htmlspecialchars($brand === '' ? 'No brand' : $brand) ?></th>
                            <td class="nums"><?= (int) $row['yes'] ?></td>
                            <td class="nums"><?= (int) $row['no'] ?></td>
                            <td class="nums"><?= (int) $row['unknown'] ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <section class="stack stack-3" aria-labelledby="overnight-list">
            <h2 class="h5" id="overnight-list">Stops <span class="badge nums"><?= (int) ($total ?? 0) ?></span></h2>
            <form method="GET" action="/admin/overnight" class="cluster" role="search">
                <div class="field grow">
                    <label class="label sr-only" for="overnight-q">Search</label>
                    <input type="search" class="input" id="overnight-q" name="q" value="<?= htmlspecialchars($query) ?>" placeholder="Name, brand or source">
                </div>
                <div class="field">
                    <label class="label sr-only" for="overnight-status">Show</label>
                    <select class="select" id="overnight-status" name="status">
                        <option value="">All current</option>
                        <?php foreach ([OvernightStop::YES => 'Hookups yes', OvernightStop::NO => 'Hookups no', OvernightStop::UNKNOWN => 'Hookups unknown', 'retired' => 'Retired'] as $value => $label): ?>
                        <option value="<?= $value ?>"<?= $filter === $value ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn">Search</button>
            </form>

            <?php if ($stops === []): ?>
            <p class="text-sm text-muted">None.</p>
            <?php endif; ?>

            <?php foreach ($stops as $stop): ?>
            <?php $reports = $pending[$stop['id']] ?? ['yes' => 0, 'no' => 0]; ?>
            <article class="card" data-stop="<?= (int) $stop['id'] ?>">
                <div class="card-body stack stack-2">
                    <div class="cluster cluster-tight">
                        <span class="badge <?= $hookupBadges[$stop['rv_hookups']] ?>"><?= $hookupLabels[$stop['rv_hookups']] ?></span>
                        <?php if ($stop['retired_at'] !== null): ?>
                        <span class="badge">Retired</span>
                        <?php endif; ?>
                        <?php if ($stop['status_source'] === 'reports'): ?>
                        <span class="badge">Set by reports</span>
                        <?php endif; ?>
                        <span class="text-sm text-muted">#<?= (int) $stop['id'] ?><?= $stop['brand'] !== null ? ' · ' . htmlspecialchars($stop['brand']) : '' ?></span>
                    </div>
                    <p class="fw-semi"><?= htmlspecialchars($stop['name']) ?></p>
                    <dl class="rb-review-facts">
                        <?php if ($stop['hookup_types'] !== []): ?>
                        <div><dt>Hookups</dt><dd><?= htmlspecialchars(implode(', ', $stop['hookup_types'])) ?></dd></div>
                        <?php endif; ?>
                        <div><dt>Sites</dt><dd class="nums"><?= $stop['sites'] === null ? 'Not given' : (int) $stop['sites'] ?></dd></div>
                        <div><dt>Reservable</dt><dd><?= htmlspecialchars(ucfirst($stop['reservable'])) ?></dd></div>
                        <div><dt>Source</dt><dd><?= htmlspecialchars($stop['source']) ?></dd></div>
                        <div><dt>Last checked</dt><dd class="nums"><?= $stop['last_verified_at'] === null ? 'Never' : htmlspecialchars(substr($stop['last_verified_at'], 0, 10)) ?></dd></div>
                        <div><dt>Reports since</dt><dd class="nums"><?= (int) $reports['yes'] ?> yes · <?= (int) $reports['no'] ?> no</dd></div>
                        <div><dt>Place</dt><dd class="nums"><?= htmlspecialchars(number_format($stop['lat'], 5) . ', ' . number_format($stop['lng'], 5)) ?><?= $stop['osm_ref'] !== null ? ' · OSM ' . htmlspecialchars($stop['osm_ref']) : '' ?></dd></div>
                    </dl>
                    <div class="cluster cluster-tight">
                        <a class="btn btn-sm" href="/admin/overnight/<?= (int) $stop['id'] ?>/edit"><?= Deck::icon('edit-sm', 'icon icon-sm') ?> Edit</a>
                        <?php if ($stop['retired_at'] === null): ?>
                        <form method="POST" action="/admin/overnight/<?= (int) $stop['id'] ?>/verify">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-sm btn-soft">Mark checked today</button>
                        </form>
                        <form method="POST" action="/admin/overnight/<?= (int) $stop['id'] ?>/retire">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-sm btn-danger">Retire</button>
                        </form>
                        <?php else: ?>
                        <form method="POST" action="/admin/overnight/<?= (int) $stop['id'] ?>/restore">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-sm btn-soft">Restore</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>

            <?php if ($pages > 1): ?>
            <nav class="cluster" aria-label="Pages">
                <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= htmlspecialchars($pageLink($page - 1)) ?>">Previous</a><?php endif; ?>
                <span class="text-sm text-muted nums">Page <?= $page ?> of <?= $pages ?></span>
                <?php if ($page < $pages): ?><a class="btn btn-sm" href="<?= htmlspecialchars($pageLink($page + 1)) ?>">Next</a><?php endif; ?>
            </nav>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
