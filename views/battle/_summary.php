<?php
/**
 * The end of a Road Battle game: winner, scores, best streak, a few facts learned.
 *
 * @var array $summary GameService::summary()
 */

$winners = $summary['winners'] ?? [];
$winnerNames = implode(' and ', array_map(static fn (array $player): string => (string) $player['name'], $winners));
?>
<section class="stack stack-4 rb-summary" aria-labelledby="rb-summary-title">
    <div class="card card-brand">
        <div class="card-body">
            <div class="cluster">
                <span class="emoji-tile" aria-hidden="true"><span class="emoji">🏆</span></span>
                <div class="stack stack-0">
                    <h2 class="h4" id="rb-summary-title"><?= $winners === [] ? 'No winner this time' : htmlspecialchars($winnerNames) . (count($winners) > 1 ? ' tie!' : ' wins!') ?></h2>
                    <p class="text-muted"><?= (int) ($summary['game']['rounds_played'] ?? 0) ?> rounds played<?= ($summary['game']['place_label'] ?? null) !== null ? ' · ' . htmlspecialchars((string) $summary['game']['place_label']) : '' ?></p>
                </div>
            </div>
        </div>
    </div>

    <ol class="list" role="list" aria-label="Final scores">
        <?php foreach ($summary['players'] ?? [] as $index => $player): ?>
        <li class="list-row">
            <span class="badge<?= $index === 0 && $winners !== [] ? ' badge-solid' : '' ?> nums"><?= $index + 1 ?></span>
            <div class="list-main">
                <span class="list-title"><?= htmlspecialchars((string) $player['name']) ?></span>
                <?php if ((int) $player['best_streak'] > 1): ?>
                <span class="list-sub">Best streak: <?= (int) $player['best_streak'] ?> in a row</span>
                <?php endif; ?>
            </div>
            <span class="list-trail fw-semi nums"><?= number_format((int) $player['score']) ?></span>
        </li>
        <?php endforeach; ?>
    </ol>

    <?php if (($summary['best_streak'] ?? null) !== null): ?>
    <p><span aria-hidden="true">🔥</span> Best streak: <strong><?= htmlspecialchars((string) $summary['best_streak']['name']) ?></strong>, <?= (int) $summary['best_streak']['streak'] ?> in a row.</p>
    <?php endif; ?>

    <?php if (($summary['facts'] ?? []) !== []): ?>
    <div class="stack stack-2">
        <h3 class="h6">Things you learned</h3>
        <ul class="list" role="list">
            <?php foreach ($summary['facts'] as $fact): ?>
            <li class="list-row">
                <div class="list-main">
                    <span class="list-title"><?= htmlspecialchars((string) $fact['answer']) ?></span>
                    <span class="list-sub"><?= htmlspecialchars((string) $fact['fact']) ?></span>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <p class="text-sm text-muted">Written by AI, so worth double-checking.</p>
    </div>
    <?php endif; ?>
</section>
