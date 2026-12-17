<?php
use EchoDial\Deck\Deck;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$old = $old ?? [];
$errors = $errors ?? [];
$recent = $recent ?? [];
$placeError = $errors['place'] ?? null;
?>
<!DOCTYPE html>
<html <?= Deck::htmlAttributes(lang: 'en') ?> <?= Deck::theme(mode: Theme::serverPreference()) ?>>
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
<script type="module" src="<?= htmlspecialchars($publicAsset('/js/battle-setup.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</head>
<body>
    <?php require __DIR__ . '/_icons.php'; ?>
    <span id="top" tabindex="-1"></span>

    <main class="container app-page stack stack-6">
        <header class="bar">
            <div class="stack stack-2">
                <nav aria-label="Breadcrumb">
                    <ol class="breadcrumb">
                        <li><a href="/dashboard">Home</a></li>
                        <li><span aria-current="page">Road Battle</span></li>
                    </ol>
                </nav>
                <h1 class="h2">Road Battle</h1>
                <p class="text-muted">Trivia for everyone in the car, hosted by Waypoint's voice. Shout your name and your answer: the first right answer wins the round.</p>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../partials/theme-toggle.php'; ?>
        </header>

        <div class="alert alert-info">
            <?= Deck::icon('car') ?>
            <div class="alert-body">
                <p class="alert-title">Playing on a drive?</p>
                <p>Start the game from the driving view instead: questions follow your route, and turn instructions always come first. This page is for a game with no navigation.</p>
            </div>
        </div>

        <?php if ($errors !== []): ?>
        <div class="alert alert-bad" role="alert">
            <?= Deck::icon('alert-circle') ?>
            <div class="alert-body">
                <p class="alert-title">Some details need another look.</p>
                <p>Check the fields marked below.</p>
            </div>
        </div>
        <?php endif; ?>

        <form method="POST" action="/battle" class="card" novalidate data-battle-setup>
            <?= Csrf::field() ?>
            <div class="card-body stack stack-4">
                <div class="field<?= $placeError !== null ? ' is-invalid' : '' ?>">
                    <label class="label" for="rb-place">Where are you?</label>
                    <input type="text" class="input" id="rb-place" name="place" maxlength="120" autocomplete="off" placeholder="Park City, Utah" value="<?= htmlspecialchars((string) ($old['place'] ?? '')) ?>" required aria-describedby="rb-place-help<?= $placeError !== null ? ' rb-place-error' : '' ?>"<?= $placeError !== null ? ' aria-invalid="true"' : '' ?>>
                    <p class="help" id="rb-place-help">A town and state. Questions are about it and the landmarks near it. Waypoint doesn't use your location for this.</p>
                    <?php if ($placeError !== null): ?>
                    <p class="error" id="rb-place-error"><?= Deck::icon('alert-circle-sm', 'icon icon-sm') ?> <?= htmlspecialchars($placeError) ?></p>
                    <?php endif; ?>
                </div>

                <?php $idPrefix = 'rb'; require __DIR__ . '/_setup-fields.php'; ?>
            </div>
            <div class="card-footer">
                <button type="submit" class="btn btn-primary btn-block">Set up the game</button>
            </div>
        </form>

        <?php if ($recent !== []): ?>
        <section class="stack stack-3" aria-labelledby="rb-recent-title">
            <h2 class="h5" id="rb-recent-title">Recent games</h2>
            <ul class="list" role="list">
                <?php foreach ($recent as $game): ?>
                <li class="list-row">
                    <span class="emoji-tile" aria-hidden="true"><span class="emoji"><?= $game['navigation_session_id'] !== null ? '🚗' : '🏆' ?></span></span>
                    <div class="list-main">
                        <a class="list-title link-quiet truncate" href="/battle/<?= (int) $game['id'] ?>"><?= htmlspecialchars((string) ($game['place_label'] ?? 'On a drive')) ?></a>
                        <span class="list-sub"><?= htmlspecialchars(ucfirst((string) $game['status'])) ?> · <?= htmlspecialchars(date('M j, Y', strtotime((string) $game['created_at']))) ?></span>
                    </div>
                    <span class="list-trail"><?= Deck::icon('chevron-right') ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
    </main>
</body>
</html>
