<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\Core\Database;
use Keel\Core\RememberMe;
use Tests\TestCase;

/**
 * "Keep me signed in": the sign-in outlives the session (a closed browser, an app Android ended),
 * the cookie rotates on use, and signing out (here, or everywhere) revokes it.
 */
class RememberMeFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RememberMe::resetCaptured();
        unset($_COOKIE[RememberMe::COOKIE]);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE[RememberMe::COOKIE]);
        unset($_ENV['REMEMBER_ME_DAYS'], $_SERVER['REMEMBER_ME_DAYS']);

        parent::tearDown();
    }

    /** Signs in with a code, asking to be remembered or not; returns the user's email. */
    private function signIn(bool $remember, string $email = 'driver@example.test'): string
    {
        $this->postJson('/auth/otp/request', ['email' => $email], ['X-CSRF-Token' => $this->csrfToken()]);
        // The log holds every mail of the test: the newest code is the last one.
        preg_match_all('/\b(\d{6})\b/', $this->latestMailLog(), $matches);
        $code = end($matches[1]) ?: '';
        $response = $this->postJson('/auth/otp/verify', ['email' => $email, 'code' => $code, 'remember' => $remember], ['X-CSRF-Token' => $this->csrfToken()]);

        self::assertSame(200, $response->status, $response->body);

        return $email;
    }

    /** The cookie the last response set, as the browser would now hold it. */
    private function lastCookie(): array
    {
        $cookies = RememberMe::capturedCookies();
        self::assertNotSame([], $cookies, 'A remember cookie was set.');

        return end($cookies);
    }

    /** Closes the browser (or Android ends the app): the session is gone, the cookie stays. */
    private function restart(?string $cookie): void
    {
        $_SESSION = [];
        unset($_COOKIE[RememberMe::COOKIE]);

        if ($cookie !== null) {
            $_COOKIE[RememberMe::COOKIE] = $cookie;
        }
    }

    private function tokenRows(): array
    {
        return Database::connection()->query('SELECT * FROM remember_tokens ORDER BY id')->fetchAll();
    }

    public function testWithoutTheBoxTheSignInEndsWithTheSession(): void
    {
        $this->signIn(false);

        self::assertSame([], RememberMe::capturedCookies());
        self::assertSame([], $this->tokenRows());

        $this->restart(null);
        self::assertSame(302, $this->get('/dashboard')->status, 'Back to sign-in.');
    }

    public function testKeptSignedInForThirtyDaysWithASecureHttpOnlyLaxCookie(): void
    {
        $this->signIn(true);
        $cookie = $this->lastCookie();
        $rows = $this->tokenRows();

        self::assertCount(1, $rows);
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}:[a-f0-9]{64}$/', $cookie['value']);
        self::assertTrue($cookie['options']['secure']);
        self::assertTrue($cookie['options']['httponly']);
        self::assertSame('Lax', $cookie['options']['samesite']);
        self::assertSame('/', $cookie['options']['path']);
        self::assertEqualsWithDelta(time() + 30 * 86400, $cookie['options']['expires'], 5);

        // Only a hash of the secret half is stored.
        [$selector, $validator] = explode(':', $cookie['value']);
        self::assertSame($selector, $rows[0]['selector']);
        self::assertSame(hash('sha256', $validator), $rows[0]['validator_hash']);
        self::assertStringNotContainsString($validator, (string) json_encode($rows));

        $days = (int) Database::connection()->query("SELECT DATEDIFF(expires_at, NOW()) FROM remember_tokens")->fetchColumn();
        self::assertContains($days, [29, 30]);
    }

    public function testTheLifetimeIsAConfigSetting(): void
    {
        $_ENV['REMEMBER_ME_DAYS'] = $_SERVER['REMEMBER_ME_DAYS'] = '7';
        $this->signIn(true);

        self::assertEqualsWithDelta(time() + 7 * 86400, $this->lastCookie()['options']['expires'], 5);
    }

    public function testAfterARestartTheCookieSignsBackInAndIsRotated(): void
    {
        $email = $this->signIn(true);
        $first = $this->lastCookie()['value'];

        $this->restart($first);
        RememberMe::resetCaptured();
        $response = $this->get('/dashboard');

        self::assertSame(200, $response->status, 'Signed in again without a code.');
        self::assertStringContainsString($email, $response->body);
        $second = $this->lastCookie()['value'];
        self::assertNotSame($first, $second, 'A new validator on use.');
        self::assertSame(explode(':', $first)[0], explode(':', $second)[0], 'Same token, same selector.');

        // The old value still works for a minute (requests already on their way with it), as it
        // is: no new cookie, so a reply racing the rotating one can't overwrite it.
        $this->restart($first);
        RememberMe::resetCaptured();
        self::assertSame(200, $this->get('/dashboard')->status);
        self::assertSame([], RememberMe::capturedCookies());
    }

    public function testAMissedRotationDoesNotSignThePhoneOut(): void
    {
        $this->signIn(true);
        $first = $this->lastCookie()['value'];

        // The app restores its sign-in, but the reply with the rotated cookie never arrives
        // (the request was cancelled, or the cable came out): the phone still holds $first.
        $this->restart($first);
        RememberMe::resetCaptured();
        self::assertSame(200, $this->get('/dashboard')->status);
        $lost = $this->lastCookie()['value'];

        // Hours later it restores its sign-in with $first: signed in, with a fresh value.
        Database::connection()->exec('UPDATE remember_tokens SET rotated_at = NOW() - INTERVAL 5 HOUR');
        $this->restart($first);
        RememberMe::resetCaptured();
        self::assertSame(200, $this->get('/dashboard')->status, 'A lost reply does not sign the phone out.');
        $fresh = $this->lastCookie()['value'];
        self::assertNotContains($fresh, [$first, $lost]);
        self::assertCount(1, $this->tokenRows(), 'Still one token for the device.');

        // The phone uses the fresh value: from then on $first is stale.
        $this->restart($fresh);
        RememberMe::resetCaptured();
        self::assertSame(200, $this->get('/dashboard')->status);
        $current = $this->lastCookie()['value'];

        // A stale value (here $first, two rotations old) spends the token, current value and all.
        Database::connection()->exec('UPDATE remember_tokens SET rotated_at = NOW() - INTERVAL 2 MINUTE');
        $this->restart($first);
        self::assertSame(302, $this->get('/dashboard')->status);
        self::assertSame([], $this->tokenRows(), 'A stale or stolen value revokes the token.');

        $this->restart($current);
        self::assertSame(302, $this->get('/dashboard')->status, 'The current value is gone with it.');
    }

    public function testAValueThatWasNeverCurrentForThisDeviceSpendsTheToken(): void
    {
        $this->signIn(true);
        $first = $this->lastCookie()['value'];

        $this->restart($first);
        RememberMe::resetCaptured();
        $this->get('/dashboard');
        $lost = $this->lastCookie()['value'];

        // The phone missed $lost and was given a fresh value instead: $lost, if it ever turns
        // up, came from somewhere else.
        Database::connection()->exec('UPDATE remember_tokens SET rotated_at = NOW() - INTERVAL 5 HOUR');
        $this->restart($first);
        $this->get('/dashboard');

        $this->restart($lost);
        self::assertSame(302, $this->get('/dashboard')->status);
        self::assertSame([], $this->tokenRows());
    }

    public function testTheSignInPageSendsARememberedUserStraightOn(): void
    {
        $this->signIn(true);
        $this->restart($this->lastCookie()['value']);

        $response = $this->get('/login');

        self::assertSame(302, $response->status);
        self::assertSame('/dashboard', $response->header('Location'));
    }

    public function testSigningOutRevokesThisDevicesToken(): void
    {
        $this->signIn(true);
        $cookie = $this->lastCookie()['value'];
        $_COOKIE[RememberMe::COOKIE] = $cookie;
        RememberMe::resetCaptured();

        $this->post('/logout', [], ['X-CSRF-Token' => $this->csrfToken()]);

        self::assertSame([], $this->tokenRows());
        self::assertSame('', $this->lastCookie()['value'], 'The cookie is cleared.');
        self::assertLessThan(time(), $this->lastCookie()['options']['expires']);

        $this->restart($cookie);
        self::assertSame(302, $this->get('/dashboard')->status, 'The old cookie no longer signs in.');
    }

    public function testSigningOutEverywhereEndsEverySessionAndEveryToken(): void
    {
        $email = $this->signIn(true);
        $phone = $this->lastCookie()['value'];
        $phoneSession = $_SESSION;

        // The same person on a laptop, also kept signed in.
        $this->restart(null);
        $this->signIn(true, $email);
        $laptop = $this->lastCookie()['value'];
        self::assertCount(2, $this->tokenRows());

        $response = $this->post('/logout/everywhere', [], ['X-CSRF-Token' => $this->csrfToken()]);

        self::assertSame(302, $response->status);
        self::assertSame('/login?signed_out=everywhere', $response->header('Location'));
        self::assertSame([], $this->tokenRows());

        // The phone's session, still open, is signed out at its next request...
        $_SESSION = $phoneSession;
        unset($_COOKIE[RememberMe::COOKIE]);
        self::assertSame(302, $this->get('/dashboard')->status);

        // ...and neither cookie signs anyone back in.
        foreach ([$phone, $laptop] as $cookie) {
            $this->restart($cookie);
            self::assertSame(302, $this->get('/dashboard')->status);
        }

        $this->restart(null);
        self::assertStringContainsString('signed out on every device', $this->get('/login?signed_out=everywhere')->body);
    }

    public function testAnExpiredOrForgedCookieSignsNoOneIn(): void
    {
        $this->signIn(true);
        $cookie = $this->lastCookie()['value'];

        Database::connection()->exec('UPDATE remember_tokens SET expires_at = NOW() - INTERVAL 1 SECOND');
        $this->restart($cookie);
        self::assertSame(302, $this->get('/dashboard')->status);
        self::assertSame([], $this->tokenRows(), 'An expired token is deleted.');

        foreach (['nonsense', str_repeat('a', 24) . ':' . str_repeat('b', 64)] as $forged) {
            $this->restart($forged);
            self::assertSame(302, $this->get('/dashboard')->status);
        }
    }

    public function testAMagicLinkCarriesTheChoice(): void
    {
        $this->postJson('/auth/magic/request', ['email' => 'link@example.test', 'remember' => true], ['X-CSRF-Token' => $this->csrfToken()]);
        preg_match('#(/auth/magic\?[^\s"<]+)#', html_entity_decode($this->latestMailLog()), $matches);
        $link = $matches[1] ?? '';

        self::assertStringContainsString('remember=1', $link);

        $response = $this->get($link);
        self::assertSame(302, $response->status);
        self::assertCount(1, $this->tokenRows());
    }
}
