<?php

namespace Tests\Feature;

use App\Models\Gathering;
use App\Models\Member;
use App\Models\Ministry;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MinistryLeadersTest extends TestCase
{
    use RefreshDatabase;

    private Ministry $choir;

    private Ministry $youth;

    private Member $ama;   // in the choir

    private Member $kofi;  // in the youth

    private Member $esi;   // in both

    protected function setUp(): void
    {
        parent::setUp();
        $this->choir = Ministry::create(['name' => 'Choir']);
        $this->youth = Ministry::create(['name' => 'Youth']);
        $this->ama = $this->member('Ama', [$this->choir->id]);
        $this->kofi = $this->member('Kofi', [$this->youth->id]);
        $this->esi = $this->member('Esi', [$this->choir->id, $this->youth->id]);
    }

    private function member(string $name, array $ministryIds): Member
    {
        $member = Member::create(['first_name' => $name, 'last_name' => 'Mensah', 'gender' => 'female']);
        $member->ministries()->sync($ministryIds);

        return $member;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function leader(array $permissions = ['take_attendance'], ?array $ministryIds = null): User
    {
        $leader = User::factory()->create(['role' => 'leader', 'permissions' => $permissions, 'name' => 'Choir Leader']);
        $leader->ledMinistries()->sync($ministryIds ?? [$this->choir->id]);

        return $leader;
    }

    public function test_an_admin_makes_someone_a_leader_with_plain_switches(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->getJson('/api/workers')
            ->assertJsonPath('leader_permissions.0.label', 'Take attendance at their ministry meetings')
            ->assertJsonPath('leader_permissions.2.key', 'add_members')
            ->assertJsonPath('leader_permissions.2.label', 'Add new people');

        $this->actingAs($admin)->postJson('/api/workers', ['name' => 'Akosua', 'phone' => '0241110009', 'role' => 'leader'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ministry_ids.0', 'Choose the ministry they lead.');

        $response = $this->actingAs($admin)->postJson('/api/workers', [
            'name' => 'Akosua', 'phone' => '0241110009', 'role' => 'leader', 'ministry_ids' => [$this->choir->id],
        ])
            ->assertCreated()
            ->assertJsonPath('worker.permissions', ['take_attendance'])
            ->assertJsonPath('worker.ministry_names', ['Choir']);

        // A worker-only switch can't be given to a leader.
        $this->actingAs($admin)->putJson('/api/workers/'.$response->json('worker.id'), ['permissions' => ['archive_members', 'add_members', 'edit_members']])
            ->assertOk()
            ->assertJsonPath('worker.permissions', ['edit_members', 'add_members']);

        // Everyone sees who leads the choir.
        $this->actingAs($admin)->getJson('/api/sync')->assertJsonPath('ministries.0.leader_names', ['Akosua']);
    }

    public function test_changing_a_leader_into_a_worker_stops_them_leading(): void
    {
        $admin = $this->admin();
        $leader = $this->leader(['take_attendance', 'add_members']);

        $this->actingAs($admin)->putJson("/api/workers/{$leader->id}", ['role' => 'worker'])
            ->assertOk()
            ->assertJsonPath('worker.ministry_ids', [])
            // A worker's own usual switches (none), not the leader ones.
            ->assertJsonPath('worker.permissions', []);
        $this->assertSame(0, DB::table('ministry_leaders')->count());
    }

    public function test_a_leaders_phone_gets_only_their_members_and_ministries(): void
    {
        $leader = $this->leader();
        DB::table('member_relatives')->insert([
            ['member_id' => $this->ama->id, 'relative_id' => $this->kofi->id, 'kind' => 'sibling'],
            ['member_id' => $this->kofi->id, 'relative_id' => $this->ama->id, 'kind' => 'sibling'],
        ]);

        $sync = $this->actingAs($leader)->getJson('/api/sync')->assertOk();

        $this->assertEqualsCanonicalizing([$this->ama->id, $this->esi->id], collect($sync->json('members'))->pluck('id')->all());
        $this->assertSame(['Choir'], collect($sync->json('ministries'))->pluck('name')->all());
        // Esi is in the youth too, but the leader's phone only hears about the choir.
        $esi = collect($sync->json('members'))->firstWhere('id', $this->esi->id);
        $this->assertSame([$this->choir->id], $esi['ministry_ids']);
        // Ama's brother Kofi isn't theirs to see.
        $ama = collect($sync->json('members'))->firstWhere('id', $this->ama->id);
        $this->assertSame([], $ama['relatives']);
        $sync->assertJsonPath('user.scoped', true)->assertJsonPath('user.ministry_ids', [$this->choir->id]);
    }

    public function test_archived_people_drop_off_a_leaders_phone(): void
    {
        $leader = $this->leader();
        $first = $this->actingAs($leader)->getJson('/api/sync');

        $this->ama->forceFill(['archived_at' => now(), 'archive_reason' => 'moved'])->save();

        // The scope changed, so the phone gets everything again, without Ama.
        $this->actingAs($leader->fresh())->getJson('/api/sync?since='.urlencode($first->json('server_time')).'&scope='.$first->json('scope'))
            ->assertJsonPath('full', true)
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.id', $this->esi->id);
    }

    public function test_a_leaders_phone_downloads_everything_again_when_their_members_change(): void
    {
        $leader = $this->leader();
        $first = $this->actingAs($leader)->getJson('/api/sync');
        $since = urlencode($first->json('server_time'));

        // Nothing changed: just the changes.
        $this->actingAs($leader)->getJson("/api/sync?since={$since}&scope=".$first->json('scope'))->assertJsonPath('full', false);
        // A leader's phone that sends no scope gets everything.
        $this->actingAs($leader)->getJson("/api/sync?since={$since}")->assertJsonPath('full', true);

        // Kofi joins the choir.
        $this->kofi->ministries()->attach($this->choir->id);
        $this->actingAs($leader->fresh())->getJson("/api/sync?since={$since}&scope=".$first->json('scope'))
            ->assertJsonPath('full', true)
            ->assertJsonCount(3, 'members');

        // Workers' phones (one scope for the whole church) carry on with just the changes.
        $worker = User::factory()->create(['role' => 'worker']);
        $this->actingAs($worker)->getJson("/api/sync?since={$since}")->assertJsonPath('full', false)->assertJsonPath('scope', 'all');
    }

    public function test_a_leader_cannot_open_or_change_anyone_outside_their_ministries(): void
    {
        $leader = $this->leader(['edit_members']);
        Storage::fake('local');
        $this->kofi->forceFill(['photo_path' => 'photos/kofi.jpg', 'photo_version' => 'x'])->save();
        Storage::disk('local')->put('photos/kofi.jpg', 'jpeg');

        $this->actingAs($leader)->postJson("/api/members/{$this->kofi->id}", ['first_name' => 'Kofi', 'last_name' => 'X', 'gender' => 'male'])
            ->assertForbidden()
            ->assertJsonPath('message', "This person isn't in a ministry you lead.");
        $this->actingAs($leader)->get("/api/members/{$this->kofi->id}/photo")->assertNotFound();
        $this->actingAs($leader)->postJson('/api/notes/'.Str::uuid(), ['member_id' => $this->kofi->id, 'reason' => 'Sick'])->assertNotFound();
    }

    public function test_a_leader_changes_only_their_own_ministries_and_family_links(): void
    {
        $leader = $this->leader(['edit_members']);
        DB::table('member_relatives')->insert([
            ['member_id' => $this->esi->id, 'relative_id' => $this->kofi->id, 'kind' => 'sibling'],
            ['member_id' => $this->kofi->id, 'relative_id' => $this->esi->id, 'kind' => 'sibling'],
        ]);

        // The phone knows only about the choir, and doesn't know Esi's brother Kofi.
        $this->actingAs($leader)->postJson("/api/members/{$this->esi->id}", [
            'first_name' => 'Esi', 'last_name' => 'Mensah', 'gender' => 'female',
            'ministry_ids' => [$this->choir->id, $this->youth->id], // youth sent anyway: ignored
            'relatives_sent' => true,
            'relatives' => [['member_id' => $this->ama->id, 'kind' => 'sibling']],
        ])->assertOk()->assertJsonPath('member.ministry_ids', [$this->choir->id]);

        $this->assertEqualsCanonicalizing([$this->choir->id, $this->youth->id], $this->esi->ministries()->pluck('ministries.id')->all());
        $this->assertEqualsCanonicalizing(
            [$this->kofi->id, $this->ama->id],
            DB::table('member_relatives')->where('member_id', $this->esi->id)->pluck('relative_id')->all(),
        );

        // Taking Esi off the choir keeps her in the youth.
        $this->actingAs($leader)->postJson("/api/members/{$this->esi->id}", [
            'first_name' => 'Esi', 'last_name' => 'Mensah', 'gender' => 'female', 'ministry_ids' => [],
        ])->assertOk();
        $this->assertSame([$this->youth->id], $this->esi->ministries()->pluck('ministries.id')->all());
    }

    public function test_adding_people_is_a_separate_switch_and_they_go_into_a_led_ministry(): void
    {
        $id = (string) Str::uuid();
        $data = ['first_name' => 'Abena', 'last_name' => 'Owusu', 'gender' => 'female'];

        $this->actingAs($this->leader(['edit_members']))->postJson("/api/members/{$id}", [...$data, 'ministry_ids' => [$this->choir->id]])
            ->assertForbidden()
            ->assertJsonPath('message', "You haven't been allowed to add new people. Ask an administrator.");

        $adder = $this->leader(['add_members']);
        $this->actingAs($adder)->postJson("/api/members/{$id}", [...$data, 'ministry_ids' => [$this->youth->id]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ministry_ids.0', 'Choose at least one of your ministries, so you can still see them.');

        $this->actingAs($adder)->postJson("/api/members/{$id}", [...$data, 'ministry_ids' => [$this->choir->id]])
            ->assertCreated()
            ->assertJsonPath('member.ministry_ids', [$this->choir->id]);

        // Adding isn't changing: once added, their details need the other switch.
        $this->actingAs($adder)->postJson("/api/members/{$id}", [...$data, 'ministry_ids' => [$this->choir->id]])->assertForbidden();

        // A worker who may add and edit members still can, as before.
        $worker = User::factory()->create(['role' => 'worker', 'permissions' => ['edit_members']]);
        $this->actingAs($worker)->postJson('/api/members/'.Str::uuid(), $data)->assertCreated();
    }

    public function test_a_leader_marks_only_their_members_and_their_own_meetings(): void
    {
        $leader = $this->leader();
        // At a service, a leader marks only where an administrator made them an usher.
        $first = Service::create(['name' => 'First service']);
        $id = (string) Str::uuid();
        Gathering::forceCreate(['id' => $id, 'title' => 'First service', 'service_id' => $first->id, 'held_on' => now()->toDateString(), 'visitor_count' => 0]);
        $this->actingAs($leader)->postJson("/api/gatherings/{$id}", ['marks' => []])->assertForbidden();
        $first->ushers()->attach($leader);
        DB::table('gathering_member')->insert(['gathering_id' => $id, 'member_id' => $this->kofi->id]);

        $this->actingAs($leader)->postJson("/api/gatherings/{$id}", ['marks' => [
            ['member_id' => $this->ama->id, 'present' => true],
            ['member_id' => $this->kofi->id, 'present' => false], // not theirs: ignored
        ]])->assertOk()->assertJsonPath('gathering.present_ids', [$this->ama->id]);

        $this->assertEqualsCanonicalizing([$this->ama->id, $this->kofi->id], DB::table('gathering_member')->where('gathering_id', $id)->pluck('member_id')->all());

        // A youth meeting is not theirs to see or mark; a new meeting can only be for the choir.
        $youthMeeting = Gathering::forceCreate(['id' => (string) Str::uuid(), 'title' => 'Youth meeting', 'held_on' => now()->toDateString(), 'ministry_id' => $this->youth->id, 'visitor_count' => 0]);
        $this->actingAs($leader)->postJson("/api/gatherings/{$youthMeeting->id}", ['marks' => []])->assertForbidden();
        $this->actingAs($leader)->getJson('/api/sync')->assertJsonCount(1, 'gatherings');

        $this->actingAs($leader)->postJson('/api/gatherings/'.Str::uuid(), [
            'details_sent' => true, 'title' => 'Rehearsal', 'held_on' => now()->toDateString(), 'ministry_id' => $this->youth->id,
        ])->assertForbidden();
        $this->actingAs($leader)->postJson('/api/gatherings/'.Str::uuid(), [
            'details_sent' => true, 'title' => 'Choir meeting', 'held_on' => now()->toDateString(), 'ministry_id' => $this->choir->id,
        ])->assertCreated()->assertJsonPath('gathering.ministry_id', $this->choir->id);
    }

    public function test_a_leader_texts_only_their_members_and_sees_only_their_own_texts(): void
    {
        config(['services.smsonlinegh.key' => 'test-key', 'nachal.sms.driver' => 'log']);
        $this->ama->forceFill(['phone' => '+233241110001'])->save();
        $this->kofi->forceFill(['phone' => '+233241110002'])->save();
        $leader = $this->leader(['send_messages']);

        $this->actingAs($leader)->postJson('/api/messages/'.Str::uuid(), ['body' => 'Rehearsal at 4', 'member_ids' => [$this->kofi->id]])
            ->assertUnprocessable();

        $sent = $this->actingAs($leader)->postJson('/api/messages/'.Str::uuid(), ['body' => 'Rehearsal at 4', 'member_ids' => [$this->ama->id, $this->kofi->id]])
            ->assertCreated();
        $this->assertCount(1, $sent->json('message.recipients'));

        $other = User::factory()->create(['role' => 'worker', 'permissions' => ['send_messages']]);
        $theirs = (string) Str::uuid();
        $this->actingAs($other)->postJson("/api/messages/{$theirs}", ['body' => 'Hello', 'member_ids' => [$this->kofi->id]])->assertCreated();

        $this->actingAs($leader)->getJson('/api/messages')->assertJsonCount(1, 'messages');
        $this->actingAs($leader)->getJson("/api/messages/{$theirs}")->assertNotFound();
    }

    public function test_a_leader_cannot_manage_workers_ministries_or_archive(): void
    {
        $leader = $this->leader(['take_attendance', 'edit_members', 'add_members', 'send_messages']);

        $this->actingAs($leader)->getJson('/api/workers')->assertForbidden();
        $this->actingAs($leader)->postJson('/api/ministries', ['name' => 'Ushers'])->assertForbidden();
        $this->actingAs($leader)->postJson("/api/members/{$this->ama->id}/archive", ['reason' => 'moved'])->assertForbidden();
        $this->actingAs($leader)->getJson('/api/me')
            ->assertJsonPath('user.can.archive_members', false)
            ->assertJsonPath('user.can.manage_ministries', false)
            ->assertJsonPath('user.can.add_members', true);
    }

    public function test_deleting_a_ministry_stops_its_leaders_leading_it(): void
    {
        $leader = $this->leader();
        $this->actingAs($this->admin())->deleteJson("/api/ministries/{$this->choir->id}")->assertNoContent();

        $this->assertSame([], $leader->fresh()->ledMinistryIds());
        $this->actingAs($leader->fresh())->getJson('/api/sync')->assertJsonCount(0, 'members');
    }
}
