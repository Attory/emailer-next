<?php

declare(strict_types=1);

namespace App\Module\Templates\Application;

use App\Shared\EmailCta;
use App\Shared\ManagedTemplateImages;
use App\Shared\TemplateFields;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * @phpstan-type FormattingNotice array{kind: string, message: string}
 * @phpstan-type PreparedTemplate array{html: string, text: string, fields: list<string>, links: list<string>, formatting: list<FormattingNotice>}
 */
final readonly class TemplateContentPolicy
{
    public const FIELD_EXAMPLES = [
        'contact.first_name' => 'Alex (alias of recipient.first_name)',
        'contact.display_name' => 'Alex Example (alias of recipient.display_name)',
        'recipient.first_name' => 'Alex',
        'recipient.greeting' => 'Hello, Alex! (Hello! without a first name)',
        'recipient.display_name' => 'Alex Example',
        'campaign.name' => 'October news',
        'unsubscribe_url' => 'Unsubscribe link',
        'view_in_browser_url' => 'Read online link',
        'rsvp_url' => 'RSVP link (requires RSVP enabled)',
    ];
    private const URL_FIELDS = ['unsubscribe_url', 'view_in_browser_url', 'rsvp_url'];
    private const LAYOUT_ATTRIBUTES = [
        'bgcolor' => ['table', 'td', 'th'],
        'width' => ['table', 'td', 'th', 'img'],
        'height' => ['img'],
        'align' => ['table', 'td', 'th'],
        'valign' => ['td', 'th'],
        'cellpadding' => ['table'],
        'cellspacing' => ['table'],
        'border' => ['table'],
        'role' => ['table'],
    ];
    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('u')
            ->allowElement('h1')
            ->allowElement('h2')
            ->allowElement('h3')
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li')
            ->allowElement('blockquote')
            ->allowElement('div')
            ->allowElement('span')
            ->allowElement('table')
            ->allowElement('thead')
            ->allowElement('tbody')
            ->allowElement('tr')
            ->allowElement('th', ['colspan', 'rowspan'])
            ->allowElement('td', ['colspan', 'rowspan'])
            ->allowElement('a', ['href', 'title', 'class'])
            ->allowElement('img', ['src', 'alt', 'width', 'height'])
            ->allowAttribute('style', EmailPresentation::STYLE_ELEMENTS)
            ->withAttributeSanitizer(new EmailPresentation())
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->allowLinkSchemes(['https', 'mailto'])
            ->allowRelativeLinks(false)
            ->allowMediaSchemes([])
            ->allowRelativeMedias(true)
            ->forceHttpsUrls()
            ->withMaxInputLength(200_000);
        foreach (self::LAYOUT_ATTRIBUTES as $attribute => $elements) {
            $config = $config->allowAttribute($attribute, $elements);
        }
        $this->sanitizer = new HtmlSanitizer($config);
    }

    /** @return PreparedTemplate */
    public function prepare(string $subject, string $preheader, string $html, string $text): array
    {
        $this->headerText($subject, 200, false);
        $this->headerText($preheader, 200, true);
        if ('' === trim($html) || 200_000 < \strlen($html) || str_contains($html, '<?') || str_contains($html, '{%') || str_contains($html, '{#')) {
            throw new \InvalidArgumentException('Template HTML is invalid.');
        }
        $fields = array_values(array_unique([...$this->fields($subject, 'Subject'), ...$this->fields($preheader, 'Preheader'), ...$this->fields($html, 'HTML'), ...$this->fields($text, 'Plain text')]));
        // Preserve original source offsets while masking the permitted whole-link tokens.
        $contexts = $html;
        foreach (self::URL_FIELDS as $field) {
            preg_match_all('/href\s*=\s*(["\'])\s*(\{\{\s*'.preg_quote($field, '/').'\s*\}\})\s*\1/i', $html, $valid, PREG_OFFSET_CAPTURE);
            foreach ($valid[2] as [$placeholder, $offset]) {
                $contexts = substr_replace($contexts, str_repeat(' ', \strlen($placeholder)), $offset, \strlen($placeholder));
            }
            if (1 === preg_match('/\{\{\s*'.preg_quote($field, '/').'\s*\}\}/', $contexts, $invalid, PREG_OFFSET_CAPTURE)) {
                throw new TemplateMergeException($invalid[0][0], 'HTML', $html, $invalid[0][1], 'Use this URL placeholder as the complete href of a link, for example <a href="{{ '.$field.' }}">Open link</a>.');
            }
        }
        if (1 === preg_match('/<[^>]*(\{\{[^{}]*\}\})/', $contexts, $invalid, PREG_OFFSET_CAPTURE)) {
            throw new TemplateMergeException($invalid[1][0], 'HTML', $html, $invalid[1][1], 'Move this text placeholder outside the HTML tag, for example <p>Hello {{ recipient.first_name }}</p>. Only URL placeholders may be complete link addresses.');
        }
        $protected = $html;
        foreach (self::URL_FIELDS as $field) {
            $protected = preg_replace('/href\s*=\s*(["\'])\s*\{\{\s*'.preg_quote($field, '/').'\s*\}\}\s*\1/i', 'href="https://merge.invalid/'.$field.'"', $protected) ?? $protected;
        }
        $this->links($protected);
        $document = $this->document($protected);
        $this->images($document);
        $sanitized = $this->sanitizer->sanitize($protected);
        foreach (self::URL_FIELDS as $field) {
            $sanitized = str_replace('https://merge.invalid/'.$field, '{{ '.$field.' }}', $sanitized);
        }
        $links = $this->links($sanitized);
        $plain = '' !== trim($text) ? $this->plainText($text) : $this->plainText(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", $sanitized)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return ['html' => $sanitized, 'text' => $plain, 'fields' => $fields, 'links' => $links, 'formatting' => $this->formattingNotices($document)];
    }

    /** @return list<FormattingNotice> */
    private function formattingNotices(\DOMDocument $document): array
    {
        $notices = [];
        foreach ($document->getElementsByTagName('*') as $node) {
            foreach ($this->elementNotices($node) as [$kind, $message]) {
                if (isset($notices[$message])) {
                    continue;
                }
                if (8 <= \count($notices)) {
                    $notices[] = ['kind' => 'summary', 'message' => 'More formatting changed. Open the resulting HTML to see what was kept.'];

                    return array_values($notices);
                }
                $notices[$message] = ['kind' => $kind, 'message' => $message];
            }
        }

        return array_values($notices);
    }

    /** @return iterable<array{string, string}> */
    private function elementNotices(\DOMElement $node): iterable
    {
        $tag = $node->tagName;
        if ('style' === $tag) {
            yield ['removed', 'Removed a <style> block. Use supported inline styles instead.'];

            return;
        }
        $tag = 1 === preg_match('/\A[a-z0-9-]{1,40}\z/', $tag) ? $tag : 'element';
        $where = ' on <'.$tag.'> (line '.$node->getLineNo().').';
        $class = trim($node->getAttribute('class'));
        if ('' !== $class && ('a' !== $tag || EmailCta::CLASS_NAME !== $class)) {
            yield ['removed', 'Removed a CSS class'.$where];
        }
        $style = $node->getAttribute('style');
        if ('' !== trim($style)) {
            if (!\in_array($tag, EmailPresentation::STYLE_ELEMENTS, true)) {
                yield ['removed', 'Removed inline styles'.$where];
            } else {
                foreach (EmailPresentation::declarations($style) as $declaration) {
                    $label = '' === $declaration['property'] ? 'an unsupported CSS declaration' : $declaration['property'];
                    if (null === $declaration['safe']) {
                        yield ['removed', 'Removed '.$label.$where];
                    } elseif ($declaration['changed']) {
                        yield ['normalized', 'Normalised '.$label.$where];
                    }
                }
            }
        }
        foreach (self::LAYOUT_ATTRIBUTES as $attribute => $elements) {
            if (!$node->hasAttribute($attribute)) {
                continue;
            }
            $value = $node->getAttribute($attribute);
            $result = \in_array($tag, $elements, true) ? EmailPresentation::attribute($attribute, $value) : null;
            if (null === $result) {
                yield ['removed', 'Removed '.$attribute.$where];
            } elseif ($result !== $value && $result !== trim($value)) {
                yield ['normalized', 'Normalised '.$attribute.$where];
            }
        }
    }

    /** @param array<string, string> $data */
    public function renderHtml(string $html, array $data): string
    {
        foreach ($this->fields($html) as $field) {
            $value = $data[$field] ?? '';
            if (\in_array($field, self::URL_FIELDS, true)) {
                if (1 !== preg_match('#^https://[^\s]+$#', $value)) {
                    throw new \InvalidArgumentException('Synthetic URL value is invalid.');
                }
            }
            $data[$field] = $value;
        }

        return TemplateFields::render($html, $data, true);
    }

    /** @return list<string> */
    private function fields(string $content, string $input = 'HTML'): array
    {
        preg_match_all('/\{\{[^{}]*\}\}/', $content, $matches, PREG_OFFSET_CAPTURE);
        $fields = [];
        $remaining = $content;
        foreach ($matches[0] as [$placeholder, $offset]) {
            $field = trim(substr($placeholder, 2, -2));
            if (!\in_array($field, array_keys(self::FIELD_EXAMPLES), true)) {
                $suggestions = ['first_name' => 'recipient.first_name', 'display_name' => 'recipient.display_name', 'name' => 'recipient.display_name', 'unsubscribe' => 'unsubscribe_url', 'campaign_name' => 'campaign.name'];
                $replacement = $suggestions[$field] ?? null;
                $correction = null === $replacement ? 'Choose a supported placeholder beside the editor, or remove the double braces to keep literal text.' : 'Replace it with {{ '.$replacement.' }} using Insert placeholder beside the editor.';
                throw new TemplateMergeException($placeholder, $input, $content, $offset, $correction);
            }
            $fields[] = $field;
            // Preserve byte offsets and line breaks for malformed syntax diagnostics.
            $remaining = substr_replace($remaining, str_repeat(' ', \strlen($placeholder)), $offset, \strlen($placeholder));
        }
        if (1 === preg_match('/\{\{|\}\}/', $remaining, $invalid, PREG_OFFSET_CAPTURE)) {
            $offset = $invalid[0][1];
            $line = substr($content, $offset, strcspn($content, "\r\n", $offset));
            throw new TemplateMergeException($line, $input, $content, $offset, 'Use two opening and two closing braces, for example {{ recipient.first_name }}. Insert a supported placeholder beside the editor.');
        }

        return $fields;
    }

    /** @return list<string> */
    private function links(string $html): array
    {
        $links = [];
        foreach ($this->document($html)->getElementsByTagName('a') as $anchor) {
            $href = $anchor->getAttribute('href');
            if ('' === $href) {
                continue;
            }
            if (1 === preg_match('/^\{\{\s*(unsubscribe_url|view_in_browser_url|rsvp_url)\s*\}\}$/', $href)) {
                if (str_contains($href, 'unsubscribe_url')) {
                    $this->checkUnsubscribePresentation($anchor);
                }
                $links[] = $href;
                continue;
            }
            $parts = parse_url($href);
            if (false === $parts || !isset($parts['scheme']) || !\in_array(strtolower($parts['scheme']), ['https', 'mailto'], true) || isset($parts['user']) || isset($parts['pass']) || 1 === preg_match('/[\x00-\x20\x7F]/', $href)) {
                throw new \InvalidArgumentException('Template link is invalid.');
            }
            if ('https' === strtolower($parts['scheme']) && !isset($parts['host'])) {
                throw new \InvalidArgumentException('Template link host is invalid.');
            }
            $links[] = $href;
        }

        return array_values(array_unique($links));
    }

    private function checkUnsubscribePresentation(\DOMElement $anchor): void
    {
        foreach ($anchor->getElementsByTagName('*') as $child) {
            if ($child->hasAttribute('style') || $child->hasAttribute('bgcolor')) {
                throw new \InvalidArgumentException('Apply unsubscribe link formatting to the link itself.');
            }
        }
        // The link has its own default foreground. Its background can come from an ancestor.
        $ink = null;
        $paper = null;
        for ($node = $anchor; $node instanceof \DOMElement; $node = $node->parentNode) {
            $style = $node->getAttribute('style');
            if ($node === $anchor) {
                $ink = $this->lastColour($style, 'color');
            }
            if (null === $paper) {
                $paper = $this->lastColour($style, 'background-color') ?? EmailColors::hex($node->getAttribute('bgcolor'));
            }
        }
        if (null === $ink && null === $paper) {
            return;
        }
        $a = $this->luminance($ink ?? '#0000ee');
        $b = $this->luminance($paper ?? '#ffffff');
        if ((max($a, $b) + 0.05) / (min($a, $b) + 0.05) < 4.5) {
            throw new \InvalidArgumentException('Choose a readable colour for the unsubscribe link against its background.');
        }
    }

    private function lastColour(string $style, string $property): ?string
    {
        preg_match_all('/(?:^|;)\s*'.$property.':(#[a-f0-9]{3}(?:[a-f0-9]{3})?)(?=;|$)/i', $style, $matches);

        return [] === $matches[1] ? null : $matches[1][array_key_last($matches[1])];
    }

    private function luminance(string $hex): float
    {
        $hex = substr($hex, 1);
        if (3 === \strlen($hex)) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        $channels = array_map(static function (string $pair): float {
            $v = hexdec($pair) / 255;

            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    private function document(string $html): \DOMDocument
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<meta charset="utf-8">'.$html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }

    private function images(\DOMDocument $document): void
    {
        foreach ($document->getElementsByTagName('img') as $image) {
            if (!ManagedTemplateImages::isManagedPath($image->getAttribute('src'))) {
                throw new \InvalidArgumentException('Template image source is invalid.');
            }
        }
    }

    private function headerText(string $value, int $limit, bool $optional): void
    {
        if ((!$optional && '' === trim($value)) || mb_strlen($value, 'UTF-8') > $limit || 1 === preg_match('/[\r\n\x00-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException('Template header text is invalid.');
        }
    }

    private function plainText(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8') || 100_000 < \strlen($value) || 1 === preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException('Template text is invalid.');
        }
        $value = preg_replace('/[ \t]+/', ' ', $value) ?? $value;
        $value = preg_replace('/\n{3,}/', "\n\n", $value) ?? $value;

        return trim($value);
    }
}
