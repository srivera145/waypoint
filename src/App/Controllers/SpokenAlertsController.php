<?php

namespace Keel\App\Controllers;

use Keel\App\Models\User;
use Keel\Core\Auth;
use Keel\Core\Controller;
use Keel\Core\Request;
use Keel\Core\Response;

/**
 * Whether the driving view speaks Look Ahead alerts, and which optional kinds it announces
 * (construction, truck stops, fuel gaps, rest areas, campgrounds, overnight stops). Mute silences them either way.
 * Also how often fun facts are spoken (Discovery) and how long Road Battle listens for answers.
 */
class SpokenAlertsController extends Controller
{
    public function update(Request $request): void
    {
        $value = (string) $request->input('spoken_alerts', '');

        if (!in_array($value, ['on', 'off'], true)) {
            Response::abort(422, 'Choose on or off.');
        }

        User::updateSpokenAlerts((int) Auth::id(), $value === 'on');
        $this->redirect('/vehicles');
    }

    /** POST /settings/spoken-categories: categories[] = the kinds to announce (none is allowed). */
    public function updateCategories(Request $request): void
    {
        $chosen = $request->input('categories', []);

        if (!is_array($chosen)) {
            Response::abort(422, 'Choose from the list.');
        }

        $chosen = array_map('strval', array_values($chosen));
        $unknown = array_diff($chosen, array_keys(User::SPOKEN_CATEGORIES));

        if ($unknown !== []) {
            Response::abort(422, 'Choose from the list.');
        }

        User::updateSpokenCategories((int) Auth::id(), $chosen);
        $this->redirect('/vehicles?status=spoken');
    }

    /** POST /settings/fun-facts: fun_facts = off, occasional or regular (Discovery). */
    public function updateFunFacts(Request $request): void
    {
        $value = (string) $request->input('fun_facts', '');

        if (!isset(User::FUN_FACTS[$value])) {
            Response::abort(422, 'Choose off, occasional or regular.');
        }

        User::updateFunFacts((int) Auth::id(), $value);
        $this->redirect('/vehicles?status=facts');
    }

    /** POST /settings/listening: listen_seconds = 8, 12 or 16 (how long Road Battle listens for answers). */
    public function updateListening(Request $request): void
    {
        $value = (string) $request->input('listen_seconds', '');

        if (!ctype_digit($value) || !in_array((int) $value, User::LISTEN_SECONDS, true)) {
            Response::abort(422, 'Choose 8, 12 or 16 seconds.');
        }

        User::updateListenSeconds((int) Auth::id(), (int) $value);
        $this->redirect('/vehicles?status=listening');
    }
}
