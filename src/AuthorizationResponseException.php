<?php

declare(strict_types=1);

namespace Pam\AuthSession;

use RuntimeException;

/** A callback URL that does not carry a usable authorization code for this app. */
final class AuthorizationResponseException extends RuntimeException
{
    /** The session was cancelled or could not start, so there is no callback URL. */
    public const string NOT_COMPLETED = 'notCompleted';

    /** The `state` in the callback is not the one the app sent: drop the response. */
    public const string STATE_MISMATCH = 'stateMismatch';

    /** The callback has neither `code` nor `error`. */
    public const string NO_CODE = 'noCode';

    /** The provider refused (`error=access_denied`, ...): see $providerError. */
    public const string PROVIDER_ERROR = 'providerError';

    /** The longest `error` and `error_description` kept, in characters. */
    public const int PROVIDER_TEXT_LIMIT = 200;

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?string $providerError = null,
        public readonly ?string $providerDescription = null,
    ) {
        parent::__construct($message);
    }

    /**
     * The provider's `error` and `error_description` are text from a URL: they keep only
     * the printable ASCII that RFC 6749 allows there, cut to PROVIDER_TEXT_LIMIT, so they
     * cannot carry a line break or control characters into a log or the UI.
     */
    public static function fromProvider(string $error, ?string $description): self
    {
        $error = self::providerText($error);
        $description = $description === null ? null : self::providerText($description);

        return new self(
            self::PROVIDER_ERROR,
            'The provider answered with error '.$error.($description === null ? '.' : ': '.$description),
            $error,
            $description,
        );
    }

    private static function providerText(string $text): string
    {
        return substr((string) preg_replace('/[^\x20-\x7E]/', '', $text), 0, self::PROVIDER_TEXT_LIMIT);
    }
}
