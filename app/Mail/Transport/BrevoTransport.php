<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends mail through Brevo's HTTP API (https, port 443). Used where outbound
 * SMTP ports are blocked, e.g. Render's free web services. MAIL_MAILER=brevo
 * with BREVO_API_KEY; the sender address must be verified in Brevo.
 */
class BrevoTransport extends AbstractTransport
{
    public function __construct(private string $apiKey)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $envelope = $message->getEnvelope();
        $address = fn (Address $a) => array_filter(['email' => $a->getAddress(), 'name' => $a->getName() ?: null]);

        $payload = array_filter([
            'sender' => $address($envelope->getSender()),
            'to' => array_map($address, $email->getTo() ?: $envelope->getRecipients()),
            'cc' => array_map($address, $email->getCc()) ?: null,
            'bcc' => array_map($address, $email->getBcc()) ?: null,
            'replyTo' => ($reply = $email->getReplyTo()[0] ?? null) ? $address($reply) : null,
            'subject' => (string) $email->getSubject(),
            'htmlContent' => $email->getHtmlBody() ? (string) $email->getHtmlBody() : null,
            'textContent' => $email->getTextBody() ? (string) $email->getTextBody() : null,
            'attachment' => array_map(fn ($part) => [
                'name' => $part->getFilename() ?? 'attachment',
                'content' => base64_encode($part->getBody()),
            ], $email->getAttachments()) ?: null,
        ]);

        $response = Http::withHeaders(['api-key' => $this->apiKey])
            ->acceptJson()
            ->timeout(15)
            ->retry(2, 500, throw: false)
            ->post('https://api.brevo.com/v3/smtp/email', $payload);

        if ($response->failed()) {
            throw new RuntimeException("Brevo rejected the email ({$response->status()}): ".$response->json('message', 'unknown error'));
        }

        $message->setMessageId((string) $response->json('messageId', $message->getMessageId()));
    }

    public function __toString(): string
    {
        return 'brevo+api://api.brevo.com';
    }
}
