<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Ministry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DirectoryApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function memberData(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ama',
            'last_name' => 'Mensah',
            'gender' => 'female',
            'date_of_birth' => '1990-05-04',
            'location' => 'Madina',
        ], $overrides);
    }

    public function test_the_app_page_loads_for_any_address(): void
    {
        $this->get('/members/anything')->assertOk()->assertSee('<div id="app"></div>', false);
    }

    public function test_api_requires_sign_in(): void
    {
        $this->getJson('/api/sync')->assertUnauthorized();
    }

    public function test_sign_in_with_wrong_password_is_refused(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/login', ['phone' => $user->phone, 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_email_no_longer_signs_in(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
        $this->assertGuest();
    }

    #[DataProvider('waysOfTypingTheNumber')]
    public function test_sign_in_with_the_phone_number_typed_any_common_way(string $typed): void
    {
        User::factory()->create(['phone' => '+233241234567', 'role' => 'admin']);

        $this->postJson('/api/login', ['phone' => $typed, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.phone', '+233241234567')
            ->assertJsonPath('user.phone_display', '024 123 4567')
            ->assertJsonPath('user.can_manage', true);
    }

    public static function waysOfTypingTheNumber(): array
    {
        return [
            'local' => ['0241234567'],
            'local with spaces' => ['024 123 4567'],
            'international' => ['+233241234567'],
            'international with spaces' => ['+233 24 123 4567'],
            'with 00' => ['00233241234567'],
            'with (0)' => ['+233 (0)24 123 4567'],
            'without the leading 0' => ['241234567'],
        ];
    }

    public function test_a_different_number_does_not_sign_in(): void
    {
        User::factory()->create(['phone' => '+233241234567']);

        $this->postJson('/api/login', ['phone' => '0241234568', 'password' => 'password'])->assertUnprocessable();
        $this->postJson('/api/login', ['phone' => 'not a number', 'password' => 'password'])->assertUnprocessable();
    }

    public function test_admin_can_create_a_member_with_an_id_made_on_the_phone(): void
    {
        Storage::fake('local');
        $choir = Ministry::create(['name' => 'Choir']);
        $id = (string) Str::uuid();

        $this->actingAs($this->admin())
            ->post("/api/members/{$id}", $this->memberData([
                'ministry_ids' => [$choir->id],
                'photo' => UploadedFile::fake()->image('face.jpg', 1600, 1200),
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('member.id', $id)
            ->assertJsonPath('member.ministry_ids', [$choir->id]);

        $member = Member::findOrFail($id);
        Storage::disk('local')->assertExists($member->photo_path);
        [$width] = getimagesizefromstring(Storage::disk('local')->get($member->photo_path));
        $this->assertSame(800, $width, 'Photos are resized to 800px on the long side.');
    }

    public function test_sending_the_same_change_twice_does_not_duplicate(): void
    {
        $admin = $this->admin();
        $id = (string) Str::uuid();

        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->memberData())->assertCreated();
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->memberData(['location' => 'Tema']))->assertOk();

        $this->assertSame(1, Member::count());
        $this->assertSame('Tema', Member::find($id)->location);
    }

    public function test_workers_cannot_change_the_directory(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);
        $member = Member::create($this->memberData());

        $this->actingAs($worker)->postJson('/api/members/'.Str::uuid(), $this->memberData())->assertForbidden();
        $this->actingAs($worker)->deleteJson("/api/members/{$member->id}")->assertForbidden();
        $this->actingAs($worker)->postJson('/api/ministries', ['name' => 'Media'])->assertForbidden();
        $this->actingAs($worker)->getJson('/api/sync')->assertOk()->assertJsonCount(1, 'members');
    }

    public function test_a_future_date_of_birth_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->postJson('/api/members/'.Str::uuid(), $this->memberData(['date_of_birth' => now()->addYear()->format('Y-m-d')]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_of_birth');
    }

    public function test_a_member_phone_number_is_stored_one_way_however_it_is_typed(): void
    {
        $admin = $this->admin();
        $id = (string) Str::uuid();

        $this->actingAs($admin)
            ->postJson("/api/members/{$id}", $this->memberData(['phone' => '024 123 4567', 'email' => ' Ama.Mensah@Example.com ']))
            ->assertCreated()
            ->assertJsonPath('member.phone', '+233241234567')
            ->assertJsonPath('member.email', 'ama.mensah@example.com');

        $this->actingAs($admin)
            ->postJson("/api/members/{$id}", $this->memberData(['phone' => '', 'email' => '']))
            ->assertOk()
            ->assertJsonPath('member.phone', null)
            ->assertJsonPath('member.email', null);
    }

    public function test_a_wrong_phone_number_or_email_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->postJson('/api/members/'.Str::uuid(), $this->memberData(['phone' => 'call after church', 'email' => 'not-an-email']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->actingAs($this->admin())
            ->postJson('/api/members/'.Str::uuid(), $this->memberData(['phone' => '12345']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_sync_since_a_time_returns_changes_and_deletions(): void
    {
        $admin = $this->admin();
        $kept = Member::create($this->memberData());
        $removed = Member::create($this->memberData(['first_name' => 'Kofi']));

        // Sync includes the same second as "since" on purpose (nothing is missed), so step past it.
        $this->travel(5)->seconds();
        $first = $this->actingAs($admin)->getJson('/api/sync')->assertOk()->assertJsonPath('full', true);
        $since = $first->json('server_time');

        $this->travel(5)->seconds();
        $this->actingAs($admin)->deleteJson("/api/members/{$removed->id}")->assertNoContent();
        $this->actingAs($admin)->deleteJson("/api/members/{$removed->id}")->assertNoContent();

        $delta = $this->actingAs($admin)->getJson('/api/sync?since='.urlencode($since))->assertOk();
        $delta->assertJsonPath('full', false)->assertJsonCount(1, 'members');
        $this->assertSame($removed->id, $delta->json('members.0.id'));
        $this->assertNotNull($delta->json('members.0.deleted_at'));
        $this->assertNotContains($kept->id, collect($delta->json('members'))->pluck('id'));
    }

    public function test_deleting_a_ministry_keeps_its_people(): void
    {
        $admin = $this->admin();
        $choir = Ministry::create(['name' => 'Choir']);
        $member = Member::create($this->memberData());
        $member->ministries()->attach($choir);

        $this->actingAs($admin)->deleteJson("/api/ministries/{$choir->id}")->assertNoContent();

        $this->assertNotNull(Member::find($member->id));
        $this->assertSame([], $member->fresh()->toSyncArray()['ministry_ids']);
        $this->actingAs($admin)->postJson('/api/ministries', ['name' => 'Choir'])->assertCreated();
    }
}
