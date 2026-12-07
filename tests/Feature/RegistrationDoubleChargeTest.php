<?php

namespace Tests\Feature;

use App\Models\EventRegistrationLog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RegistrationDoubleChargeTest extends TestCase
{
    use RefreshDatabase;

    private const SLUG = 'mission-viejo-ca-quarterly-dinner-mixer';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ValidateCsrfToken::class);

        Cache::put('amcob:event:' . self::SLUG, [
            'id' => 9,
            'allow_multiple_guests' => false,
            'max_guests_per_registration' => 1,
        ], 300);
    }

    public function test_a_second_submit_after_success_does_not_charge_again(): void
    {
        $registerCalls = 0;
        Http::fake(function ($request) use (&$registerCalls) {
            if (str_contains($request->url(), '/register')) {
                $registerCalls++;

                return Http::response([
                    'message' => 'Registration successful.',
                    'data' => [
                        'guest_count' => 1,
                        'payment' => ['amount' => 25, 'currency' => 'USD', 'transaction_id' => 'txn_1'],
                        'ticket' => [
                            'event_id' => 9,
                            'event_title' => 'Mission Viejo Mixer',
                            'ticket_name' => 'General',
                            'email' => 'guest@example.com',
                            'check_in_token' => 'token-1',
                        ],
                    ],
                ], 200);
            }

            return Http::response(['ok' => true], 200);
        });

        $this->postRegistration()->assertRedirect(route('events.show', self::SLUG));
        $this->postRegistration()->assertSessionHasErrors('registration');

        $this->assertSame(1, $registerCalls);
        $this->assertSame(1, EventRegistrationLog::where('status', 'confirmed')->count());
    }

    public function test_a_timeout_blocks_another_charge_for_the_same_email(): void
    {
        $registerCalls = 0;
        Http::fake(function ($request) use (&$registerCalls) {
            if (str_contains($request->url(), '/register')) {
                $registerCalls++;
                throw new ConnectionException(
                    'cURL error 28: Operation timed out after 60002 milliseconds with 0 bytes received'
                );
            }

            return Http::response(['ok' => true], 200);
        });

        $this->postRegistration()->assertSessionHasErrors('registration');
        $this->postRegistration()->assertSessionHasErrors('registration');

        $this->assertSame(1, $registerCalls);
        $this->assertSame('uncertain', EventRegistrationLog::first()->status);
    }

    public function test_a_declined_card_can_be_submitted_again(): void
    {
        $registerCalls = 0;
        Http::fake(function ($request) use (&$registerCalls) {
            if (str_contains($request->url(), '/register')) {
                $registerCalls++;

                return Http::response(['message' => 'Card was declined.', 'data' => null], 422);
            }

            return Http::response(['ok' => true], 200);
        });

        $this->postRegistration()->assertSessionHasErrors('registration');
        $this->postRegistration()->assertSessionHasErrors('registration');

        $this->assertSame(2, $registerCalls);
        $this->assertSame(2, EventRegistrationLog::where('status', 'failed')->count());
    }

    private function postRegistration()
    {
        return $this->post(route('events.register', ['slug' => self::SLUG]), [
            'ticket_id' => 4,
            'email' => 'guest@example.com',
            'first_name' => 'Alex',
            'last_name' => 'Guest',
        ]);
    }
}
