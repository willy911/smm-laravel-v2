<?php

namespace Tests\Feature\Auth;

use App\Mail\User\Auth\SendResetPasswordLink;
use App\Models\User\User;
use App\Models\User\UserPasswordReset;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordResetSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require Application::inferBasePath() . '/bootstrap/app.php';

        $this->traitsUsedByTest = array_flip(class_uses_recursive(static::class));

        // routes/callback.php assumes a "flazpay" payment gateway config while
        // registering routes, but the in-memory fallback config used when the
        // config table is empty (sqlite :memory: tests) does not contain it.
        // Amend it in a booting callback (before AppServiceProvider builds the
        // fallback "jhonroot" config from config/app.php) so routes can boot.
        $app->booting(function () {
            $paymentGateway = json_decode((string) config('app.jhonroot.payment_gateway'));
            if ($paymentGateway && !isset($paymentGateway->flazpay)) {
                $paymentGateway->flazpay = (object) [
                    'merchant_id'         => '',
                    'client_id'           => '',
                    'client_secret'       => '',
                    'prefix_callback_url' => 'flazpay-callback',
                ];
                config(['app.jhonroot.payment_gateway' => json_encode($paymentGateway)]);
            }
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_reset_token_is_stored_hashed_not_plaintext(): void
    {
        Mail::fake();

        $user = $this->createVerifiedUser();
        $plainToken = $this->requestResetToken($user);

        $this->assertSame(64, strlen($plainToken));

        $reset = UserPasswordReset::where('user_id', $user->id)->firstOrFail();

        $this->assertNotSame($plainToken, $reset->token);
        $this->assertSame(hash('sha256', $plainToken), $reset->token);
        $this->assertDatabaseHas('user_password_resets', [
            'user_id' => $user->id,
            'token'   => hash('sha256', $plainToken),
        ]);
    }

    public function test_previous_token_is_invalid_after_new_request_rotates_it(): void
    {
        Mail::fake();

        $user = $this->createVerifiedUser();
        $oldToken = $this->requestResetToken($user);

        // The forgot-password endpoint is limited to 1 request per 30 seconds.
        $this->travel(31)->seconds();
        RateLimiter::clear('limit:127.0.0.1');

        $newToken = $this->requestResetToken($user, $oldToken);

        $this->assertNotSame($oldToken, $newToken);
        $this->assertDatabaseCount('user_password_resets', 1);
        $this->assertSame(
            hash('sha256', $newToken),
            UserPasswordReset::where('user_id', $user->id)->firstOrFail()->token
        );

        $this->get(route('user.auth.password.reset', ['token' => $oldToken]))
            ->assertNotFound();

        $this->get(route('user.auth.password.reset', ['token' => $newToken]))
            ->assertOk();
    }

    public function test_expired_token_is_rejected_and_deleted(): void
    {
        $user = $this->createVerifiedUser();
        $plainToken = Str::random(64);

        $reset = UserPasswordReset::create([
            'user_id'    => $user->id,
            'type'       => 'email',
            'token'      => hash('sha256', $plainToken),
            'created_at' => now()->subMinutes(61),
        ]);

        $this->get(route('user.auth.password.reset', ['token' => $plainToken]))
            ->assertRedirect(route('user.auth.password.request'))
            ->assertSessionHas('responseError');

        $this->assertDatabaseMissing('user_password_resets', ['id' => $reset->id]);
    }

    public function test_wrong_token_returns_404(): void
    {
        $this->get(route('user.auth.password.reset', ['token' => 'definitely-wrong-token']))
            ->assertNotFound();
    }

    public function test_forgot_password_for_unregistered_email_returns_generic_success(): void
    {
        Mail::fake();

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->from('/auth/forgot-password')
            ->post(route('user.auth.password.request'), [
                'user' => ['email' => 'notregistered@example.com'],
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertSessionHas('responseSuccess', __('auth.toast.reset_email_sent'));

        $this->assertDatabaseCount('user_password_resets', 0);
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Mail::fake();

        $user = $this->createVerifiedUser();
        $oldRememberToken = $user->remember_token;
        $plainToken = $this->requestResetToken($user);

        $response = $this->from(route('user.auth.password.reset', ['token' => $plainToken]))
            ->post(route('user.auth.password.store', ['token' => $plainToken]), [
                'user' => [
                    'email'        => $user->email,
                    'new_password' => 'new-secret-123',
                ],
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('user.auth.signin'));

        $user->refresh();

        $this->assertTrue(Hash::check('new-secret-123', $user->password));
        $this->assertSame(60, strlen((string) $user->remember_token));
        $this->assertNotSame($oldRememberToken, $user->remember_token);
        $this->assertDatabaseMissing('user_password_resets', ['user_id' => $user->id]);
    }

    private function createVerifiedUser(): User
    {
        return User::factory()->create([
            'status'            => 1,
            'email_verified_at' => now(),
        ]);
    }

    private function requestResetToken(User $user, ?string $excludeToken = null): string
    {
        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->from('/auth/forgot-password')
            ->post(route('user.auth.password.request'), [
                'user' => ['email' => $user->email],
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertSessionHas('responseSuccess', __('auth.toast.reset_email_sent'));

        $plainToken = null;
        Mail::assertQueued(SendResetPasswordLink::class, function ($mail) use (&$plainToken, $excludeToken) {
            if ($mail->props->token === $excludeToken) {
                return false;
            }

            $plainToken = $mail->props->token;

            return true;
        });

        $this->assertNotNull($plainToken);

        return $plainToken;
    }
}
