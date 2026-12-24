<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $fields = []): User
    {
        return User::factory()->create(['name' => 'Church Admin', 'phone' => '+233200000001', 'password' => 'old password', 'role' => 'admin', ...$fields]);
    }

    public function test_an_administrator_changes_their_name_without_their_password(): void
    {
        $admin = $this->admin();

        // The same number, typed the way people write it, isn't a change.
        $this->actingAs($admin)->putJson('/api/profile', ['name' => '  Pastor John ', 'phone' => '020 000 0001'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Pastor John')
            ->assertJsonPath('user.phone', '+233200000001')
            ->assertJsonPath('user.can_manage', true);

        $this->assertSame('Pastor John', $admin->fresh()->name);
    }

    public function test_a_new_number_needs_the_password_and_becomes_the_sign_in(): void
    {
        $admin = $this->admin();
        $new = ['name' => 'Church Admin', 'phone' => '0241234567'];

        $this->actingAs($admin)->putJson('/api/profile', $new)->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->putJson('/api/profile', [...$new, 'current_password' => 'wrong'])->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertSame('+233200000001', $admin->fresh()->phone);

        $this->putJson('/api/profile', [...$new, 'current_password' => 'old password'])
            ->assertOk()
            ->assertJsonPath('user.phone_display', '024 123 4567');

        $this->postJson('/api/logout');
        $this->postJson('/api/login', ['phone' => '0200000001', 'password' => 'old password'])->assertStatus(422);
        $this->postJson('/api/login', ['phone' => '0241234567', 'password' => 'old password'])->assertOk();
    }

    public function test_a_number_someone_else_signs_in_with_is_refused(): void
    {
        $admin = $this->admin();
        User::factory()->create(['phone' => '+233241234567']);

        $this->actingAs($admin)
            ->putJson('/api/profile', ['name' => 'Church Admin', 'phone' => '0241234567', 'current_password' => 'old password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Someone else signs in with 024 123 4567.');
        $this->assertSame('+233200000001', $admin->fresh()->phone);
    }

    public function test_empty_or_wrong_details_are_refused(): void
    {
        $this->actingAs($this->admin());

        $this->putJson('/api/profile', ['name' => '   ', 'phone' => ''])->assertStatus(422)->assertJsonValidationErrors(['name', 'phone']);
        $this->putJson('/api/profile', ['name' => 'Church Admin', 'phone' => 'my phone', 'current_password' => 'old password'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_only_administrators_edit_their_profile_and_never_their_role(): void
    {
        $worker = User::factory()->create(['name' => 'Esi', 'role' => 'worker']);
        $this->actingAs($worker)->putJson('/api/profile', ['name' => 'Someone', 'phone' => $worker->phone])->assertForbidden();
        $this->assertSame('Esi', $worker->fresh()->name);

        $admin = $this->admin();
        $this->actingAs($admin)
            ->putJson('/api/profile', ['name' => 'Church Admin', 'phone' => $admin->phone, 'role' => 'worker', 'id' => $worker->id])
            ->assertOk();
        $this->assertSame('admin', $admin->fresh()->role);
        $this->assertSame('Esi', $worker->fresh()->name);
    }

    public function test_it_needs_a_signed_in_person(): void
    {
        $this->putJson('/api/profile', ['name' => 'X', 'phone' => '0241234567'])->assertUnauthorized();
    }
}
