<?php
/**
 * The players, rounds and theme of a new Road Battle game, and the one-time speech notice.
 * Shared by the setup page (/battle/new) and the driving view's Road Battle sheet;
 * battle-setup.js adds players and runs the microphone check.
 *
 * @var array $old previous input, after a failed submit
 * @var array $errors field => message
 * @var bool $needsSpeechNotice
 * @var string $idPrefix keeps ids unique when two forms share a page
 */
use EchoDial\Deck\Deck;
use Keel\App\Controllers\BattleController;
use Keel\App\Services\Trivia\GameService;

$old = $old ?? [];
$errors = $errors ?? [];
$idPrefix = $idPrefix ?? 'rb';
$oldPlayers = array_values(is_array($old['players'] ?? null) ? $old['players'] : []);
$filled = count(array_filter($oldPlayers, static fn ($player): bool => is_array($player) && trim((string) ($player['name'] ?? '')) !== ''));
$shown = max(2, $filled);
$roundLimit = (string) ($old['round_limit'] ?? '10');
$theme = (string) ($old['theme'] ?? 'mixed');
$error = static fn (string $key): ?string => $errors[$key] ?? null;
?>
<fieldset class="fieldset stack stack-3" data-players>
    <legend>Players</legend>
    <p class="help">Each player answers by saying their name, then the answer: "Emily, Lake Superior!" Add nicknames, and any way your phone mishears a name.</p>
    <?php if ($error('players') !== null): ?>
    <p class="error"><?= Deck::icon('alert-circle-sm', 'icon icon-sm') ?> <?= htmlspecialchars($error('players')) ?></p>
    <?php endif; ?>
    <?php for ($i = 0; $i < GameService::MAX_PLAYERS; $i++): ?>
    <?php
    $player = is_array($oldPlayers[$i] ?? null) ? $oldPlayers[$i] : [];
    $nameError = $error("players.{$i}.name");
    $nicknameError = $error("players.{$i}.nicknames");
    $age = (string) ($player['age_group'] ?? 'adult');
    ?>
    <div class="card rb-player" data-player-slot="<?= $i ?>"<?= $i >= $shown ? ' hidden' : '' ?>>
        <div class="card-body stack stack-3">
            <p class="fw-semi">Player <?= $i + 1 ?></p>
            <div class="field<?= $nameError !== null ? ' is-invalid' : '' ?>">
                <label class="label" for="<?= $idPrefix ?>-name-<?= $i ?>">Name</label>
                <input type="text" class="input" id="<?= $idPrefix ?>-name-<?= $i ?>" name="players[<?= $i ?>][name]" maxlength="40" autocomplete="off" value="<?= htmlspecialchars((string) ($player['name'] ?? '')) ?>"<?= $i === 0 ? ' required' : '' ?><?= $nameError !== null ? ' aria-invalid="true"' : '' ?>>
                <?php if ($nameError !== null): ?>
                <p class="error"><?= Deck::icon('alert-circle-sm', 'icon icon-sm') ?> <?= htmlspecialchars($nameError) ?></p>
                <?php endif; ?>
            </div>
            <div class="field<?= $nicknameError !== null ? ' is-invalid' : '' ?>">
                <label class="label" for="<?= $idPrefix ?>-nicknames-<?= $i ?>">Nicknames <span class="optional">optional</span></label>
                <input type="text" class="input" id="<?= $idPrefix ?>-nicknames-<?= $i ?>" name="players[<?= $i ?>][nicknames]" maxlength="200" autocomplete="off" placeholder="Em, Emilee" value="<?= htmlspecialchars(is_array($player['nicknames'] ?? null) ? implode(', ', $player['nicknames']) : (string) ($player['nicknames'] ?? '')) ?>">
                <?php if ($nicknameError !== null): ?>
                <p class="error"><?= Deck::icon('alert-circle-sm', 'icon icon-sm') ?> <?= htmlspecialchars($nicknameError) ?></p>
                <?php endif; ?>
            </div>
            <div class="field">
                <span class="label" id="<?= $idPrefix ?>-age-<?= $i ?>">Age group</span>
                <div class="segmented rb-choice" role="radiogroup" aria-labelledby="<?= $idPrefix ?>-age-<?= $i ?>">
                    <?php foreach (['kid' => 'Kid', 'teen' => 'Teen', 'adult' => 'Adult'] as $value => $label): ?>
                    <label><input type="radio" class="sr-only" name="players[<?= $i ?>][age_group]" value="<?= $value ?>"<?= $age === $value ? ' checked' : '' ?>><?= $label ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endfor; ?>
    <button type="button" class="btn btn-soft btn-sm" data-add-player<?= $shown >= GameService::MAX_PLAYERS ? ' hidden' : '' ?>><?= Deck::icon('plus-sm', 'icon icon-sm') ?> Add a player</button>
