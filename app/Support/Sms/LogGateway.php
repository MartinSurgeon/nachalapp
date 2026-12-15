<?php

namespace App\Support\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Test mode (NACHAL_SMS_DRIVER=log): texts are written to storage/logs/laravel.log
 * and reported as sent, so the app can be tried without spending credit.
 */
class LogGateway implements SmsGateway
{
    public function __construct(private string $sender) {}

    public function isConfigured(): bool
    {
        return true;
    }

    public function isTest(): bool
    {
        return true;
    }

    public function sender(): string
    {
        return $this->sender;
    }

    public function send(string $text, array $to, bool $unicode): array
    {
        $results = [];
        foreach ($to as $person) {
            Log::info("Text (test mode, not sent) from {$this->sender} to {$person['phone']}: ".SmsText::forPerson($text, $person['name']));
            $results[$person['phone']] = ['sent' => true, 'code' => null, 'reason' => null, 'id' => null];
        }

        return $results;
    }

    public function balance(): ?array
    {
        return null;
    }
}
