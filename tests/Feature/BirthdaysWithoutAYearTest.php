<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BirthdaysWithoutAYearTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function person(array $extra = []): array
    {
        return ['first_name' => 'Ama', 'last_name' => 'Owusu', 'gender' => 'female', ...$extra];
    }

    public function test_a_birthday_can_be_saved_without_the_year(): void
    {
        $id = (string) Str::uuid();
        $this->actingAs($this->admin())->postJson("/api/members/{$id}", $this->person(['date_of_birth' => '--12-25']))
            ->assertCreated()
            ->assertJsonPath('member.date_of_birth', '--12-25');

        $member = Member::find($id);
        $this->assertNull($member->date_of_birth);
        $this->assertSame('12-25', $member->birthday);
    }

    public function test_a_full_date_keeps_its_year_and_fills_in_the_birthday(): void
    {
        $id = (string) Str::uuid();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->person(['date_of_birth' => '1988-03-12']))
            ->assertCreated()
            ->assertJsonPath('member.date_of_birth', '1988-03-12');
        $this->assertSame('03-12', Member::find($id)->birthday);

        // Taking the year off later keeps the day and month; clearing it clears both.
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->person(['date_of_birth' => '--03-12']))->assertOk();
        $this->assertNull(Member::find($id)->date_of_birth);
        $this->assertSame('03-12', Member::find($id)->birthday);
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->person(['date_of_birth' => null]))->assertOk();
        $this->assertNull(Member::find($id)->birthday);
    }

    public function test_days_that_do_not_exist_are_refused(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/api/members/'.Str::uuid(), $this->person(['date_of_birth' => '--02-30']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_of_birth.0', "That isn't a real day of the year.");
        $this->actingAs($admin)->postJson('/api/members/'.Str::uuid(), $this->person(['date_of_birth' => '1990-02-29']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_of_birth.0', "That isn't a real date.");
        // 29 February without a year is a real birthday.
        $this->actingAs($admin)->postJson('/api/members/'.Str::uuid(), $this->person(['date_of_birth' => '--02-29']))->assertCreated();
    }

    public function test_someone_without_a_year_still_gets_a_birthday_text(): void
    {
        Setting::write('birthday_texts', ['enabled' => true, 'text' => 'Happy birthday, {name}!']);
        $ama = new Member;
        $ama->forceFill(['first_name' => 'Ama', 'last_name' => 'Owusu', 'gender' => 'female', 'phone' => '+233241110001', 'birthday' => '12-15'])->save();
        Http::fake(['https://api.smsonlinegh.com/v5/message/sms/send' => Http::response(
            '<?xml version="1.0"?><response><handshake><id>0</id><label>HSHK</label></handshake><data><batch>b</batch><destinations><item><to>233241110001</to><id>x</id><status><id>2105</id></status></item></destinations></data></response>',
            200,
            ['Content-Type' => 'application/xml'],
        )]);

        $this->artisan('nachal:birthday-texts', ['--date' => '2026-12-15'])->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_contains($r->body(), '<value>Ama</value>'));
    }

    public function test_only_administrators_choose_whether_the_year_is_asked(): void
    {
        $worker = User::factory()->create(['role' => 'worker', 'permissions' => ['edit_members']]);
        $this->actingAs($worker)->getJson('/api/sync')->assertJsonPath('options.birth_year', true);
        $this->actingAs($worker)->putJson('/api/settings/birth-year', ['ask' => false])->assertForbidden();

        $this->actingAs($this->admin())->putJson('/api/settings/birth-year', ['ask' => false])
            ->assertOk()
            ->assertJsonPath('birth_year', false);
        $this->actingAs($worker)->getJson('/api/sync')->assertJsonPath('options.birth_year', false);
    }
}
