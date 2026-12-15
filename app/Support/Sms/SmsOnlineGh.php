<?php

namespace App\Support\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/**
 * Sends texts through SMSOnlineGH's API (version 5), the way their PHP SDK
 * does: XML posted to https://api.smsonlinegh.com/v5/..., with the API key in
 * an "Authorization: key ..." header. Every reply starts with a handshake;
 * id 0 means the request was accepted.
 */
class SmsOnlineGh implements SmsGateway
{
    // Destination statuses that mean the text was taken for delivery.
    private const ACCEPTED = [2101, 2104, 2105, 2106, 2107, 2108, 2109, 2110, 2139];

    public function __construct(
        private string $apiKey,
        private string $host,
        private string $sender,
    ) {}

    public function isConfigured(): bool
    {
        return $this->apiKey !== '' && $this->sender !== '';
    }

    public function isTest(): bool
    {
        return false;
    }

    public function sender(): string
    {
        return $this->sender;
    }

    public function send(string $text, array $to, bool $unicode): array
    {
        $personalised = SmsText::usesName($text);

        $xml = '<request>'
            .'<text>'.self::escape($personalised ? str_replace(SmsText::NAME, '{$name}', $text) : $text).'</text>'
            .'<type>'.($unicode ? 1 : 0).'</type>'
            .'<sender>'.self::escape($this->sender).'</sender>'
            .'<destinations>';
        foreach ($to as $person) {
            $xml .= $personalised
                ? '<to><number>'.self::escape($person['phone']).'</number><values><value>'.self::escape($person['name']).'</value></values></to>'
                : '<to>'.self::escape($person['phone']).'</to>';
        }
        $xml .= '</destinations></request>';

        $data = $this->call('message/sms/send', $xml);

        // The reply lists each number with its status. If it doesn't, the handshake
        // already said the batch was accepted.
        $results = [];
        foreach ($to as $person) {
            $results[$person['phone']] = ['sent' => true, 'code' => null, 'reason' => null, 'id' => null];
        }
        foreach ($data?->destinations?->item ?? [] as $item) {
            $phone = preg_replace('/\D/', '', (string) $item->to);
            $key = self::matchPhone($phone, array_keys($results));
            if ($key === null) {
                continue;
            }
            $code = isset($item->status->id) ? (int) $item->status->id : null;
            $sent = $code === null || in_array($code, self::ACCEPTED, true);
            $results[$key] = [
                'sent' => $sent,
                'code' => $code,
                'reason' => $sent ? null : self::destinationReason($code),
                'id' => isset($item->id) ? (string) $item->id : null,
            ];
        }

        return $results;
    }

    public function balance(): ?array
    {
        // Sent with no body, as the SDK does.
        $data = $this->call('account/balance', '');
        if ($data === null || ! isset($data->balance)) {
            return null;
        }

        $isMoney = (string) $data->model === 'currency';

        return [
            'amount' => (float) $data->balance,
            'currency' => $isMoney ? ((string) $data->currencyCode ?: (string) $data->currencyName ?: null) : null,
        ];
    }

    /** Posts a request and returns the reply's <data>, or throws with a sentence to show. */
    private function call(string $resource, string $xml): ?SimpleXMLElement
    {
        if (! $this->isConfigured()) {
            throw new SmsException("Text messages aren't set up yet. An administrator needs to add the SMSOnlineGH API key on the server.");
        }

        try {
            $response = $this->http()->withBody($xml, 'application/xml')->post("https://{$this->host}/v5/{$resource}");
        } catch (ConnectionException) {
            throw new SmsException("Couldn't reach SMSOnlineGH. Check the server's internet connection and try again.");
        }

        $reply = self::parse($response);
        if ($reply === null) {
            throw new SmsException(match (true) {
                $response->status() === 401 => "SMSOnlineGH didn't accept the API key. Check SMSONLINEGH_API_KEY on the server.",
                $response->serverError() => 'SMSOnlineGH has a problem right now. Try again in a few minutes.',
                default => "SMSOnlineGH sent back a reply the app doesn't understand (HTTP {$response->status()}).",
            });
        }

        $handshake = (int) $reply->handshake->id;
        if ($handshake !== 0) {
            throw new SmsException(self::handshakeReason($handshake));
        }

        return isset($reply->data) ? $reply->data : null;
    }

    private function http(): PendingRequest
    {
        return Http::timeout(60)
            ->connectTimeout(15)
            ->withHeaders([
                'Accept' => 'application/xml',
                'Authorization' => 'key '.$this->apiKey,
            ]);
    }

    private static function parse(Response $response): ?SimpleXMLElement
    {
        $body = trim($response->body());
        if (! str_starts_with($body, '<') || ! str_contains($body, '<handshake>')) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false || ! isset($xml->handshake->id) ? null : $xml;
    }

    /** The reply may write a number with or without the country code. */
    private static function matchPhone(string $phone, array $sentTo): ?string
    {
        if (in_array($phone, $sentTo, true)) {
            return $phone;
        }
        foreach ($sentTo as $candidate) {
            if (strlen($phone) >= 9 && substr($candidate, -9) === substr($phone, -9)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function handshakeReason(int $code): string
    {
        return match ($code) {
            1203 => "SMSOnlineGH didn't accept the API key. Check SMSONLINEGH_API_KEY on the server.",
            1204 => 'Sending by API is switched off in the SMSOnlineGH account. Switch it on in the account settings.',
            1408 => "The SMSOnlineGH account isn't active. Contact SMSOnlineGH.",
            1409 => 'The SMSOnlineGH account is suspended. Contact SMSOnlineGH.',
            1405 => 'SMSOnlineGH refused access for this request.',
            1502 => 'SMSOnlineGH rejected the list of phone numbers.',
            1403, 1407 => 'SMSOnlineGH has a problem right now. Try again in a few minutes.',
            default => "SMSOnlineGH didn't accept the message (code {$code}).",
        };
    }

    private static function destinationReason(?int $code): string
    {
        return match ($code) {
            2121 => 'Not enough SMS credit',
            2140 => 'The SMS credit is on hold',
            2126, 2128 => 'The sender ID isn\'t approved on the SMS account yet',
            2127 => 'This network doesn\'t allow a sender ID made of numbers',
            2119 => 'Not a number the SMS service can reach',
            2120 => 'The same number was listed twice',
            2122, 2123, 2129 => 'The phone network didn\'t accept it',
            2130 => 'The phone network flagged it as spam',
            2124, 2125 => 'The message was rejected',
            2111 => 'It expired before it could be delivered',
            2112 => 'It couldn\'t be delivered',
            2102, 2103 => 'It was cancelled',
            default => "Not sent (code {$code})",
        };
    }
}
