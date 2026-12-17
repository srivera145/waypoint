<?php
use EchoDial\Deck\Deck;
use Keel\App\Models\PlaceFact;
use Keel\Core\Csrf;
use Keel\Core\Theme;

$fact = $fact ?? [];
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
                        <li><a href="/admin/facts">Fun facts</a></li>
                        <li><span aria-current="page">Fact #<?= (int) $fact['id'] ?></span></li>
                    </ol>
                </nav>
                <h1 class="h2">Edit fact</h1>
            </div>
            <?php $themeToggleClass = 'push'; require __DIR__ . '/../../partials/theme-toggle.php'; ?>
        </header>

        <div class="card">
            <div class="card-body stack stack-1">
                <p class="text-sm text-muted">#<?= (int) $fact['id'] ?> · <?= htmlspecialchars((string) $fact['place_name']) ?> · <?= htmlspecialchars((string) $fact['place_ref']) ?> · <?= (int) $fact['flag_count'] ?> <?= (int) $fact['flag_count'] === 1 ? 'flag' : 'flags' ?></p>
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

        <form method="POST" action="/admin/facts/<?= (int) $fact['id'] ?>/update" class="card" novalidate>
            <?= Csrf::field() ?>
            <div class="card-body stack stack-4">
                <div class="field<?= isset($errors['fact']) ? ' is-invalid' : '' ?>">
                    <label class="label" for="fact-text">Fact</label>
                    <textarea class="textarea" id="fact-text" name="fact" rows="3" maxlength="400" required aria-describedby="fact-text-help"><?= htmlspecialchars((string) ($values['fact'] ?? '')) ?></textarea>
                    <p class="help" id="fact-text-help">Read aloud after "Now entering <?= htmlspecialchars((string) $fact['place_name']) ?>": at most <?= PlaceFact::MAX_WORDS ?> words, no brackets or links.</p>
                    <?= $field('fact') ?>
                </div>
                <div class="field<?= isset($errors['category']) ? ' is-invalid' : '' ?>">
                    <label class="label" for="fact-category">Category</label>
                    <select class="select" id="fact-category" name="category">
                        <?php foreach (PlaceFact::CATEGORIES as $category): ?>
                        <option value="<?= $category ?>"<?= ($values['category'] ?? '') === $category ? ' selected' : '' ?>><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $category))) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $field('category') ?>
                </div>
                <label class="check">
                    <input type="checkbox" name="time_sensitive" value="1"<?= !empty($values['time_sensitive']) ? ' checked' : '' ?>>
                    <span class="check-text"><span>Time-sensitive</span><span class="help">It can go out of date: give the first day it may no longer be true.</span></span>
                </label>
                <div class="field<?= isset($errors['expires_at']) ? ' is-invalid' : '' ?>">
                    <label class="label" for="fact-expires">Expires <span class="optional">time-sensitive only</span></label>
                    <input type="date" class="input" id="fact-expires" name="expires_at" value="<?= htmlspecialchars((string) ($values['expires_at'] ?? '')) ?>">
                    <?= $field('expires_at') ?>
                </div>
            </div>
            <div class="card-footer cluster">
                <a class="btn" href="/admin/facts">Cancel</a>
                <button type="submit" class="btn btn-primary push">Save</button>
            </div>
        </form>
    </main>
</body>
</html>
