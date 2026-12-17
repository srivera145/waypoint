<?php
use EchoDial\Deck\Deck;
use Keel\App\Models\User;
use Keel\App\Models\Vehicle;
use Keel\App\Models\VehicleIcon;
use Keel\App\Models\VehicleType;
use Keel\App\Services\Units;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$vehicles = $vehicles ?? [];
$unitSystem = $unitSystem ?? Units::IMPERIAL;
$status = $status ?? null;
$error = $error ?? null;
$returnTo = $returnTo ?? null;
$unitChoices = [Units::IMPERIAL => 'Imperial (ft, lbs)', Units::METRIC => 'Metric (m, kg)'];
?>
<!DOCTYPE html>
<html <?= Deck::htmlAttributes(lang: 'en') ?> <?= Deck::theme(mode: Theme::serverPreference()) ?>>
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
</head>
<body>
    <?php require __DIR__ . '/../partials/vehicle-icons.php'; ?>
    <span id="top" tabindex="-1"></span>

    <main class="container app-page stack stack-6">
        <header class="bar">
            <div class="stack stack-2">
                <nav aria-label="Breadcrumb">
                    <ol class="breadcrumb">
                        <li><a href="/dashboard">Home</a></li>
                        <?php if ($returnTo !== null): ?>
                        <li><a href="<?= htmlspecialchars($returnTo) ?>">Map</a></li>
                        <?php endif; ?>
                        <li><span aria-current="page">Vehicles</span></li>
                    </ol>
                </nav>
                <h1 class="h2">Your vehicles</h1>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../partials/theme-toggle.php'; ?>
        </header>

        <?php if ($returnTo !== null): ?>
        <div class="alert alert-info">
            <?= Deck::icon('info') ?>
            <div class="alert-body">
                <p>Choose the vehicle for this trip. You'll go back to the map and the route will be planned again for it.</p>
                <a class="btn btn-sm" href="<?= htmlspecialchars($returnTo) ?>"><?= Deck::icon('arrow-left-sm', 'icon icon-sm') ?> Back to the map</a>
            </div>
        </div>
        <?php endif; ?>

        <?php if (is_string($status)): ?>
        <div class="alert alert-good" role="status">
            <?= Deck::icon('check-circle') ?>
            <p><?= htmlspecialchars($status) ?></p>
        </div>
        <?php endif; ?>

        <?php if (is_string($error)): ?>
        <div class="alert alert-bad" role="alert">
            <?= Deck::icon('alert-circle') ?>
            <p><?= htmlspecialchars($error) ?></p>
        </div>
        <?php endif; ?>

        <section class="stack stack-3" aria-labelledby="vehicles-title">
            <div class="bar">
                <h2 id="vehicles-title" class="h5">Saved vehicles</h2>
                <a class="btn btn-primary btn-sm push" href="/vehicles/create"><?= Deck::icon('plus-sm', 'icon icon-sm') ?> Add vehicle</a>
            </div>

            <?php if ($vehicles === []): ?>
            <div class="card">
                <div class="empty">
                    <span class="empty-art"><?= Deck::icon('car') ?></span>
                    <p class="empty-title">No vehicles yet</p>
                    <p>Add what you drive so routes avoid low bridges and weight limits it can't take.</p>
                </div>
            </div>
            <?php else: ?>
            <ul class="list" role="list">
                <?php foreach ($vehicles as $vehicle): ?>
                <?php
                $type = (string) $vehicle['type'];
                $isActive = (int) $vehicle['is_active'] === 1;
                $overallLength = Vehicle::overallLength($vehicle);
                $details = [VehicleType::label($type)];
                if ($overallLength !== null) {
                    $details[] = Units::formatLength($overallLength, $unitSystem) . ' long';
                }
                if ($vehicle['height_m'] !== null) {
                    $details[] = Units::formatLength($vehicle['height_m'], $unitSystem) . ' high';
                }
                ?>
                <li class="list-row">
                    <span class="emoji-tile vehicle-tile" aria-hidden="true"><svg class="vehicle-icon" viewBox="0 0 48 48" data-color="<?= VehicleIcon::color($vehicle['icon_color'] ?? null) ?>" focusable="false"><use href="#<?= VehicleIcon::symbol($type) ?>"></use></svg></span>
                    <div class="list-main">
                        <a class="list-title link-quiet truncate" href="/vehicles/<?= (int) $vehicle['id'] ?>/edit"><?= htmlspecialchars((string) $vehicle['name']) ?></a>
                        <span class="list-sub nums"><?= htmlspecialchars(implode(' · ', $details)) ?></span>
                    </div>
                    <?php if ($isActive): ?>
                    <span class="badge badge-good badge-dot">Active</span>
                    <?php else: ?>
                    <form method="POST" action="/vehicles/<?= (int) $vehicle['id'] ?>/activate">
                        <?= Csrf::field() ?>
                        <?php if ($returnTo !== null): ?>
                        <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnTo) ?>">
                        <?php endif; ?>
                        <button type="submit" class="btn btn-sm btn-soft">Use<span class="sr-only"> <?= htmlspecialchars((string) $vehicle['name']) ?></span></button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>

        <section class="card" aria-labelledby="units-title">
            <div class="card-body">
                <h2 id="units-title" class="card-title">Units</h2>
                <p class="text-sm text-muted">How lengths and weights are shown. You can type either kind in any field.</p>
                <form method="POST" action="/settings/units">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="return_to" value="/vehicles">
                    <div class="segmented" role="group" aria-labelledby="units-title">
                        <?php foreach ($unitChoices as $system => $label): ?>
                        <button type="submit" name="unit_system" value="<?= $system ?>" aria-pressed="<?= $system === $unitSystem ? 'true' : 'false' ?>"><?= htmlspecialchars($label) ?></button>
                        <?php endforeach; ?>
                    </div>
                </form>
            </div>
        </section>

        <section class="card" aria-labelledby="alerts-title">
            <div class="card-body">
                <h2 id="alerts-title" class="card-title">Spoken alerts</h2>
                <p class="text-sm text-muted">While navigating, say what Look Ahead finds: severe weather, road closures and accidents always, and the kinds you choose below. Turn instructions always come first, and Mute silences these too.</p>
                <form method="POST" action="/settings/spoken-alerts">
                    <?= Csrf::field() ?>
                    <div class="segmented" role="group" aria-labelledby="alerts-title">
                        <button type="submit" name="spoken_alerts" value="on" aria-pressed="<?= ($spokenAlerts ?? true) ? 'true' : 'false' ?>">On</button>
                        <button type="submit" name="spoken_alerts" value="off" aria-pressed="<?= ($spokenAlerts ?? true) ? 'false' : 'true' ?>">Off</button>
                    </div>
                </form>
                <form method="POST" action="/settings/spoken-categories" class="stack stack-3 vehicle-spoken">
                    <?= Csrf::field() ?>
                    <fieldset class="fieldset"<?= ($spokenAlerts ?? true) ? '' : ' disabled' ?>>
                        <legend>Also announce, about 10 miles ahead</legend>
                        <?php foreach (User::SPOKEN_CATEGORIES as $category => $label): ?>
                        <label class="check">
                            <input type="checkbox" name="categories[]" value="<?= $category ?>"<?= in_array($category, $spokenCategories ?? User::DEFAULT_SPOKEN_CATEGORIES, true) ? ' checked' : '' ?>>
                            <span class="check-text"><span><?= htmlspecialchars($label) ?></span></span>
                        </label>
                        <?php endforeach; ?>
                        <p class="help">Construction is said again at 2 miles.<?= ($spokenAlerts ?? true) ? '' : ' Turn spoken alerts on to choose.' ?></p>
                    </fieldset>
                    <div><button type="submit" class="btn btn-sm"<?= ($spokenAlerts ?? true) ? '' : ' disabled' ?>>Save</button></div>
                </form>
            </div>
        </section>

        <section class="card" aria-labelledby="facts-title">
            <div class="card-body">
                <h2 id="facts-title" class="card-title">Fun facts</h2>
                <p class="text-sm text-muted">While navigating, a short spoken fact as you cross into a state, enter a town or pass a landmark. Facts are written by AI and can be wrong: say "that's wrong" after one to flag it, or "tell me more" for another. They wait for turn instructions, alerts and Road Battle rounds.</p>
                <form method="POST" action="/settings/fun-facts" class="stack stack-2">
                    <?= Csrf::field() ?>
                    <div class="segmented" role="group" aria-labelledby="facts-title">
                        <?php foreach (['off' => 'Off', 'occasional' => 'Occasional', 'regular' => 'Regular'] as $value => $label): ?>
                        <button type="submit" name="fun_facts" value="<?= $value ?>" aria-pressed="<?= ($funFacts ?? 'occasional') === $value ? 'true' : 'false' ?>"><?= $label ?></button>
                        <?php endforeach; ?>
                    </div>
                    <p class="help">Occasional: at most one every 20 minutes. Regular: at most one every 10.</p>
                </form>
            </div>
        </section>

        <section class="card" aria-labelledby="listening-title">
            <div class="card-body">
                <h2 id="listening-title" class="card-title">Listening</h2>
                <p class="text-sm text-muted">How long Road Battle listens for answers after each question. If it doesn't catch an answer, it asks once to say it again and listens 5 seconds longer.</p>
                <form method="POST" action="/settings/listening">
                    <?= Csrf::field() ?>
                    <div class="segmented" role="group" aria-labelledby="listening-title">
                        <?php foreach ([8, 12, 16] as $seconds): ?>
                        <button type="submit" name="listen_seconds" value="<?= $seconds ?>" aria-pressed="<?= (int) ($listenSeconds ?? 12) === $seconds ? 'true' : 'false' ?>"><?= $seconds ?> seconds</button>
                        <?php endforeach; ?>
                    </div>
                </form>
            </div>
        </section>
    </main>

    <?php require __DIR__ . '/../partials/back-to-top.php'; ?>
</body>
</html>
