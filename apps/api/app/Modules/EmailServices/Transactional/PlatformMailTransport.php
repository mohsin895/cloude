<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use App\Modules\EmailServices\Mailbox\MailException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * Laravel's mailer ("MAIL_MAILER=nelsis") routed through the transactional providers. Everything the platform mails (notifications,
 * invoices, password resets) therefore goes through TransactionalMailer and is recorded; none of it can reach a customer mailbox
 * provider.
 */
final class PlatformMailTransport extends AbstractTransport
{
    public function __construct(private readonly TransactionalMailer $mailer)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof Message) {
            throw new TransportException('Only complete email messages can be sent through the platform mailer.');
        }
        $email = MessageConverter::toEmail($original);
        $from = $email->getFrom()[0] ?? null;
        $category = $email->getHeaders()->has('X-Nelsis-Category') ? $email->getHeaders()->get('X-Nelsis-Category')?->getBodyAsString() : 'notification';
        foreach ($email->getTo() as $to) {
            try {
                $this->mailer->send(new OutboundMail($to->getAddress(), $from?->getAddress() ?? (string) config('mail.from.address'), $from?->getName() ?: null, (string) $email->getSubject(),
                    $email->getTextBody(), $email->getHtmlBody(), ($email->getReplyTo()[0] ?? null)?->getAddress(), (string) $category));
            } catch (MailException $e) {
                throw new TransportException($e->getMessage(), 0, $e);
            }
        }
    }

    public function __toString(): string
    {
        return 'nelsis://transactional';
    }
}
