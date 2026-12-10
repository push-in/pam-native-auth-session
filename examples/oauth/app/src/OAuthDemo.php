<?php

declare(strict_types=1);

namespace App;

use Pam\AuthSession\AuthorizationResponseException;
use Pam\AuthSession\AuthSession;
use Pam\AuthSession\AuthSessionResult;
use Pam\AuthSession\AuthSessionStatus;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Http\Http;
use Pam\Native\Http\HttpResponse;
use Pam\Native\Style;
use Pam\Native\UI\Button;
use Pam\Native\UI\Column;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;

/**
 * Signs in against the local OAuth server in ../idp with PKCE (S256) and state.
 * The status line (testId "status") is what the device tests read.
 */
final class OAuthDemo extends Component
{
    private const string CLIENT_ID = 'pam-auth-session-example';
    private const string SCHEME = 'dev.pam.examples.oauth';
    private const string REDIRECT_URI = self::SCHEME.':/oauth';

    private string $status = 'Signed out';

    public function render(): Element
    {
        return Screen::make(
            SafeAreaView::make(
                Column::make(
                    Text::make('OAuth Demo')->style(new Style(fontSize: 22, fontWeight: 700)),
                    Button::make('Sign in')->testId('signIn')->onPress(fn () => $this->signIn(false)),
                    Button::make('Sign in again (ephemeral)')->testId('signInEphemeral')->onPress(fn () => $this->signIn(true)),
                    Button::make('Use another app\'s scheme')->testId('foreignScheme')->onPress($this->foreignScheme(...)),
                    Text::make($this->status)->testId('status'),
                )->style(new Style(padding: 24, gap: 16)),
            ),
        );
    }

    private function signIn(bool $ephemeral): void
    {
        $verifier = self::base64url(random_bytes(48));
        $state = self::base64url(random_bytes(16));
        $url = self::idp().'/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => self::base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'state' => $state,
        ], encoding_type: PHP_QUERY_RFC3986);
        $this->status = 'Waiting for the provider';

        AuthSession::start($url, self::SCHEME, $ephemeral)->then(
            function (AuthSessionResult $session) use ($verifier, $state): void {
                if ($session->status !== AuthSessionStatus::Completed) {
                    $this->status = $session->status->name.($session->error === null ? '' : ' '.$session->error);

                    return;
                }
                try {
                    $code = $session->authorizationCode($state);
                } catch (AuthorizationResponseException $refused) {
                    $this->status = 'Refused '.$refused->reason.($refused->providerError === null ? '' : ' '.$refused->providerError);

                    return;
                }
                $this->exchange($code, $verifier);
            },
        );
    }

    /** A public client's token request: the PKCE verifier proves this app started the flow. */
    private function exchange(string $code, string $verifier): void
    {
        $this->status = 'Exchanging the code';
        Http::post(
            self::idp().'/token',
            function (HttpResponse $response): void {
                $body = json_decode($response->body, true);
                $this->status = $response->statusCode === 200 && is_array($body) && is_string($body['account'] ?? null)
                    ? 'Signed in as '.$body['account']
                    : 'Token request failed '.$response->statusCode;
            },
            ['content-type' => 'application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => self::REDIRECT_URI,
                'client_id' => self::CLIENT_ID,
                'code_verifier' => $verifier,
            ], encoding_type: PHP_QUERY_RFC3986),
        );
    }

    private function foreignScheme(): void
    {
        AuthSession::start(self::idp().'/authorize', 'com.example.otherapp')->then(function (AuthSessionResult $session): void {
            $this->status = $session->status->name.' '.$session->error;
        });
    }

    /** The local OAuth server: the computer running the simulator, or the emulator's alias for it. */
    private static function idp(): string
    {
        return PHP_OS_FAMILY === 'Darwin' ? 'http://127.0.0.1:8765' : 'http://10.0.2.2:8765';
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
