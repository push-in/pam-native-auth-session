<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Pam\AuthSession\AuthorizationResponseException;
use Pam\AuthSession\AuthSession;
use Pam\AuthSession\AuthSessionPluginProvider;
use Pam\AuthSession\AuthSessionResult;
use Pam\AuthSession\AuthSessionStatus;
use Pam\Native\Async\PromiseState;
use Pam\Native\Async\Thenable;
use Pam\Native\ModuleResultStatus;
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\Modules\NativeModules;
use Pam\Native\Plugin\PluginProvider;
use Pam\Native\PluginKit\ManifestValidator;
use Pam\Native\Testing\DispatchMode;
use Pam\Native\Testing\FakeNativeModuleTransport;
use Pam\Native\Tooling\MobileRuntimeAudit;

final class Tally
{
    public static int $passed = 0;
    public static int $failed = 0;
}

function check(string $name, Closure $test): void
{
    try {
        $test();
        ++Tally::$passed;
    } catch (Throwable $error) {
        ++Tally::$failed;
        fwrite(STDERR, "FAIL {$name}: ".$error::class.': '.$error->getMessage()."\n");
    }
}

function same(mixed $expected, mixed $actual, string $what = 'value'): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($what.': expected '.var_export($expected, true).', got '.var_export($actual, true));
    }
}

function throws(string $class, Closure $test): void
{
    try {
        $test();
    } catch (Throwable $error) {
        if ($error instanceof $class) {
            return;
        }
        throw new RuntimeException("expected {$class}, got ".$error::class.': '.$error->getMessage(), 0, $error);
    }
    throw new RuntimeException("expected {$class}, nothing was thrown");
}

/** The fulfilled value of a settled Thenable; fails on a rejection or a pending promise. */
function answer(Thenable $promise): AuthSessionResult
{
    $value = null;
    $promise->then(
        static function (mixed $result) use (&$value): void {
            $value = $result;
        },
        static function (Throwable $error): never {
            throw new RuntimeException('the session rejected: '.$error->getMessage(), 0, $error);
        },
    );
    if (!$value instanceof AuthSessionResult) {
        throw new RuntimeException('the session did not fulfill with an AuthSessionResult (state '.$promise->state()->name.')');
    }

    return $value;
}

function fake(): FakeNativeModuleTransport
{
    $transport = new FakeNativeModuleTransport();
    NativeModules::useTransport($transport);

    return $transport;
}

const AUTHORIZE = 'https://id.example.com/authorize?response_type=code&client_id=app&redirect_uri=myapp%3A%2F%2Foauth&code_challenge=abc&code_challenge_method=S256&state=s1';

/** @param array<string, string|int|float|bool> $values */
function native(array $values, string $scheme = 'myapp'): AuthSessionResult
{
    $transport = fake();
    $transport->succeed(AuthSession::MODULE, 'start', $values);
    $result = answer(AuthSession::start(AUTHORIZE, $scheme));
    $transport->assertSatisfied();

    return $result;
}

/** @return array<string, string|int|float|bool> */
function sentPayload(FakeNativeModuleTransport $transport): array
{
    $call = $transport->lastCall() ?? throw new RuntimeException('no native call was made');

    $values = (new NativeModuleResult(ModuleResultStatus::Success, $call->payload))->values();
    ksort($values);

    return $values;
}

function completed(string $url): AuthSessionResult
{
    return new AuthSessionResult(AuthSessionStatus::Completed, $url);
}

/** The AuthorizationResponseException reason $test throws. */
function refusal(Closure $test): string
{
    try {
        $test();
    } catch (AuthorizationResponseException $error) {
        return $error->reason;
    }
    throw new RuntimeException('expected an AuthorizationResponseException, nothing was thrown');
}

check('a completed session returns the callback URL as received', static function (): void {
    $result = native(['status' => 1, 'url' => 'myapp://oauth?code=c0de&state=s1']);
    same(AuthSessionStatus::Completed, $result->status, 'status');
    same('myapp://oauth?code=c0de&state=s1', $result->url, 'url');
    same(null, $result->error, 'error');
    same(true, $result->completed(), 'completed()');
});

