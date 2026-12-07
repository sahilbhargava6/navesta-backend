<?php

namespace Tests\Feature;

use App\Contracts\MessageGateway;
use App\Mail\SignInCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Sign-in with a code sent by email, and email delivery over Brevo's API.
 */
class EmailAuthTest extends TestCase
{
    use RefreshDatabase;

    private function sendCode(string $email): array
    {
        return $this->postJson('/api/v1/auth/email/send-otp', ['email' => $email])->assertOk()->json('data');
    }

    public function test_customer_signs_in_with_an_emailed_code_once(): void
    {
        Mail::fake();
        $user = $this->createUser(['email' => 'asha@example.com']);

        $challenge = $this->sendCode('Asha@Example.com ')['challengeId'];

        $code = null;
        Mail::assertSent(SignInCode::class, function (SignInCode $mail) use (&$code) {
            $code = $mail->code;

            return $mail->hasTo('asha@example.com');
        });

        $this->postJson('/api/v1/auth/email/verify-otp', ['challengeId' => $challenge, 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        // Codes work once
        $this->postJson('/api/v1/auth/email/verify-otp', ['challengeId' => $challenge, 'code' => $code])->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.email.login_succeeded']);
    }

    public function test_unknown_email_gets_the_same_reply_and_no_email(): void
    {
        Mail::fake();

        $data = $this->sendCode('nobody@example.com');
        Mail::assertNothingSent();

        // Only a code shown on screen (test servers) can get this far
        $this->postJson('/api/v1/auth/email/verify-otp', ['challengeId' => $data['challengeId'], 'code' => $data['devCode']])
            ->assertNotFound();
    }

    public function test_wrong_codes_are_limited(): void
    {
        Mail::fake();
        $this->createUser(['email' => 'asha@example.com']);
        $data = $this->sendCode('asha@example.com');
        $wrong = $data['devCode'] === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/email/verify-otp', ['challengeId' => $data['challengeId'], 'code' => $wrong])
                ->assertUnauthorized()->assertJsonPath('error', 'Incorrect code. Please check the email and try again.');
        }
        $this->postJson('/api/v1/auth/email/verify-otp', ['challengeId' => $data['challengeId'], 'code' => $wrong])->assertUnauthorized();

        // Locked out: even the right code no longer works
        $this->postJson('/api/v1/auth/email/verify-otp', ['challengeId' => $data['challengeId'], 'code' => $data['devCode']])->assertUnauthorized();
    }

    public function test_sms_second_step_still_applies(): void
    {
        Mail::fake();
        $this->mock(MessageGateway::class)->shouldReceive('send')->once()->andReturn('sms-1');
        $user = $this->createUser(['email' => 'asha@example.com']);
        $user->forceFill(['two_factor_enabled' => true, 'phone_verified_at' => now()])->save();

        $data = $this->sendCode('asha@example.com');

        $this->postJson('/api/v1/auth/email/verify-otp', ['challengeId' => $data['challengeId'], 'code' => $data['devCode']])
            ->assertOk()
            ->assertJsonPath('data.requiresOtp', true);
    }

    public function test_code_is_shown_on_production_only_when_switched_on_and_mail_is_not_sent(): void
    {
        Mail::fake();
        $this->createUser(['email' => 'asha@example.com']);
        $this->app->detectEnvironment(fn () => 'production');

        config(['mail.default' => 'log']);
        $this->assertArrayNotHasKey('devCode', $this->sendCode('asha@example.com'));

        config(['navesta.otp.show_code_without_sms' => true]);
        $this->assertArrayHasKey('devCode', $this->sendCode('asha@example.com'));

        // Real email switched on: never shown
        config(['mail.default' => 'brevo']);
        $this->assertArrayNotHasKey('devCode', $this->sendCode('asha@example.com'));
    }

    public function test_failed_delivery_is_reported_to_the_customer(): void
    {
        config(['mail.default' => 'brevo', 'mail.mailers.brevo.key' => 'test-key']);
        Http::fake(['api.brevo.com/*' => Http::response(['message' => 'Key not found'], 401)]);
        $this->createUser(['email' => 'asha@example.com']);

        $this->postJson('/api/v1/auth/email/send-otp', ['email' => 'asha@example.com'])->assertStatus(503);
    }

    public function test_brevo_transport_sends_over_https(): void
    {
        config([
            'mail.default' => 'brevo',
            'mail.mailers.brevo.key' => 'test-key',
            'mail.from' => ['address' => 'no-reply@navesta.in', 'name' => 'Navesta'],
        ]);
        Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<abc@brevo>'], 201)]);

        Mail::to('asha@example.com')->send(new SignInCode('123456', 10, 'Asha'));

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && $request->hasHeader('api-key', 'test-key')
            && $request['sender'] === ['email' => 'no-reply@navesta.in', 'name' => 'Navesta']
            && $request['to'] === [['email' => 'asha@example.com']]
            && $request['subject'] === 'Your Navesta sign-in code: 123456'
            && str_contains($request['htmlContent'], '123456')
            && str_contains($request['textContent'], '123456'));
    }
}
