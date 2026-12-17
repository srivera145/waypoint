<?php
/**
 * The Waypoint Android app's permission steps before a drive (navigate.js askApp, driven by
 * native-bridge.js prepareNativeDrive). Never opened in a browser. One section shows at a time;
 * each button's data-app-action is what the step resolves with. "Not now" goes back to the
 * pre-drive card, where Go tries again and Cancel ends the drive: no step is a dead end.
 */
?>
<dialog class="modal" id="app-location-dialog" aria-labelledby="app-location-title">
    <section class="modal-step" data-app-step="explain" hidden>
        <div class="modal-header">
            <h2 class="modal-title" id="app-location-title">Guidance keeps going with the screen off</h2>
        </div>
        <div class="modal-body stack stack-3">
            <p>To guide you, Waypoint uses your location while you navigate, including when the screen is off or you switch to another app, so the voice keeps telling you where to turn.</p>
            <ul class="stack stack-1">
                <li>A <strong>Waypoint is navigating</strong> notification shows the whole time.</li>
                <li>Location stops the moment you end the drive or arrive.</li>
                <li>Your position stays on this phone, except to plan a new route from where you are. It is never stored.</li>
            </ul>
            <p class="text-sm text-muted">Android asks next. Choose <strong>While using the app</strong> and keep <strong>Precise</strong> on. Then allow notifications, so you can see when location is in use.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn nav-control" data-app-action="cancel">Not now</button>
            <button type="button" class="btn btn-primary nav-control" data-app-action="continue">Continue</button>
        </div>
    </section>

    <section class="modal-step" data-app-step="ask-again" hidden>
        <div class="modal-header">
            <h2 class="modal-title">Waypoint needs your location to navigate</h2>
        </div>
        <div class="modal-body stack stack-2">
            <p>Without it, Waypoint can't tell when to say your next turn. When Android asks, choose <strong>While using the app</strong> and keep <strong>Precise</strong> on.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn nav-control" data-app-action="cancel">Not now</button>
            <button type="button" class="btn btn-primary nav-control" data-app-action="retry">Allow location</button>
        </div>
    </section>

    <section class="modal-step" data-app-step="blocked" hidden>
        <div class="modal-header">
            <h2 class="modal-title">Location is off for Waypoint</h2>
        </div>
        <div class="modal-body stack stack-2">
            <p>Android won't ask again, so it's turned on in Settings: tap <strong>Permissions</strong>, then <strong>Location</strong>, choose <strong>Allow only while using the app</strong> and turn on <strong>Use precise location</strong>. Then come back here.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn nav-control" data-app-action="cancel">Not now</button>
            <button type="button" class="btn nav-control" data-app-action="retry">Try again</button>
            <button type="button" class="btn btn-primary nav-control" data-app-action="settings">Open settings</button>
        </div>
    </section>

    <section class="modal-step" data-app-step="approximate" hidden>
        <div class="modal-header">
            <h2 class="modal-title">Turn on precise location</h2>
        </div>
        <div class="modal-body stack stack-2">
            <p>Waypoint only has your approximate location, which can be a mile out: too rough to time your turns. Allow precise location when Android asks, or in Settings under <strong>Permissions</strong>, <strong>Location</strong>, <strong>Use precise location</strong>.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn nav-control" data-app-action="cancel">Not now</button>
            <button type="button" class="btn nav-control" data-app-action="settings">Open settings</button>
            <button type="button" class="btn btn-primary nav-control" data-app-action="retry">Allow precise</button>
        </div>
    </section>

    <section class="modal-step" data-app-step="services-off" hidden>
        <div class="modal-header">
            <h2 class="modal-title">Your phone's location is off</h2>
        </div>
        <div class="modal-body stack stack-2">
            <p>Location is turned off for the whole phone. Turn on <strong>Use location</strong> in Settings, then come back here.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn nav-control" data-app-action="cancel">Not now</button>
            <button type="button" class="btn nav-control" data-app-action="retry">Try again</button>
            <button type="button" class="btn btn-primary nav-control" data-app-action="settings">Open settings</button>
        </div>
    </section>
</dialog>