check('the scheme of the callback URL compares case-insensitively', static function (): void {
    same(AuthSessionStatus::Completed, native(['status' => 1, 'url' => 'MyApp://oauth?code=c'], 'myapp')->status);
});

check('closing the screen is Cancelled, without URL or error', static function (): void {
    $result = native(['status' => 2]);
    same(AuthSessionStatus::Cancelled, $result->status, 'status');
    same([null, null, false], [$result->url, $result->error, $result->completed()]);
});

check('the native errors arrive as Unavailable or InvalidArguments with their code', static function (): void {
    foreach ([[3, AuthSession::ERROR_NO_BROWSER], [3, AuthSession::ERROR_NO_SCREEN], [3, AuthSession::ERROR_IN_PROGRESS], [3, AuthSession::ERROR_UNEXPECTED], [4, AuthSession::ERROR_INVALID_SCHEME]] as [$status, $error]) {
        $result = native(['status' => $status, 'error' => $error]);
        same([AuthSessionStatus::from($status), $error], [$result->status, $result->error], $error);
    }
});

check('the request goes to the module as url, callbackScheme and ephemeral', static function (): void {
    $transport = fake();
    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 2]);
    answer(AuthSession::start(AUTHORIZE, 'myapp'));
    same(['callbackScheme' => 'myapp', 'ephemeral' => false, 'url' => AUTHORIZE], sentPayload($transport), 'default');

    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 2]);
    answer(AuthSession::start(AUTHORIZE, 'com.example.app', ephemeral: true));
    same(['callbackScheme' => 'com.example.app', 'ephemeral' => true, 'url' => AUTHORIZE], sentPayload($transport), 'ephemeral');
    $transport->assertSatisfied();
});

check('a callback scheme that is not an app scheme is InvalidArguments before any native call', static function (): void {
    $transport = fake();
    foreach (['https', 'HTTP', 'http', 'tel', 'file', 'javascript', 'data', 'intent', 'content', 'market', 'mailto', '', '1app', 'my app', 'myapp:', 'myapp://', 'my_app', str_repeat('a', 65)] as $scheme) {
        $result = answer(AuthSession::start(AUTHORIZE, $scheme));
        same([AuthSessionStatus::InvalidArguments, AuthSession::ERROR_INVALID_SCHEME], [$result->status, $result->error], var_export($scheme, true));
    }
    same([], $transport->calls(), 'native calls');
});

check('an authorization URL that is not https is InvalidArguments before any native call', static function (): void {
    $transport = fake();
    $invalid = [
        'http://id.example.com/authorize',
        'ftp://id.example.com/authorize',
        'javascript:alert(1)',
        'https:///authorize',
        'id.example.com/authorize',
        '',
        'https://user:secret@id.example.com/authorize',
        "https://id.example.com/authorize\n",
        'https://id.example.com/a b',
        'http://10.0.2.3/authorize',
        'http://192.168.0.10/authorize',
        'https://id.example.com/?'.str_repeat('a', 8_192),
    ];
    foreach ($invalid as $url) {
        $result = answer(AuthSession::start($url, 'myapp'));
        same([AuthSessionStatus::InvalidArguments, AuthSession::ERROR_INVALID_URL], [$result->status, $result->error], var_export(substr($url, 0, 60), true));
    }
    same([], $transport->calls(), 'native calls');
});

check('plain http is allowed only on loopback and the Android emulator host alias', static function (): void {
    foreach (['http://localhost:8080/authorize', 'http://127.0.0.1/authorize', 'http://[::1]:9000/authorize', 'http://10.0.2.2:8080/authorize', 'HTTPS://ID.EXAMPLE.COM/authorize'] as $url) {
        same(null, AuthSession::invalidArgument($url, 'myapp'), $url);
    }
});

check('a host without the native module answers unsupported', static function (): void {
    $transport = fake();
    $transport->fail(AuthSession::MODULE, 'start', 'Unknown native module auth-session');
    $result = answer(AuthSession::start(AUTHORIZE, 'myapp'));
    same([AuthSessionStatus::Unavailable, AuthSession::ERROR_UNSUPPORTED], [$result->status, $result->error]);
});

