<?php
use EchoDial\Deck\Deck;
use Keel\App\Models\OvernightStop;
use Keel\App\Services\Overnight\OvernightStopValidator;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$stop = $stop ?? null;
$values = $values ?? [];
$errors = $errors ?? [];
$value = static fn (string $name): string => htmlspecialchars((string) ($values[$name] ?? ''));
$field = static function (string $name) use ($errors): string {
    return isset($errors[$name]) ? '<p class="error">' . Deck::icon('alert-circle-sm', 'icon icon-sm') . ' ' . htmlspecialchars($errors[$name]) . '</p>' : '';
};
$invalid = static fn (string $name): string => isset($errors[$name]) ? ' is-invalid' : '';
$statusLabels = [OvernightStop::UNKNOWN => 'Unknown', OvernightStop::YES => 'Yes', OvernightStop::NO => 'No'];
$action = $stop === null ? '/admin/overnight' : '/admin/overnight/' . (int) $stop['id'] . '/update';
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
                        <li><span aria-current="page"><?= $stop === null ? 'Add a stop' : 'Stop #' . (int) $stop['id'] ?></span></li>
                    </ol>
                </nav>
                <h1 class="h2"><?= $stop === null ? 'Add a stop' : 'Edit stop' ?></h1>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../../partials/theme-toggle.php'; ?>
        </header>

        <?php if ($stop !== null && ($pending ?? null) !== null): ?>
        <p class="text-sm text-muted">Reports since it was last checked: <span class="nums"><?= (int) $pending['yes'] ?></span> said it had RV hookups, <span class="nums"><?= (int) $pending['no'] ?></span> said it didn't. <?= OvernightStop::REPORTS_TO_CHANGE ?> matching reports change its status.</p>
        <?php endif; ?>

        <?php if ($errors !== []): ?>
        <div class="alert alert-bad" role="alert">
            <?= Deck::icon('alert-circle') ?>
            <div class="alert-body">
                <p class="alert-title">Nothing was saved.</p>
                <p>Check the fields marked below.</p>
            </div>
        </div>
        <?php endif; ?>

        <form method="POST" action="<?= $action ?>" class="card" novalidate>
            <?= Csrf::field() ?>
            <div class="card-body stack stack-4">
                <div class="field<?= $invalid('name') ?>">
                    <label class="label" for="overnight-name">Name</label>
                    <input type="text" class="input" id="overnight-name" name="name" maxlength="<?= OvernightStopValidator::NAME_MAX ?>" required value="<?= $value('name') ?>">
                    <?= $field('name') ?>
                </div>
                <div class="field<?= $invalid('brand') ?>">
                    <label class="label" for="overnight-brand">Brand <span class="optional">optional</span></label>
                    <input type="text" class="input" id="overnight-brand" name="brand" maxlength="<?= OvernightStopValidator::BRAND_MAX ?>" value="<?= $value('brand') ?>" aria-describedby="overnight-brand-help">
                    <p class="help" id="overnight-brand-help">The chain, such as Love's. Spoken as the stop's name.</p>
                    <?= $field('brand') ?>
                </div>
                <div class="grid grid-2">
                    <div class="field<?= $invalid('lat') ?>">
                        <label class="label" for="overnight-lat">Latitude</label>
                        <input type="text" class="input nums" id="overnight-lat" name="lat" inputmode="decimal" required value="<?= $value('lat') ?>">
                        <?= $field('lat') ?>
                    </div>
                    <div class="field<?= $invalid('lng') ?>">
                        <label class="label" for="overnight-lng">Longitude</label>
                        <input type="text" class="input nums" id="overnight-lng" name="lng" inputmode="decimal" required value="<?= $value('lng') ?>">
                        <?= $field('lng') ?>
                    </div>
                </div>

                <fieldset class="fieldset<?= $invalid('rv_hookups') ?>">
                    <legend>RV hookups</legend>
                    <div class="cluster">
                        <?php foreach ($statusLabels as $status => $label): ?>
                        <label class="check">
                            <input type="radio" name="rv_hookups" value="<?= $status ?>"<?= ($values['rv_hookups'] ?? OvernightStop::UNKNOWN) === $status ? ' checked' : '' ?>>
                            <span class="check-text"><span><?= $label ?></span></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="help">Yes or no only when you have confirmed it. Unknown is shown to drivers as unknown.</p>
                    <?= $field('rv_hookups') ?>
                </fieldset>

                <fieldset class="fieldset<?= $invalid('hookup_types') ?>">
                    <legend>Hookup types <span class="optional">with hookups: yes</span></legend>
                    <div class="cluster">
                        <?php foreach (OvernightStop::HOOKUP_TYPES as $type): ?>
                        <label class="check">
                            <input type="checkbox" name="hookup_types[]" value="<?= $type ?>"<?= in_array($type, (array) ($values['hookup_types'] ?? []), true) ? ' checked' : '' ?>>
                            <span class="check-text"><span><?= $type === '30A' || $type === '50A' ? $type . ' electric' : ucfirst($type) ?></span></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?= $field('hookup_types') ?>
                </fieldset>

                <div class="field<?= $invalid('sites') ?>">
                    <label class="label" for="overnight-sites">RV sites <span class="optional">optional</span></label>
                    <input type="text" class="input nums" id="overnight-sites" name="sites" inputmode="numeric" value="<?= $value('sites') ?>">
                    <?= $field('sites') ?>
                </div>

                <fieldset class="fieldset<?= $invalid('reservable') ?>">
                    <legend>Reservable</legend>
                    <div class="cluster">
                        <?php foreach ($statusLabels as $status => $label): ?>
                        <label class="check">
                            <input type="radio" name="reservable" value="<?= $status ?>"<?= ($values['reservable'] ?? OvernightStop::UNKNOWN) === $status ? ' checked' : '' ?>>
                            <span class="check-text"><span><?= $label ?></span></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?= $field('reservable') ?>
                </fieldset>

                <div class="field<?= $invalid('reservation_url') ?>">
                    <label class="label" for="overnight-url">Reservation link <span class="optional">optional</span></label>
                    <input type="url" class="input" id="overnight-url" name="reservation_url" maxlength="<?= OvernightStopValidator::URL_MAX ?>" value="<?= $value('reservation_url') ?>" aria-describedby="overnight-url-help">
                    <p class="help" id="overnight-url-help">Drivers can open it only while stopped.</p>
                    <?= $field('reservation_url') ?>
                </div>
                <div class="field<?= $invalid('source') ?>">
                    <label class="label" for="overnight-source">Source</label>
                    <input type="text" class="input" id="overnight-source" name="source" maxlength="<?= OvernightStopValidator::SOURCE_MAX ?>" required value="<?= $value('source') ?>" aria-describedby="overnight-source-help">
                    <p class="help" id="overnight-source-help">Where this came from: a call to the stop, your visit, the operator's written permission, open data. Not a website whose terms forbid copying.</p>
                    <?= $field('source') ?>
                </div>
                <div class="field<?= $invalid('notes') ?>">
                    <label class="label" for="overnight-notes">Notes <span class="optional">optional</span></label>
                    <textarea class="textarea" id="overnight-notes" name="notes" rows="3" maxlength="<?= OvernightStopValidator::NOTES_MAX ?>"><?= $value('notes') ?></textarea>
                    <?= $field('notes') ?>
                </div>
            </div>
            <div class="card-footer cluster">
                <a class="btn" href="/admin/overnight">Cancel</a>
                <button type="submit" class="btn btn-primary push"><?= $stop === null ? 'Add stop' : 'Save' ?></button>
            </div>
        </form>
    </main>
</body>
</html>
