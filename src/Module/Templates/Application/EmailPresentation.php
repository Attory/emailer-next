<?php

declare(strict_types=1);

namespace App\Module\Templates\Application;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/** Retain only static letter formatting, with no CSS functions, URLs or arbitrary tokens. */
final class EmailPresentation implements AttributeSanitizerInterface
{
    private const LENGTH = '(?:0|[0-9]{1,3}(?:\.[0-9]{1,2})?(?:px|em|%))';
    private const COLOR = '#(?:[0-9a-f]{3}|[0-9a-f]{6})';

    public function getSupportedElements(): ?array
    {
        return null;
    }

    /** @return list<string> */
    public function getSupportedAttributes(): array
    {
        return ['style', 'bgcolor', 'align', 'valign', 'width', 'height', 'cellpadding', 'cellspacing', 'border', 'role'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ('style' === $attribute) {
            $safe = [];
            foreach (explode(';', $value) as $declaration) {
                $parts = explode(':', $declaration, 2);
                if (2 !== \count($parts)) {
                    continue;
                }
                [$property, $setting] = array_map('trim', $parts);
                $pattern = match ($property) {
                    'background-color', 'color' => self::COLOR,
                    'padding', 'margin' => self::LENGTH.'(?: +'.self::LENGTH.'){0,3}',
                    'padding-top', 'padding-left', 'margin-right', 'border-radius' => self::LENGTH,
                    'line-height', 'font-size' => '(?:1[0-9]|[2-9][0-9])px',
                    'width', 'max-width' => '[1-9][0-9]{0,2}(?:px|%)',
                    'height' => 'auto|'.self::LENGTH,
                    'border', 'border-left', 'border-top' => '0|[0-9]{1,2}px +solid +'.self::COLOR,
                    'font-weight' => '[1-9]00|bold|normal',
                    'letter-spacing' => '-?0\.[0-9]{1,2}em',
                    'font-family' => "(?:'[A-Za-z ]{1,32}'|[A-Za-z-]{1,32})(?: *, *(?:'[A-Za-z ]{1,32}'|[A-Za-z-]{1,32})){0,10}",
                    'text-align' => 'center|left|right',
                    'vertical-align' => 'middle|top|bottom|baseline',
                    'text-decoration' => 'none|underline',
                    'display' => 'block|inline-block|inline',
                    default => null,
                };
                if (null !== $pattern && 1 === preg_match('~^(?:'.$pattern.')$~iD', $setting)) {
                    $safe[$property] = $property.':'.$setting;
                }
            }

            return [] === $safe ? null : implode('; ', $safe).';';
        }

        $pattern = match ($attribute) {
            'bgcolor' => self::COLOR,
            'align' => 'left|right|center',
            'valign' => 'top|middle|bottom',
            'role' => 'presentation',
            'width', 'height' => '[0-9]{1,4}%?',
            'border', 'cellpadding', 'cellspacing' => '[0-9]{1,2}',
            default => null,
        };

        return null !== $pattern && 1 === preg_match('~^(?:'.$pattern.')$~iD', $value) ? $value : null;
    }
}