check('an answer outside the contract is invalidResponse', static function (): void {
    $broken = [
        'unknown status' => ['status' => 9],
        'missing status' => ['url' => 'myapp://oauth'],
        'text status' => ['status' => '1', 'url' => 'myapp://oauth'],
        'completed without url' => ['status' => 1],
        'url on another scheme' => ['status' => 1, 'url' => 'https://evil.example/?code=c'],
        'url without scheme' => ['status' => 1, 'url' => '/oauth?code=c'],
        'cancelled with url' => ['status' => 2, 'url' => 'myapp://oauth'],
        'cancelled with error' => ['status' => 2, 'error' => 'noScreen'],
        'unavailable without error' => ['status' => 3],
        'integer url' => ['status' => 1, 'url' => 7],
        'error with spaces' => ['status' => 3, 'error' => 'not an identifier'],
    ];
    foreach ($broken as $case => $values) {
        $result = native($values);
        same([AuthSessionStatus::Unavailable, AuthSession::ERROR_INVALID_RESPONSE], [$result->status, $result->error], $case);
    }
});

check('one session at a time: a second start while one is open is sessionInProgress', static function (): void {
    $transport = fake();
    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 1, 'url' => 'myapp://oauth?code=c'], DispatchMode::Deferred);
    $first = AuthSession::start(AUTHORIZE, 'myapp');
    $second = answer(AuthSession::start(AUTHORIZE, 'myapp'));
    same([AuthSessionStatus::Unavailable, AuthSession::ERROR_IN_PROGRESS], [$second->status, $second->error], 'second');
    $transport->assertCalled(AuthSession::MODULE, 'start', 1);
    same(PromiseState::Pending, $first->state(), 'first before the answer');

    $transport->flush();
    same(AuthSessionStatus::Completed, answer($first)->status, 'first');
});

check('after a cancelled session a second start works', static function (): void {
    $transport = fake();
    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 2]);
    same(AuthSessionStatus::Cancelled, answer(AuthSession::start(AUTHORIZE, 'myapp'))->status, 'first');
    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 1, 'url' => 'myapp://oauth?code=c&state=s1']);
    same('c', answer(AuthSession::start(AUTHORIZE, 'myapp'))->authorizationCode('s1'), 'second');
    $transport->assertCalled(AuthSession::MODULE, 'start', 2);
});

check('a Thenable cancelled by PHP keeps the session slot until the native session ends', static function (): void {
    $transport = fake();
    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 2], DispatchMode::Deferred);
    $left = AuthSession::start(AUTHORIZE, 'myapp');
    $left->cancel();
    same(AuthSession::ERROR_IN_PROGRESS, answer(AuthSession::start(AUTHORIZE, 'myapp'))->error, 'while the screen is still open');
    $transport->flush();
    same(PromiseState::Cancelled, $left->state(), 'cancelled');
    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 2]);
    same(AuthSessionStatus::Cancelled, answer(AuthSession::start(AUTHORIZE, 'myapp'))->status, 'next session');
});

check('a bridge that throws does not leave the session slot taken', static function (): void {
    $transport = fake();
    throws(LogicException::class, static fn (): Thenable => AuthSession::start(AUTHORIZE, 'myapp'));
    $transport->succeed(AuthSession::MODULE, 'start', ['status' => 2]);
    same(AuthSessionStatus::Cancelled, answer(AuthSession::start(AUTHORIZE, 'myapp'))->status, 'next session');
});

check('authorizationCode() returns the code when the state matches', static function (): void {
    same('SplxlOBeZQQYbYS6WxSbIA', completed('myapp://oauth?code=SplxlOBeZQQYbYS6WxSbIA&state=xyz')->authorizationCode('xyz'), 'query');
    same('a b/c', completed('myapp://oauth?state=xyz&code=a+b%2Fc')->authorizationCode('xyz'), 'form-encoded');
    same('c', completed('myapp://oauth#code=c&state=xyz')->authorizationCode('xyz'), 'fragment');
    same('c', completed('myapp:/oauth?code=c&state=xyz&iss=https%3A%2F%2Fid.example.com')->authorizationCode('xyz'), 'one slash and iss');
    same('gX7l-q_', completed('dev.pam.examples.oauth:/oauth?code=gX7l-q_&state=st1')->authorizationCode('st1'), 'reverse-DNS scheme');
    same('first', completed('myapp://oauth?code=first&code=second&state=xyz')->authorizationCode('xyz'), 'a repeated parameter keeps the first');
});

