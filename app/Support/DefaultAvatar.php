<?php

namespace App\Support;

class DefaultAvatar
{
    public static function url(?string $role, ?string $gender): string
    {
        return asset(self::path($role, $gender));
    }

    public static function path(?string $role, ?string $gender): string
    {
        $gender = strtolower(trim($gender ?? ''));
        $portrait = 'neutral';
        if (in_array($role, ['parent', 'student', 'teacher'], true)) {
            $variant = $gender === 'female' ? 'female' : 'male';
            $portrait = "$role-$variant";
        }

        return "images/default-avatars/$portrait.jpg";
    }
}
