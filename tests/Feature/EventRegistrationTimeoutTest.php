<?php

namespace Tests\Feature;

use App\Services\AmcobEventsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EventRegistrationTimeoutTest extends TestCase
{
    public function test_register_timeout_returns_a_failure_instead_of_throwing(): void
    {
        Http::fake(function () {
            throw new ConnectionException(
                'cURL error 28: Operation timed out after 15002 milliseconds with 0 bytes received'
            );
        });

        $result = app(AmcobEventsService::class)->register('mission-viejo-ca-quarterly-dinner-mixer', [
            'ticket_id' => 88,
            'email' => 'guest@example.com',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame(504, $result['status']);
        $this->assertTrue($result['may_have_charged']);
        $this->assertStringContainsString('not charged twice', $result['message']);
        $this->assertNull($result['data']);
    }

    public function test_register_connect_failure_did_not_reach_the_payment_gateway(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 6: Could not resolve host');
        });

        $result = app(AmcobEventsService::class)->register('mission-viejo-ca-quarterly-dinner-mixer', [
            'ticket_id' => 88,
            'email' => 'guest@example.com',
        ]);

        $this->assertFalse($result['success']);
        $this->assertFalse($result['may_have_charged']);
    }

    public function test_register_keeps_an_api_decline_as_a_normal_failure(): void
    {
        Http::fake([
            '*/events/san-jose-ca-quarterly-dinner-mixer/register' => Http::response([
                'message' => 'Card was declined.',
                'data' => null,
            ], 422),
        ]);

        $result = app(AmcobEventsService::class)->register('san-jose-ca-quarterly-dinner-mixer', [
            'ticket_id' => 88,
            'email' => 'guest@example.com',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame(422, $result['status']);
        $this->assertSame('Card was declined.', $result['message']);
    }

    public function test_register_returns_ticket_data_when_checkout_succeeds(): void
    {
        Http::fake([
            '*/events/calgary-dinner-mixer/register' => Http::response([
                'message' => 'Registration successful.',
                'data' => ['ticket' => ['event_title' => 'Calgary Dinner Mixer']],
            ], 200),
        ]);

        $result = app(AmcobEventsService::class)->register('calgary-dinner-mixer', [
            'ticket_id' => 4,
            'email' => 'guest@example.com',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('Calgary Dinner Mixer', $result['data']['ticket']['event_title']);
    }
}
