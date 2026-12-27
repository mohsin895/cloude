<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\Providers\Models\ProviderAccount;
use Closure;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Any authenticated SMTP relay (Amazon SES SMTP, Mailgun SMTP, SendGrid SMTP, an own Postfix relay…). TLS is required: port 465 uses
 * implicit TLS, everything else must upgrade with STARTTLS or the send is refused. SMTP offers no sending-domain or event API, so
 * SPF/DKIM for the sending domain are set up with the relay provider and delivery events are not available (the adapter says so).
 *
 * Credentials: username, password. Endpoint: host[:port]. Settings: from_address, from_name, priority.
 */
final class SmtpAdapter implements TransactionalAdapter
{
    /** @var (Closure(ProviderAccount): TransportInterface)|null replaced in tests */
    public static ?Closure $transportFactory = null;

    public function __construct(private readonly ProviderAccount $account) {}

    public function capabilities(): array
    {
        return ['send' => true, 'domains' => false, 'webhooks' => false];
    }

    public function verify(): array
    {
        $t = $this->transport();
        if ($t instanceof EsmtpTransport) {
            try {
                $t->start();
                $t->stop();
            } catch (TransportExceptionInterface $e) {
                $this->fail($e, false);
            }
        }

        return ['detail' => 'Connected and authenticated to the SMTP relay over TLS. A test message confirms it can deliver.'];
    }

    public function send(OutboundMail $m): array
    {
        $e = (new Email)->from(new Address($m->from, (string) $m->fromName))->to($m->to)->subject($m->subject);
        $m->text !== null && $m->text !== '' ? $e->text($m->text) : null;
        $m->html !== null && $m->html !== '' ? $e->html($m->html) : null;
        if ($m->replyTo) {
            $e->replyTo($m->replyTo);
        }
        foreach ($m->headers as $k => $v) {
            $e->getHeaders()->addTextHeader($k, $v);
        }
        try {
            $sent = $this->transport()->send($e);
        } catch (TransportExceptionInterface $ex) {
            $this->fail($ex, true);
        }

        return ['id' => $sent?->getMessageId()];
    }

    public function readSendingDomain(string $domain): ?array
    {
        throw MailException::unsupported('SMTP relay', 'Sending-domain checks');
    }

    public function createSendingDomain(string $domain): array
    {
        throw MailException::unsupported('SMTP relay', 'Sending-domain setup');
    }

    public function verifySendingDomain(string $ref): array
    {
        throw MailException::unsupported('SMTP relay', 'Sending-domain checks');
    }

    public function parseWebhook(array $payload): ?array
    {
        return null;
    }

    private function transport(): TransportInterface
    {
        if (self::$transportFactory) {
            return (self::$transportFactory)($this->account);
        }
        $endpoint = trim((string) $this->account->endpoint);
        [$host, $port] = array_pad(explode(':', $endpoint, 2), 2, null);
        $host = (string) $host;
        $port = (int) ($port ?: 587);
        if ($host === '' || ! preg_match('/^[a-z0-9.-]+$/i', $host)) {
            throw MailException::config('The SMTP account needs a host name, such as smtp.example.com:587.');
        }
        ProviderHttp::assertSafeEndpoint($host);
        $cred = (array) $this->account->credentials;
        $t = new EsmtpTransport($host, $port, $port === 465 ? true : null);
        $t->setAutoTls(true);
        $t->setRequireTls($port !== 465);
        if (($cred['username'] ?? '') !== '') {
            $t->setUsername((string) $cred['username']);
            $t->setPassword((string) ($cred['password'] ?? ''));
        }

        return $t;
    }

    private function fail(TransportExceptionInterface $e, bool $sending): never
    {
        $msg = (string) preg_replace('/\s+/', ' ', $e->getMessage());
        if (preg_match('/\b535\b|authenticat|credential/i', $msg)) {
            throw MailException::config('The SMTP relay refused the user name or password.', 535);
        }
        if ($sending && preg_match('/but got code "5\d\d"/', $msg)) {
            throw MailException::permanent('The SMTP relay rejected the message: '.substr($msg, 0, 200), null, 'smtp_5xx');
        }
        if (preg_match('/connection could not be established|timed out|timeout|connection refused|resolve/i', $msg)) {
            // before or during connect: nothing was accepted
            throw MailException::transient('Could not reach the SMTP relay.');
        }
        if (preg_match('/STARTTLS|TLS/i', $msg)) {
            throw MailException::config('The SMTP relay did not offer TLS; messages are not sent without it.');
        }
        throw $sending ? MailException::ambiguous('The SMTP relay failed while sending, so it is unknown whether the message was accepted.') : MailException::transient('The SMTP relay is not reachable right now.');
    }
}
