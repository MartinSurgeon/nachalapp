<?php

namespace Tests\Feature;

use App\Models\Gathering;
use App\Models\Member;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Services and churches with days and times: marking opens an hour before the start and closes
 * at the end, unless someone allowed keeps the list open longer. Sunday 20 December 2026 is a Sunday.
 */
class ServiceTimesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Service $first;

    private User $usher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->first = Service::create(['name' => 'First service', 'days' => '0', 'starts_at' => '07:00', 'ends_at' => '09:30']);
        $this->usher = User::factory()->create(['role' => 'worker', 'name' => 'Esi Usher']);
        $this->first->ushers()->attach($this->usher);
    }

    private function person(string $first): Member
    {
        return Member::create(['first_name' => $first, 'last_name' => 'Mensah', 'gender' => 'female']);
    }

    private function at(string $time): Carbon
    {
        $this->travelTo(Carbon::parse($time));

        return now();
    }

    /** An upload from a phone, saying when it was sent by its own clock (the right time unless given). */
    private function send(User $user, string $id, array $body, ?Carbon $phoneNow = null): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/gatherings/{$id}", ['sent_at' => ($phoneNow ?? now())->toIso8601String(), ...$body]);
    }

    private function start(Service $service, string $date = '2026-12-20', ?Carbon $startedAt = null): array
    {
        return [
            'details_sent' => true,
            'title' => $service->name,
            'service_id' => $service->id,
            'held_on' => $date,
            'started_at' => ($startedAt ?? now())->toIso8601String(),
        ];
    }

    private function mark(Member $member, ?Carbon $at = null, bool $present = true): array
    {
        return ['member_id' => $member->id, 'present' => $present, 'at' => ($at ?? now())->toIso8601String()];
    }

    private function presentAt(string $id): array
    {
        return DB::table('gathering_member')->where('gathering_id', $id)->pluck('member_id')->sort()->values()->all();
    }

    public function test_an_admin_gives_a_service_its_days_and_times(): void
    {
        $second = Service::create(['name' => 'Second service']);

        $this->actingAs($this->admin)->putJson("/api/services/{$second->id}", ['days' => [0, 3, 0], 'starts_at' => '10:00', 'ends_at' => '12:30'])
            ->assertOk()
            ->assertJsonPath('service.days', [0, 3])
            ->assertJsonPath('service.starts_at', '10:00')
            ->assertJsonPath('service.ends_at', '12:30');

        // Every day is the same as any day.
        $this->actingAs($this->admin)->putJson("/api/services/{$second->id}", ['days' => [0, 1, 2, 3, 4, 5, 6], 'starts_at' => '10:00', 'ends_at' => '12:30'])
            ->assertOk()->assertJsonPath('service.days', []);

        $this->actingAs($this->admin)->putJson("/api/services/{$second->id}", ['starts_at' => '10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ends_at' => 'Choose when it ends.']);
        $this->actingAs($this->admin)->putJson("/api/services/{$second->id}", ['starts_at' => '10:00', 'ends_at' => '10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->actingAs($this->admin)->putJson("/api/services/{$second->id}", ['days' => [7], 'starts_at' => '10:00', 'ends_at' => '11:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('days.0');

        // Workers can't change them.
        $this->actingAs($this->usher)->putJson("/api/services/{$second->id}", ['starts_at' => '06:00', 'ends_at' => '07:00'])->assertForbidden();

        // Phones get them, and when marking opens.
        $sync = $this->actingAs($this->usher)->getJson('/api/sync')->assertOk();
        $services = collect($sync->json('services'))->keyBy('name');
        $this->assertSame([0], $services['First service']['days']);
        $this->assertSame('07:00', $services['First service']['starts_at']);
        $this->assertSame('09:30', $services['First service']['ends_at']);
        $this->assertSame(60, $sync->json('options.marking_opens_before'));

        // Taking the start time away takes them all away: it can be marked any time again.
        $this->actingAs($this->admin)->putJson("/api/services/{$second->id}", ['starts_at' => null])
            ->assertOk()
            ->assertJsonPath('service.days', [])
            ->assertJsonPath('service.starts_at', null)
            ->assertJsonPath('service.ends_at', null);
    }

    public function test_marking_opens_an_hour_before_it_starts_and_closes_when_it_ends(): void
    {
        [$ama, $kofi, $yaw] = [$this->person('Ama'), $this->person('Kofi'), $this->person('Yaw')];
        $id = (string) Str::uuid();

        $this->at('2026-12-20 05:59');
        $this->send($this->usher, $id, $this->start($this->first))
            ->assertForbidden()
            ->assertJsonPath('message', "First service wasn't open for marking then: it opens an hour before it starts and closes when it ends. An administrator can keep it open longer.");
        $this->assertNull(Gathering::find($id));

        $this->at('2026-12-20 06:00');
        $this->send($this->usher, $id, [...$this->start($this->first), 'marks' => [$this->mark($ama)]])->assertCreated()->assertJsonMissingPath('late');

        $this->at('2026-12-20 09:30');
        $this->send($this->usher, $id, ['marks' => [$this->mark($kofi)]])->assertOk()->assertJsonMissingPath('late');

        // A minute after it ends: neither marking nor unmarking counts.
        $this->at('2026-12-20 09:31');
        $this->send($this->usher, $id, ['marks' => [$this->mark($yaw), $this->mark($ama, present: false)]])
            ->assertOk()
            ->assertJsonPath('late', 2);
        $this->assertSame(collect([$ama->id, $kofi->id])->sort()->values()->all(), $this->presentAt($id));

        // Administrators can always put a list right.
        $this->at('2026-12-21 10:00');
        $this->send($this->admin, $id, ['marks' => [$this->mark($yaw)]])->assertOk()->assertJsonMissingPath('late');
        $this->assertContains($yaw->id, $this->presentAt($id));
    }

    public function test_marks_made_during_the_service_count_when_they_upload_later(): void
    {
        $ama = $this->person('Ama');
        $id = (string) Str::uuid();
        $this->at('2026-12-20 13:00');

        // The phone was offline all morning: started at 8:00, Ama marked at 8:05.
        $this->send($this->usher, $id, [
            ...$this->start($this->first, startedAt: Carbon::parse('2026-12-20 08:00')),
            'marks' => [$this->mark($ama, Carbon::parse('2026-12-20 08:05'))],
        ])->assertCreated()->assertJsonMissingPath('late');

        $this->assertSame([$ama->id], $this->presentAt($id));
        // "Marked by Esi at 8:05am": when she was marked, not when the phone found a connection.
        $markedAt = DB::table('gathering_member')->where('gathering_id', $id)->value('marked_at');
        $this->assertSame('2026-12-20 08:05:00', Carbon::parse($markedAt)->format('Y-m-d H:i:s'));
    }

    public function test_a_phone_with_a_wrong_clock_is_put_right(): void
    {
        [$ama, $kofi] = [$this->person('Ama'), $this->person('Kofi')];
        $id = (string) Str::uuid();

        // Really 8:00, but this phone says 11:00: what it did "at 11:00" happened at 8:00.
        $this->at('2026-12-20 08:00');
        $ahead = Carbon::parse('2026-12-20 11:00');
        $this->send($this->usher, $id, [...$this->start($this->first, startedAt: $ahead), 'marks' => [$this->mark($ama, $ahead)]], $ahead)
            ->assertCreated()->assertJsonMissingPath('late');

        // Really 11:00 (closed), but this phone says 9:00.
        $this->at('2026-12-20 11:00');
        $behind = Carbon::parse('2026-12-20 09:00');
        $this->send($this->usher, $id, ['marks' => [$this->mark($kofi, $behind)]], $behind)->assertOk()->assertJsonPath('late', 1);

        $this->assertSame([$ama->id], $this->presentAt($id));
    }

    public function test_it_is_closed_on_days_it_is_not_held(): void
    {
        $this->at('2026-12-21 08:00');
        $this->send($this->usher, (string) Str::uuid(), $this->start($this->first, '2026-12-21'))->assertForbidden();

        // Its list from yesterday is closed too.
        $this->send($this->usher, (string) Str::uuid(), $this->start($this->first, '2026-12-20'))->assertForbidden();
    }

    public function test_someone_allowed_keeps_it_open_longer(): void
    {
        [$ama, $kofi, $yaw] = [$this->person('Ama'), $this->person('Kofi'), $this->person('Yaw')];
        $keeper = User::factory()->create(['role' => 'worker', 'name' => 'Kwame Head', 'permissions' => ['keep_open']]);
        $this->first->ushers()->attach($keeper);
        $this->actingAs($keeper)->getJson('/api/me')->assertJsonPath('user.can.keep_open', true);
        $this->actingAs($this->usher)->getJson('/api/me')->assertJsonPath('user.can.keep_open', false);

        $id = (string) Str::uuid();
        $this->at('2026-12-20 08:00');
        $this->send($this->usher, $id, [...$this->start($this->first), 'marks' => [$this->mark($ama)]])->assertCreated();

        // The service runs late: at 9:20 Kwame keeps it open until 10:30.
        $this->at('2026-12-20 09:20');
        $this->send($keeper, $id, ['keep_open_until' => '2026-12-20T10:30:00+00:00', 'keep_open_at' => now()->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('gathering.kept_open.until', '2026-12-20T10:30:00+00:00')
            ->assertJsonPath('gathering.kept_open.by', $keeper->id)
            ->assertJsonPath('gathering.kept_open.name', 'Kwame Head');

        // Anyone who marks it can carry on until then.
        $this->at('2026-12-20 10:15');
        $this->send($this->usher, $id, ['marks' => [$this->mark($kofi)]])->assertOk()->assertJsonMissingPath('late');

        // Someone without the switch can't keep it open: that part is ignored, and their late mark too.
        $this->at('2026-12-20 10:45');
        $this->send($this->usher, $id, [
            'keep_open_until' => '2026-12-20T12:00:00+00:00',
            'keep_open_at' => now()->toIso8601String(),
            'marks' => [$this->mark($yaw)],
        ])->assertOk()->assertJsonPath('late', 1)->assertJsonPath('gathering.kept_open.until', '2026-12-20T10:30:00+00:00');
        $this->assertSame(collect([$ama->id, $kofi->id])->sort()->values()->all(), $this->presentAt($id));

        // On Tuesday, Kwame opens it again for an hour to add Yaw, who was missed.
        $this->at('2026-12-22 18:00');
        $this->send($keeper, $id, [
            'keep_open_until' => '2026-12-22T19:00:00+00:00',
            'keep_open_at' => now()->toIso8601String(),
            'marks' => [$this->mark($yaw)],
        ])->assertOk()->assertJsonMissingPath('late');
        $this->assertContains($yaw->id, $this->presentAt($id));

        // Phones hear about it when they sync.
        $synced = collect($this->actingAs($this->usher)->getJson('/api/sync')->json('gatherings'))->firstWhere('id', $id);
        $this->assertSame('2026-12-22T19:00:00+00:00', $synced['kept_open']['until']);
        $this->assertSame('Kwame Head', $synced['kept_open']['name']);
    }

    public function test_the_switch_works_only_for_services_they_mark(): void
    {
        $second = Service::create(['name' => 'Second service', 'days' => '0', 'starts_at' => '10:00', 'ends_at' => '12:00']);
        $keeper = User::factory()->create(['role' => 'worker', 'permissions' => ['keep_open']]);
        $second->ushers()->attach($keeper);

        $this->at('2026-12-20 13:00');
        $id = (string) Str::uuid();
        // Not assigned to First service, so they can't mark it, let alone keep it open.
        $this->send($keeper, $id, [...$this->start($this->first), 'keep_open_until' => '2026-12-20T14:00:00+00:00', 'keep_open_at' => now()->toIso8601String()])
            ->assertForbidden();

        // A ministry leader allowed to keep lists open, assigned to mark First service.
        $leader = User::factory()->create(['role' => 'leader', 'permissions' => ['take_attendance', 'keep_open']]);
        $this->first->ushers()->attach($leader);
        $this->send($leader, $id, [...$this->start($this->first), 'keep_open_until' => '2026-12-20T14:00:00+00:00', 'keep_open_at' => now()->toIso8601String()])
            ->assertCreated()
            ->assertJsonPath('gathering.kept_open.until', '2026-12-20T14:00:00+00:00');
    }

    public function test_the_latest_choice_to_keep_it_open_wins(): void
    {
        $keeper = User::factory()->create(['role' => 'worker', 'permissions' => ['keep_open']]);
        $this->first->ushers()->attach($keeper);
        $id = (string) Str::uuid();

        $this->at('2026-12-20 10:00');
        $this->send($keeper, $id, [...$this->start($this->first), 'keep_open_until' => '2026-12-20T13:00:00+00:00', 'keep_open_at' => now()->toIso8601String()])
            ->assertCreated();

        // The administrator chose "until 10:30" at 9:50 on a phone that was offline: it arrives late, and loses.
        $this->send($this->admin, $id, ['keep_open_until' => '2026-12-20T10:30:00+00:00', 'keep_open_at' => '2026-12-20T09:50:00+00:00'])
            ->assertOk()->assertJsonPath('gathering.kept_open.until', '2026-12-20T13:00:00+00:00');

        // A newer choice replaces it, even a shorter one.
        $this->at('2026-12-20 10:10');
        $this->send($this->admin, $id, ['keep_open_until' => '2026-12-20T11:00:00+00:00', 'keep_open_at' => now()->toIso8601String()])
            ->assertOk()->assertJsonPath('gathering.kept_open.until', '2026-12-20T11:00:00+00:00');

        // At most a day from now.
        $this->send($this->admin, $id, ['keep_open_until' => '2026-12-25T10:00:00+00:00', 'keep_open_at' => now()->toIso8601String()])
            ->assertOk()->assertJsonPath('gathering.kept_open.until', '2026-12-21T10:10:00+00:00');
    }

    public function test_a_service_that_ends_after_midnight(): void
    {
        $allNight = Service::create(['name' => 'All-night service', 'days' => '5', 'starts_at' => '21:00', 'ends_at' => '05:00']);
        $allNight->ushers()->attach($this->usher);
        [$ama, $kofi] = [$this->person('Ama'), $this->person('Kofi')];
        $id = (string) Str::uuid();

        // Friday 25 December from 8pm, until 5am on Saturday.
        $this->at('2026-12-25 20:00');
        $this->send($this->usher, $id, $this->start($allNight, '2026-12-25'))->assertCreated();
        $this->at('2026-12-26 04:59');
        $this->send($this->usher, $id, ['marks' => [$this->mark($ama)]])->assertOk()->assertJsonMissingPath('late');
        $this->at('2026-12-26 05:01');
        $this->send($this->usher, $id, ['marks' => [$this->mark($kofi)]])->assertOk()->assertJsonPath('late', 1);
    }

    public function test_a_part_uses_its_churchs_times_unless_it_has_its_own(): void
    {
        $saved = Service::create(['name' => 'Saved Church', 'days' => '0', 'starts_at' => '09:30', 'ends_at' => '12:00']);
        $k = Service::create(['name' => 'K church', 'parent_id' => $saved->id]);
        $l = Service::create(['name' => 'L church', 'parent_id' => $saved->id, 'days' => '0', 'starts_at' => '10:00', 'ends_at' => '11:00']);
        $saved->ushers()->attach($this->usher);
        $ama = $this->person('Ama');

        $this->at('2026-12-20 08:40');
        $kList = (string) Str::uuid();
        $this->send($this->usher, $kList, [...$this->start($k), 'marks' => [$this->mark($ama)]])->assertCreated()->assertJsonMissingPath('late');
        $this->send($this->usher, (string) Str::uuid(), $this->start($l))->assertForbidden();

        $this->at('2026-12-20 12:01');
        $this->send($this->usher, $kList, ['marks' => [$this->mark($ama, present: false)]])->assertOk()->assertJsonPath('late', 1);
    }

    public function test_lists_without_set_times_and_the_older_app_are_not_held_to_times(): void
    {
        $midweek = Service::create(['name' => 'Midweek service', 'open' => true]);
        $midweek->ushers()->attach($this->usher);
        $ama = $this->person('Ama');

        $this->at('2026-12-23 23:00');
        $this->send($this->usher, (string) Str::uuid(), [...$this->start($midweek, '2026-12-23'), 'marks' => [$this->mark($ama)]])
            ->assertCreated()->assertJsonMissingPath('late');

        // The app from before set times says nothing about when: its marks are kept.
        $this->at('2026-12-20 11:00');
        $this->actingAs($this->usher)->postJson('/api/gatherings/'.Str::uuid(), [
            'details_sent' => true, 'title' => 'First service', 'service_id' => $this->first->id, 'held_on' => '2026-12-20',
            'marks' => [['member_id' => $ama->id, 'present' => true]],
        ])->assertCreated()->assertJsonMissingPath('late');
    }

    public function test_visitors_counted_after_it_closed_do_not_count(): void
    {
        $id = (string) Str::uuid();
        $this->at('2026-12-20 09:00');
        $this->send($this->usher, $id, [...$this->start($this->first), 'device_id' => 'phone-1', 'visitors_mine' => 3, 'visitors_at' => now()->toIso8601String()])
            ->assertCreated()->assertJsonPath('gathering.visitor_count', 3);

        $this->at('2026-12-20 10:00');
        $this->send($this->usher, $id, ['device_id' => 'phone-1', 'visitors_mine' => 5, 'visitors_at' => now()->toIso8601String()])
            ->assertOk()->assertJsonPath('gathering.visitor_count', 3);
    }
}
