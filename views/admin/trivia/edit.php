<?php
use EchoDial\Deck\Deck;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$question = $question ?? [];
$values = $values ?? [];
$errors = $errors ?? [];
$field = static function (string $name) use ($errors): string {
    return isset($errors[$name]) ? '<p class="error">' . Deck::icon('alert-circle-sm', 'icon icon-sm') . ' ' . htmlspecialchars($errors[$name]) . '</p>' : '';
};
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
                        <li><a href="/admin/trivia">Trivia review</a></li>
                        <li><span aria-current="page">Question #<?= (int) $question['id'] ?></span></li>
                    </ol>
                </nav>
                <h1 class="h2">Edit question</h1>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../../partials/theme-toggle.php'; ?>
        </header>

        <div class="card">
            <div class="card-body stack stack-1">
                <p class="text-sm text-muted">#<?= (int) $question['id'] ?> · <?= htmlspecialchars((string) $question['region_key']) ?> · <?= htmlspecialchars((string) $question['category']) ?>, <?= htmlspecialchars((string) $question['difficulty']) ?></p>
                <p class="fw-semi"><?= htmlspecialchars((string) $question['question']) ?></p>
            </div>
        </div>

        <?php if ($errors !== []): ?>
        <div class="alert alert-bad" role="alert">
            <?= Deck::icon('alert-circle') ?>
            <div class="alert-body">
                <p class="alert-title">Nothing was saved.</p>
                <p>Check the fields marked below.</p>
            </div>
        </div>
        <?php endif; ?>

        <form method="POST" action="/admin/trivia/<?= (int) $question['id'] ?>/update" class="card" novalidate>
            <?= Csrf::field() ?>
            <div class="card-body stack stack-4">
                <div class="field<?= isset($errors['answer']) ? ' is-invalid' : '' ?>">
                    <label class="label" for="trivia-answer">Answer</label>
                    <input type="text" class="input" id="trivia-answer" name="answer" maxlength="120" required value="<?= htmlspecialchars((string) ($values['answer'] ?? '')) ?>">
                    <?= $field('answer') ?>
                </div>
                <div class="field<?= isset($errors['accepted_answers']) ? ' is-invalid' : '' ?>">
                    <label class="label" for="trivia-accepted">Also accepted <span class="optional">optional</span></label>
                    <textarea class="textarea" id="trivia-accepted" name="accepted_answers" rows="4" aria-describedby="trivia-accepted-help"><?= htmlspecialchars((string) ($values['accepted_answers'] ?? '')) ?></textarea>
                    <p class="help" id="trivia-accepted-help">One per line: other spellings, short forms, the number in words.</p>
                    <?= $field('accepted_answers') ?>
                </div>
                <div class="field<?= isset($errors['fact']) ? ' is-invalid' : '' ?>">
                    <label class="label" for="trivia-fact">Fact</label>
                    <textarea class="textarea" id="trivia-fact" name="fact" rows="3" maxlength="400" required><?= htmlspecialchars((string) ($values['fact'] ?? '')) ?></textarea>
                    <?= $field('fact') ?>
                </div>
            </div>
            <div class="card-footer cluster">
                <a class="btn" href="/admin/trivia">Cancel</a>
                <button type="submit" class="btn btn-primary push">Save</button>
            </div>
        </form>
    </main>
</body>
</html>
