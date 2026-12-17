<?php

namespace Tests\Feature;

use App\Models\Gathering;
use App\Models\Member;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private Service $first;

    protected function setUp(): void
    {
        parent::setUp();
        $this->first = Service::create(['name' => 'First service']);
    }

    private function person(string $first): Member
    {
        return Member::create(['first_name' => $first, 'last_name' => 'Mensah', 'gender' => 'female']);
    }

    /** A worker who ushers at First service. */
    private function usher(): User
    {
        $usher = User::factory()->create(['role' => 'worker']);
        $this->first->ushers()->attach($usher);

        return $usher;
    }

    private function details(array $overrides = []): array
    {
        return [
            'details_sent' => true,
            'title' => 'First service',
            'service_id' => $this->first->id,
            'held_on' => now()->toDateString(),
            ...$overrides,
        ];
    }

    private function marks(array $present, array $absent = [], bool $theirs = false): array
    {
        return [
            ...array_map(fn (Member $m) => ['member_id' => $m->id, 'present' => true], $present),
            ...array_map(fn (Member $m) => ['member_id' => $m->id, 'present' => false, 'theirs' => $theirs], $absent),
        ];
    }

    public function test_an_usher_can_start_a_list_and_mark_people_present(): void
    {
        $usher = $this->usher();
        [$ama, $esi] = [$this->person('Ama'), $this->person('Esi')];
        $id = (string) Str::uuid();

        $this->actingAs($usher)
            ->postJson("/api/gatherings/{$id}", $this->details(['device_id' => 'phone-1', 'visitors_mine' => 3, 'marks' => $this->marks([$ama, $esi])]))
            ->assertCreated()
            ->assertJsonPath('gathering.title', 'First service')
            ->assertJsonPath('gathering.service_id', $this->first->id)
            ->assertJsonPath('gathering.visitor_count', 3)
            ->assertJsonPath('gathering.visitor_counts.phone-1', 3)
            ->assertJsonCount(2, 'gathering.present_ids');
    }

    public function test_two_phones_marking_the_same_service_add_up(): void
    {
        [$usher1, $usher2] = [$this->usher(), $this->usher()];
        [$ama, $esi, $kofi] = [$this->person('Ama'), $this->person('Esi'), $this->person('Kofi')];
        $id = (string) Str::uuid();

        // Both phones started the list offline, so both send its details.
        $this->actingAs($usher2)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$kofi])]))->assertCreated();
        $this->actingAs($usher1)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$ama, $esi])]))->assertOk();

        $this->assertEqualsCanonicalizing([$ama->id, $esi->id, $kofi->id], Gathering::find($id)->toSyncArray()['present_ids']);
    }

    public function test_visitors_counted_at_two_doors_add_up(): void
    {
        [$left, $right] = [$this->usher(), $this->usher()];
        $id = (string) Str::uuid();

        $this->actingAs($left)->postJson("/api/gatherings/{$id}", $this->details(['device_id' => 'left-door', 'visitors_mine' => 5]))->assertCreated();
        $this->actingAs($right)->postJson("/api/gatherings/{$id}", $this->details(['device_id' => 'right-door', 'visitors_mine' => 3]))
            ->assertOk()
            ->assertJsonPath('gathering.visitor_count', 8);

        // Sending the same count again (a retry after a dropped connection) changes nothing.
        $this->actingAs($right)->postJson("/api/gatherings/{$id}", ['device_id' => 'right-door', 'visitors_mine' => 3])
            ->assertJsonPath('gathering.visitor_count', 8);

        // The right door miscounted one.
        $this->actingAs($right)->postJson("/api/gatherings/{$id}", ['device_id' => 'right-door', 'visitors_mine' => 2])
            ->assertJsonPath('gathering.visitor_count', 7);
    }

    public function test_a_phone_on_the_old_app_sets_the_whole_visitor_count(): void
    {
        [$left, $old] = [$this->usher(), $this->usher()];
        $id = (string) Str::uuid();

        $this->actingAs($left)->postJson("/api/gatherings/{$id}", $this->details(['device_id' => 'left-door', 'visitors_mine' => 5]));
        $this->actingAs($old)->postJson("/api/gatherings/{$id}", ['visitor_count' => 6])->assertJsonPath('gathering.visitor_count', 6);
    }

    public function test_undoing_a_tap_removes_only_your_own_mark(): void
    {
        [$esi, $kofi] = [$this->usher(), $this->usher()];
        $abena = $this->person('Abena');
        $id = (string) Str::uuid();

        // Esi marks Abena. Kofi's phone hasn't heard yet: he taps her by mistake and undoes it.
        $this->actingAs($esi)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$abena])]))->assertCreated();
        $this->actingAs($kofi)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([], [$abena])]))
            ->assertOk()
            ->assertJsonPath('gathering.present_ids', [$abena->id])
            ->assertJsonPath("gathering.marked.{$abena->id}.0", $esi->id)
            ->assertJsonPath("gathering.markers.{$esi->id}", $esi->name);

        // Once his phone shows Esi's mark, unticking her is a real correction.
        $this->actingAs($kofi)->postJson("/api/gatherings/{$id}", ['marks' => $this->marks([], [$abena], theirs: true)])
            ->assertJsonPath('gathering.present_ids', []);
    }

    public function test_unmarking_someone_removes_only_them(): void
    {
        $usher = $this->usher();
        [$ama, $esi] = [$this->person('Ama'), $this->person('Esi')];
        $id = (string) Str::uuid();

        $this->actingAs($usher)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$ama, $esi])]));
        $this->actingAs($usher)->postJson("/api/gatherings/{$id}", ['marks' => $this->marks([], [$esi])])
            ->assertOk()
            ->assertJsonPath('gathering.present_ids', [$ama->id]);
    }

    public function test_sending_the_same_marks_twice_is_harmless(): void
    {
        $usher = $this->usher();
        $ama = $this->person('Ama');
        $id = (string) Str::uuid();
        $payload = $this->details(['marks' => $this->marks([$ama])]);

        $this->actingAs($usher)->postJson("/api/gatherings/{$id}", $payload)->assertCreated();
        $this->actingAs($usher)->postJson("/api/gatherings/{$id}", $payload)->assertOk()->assertJsonCount(1, 'gathering.present_ids');
    }

    public function test_a_new_list_needs_a_name_and_date_and_cannot_be_in_the_future(): void
    {
        $usher = $this->usher();

        $this->actingAs($usher)->postJson('/api/gatherings/'.Str::uuid(), ['marks' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title');

        $this->actingAs($usher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['held_on' => now()->addDays(5)->toDateString()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('held_on');
    }

    public function test_people_deleted_meanwhile_are_ignored(): void
    {
        $usher = $this->usher();
        $ama = $this->person('Ama');
        $gone = $this->person('Gone');
        $gone->delete();

        $this->actingAs($usher)
            ->postJson('/api/gatherings/'.Str::uuid(), $this->details(['marks' => $this->marks([$ama, $gone])]))
            ->assertCreated()
            ->assertJsonPath('gathering.present_ids', [$ama->id]);
    }

    public function test_only_its_ushers_mark_a_service(): void
    {
        $second = Service::create(['name' => 'Second service']);
        $usher = $this->usher();
        $other = User::factory()->create(['role' => 'worker']);

        $this->actingAs($other)->postJson('/api/gatherings/'.Str::uuid(), $this->details())
            ->assertForbidden()
            ->assertJsonPath('message', "You haven't been assigned to mark First service. Ask an administrator.");
        $this->actingAs($usher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['service_id' => $second->id]))->assertForbidden();

        // Lists that aren't a service's (a one-off event) are for administrators.
        $this->actingAs($usher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['service_id' => null, 'title' => 'Harvest']))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/gatherings/'.Str::uuid(), $this->details(['service_id' => null, 'title' => 'Harvest']))
            ->assertCreated();
    }

    public function test_an_usher_of_a_church_marks_each_of_its_parts_but_not_the_church_itself(): void
    {
        $saved = Service::create(['name' => 'Saved Church']);
        $k = Service::create(['name' => 'K church', 'parent_id' => $saved->id]);
        $j = Service::create(['name' => 'J church', 'parent_id' => $saved->id]);
        $savedUsher = User::factory()->create(['role' => 'worker']);
        $saved->ushers()->attach($savedUsher);
        $kUsher = User::factory()->create(['role' => 'worker']);
        $k->ushers()->attach($kUsher);

        $this->actingAs($savedUsher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['service_id' => $j->id]))->assertCreated();
        $this->actingAs($kUsher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['service_id' => $k->id]))
            ->assertCreated()
            ->assertJsonPath('gathering.title', 'K church');
        $this->actingAs($kUsher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['service_id' => $j->id]))->assertForbidden();
        $this->actingAs($savedUsher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['service_id' => $saved->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('service_id');
    }

    public function test_an_usher_can_mark_someone_from_another_service(): void
    {
        $second = Service::create(['name' => 'Second service']);
        $kwame = $this->person('Kwame');
        $second->members()->attach($kwame);

        $this->actingAs($this->usher())
            ->postJson('/api/gatherings/'.Str::uuid(), $this->details(['marks' => $this->marks([$kwame])]))
            ->assertCreated()
            ->assertJsonPath('gathering.present_ids', [$kwame->id]);
    }

    public function test_only_administrators_delete_a_list_and_phones_hear_about_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $usher = $this->usher();
        $id = (string) Str::uuid();
        $this->actingAs($usher)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$this->person('Ama')])]))->assertCreated();

        $this->travel(5)->seconds();
        $since = $this->actingAs($admin)->getJson('/api/sync')->json('server_time');
        $this->travel(5)->seconds();

        $this->actingAs($usher)->deleteJson("/api/gatherings/{$id}")->assertForbidden();
        $this->actingAs($admin)->deleteJson("/api/gatherings/{$id}")->assertNoContent();

        $gatherings = $this->actingAs($usher)->getJson('/api/sync?since='.urlencode($since))->json('gatherings');
        $this->assertSame($id, $gatherings[0]['id']);
        $this->assertNotNull($gatherings[0]['deleted_at']);
    }

    public function test_sync_sends_attendance_with_who_came_and_who_marked_them(): void
    {
        $usher = $this->usher();
        $ama = $this->person('Ama');
        $this->actingAs($usher)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['marks' => $this->marks([$ama])]));

        $this->actingAs($usher)->getJson('/api/sync')
            ->assertOk()
            ->assertJsonPath('gatherings.0.present_ids', [$ama->id])
            ->assertJsonPath("gatherings.0.marked.{$ama->id}.0", $usher->id)
            ->assertJsonPath("gatherings.0.markers.{$usher->id}", $usher->name)
            ->assertJsonPath('services.0.name', 'First service')
            ->assertJsonPath('services.0.ushers.0.id', $usher->id);
    }

    public function test_marks_and_visitors_from_before_the_update_still_count(): void
    {
        $id = (string) Str::uuid();
        Gathering::forceCreate(['id' => $id, 'title' => 'Sunday service', 'held_on' => now()->toDateString(), 'visitor_count' => 4]);
        DB::table('gathering_visitors')->insert(['gathering_id' => $id, 'device_id' => 'before-update', 'count' => 4]);
        $ama = $this->person('Ama');
        DB::table('gathering_member')->insert(['gathering_id' => $id, 'member_id' => $ama->id]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson("/api/gatherings/{$id}", ['device_id' => 'office', 'visitors_mine' => 1])
            ->assertJsonPath('gathering.visitor_count', 5)
            ->assertJsonPath("gathering.marked.{$ama->id}", [null, null]);

        // A mark from before the app said who made it can be undone by anyone allowed to mark.
        $this->actingAs($admin)->postJson("/api/gatherings/{$id}", ['marks' => $this->marks([], [$ama])])
            ->assertJsonPath('gathering.present_ids', []);
    }

    public function test_phones_get_the_message_for_people_who_are_missed(): void
    {
        config(['nachal.missing_after_weeks' => 4, 'nachal.missed_text' => 'Hello {name}, we miss you.']);

        $this->actingAs(User::factory()->create(['role' => 'worker']))->getJson('/api/sync')
            ->assertOk()
            ->assertJsonPath('options.missing_after_weeks', 4)
            ->assertJsonPath('options.missed_text', 'Hello {name}, we miss you.');
    }
}
