<?php

declare(strict_types=1);

namespace App\Module\Templates\Application;

use App\Shared\EmailCta;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/** Retain only bounded static formatting, with no external resources or arbitrary tokens. */
final class EmailPresentation implements AttributeSanitizerInterface
{
    public const STYLE_ELEMENTS = ['table', 'tr', 'td', 'th', 'a', 'p', 'div', 'h1', 'h2', 'h3', 'span', 'strong', 'img'];

    private const LENGTH = '(?:0|[0-9]{1,3}(?:\.[0-9]{1,2})?(?:px|em|rem|%))';
    private const AUTO_LENGTH = '(?:auto|'.self::LENGTH.')';
    private const COLOR = '#(?:[0-9a-f]{3}|[0-9a-f]{6})';

    public function getSupportedElements(): ?array
    {
        return null;
    }

    /** @return list<string> */
    public function getSupportedAttributes(): array
    {
        return ['style', 'bgcolor', 'align', 'valign', 'width', 'height', 'cellpadding', 'cellspacing', 'border', 'role', 'class'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ('class' === $attribute) {
            return 'a' === $element && EmailCta::CLASS_NAME === trim($value) ? EmailCta::CLASS_NAME : null;
        }

        if ('style' === $attribute) {
            $safe = [];
            foreach (self::declarations($value) as $declaration) {
                if (null !== $declaration['safe']) {
                    $safe[] = $declaration['safe'];
                }
            }

            return [] === $safe ? null : implode('; ', $safe).';';
        }

        return self::attribute($attribute, $value);
    }

    public static function attribute(string $attribute, string $value): ?string
    {
        if ('bgcolor' === $attribute) {
            return EmailColors::hex(trim($value));
        }
        $pattern = match ($attribute) {
            'align' => 'left|right|center',
            'valign' => 'top|middle|bottom',
            'role' => 'presentation',
            'width', 'height' => '[0-9]{1,4}%?',
            'border', 'cellpadding', 'cellspacing' => '[0-9]{1,2}',
            default => null,
        };

        return null !== $pattern && 1 === preg_match('~^(?:'.$pattern.')$~iD', $value) ? $value : null;
    }

    /** @return iterable<array{property: string, safe: ?string, changed: bool}> */
    public static function declarations(string $style): iterable
    {
        foreach (explode(';', $style) as $source) {
            $source = trim($source);
            if ('' === $source) {
                continue;
            }
            $parts = explode(':', $source, 2);
            $name = trim($parts[0]);
            $property = strtolower($name);
            $value = trim($parts[1] ?? '');
            $normal = match ($property) {
                'background', 'background-color', 'color' => EmailColors::hex($value),
                default => self::value($property, $value),
            };
            $safeProperty = 'background' === $property ? 'background-color' : $property;
            // Keep all accepted declarations in authored order, including fallbacks and overrides.
            yield [
                'property' => 1 === preg_match('/\A[a-z-]{1,48}\z/', $property) ? $property : '',
                'safe' => null === $normal ? null : $safeProperty.':'.$normal,
                'changed' => null !== $normal && ($safeProperty !== $name || $normal !== (preg_replace('/\s+/', ' ', $value) ?? $value)),
            ];
        }
    }

    private static function value(string $property, string $value): ?string
    {
        $pattern = match ($property) {
            'padding' => self::LENGTH.'(?:\s+'.self::LENGTH.'){0,3}',
            'margin' => self::AUTO_LENGTH.'(?:\s+'.self::AUTO_LENGTH.'){0,3}',
            'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-radius' => self::LENGTH,
            'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'width', 'height' => self::AUTO_LENGTH,
            'max-width' => self::LENGTH,
            'line-height' => '(?:1[0-9]|[2-9][0-9])px|(?:[1-3](?:\.[0-9]{1,2})?|4(?:\.0{1,2})?)',
            'font-size' => '(?:1[0-9]|[2-9][0-9])px',
            'border', 'border-left', 'border-top' => '0|[0-9]{1,2}px +solid +'.self::COLOR,
            'border-collapse' => 'collapse|separate',
            'font-weight' => '[1-9]00|bold|normal',
            'letter-spacing' => '-?0\.[0-9]{1,2}em',
            'font-family' => "(?:'[A-Za-z ]{1,32}'|[A-Za-z-]{1,32})(?: *, *(?:'[A-Za-z ]{1,32}'|[A-Za-z-]{1,32})){0,10}",
            'text-align' => 'center|left|right',
            'vertical-align' => 'middle|top|bottom|baseline',
            'text-decoration' => 'none|underline',
            'display' => 'block|inline-block|inline',
            default => null,
        };

        return null !== $pattern && 1 === preg_match('~^(?:'.$pattern.')$~iD', $value) ? (preg_replace('/\s+/', ' ', $value) ?? $value) : null;
    }
}
