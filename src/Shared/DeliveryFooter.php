<?php

declare(strict_types=1);

namespace App\Shared;

final class DeliveryFooter
{
    /** @return array{string, string} */
    public static function append(string $source, string $textSource, string $html, string $text, string $footer, string $unsubscribeUrl): array
    {
        if (1 !== preg_match('/\{\{\s*unsubscribe_url\s*\}\}/', $source)) {
            $html .= '<p>'.htmlspecialchars($footer, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').' <a href="'.htmlspecialchars($unsubscribeUrl, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').'">Unsubscribe</a></p>';
        }
        if ('' !== $footer) {
            $text .= "\n\n".$footer;
        }
        if (1 !== preg_match('/\{\{\s*unsubscribe_url\s*\}\}/', $textSource)) {
            $text .= "\nUnsubscribe: ".$unsubscribeUrl;
        }

        return [$html, $text];
    }
}
