<?php
use EchoDial\Deck\Deck;
use Keel\App\Services\Units;
use Keel\Core\Auth;
use Keel\Core\Theme;

$session = $session ?? [];
$route = $route ?? [];
$vehicle = $vehicle ?? ['name' => 'Your vehicle', 'type' => 'car', 'emoji' => '🚗', 'large' => false, 'height' => null, 'icon' => 'vi-car', 'icon_color' => 'brand'];
$unitSystem = $unitSystem ?? Units::IMPERIAL;
$tilesUrl = $tilesUrl ?? null;
$simulate = $simulate ?? false;

$sessionId = (int) $session['id'];
$notices = array_values(array_filter((array) ($route['notices'] ?? []), 'is_string'));
$clearance = $vehicle['large'] && $notices !== [] ? $notices[0] : null;
$destinationLabel = (string) $session['destination_label'];
// A stop on the way (an overnight stop the driver chose), while the route runs to it.
$stop = $stop ?? null;
$headingToStop = $stop !== null && !$stop['arrived'];

// Everything navigate.js needs; the route itself is the server's copy, never the browser's.
$navData = [
    'session_id' => $sessionId,
    'user_id' => (int) Auth::id(),
    'units' => $unitSystem,
    'language' => Units::directionsLanguage($unitSystem),
    'route' => $route,
    'destination' => ['lat' => (float) $session['destination_lat'], 'lng' => (float) $session['destination_lng'], 'label' => $destinationLabel],
    'stop' => $stop,
    'vehicle' => $vehicle,
    'resumed' => (int) $session['reroute_count'] > 0 || strtotime((string) $session['started_at']) < time() - 120,
    'simulate' => $simulate,
    'spoken_alerts' => $spokenAlerts ?? true,
    // Which optional kinds are announced (users.spoken_categories).
    'spoken_categories' => $spokenCategories ?? \Keel\App\Models\User::DEFAULT_SPOKEN_CATEGORIES,
    // Discovery: how often a fun fact may be spoken (users.fun_facts): off, occasional, regular.
    'fun_facts' => $funFacts ?? 'occasional',
    // Look Ahead asks for traffic this often (weather every 5 min / 10 mi), and after a reroute.
    'traffic_refresh_minutes' => $trafficRefreshMinutes ?? 10,
    // Development only: the simulator may inject Look Ahead events (LOOKAHEAD_SIMULATION).
    'lookahead_sim' => $simulate && ($lookAheadSimulation ?? false),
    // Exposes window.waypointNav for checks from dev tools. Never in production.
    'debug' => \Keel\Core\Env::get('APP_ENV') !== 'production',
    // Road Battle: the drive's game, if one is going, and how it is played here.
    'battle' => [
        'state' => $battle ?? null,
        'listen_seconds' => $battleListenSeconds ?? 12,
        'paused_listen_seconds' => $battlePausedListenSeconds ?? 120,
        // The typed callout box for everyone, a development tool. Passenger mode always has it.
        'typed_box' => $battleTypedBox ?? false,
        'speech_notice_needed' => $battleSpeechNotice ?? true,
    ],
];
?>
<!DOCTYPE html>
<html <?= Deck::htmlAttributes(lang: 'en') ?> <?= Deck::theme(mode: Theme::serverPreference()) ?>>
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
<?php require __DIR__ . '/../partials/map-assets.php'; ?>
<script type="module" src="<?= htmlspecialchars($publicAsset('/js/navigate.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</head>
<body>
    <?php require __DIR__ . '/_maneuver-icons.php'; ?>
    <?php require __DIR__ . '/../partials/vehicle-icons.php'; ?>
    <?php require __DIR__ . '/../battle/_icons.php'; ?>

    <div
        class="nav-screen"
        data-nav-screen
        data-state="ready"
        data-tiles-url="<?= htmlspecialchars((string) $tilesUrl, ENT_QUOTES, 'UTF-8') ?>"
        data-nav="<?= htmlspecialchars((string) json_encode($navData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    >
        <div class="map-canvas" data-map role="region" aria-label="Map of the route ahead"></div>

        <div class="map-fallback nav-fallback" data-map-fallback hidden>
            <div class="alert alert-warn">
                <?= Deck::icon('alert-triangle') ?>
                <div class="alert-body">
                    <p class="alert-title" data-map-fallback-title>The map can't be shown</p>
                    <p data-map-fallback-text>Guidance still works: follow the banner and the voice.</p>
                </div>
            </div>
        </div>

        <header class="nav-banner" data-banner>
            <div class="nav-banner-main">
                <span class="nav-arrow-box">
                    <svg class="nav-arrow" aria-hidden="true" focusable="false"><use href="#mv-start" data-arrow></use></svg>
                    <span class="nav-exit-count nums" data-exit-count hidden></span>
                </span>
                <div class="nav-banner-text">
                    <p class="nav-distance nums" data-distance>&nbsp;</p>
                    <p class="nav-street" data-street>Starting route</p>
                </div>
            </div>
            <p class="nav-then" data-then hidden>
                <span>Then</span>
                <svg class="nav-then-arrow" aria-hidden="true" focusable="false"><use href="#mv-straight" data-then-arrow></use></svg>
                <span class="truncate" data-then-text></span>
            </p>
            <p class="nav-gps-lost" data-gps-lost role="status" hidden>
                <span class="spinner"></span>
                <span><strong>Searching for GPS</strong> · keeping your last position</span>
            </p>
            <!-- Up Next: the next three Look Ahead items, read-only, and Ask ("what's ahead?"), which
                 works while moving: listening starts only on its tap. -->
            <div class="nav-upnext-row">
                <ol class="nav-upnext" data-upnext aria-label="Up next" hidden></ol>
                <button type="button" class="btn nav-control nav-ask" aria-pressed="false" aria-label="Ask: say what's ahead?" title="Ask what's ahead" data-ask hidden>
                    <svg class="icon" aria-hidden="true" focusable="false"><use href="#rb-mic"></use></svg>
                    <span data-ask-label>Ask</span>
                </button>
            </div>
        </header>

        <!-- What the banner says, for screen readers, once per maneuver. -->
        <p class="sr-only" role="status" aria-live="polite" data-live></p>

        <div class="nav-messages stack stack-2" data-messages aria-live="polite"></div>

        <!-- What the microphone heard (Road Battle answers, Ask), large for a few seconds, so
             passengers can see why an answer didn't count. Read-only. -->
        <div class="nav-heard" data-heard role="status" aria-live="polite" hidden>
            <p class="nav-heard-text" data-heard-text></p>
            <p class="nav-heard-note" data-heard-note hidden></p>
        </div>

        <!-- A fun fact (Discovery) as it is said. Written by AI: never shown as verified. -->
        <aside class="nav-fact card" data-fact-card aria-live="polite" hidden>
            <div class="card-body stack stack-1">
                <p class="text-sm"><span class="fw-semi">Fun fact</span> · <span data-fact-place></span></p>
                <p data-fact-text></p>
                <p class="text-xs text-muted">Written by AI and may be wrong. Say "that's wrong" to flag it.</p>
            </div>
        </aside>

        <div class="nav-side" role="group" aria-label="More controls">
            <button type="button" class="btn btn-icon nav-control" aria-pressed="false" aria-label="Passenger mode: unlock everything. Turn on while stopped." title="Passenger mode" data-passenger>
                <?= Deck::icon('users') ?>
            </button>
            <button type="button" class="btn btn-icon nav-control" aria-label="All steps" title="All steps" data-lockable data-steps-open>
                <?= Deck::icon('list') ?>
            </button>
            <button type="button" class="btn btn-icon nav-control" aria-label="Look Ahead: what's coming in the next 100 miles" title="Look Ahead" data-lockable data-lookahead-open>
                <?= Deck::icon('eye') ?>
            </button>
            <button type="button" class="btn btn-icon nav-control" aria-label="Overnight: places to stop for the night ahead. While moving, tap Ask and say: find a place to stop for the night." title="Overnight" data-lockable data-overnight-open>
                <?= Deck::icon('moon') ?>
            </button>
            <button type="button" class="btn btn-icon nav-control" aria-label="Road Battle: trivia for everyone in the car. Set up while stopped or in Passenger mode." title="Road Battle" data-lockable data-battle-open>
                <?= Deck::icon('star') ?>
            </button>
            <?php if ($clearance !== null): ?>
            <button type="button" class="btn btn-icon nav-control nav-clearance-icon" aria-label="Clearance notice" title="Clearance notice" data-lockable data-clearance-open>
                <?= Deck::icon('alert-triangle') ?>
            </button>
            <?php endif; ?>
            <?php $themeToggleClass = 'nav-control'; require __DIR__ . '/../partials/theme-toggle.php'; ?>
        </div>

        <button type="button" class="btn btn-primary nav-recenter" data-recenter hidden>
            <?= Deck::icon('send') ?>
            Recenter
        </button>

        <!-- How fast the car is going, and the posted limit where it is when OpenStreetMap has one.
             Shown once the drive is under way; never a control, so taps go to the map. -->
        <div class="nav-speed" data-speed data-units="<?= $unitSystem === Units::METRIC ? 'metric' : 'imperial' ?>" hidden>
            <p class="nav-speed-sign" data-speed-sign hidden>
                <span class="nav-speed-sign-label">Speed limit</span>
                <span class="nav-speed-sign-value nums" data-speed-limit></span>
            </p>
            <p class="nav-speed-now">
                <span class="sr-only">Your speed</span>
                <span class="nav-speed-now-value nums" data-speed-now>0</span>
                <span class="nav-speed-now-unit"><?= $unitSystem === Units::METRIC ? 'km/h' : 'mph' ?></span>
            </p>
        </div>

        <section class="nav-bottom" aria-label="Trip">
            <?php $state = $battle ?? null; $panelPause = true; $panelHidden = ($battle ?? null) === null; $idPrefix = 'nav'; require __DIR__ . '/../battle/_panel.php'; ?>
            <dl class="nav-stats">
                <div>
                    <dt>Arrive</dt>
                    <dd class="nums" data-eta>--:--</dd>
                </div>
                <div>
                    <dt>Time left</dt>
                    <dd class="nums" data-time-left>–</dd>
                </div>
                <div>
                    <dt>Distance</dt>
                    <dd class="nums" data-distance-left>–</dd>
                </div>
            </dl>
            <div class="nav-actions">
                <button type="button" class="btn nav-control" aria-pressed="false" title="Mute" data-mute>
                    <svg class="icon when-unmuted" aria-hidden="true" focusable="false"><use href="#nav-voice-on"></use></svg>
                    <svg class="icon when-muted" aria-hidden="true" focusable="false"><use href="#nav-voice-off"></use></svg>
                    <span class="nav-action-label" data-mute-label>Mute</span>
                </button>
                <button type="button" class="btn nav-control" aria-pressed="false" title="Overview" data-overview>
                    <?= Deck::icon('grid') ?>
                    <span class="nav-action-label">Overview</span>
                </button>
                <button type="button" class="btn btn-danger nav-control" title="End" data-end-open>
                    <?= Deck::icon('x') ?>
                    <span class="nav-action-label">End</span>
                </button>
            </div>
        </section>

        <?php if ($simulate): ?>
        <details class="nav-sim card" data-sim>
            <summary>Simulator</summary>
            <div class="stack stack-2">
                <p class="text-sm text-muted">Development only. These stay usable while moving: they stand in for the road, not the driver.</p>
                <div class="segmented" role="group" aria-label="Simulated speed">
                    <button type="button" aria-pressed="false" data-sim-speed="25">25 mph</button>
                    <button type="button" aria-pressed="true" data-sim-speed="45">45 mph</button>
                    <button type="button" aria-pressed="false" data-sim-speed="65">65 mph</button>
                </div>
                <button type="button" class="btn btn-sm" aria-pressed="false" data-sim-fast>4× speed</button>
                <button type="button" class="btn btn-sm" data-sim-wrong-turn>Wrong turn</button>
                <button type="button" class="btn btn-sm" data-sim-gps-loss>GPS loss (15 s)</button>
                <button type="button" class="btn btn-sm" data-sim-poor>Poor accuracy (20 s)</button>
                <?php if ($navData['lookahead_sim']): ?>
                <p class="text-sm fw-semi">Look Ahead</p>
                <button type="button" class="btn btn-sm" data-sim-lookahead="incident">Closure 20 mi ahead</button>
                <button type="button" class="btn btn-sm" data-sim-lookahead="weather">Heavy rain 45 mi ahead</button>
                <button type="button" class="btn btn-sm" data-sim-lookahead="fuel_gap">70 mi fuel gap</button>
                <?php else: ?>
                <p class="text-sm text-muted">Set LOOKAHEAD_SIMULATION=true to inject Look Ahead events.</p>
                <?php endif; ?>
            </div>
        </details>
        <?php endif; ?>

        <div class="nav-overlay" data-predrive>
            <div class="card card-raised nav-card stack stack-4">
                <div class="stack stack-1">
                    <p class="text-sm text-muted" data-predrive-kicker><?= $simulate ? 'Simulated drive' : ($navData['resumed'] ? 'Resume navigation' : 'Ready to go') ?></p>
                    <h1 class="h4">To <?= htmlspecialchars($destinationLabel) ?></h1>
                </div>
                <dl class="nav-facts">
                    <?php if ($headingToStop): ?>
                    <div><dt>Stop</dt><dd><?= htmlspecialchars((string) $stop['label']) ?> <span class="text-muted">(on the way, for the night)</span></dd></div>
                    <?php endif; ?>
                    <div><dt>Vehicle</dt><dd><span aria-hidden="true"><?= $vehicle['emoji'] ?></span> <?= htmlspecialchars((string) $vehicle['name']) ?><?= $vehicle['height'] !== null ? ' · ' . htmlspecialchars((string) $vehicle['height']) : '' ?></dd></div>
                    <div><dt>Route</dt><dd><?= htmlspecialchars((string) ($route['title'] ?? '') !== '' ? (string) $route['title'] : 'Planned route') ?><?= !empty($route['from_here']) ? ' (planned from where you are)' : (!empty($route['replanned']) ? ' (planned again just now)' : '') ?></dd></div>
                    <div><dt>Arrive</dt><dd class="nums"><span data-predrive-eta>–</span> · <span data-predrive-duration>–</span> · <span data-predrive-distance>–</span></dd></div>
                </dl>
                <?php if ($clearance !== null): ?>
                <div class="alert alert-warn">
                    <?= Deck::icon('alert-triangle') ?>
                    <div class="alert-body">
                        <p class="alert-title">Clearance not guaranteed</p>
                        <p><?= htmlspecialchars($clearance) ?></p>
                    </div>
                </div>
                <?php endif; ?>
                <div data-predrive-message></div>
                <button type="button" class="btn btn-primary btn-lg btn-block nav-go" data-go>
                    <?= Deck::icon('arrow-right') ?>
                    Go
                </button>
                <button type="button" class="btn btn-ghost btn-block nav-control" data-cancel>Cancel</button>
            </div>
        </div>

        <!-- Arrived at a stop on the way: guidance is done for now. Once parked, one question. -->
        <div class="nav-overlay" data-stop-arrived hidden>
            <div class="card card-raised nav-card stack stack-4" role="status">
                <div class="bar">
                    <span class="emoji-tile" aria-hidden="true"><span class="emoji">🌙</span></span>
                    <div class="stack stack-0">
                        <h2 class="h4">You've arrived at your stop</h2>
                        <p class="text-muted" data-stop-arrived-label></p>
                    </div>
                </div>
                <p class="text-sm text-muted" data-stop-question-wait>Park first: then one quick question.</p>
                <div class="stack stack-2" data-stop-question hidden>
                    <p class="fw-semi">Did this place have RV hookups?</p>
                    <div class="cluster">
                        <button type="button" class="btn btn-lg nav-control grow" data-hookups-answer="yes">Yes</button>
                        <button type="button" class="btn btn-lg nav-control grow" data-hookups-answer="no">No</button>
                    </div>
                    <p class="text-sm text-muted">Your answer helps other drivers. It counts once three drivers agree.</p>
                </div>
                <p class="text-sm" data-stop-thanks hidden>Thanks. Your answer is saved.</p>
                <button type="button" class="btn btn-primary btn-lg btn-block nav-control" data-stop-continue>Continue to <?= htmlspecialchars($destinationLabel) ?></button>
                <button type="button" class="btn btn-ghost btn-block nav-control" data-stop-end>End the drive here</button>
            </div>
        </div>

        <div class="nav-overlay" data-arrived hidden>
            <div class="card card-raised nav-card stack stack-4" role="status">
                <div class="bar">
                    <span class="emoji-tile" aria-hidden="true"><span class="emoji">🏁</span></span>
                    <div class="stack stack-0">
                        <h2 class="h4">You have arrived</h2>
                        <p class="text-muted"><?= htmlspecialchars($destinationLabel) ?></p>
                    </div>
                </div>
                <p class="text-sm text-muted" data-arrived-summary></p>
                <a class="btn btn-primary btn-lg btn-block nav-control" href="/map">Back to the map</a>
            </div>
        </div>

    <!-- Dialogs sit inside .nav-screen so they take its night theme too. -->
    <dialog class="modal" id="end-dialog" aria-labelledby="end-dialog-title">
        <div class="modal-header">
            <h2 class="modal-title" id="end-dialog-title">End navigation?</h2>
        </div>
        <div class="modal-body">
            <p>Guidance to <strong><?= htmlspecialchars($destinationLabel) ?></strong> stops, and you go back to the map.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn nav-control" data-modal-close>Keep going</button>
            <button type="button" class="btn btn-danger nav-control" data-end-confirm>End</button>
        </div>
    </dialog>

    <?php require __DIR__ . '/_app-location.php'; ?>

    <?php if ($clearance !== null): ?>
    <dialog class="modal" id="clearance-dialog" aria-labelledby="clearance-dialog-title">
        <div class="modal-header">
            <h2 class="modal-title" id="clearance-dialog-title">Clearance not guaranteed</h2>
        </div>
        <div class="modal-body stack stack-2">
            <p><?= htmlspecialchars($clearance) ?></p>
            <?php if ($vehicle['height'] !== null): ?>
            <p><?= htmlspecialchars((string) $vehicle['name']) ?> is set to <?= htmlspecialchars((string) $vehicle['height']) ?> high.</p>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-primary nav-control" data-modal-close>OK</button>
        </div>
    </dialog>
    <?php endif; ?>

    <dialog class="modal" id="steps-dialog" aria-labelledby="steps-dialog-title">
        <div class="modal-header">
            <h2 class="modal-title" id="steps-dialog-title">Steps ahead</h2>
        </div>
        <div class="modal-body">
            <ol class="list nav-steps" data-steps></ol>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn nav-control" data-modal-close>Close</button>
        </div>
    </dialog>

    <dialog class="sheet" id="lookahead-sheet" aria-labelledby="lookahead-sheet-title">
        <div class="sheet-grip" aria-hidden="true"></div>
        <div class="sheet-header">
            <div class="stack stack-0 grow">
                <h2 class="sheet-title" id="lookahead-sheet-title">Look Ahead</h2>
                <p class="text-sm text-muted">The next 100 miles: tap an item to see it on the map.</p>
            </div>
            <button type="button" class="btn btn-icon btn-ghost nav-control" aria-label="Close" data-modal-close><?= Deck::icon('x') ?></button>
        </div>
        <div class="sheet-body">
            <p class="text-sm text-muted" data-lookahead-status role="status">Loading…</p>
            <ul class="list lookahead-list" data-lookahead-list></ul>
            <p class="text-sm text-muted" data-lookahead-attribution hidden></p>
        </div>
    </dialog>

    <dialog class="sheet" id="overnight-sheet" aria-labelledby="overnight-sheet-title">
        <div class="sheet-grip" aria-hidden="true"></div>
        <div class="sheet-header">
            <div class="stack stack-0 grow">
                <h2 class="sheet-title" id="overnight-sheet-title">Stop for the night</h2>
                <p class="text-sm text-muted">Ahead on your route, within 3 miles of it, soonest first.</p>
            </div>
            <button type="button" class="btn btn-icon btn-ghost nav-control" aria-label="Close" data-modal-close><?= Deck::icon('x') ?></button>
        </div>
        <div class="sheet-body stack stack-3">
            <div class="alert alert-info" data-overnight-stop hidden>
                <?= Deck::icon('map-pin') ?>
                <div class="alert-body stack stack-1">
                    <p>Stopping at <strong data-overnight-stop-label></strong> on the way.</p>
                    <div><button type="button" class="btn btn-sm nav-control" data-overnight-clear>Remove the stop</button></div>
                </div>
            </div>
            <div class="segmented" role="group" aria-label="How far ahead, in hours of driving" data-overnight-range>
                <?php foreach (\Keel\App\Services\Overnight\OvernightSearch::RANGE_HOURS as $hours): ?>
                <button type="button" aria-pressed="false" data-range="<?= $hours ?>"><?= $hours ?> h</button>
                <?php endforeach; ?>
            </div>
            <p class="text-sm text-muted" data-overnight-status role="status"></p>
            <ul class="list overnight-list" data-overnight-list></ul>
            <p class="text-sm text-muted">RV hookups say "confirmed" only when Waypoint has checked them or three drivers agree. Unknown means nobody has confirmed them yet: call ahead. Reservation links open when stopped.</p>
        </div>
    </dialog>

    <dialog class="sheet" id="battle-sheet" aria-labelledby="battle-sheet-title">
        <div class="sheet-grip" aria-hidden="true"></div>
        <div class="sheet-header">
            <div class="stack stack-0 grow">
                <h2 class="sheet-title" id="battle-sheet-title">Road Battle</h2>
                <p class="text-sm text-muted">Trivia about the road ahead. Turn instructions always come first.</p>
            </div>
            <button type="button" class="btn btn-icon btn-ghost nav-control" aria-label="Close" data-modal-close><?= Deck::icon('x') ?></button>
        </div>
        <form class="sheet-body stack stack-4" novalidate data-battle-form>
            <?php $old = []; $errors = []; $needsSpeechNotice = $battleSpeechNotice ?? true; $idPrefix = 'nav-rb'; require __DIR__ . '/../battle/_setup-fields.php'; ?>
            <p class="error" data-battle-form-error hidden></p>
            <button type="submit" class="btn btn-primary btn-block nav-control" data-battle-submit>Start Road Battle</button>
        </form>
    </dialog>

    <dialog class="sheet" id="battle-summary" aria-labelledby="battle-summary-title">
        <div class="sheet-grip" aria-hidden="true"></div>
        <div class="sheet-header">
            <h2 class="sheet-title grow" id="battle-summary-title">Road Battle results</h2>
            <button type="button" class="btn btn-icon btn-ghost nav-control" aria-label="Close" data-modal-close><?= Deck::icon('x') ?></button>
        </div>
        <div class="sheet-body stack stack-3" data-battle-summary></div>
    </dialog>

    <template id="nav-message-template">
        <div class="alert" data-message>
            <?= Deck::icon('alert-circle') ?>
            <div class="alert-body stack stack-1">
                <p class="alert-title" data-message-title></p>
                <p data-message-text></p>
                <div class="cluster cluster-tight" data-message-actions></div>
            </div>
        </div>
    </template>
    </div>
</body>
</html>
