<?php

declare(strict_types=1);

namespace Pam\AuthSession;

use InvalidArgumentException;

/**
 * The end of one authentication session. Completed carries the callback URL the
 * provider redirected to, exactly as received; every other status carries an error
 * code instead (AuthSession::ERROR_* or, for Cancelled, none).
 */
final readonly class AuthSessionResult
{
    public function __construct(
        public AuthSessionStatus $status,
        public ?string $url = null,
        public ?string $error = null,
    ) {
        if (($status === AuthSessionStatus::Completed) !== ($url !== null)) {
            throw new InvalidArgumentException('Only a Completed session carries a URL, and it always does.');
        }
        $needsError = $status === AuthSessionStatus::Unavailable || $status === AuthSessionStatus::InvalidArguments;
        if ($needsError !== ($error !== null)) {
            throw new InvalidArgumentException('Unavailable and InvalidArguments carry an error code; the other statuses do not.');
        }
        if ($error !== null && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $error) !== 1) {
            throw new InvalidArgumentException('An error code is an identifier.');
        }
    }

    public function completed(): bool
    {
        return $this->status === AuthSessionStatus::Completed;
    }

    /**
     * The authorization code of an OAuth 2.0 / OpenID Connect redirect, after checking
     * that its `state` is the one the app sent. The parameters are read from the query,
     * or from the fragment when the query has none (`response_mode=fragment`).
     *
     * Exchange the code for tokens on your server (or in PHP) with the PKCE verifier;
     * the code alone is useless without it.
     *
     * @throws AuthorizationResponseException when the session did not complete, the
     *         state does not match (also on an `error` redirect), the provider answered
     *         with an `error`, or there is no code
     */
    public function authorizationCode(string $expectedState): string
    {
        if ($this->url === null) {
            throw new AuthorizationResponseException(AuthorizationResponseException::NOT_COMPLETED, 'The session ended without a callback URL ('.$this->status->name.').');
        }
        if ($expectedState === '') {
            throw new InvalidArgumentException('Pass the state the authorization request carried.');
        }
        $parameters = self::parameters($this->url);
        // The state comes first, for errors too (RFC 6749 §4.1.2.1 returns it with them):
        // a redirect another app sent without it is not the provider's answer.
        $state = $parameters['state'] ?? '';
        if (!hash_equals($expectedState, $state)) {
            throw new AuthorizationResponseException(AuthorizationResponseException::STATE_MISMATCH, 'The callback state is not the one this app sent.');
        }
        if (isset($parameters['error'])) {
            throw AuthorizationResponseException::fromProvider($parameters['error'], $parameters['error_description'] ?? null);
        }
        $code = $parameters['code'] ?? '';
        if ($code === '') {
            throw new AuthorizationResponseException(AuthorizationResponseException::NO_CODE, 'The callback carries no authorization code.');
        }

        return $code;
    }

    /** @return array<string, string> */
    private static function parameters(string $url): array
    {
        $parts = parse_url($url);
        $query = is_array($parts) ? ($parts['query'] ?? '') : '';
        if ($query === '' && is_array($parts)) {
            $query = $parts['fragment'] ?? '';
        }
        $parameters = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = rawurldecode(str_replace('+', ' ', $name));
            // A repeated parameter is ambiguous: keep the first, as OAuth requires them unique.
            $parameters[$name] ??= rawurldecode(str_replace('+', ' ', $value));
        }

        return $parameters;
    }
}
