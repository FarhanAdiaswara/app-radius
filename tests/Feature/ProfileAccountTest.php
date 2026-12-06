<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProfileAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_and_update_account_profile_and_password(): void
    {
        $user = User::create([
            'name' => 'Admin Lama',
            'username' => 'admin_lama',
            'email' => 'lama@radius.local',
            'password' => Hash::make('oldpass123'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        // View profile page
        $this->actingAs($user)
            ->get('/profile')
            ->assertOk();

        // Update name, username, and email
        $this->actingAs($user)
            ->put('/profile', [
                'name' => 'Admin Baru',
                'username' => 'admin_baru',
                'email' => 'baru@radius.local',
            ])
            ->assertRedirect('/profile');

        $user->refresh();
        $this->assertSame('Admin Baru', $user->name);
        $this->assertSame('admin_baru', $user->username);
        $this->assertSame('baru@radius.local', $user->email);

        // Wrong current password is rejected
        $this->actingAs($user)
            ->put('/profile/password', [
                'current_password' => 'salah123',
                'password' => 'newpass456',
                'password_confirmation' => 'newpass456',
            ])
            ->assertSessionHasErrors('current_password');

        // Valid current password updates password
        $this->actingAs($user)
            ->put('/profile/password', [
                'current_password' => 'oldpass123',
                'password' => 'newpass456',
                'password_confirmation' => 'newpass456',
            ])
            ->assertRedirect('/profile');

        $this->assertTrue(Hash::check('newpass456', $user->fresh()->password));
    }
}