check('authorizationCode() refuses a wrong or missing state, a provider error and no code', static function (): void {
    same(AuthorizationResponseException::STATE_MISMATCH, refusal(static fn (): string => completed('myapp://oauth?code=c&state=other')->authorizationCode('xyz')), 'other state');
    same(AuthorizationResponseException::STATE_MISMATCH, refusal(static fn (): string => completed('myapp://oauth?code=c')->authorizationCode('xyz')), 'no state');
    same(AuthorizationResponseException::STATE_MISMATCH, refusal(static fn (): string => completed('myapp://oauth?code=c&state=xyz')->authorizationCode('xy')), 'prefix');
    same(AuthorizationResponseException::NO_CODE, refusal(static fn (): string => completed('myapp://oauth?state=xyz')->authorizationCode('xyz')), 'no code');
    same(AuthorizationResponseException::NO_CODE, refusal(static fn (): string => completed('myapp://oauth?state=xyz&code=')->authorizationCode('xyz')), 'empty code');
    same(AuthorizationResponseException::NOT_COMPLETED, refusal(static fn (): string => (new AuthSessionResult(AuthSessionStatus::Cancelled))->authorizationCode('xyz')), 'cancelled');
    throws(InvalidArgumentException::class, static fn (): string => completed('myapp://oauth?code=c&state=')->authorizationCode(''));

    try {
        completed('myapp://oauth?error=access_denied&error_description=The+user+said+no&state=xyz')->authorizationCode('xyz');
        throw new RuntimeException('a provider error was accepted');
    } catch (AuthorizationResponseException $error) {
        same([AuthorizationResponseException::PROVIDER_ERROR, 'access_denied', 'The user said no'], [$error->reason, $error->providerError, $error->providerDescription]);
    }

    // Another app can send the callback scheme an error first (Custom Tabs fallback): without
    // the state it is not the provider's answer, and its text never reaches the exception.
    same(AuthorizationResponseException::STATE_MISMATCH, refusal(static fn (): string => completed('myapp:/oauth?error=access_denied&error_description=Call%20support%20at%20%2B1-555')->authorizationCode('xyz')), 'error without state');
    same(AuthorizationResponseException::STATE_MISMATCH, refusal(static fn (): string => completed('myapp://oauth?error=access_denied&state=other')->authorizationCode('xyz')), 'error with another state');

    try {
        completed('myapp://oauth?state=xyz&error=server_error%0Aforged&error_description=line%0D%0Abreak%1B%5B31m'.str_repeat('a', 300))->authorizationCode('xyz');
        throw new RuntimeException('a provider error was accepted');
    } catch (AuthorizationResponseException $error) {
        same('server_errorforged', $error->providerError, 'error keeps printable ASCII');
        same('linebreak[31m'.str_repeat('a', AuthorizationResponseException::PROVIDER_TEXT_LIMIT - 13), $error->providerDescription, 'description keeps printable ASCII, cut');
        same(0, preg_match('/[^\x20-\x7E]/', $error->getMessage()), 'message has no control characters');
    }
});

check('a result keeps its status consistent', static function (): void {
    throws(InvalidArgumentException::class, static fn (): AuthSessionResult => new AuthSessionResult(AuthSessionStatus::Completed));
    throws(InvalidArgumentException::class, static fn (): AuthSessionResult => new AuthSessionResult(AuthSessionStatus::Cancelled, 'myapp://oauth'));
    throws(InvalidArgumentException::class, static fn (): AuthSessionResult => new AuthSessionResult(AuthSessionStatus::Cancelled, error: 'noScreen'));
    throws(InvalidArgumentException::class, static fn (): AuthSessionResult => new AuthSessionResult(AuthSessionStatus::Unavailable));
    throws(InvalidArgumentException::class, static fn (): AuthSessionResult => new AuthSessionResult(AuthSessionStatus::InvalidArguments));
    throws(InvalidArgumentException::class, static fn (): AuthSessionResult => new AuthSessionResult(AuthSessionStatus::Completed, 'myapp://oauth', 'noScreen'));
    same('noBrowser', (new AuthSessionResult(AuthSessionStatus::Unavailable, error: 'noBrowser'))->error, 'valid');
});

