<?php

namespace Tests\Feature;

use App\Models\EventRegistrationLog;
use App\Services\AmcobEventsService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EventRegistrationCheckTest extends TestCase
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

    public function test_check_registration_returns_the_crm_payload(): void
    {
        Http::fake([
            '*/events/' . self::SLUG . '/check-registration' => Http::response([
                'data' => [
                    'can_continue' => true,
                    'already_registered' => false,
                    'is_member' => false,
                    'payment_required' => true,
                    'code' => null,
                    'message' => null,
                ],
            ], 200),
        ]);

        $result = app(AmcobEventsService::class)->checkRegistration(self::SLUG, 'guest@example.com');

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['can_continue']);
        $this->assertTrue($result['data']['payment_required']);
        $this->assertFalse($result['data']['already_registered']);
    }

    public function test_check_endpoint_passes_through_a_member_free_path(): void
    {
        Http::fake([
            '*/events/' . self::SLUG . '/check-registration' => Http::response([
                'data' => [
                    'can_continue' => true,
                    'already_registered' => false,
                    'is_member' => true,
                    'payment_required' => false,
                    'code' => null,
                    'message' => null,
                ],
            ], 200),
        ]);

        $this->postJson(route('events.check-registration', ['slug' => self::SLUG]), [
            'email' => 'member@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('data.can_continue', true)
            ->assertJsonPath('data.is_member', true)
            ->assertJsonPath('data.payment_required', false);
    }

    public function test_an_already_registered_email_is_not_sent_to_checkout(): void
    {
        $registerCalls = 0;
        Http::fake(function ($request) use (&$registerCalls) {
            if (str_contains($request->url(), '/check-registration')) {
                return Http::response([
                    'data' => [
                        'can_continue' => false,
                        'already_registered' => true,
                        'is_member' => false,
                        'payment_required' => true,
                        'code' => 'already_registered',
                        'message' => "You're already registered for this event.",
                    ],
                ], 200);
            }

            if (str_ends_with(rtrim($request->url(), '/'), '/register')) {
                $registerCalls++;
            }

            return Http::response(['ok' => true], 200);
        });

        $this->post(route('events.register', ['slug' => self::SLUG]), [
            'ticket_id' => 4,
            'email' => 'guest@example.com',
            'first_name' => 'Alex',
            'last_name' => 'Guest',
        ])->assertSessionHasErrors([
            'registration' => "You're already registered for this event.",
        ]);

        $this->assertSame(0, $registerCalls);
        $this->assertSame(0, EventRegistrationLog::count());
    }

    public function test_a_member_registers_without_payment(): void
    {
        $registerPayload = null;
        Http::fake(function ($request) use (&$registerPayload) {
            if (str_contains($request->url(), '/check-registration')) {
                return Http::response([
                    'data' => [
                        'can_continue' => true,
                        'already_registered' => false,
                        'is_member' => true,
                        'payment_required' => false,
                        'code' => null,
                        'message' => null,
                    ],
                ], 200);
            }

            if (str_ends_with(rtrim($request->url(), '/'), '/register')) {
                $registerPayload = $request->data();

                return Http::response([
                    'message' => 'Registration successful.',
                    'data' => [
                        'guest_count' => 1,
                        'payment' => ['status' => 'free', 'amount' => 0],
                        'ticket' => [
                            'event_id' => 9,
                            'email' => 'member@example.com',
                            'check_in_token' => 'token-member',
                        ],
                    ],
                ], 201);
            }

            return Http::response(['ok' => true], 200);
        });

        $this->post(route('events.register', ['slug' => self::SLUG]), [
            'ticket_id' => 4,
            'email' => 'member@example.com',
            'first_name' => 'Sara',
            'last_name' => 'Ahmed',
            'card_number' => '4111111111111111',
            'card_expiration' => '12/30',
            'card_cvv' => '123',
        ])->assertRedirect(route('events.show', self::SLUG));

        $this->assertIsArray($registerPayload);
        $this->assertSame(4, $registerPayload['ticket_id'] ?? null);
        $this->assertSame('member@example.com', $registerPayload['email'] ?? null);
        $this->assertArrayNotHasKey('payment', $registerPayload);
    }

    public function test_a_paid_guest_still_sends_payment(): void
    {
        $registerPayload = null;
        Http::fake(function ($request) use (&$registerPayload) {
            if (str_contains($request->url(), '/check-registration')) {
                return Http::response([
                    'data' => [
                        'can_continue' => true,
                        'already_registered' => false,
                        'is_member' => false,
                        'payment_required' => true,
                        'code' => null,
                        'message' => null,
                    ],
                ], 200);
            }

            if (str_ends_with(rtrim($request->url(), '/'), '/register')) {
                $registerPayload = $request->data();

                return Http::response([
                    'message' => 'Registration successful.',
                    'data' => [
                        'guest_count' => 1,
                        'ticket' => [
                            'event_id' => 9,
                            'email' => 'guest@example.com',
                            'check_in_token' => 'token-1',
                        ],
                    ],
                ], 200);
            }

            return Http::response(['ok' => true], 200);
        });

        $this->post(route('events.register', ['slug' => self::SLUG]), [
            'ticket_id' => 4,
            'email' => 'guest@example.com',
            'first_name' => 'Alex',
            'last_name' => 'Guest',
            'card_number' => '4111111111111111',
            'card_expiration' => '12/30',
            'card_cvv' => '123',
        ])->assertRedirect(route('events.show', self::SLUG));

        $this->assertIsArray($registerPayload);
        $this->assertSame('4111111111111111', data_get($registerPayload, 'payment.card.number'));
    }
}
