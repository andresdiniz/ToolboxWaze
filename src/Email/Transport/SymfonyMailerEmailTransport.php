<?php

declare(strict_types=1);

namespace App\Email\Transport;

use App\Email\Contract\EmailTransportInterface;
use App\Email\DTO\EmailPayload;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Transport unico do sistema: Symfony Mailer (MAILER_DSN).
 * O remetente e o mesmo do App\Service\EmailSender (MAILER_FROM_EMAIL / MAILER_FROM_NAME).
 */
final class SymfonyMailerEmailTransport implements EmailTransportInterface
{
    public function __construct(
        private readonly MailerInterface $mailer,
        #[Autowire('%env(string:default::MAILER_FROM_EMAIL)%')]
        private readonly string $fromEmail = '',
        #[Autowire('%env(string:default::MAILER_FROM_NAME)%')]
        private readonly string $fromName = '',
    ) {
    }

    public function send(EmailPayload $payload): ?string
    {
        $from = trim($this->fromEmail);
        if ($from === '' || !str_contains($from, '@')) {
            throw new \RuntimeException('MAILER_FROM_EMAIL nao esta configurado corretamente.');
        }

        $fromName = trim($this->fromName) !== '' ? trim($this->fromName) : 'ToolboxWaze';

        $email = (new Email())
            ->from(new Address($from, $fromName))
            ->to($payload->name !== null && $payload->name !== ''
                ? new Address($payload->to, $payload->name)
                : new Address($payload->to))
            ->subject($payload->subject)
            ->html($payload->html);

        if ($payload->text !== null) {
            $email->text($payload->text);
        }

        foreach ($payload->headers as $name => $value) {
            if (is_scalar($value)) {
                $email->getHeaders()->addTextHeader((string) $name, (string) $value);
            }
        }

        $this->mailer->send($email);

        return null;
    }
}
