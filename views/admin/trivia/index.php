<?php
use EchoDial\Deck\Deck;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$sections = [
    ['id' => 'flagged', 'title' => 'Flagged', 'help' => 'Disputed by 3 players: no longer asked until reactivated.', 'questions' => $flagged ?? []],
    ['id' => 'time-sensitive', 'title' => 'Time-sensitive', 'help' => 'Asked until their expiry date, then retired by the daily job.', 'questions' => $timeSensitive ?? []],
    ['id' => 'retired', 'title' => 'Retired', 'help' => 'Never asked. Reactivate one to put it back in the bank.', 'questions' => $retired ?? []],
];
$today = gmdate('Y-m-d');
$badges = ['active' => 'badge-good', 'flagged' => 'badge-bad', 'retired' => ''];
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
                        <li><span aria-current="page">Trivia review</span></li>
                    </ol>
                </nav>
                <h1 class="h2">Trivia review</h1>
                <p class="text-muted">Road Battle's shared question bank: what players disputed, what will go out of date, and what was retired. Discovery's fun facts are reviewed in <a href="/admin/facts">Fun facts</a>.</p>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../../partials/theme-toggle.php'; ?>
        </header>

        <?php if (is_string($status ?? null)): ?>
        <div class="alert alert-good" role="status">
            <?= Deck::icon('check-circle') ?>
            <p><?= htmlspecialchars($status) ?></p>
        </div>
        <?php endif; ?>

        <?php foreach ($sections as $section): ?>
        <section class="stack stack-3" aria-labelledby="trivia-<?= $section['id'] ?>">
            <div class="stack stack-1">
                <h2 class="h5" id="trivia-<?= $section['id'] ?>"><?= $section['title'] ?> <span class="badge nums"><?= count($section['questions']) ?></span></h2>
                <p class="text-sm text-muted"><?= $section['help'] ?></p>
            </div>

            <?php if ($section['questions'] === []): ?>
            <p class="text-sm text-muted">None.</p>
            <?php endif; ?>

            <?php foreach ($section['questions'] as $question): ?>
            <?php $expired = $question['expires_at'] !== null && $question['expires_at'] <= $today; ?>
            <article class="card" data-question="<?= (int) $question['id'] ?>">
                <div class="card-body stack stack-2">
                    <div class="cluster cluster-tight">
                        <span class="badge <?= $badges[$question['status']] ?? '' ?>"><?= htmlspecialchars(ucfirst((string) $question['status'])) ?></span>
                        <span class="badge nums" title="Disputes"><?= (int) $question['flag_count'] ?> <?= (int) $question['flag_count'] === 1 ? 'dispute' : 'disputes' ?></span>
                        <?php if ($question['time_sensitive']): ?>
                        <span class="badge <?= $expired ? 'badge-bad' : 'badge-warn' ?> nums"><?= $expired ? 'Expired' : 'Expires' ?> <?= htmlspecialchars((string) $question['expires_at']) ?></span>
                        <?php endif; ?>
                        <span class="text-sm text-muted">#<?= (int) $question['id'] ?> · <?= htmlspecialchars((string) $question['region_key']) ?></span>
                    </div>
                    <p class="fw-semi"><?= htmlspecialchars((string) $question['question']) ?></p>
                    <dl class="rb-review-facts">
                        <div><dt>Answer</dt><dd><?= htmlspecialchars((string) $question['answer']) ?></dd></div>
                        <?php if ($question['accepted_answers'] !== []): ?>
                        <div><dt>Also accepted</dt><dd><?= htmlspecialchars(implode('; ', $question['accepted_answers'])) ?></dd></div>
                        <?php endif; ?>
                        <div><dt>Fact</dt><dd><?= htmlspecialchars((string) $question['fact']) ?></dd></div>
                    </dl>
                    <div class="cluster cluster-tight">
                        <a class="btn btn-sm" href="/admin/trivia/<?= (int) $question['id'] ?>/edit"><?= Deck::icon('edit-sm', 'icon icon-sm') ?> Edit</a>
                        <?php if ($question['status'] !== 'retired'): ?>
                        <form method="POST" action="/admin/trivia/<?= (int) $question['id'] ?>/retire">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-sm btn-danger">Retire</button>
                        </form>
                        <?php endif; ?>
                        <?php if ($question['status'] !== 'active'): ?>
                        <form method="POST" action="/admin/trivia/<?= (int) $question['id'] ?>/reactivate">
                            <?= Csrf::field() ?>
                            <button type="submit" class="btn btn-sm btn-soft">Reactivate</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>
        </section>
        <?php endforeach; ?>
    </main>
</body>
</html>
