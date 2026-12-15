<?php

namespace Tests\Feature;

use App\Models\Gathering;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $first): Member
    {
        return Member::create(['first_name' => $first, 'last_name' => 'Mensah', 'gender' => 'female']);
    }

    private function details(array $overrides = []): array
    {
        return [
            'details_sent' => true,
            'title' => 'Sunday service',
            'held_on' => now()->toDateString(),
            ...$overrides,
        ];
    }

    private function marks(array $present, array $absent = []): array
    {
        return [
            ...array_map(fn (Member $m) => ['member_id' => $m->id, 'present' => true], $present),
            ...array_map(fn (Member $m) => ['member_id' => $m->id, 'present' => false], $absent),
        ];
    }

    public function test_a_worker_can_start_a_list_and_mark_people_present(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);
        [$ama, $esi] = [$this->person('Ama'), $this->person('Esi')];
        $id = (string) Str::uuid();

        $this->actingAs($worker)
            ->postJson("/api/gatherings/{$id}", $this->details(['visitor_count' => 3, 'marks' => $this->marks([$ama, $esi])]))
            ->assertCreated()
            ->assertJsonPath('gathering.title', 'Sunday service')
            ->assertJsonPath('gathering.visitor_count', 3)
            ->assertJsonCount(2, 'gathering.present_ids');
    }

    public function test_two_phones_marking_the_same_service_add_up(): void
    {
        $usher1 = User::factory()->create(['role' => 'worker']);
        $usher2 = User::factory()->create(['role' => 'worker']);
        [$ama, $esi, $kofi] = [$this->person('Ama'), $this->person('Esi'), $this->person('Kofi')];
        $id = (string) Str::uuid();

        // Both phones started the list offline, so both send its details. Only the second counted visitors.
        $this->actingAs($usher2)->postJson("/api/gatherings/{$id}", $this->details(['visitor_count' => 4, 'marks' => $this->marks([$kofi])]))->assertCreated();
        $this->actingAs($usher1)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$ama, $esi])]))->assertOk();

        $gathering = Gathering::find($id)->toSyncArray();
        $this->assertEqualsCanonicalizing([$ama->id, $esi->id, $kofi->id], $gathering['present_ids']);
        $this->assertSame(4, $gathering['visitor_count']);
    }

    public function test_unmarking_someone_removes_only_them(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);
        [$ama, $esi] = [$this->person('Ama'), $this->person('Esi')];
        $id = (string) Str::uuid();

        $this->actingAs($worker)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$ama, $esi])]));
        $this->actingAs($worker)->postJson("/api/gatherings/{$id}", ['marks' => $this->marks([], [$esi])])
            ->assertOk()
            ->assertJsonPath('gathering.present_ids', [$ama->id]);
    }

    public function test_sending_the_same_marks_twice_is_harmless(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);
        $ama = $this->person('Ama');
        $id = (string) Str::uuid();
        $payload = $this->details(['marks' => $this->marks([$ama])]);

        $this->actingAs($worker)->postJson("/api/gatherings/{$id}", $payload)->assertCreated();
        $this->actingAs($worker)->postJson("/api/gatherings/{$id}", $payload)->assertOk()->assertJsonCount(1, 'gathering.present_ids');
    }

    public function test_a_new_list_needs_a_name_and_date_and_cannot_be_in_the_future(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);

        $this->actingAs($worker)->postJson('/api/gatherings/'.Str::uuid(), ['marks' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title');

        $this->actingAs($worker)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['held_on' => now()->addDays(5)->toDateString()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('held_on');
    }

    public function test_people_deleted_meanwhile_are_ignored(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);
        $ama = $this->person('Ama');
        $gone = $this->person('Gone');
        $gone->delete();

        $this->actingAs($worker)
            ->postJson('/api/gatherings/'.Str::uuid(), $this->details(['marks' => $this->marks([$ama, $gone])]))
            ->assertCreated()
            ->assertJsonPath('gathering.present_ids', [$ama->id]);
    }

    public function test_only_administrators_delete_a_list_and_phones_hear_about_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $worker = User::factory()->create(['role' => 'worker']);
        $id = (string) Str::uuid();
        $this->actingAs($worker)->postJson("/api/gatherings/{$id}", $this->details(['marks' => $this->marks([$this->person('Ama')])]));

        $this->travel(5)->seconds();
        $since = $this->actingAs($admin)->getJson('/api/sync')->json('server_time');
        $this->travel(5)->seconds();

        $this->actingAs($worker)->deleteJson("/api/gatherings/{$id}")->assertForbidden();
        $this->actingAs($admin)->deleteJson("/api/gatherings/{$id}")->assertNoContent();

        $gatherings = $this->actingAs($worker)->getJson('/api/sync?since='.urlencode($since))->json('gatherings');
        $this->assertSame($id, $gatherings[0]['id']);
        $this->assertNotNull($gatherings[0]['deleted_at']);
    }

    public function test_sync_sends_attendance_with_who_came(): void
    {
        $worker = User::factory()->create(['role' => 'worker']);
        $ama = $this->person('Ama');
        $this->actingAs($worker)->postJson('/api/gatherings/'.Str::uuid(), $this->details(['marks' => $this->marks([$ama])]));

        $this->actingAs($worker)->getJson('/api/sync')
            ->assertOk()
            ->assertJsonPath('gatherings.0.present_ids', [$ama->id])
            ->assertJsonPath('options.gathering_titles.0', 'Sunday service');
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
