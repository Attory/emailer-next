<?php

declare(strict_types=1);

namespace App\Module\Templates\Application;

use App\Shared\EmailCta;
use App\Shared\ManagedTemplateImages;

final readonly class SyntheticPreviewPolicy
{
    private ?string $assetOrigin;

    public function __construct(string $canonicalUri)
    {
        $this->assetOrigin = ManagedTemplateImages::origin($canonicalUri);
    }

    /** @return array{canvas_html: string, canvas_style: string, canvas_image_source: string, canvas_style_source: string} */
    public function canvas(string $html): array
    {
        $origin = $this->assetOrigin;

        return [
            'canvas_html' => null === $origin ? $html : ManagedTemplateImages::absoluteUrls($html, static fn (): string => $origin),
            'canvas_style' => EmailCta::styleElement($html),
            'canvas_image_source' => ManagedTemplateImages::cspSource($origin),
            'canvas_style_source' => EmailCta::cspSource(),
        ];
    }

    /** @return array{string, string} */
    public function parentSources(string $styles, string $images): array
    {
        $styles .= ' '.EmailCta::cspSource()."; style-src-attr 'unsafe-inline'";
        if (null !== $this->assetOrigin) {
            $images .= ' '.ManagedTemplateImages::cspSource($this->assetOrigin);
        }

        return [$styles, $images];
    }
}
