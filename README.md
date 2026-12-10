<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.svg">
  <img src=".github/assets/banner-light.svg" width="880" alt="pam-native-auth-session: OAuth 2.0 and OpenID Connect sign-in from PHP in PAM Native, in the system's authentication browser.">
</picture>

**"Sign in with Google, GitHub or Microsoft" in your PAM Native app, the way the platforms recommend.**<br>
One PHP call opens the provider's page in the system's authentication browser and returns the callback URL: ASWebAuthenticationSession on iOS, Auth Tab on Android.

[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-native-auth-session?label=packagist&color=f53003)](https://packagist.org/packages/pushinbr/pam-native-auth-session)
[![Latest release](https://img.shields.io/github/v/release/push-in/pam-native-auth-session?label=release&color=e3a008)](https://github.com/push-in/pam-native-auth-session/releases/latest)
![PHP 8.5](https://img.shields.io/badge/php-8.5-777bb4)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-native-auth-session/ci.yml?branch=main&label=ci)](https://github.com/push-in/pam-native-auth-session/actions/workflows/ci.yml)
[![License](https://img.shields.io/github/license/push-in/pam-native-auth-session?color=1f6feb)](LICENSE)

[Install](#install) · [Quick example](#quick-example) · [Results](#results) · [Callback scheme](#callback-scheme) · [Platforms](#platform-support) · [Security](#security) · [Testing](#testing) · [Evaluated packages](#evaluated-packages)

</div>

<a id="install"></a>
## <picture><img src=".github/assets/icons/terminal.svg" width="22" height="22" alt=""></picture> Install

Inside a PAM Native project (core 1.55 or later):

```sh
pam composer require pushinbr/pam-native-auth-session
```

Declare the scheme the provider redirects to as one of the app's own URL schemes in `pam-native.json`, for each platform, then rebuild the app:

```json
{
    "android": { "deepLinks": [{ "scheme": "com.example.app" }] },
    "ios": { "urlSchemes": ["com.example.app"] }
}
```

New to PAM? `pam init my-app --template native` creates a project (see the [PAM Native overview](https://pamphp.com/native/overview/)).

<a id="quick-example"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> Quick example

An authorization code flow with PKCE (S256) and `state`. `Pkce` comes from [`pushinbr/pam-native-auth`](https://github.com/push-in/pam-native-auth); any RFC 7636 implementation works.

```php
use Pam\AuthSession\AuthSession;
use Pam\AuthSession\AuthSessionResult;
use Pam\AuthSession\AuthSessionStatus;
use Pam\AuthSession\AuthorizationResponseException;
use Pam\Native\Auth\Pkce;

$pkce = Pkce::generate();
$state = bin2hex(random_bytes(16));
$url = 'https://accounts.example.com/authorize?'.http_build_query([
    'response_type' => 'code',
    'client_id' => 'your-client-id',
    'redirect_uri' => 'com.example.app:/oauth',
    'scope' => 'openid email',
    'code_challenge' => $pkce->challenge,
    'code_challenge_method' => 'S256',
    'state' => $state,
]);

AuthSession::start($url, callbackScheme: 'com.example.app')->then(
    function (AuthSessionResult $session) use ($pkce, $state): void {
        if ($session->status !== AuthSessionStatus::Completed) {
            return; // Cancelled: stay on the sign-in screen. Unavailable: see $session->error.
        }
        try {
            $code = $session->authorizationCode($state);
        } catch (AuthorizationResponseException $refused) {
            return; // access_denied, a forged state or no code.
        }
        // Send $code and $pkce->verifier to your server, which exchanges them for tokens.
    },
);
```

The plugin opens the page and returns the callback URL, nothing more: it keeps no URL, code or token, and logs none. Exchange the code on your server (with [`league/oauth2-client`](https://github.com/thephpleague/oauth2-client) or your framework's OAuth client) so the client secret, if the provider needs one, never ships in the app.

<a id="results"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> Results

`AuthSession::start()` returns a `Thenable` that always fulfills with an `AuthSessionResult`, never an exception.

| `status` | `url` | `error` | When |
| --- | --- | --- | --- |
| `Completed` | the callback URL, as received | null | The provider redirected to the callback scheme |
| `Cancelled` | null | null | The person closed the page: Cancel on iOS, back or close on Android |
| `Unavailable` | null | `sessionInProgress` | Another session is open. One at a time |
| | | `noBrowser` | Android: no installed browser offers Custom Tabs |
| | | `noScreen` | No foreground activity or window to show the page over |
| | | `unsupported` | The app was built without this plugin |
| | | `unexpectedError`, `invalidResponse` | The system session failed in a way the plugin does not map |
| `InvalidArguments` | null | `invalidUrl` | The authorization URL is not `https` (plain `http` only on `localhost`, `127.0.0.1`, `[::1]` and the Android emulator's `10.0.2.2`) |
| | | `invalidScheme` | The callback scheme is not one of the app's own (see below) |

`$ephemeral = true` asks for a session that shares no cookies with the browser, so the person signs in again: `prefersEphemeralWebBrowserSession` on iOS, and ephemeral browsing on Android where the browser supports it (Chrome 136 and later). Elsewhere on Android the page shares the browser's cookies.

<a id="callback-scheme"></a>
## <picture><img src=".github/assets/icons/shield.svg" width="22" height="22" alt=""></picture> Callback scheme

The session ends only on one of the app's own URL schemes, `android.deepLinks` and `ios.urlSchemes` in `pam-native.json`:

- `http`, `https`, `file`, `content`, `javascript`, `data`, `blob`, `about`, `intent`, `tel`, `sms`, `mailto`, `geo` and `market` are refused everywhere, before anything opens;
- iOS: the scheme must be in the app's `CFBundleURLTypes` (PAM Native writes `ios.urlSchemes` there), without the development diagnostics scheme;
- Android: the callback must resolve to one of the app's own activities. The plugin asks the package manager about the request's `redirect_uri` when it is on the callback scheme (so a deep link with a `host` or `pathPrefix` matches), and about `<scheme>://callback` otherwise.

Prefer a reverse-DNS scheme (`com.example.app`), as [RFC 8252](https://www.rfc-editor.org/rfc/rfc8252#section-7.1) recommends. The Auth Tab and ASWebAuthenticationSession hand the redirect straight back to the app that opened them, whoever else claims the scheme.

On Android without Auth Tab (the Custom Tabs fallback), the redirect is an ordinary deep link. Any app on the device can send one to your scheme while the session is open, and an app that registers the same scheme can receive the real redirect, code included ([RFC 8252 §8.1](https://www.rfc-editor.org/rfc/rfc8252#section-8.1)). The plugin ends the session on the first deep link it gets, so:

- your authorization server **must** require PKCE for this client, so an intercepted code is useless without the verifier, which never leaves the app;
- read the result only through `authorizationCode($state)`, never from `$result->url`: it drops a redirect, `error` redirects included, whose `state` is not the one the app sent.

`Linking` listeners and deep link routes also see that deep link. Keep the callback path (`/oauth`) out of your routes.

<a id="platform-support"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> Platform support

| Platform | How | Requirement |
| --- | --- | --- |
| iOS 15+ | `ASWebAuthenticationSession`, over the app's key window | The AuthenticationServices framework, linked by the plugin |
| Android 8+ (API 26) | Auth Tab (`androidx.browser` 1.10.0): the redirect comes back as an activity result | A browser with Auth Tab, such as Chrome 137+ |
| | Custom Tabs: the redirect comes back as the app's deep link; closing the tab is `Cancelled` | Any browser with Custom Tabs |

Android adds no permission. The plugin's manifest declares a `<queries>` entry for the Custom Tabs service, so Android 11+ lets it find the browsers that offer it. If Android ends the app's process while the page is open, the session's result is lost and the person starts again.

<a id="security"></a>
## <picture><img src=".github/assets/icons/shield.svg" width="22" height="22" alt=""></picture> Security

- Always send PKCE (S256) and a random `state`, and check the state with `authorizationCode()`, which compares it in constant time. On Android's Custom Tabs fallback, PKCE is what keeps an intercepted code useless (see [Callback scheme](#callback-scheme)): require it on the server.
- Treat the callback URL as untrusted input, and never read `$result->url` yourself. `authorizationCode()` reads `code`, `state` and `error` from the query, or from the fragment with `response_mode=fragment`, and keeps the first of a repeated parameter. It checks the state before anything else, so an `error` redirect without the app's state is `stateMismatch`, and keeps only printable ASCII (at most 200 characters) of the provider's `error` and `error_description`.
- Never put a client secret in the app. Public clients use PKCE; confidential exchanges happen on your server.

<a id="testing"></a>
## <picture><img src=".github/assets/icons/flask.svg" width="22" height="22" alt=""></picture> Testing

```sh
composer install
composer verify                # PHPStan (level 9) and the PHP contract tests
vendor/pushinbr/pam-native/android/gradlew -p android assembleDebug testDebugUnitTest lintDebug
swiftc ios/Sources/AuthSessionAnswer.swift tests/ios-contracts/main.swift -o contracts && ./contracts
```

The PHP tests drive `AuthSession` through `pam-native-testing`'s fake transport: argument rules, the wire contract, one session at a time, and the state and code checks. The Android JVM tests and the Swift contract tests cover the callback scheme and authorization URL rules and the mapping of the system's answers on each platform.

<a id="evaluated-packages"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Evaluated packages

| Package | Version and date | License | Used? |
| --- | --- | --- | --- |
| [`androidx.browser:browser`](https://developer.android.com/jetpack/androidx/releases/browser) | 1.10.0, 2026-03-25 (Google Maven) | Apache-2.0 | **Yes**, the official Auth Tab and Custom Tabs API. It pulls AndroidX core 1.10.0 and annotation; Gradle resolves it in the app's build, and this repository does not redistribute it |
| [AuthenticationServices](https://developer.apple.com/documentation/authenticationservices/aswebauthenticationsession) | iOS 12.0+ | Apple SDK | **Yes**, Apple's system framework; nothing to download |
| [AppAuth for Android and iOS](https://github.com/openid) | Android 0.11.1, 2021-12 | Apache-2.0 | No: no Android release in four years, and it also does the token exchange, which belongs on the app's server. The plugin only needs the system session |
| [`nativephp/mobile-browser`](https://packagist.org/packages/nativephp/mobile-browser) | 1.2.1, 2026-10-22 | MIT | No: a plugin for the NativePHP Mobile runtime (`require nativephp/mobile`), which PAM Native does not run |
| [`league/oauth2-client`](https://packagist.org/packages/league/oauth2-client) | 2.10.0, 2026-11-20 | MIT | Not a dependency: recommended above for the code exchange on the server |
| [`d4h/pkce`](https://packagist.org/packages/d4h/pkce) | 47k downloads | MIT | No: `pushinbr/pam-native-auth` already generates PKCE pairs |

Packagist searches for "oauth pkce", "authentication session native" and "nativephp browser" found no package that opens the system's authentication session from PHP outside NativePHP, so this plugin is a thin adapter over the two platform APIs.

<a id="docs"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Docs

- [ASWebAuthenticationSession](https://developer.apple.com/documentation/authenticationservices/aswebauthenticationsession)
- [Auth Tab](https://developer.chrome.com/docs/android/custom-tabs/guide-auth-tab)
- [RFC 8252, OAuth 2.0 for Native Apps](https://www.rfc-editor.org/rfc/rfc8252)
- [PAM Native overview](https://pamphp.com/native/overview/)
- [Changelog](CHANGELOG.md)
- [Report an issue](https://github.com/push-in/pam-native-auth-session/issues)
<a id="pam-ecosystem"></a>
## <picture><img src=".github/assets/icons/plug.svg" width="22" height="22" alt=""></picture> Part of the PAM ecosystem

<p align="center"><picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pam-wordmark-dark.svg">
  <img src=".github/assets/pam-wordmark-light.svg" height="56" alt="PAM">
</picture></p>

PAM runs PHP natively on servers, desktops and phones. This repository is one piece of it.

| [**PAM**](https://github.com/push-in/pam) | [**PAM Desktop**](https://github.com/push-in/pam-desktop) | [**PAM Native**](https://github.com/push-in/pam-native) | [**Ecosystem**](https://github.com/push-in/pam#ecosystem) |
| --- | --- | --- | --- |
| the runtime and CLI | native desktop apps in PHP | native Android and iOS apps in PHP | every official package and plugin |

<sub>Docs: [pamphp.com](https://pamphp.com/introduction/) · [Issues](https://github.com/push-in/pam-native-auth-session/issues)</sub>

<p align="center"><sub><a href="LICENSE">Apache License 2.0</a> · Made in Brazil by Pushin</sub></p>
