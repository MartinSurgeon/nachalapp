<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkerPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function worker(array $permissions = []): User
    {
        return User::factory()->create(['role' => 'worker', 'permissions' => $permissions]);
    }

    private function memberData(array $overrides = []): array
    {
        return ['first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'female', ...$overrides];
    }

    public function test_a_new_worker_gets_the_default_permissions_unless_others_are_chosen(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/workers', ['name' => 'Grace', 'phone' => '0241110001', 'role' => 'worker'])
            ->assertCreated()
            // Which lists a worker marks comes from the services they usher at, not a switch.
            ->assertJsonPath('worker.permissions', []);

        $this->actingAs($admin)->postJson('/api/workers', [
            'name' => 'Yaw', 'phone' => '0241110002', 'role' => 'worker',
            'permissions' => ['send_messages', 'edit_members'],
        ])
            ->assertCreated()
            // Stored in the order the app lists them.
            ->assertJsonPath('worker.permissions', ['edit_members', 'send_messages']);
    }

    public function test_the_workers_list_says_what_each_switch_allows(): void
    {
        $this->actingAs($this->admin())->getJson('/api/workers')
            ->assertOk()
            ->assertJsonPath('permissions.0.key', 'edit_members')
            ->assertJsonPath('permissions.0.label', 'Add and edit members')
            ->assertJsonPath('permissions.1.key', 'send_messages');
    }

    public function test_an_admin_switches_a_workers_permissions_on_and_off(): void
    {
        $admin = $this->admin();
        $worker = $this->worker(['send_messages']);

        $this->actingAs($admin)->putJson("/api/workers/{$worker->id}", ['permissions' => ['send_messages', 'edit_members']])
            ->assertOk()
            ->assertJsonPath('worker.permissions', ['edit_members', 'send_messages']);

        $this->actingAs($admin)->putJson("/api/workers/{$worker->id}", ['permissions' => []])
            ->assertOk()
            ->assertJsonPath('worker.permissions', []);

        $this->actingAs($admin)->putJson("/api/workers/{$worker->id}", ['permissions' => ['delete_everything']])
            ->assertUnprocessable();
    }

    public function test_only_admins_change_permissions(): void
    {
        $worker = $this->worker(['edit_members']);
        $other = $this->worker();

        $this->actingAs($worker)->putJson("/api/workers/{$other->id}", ['permissions' => ['edit_members']])->assertForbidden();
        $this->actingAs($worker)->putJson("/api/workers/{$worker->id}", ['permissions' => ['send_messages']])->assertForbidden();
    }

    public function test_a_worker_allowed_to_edit_members_can_add_and_edit_but_not_delete(): void
    {
        $worker = $this->worker(['edit_members']);
        $id = (string) Str::uuid();

        $this->actingAs($worker)->postJson("/api/members/{$id}", $this->memberData())->assertCreated();
        $this->actingAs($worker)->postJson("/api/members/{$id}", $this->memberData(['location' => 'Madina']))
            ->assertOk()
            ->assertJsonPath('member.location', 'Madina');

        $this->actingAs($worker)->deleteJson("/api/members/{$id}")->assertForbidden();
        $this->assertNotSoftDeleted(Member::find($id));
    }

    public function test_a_worker_without_permission_is_told_why(): void
    {
        $worker = $this->worker();

        $this->actingAs($worker)->postJson('/api/members/'.Str::uuid(), $this->memberData())
            ->assertForbidden()
            ->assertJsonPath('message', "You haven't been allowed to add or edit members. Ask an administrator.");

        $this->actingAs($worker)->postJson('/api/gatherings/'.Str::uuid(), ['details_sent' => true, 'title' => 'Sunday service', 'held_on' => now()->toDateString()])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only administrators mark this list. Workers mark the services and churches they are assigned to.');
    }

    public function test_admins_can_do_everything_whatever_is_stored(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'permissions' => []]);

        $this->actingAs($admin)->getJson('/api/me')
            ->assertJsonPath('user.can', ['manage' => true, 'edit_members' => true, 'send_messages' => true, 'manage_ministries' => true, 'archive_members' => true, 'keep_open' => true, 'take_attendance' => true, 'add_members' => true]);
        $this->actingAs($admin)->postJson('/api/gatherings/'.Str::uuid(), ['details_sent' => true, 'title' => 'Sunday service', 'held_on' => now()->toDateString()])
            ->assertCreated();
    }

    public function test_phones_learn_about_changed_permissions_on_their_next_sync(): void
    {
        $admin = $this->admin();
        $worker = $this->worker();

        $this->actingAs($worker)->getJson('/api/sync')->assertJsonPath('user.can.edit_members', false);

        $this->actingAs($admin)->putJson("/api/workers/{$worker->id}", ['permissions' => ['edit_members']]);

        $this->actingAs($worker->fresh())->getJson('/api/sync')
            ->assertJsonPath('user.can.edit_members', true)
            ->assertJsonPath('user.can.manage', false)
            ->assertJsonPath('user.can.send_messages', false);
    }

    public function test_a_demoted_admin_keeps_only_the_worker_permissions_chosen(): void
    {
        $admin = $this->admin();
        $other = User::factory()->create(['role' => 'admin', 'permissions' => ['send_messages']]);

        $this->actingAs($admin)->putJson("/api/workers/{$other->id}", ['role' => 'worker', 'permissions' => ['send_messages']])
            ->assertOk()
            ->assertJsonPath('worker.role', 'worker')
            ->assertJsonPath('worker.permissions', ['send_messages']);
        $this->assertFalse($other->fresh()->hasPermission('edit_members'));
    }
}
