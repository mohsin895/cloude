<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

/**
 * Every notification the platform sends, in one place: its preference group, default copy (staff can
 * override the copy per channel in notification_templates), the channels it may use and the ones a person
 * cannot switch off. SMS and WhatsApp are limited to time-critical topics; marketing is not sent here.
 */
final class Topics
{
    public const CHANNELS = ['email', 'in_app', 'sms', 'push', 'whatsapp'];

    /** @var array<string, string> */
    public const GROUPS = [
        'account_security' => 'Account security',
        'billing' => 'Payments and invoices',
        'services' => 'Services, renewals and provisioning',
        'support' => 'Support tickets and chat',
        'staff_support' => 'Support queue (staff)',
    ];

    private const ALL_CUSTOMER = ['email', 'in_app', 'sms', 'push', 'whatsapp'];

    private const BASIC = ['email', 'in_app', 'push'];

    /**
     * audience: 'user' (the person addressed) or organisation role slugs that receive it.
     *
     * @var array<string, array{group:string, title:string, body:string, url:?string, channels:list<string>, mandatory:list<string>, audience:string|list<string>}>
     */
    public const ALL = [
        'support.ticket_created' => ['group' => 'support', 'title' => 'We received your ticket {number}', 'body' => 'Your ticket “{subject}” was opened. Our team will reply here and by email.', 'url' => '/account/support/{ticket_id}', 'channels' => self::BASIC, 'mandatory' => ['email'], 'audience' => 'user'],
        'support.ticket_reply' => ['group' => 'support', 'title' => 'New reply on ticket {number}', 'body' => 'Support replied to “{subject}”. Open the ticket to read it.', 'url' => '/account/support/{ticket_id}', 'channels' => self::BASIC, 'mandatory' => ['email'], 'audience' => 'user'],
        'support.ticket_resolved' => ['group' => 'support', 'title' => 'Ticket {number} was marked resolved', 'body' => 'We marked “{subject}” as resolved. If it is not, reply to reopen it. Tell us how we did: {survey_url}', 'url' => '/account/support/{ticket_id}', 'channels' => self::BASIC, 'mandatory' => ['email'], 'audience' => 'user'],
        'support.chat_transcript' => ['group' => 'support', 'title' => 'Your chat with NELSIS Support', 'body' => "Here is the transcript of your chat on {date}.\n\n{transcript}", 'url' => null, 'channels' => ['email'], 'mandatory' => ['email'], 'audience' => 'user'],

        'payment.received' => ['group' => 'billing', 'title' => 'Payment received: {amount}', 'body' => 'We received your payment of {amount}. Thank you.', 'url' => '/account/billing/payments', 'channels' => self::ALL_CUSTOMER, 'mandatory' => [], 'audience' => ['owner', 'admin', 'billing']],
        'payment.failed' => ['group' => 'billing', 'title' => 'Your payment of {amount} did not go through', 'body' => 'The payment of {amount} failed ({reason}). No service was changed. You can try again from your billing page.', 'url' => '/account/billing/payments', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => ['owner', 'admin', 'billing']],
        'invoice.due_soon' => ['group' => 'billing', 'title' => 'Invoice {number} is due {due}', 'body' => 'Invoice {number} for {amount} is due on {due}.', 'url' => '/account/billing/invoices/{invoice_id}', 'channels' => self::BASIC, 'mandatory' => ['email'], 'audience' => ['owner', 'admin', 'billing']],
        'invoice.overdue' => ['group' => 'billing', 'title' => 'Invoice {number} is overdue', 'body' => 'Invoice {number} for {amount} was due on {due}. Pay it to avoid suspension of the related services.', 'url' => '/account/billing/invoices/{invoice_id}', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => ['owner', 'admin', 'billing']],
        'renewal.upcoming' => ['group' => 'services', 'title' => '{service} renews on {date}', 'body' => '{service} renews automatically on {date}. An invoice is issued before then.', 'url' => '/account/services/{service_id}', 'channels' => self::BASIC, 'mandatory' => [], 'audience' => ['owner', 'admin', 'billing']],
        'renewal.completed' => ['group' => 'services', 'title' => '{service} was renewed', 'body' => '{service} is renewed until {date}.', 'url' => '/account/services/{service_id}', 'channels' => self::BASIC, 'mandatory' => [], 'audience' => ['owner', 'admin', 'billing']],
        'renewal.failed' => ['group' => 'services', 'title' => 'Renewal of {service} failed', 'body' => 'We could not renew {service}: {reason}. Update your payment method to keep it running.', 'url' => '/account/billing/payments', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => ['owner', 'admin', 'billing']],
        'service.expiring' => ['group' => 'services', 'title' => '{service} expires in {days} day(s)', 'body' => '{service} will expire on {date} and does not renew automatically. Renew it to avoid interruption.', 'url' => '/account/services/{service_id}', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => ['owner', 'admin', 'billing', 'technical']],
        'service.expired' => ['group' => 'services', 'title' => '{service} has expired', 'body' => '{service} expired on {date}. Renew it soon: expired services are suspended and later removed.', 'url' => '/account/services/{service_id}', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => ['owner', 'admin', 'billing', 'technical']],
        'domain.expiring' => ['group' => 'services', 'title' => '{domain} expires in {days} day(s)', 'body' => '{domain} expires on {date}. Renew it to keep the name.', 'url' => '/account/domains', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => ['owner', 'admin', 'billing', 'technical']],
        'provisioning.completed' => ['group' => 'services', 'title' => '{service} is ready', 'body' => '{service} was set up and is now active.', 'url' => '/account/services/{service_id}', 'channels' => self::BASIC, 'mandatory' => ['email'], 'audience' => ['owner', 'admin', 'technical']],
        'provisioning.failed' => ['group' => 'services', 'title' => 'Setting up {service} needs attention', 'body' => 'We could not finish setting up {service}. Our team has been alerted and will follow up on your ticket or by email.', 'url' => '/account/services/{service_id}', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => ['owner', 'admin', 'technical']],
        'security.alert' => ['group' => 'account_security', 'title' => '{title}', 'body' => '{title}. If this was not you, secure your account now.', 'url' => '/account/security', 'channels' => self::ALL_CUSTOMER, 'mandatory' => ['email', 'in_app'], 'audience' => 'user'],

        'staff.ticket_new' => ['group' => 'staff_support', 'title' => 'New ticket {number}: {subject}', 'body' => '{priority} · {department}', 'url' => '/admin/support/{ticket_id}', 'channels' => ['email', 'in_app'], 'mandatory' => ['in_app'], 'audience' => 'user'],
        'staff.ticket_customer_reply' => ['group' => 'staff_support', 'title' => 'Customer replied on {number}', 'body' => '{subject}', 'url' => '/admin/support/{ticket_id}', 'channels' => ['email', 'in_app'], 'mandatory' => ['in_app'], 'audience' => 'user'],
        'staff.ticket_escalated' => ['group' => 'staff_support', 'title' => 'Ticket {number} escalated (level {level})', 'body' => '{reason}', 'url' => '/admin/support/{ticket_id}', 'channels' => ['email', 'in_app'], 'mandatory' => ['email', 'in_app'], 'audience' => 'user'],
        'staff.chat_waiting' => ['group' => 'staff_support', 'title' => 'A customer is waiting in chat', 'body' => '{visitor} · {department}', 'url' => '/admin/support/chat', 'channels' => ['in_app'], 'mandatory' => ['in_app'], 'audience' => 'user'],
    ];

    /** @return array{group:string, title:string, body:string, url:?string, channels:list<string>, mandatory:list<string>, audience:string|list<string>}|null */
    public static function get(string $topic): ?array
    {
        return self::ALL[$topic] ?? null;
    }

    /** Channels that are on by default for people who never changed their preferences. */
    public static function defaultOn(string $channel): bool
    {
        return in_array($channel, ['email', 'in_app', 'push'], true);
    }
}
