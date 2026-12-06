<?php

declare(strict_types=1);

namespace App\Shared;

/** The template may opt an anchor into these fixed rules. Authors cannot supply CSS rules. */
final class EmailCta
{
    public const CLASS_NAME = 'emailer-cta';
    private const CSS = 'a.'.self::CLASS_NAME.':hover{background-color:#4a218c!important;color:#fff!important}'
        .'a.'.self::CLASS_NAME.':focus-visible{outline:3px solid #4a218c!important;outline-offset:3px!important}';

    public static function cspSource(): string
    {
        return "'sha256-".base64_encode(hash('sha256', self::CSS, true))."'";
    }

    public static function styleElement(string $html): string
    {
        if (!str_contains($html, ' class="'.self::CLASS_NAME.'"')) {
            return '';
        }

        return '<style>'.self::CSS.'</style>';
    }
}
