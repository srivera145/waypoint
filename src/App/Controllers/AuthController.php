<?php

namespace Keel\App\Controllers;

use Keel\App\Models\User;
use Keel\App\Services\MagicLinkService;
use Keel\App\Services\OtpService;
use Keel\App\Services\VehicleService;
use Keel\Core\Activity;
use Keel\Core\Auth;
use Keel\Core\Controller;
use Keel\Core\Database;
use Keel\Core\Env;
use Keel\Core\RememberMe;
use Keel\Core\Request;
use Keel\Core\Session;

class AuthController extends Controller
{
    public function showLogin(Request $request): void
    {
        // Kept signed in on this device: straight on, without asking for a code.
        if (!Session::has('user_id') && ($rememberedId = RememberMe::resume()) !== null && ($user = User::find($rememberedId)) !== null) {
            Auth::login($user);
            Activity::log('user.login', metadata: ['remembered' => true]);
            $this->redirect($this->postLoginRedirect($user));
        }

        $this->view('auth.login', [
            'authMethod' => Env::get('AUTH_METHOD', 'both'),
            'rememberDays' => RememberMe::days(),
            'signedOutEverywhere' => $request->input('signed_out') === 'everywhere',
        ]);
    }

    public function requestOtp(Request $request): void
    {
        $email = filter_var($request->input('email'), FILTER_VALIDATE_EMAIL);
        if (!$email) {
            $this->json(['success' => false, 'message' => 'Enter a valid email.'], 422);
        }

        $result = (new OtpService())->requestCode($email);
        $this->json($result, $result['success'] ? 200 : 422);
    }

    public function verifyOtp(Request $request): void
    {
        $email = filter_var($request->input('email'), FILTER_VALIDATE_EMAIL);
        $code = trim((string) $request->input('code'));

        if (!$email || !$code) {
            $this->json(['success' => false, 'message' => 'Email and code are required.'], 422);
        }

        $result = (new OtpService())->verifyCode($email, $code);

        if ($result['success']) {
            $this->loginUser($result['user'], self::wantsRemembering($request->input('remember')));
            $this->json(['success' => true, 'redirect' => $this->postLoginRedirect($result['user'])]);
        }

        $this->json($result, 422);
    }

    public function requestMagicLink(Request $request): void
    {
        $email = filter_var($request->input('email'), FILTER_VALIDATE_EMAIL);
        if (!$email) {
            $this->json(['success' => false, 'message' => 'Enter a valid email.'], 422);
        }

        $result = (new MagicLinkService())->sendLink($email, self::wantsRemembering($request->input('remember')));
        $this->json($result, $result['success'] ? 200 : 422);
    }

    public function verifyMagicLink(Request $request): void
    {
        $email = filter_var($request->input('email'), FILTER_VALIDATE_EMAIL);
        $token = trim((string) $request->input('token'));

        if (!$email || !$token) {
            $this->redirect('/login?error=invalid_link');
        }

        $result = (new MagicLinkService())->verifyToken($email, $token);

        if ($result['success']) {
            // The choice made when the link was asked for travels in the link.
            $this->loginUser($result['user'], $request->input('remember') === '1');
            $this->redirect($this->postLoginRedirect($result['user']));
        }

        $this->redirect('/login?error=invalid_link');
    }

    /** POST /logout: this device. Its "keep me signed in" token goes too. */
    public function logout(Request $request): void
    {
        Activity::log('user.logout');
        RememberMe::forget();
        Session::destroy();
        $this->redirect('/login');
    }

    /**
     * POST /logout/everywhere: every session and every "keep me signed in" token the user has,
     * on every phone and browser. Raising session_epoch ends the sessions (AuthMiddleware).
     */
    public function logoutEverywhere(Request $request): void
    {
        $userId = (int) Auth::id();
        Activity::log('user.logout_everywhere');
        Database::connection()->prepare('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?')->execute([$userId]);
        RememberMe::forgetAll($userId);
        Session::destroy();
        $this->redirect('/login?signed_out=everywhere');
    }

    /** remember: true, "1", "on" or "true" asks to be kept signed in. */
    private static function wantsRemembering(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function loginUser(array $user, bool $remember = false): void
    {
        Auth::login($user);

        if ($remember) {
            RememberMe::issue((int) $user['id']);
        }

        Activity::log('user.login', metadata: $remember ? ['remember' => true] : []);

        // A new user's first sign-in gives them an active "My Car". A failure here should not
        // cost them the sign-in: the home screen copes with no vehicle.
        try {
            (new VehicleService())->ensureDefaultVehicle((int) $user['id']);
        } catch (\Throwable $exception) {
            error_log('[Waypoint] Default vehicle failed: ' . $exception->getMessage());
        }
    }

    private function postLoginRedirect(array $user): string
    {
        if ((bool) Env::get('MULTI_TENANCY_ENABLED', false) && empty($user['organization_id'])) {
            return '/onboarding/organization';
        }

        return '/dashboard';
    }
}
