<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FamilyAndWorkersTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function person(string $first, string $gender): Member
    {
        return Member::create(['first_name' => $first, 'last_name' => 'Mensah', 'gender' => $gender]);
    }

    private function save(User $user, Member $member, array $relatives)
    {
        return $this->actingAs($user)->postJson("/api/members/{$member->id}", [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'gender' => $member->gender,
            'relatives_sent' => true,
            'relatives' => $relatives,
        ]);
    }

    private function relativesOf(User $user, Member $member): array
    {
        $members = $this->actingAs($user)->getJson('/api/sync')->json('members');

        return collect($members)->firstWhere('id', $member->id)['relatives'];
    }

    // Family links

    public function test_a_family_link_is_saved_on_both_people(): void
    {
        $admin = $this->admin();
        $ama = $this->person('Ama', 'female');
        $isaac = $this->person('Isaac', 'male');
        $kofi = $this->person('Kofi', 'male');

        // Isaac is Ama's spouse; Kofi is Ama's child.
        $this->save($admin, $ama, [
            ['member_id' => $isaac->id, 'kind' => 'spouse'],
            ['member_id' => $kofi->id, 'kind' => 'child'],
        ])->assertOk()->assertJsonCount(2, 'member.relatives');

        $this->assertSame([['member_id' => $ama->id, 'kind' => 'spouse']], $this->relativesOf($admin, $isaac));
        $this->assertSame([['member_id' => $ama->id, 'kind' => 'parent']], $this->relativesOf($admin, $kofi));
    }

    public function test_removing_a_link_removes_it_from_both_people(): void
    {
        $admin = $this->admin();
        $ama = $this->person('Ama', 'female');
        $esi = $this->person('Esi', 'female');

        $this->save($admin, $ama, [['member_id' => $esi->id, 'kind' => 'sibling']])->assertOk();
        $this->save($admin, $ama, [])->assertOk()->assertJsonCount(0, 'member.relatives');

        $this->assertSame([], $this->relativesOf($admin, $esi));
    }

    public function test_changing_a_link_updates_the_other_side(): void
    {
        $admin = $this->admin();
        $ama = $this->person('Ama', 'female');
        $grace = $this->person('Grace', 'female');

        $this->save($admin, $ama, [['member_id' => $grace->id, 'kind' => 'sibling']])->assertOk();
        $this->save($admin, $ama, [['member_id' => $grace->id, 'kind' => 'parent']])->assertOk();

        $this->assertSame([['member_id' => $ama->id, 'kind' => 'child']], $this->relativesOf($admin, $grace));
    }

    public function test_the_other_person_syncs_to_phones_after_a_link_is_made(): void
    {
        $admin = $this->admin();
        $ama = $this->person('Ama', 'female');
        $isaac = $this->person('Isaac', 'male');

        $this->travel(5)->seconds();
        $since = $this->actingAs($admin)->getJson('/api/sync')->json('server_time');
        $this->travel(5)->seconds();

        $this->save($admin, $ama, [['member_id' => $isaac->id, 'kind' => 'spouse']])->assertOk();

        $changed = collect($this->actingAs($admin)->getJson('/api/sync?since='.urlencode($since))->json('members'))->pluck('id');
        $this->assertContains($isaac->id, $changed, 'Isaac changed too, so phones must download him again.');
    }

    public function test_saving_without_family_changes_keeps_the_links(): void
    {
        $admin = $this->admin();
        $ama = $this->person('Ama', 'female');
        $isaac = $this->person('Isaac', 'male');
        $this->save($admin, $ama, [['member_id' => $isaac->id, 'kind' => 'spouse']])->assertOk();

        // Another phone edits Isaac's location only, without knowing about the new link.
        $this->actingAs($admin)->postJson("/api/members/{$isaac->id}", [
            'first_name' => 'Isaac', 'last_name' => 'Mensah', 'gender' => 'male', 'location' => 'Madina',
        ])->assertOk();

        $this->assertSame([['member_id' => $ama->id, 'kind' => 'spouse']], $this->relativesOf($admin, $isaac));
    }

    public function test_deleting_a_member_removes_their_family_links(): void
    {
        $admin = $this->admin();
        $ama = $this->person('Ama', 'female');
        $isaac = $this->person('Isaac', 'male');
        $this->save($admin, $ama, [['member_id' => $isaac->id, 'kind' => 'spouse']])->assertOk();

        $this->actingAs($admin)->deleteJson("/api/members/{$ama->id}")->assertNoContent();

        $this->assertSame([], $this->relativesOf($admin, $isaac));
    }

    public function test_links_to_unknown_people_or_kinds_are_refused_or_ignored(): void
    {
        $admin = $this->admin();
        $ama = $this->person('Ama', 'female');

        $this->save($admin, $ama, [['member_id' => (string) Str::uuid(), 'kind' => 'spouse']])
            ->assertOk()
            ->assertJsonCount(0, 'member.relatives');

        $this->save($admin, $ama, [['member_id' => $ama->id, 'kind' => 'best_friend']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('relatives.0.kind');
    }

    // Workers

    public function test_admin_adds_a_worker_who_signs_in_with_the_code_then_chooses_a_password(): void
    {
        $admin = $this->admin();

        $added = $this->actingAs($admin)->postJson('/api/workers', [
            'name' => 'Grace Usher',
            'phone' => '024 555 1234',
            'role' => 'worker',
        ])->assertCreated()
            ->assertJsonPath('worker.phone', '+233245551234')
            ->assertJsonPath('worker.has_signed_in', false);

        $code = $added->json('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        auth()->logout();

        // The code signs in, but the directory stays closed until a password is chosen.
        $this->postJson('/api/login', ['phone' => '0245551234', 'password' => $code])
            ->assertOk()
            ->assertJsonPath('user.must_set_password', true)
            ->assertJsonPath('user.role_label', 'Worker');
        $this->getJson('/api/sync')->assertForbidden()->assertJsonPath('reason', 'password_required');

        $this->putJson('/api/password', ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
        $this->putJson('/api/password', ['password' => 'graceful-usher', 'password_confirmation' => 'graceful-usher'])
            ->assertOk()
            ->assertJsonPath('user.must_set_password', false);

        $this->getJson('/api/sync')->assertOk();

        // The code no longer works; the new password does.
        auth()->logout();
        $this->postJson('/api/login', ['phone' => '0245551234', 'password' => $code])->assertUnprocessable();
        $this->postJson('/api/login', ['phone' => '0245551234', 'password' => 'graceful-usher'])->assertOk();
    }

    public function test_a_number_not_added_by_an_admin_cannot_sign_in(): void
    {
        $this->postJson('/api/login', ['phone' => '0249999999', 'password' => 'anything'])->assertUnprocessable();
    }

    public function test_changing_a_password_needs_the_current_one(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson('/api/password', ['password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertJsonValidationErrors('current_password');

        $this->actingAs($user)
            ->putJson('/api/password', ['current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertOk();
    }

    public function test_the_same_number_cannot_be_added_twice(): void
    {
        $admin = $this->admin();
        User::factory()->create(['phone' => '+233245551234']);

        $this->actingAs($admin)->postJson('/api/workers', ['name' => 'Again', 'phone' => '+233 24 555 1234', 'role' => 'worker'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_workers_cannot_manage_workers(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);

        $this->actingAs($worker)->getJson('/api/workers')->assertForbidden();
        $this->actingAs($worker)->postJson('/api/workers', ['name' => 'X', 'phone' => '0241111111', 'role' => 'admin'])->assertForbidden();
    }

    public function test_admins_cannot_lock_themselves_or_the_church_out(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->deleteJson("/api/workers/{$admin->id}")->assertUnprocessable();
        $this->actingAs($admin)->putJson("/api/workers/{$admin->id}", ['role' => 'worker'])->assertUnprocessable();

        // Another administrator can be made a worker, and then loses admin access.
        $other = $this->admin();
        $this->actingAs($admin)->putJson("/api/workers/{$other->id}", ['role' => 'worker'])->assertOk();
        $this->actingAs($other->fresh())->deleteJson("/api/workers/{$admin->id}")->assertForbidden();
    }

    public function test_a_new_code_replaces_a_forgotten_password(): void
    {
        $admin = $this->admin();
        $worker = User::factory()->create(['role' => 'worker', 'phone' => '+233245551234']);

        $code = $this->actingAs($admin)->postJson("/api/workers/{$worker->id}/code")->assertOk()->json('code');
        auth()->logout();

        $this->postJson('/api/login', ['phone' => '0245551234', 'password' => 'password'])->assertUnprocessable();
        $this->postJson('/api/login', ['phone' => '0245551234', 'password' => $code])
            ->assertOk()
            ->assertJsonPath('user.must_set_password', true);
    }

    public function test_guessing_codes_is_slowed_down(): void
    {
        User::factory()->create(['phone' => '+233245551234']);

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/login', ['phone' => '0245551234', 'password' => "00000{$attempt}"])->assertUnprocessable();
        }

        // Even the right password waits once the limit is reached.
        $this->postJson('/api/login', ['phone' => '0245551234', 'password' => 'password'])->assertStatus(429);
    }

    public function test_removing_a_worker_stops_them_signing_in(): void
    {
        $admin = $this->admin();
        $worker = User::factory()->create(['role' => 'worker', 'phone' => '+233245551234']);

        $this->actingAs($admin)->deleteJson("/api/workers/{$worker->id}")->assertNoContent();
        auth()->logout();

        $this->postJson('/api/login', ['phone' => '0245551234', 'password' => 'password'])->assertUnprocessable();
    }
}
