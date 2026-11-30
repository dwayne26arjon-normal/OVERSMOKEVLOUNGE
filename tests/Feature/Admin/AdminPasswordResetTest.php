<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Notifications\AdminPasswordResetCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_reset_password_with_an_email_code(): void
    {
        Notification::fake();
        $owner = User::factory()->create([
            'email' => 'owner@example.com',
            'password' => 'old-password-123',
            'is_admin' => true,
        ]);

        $this->get(route('admin.password.request'))
            ->assertOk()
            ->assertSee('Forgot your password?');

        $this->post(route('admin.password.email'), ['email' => $owner->email])
            ->assertRedirect(route('admin.password.code', ['email' => $owner->email]));

        $code = null;
        Notification::assertSentTo(
            $owner,
            AdminPasswordResetCode::class,
            function (AdminPasswordResetCode $notification) use (&$code): bool {
                $code = $notification->code;

                return true;
            }
        );

        $this->post(route('admin.password.code.verify'), [
            'email' => $owner->email,
            'code' => $code,
        ])->assertRedirect(route('admin.password.reset'));

        $this->post(route('admin.password.store'), [
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('admin.login'));

        $this->assertTrue(Hash::check('new-password-123', $owner->fresh()->password));
    }

    public function test_customer_cannot_receive_an_admin_password_reset_code(): void
    {
        Notification::fake();
        $customer = User::factory()->create(['email' => 'customer@example.com']);

        $this->post(route('admin.password.email'), ['email' => $customer->email])
            ->assertRedirect(route('admin.password.code', ['email' => $customer->email]));

        Notification::assertNothingSent();
    }

    public function test_admin_is_sent_to_code_entry_when_requesting_again_during_cooldown(): void
    {
        Notification::fake();
        $admin = User::factory()->create([
            'email' => 'owner@example.com',
            'is_admin' => true,
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => $admin->email,
            'token' => Hash::make('123456'),
            'created_at' => now(),
        ]);

        $this->post(route('admin.password.email'), ['email' => $admin->email])
            ->assertRedirect(route('admin.password.code', ['email' => $admin->email]))
            ->assertSessionHas('status', 'If an owner or staff account exists for that email, a reset code has been sent. Wait a minute before requesting another code.');

        $this->get(route('admin.password.code', ['email' => $admin->email]))
            ->assertOk()
            ->assertSee('Verify your code')
            ->assertSee($admin->email);

        Notification::assertNothingSent();
    }
}
