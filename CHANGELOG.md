# Changelog

All notable changes to `pushinbr/pam-native-auth-session` are documented here.
The project follows [Semantic Versioning](https://semver.org/).

## Unreleased

### Changed

- `AuthSession::start()` returns `Thenable<AuthSessionResult>`, so PHPStan accepts `->then(function (AuthSessionResult $session) { ... })`, the README's example, and checks the callback's type. Requires PAM Native 1.58 (`composer.json` and `pam-native.plugin.json`), where `Thenable` became generic. PHPDoc only: no runtime change.

## 0.1.0 - 2026-12-10

### Added

- `AuthSession::start($authorizeUrl, $callbackScheme, $ephemeral)`: OAuth 2.0 and OpenID Connect sign-in in the system's authentication browser, ASWebAuthenticationSession on iOS and Auth Tab on Android, with Custom Tabs where the browser has no Auth Tab. It fulfills with an `AuthSessionResult`: `Completed` with the callback URL, `Cancelled`, `Unavailable` or `InvalidArguments`, never an exception.
- The callback scheme must be one of the app's own (`android.deepLinks` and `ios.urlSchemes` in pam-native.json): web and system schemes and other apps' schemes are refused before anything opens.
- `AuthSessionResult::authorizationCode($expectedState)` checks the `state` in constant time and returns the `code`, or throws `AuthorizationResponseException` for a wrong state, a provider `error` or no code. The state is checked first, so an `error` redirect without the app's state (which any app can send on Android's Custom Tabs fallback) is `stateMismatch`; the provider's `error` and `error_description` keep only printable ASCII, at most 200 characters (`PROVIDER_TEXT_LIMIT`).
