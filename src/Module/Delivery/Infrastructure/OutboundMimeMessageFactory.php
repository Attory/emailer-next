<?php

declare(strict_types=1);

namespace App\Module\Delivery\Infrastructure;

use App\Module\Delivery\Application\Contract\DeliveryTransportFailure;
use App\Module\Delivery\Application\Contract\OutboundMessage;
use App\Shared\EmailCta;
use App\Shared\ManagedTemplateImages;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class OutboundMimeMessageFactory
{
    public function __construct(private readonly string $canonicalUri = '')
    {
    }

    public function create(OutboundMessage $message): Email
    {
        try {
            $html = ManagedTemplateImages::absoluteUrls($message->html, $this->assetOrigin(...));
        } catch (DeliveryTransportFailure $failure) {
            throw $failure;
        } catch (\RuntimeException $failure) {
            throw new DeliveryTransportFailure('permanent', $failure->getMessage());
        }
        $style = EmailCta::styleElement($html);
        if ('' !== $style) {
            $html = '<!doctype html><html><head>'.$style.'</head><body>'.$html.'</body></html>';
        }

        $email = (new Email())
            ->from(new Address($message->senderAddress, $message->senderName))
            ->to($message->recipient)
            ->subject($message->subject)
            ->text($message->text)
            ->html($html);
        if (null !== $message->replyTo) {
            $email->replyTo($message->replyTo);
        }
        $email->getHeaders()->addIdHeader('Message-ID', $message->messageId);
        if (null !== $message->unsubscribeUrl) {
            if (1 !== preg_match('#^https://[^\r\n<> ]+$#D', $message->unsubscribeUrl)) {
                throw new DeliveryTransportFailure('permanent', 'Unsubscribe URL is invalid.');
            }
            $email->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$message->unsubscribeUrl.'>');
            if ($message->oneClickUnsubscribe) {
                $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        } elseif ($message->oneClickUnsubscribe) {
            throw new DeliveryTransportFailure('permanent', 'One-click unsubscribe requires an HTTPS unsubscribe URL.');
        }

        return $email;
    }

    private function assetOrigin(): string
    {
        return ManagedTemplateImages::origin($this->canonicalUri)
            ?? throw new DeliveryTransportFailure('permanent', 'Template images require a valid canonical HTTPS origin.', affectsCircuit: true);
    }
}