</fieldset>

<div class="field">
    <span class="label" id="<?= $idPrefix ?>-rounds">Rounds</span>
    <div class="segmented rb-choice" role="radiogroup" aria-labelledby="<?= $idPrefix ?>-rounds">
        <?php foreach (['10' => '10', '20' => '20', 'endless' => 'Endless'] as $value => $label): ?>
        <label><input type="radio" class="sr-only" name="round_limit" value="<?= $value ?>"<?= $roundLimit === (string) $value ? ' checked' : '' ?>><?= $label ?></label>
        <?php endforeach; ?>
    </div>
    <?php if ($error('round_limit') !== null): ?>
    <p class="error"><?= Deck::icon('alert-circle-sm', 'icon icon-sm') ?> <?= htmlspecialchars($error('round_limit')) ?></p>
    <?php endif; ?>
</div>

<div class="field">
    <label class="label" for="<?= $idPrefix ?>-theme">Theme</label>
    <select class="select" id="<?= $idPrefix ?>-theme" name="theme">
        <?php foreach (['mixed' => 'Mixed', 'history' => 'History', 'sports' => 'Sports', 'nature' => 'Nature', 'food' => 'Food'] as $value => $label): ?>
        <option value="<?= $value ?>"<?= $theme === $value ? ' selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
    </select>
    <p class="help">Questions lean toward the theme. About 3 in 5 are about where you are.</p>
    <?php if ($error('theme') !== null): ?>
    <p class="error"><?= Deck::icon('alert-circle-sm', 'icon icon-sm') ?> <?= htmlspecialchars($error('theme')) ?></p>
    <?php endif; ?>
</div>

<div class="stack stack-2" data-mic-check>
    <button type="button" class="btn btn-sm" data-mic-test>
        <svg class="icon" aria-hidden="true" focusable="false"><use href="#rb-mic"></use></svg>
        Allow the microphone
    </button>
    <p class="text-sm text-muted" data-mic-status role="status">Waypoint asks for the microphone here, so it never has to ask while you drive.</p>
</div>

<?php if ($needsSpeechNotice ?? false): ?>
<div class="alert alert-info" data-speech-notice>
    <?= Deck::icon('info') ?>
    <div class="alert-body stack stack-2">
        <p class="alert-title">How answers are heard</p>
        <p>Waypoint listens for about <?= BattleController::listenSeconds() ?> seconds after each question. <span data-speech-notice-where>On Chrome, what the microphone picks up is sent to Google's speech service to be turned into text: it isn't processed on your phone.</span> Waypoint keeps only the text of each round, and deletes it when the game ends. Audio is never stored.</p>
        <label class="check">
            <input type="checkbox" name="speech_notice" value="1" required<?= ($old['speech_notice'] ?? '') === '1' ? ' checked' : '' ?>>
            <span class="check-text"><span>I understand</span></span>
        </label>
        <?php if ($error('speech_notice') !== null): ?>
        <p class="error"><?= Deck::icon('alert-circle-sm', 'icon icon-sm') ?> <?= htmlspecialchars($error('speech_notice')) ?></p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<p class="text-sm text-muted">Questions are written by AI and can be wrong. If one is, anyone can say "dispute".</p>
