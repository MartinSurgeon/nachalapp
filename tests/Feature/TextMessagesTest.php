<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Setting;
use App\Models\TextMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TextMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const SEND_URL = 'https://api.smsonlinegh.com/v5/message/sms/send';

    private function person(string $first, ?string $phone, array $extra = []): Member
    {
        return Member::create(['first_name' => $first, 'last_name' => 'Mensah', 'gender' => 'female', 'phone' => $phone, ...$extra]);
    }

    private function sender(): User
    {
        return User::factory()->create(['role' => 'worker', 'permissions' => ['send_messages']]);
    }

    /** A reply the way SMSOnlineGH writes it: a handshake, then each number's status. */
    private static function reply(array $statuses = [], int $handshake = 0): string
    {
        $items = '';
        foreach ($statuses as $phone => $status) {
            $items .= "<item><to>{$phone}</to><id>id-{$phone}</id><status><id>{$status}</id></status></item>";
        }

        return '<?xml version="1.0" encoding="UTF-8"?><response><handshake><id>'.$handshake.'</id><label>HSHK</label></handshake>'
            .($handshake === 0 ? "<data><batch>batch-1</batch><destinations>{$items}</destinations></data>" : '')
            .'</response>';
    }

    private static function fakeSend(array $statuses = [], int $handshake = 0): void
    {
        Http::fake([self::SEND_URL => Http::response(self::reply($statuses, $handshake), 200, ['Content-Type' => 'application/xml'])]);
    }

    private function send(User $user, array $members, string $body, ?string $id = null)
    {
        return $this->actingAs($user)->postJson('/api/messages/'.($id ?? Str::uuid()), [
            'body' => $body,
            'member_ids' => array_map(fn (Member $m) => $m->id, $members),
            'audience' => 'Choir',
        ]);
    }

    public function test_a_text_goes_to_each_person_with_their_first_name(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        $kofi = $this->person('Kofi', '+233241110002');
        self::fakeSend(['233241110001' => 2105, '233241110002' => 2121]);

        $this->send($this->sender(), [$ama, $kofi], 'Hello {name}, choir practice is at 5pm.')
            ->assertCreated()
            ->assertJsonPath('message.status', 'partly')
            ->assertJsonPath('message.sent_count', 1)
            ->assertJsonPath('message.failed_count', 1)
            ->assertJsonPath('message.credits', 1)
            ->assertJsonPath('message.audience', 'Choir')
            ->assertJsonPath('message.recipients.0.name', 'Kofi Mensah')
            ->assertJsonPath('message.recipients.0.status', 'failed')
            ->assertJsonPath('message.recipients.0.reason', 'Not enough SMS credit')
            ->assertJsonPath('message.recipients.1.status', 'sent');

        Http::assertSent(function (Request $request) {
            $body = $request->body();

            return $request->url() === self::SEND_URL
                && $request->method() === 'POST'
                && $request->header('Authorization')[0] === 'key test-key'
                && str_starts_with($request->header('Content-Type')[0], 'application/xml')
                && str_contains($body, '<text>Hello {$name}, choir practice is at 5pm.</text>')
                && str_contains($body, '<type>0</type>')
                && str_contains($body, '<sender>NACHAL CATH</sender>')
                && str_contains($body, '<to><number>233241110001</number><values><value>Ama</value></values></to>')
                && str_contains($body, '<to><number>233241110002</number><values><value>Kofi</value></values></to>');
        });
    }

    public function test_a_text_without_a_name_goes_as_one_message_to_everyone(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        self::fakeSend(['233241110001' => 2105]);

        $this->send($this->sender(), [$ama], 'Service starts at 9 tomorrow.')->assertCreated()->assertJsonPath('message.status', 'sent');

        Http::assertSent(fn (Request $r) => str_contains($r->body(), '<destinations><to>233241110001</to></destinations>'));
    }

    public function test_people_without_a_phone_are_left_out_and_a_shared_phone_gets_one_text(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        $isaac = $this->person('Isaac', '+233241110001');
        $esi = $this->person('Esi', null);
        self::fakeSend(['233241110001' => 2105]);

        $this->send($this->sender(), [$ama, $isaac, $esi], 'Hello {name}')
            ->assertCreated()
            ->assertJsonPath('message.recipient_count', 1)
            ->assertJsonCount(1, 'message.recipients');

        $this->send($this->sender(), [$esi], 'Hello')
            ->assertUnprocessable()
            ->assertJsonPath('errors.member_ids.0', 'None of these people has a phone number in the directory.');
    }

    public function test_sending_the_same_message_twice_texts_people_once(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        self::fakeSend(['233241110001' => 2105]);
        $user = $this->sender();
        $id = (string) Str::uuid();

        $this->send($user, [$ama], 'Hello', $id)->assertCreated();
        $this->send($user, [$ama], 'Hello', $id)->assertOk()->assertJsonPath('message.id', $id);

        Http::assertSentCount(1);
        $this->assertSame(1, TextMessage::count());
    }

    public function test_a_name_with_twi_letters_sends_the_text_as_unicode(): void
    {
        $abena = $this->person('Abɛna', '+233241110001');
        self::fakeSend(['233241110001' => 2105]);

        $this->send($this->sender(), [$abena], 'Hello {name}')->assertCreated()->assertJsonPath('message.unicode', true);

        Http::assertSent(fn (Request $r) => str_contains($r->body(), '<type>1</type>') && str_contains($r->body(), '<value>Abɛna</value>'));
    }

    public function test_curly_quotes_from_phone_keyboards_are_made_plain(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        self::fakeSend(['233241110001' => 2105]);

        $this->send($this->sender(), [$ama], "  We’re meeting at “the hall” – bring a friend…  ")
            ->assertCreated()
            ->assertJsonPath('message.body', "We're meeting at \"the hall\" - bring a friend...")
            ->assertJsonPath('message.unicode', false);
    }

    public function test_a_message_too_long_to_send_is_refused(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        Http::fake();

        $this->send($this->sender(), [$ama], str_repeat('a', 153 * 6 + 1))
            ->assertUnprocessable()
            ->assertJsonPath('errors.body.0', 'This message is too long: it would take 7 texts per person. Keep it to 6.');

        Http::assertNothingSent();
    }

    public function test_account_problems_are_explained_and_nobody_is_counted_as_texted(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        self::fakeSend([], 1204);

        $this->send($this->sender(), [$ama], 'Hello')
            ->assertCreated()
            ->assertJsonPath('message.status', 'failed')
            ->assertJsonPath('message.error', 'Sending by API is switched off in the SMSOnlineGH account. Switch it on in the account settings.')
            ->assertJsonPath('message.recipients.0.status', 'failed');
    }

    public function test_no_connection_to_smsonlinegh_is_explained(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        Http::fake([self::SEND_URL => Http::failedConnection()]);

        $this->send($this->sender(), [$ama], 'Hello')
            ->assertCreated()
            ->assertJsonPath('message.status', 'failed')
            ->assertJsonPath('message.error', "Couldn't reach SMSOnlineGH. Check the server's internet connection and try again.");
    }

    public function test_sending_needs_the_api_key(): void
    {
        config(['services.smsonlinegh.key' => '']);
        $ama = $this->person('Ama', '+233241110001');
        Http::fake();

        $this->actingAs($this->sender())->getJson('/api/messages')->assertJsonPath('sms.configured', false);
        $this->send($this->sender(), [$ama], 'Hello')
            ->assertUnprocessable()
            ->assertJsonPath('errors.body.0', "Text messages aren't set up yet. An administrator needs to add the SMSOnlineGH API key on the server.");
        Http::assertNothingSent();
    }

    public function test_only_people_allowed_to_send_texts_can_see_or_send_them(): void
    {
        $worker = User::factory()->create(['role' => 'worker', 'permissions' => ['take_attendance']]);
        $ama = $this->person('Ama', '+233241110001');
        Http::fake();

        $this->actingAs($worker)->getJson('/api/messages')->assertForbidden();
        $this->send($worker, [$ama], 'Hello')
            ->assertForbidden()
            ->assertJsonPath('message', "You haven't been allowed to send text messages. Ask an administrator.");
        Http::assertNothingSent();
    }

    public function test_the_account_balance_is_shown(): void
    {
        Http::fake(['https://api.smsonlinegh.com/v5/account/balance' => Http::response(
            '<response><handshake><id>0</id><label>HSHK_OK</label></handshake><data><balance>120.5</balance><model>currency</model><currencyName>Ghana Cedi</currencyName><currencyCode>GHS</currencyCode></data></response>',
            200,
            ['Content-Type' => 'application/xml'],
        )]);

        $this->actingAs($this->sender())->getJson('/api/messages/balance')
            ->assertOk()
            ->assertJsonPath('balance.amount', 120.5)
            ->assertJsonPath('balance.currency', 'GHS');
    }

    public function test_test_mode_writes_texts_to_the_log_instead(): void
    {
        config(['nachal.sms.driver' => 'log']);
        $ama = $this->person('Ama', '+233241110001');
        Http::fake();

        $this->actingAs($this->sender())->getJson('/api/messages')->assertJsonPath('sms.test', true);
        $this->send($this->sender(), [$ama], 'Hello {name}')->assertCreated()->assertJsonPath('message.status', 'sent');
        Http::assertNothingSent();
    }

    public function test_sent_messages_are_listed_newest_first(): void
    {
        $ama = $this->person('Ama', '+233241110001');
        self::fakeSend(['233241110001' => 2105]);
        $user = $this->sender();

        $this->send($user, [$ama], 'First');
        $this->travel(1)->minutes();
        $this->send($user, [$ama], 'Second');

        $this->actingAs($user)->getJson('/api/messages')
            ->assertOk()
            ->assertJsonPath('messages.0.body', 'Second')
            ->assertJsonPath('messages.0.sent_by', $user->name)
            ->assertJsonPath('messages.1.body', 'First')
            ->assertJsonPath('sms.sender', 'NACHAL CATH');
    }

    // Birthday texts

    public function test_only_admins_change_the_birthday_texts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($this->sender())->putJson('/api/messages/birthday', ['enabled' => true, 'text' => 'Happy birthday {name}'])->assertForbidden();

        $this->actingAs($admin)->putJson('/api/messages/birthday', ['enabled' => true, 'text' => 'Happy birthday, {name}!'])
            ->assertOk()
            ->assertJsonPath('birthday.enabled', true)
            ->assertJsonPath('birthday.text', 'Happy birthday, {name}!');
    }

    public function test_birthday_texts_go_to_todays_birthdays_once(): void
    {
        Carbon::setTestNow('2026-12-15 07:00:00');
        Setting::write('birthday_texts', ['enabled' => true, 'text' => 'Happy birthday, {name}!']);
        $this->person('Ama', '+233241110001', ['date_of_birth' => '1990-12-15']);
        $this->person('Kofi', '+233241110002', ['date_of_birth' => '1985-12-16']);
        $this->person('Esi', null, ['date_of_birth' => '1992-12-15']);
        self::fakeSend(['233241110001' => 2105]);

        $this->artisan('nachal:birthday-texts')->assertSuccessful();
        $this->artisan('nachal:birthday-texts')->expectsOutputToContain('No birthday texts to send')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->body(), '<value>Ama</value>') && ! str_contains($r->body(), '233241110002'));
        $message = TextMessage::sole();
        $this->assertSame('birthday', $message->kind);
        $this->assertSame('Birthdays on 15 December', $message->audience);
    }

    public function test_a_failed_birthday_text_is_tried_again_at_the_next_run(): void
    {
        Carbon::setTestNow('2026-12-15 07:00:00');
        Setting::write('birthday_texts', ['enabled' => true, 'text' => 'Happy birthday, {name}!']);
        $this->person('Ama', '+233241110001', ['date_of_birth' => '1990-12-15']);

        Http::fakeSequence(self::SEND_URL)
            ->push(self::reply(['233241110001' => 2121]), 200, ['Content-Type' => 'application/xml'])
            ->push(self::reply(['233241110001' => 2105]), 200, ['Content-Type' => 'application/xml']);

        $this->artisan('nachal:birthday-texts');
        $this->artisan('nachal:birthday-texts');

        Http::assertSentCount(2);
        $this->assertSame(['failed', 'sent'], TextMessage::orderBy('created_at')->orderBy('sent_count')->pluck('status')->all());
    }

    public function test_birthday_texts_stay_off_until_switched_on(): void
    {
        Carbon::setTestNow('2026-12-15 07:00:00');
        $this->person('Ama', '+233241110001', ['date_of_birth' => '1990-12-15']);
        Http::fake();

        $this->artisan('nachal:birthday-texts')->expectsOutputToContain('switched off')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_people_born_on_29_february_are_texted_on_the_28th_in_other_years(): void
    {
        Setting::write('birthday_texts', ['enabled' => true, 'text' => 'Happy birthday, {name}!']);
        $this->person('Ama', '+233241110001', ['date_of_birth' => '2000-02-29']);
        self::fakeSend(['233241110001' => 2105]);

        $this->artisan('nachal:birthday-texts', ['--date' => '2027-02-28'])->assertSuccessful();
        $this->artisan('nachal:birthday-texts', ['--date' => '2028-02-28'])->expectsOutputToContain('No birthday texts')->assertSuccessful();

        Http::assertSentCount(1);
    }
}
