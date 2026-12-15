<?php

namespace App\Support\Sms;

use App\Models\Member;
use App\Models\TextMessage;
use App\Models\TextRecipient;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Sends a saved TextMessage to members and records what happened to each one.
 * People without a phone number are left out, and a number shared by two
 * members (a family phone) gets the text once.
 */
class Texter
{
    // Numbers per request to SMSOnlineGH.
    private const BATCH = 500;

    public function __construct(private SmsGateway $gateway) {}

    /**
     * @param  Collection<int, Member>  $members
     * @return list<array{member: Member, phone: string, name: string}>
     */
    public static function recipients(Collection $members): array
    {
        // Titles in one query, not one per person.
        if ($members instanceof EloquentCollection) {
            $members->loadMissing('title');
        }

        $people = [];
        foreach ($members as $member) {
            $phone = ltrim((string) $member->phone, '+');
            if ($phone === '' || isset($people[$phone])) {
                continue;
            }
            // "Rev. Kwame" when they have a title.
            $people[$phone] = ['member' => $member, 'phone' => $phone, 'name' => $member->greetingName()];
        }

        return array_values($people);
    }

    /** Whether the message has to go as Unicode for anyone (a name with ɛ or ɔ makes it so). */
    public static function needsUnicode(string $body, array $people): bool
    {
        if (! SmsText::usesName($body)) {
            return ! SmsText::isGsm($body);
        }
        foreach ($people as $person) {
            if (! SmsText::isGsm(SmsText::forPerson($body, $person['name']))) {
                return true;
            }
        }

        return false;
    }

    /** The most texts any one person's copy takes. */
    public static function mostParts(string $body, array $people): int
    {
        $unicode = self::needsUnicode($body, $people);
        $most = 0;
        foreach ($people as $person) {
            $most = max($most, SmsText::measure(SmsText::forPerson($body, $person['name']), $unicode)['parts']);
        }

        return $most;
    }

    /**
     * @param  Collection<int, Member>  $members
     */
    public function send(TextMessage $message, Collection $members): TextMessage
    {
        @set_time_limit(300);

        $people = self::recipients($members);
        $unicode = self::needsUnicode($message->body, $people);

        $rows = [];
        foreach ($people as $person) {
            $rows[$person['phone']] = $message->recipients()->create([
                'member_id' => $person['member']->id,
                'name' => trim($person['member']->first_name.' '.$person['member']->last_name),
                'phone' => $person['phone'],
                'parts' => SmsText::measure(SmsText::forPerson($message->body, $person['name']), $unicode)['parts'],
                'status' => 'sending',
            ]);
        }

        $message->unicode = $unicode;
        $message->recipient_count = count($people);
        $message->save();

        $error = null;
        foreach (array_chunk($people, self::BATCH) as $batch) {
            if ($error !== null) {
                // An earlier batch failed for the whole account (no credit, wrong key): don't try again.
                $this->fail($rows, $batch, $error);

                continue;
            }
            try {
                $results = $this->gateway->send(
                    $message->body,
                    array_map(fn ($p) => ['phone' => $p['phone'], 'name' => $p['name']], $batch),
                    $unicode,
                );
            } catch (SmsException $e) {
                $error = $e->getMessage();
                $this->fail($rows, $batch, $error);

                continue;
            }
            foreach ($batch as $person) {
                $result = $results[$person['phone']] ?? ['sent' => false, 'code' => null, 'reason' => 'No reply for this number', 'id' => null];
                $rows[$person['phone']]->update([
                    'status' => $result['sent'] ? 'sent' : 'failed',
                    'code' => $result['code'],
                    'reason' => $result['reason'],
                    'provider_id' => $result['id'],
                ]);
            }
        }

        $sent = collect($rows)->where('status', 'sent');
        $message->sent_count = $sent->count();
        $message->failed_count = count($rows) - $sent->count();
        $message->credits = $sent->sum('parts');
        $message->status = match (true) {
            $message->failed_count === 0 => 'sent',
            $message->sent_count === 0 => 'failed',
            default => 'partly',
        };
        $message->error = $error;
        $message->save();

        return $message;
    }

    /** @param array<string, TextRecipient> $rows */
    private function fail(array $rows, array $batch, string $reason): void
    {
        TextRecipient::whereIn('id', array_map(fn ($p) => $rows[$p['phone']]->id, $batch))
            ->update(['status' => 'failed', 'reason' => $reason]);
        foreach ($batch as $person) {
            $rows[$person['phone']]->status = 'failed';
        }
    }
}
