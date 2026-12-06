<?php

declare(strict_types=1);

namespace App\Module\Identity\Presentation\Http;

use App\Shared\EmailCta;
use App\Shared\ManagedTemplateImages;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly string $canonicalUri = '')
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'harden'];
    }

    public function harden(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $response = $event->getResponse();
        $route = $request->attributes->get('_route');
        $styles = "style-src 'self'";
        $images = "img-src 'self' data:";
        if (\in_array($route, ['admin_template_preview', 'admin_template_preview_draft'], true)) {
            // srcdoc inherits this policy as well as applying its own restrictive policy.
            $styles .= ' '.EmailCta::cspSource()."; style-src-attr 'unsafe-inline'";
            $origin = ManagedTemplateImages::origin($this->canonicalUri);
            if (null !== $origin) {
                $images .= ' '.ManagedTemplateImages::cspSource($origin);
            }
        }
        $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self'; ".$styles.'; '.$images."; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if (\is_string($route) && (str_starts_with($route, 'admin_') || str_starts_with($route, 'identity_'))) {
            $response->headers->set('Cache-Control', 'no-store, max-age=0, must-revalidate, private');
            $response->headers->set('Pragma', 'no-cache');
        }
        $path = rawurldecode($request->getPathInfo());
        if (('/r' === $path || str_starts_with($path, '/r/')) || (\is_string($route) && str_starts_with($route, 'recipient_'))) {
            $response->headers->set('Cache-Control', 'no-store, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
        }
    }
}
