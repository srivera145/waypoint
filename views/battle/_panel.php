<?php
/**
 * Road Battle's panel: the scoreboard (big, for a glance), whether Waypoint is listening, the
 * question in small text (it is spoken; nobody needs to read it), and the typed callout box.
 * Used by the standalone game screen and the driving view; rb-panel.js keeps it current.
 *
 * @var array $state GameService::state(), or null before a game exists
 */
$players = $state['players'] ?? [];
?>
<section class="card rb-panel" data-rb-panel aria-label="Road Battle"<?= ($panelHidden ?? false) ? ' hidden' : '' ?>>
    <div class="rb-panel-head">
        <p class="rb-round fw-semi nums" data-rb-round>Road Battle</p>
        <p class="rb-listening" data-rb-listening hidden>
            <svg class="icon" aria-hidden="true" focusable="false"><use href="#rb-mic"></use></svg>
            <span data-rb-listening-text>Listening</span>
            <span class="nums" data-rb-timer></span>
        </p>
        <?php if ($panelPause ?? false): ?>
        <button type="button" class="btn btn-sm nav-control rb-pause" aria-pressed="false" data-rb-pause>
            <svg class="icon" aria-hidden="true" focusable="false"><use href="#rb-pause" data-rb-pause-icon></use></svg>
            <span data-rb-pause-label>Pause</span>
        </button>
        <?php endif; ?>
    </div>

    <ol class="rb-scores" data-rb-scores aria-label="Scores">
        <?php foreach ($players as $player): ?>
        <li class="rb-score" data-player-id="<?= (int) $player['id'] ?>">
            <span class="rb-score-name truncate"><?= htmlspecialchars((string) $player['name']) ?></span>
            <span class="rb-score-points nums"><?= number_format((int) $player['score']) ?></span>
        </li>
        <?php endforeach; ?>
    </ol>

    <p class="rb-question text-sm" data-rb-question hidden></p>
    <p class="rb-message text-sm" data-rb-message role="status" aria-live="polite" hidden></p>

    <form class="rb-typed" data-rb-typed hidden>
        <label class="label" for="rb-typed-input-<?= htmlspecialchars($idPrefix ?? 'rb') ?>">Type a callout</label>
        <div class="input-group">
            <input type="text" class="input" id="rb-typed-input-<?= htmlspecialchars($idPrefix ?? 'rb') ?>" maxlength="200" autocomplete="off" placeholder="Emily, Lake Superior" data-rb-typed-input>
            <button type="submit" class="btn btn-primary">Send</button>
        </div>
        <p class="help" data-rb-typed-help>Name first, then the answer, the same as saying it. Commands work too: "skip", "dispute".</p>
    </form>
</section>
