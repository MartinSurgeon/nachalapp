<?php

namespace App\Support\Sms;

/**
 * Something that sends text messages: SMSOnlineGH, or the log when trying the app out.
 */
interface SmsGateway
{
    /** False when sending can't work yet, for example when the API key is missing. */
    public function isConfigured(): bool;

    /** True when texts are only written to the log. */
    public function isTest(): bool;

    public function sender(): string;

    /**
     * Send one text to several people. A text containing SmsText::NAME has it
     * replaced with each person's name.
     *
     * @param  list<array{phone: string, name: string}>  $to  phone numbers as digits, like 233241234567
     * @return array<string, array{sent: bool, code: ?int, reason: ?string, id: ?string}> keyed by phone
     *
     * @throws SmsException when nothing could be sent
     */
    public function send(string $text, array $to, bool $unicode): array;

    /**
     * What is left on the account.
     *
     * @return array{amount: float, currency: ?string}|null  currency is null when the account counts texts
     *
     * @throws SmsException
     */
    public function balance(): ?array;
}
