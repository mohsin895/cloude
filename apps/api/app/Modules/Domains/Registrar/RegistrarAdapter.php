<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

/**
 * One registrar (or reseller platform) account. The rest of NELSIS only talks to this contract, so a registrar is
 * replaced by writing one adapter, registering it in RegistrarFactory and seeding a "registrar" provider.
 *
 * Capability flags are true only for contracts that were read in the registrar's official documentation or SDK
 * (docs/domains/registrars.md lists the sources). An unsupported operation throws RegistrarException::unsupported.
 * Nothing here ever guesses: availability the registrar did not confirm is "unknown", and a registration, renewal
 * or transfer is only successful when read() shows it.
 *
 * Shapes (plain arrays):
 *  Snapshot  = {fqdn, ref:?string, state:'registered'|'hosted'|'expired'|'other', raw_state:string, expires_at:?string(ISO), auto_renew:?bool, privacy:?bool}
 *  Submitted = {ref:?string, state:string, description:?string}   // what the registrar said when accepting the request
 *  Contact   = {first_name, last_name, organization:?string, email, phone, line1, line2:?string, city, region:?string, postal_code, country_code}
 */
interface RegistrarAdapter
{
    public function key(): string;

    /** Proves the credentials work with one cheap read. @return array{detail:string} */
    public function verify(): array;

    /** @return array<string, bool> keys: check, prices, register, transfer_in, transfer_status, transfer_cancel, renew, restore, contacts_create, contacts_update, nameservers, auto_renew, privacy, lock, dnssec, auth_code_email, auth_code_returned, dns, webhooks */
    public function capabilities(): array;

    /** @return array{status:'available'|'taken'|'unknown', premium:bool} */
    public function check(string $fqdn): array;

    /** @return array{registration:?string, renewal:?string, transfer:?string, restore:?string, premium:bool}|null decimal strings in the registrar account's own currency; used for cost control, never for customer billing */
    public function prices(string $fqdn): ?array;

    /** @return array<string, mixed>|null null when the registrar has no such domain */
    public function read(string $fqdn): ?array;

    /** @param array<string, mixed> $contact @return string the registrar's contact id */
    public function createContact(array $contact): string;

    /** @return array<string, mixed> */
    public function register(string $fqdn, string $contactRef, int $years, bool $privacy, bool $autoRenew): array;

    /** @return array<string, mixed> */
    public function transferIn(string $fqdn, string $authCode, string $contactRef, bool $privacy, bool $autoRenew): array;

    /** @return array<string, mixed>|null {ref, state, description} */
    public function transferStatus(string $fqdn, string $ref): ?array;

    public function cancelTransfer(string $fqdn, string $ref): void;

    /** @return array<string, mixed> */
    public function renew(string $fqdn, int $years): array;

    /** @return list<string> */
    public function nameservers(string $fqdn): array;

    /** @param list<string> $nameservers */
    public function setNameservers(string $fqdn, array $nameservers): void;

    public function setAutoRenew(string $fqdn, bool $on): void;

    public function setPrivacy(string $fqdn, bool $on): void;

    public function setLock(string $fqdn, bool $on): void;

    public function dnssec(string $fqdn): bool;

    public function setDnssec(string $fqdn, bool $on): void;

    /** Unlocks the domain and makes the registrar deliver the transfer-out code. The code itself never passes through NELSIS unless auth_code_returned. */
    public function authorizeTransferOut(string $fqdn): void;

    /** @return list<array{ref:string, type:string, name:string, content:string, ttl:int, priority:?int, system:bool}> */
    public function listRecords(string $zone): array;

    /** @param array{type:string, name:string, content:string, ttl:int, priority:?int} $record */
    public function createRecord(string $zone, array $record): string;

    /** @param array{type:string, name:string, content:string, ttl:int, priority:?int} $record */
    public function updateRecord(string $zone, string $ref, array $record): void;

    public function deleteRecord(string $zone, string $ref): void;

    /**
     * Reads one webhook payload. Returns the event name and the domain it names, or null if unrecognised.
     *
     * @param  array<string, mixed>  $payload
     * @return array{event:string, fqdn:?string, id:?string}|null
     */
    public function parseWebhook(array $payload): ?array;
}
