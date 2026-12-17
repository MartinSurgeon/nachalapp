<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Member;
use App\Models\Ministry;
use App\Models\Title;
use App\Models\User;
use App\Support\Areas;
use App\Support\DigitalAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AreasAndWhoDidWhatTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $name = 'Pastor John'): User
    {
        return User::factory()->create(['role' => 'admin', 'name' => $name]);
    }

    private function worker(array $permissions = [], string $name = 'Grace Boateng'): User
    {
        return User::factory()->create(['role' => 'worker', 'permissions' => $permissions, 'name' => $name]);
    }

    private function person(array $extra = []): array
    {
        return ['first_name' => 'Ama', 'last_name' => 'Owusu', 'gender' => 'female', ...$extra];
    }

    private function memberIn(?Area $area, string $first = 'Ama'): Member
    {
        $member = new Member;
        $member->forceFill([
            'first_name' => $first, 'last_name' => 'Owusu', 'gender' => 'female',
            'area_id' => $area?->id, 'location' => $area?->name,
        ])->save();

        return $member;
    }

    public function test_places_typed_before_areas_become_one_tidy_list(): void
    {
        foreach (['Adenta', 'adenta', ' Adenta  ', 'east  legon', 'east legon', 'Kasoa', null, ''] as $i => $place) {
            DB::table('members')->insert([
                'id' => (string) Str::uuid(), 'first_name' => "P{$i}", 'last_name' => 'X', 'gender' => 'male',
                'location' => $place, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Areas::fromTypedLocations();

        $this->assertSame(['Adenta', 'East Legon', 'Kasoa'], Area::orderBy('name')->pluck('name')->all());
        $adenta = Area::where('name', 'Adenta')->first();
        $this->assertSame(3, Member::where('area_id', $adenta->id)->count());
        // Each record keeps the tidy name too, for phones on an older version of the app.
        $this->assertSame(3, Member::where('location', 'Adenta')->count());
        $this->assertSame(2, Member::whereNull('area_id')->count());
    }

    public function test_the_best_spelling_wins(): void
    {
        $this->assertSame('Madina', Areas::bestSpelling(['madina' => 5, 'Madina' => 1]));
        $this->assertSame('Tema Comm. 25', Areas::bestSpelling(['Tema Comm. 25' => 2, 'Tema comm. 25' => 1]));
        $this->assertSame('East Legon', Areas::bestSpelling(['east legon' => 2]));
    }

    public function test_digital_addresses_are_stored_one_way(): void
    {
        $this->assertSame('GA-123-4567', DigitalAddress::normalize('ga1234567'));
        $this->assertSame('GA-123-4567', DigitalAddress::normalize(' GA 123 4567 '));
        $this->assertSame('AK-0396-9046', DigitalAddress::normalize('ak-0396-9046'));
        $this->assertNull(DigitalAddress::normalize('Near the Total station'));
        $this->assertNull(DigitalAddress::normalize('GA-12-34'));
    }

    public function test_a_member_gets_an_area_directions_and_digital_address(): void
    {
        $area = Area::create(['name' => 'Adenta']);
        $id = (string) Str::uuid();

        $this->actingAs($this->worker(['edit_members']))->postJson("/api/members/{$id}", $this->person([
            'area_id' => $area->id,
            'directions' => '  Behind the Methodist school, blue gate ',
            'digital_address' => 'ga 123 4567',
        ]))
            ->assertCreated()
            ->assertJsonPath('member.area_id', $area->id)
            ->assertJsonPath('member.location', 'Adenta')
            ->assertJsonPath('member.directions', 'Behind the Methodist school, blue gate')
            ->assertJsonPath('member.digital_address', 'GA-123-4567');
    }

    public function test_a_wrong_digital_address_is_explained(): void
    {
        $this->actingAs($this->admin())->postJson('/api/members/'.Str::uuid(), $this->person(['digital_address' => 'blue gate']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.digital_address.0', "That doesn't look like a Ghana Post digital address. Type it like GA-123-4567.");
    }

    public function test_a_change_from_an_older_app_finds_or_adds_the_area_and_keeps_the_rest(): void
    {
        $admin = $this->admin();
        Area::create(['name' => 'Adenta']);
        $id = (string) Str::uuid();
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->person([
            'directions' => 'Blue gate', 'digital_address' => 'GA-123-4567',
        ]))->assertCreated();

        // The older app sends only the typed place: "adenta " is the Adenta already in the list.
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->person(['location' => 'adenta ']))->assertOk();
        $member = Member::find($id);
        $this->assertSame('Adenta', $member->area->name);
        $this->assertSame('Blue gate', $member->directions);
        $this->assertSame('GA-123-4567', $member->digital_address);
        $this->assertSame(1, Area::count());

        // A place not in the list yet is added.
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->person(['location' => 'Kasoa']))->assertOk();
        $this->assertSame('Kasoa', Member::find($id)->area->name);
        $this->assertSame(2, Area::count());
    }

    public function test_any_worker_adding_someone_can_add_a_new_area_with_them(): void
    {
        // Grace may add members but not manage areas. Her phone sends the place as she typed it.
        $grace = $this->worker(['edit_members']);
        Area::create(['name' => 'Adenta']);

        $first = (string) Str::uuid();
        $this->actingAs($grace)->postJson("/api/members/{$first}", $this->person(['location' => ' Oyarifa ']))
            ->assertCreated()
            ->assertJsonPath('member.location', 'Oyarifa');
        $oyarifa = Area::where('name', 'Oyarifa')->first();
        $this->assertNotNull($oyarifa);
        $this->assertSame($oyarifa->id, Member::find($first)->area_id);

        // A second person typed in Oyarifa another way, from another phone, joins the same area.
        $second = (string) Str::uuid();
        $this->actingAs($grace)->postJson("/api/members/{$second}", $this->person(['first_name' => 'Kojo', 'location' => 'oyarifa']))
            ->assertCreated();
        $this->assertSame($oyarifa->id, Member::find($second)->area_id);
        $this->assertSame(2, Area::count());
    }

    public function test_adding_and_renaming_areas_needs_the_switch(): void
    {
        $this->actingAs($this->worker())->postJson('/api/areas', ['name' => 'Adenta'])->assertForbidden();

        $allowed = $this->worker(['manage_ministries'], 'Kofi');
        $id = $this->actingAs($allowed)->postJson('/api/areas', ['name' => '  Adenta   Housing '])
            ->assertCreated()
            ->assertJsonPath('area.name', 'Adenta Housing')
            ->json('area.id');

        $this->actingAs($allowed)->putJson("/api/areas/{$id}", ['name' => 'Adenta Housing Down'])
            ->assertOk()
            ->assertJsonPath('area.name', 'Adenta Housing Down');

        // Only administrators delete.
        $this->actingAs($allowed)->deleteJson("/api/areas/{$id}")->assertForbidden();
    }

    public function test_the_same_area_cannot_be_added_twice(): void
    {
        $admin = $this->admin();
        $adenta = Area::create(['name' => 'Adenta']);
        $kasoa = Area::create(['name' => 'Kasoa']);

        $this->actingAs($admin)->postJson('/api/areas', ['name' => 'ADENTA '])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Adenta is already in the list.');
        $this->actingAs($admin)->putJson("/api/areas/{$kasoa->id}", ['name' => 'adenta'])
            ->assertUnprocessable();

        // Fixing the capitals of an area's own name is fine.
        $this->actingAs($admin)->putJson("/api/areas/{$adenta->id}", ['name' => 'ADENTA'])->assertOk();
    }

    public function test_renaming_an_area_reaches_its_people(): void
    {
        $area = Area::create(['name' => 'adenta']);
        $member = $this->memberIn($area);
        $before = $member->updated_at;
        $this->travel(1)->minutes();

        $this->actingAs($this->admin())->putJson("/api/areas/{$area->id}", ['name' => 'Adenta'])->assertOk();

        $member->refresh();
        $this->assertSame('Adenta', $member->location);
        $this->assertTrue($member->updated_at->gt($before));
        // Renaming isn't a change to their details.
        $this->assertNull($member->edited_at);
    }

    public function test_merging_moves_everyone_and_offline_phones_follow_it(): void
    {
        $worker = $this->worker(['manage_ministries', 'edit_members']);
        $typo = Area::create(['name' => 'Adentan']);
        $adenta = Area::create(['name' => 'Adenta']);
        $ama = $this->memberIn($typo, 'Ama');
        $kofi = $this->memberIn($typo, 'Kofi');

        $this->actingAs($worker)->postJson("/api/areas/{$typo->id}/merge", ['into' => $adenta->id])
            ->assertOk()
            ->assertJsonPath('area.id', $adenta->id);

        $this->assertSame($adenta->id, $ama->fresh()->area_id);
        $this->assertSame('Adenta', $kofi->fresh()->location);
        $this->assertSoftDeleted($typo);
        $this->assertSame($adenta->id, $typo->fresh()->merged_into_id);

        // Sent twice: harmless.
        $this->actingAs($worker)->postJson("/api/areas/{$typo->id}/merge", ['into' => $adenta->id])
            ->assertOk()
            ->assertJsonPath('area.id', $adenta->id);

        // A phone that was offline still uses the old area: it lands in Adenta.
        $this->actingAs($worker)->postJson("/api/members/{$ama->id}", $this->person(['area_id' => $typo->id]))
            ->assertOk()
            ->assertJsonPath('member.area_id', $adenta->id);

        // Phones hear that the old area is gone, and where it went.
        $sync = $this->actingAs($worker)->getJson('/api/sync?since='.urlencode(now()->subMinute()->toIso8601String()))->json('areas');
        $gone = collect($sync)->firstWhere('id', $typo->id);
        $this->assertNotNull($gone['deleted_at']);
        $this->assertSame($adenta->id, $gone['merged_into_id']);
    }

    public function test_merging_into_itself_or_nowhere_is_refused(): void
    {
        $admin = $this->admin();
        $area = Area::create(['name' => 'Adenta']);

        $this->actingAs($admin)->postJson("/api/areas/{$area->id}/merge", ['into' => $area->id])->assertUnprocessable();
        $this->actingAs($admin)->postJson("/api/areas/{$area->id}/merge", ['into' => 999])->assertUnprocessable();
        $this->actingAs($this->worker())->postJson("/api/areas/{$area->id}/merge", ['into' => 999])->assertForbidden();
    }

    public function test_deleting_an_area_keeps_its_people(): void
    {
        $admin = $this->admin();
        $area = Area::create(['name' => 'Adenta']);
        $member = $this->memberIn($area);

        $this->actingAs($admin)->deleteJson("/api/areas/{$area->id}")->assertNoContent();
        $this->actingAs($admin)->deleteJson("/api/areas/{$area->id}")->assertNoContent();

        $this->assertNull($member->fresh()->area_id);
        $this->assertNull($member->fresh()->location);
        $this->assertNotNull($member->fresh());

        // A phone that was offline still uses the deleted area: they simply have no area.
        $this->actingAs($admin)->postJson("/api/members/{$member->id}", $this->person(['area_id' => $area->id]))
            ->assertOk()
            ->assertJsonPath('member.area_id', null);
    }

    public function test_every_phone_gets_the_list_of_areas_even_a_ministry_leader(): void
    {
        Area::create(['name' => 'Kasoa']);
        Area::create(['name' => 'Adenta']);
        $choir = Ministry::create(['name' => 'Choir']);
        $leader = User::factory()->create(['role' => 'leader', 'permissions' => ['take_attendance']]);
        $leader->ledMinistries()->sync([$choir->id]);

        $this->actingAs($leader)->getJson('/api/sync')
            ->assertOk()
            ->assertJsonPath('areas.0.name', 'Adenta')
            ->assertJsonPath('areas.1.name', 'Kasoa');
    }

    public function test_member_pages_say_who_added_and_last_changed_them(): void
    {
        $grace = $this->worker(['edit_members'], 'Grace Boateng');
        $kofi = $this->worker(['edit_members'], 'Kofi Mensah');
        $id = (string) Str::uuid();

        $this->actingAs($grace)->postJson("/api/members/{$id}", $this->person())
            ->assertCreated()
            ->assertJsonPath('member.added_by_name', 'Grace Boateng')
            ->assertJsonPath('member.changed_by_name', 'Grace Boateng');

        $this->travel(2)->days();
        $this->actingAs($kofi)->postJson("/api/members/{$id}", $this->person(['phone' => '0241234567']))->assertOk();

        $member = collect($this->actingAs($grace)->getJson('/api/sync')->json('members'))->firstWhere('id', $id);
        $this->assertSame('Grace Boateng', $member['added_by_name']);
        $this->assertSame('Kofi Mensah', $member['changed_by_name']);
        $this->assertNotNull($member['edited_at']);
        $this->assertNotSame($member['created_at'], $member['edited_at']);
    }

    public function test_renaming_a_title_is_not_a_change_to_someones_details(): void
    {
        $admin = $this->admin();
        $id = (string) Str::uuid();
        $title = Title::where('name', 'Pastor')->first();
        $this->actingAs($admin)->postJson("/api/members/{$id}", $this->person(['title_id' => $title->id]))->assertCreated();
        $edited = Member::find($id)->edited_at;

        $this->travel(1)->days();
        $this->actingAs($admin)->putJson("/api/titles/{$title->id}", ['name' => 'Pastor', 'short_name' => 'Past.'])->assertOk();

        $this->assertEquals($edited, Member::find($id)->edited_at);
    }

    public function test_the_workers_list_says_who_added_each_one(): void
    {
        $john = $this->admin('Pastor John');

        $this->actingAs($john)->postJson('/api/workers', ['name' => 'Ama Owusu', 'phone' => '0241112222', 'role' => 'worker'])
            ->assertCreated()
            ->assertJsonPath('worker.added_by_name', 'Pastor John');

        $workers = collect($this->actingAs($john)->getJson('/api/workers')->json('workers'));
        $this->assertSame('Pastor John', $workers->firstWhere('name', 'Ama Owusu')['added_by_name']);
        $this->assertNull($workers->firstWhere('name', 'Pastor John')['added_by_name']);
        $this->assertNotNull($workers->firstWhere('name', 'Ama Owusu')['added_at']);
    }
}
