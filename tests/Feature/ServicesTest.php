<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Ministry;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServicesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function person(string $first): Member
    {
        return Member::create(['first_name' => $first, 'last_name' => 'Owusu', 'gender' => 'male']);
    }

    public function test_an_admin_sets_up_a_church_with_parts_and_ushers(): void
    {
        $esi = User::factory()->create(['role' => 'worker', 'name' => 'Esi Usher']);
        $children = Ministry::create(['name' => 'Children']);

        $saved = $this->actingAs($this->admin)->postJson('/api/services', ['name' => 'Saved Church'])
            ->assertCreated()
            ->assertJsonPath('service.open', false)
            ->json('service');

        $this->actingAs($this->admin)
            ->postJson('/api/services', ['name' => 'K church', 'parent_id' => $saved['id'], 'ministry_ids' => [$children->id], 'usher_ids' => [$esi->id, $this->admin->id]])
            ->assertCreated()
            ->assertJsonPath('service.parent_id', $saved['id'])
            ->assertJsonPath('service.ministry_ids', [$children->id])
            // Administrators mark everything already, so they aren't listed as ushers.
            ->assertJsonPath('service.ushers', [['id' => $esi->id, 'name' => 'Esi Usher']]);

        // A part's name only has to differ from the other parts of the same church.
        $this->actingAs($this->admin)->postJson('/api/services', ['name' => 'K church', 'parent_id' => $saved['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->actingAs($this->admin)->postJson('/api/services', ['name' => 'K church'])->assertCreated();
    }

    public function test_only_administrators_set_up_services(): void
    {
        $worker = User::factory()->create(['role' => 'worker', 'permissions' => ['manage_ministries', 'edit_members']]);
        $service = Service::create(['name' => 'First service']);

        $this->actingAs($worker)->postJson('/api/services', ['name' => 'Second service'])->assertForbidden();
        $this->actingAs($worker)->putJson("/api/services/{$service->id}", ['name' => 'Early service'])->assertForbidden();
        $this->actingAs($worker)->postJson("/api/services/{$service->id}/people", ['add' => []])->assertForbidden();
        $this->actingAs($worker)->deleteJson("/api/services/{$service->id}")->assertForbidden();
    }

    public function test_putting_people_in_a_service_reaches_their_phones(): void
    {
        $service = Service::create(['name' => 'First service']);
        [$kwame, $ama] = [$this->person('Kwame'), $this->person('Ama')];
        $usher = User::factory()->create(['role' => 'worker']);

        $this->travel(5)->seconds();
        $since = $this->actingAs($usher)->getJson('/api/sync')->json('server_time');
        $this->travel(5)->seconds();

        $this->actingAs($this->admin)->postJson("/api/services/{$service->id}/people", ['add' => [$kwame->id, $ama->id]])->assertOk();
        $this->actingAs($this->admin)->postJson("/api/services/{$service->id}/people", ['remove' => [$ama->id]])->assertOk();

        $members = collect($this->actingAs($usher)->getJson('/api/sync?since='.urlencode($since))->json('members'))->keyBy('first_name');
        $this->assertSame([$service->id], $members['Kwame']['service_ids']);
        $this->assertSame([], $members['Ama']['service_ids']);
    }

    public function test_a_church_with_parts_has_no_people_or_list_of_its_own(): void
    {
        $saved = Service::create(['name' => 'Saved Church']);
        Service::create(['name' => 'J church', 'parent_id' => $saved->id]);
        $kofi = $this->person('Kofi');

        $this->actingAs($this->admin)->postJson("/api/services/{$saved->id}/people", ['add' => [$kofi->id]])
            ->assertUnprocessable();
        $this->actingAs($this->admin)->deleteJson("/api/services/{$saved->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('service');

        // A part can't have parts of its own.
        $part = Service::where('name', 'J church')->first();
        $this->actingAs($this->admin)->postJson('/api/services', ['name' => 'Class 1', 'parent_id' => $part->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    }

    public function test_the_member_form_sets_which_services_someone_goes_to(): void
    {
        $first = Service::create(['name' => 'First service']);
        $saved = Service::create(['name' => 'Saved Church']);
        $k = Service::create(['name' => 'K church', 'parent_id' => $saved->id]);
        $editor = User::factory()->create(['role' => 'worker', 'permissions' => ['edit_members']]);
        $id = (string) Str::uuid();
        $data = ['first_name' => 'Yaw', 'last_name' => 'Boateng', 'gender' => 'male'];

        $this->actingAs($editor)->postJson("/api/members/{$id}", [...$data, 'services_sent' => true, 'service_ids' => [$first->id, $k->id, $saved->id]])
            ->assertCreated()
            ->assertJsonPath('member.service_ids', [$first->id, $k->id]);

        // An edit that didn't change services leaves them as they are.
        $this->actingAs($editor)->postJson("/api/members/{$id}", [...$data, 'last_name' => 'Asante'])
            ->assertJsonPath('member.service_ids', [$first->id, $k->id]);
    }

    public function test_a_removed_worker_stops_being_an_usher(): void
    {
        $service = Service::create(['name' => 'First service']);
        $esi = User::factory()->create(['role' => 'worker']);
        $service->ushers()->attach($esi);

        $this->actingAs($this->admin)->deleteJson("/api/workers/{$esi->id}")->assertNoContent();

        $this->assertSame([], $service->fresh('ushers')->toSyncArray()['ushers']);
    }

    public function test_deleting_a_service_keeps_its_lists(): void
    {
        $service = Service::create(['name' => 'Second service']);
        $ama = $this->person('Ama');
        $service->members()->attach($ama);
        $listId = (string) Str::uuid();
        $this->actingAs($this->admin)->postJson("/api/gatherings/{$listId}", [
            'details_sent' => true, 'title' => 'Second service', 'service_id' => $service->id, 'held_on' => now()->toDateString(),
            'marks' => [['member_id' => $ama->id, 'present' => true]],
        ])->assertCreated();

        $this->actingAs($this->admin)->deleteJson("/api/services/{$service->id}")->assertNoContent();

        $this->actingAs($this->admin)->getJson('/api/sync')
            ->assertJsonPath('gatherings.0.present_ids', [$ama->id])
            ->assertJsonPath('services', [])
            ->assertJsonPath('members.0.service_ids', []);
    }
}
