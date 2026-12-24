<?php

namespace App\Support;

use App\Models\User;

/**
 * Several admins can run the panel. One of them is the main admin (owner): nobody can take
 * their rights away or suspend them, and only they can remove or suspend other admins.
 * The owner is the `admin.owner` setting, or else the first admin account.
 */
class Admins
{
    private static ?int $owner = null;

    public static function ownerId(): ?int
    {
        if (self::$owner !== null) {
            return self::$owner ?: null;
        }

        $id = (int) Settings::get('admin.owner');
        if ($id <= 0 || ! User::whereKey($id)->where('role', 'admin')->exists()) {
            $id = (int) User::where('role', 'admin')->orderBy('id')->value('id');
        }

        self::$owner = $id;

        return $id ?: null;
    }

    public static function isOwner(?User $user): bool
    {
        return $user !== null && $user->isAdmin() && $user->id === self::ownerId();
    }

    public static function setOwner(User $user): void
    {
        Settings::save(['admin.owner' => (string) $user->id]);
        self::forget();
    }

    public static function forget(): void
    {
        self::$owner = null;
    }

    /** Why $actor may not remove admin rights from, or suspend, $target. Null when allowed. */
    public static function blockReason(User $actor, User $target): ?string
    {
        return match (true) {
            $actor->is($target) => 'You cannot change your own account here.',
            self::isOwner($target) => 'The main admin cannot be removed or suspended.',
            $target->isAdmin() && ! self::isOwner($actor) => 'Only the main admin can remove or suspend other admins.',
            default => null,
        };
    }
}
