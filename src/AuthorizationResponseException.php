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

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?string $providerError = null,
        public readonly ?string $providerDescription = null,
    ) {
        parent::__construct($message);
    }

    public static function fromProvider(string $error, ?string $description): self
    {
        return new self(
            self::PROVIDER_ERROR,
            'The provider answered with error '.$error.($description === null ? '.' : ': '.$description),
            $error,
            $description,
        );
    }
}
