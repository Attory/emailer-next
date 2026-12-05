<?php

declare(strict_types=1);

namespace App\Shared;

final class RecipientGreeting
{
    public static function english(string $firstName): string
    {
        $name = trim($firstName);

        return '' === $name ? 'Hello!' : 'Hello, '.$name.'!';
    }
}
