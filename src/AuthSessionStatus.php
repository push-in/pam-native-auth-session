<?php

declare(strict_types=1);

namespace Pam\AuthSession;

/** How an authentication session ended. Values are the wire contract in pam-native.idl.json. */
enum AuthSessionStatus: int
{
    /** The provider redirected to the callback scheme: the result carries the full URL. */
    case Completed = 1;

    /** The person closed the screen (Android back or close, iOS Cancel) before the redirect. */
    case Cancelled = 2;

    /** The session could not start: no compatible browser, no screen, one already open, or no native module. */
    case Unavailable = 3;

    /** The arguments were refused before anything opened (see the result's error). */
    case InvalidArguments = 4;
}
