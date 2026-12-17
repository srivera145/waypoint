<?php
use EchoDial\Deck\Deck;
use Keel\Core\Auth;
use Keel\Core\Theme;

$game = $game ?? [];
$state = $state ?? [];
$summary = $summary ?? null;
$finished = $summary !== null;
$onDrive = $game['navigation_session_id'] !== null;

// Everything battle.js needs. The game's place is a name; there are no coordinates here.
$battleData = [
    'game' => $state,
    'user_id' => (int) Auth::id(),
    'listen_seconds' => $listenSeconds ?? 12,
    'paused_listen_seconds' => $pausedListenSeconds ?? 120,
    'typed_box' => $typedBox ?? false,
    'speech_notice' => !($needsSpeechNotice ?? false),
    'debug' => \Keel\Core\Env::get('APP_ENV') !== 'production',
];
?>
<!DOCTYPE html>
<html <?= Deck::htmlAttributes(lang: 'en') ?> <?= Deck::theme(mode: Theme::serverPreference()) ?>>
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
<?php if (!$finished && !$onDrive): ?>
<script type="module" src="<?= htmlspecialchars($publicAsset('/js/battle.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endif; ?>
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
                        <li><a href="/battle/new">Road Battle</a></li>
                        <li><span aria-current="page">Game</span></li>
                    </ol>
                </nav>
                <h1 class="h2">Road Battle</h1>
                <?php if (($game['place_label'] ?? null) !== null): ?>
                <p class="text-muted"><?= Deck::icon('map-pin-sm', 'icon icon-sm') ?> <?= htmlspecialchars((string) $game['place_label']) ?></p>
                <?php endif; ?>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../partials/theme-toggle.php'; ?>
        </header>

        <?php if ($finished): ?>
        <?php require __DIR__ . '/_summary.php'; ?>
        <a class="btn btn-primary btn-block" href="/battle/new">Play again</a>
        <?php elseif ($onDrive): ?>
        <div class="alert alert-info">
            <?= Deck::icon('car') ?>
            <div class="alert-body">
                <p class="alert-title">This game belongs to a drive</p>
                <p>It's played from the driving view, where turn instructions always come first.</p>
                <a class="btn btn-sm" href="/navigate/<?= (int) $game['navigation_session_id'] ?>">Open the driving view</a>
            </div>
        </div>
        <?php else: ?>
        <div class="rb-game stack stack-4" data-battle="<?= htmlspecialchars((string) json_encode($battleData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
            <div class="alert alert-warn">
                <?= Deck::icon('alert-triangle') ?>
                <div class="alert-body">
                    <p class="alert-title">No navigation, so no driving lock</p>
                    <p>Without a drive, Waypoint can't tell when you're moving. Whoever taps or types here should be a passenger.</p>
                </div>
            </div>

            <?php require __DIR__ . '/_panel.php'; ?>

            <!-- What the microphone heard, large for a few seconds (listening.js). -->
            <div class="rb-heard card" data-heard role="status" aria-live="polite" hidden>
                <div class="card-body stack stack-1">
                    <p class="rb-heard-text" data-heard-text></p>
                    <p class="rb-heard-note" data-heard-note hidden></p>
                </div>
            </div>

            <div class="stack stack-2" data-rb-start-area>
                <button type="button" class="btn btn-primary btn-lg btn-block" data-rb-start>
                    <svg class="icon" aria-hidden="true" focusable="false"><use href="#rb-play"></use></svg>
                    <span data-rb-start-label><?= ($state['game']['status'] ?? '') === 'setup' ? 'Start the game' : 'Resume the game' ?></span>
                </button>
                <p class="text-sm text-muted">Turn your volume up. Waypoint reads each question, then listens.</p>
            </div>

            <div class="cluster" role="group" aria-label="Game controls" data-rb-controls hidden>
                <button type="button" class="btn" aria-pressed="false" data-rb-pause>
                    <svg class="icon" aria-hidden="true" focusable="false"><use href="#rb-pause" data-rb-pause-icon></use></svg>
                    <span data-rb-pause-label>Pause</span>
                </button>
                <button type="button" class="btn" data-rb-command="repeat">Repeat</button>
                <button type="button" class="btn" data-rb-command="skip">Skip</button>
                <button type="button" class="btn" data-rb-command="score">Score</button>
                <button type="button" class="btn" data-rb-command="dispute">Dispute</button>
                <button type="button" class="btn btn-danger" data-rb-command="end">End game</button>
            </div>

            <label class="switch" data-rb-type-toggle>
                <input type="checkbox" data-rb-type-switch>
                <span>Type answers instead</span>
            </label>
        </div>
        <?php endif; ?>
    </main>
</body>
</html>
