<?php
use EchoDial\Deck\Deck;
use Keel\Core\Theme;

$reason = $reason ?? 'not_found';
$session = $session ?? null;
$completed = $session !== null && $session['status'] === 'completed';
?>
<!DOCTYPE html>
<html <?= Deck::htmlAttributes(lang: 'en') ?> <?= Deck::theme(mode: Theme::serverPreference()) ?>>
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
</head>
<body>
    <main class="stage">
        <div class="card stack stack-4" role="<?= $reason === 'not_found' ? 'alert' : 'status' ?>">
            <?php if ($reason === 'not_found'): ?>
            <div class="alert alert-warn">
                <?= Deck::icon('alert-triangle') ?>
                <div class="alert-body">
                    <p class="alert-title">This drive wasn't found</p>
                    <p>It may have been started on another account, or the link is wrong. Start navigation again from the map.</p>
                </div>
            </div>
            <?php else: ?>
            <div class="alert<?= $completed ? ' alert-good' : '' ?>">
                <?= Deck::icon($completed ? 'check-circle' : 'info') ?>
                <div class="alert-body">
                    <p class="alert-title"><?= $completed ? 'You arrived' : 'This drive has ended' ?></p>
                    <p>Navigation to <?= htmlspecialchars((string) $session['destination_label']) ?> is over. Start a new drive from the map.</p>
                </div>
            </div>
            <?php endif; ?>
            <a class="btn btn-primary btn-lg btn-block" href="/map"><?= Deck::icon('map-pin') ?> Back to the map</a>
        </div>
    </main>
</body>
</html>
