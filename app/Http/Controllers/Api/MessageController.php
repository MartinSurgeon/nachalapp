<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Setting;
use App\Models\TextMessage;
use App\Support\Sms\SmsException;
use App\Support\Sms\SmsGateway;
use App\Support\Sms\SmsText;
use App\Support\Sms\Texter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Text messages to members, sent from the church's SMSOnlineGH account.
 * Sending needs a connection: the phone picks the people from its copy of the
 * directory and sends their ids; the server looks up their numbers.
 */
class MessageController extends Controller
{
    public function index(Request $request, SmsGateway $gateway): JsonResponse
    {
        Gate::authorize('send_messages');
        $user = $request->user();

        return response()->json([
            'sms' => self::smsInfo($gateway),
            'birthday' => self::birthdayInfo(),
            // A ministry leader sees only the texts they sent themselves.
            'messages' => TextMessage::with('sender')
                ->when(! $user->seesEveryone(), fn ($q) => $q->where('sent_by', $user->id))
                ->latest()->limit(40)->get()->map->toApiArray()->values(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        Gate::authorize('send_messages');
        $user = $request->user();

        $message = TextMessage::with(['sender', 'recipients'])
            ->when(! $user->seesEveryone(), fn ($q) => $q->where('sent_by', $user->id))
            ->findOrFail($id);

        return response()->json(['message' => $message->toApiArray(true)]);
    }

    /** What's left on the SMS account, checked at most once a minute. */
    public function balance(SmsGateway $gateway): JsonResponse
    {
        Gate::authorize('send_messages');

        if ($gateway->isTest() || ! $gateway->isConfigured()) {
            return response()->json(['balance' => null]);
        }

        try {
            $balance = Cache::remember('sms-balance', 60, fn () => $gateway->balance());
        } catch (SmsException $e) {
            return response()->json(['balance' => null, 'error' => $e->getMessage()]);
        }

        return response()->json(['balance' => $balance]);
    }

    /**
     * Send a text. The id comes from the phone, so pressing Send twice, or a retry
     * after a dropped connection, returns the first send instead of texting everyone again.
     */
    public function send(Request $request, string $id, SmsGateway $gateway, Texter $texter): JsonResponse
    {
        Gate::authorize('send_messages');

        $user = $request->user();
        if ($existing = TextMessage::with(['sender', 'recipients'])->find($id)) {
            abort_unless($user->seesEveryone() || (int) $existing->sent_by === (int) $user->id, 404);

            return response()->json(['message' => $existing->toApiArray(true)]);
        }

        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'member_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'member_ids.*' => ['uuid'],
            'audience' => ['nullable', 'string', 'max:120'],
        ], [
            'body.required' => 'Write the message first.',
            'member_ids.required' => 'Choose who gets the message.',
            'member_ids.min' => 'Choose who gets the message.',
        ]);

        if (! $gateway->isConfigured()) {
            throw ValidationException::withMessages(['body' => "Text messages aren't set up yet. An administrator needs to add the SMSOnlineGH API key on the server."]);
        }

        $body = SmsText::tidy($data['body']);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write the message first.']);
        }

        // Archived people get no texts; a leader texts only their own members.
        $memberIds = collect($data['member_ids'])->filter(fn ($memberId) => $user->canSeeMember($memberId))->values();
        $members = Member::whereIn('id', $memberIds)->active()->whereNotNull('phone')->get();
        if ($members->isEmpty()) {
            throw ValidationException::withMessages(['member_ids' => 'None of these people has a phone number in the directory.']);
        }

        self::checkLength($body, Texter::mostParts($body, Texter::recipients($members)));

        $message = new TextMessage([
            'kind' => 'announcement',
            'body' => $body,
            'audience' => filled($data['audience'] ?? null) ? trim($data['audience']) : null,
        ]);
        $message->id = $id;
        $message->sent_by = $request->user()->id;
        try {
            $message->save();
        } catch (UniqueConstraintViolationException) {
            // The same send arrived twice at once: report the first one.
            return response()->json(['message' => TextMessage::with(['sender', 'recipients'])->findOrFail($id)->toApiArray(true)]);
        }

        $texter->send($message, $members);
        Cache::forget('sms-balance');

        return response()->json(['message' => $message->fresh(['sender', 'recipients'])->toApiArray(true)], 201);
    }

    /** Switch birthday texts on or off, and change what they say. */
    public function updateBirthday(Request $request): JsonResponse
    {
        Gate::authorize('manage');

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'text' => ['required', 'string', 'max:1000'],
        ], [
            'text.required' => 'Write the birthday message.',
        ]);

        $text = SmsText::tidy($data['text']);
        if ($text === '') {
            throw ValidationException::withMessages(['text' => 'Write the birthday message.']);
        }
        // Checked with a long first name, so it fits for everyone.
        $sample = SmsText::forPerson($text, 'Christabella');
        self::checkLength($text, SmsText::measure($sample)['parts'], 'text');

        Setting::write('birthday_texts', ['enabled' => (bool) $data['enabled'], 'text' => $text]);

        return response()->json(['birthday' => self::birthdayInfo()]);
    }

    private static function checkLength(string $body, int $parts, string $field = 'body'): void
    {
        $max = (int) config('nachal.sms.max_parts');
        if ($parts > $max) {
            throw ValidationException::withMessages([$field => "This message is too long: it would take {$parts} texts per person. Keep it to {$max}."]);
        }
    }

    private static function smsInfo(SmsGateway $gateway): array
    {
        return [
            'configured' => $gateway->isConfigured(),
            'test' => $gateway->isTest(),
            'sender' => $gateway->sender(),
            'max_parts' => (int) config('nachal.sms.max_parts'),
        ];
    }

    private static function birthdayInfo(): array
    {
        $settings = Setting::birthdayTexts();

        return [
            'enabled' => (bool) $settings['enabled'],
            'text' => $settings['text'],
            'time' => config('nachal.sms.birthday_time'),
        ];
    }
}
