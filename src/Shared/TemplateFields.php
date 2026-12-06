<?php

declare(strict_types=1);

namespace App\Shared;

final class TemplateFields
{
    /** @param array<string, string> $values */
    public static function render(string $content, array $values, bool $html): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_]+(?:\.[a-z_]+)?)\s*\}\}/', static function (array $match) use ($values, $html): string {
            if (!\array_key_exists($match[1], $values)) {
                return $match[0];
            }

            return $html ? htmlspecialchars($values[$match[1]], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') : $values[$match[1]];
        }, $content) ?? throw new \RuntimeException('Template rendering failed.');
    }
}
