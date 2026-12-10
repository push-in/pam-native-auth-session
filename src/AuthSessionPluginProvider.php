<?php

declare(strict_types=1);

namespace Pam\AuthSession;

use Pam\Native\Plugin\PluginProvider;

/** Nothing to register: the plugin is the `auth-session` native module and the AuthSession facade. */
final class AuthSessionPluginProvider implements PluginProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
    }
}
