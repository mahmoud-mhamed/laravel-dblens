<?php

namespace MahmoudMhamed\DbLens\Support;

/** The signed-in user, as DbLens needs it for its own records. */
final class CurrentUser
{
    /** Stable and safe in a file name. Everyone without a login shares one. */
    public static function key(): string
    {
        $user = auth()->user();

        return $user ? sha1($user::class . '|' . $user->getAuthIdentifier()) : 'guest';
    }

    public static function label(): ?string
    {
        $user = auth()->user();
        if (! $user) return null;

        return (string) (data_get($user, 'name') ?: data_get($user, 'email') ?: '#' . $user->getAuthIdentifier());
    }
}
