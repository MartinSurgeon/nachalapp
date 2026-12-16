<?php

namespace Database\Seeders;

use App\Models\Gathering;
use App\Models\Member;
use App\Models\Ministry;
use App\Support\Areas;
use App\Support\GatheringId;
use App\Support\Relatives;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample people for trying the app locally, including a few families. Not run by default:
 *   php artisan db:seed --class=DemoMembersSeeder
 * Remove them with: php artisan migrate:fresh --seed
 */
class DemoMembersSeeder extends Seeder
{
    public function run(): void
    {
        $month = now()->month;
        $ministryIds = Ministry::pluck('id')->all();

        // [first, last, gender, birth date, location]. "m" means a birthday this month.
        $people = [
            'isaac' => ['Isaac', 'Mensah', 'male', '1972-m-21', 'Madina'],
            'ama' => ['Ama', 'Mensah', 'female', '1975-03-08', 'Madina'],
            'kofi' => ['Kofi', 'Mensah', 'male', '2005-m-06', 'Madina'],
            'esi' => ['Esi', 'Mensah', 'female', '2009-07-19', 'Madina'],
            'kwame' => ['Kwame', 'Asante', 'male', '1966-11-02', 'East Legon'],
            'akosua' => ['Akosua', 'Asante', 'female', '1969-m-27', 'East Legon'],
            'daniel' => ['Daniel', 'Asante', 'male', '1994-05-14', 'Spintex'],
            'naomi' => ['Naomi', 'Asante', 'female', '1996-09-30', 'Spintex'],
            'grace' => ['Grace', 'Boateng', 'female', '1950-m-03', 'Tema Community 25'],
            'abena' => ['Abena', 'Darko', 'female', '1979-01-25', 'Tema Community 25'],
            'samuel' => ['Samuel', 'Ofori', 'male', '1988-m-12', 'Kasoa'],
            'joseph' => ['Joseph', 'Quaye', 'male', '1984-04-17', 'Dansoman'],
            'mercy' => ['Mercy', 'Adjei', 'female', '1999-08-09', 'Adenta'],
            'emmanuel' => ['Emmanuel', 'Nkansah', 'male', '1977-06-22', 'Achimota'],
            'priscilla' => ['Priscilla', 'Ansah', 'female', '1991-m-18', 'Adenta'],
            'elijah' => ['Elijah', 'Bonsu', 'male', '2001-10-05', 'Kasoa'],
            'eyram' => ['Eyram', 'Agbeko', 'female', '1993-02-11', 'Achimota'],
            'david' => ['David', 'Antwi', 'male', '1963-12-29', 'Dansoman'],
        ];

        $ids = [];
        $n = 0;
        foreach ($people as $key => [$first, $last, $gender, $dob, $location]) {
            $n++;
            $area = Areas::findOrCreate($location);
            $member = new Member;
            $member->forceFill([
                // Made-up numbers in one block (020 000 01xx) and example.com addresses, not real people.
                'phone' => sprintf('+2332000001%02d', $n),
                'email' => $n % 3 === 0 ? null : strtolower("{$first}.{$last}@example.com"),
                'first_name' => $first,
                'last_name' => $last,
                'gender' => $gender,
                'date_of_birth' => str_replace('-m-', sprintf('-%02d-', $month), $dob),
                'area_id' => $area->id,
                'location' => $area->name,
            ])->save();
            $member->ministries()->sync(fake()->randomElements($ministryIds, fake()->numberBetween(1, 2)));
            $ids[$key] = $member->id;
        }

        // [member, relative, what the relative is to the member]
        $links = [
            ['ama', 'isaac', 'spouse'],
            ['kofi', 'isaac', 'parent'],
            ['kofi', 'ama', 'parent'],
            ['esi', 'isaac', 'parent'],
            ['esi', 'ama', 'parent'],
            ['esi', 'kofi', 'sibling'],
            ['akosua', 'kwame', 'spouse'],
            ['daniel', 'kwame', 'parent'],
            ['daniel', 'akosua', 'parent'],
            ['naomi', 'daniel', 'spouse'],
            ['naomi', 'akosua', 'parent_in_law'],
            ['abena', 'grace', 'parent'],
        ];

        $byMember = [];
        foreach ($links as [$member, $relative, $kind]) {
            $byMember[$member][] = ['member_id' => $ids[$relative], 'kind' => $kind];
        }
        foreach ($byMember as $member => $relatives) {
            // Merge with links already made from the other side.
            $existing = Member::find($ids[$member])->toSyncArray()['relatives'];
            Relatives::sync($ids[$member], [...$existing, ...$relatives]);
        }

        $this->attendance($ids);
    }

    /**
     * Eight Sundays of attendance, so the Attendance tab has something to show.
     * Three people stopped coming a month ago and appear under "Not seen lately".
     */
    private function attendance(array $ids): void
    {
        mt_srand(14);
        $stoppedComing = ['elijah', 'mercy', 'joseph'];
        $lastSunday = now()->startOfDay()->previous('Sunday');
        if (now()->isSunday()) {
            $lastSunday = now()->startOfDay();
        }

        for ($week = 7; $week >= 0; $week--) {
            $date = $lastSunday->copy()->subWeeks($week)->toDateString();
            $present = [];
            foreach ($ids as $key => $memberId) {
                if (in_array($key, $stoppedComing, true) && $week < 4) {
                    continue;
                }
                if (mt_rand(1, 100) <= 82) {
                    $present[] = $memberId;
                }
            }
            $this->gathering('Sunday service', $date, null, mt_rand(0, 6), $present);
        }

        // A choir rehearsal last week.
        $choir = \App\Models\Ministry::where('name', 'Choir')->first();
        if ($choir) {
            $members = $choir->members()->pluck('members.id')
                ->reject(fn ($id) => in_array($id, array_map(fn ($k) => $ids[$k], $stoppedComing), true))
                ->values()->all();
            $this->gathering('Choir meeting', $lastSunday->copy()->subDays(4)->toDateString(), $choir->id, 0, $members);
        }
    }

    private function gathering(string $title, string $date, ?int $ministryId, int $visitors, array $present): void
    {
        $gathering = new Gathering(['title' => $title, 'held_on' => $date, 'ministry_id' => $ministryId, 'visitor_count' => $visitors]);
        $gathering->id = GatheringId::for($title, $date);
        $gathering->save();
        DB::table('gathering_member')->insert(array_map(fn ($id) => ['gathering_id' => $gathering->id, 'member_id' => $id], $present));
    }
}