check('PHP types match the wire contract in pam-native.idl.json', static function (): void {
    $idl = json_decode((string) file_get_contents(dirname(__DIR__).'/pam-native.idl.json'), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($idl) || !is_array($idl['enums'] ?? null) || !is_array($idl['records'] ?? null)) {
        throw new RuntimeException('pam-native.idl.json has no enums or records');
    }
    $cases = array_combine(
        array_map(static fn (AuthSessionStatus $case): string => $case->name, AuthSessionStatus::cases()),
        array_map(static fn (AuthSessionStatus $case): int => $case->value, AuthSessionStatus::cases()),
    );
    same($idl['enums']['AuthSessionStatus'] ?? null, $cases, 'AuthSessionStatus');
    $request = $idl['records']['AuthSessionRequest'] ?? null;
    same(['url', 'callbackScheme', 'ephemeral'], is_array($request) ? array_keys($request) : null, 'AuthSessionRequest fields');
    $record = $idl['records']['AuthSessionResult'] ?? null;
    if (!is_array($record)) {
        throw new RuntimeException('pam-native.idl.json has no AuthSessionResult record');
    }
    $constructor = (new ReflectionClass(AuthSessionResult::class))->getConstructor() ?? throw new RuntimeException('no constructor');
    same(array_keys($record), array_map(static fn (ReflectionParameter $parameter): string => $parameter->name, $constructor->getParameters()), 'AuthSessionResult fields');
});

check('the plugin manifest is valid and names this provider', static function (): void {
    $root = dirname(__DIR__);
    $result = (new ManifestValidator())->validateFile($root.'/pam-native.plugin.json');
    if (!$result->passed()) {
        throw new RuntimeException('manifest: '.json_encode($result->diagnostics, JSON_THROW_ON_ERROR));
    }
    $manifest = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || !is_array($manifest['php'] ?? null) || !is_array($manifest['modules'] ?? null)) {
        throw new RuntimeException('manifest has no php provider or modules');
    }
    $provider = $manifest['php']['provider'] ?? null;
    same(AuthSessionPluginProvider::class, $provider, 'provider');
    same(true, is_string($provider) && is_a($provider, PluginProvider::class, true), 'the provider class loads and is a PluginProvider');
    $module = $manifest['modules'][0] ?? null;
    same(AuthSession::MODULE, is_array($module) ? ($module['name'] ?? null) : null, 'module name');
});

check('the error codes are the strings the native modules send', static function (): void {
    $root = dirname(__DIR__);
    $kotlin = (string) file_get_contents($root.'/android/src/main/kotlin/dev/pam/authsession/AuthSessionAnswer.kt');
    $swift = (string) file_get_contents($root.'/ios/Sources/AuthSessionAnswer.swift');
    foreach ([AuthSession::ERROR_INVALID_SCHEME, AuthSession::ERROR_INVALID_URL, AuthSession::ERROR_IN_PROGRESS, AuthSession::ERROR_NO_SCREEN, AuthSession::ERROR_UNEXPECTED] as $code) {
        same(true, str_contains($kotlin, '"'.$code.'"'), "Kotlin {$code}");
        same(true, str_contains($swift, '"'.$code.'"'), "Swift {$code}");
    }
    same(true, str_contains($kotlin, '"'.AuthSession::ERROR_NO_BROWSER.'"'), 'Kotlin noBrowser');
});

check('src runs on the PAM mobile PHP runtime (MobileRuntimeAudit)', static function (): void {
    same([], (new MobileRuntimeAudit())->auditDirectory(dirname(__DIR__).'/src'), 'findings');
});

NativeModules::useTransport(null);
fwrite(STDOUT, Tally::$passed.' passed, '.Tally::$failed." failed\n");
exit(Tally::$failed === 0 ? 0 : 1);
