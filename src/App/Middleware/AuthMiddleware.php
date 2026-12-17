<?php

namespace Keel\App\Middleware;

use Keel\App\Models\User;
use Keel\Core\Activity;
use Keel\Core\Auth;
use Keel\Core\Middleware;
use Keel\Core\RememberMe;
use Keel\Core\Request;
use Keel\Core\Response;
use Keel\Core\Session;
use Keel\Core\Theme;

class AuthMiddleware implements Middleware
{
    public function handle(Request $request, \Closure $next): mixed
    {
        if (!Session::has('user_id')) {
            // No session (the browser or the app was closed): a "keep me signed in" cookie
            // starts a new one, and is rotated.
            $rememberedId = RememberMe::resume();
            $remembered = $rememberedId !== null ? User::find($rememberedId) : null;

            if ($remembered === null) {
                $this->unauthenticated($request);
            }

            Auth::login($remembered);
            Activity::log('user.login', metadata: ['remembered' => true]);
        }

        $user = User::find((int) Session::get('user_id'));

        // Gone, or signed out everywhere since this session began.
        if ($user === null || (int) Session::get('session_epoch', 0) !== (int) ($user['session_epoch'] ?? 0)) {
            Session::destroy();
            $this->unauthenticated($request);
        }

        Session::put('theme_preference', Theme::normalize($user['theme_preference'] ?? null));

        return $next($request);
    }

    private function unauthenticated(Request $request): never
    {
        if ($request->wantsJson()) {
            Response::json(['error' => 'Unauthenticated.'], 401);
        }

        Response::redirect('/login');
    }
}
