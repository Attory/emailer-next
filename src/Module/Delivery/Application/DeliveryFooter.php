<?php

declare(strict_types=1);

namespace App\Module\Delivery\Application;

final class DeliveryFooter
{
    /** @return array{string, string} */
    public static function append(string $source, string $html, string $text, string $footer, string $unsubscribeUrl): array
    {
        if (1 !== preg_match('/\{\{\s*unsubscribe_url\s*\}\}/', $source)) {
            $html .= '<p>'.htmlspecialchars($footer, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').' <a href="'.htmlspecialchars($unsubscribeUrl, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').'">Unsubscribe</a></p>';
        }
        $text .= "\n\n".$footer."\nUnsubscribe: ".$unsubscribeUrl;

        return [$html, $text];
    }
}
