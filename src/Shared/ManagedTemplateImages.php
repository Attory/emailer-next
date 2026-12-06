<?php

declare(strict_types=1);

namespace App\Shared;

final class ManagedTemplateImages
{
    public const DIRECTORY = '/template-assets/';
    private const PATH = '~^/template-assets/[a-f0-9]{48}\.(?:jpg|png|webp)$~D';

    public static function isManagedPath(string $path): bool
    {
        return 1 === preg_match(self::PATH, $path);
    }

    public static function origin(string $canonicalUri): ?string
    {
        $parts = parse_url($canonicalUri);
        if (false === filter_var($canonicalUri, FILTER_VALIDATE_URL) || false === $parts
            || 'https' !== ($parts['scheme'] ?? null) || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !\in_array($parts['path'] ?? '', ['', '/'], true)
            || 1 !== preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])\z/i', $parts['host'])) {
            return null;
        }

        return 'https://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public static function cspSource(?string $origin): string
    {
        return null === $origin ? "'none'" : $origin.self::DIRECTORY;
    }

    /** @param callable(): string $origin */
    public static function absoluteUrls(string $html, callable $origin): string
    {
        // Match complete quoted attributes so text inside an alt/title is never rewritten.
        return preg_replace_callback('~<img\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*?>~i', static function (array $tag) use ($origin): string {
            return preg_replace_callback('~(\s+)([a-zA-Z][\w:-]*)(\s*=\s*)(["\'])(.*?)\4~s', static function (array $attribute) use ($origin): string {
                if ('src' !== strtolower($attribute[2]) || !self::isManagedPath($attribute[5])) {
                    return $attribute[0];
                }

                return $attribute[1].$attribute[2].$attribute[3].$attribute[4].$origin().$attribute[5].$attribute[4];
            }, $tag[0]) ?? throw new \RuntimeException('Template image attributes are invalid.');
        }, $html) ?? throw new \RuntimeException('Template image markup is invalid.');
    }
}
