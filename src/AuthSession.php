<?php

declare(strict_types=1);

namespace Pam\AuthSession;

use InvalidArgumentException;
use Pam\Native\Async\Promise;
use Pam\Native\Async\PromiseState;
use Pam\Native\Async\Thenable;
use Pam\Native\Modules\NativeModuleException;
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\Modules\NativeModules;
use Throwable;

/**
 * Sign-in through the system's authentication browser: ASWebAuthenticationSession on
 * iOS, Auth Tab on Android (Custom Tabs where the browser has no Auth Tab). The page
 * opens over the app, shares the browser's cookies unless ephemeral, and the session
 * ends when the provider redirects to the app's own callback scheme.
 *
 * The plugin only opens the page and returns the callback URL. Build the authorization
 * URL with PKCE (S256) and a random `state`, and exchange the code for tokens on your
 * server: no token, secret or code is kept or logged here.
 */
final class AuthSession
{
    /** Native module name shared by the Android and iOS implementations. */
    public const string MODULE = 'auth-session';

    /** The authorization URL is not https (or http on a loopback or emulator host address), or is too long. */
    public const string ERROR_INVALID_URL = 'invalidUrl';

    /** The callback scheme is not a URL scheme, is a web or system scheme, or is not one of the app's own. */
    public const string ERROR_INVALID_SCHEME = 'invalidScheme';

    /** Another session is open; start the next one after it ends. */
    public const string ERROR_IN_PROGRESS = 'sessionInProgress';

    /** Android: no installed browser supports Custom Tabs. */
    public const string ERROR_NO_BROWSER = 'noBrowser';

    /** No foreground screen (Android activity, iOS window) to show the session over. */
    public const string ERROR_NO_SCREEN = 'noScreen';

    /** A native host built without this plugin. */
    public const string ERROR_UNSUPPORTED = 'unsupported';

    /** The native module answered outside its contract. */
    public const string ERROR_INVALID_RESPONSE = 'invalidResponse';

    /** The system session failed in a way the native module does not map. */
    public const string ERROR_UNEXPECTED = 'unexpectedError';

    /** Hosts that may use plain http: the device's loopback and the Android emulator's alias for the computer running it. */
    public const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]', '10.0.2.2'];

    /** Schemes that are never an app's callback: the web, files, scripts and system handlers. */
    public const array REFUSED_SCHEMES = ['http', 'https', 'file', 'content', 'javascript', 'data', 'blob', 'about', 'intent', 'tel', 'sms', 'mailto', 'geo', 'market'];

    private const int MAX_URL_BYTES = 8_192;

    /** @var Promise<AuthSessionResult>|null */
    private static ?Promise $open = null;

    private function __construct()
    {
    }

    /**
     * Opens $authorizeUrl in the system's authentication browser and waits for the
     * provider to redirect to $callbackScheme. The returned Thenable always fulfills
     * with an AuthSessionResult, never an exception.
     *
     * @param string $authorizeUrl   the provider's authorization URL with every parameter
     *                               (client_id, redirect_uri, PKCE challenge, state)
     * @param string $callbackScheme one of the app's own URL schemes, declared in
     *                               pam-native.json `android.deepLinks` and `ios.urlSchemes`
     *                               (`myapp` for `myapp://oauth`)
     * @param bool   $ephemeral      do not share cookies with the browser, so the person
     *                               signs in again (iOS; Android has no such mode and ignores it)
     *
     * @return Thenable<AuthSessionResult> fulfilled with an AuthSessionResult
     */
    public static function start(string $authorizeUrl, string $callbackScheme, bool $ephemeral = false): Thenable
    {
        $invalid = self::invalidArgument($authorizeUrl, $callbackScheme);
        if ($invalid !== null) {
            return Promise::resolved(new AuthSessionResult(AuthSessionStatus::InvalidArguments, error: $invalid));
        }
        if (self::$open !== null) {
            return Promise::resolved(new AuthSessionResult(AuthSessionStatus::Unavailable, error: self::ERROR_IN_PROGRESS));
        }
        /** @var Promise<AuthSessionResult> $promise settle() resolves it with an AuthSessionResult only */
        $promise = new Promise();
        self::$open = $promise;
        try {
            NativeModules::call(
                self::MODULE,
                'start',
                ['url' => $authorizeUrl, 'callbackScheme' => $callbackScheme, 'ephemeral' => $ephemeral],
                static function (NativeModuleResult $result) use ($promise, $callbackScheme): void {
                    self::settle($promise, self::decode($result, $callbackScheme));
                },
                static function (NativeModuleException $failure) use ($promise): void {
                    self::settle($promise, new AuthSessionResult(AuthSessionStatus::Unavailable, error: self::ERROR_UNSUPPORTED));
                },
            );
        } catch (Throwable $error) {
            self::$open = null;

            throw $error;
        }

        return $promise;
    }

    /** The error code start() answers for these arguments, or null when they may go to the native module. */
    public static function invalidArgument(string $authorizeUrl, string $callbackScheme): ?string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]{0,63}$/', $callbackScheme) !== 1
            || in_array(strtolower($callbackScheme), self::REFUSED_SCHEMES, true)) {
            return self::ERROR_INVALID_SCHEME;
        }
        if (strlen($authorizeUrl) > self::MAX_URL_BYTES || preg_match('/[\x00-\x20\x7f]/', $authorizeUrl) === 1) {
            return self::ERROR_INVALID_URL;
        }
        $parts = parse_url($authorizeUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass'])) {
            return self::ERROR_INVALID_URL;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ($scheme === 'https' || ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, true))) {
            return null;
        }

        return self::ERROR_INVALID_URL;
    }

    /** @param Promise<AuthSessionResult> $promise */
    private static function settle(Promise $promise, AuthSessionResult $result): void
    {
        if (self::$open === $promise) {
            self::$open = null;
        }
        // A caller may have cancelled its Thenable; the native session still ran to its end.
        if ($promise->state() === PromiseState::Pending) {
            $promise->resolve($result);
        }
    }

    private static function decode(NativeModuleResult $result, string $callbackScheme): AuthSessionResult
    {
        try {
            $values = $result->values();
            $status = $values['status'] ?? null;
            $status = is_int($status) ? AuthSessionStatus::tryFrom($status) : null;
            $url = $values['url'] ?? null;
            $error = $values['error'] ?? null;
            if ($status === null || ($url !== null && !is_string($url)) || ($error !== null && !is_string($error))) {
                throw new InvalidArgumentException('Unknown auth session answer.');
            }
            if ($url !== null && strcasecmp((string) parse_url($url, PHP_URL_SCHEME), $callbackScheme) !== 0) {
                throw new InvalidArgumentException('The callback URL is not on the callback scheme.');
            }

            return new AuthSessionResult($status, $url, $error);
        } catch (InvalidArgumentException) {
            return new AuthSessionResult(AuthSessionStatus::Unavailable, error: self::ERROR_INVALID_RESPONSE);
        }
    }
}
