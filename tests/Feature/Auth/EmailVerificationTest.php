<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\VerifyEmailQueued;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_verification_screen_can_be_rendered(): void
    {
        $user = User::factory()->unverified()->create();

        $response = $this->actingAs($user)->get('/verify-email');

        $response
            ->assertSeeVolt('pages.auth.verify-email')
            ->assertStatus(200);
    }

    public function test_email_can_be_verified(): void
    {
        $user = User::factory()->unverified()->create();

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)],
            absolute: false,
        );

        $response = $this->actingAs($user)->get($verificationUrl);

        Event::assertDispatched(Verified::class);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $response->assertRedirect(route('home', absolute: false));
    }

    public function test_email_can_be_verified_when_another_user_is_logged_in(): void
    {
        $otherUser = User::factory()->create();
        $user = User::factory()->unverified()->create();

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)],
            absolute: false,
        );

        $response = $this->actingAs($otherUser)->get($verificationUrl);

        Event::assertDispatched(Verified::class);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertAuthenticatedAs($user);
        $response->assertRedirect(route('home', absolute: false));
    }

    public function test_email_is_not_verified_with_invalid_hash(): void
    {
        $user = User::factory()->unverified()->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('wrong-email')]
        );

        $this->actingAs($user)->get($verificationUrl)->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_email_verification_notification_can_be_resent(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();

        $component = Volt::actingAs($user)
            ->test('pages.auth.verify-email');

        $component->call('sendVerification');

        Notification::assertSentTo($user, VerifyEmailQueued::class);
        $component->assertSessionHas('status', 'verification-link-sent');
    }

    public function test_generated_verification_notification_url_verifies_email(): void
    {
        $user = User::factory()->unverified()->create();

        $mailMessage = (new VerifyEmailQueued)->toMail($user);
        $pathAndQuery = (string) str($mailMessage->actionUrl)->after(url('/'));

        $response = $this->get($pathAndQuery);

        $response->assertRedirect(route('home', absolute: false));
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_send_verification_reports_error_instead_of_false_success_when_sync_mail_fails(): void
    {
        config([
            'queue.default' => 'sync',
            'mail.default' => 'brevo',
            'services.brevo.key' => '',
        ]);

        $user = User::factory()->unverified()->create();

        Volt::actingAs($user)
            ->test('pages.auth.verify-email')
            ->call('sendVerification')
            ->assertOk()
            ->assertSessionMissing('status')
            ->assertSet('errorMessage', 'Gagal mengirim email verifikasi. Silakan coba beberapa saat lagi.')
            ->assertSee('Gagal mengirim email verifikasi. Silakan coba beberapa saat lagi.');
    }
}
