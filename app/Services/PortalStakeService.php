<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin client for the CRM's STAKE redemption-token endpoints.
 * Uses the same base URL and X-Events-Api-Key as AmcobEventsService —
 * no separate credential needed.
 */
class PortalStakeService
{
    private function client()
    {
        return Http::baseUrl(rtrim(config('services.amcob_events.base_url', 'https://erp.amcob.org/api/v1'), '/'))
            ->withHeaders(['X-Events-Api-Key' => config('services.amcob_events.api_key')])
            ->acceptJson()
            ->timeout(10);
    }

    /**
     * Verify a pending redemption token.
     * Returns ['valid' => true, 'points' => 500, 'dollar_value' => 25.0, 'event_id' => 111]
     * or ['valid' => false, 'message' => '...'] on failure.
     */
    public function verifyToken(string $token): array
    {
        try {
            $response = $this->client()->get('/stake/verify-token', ['token' => $token]);

            if ($response->successful()) {
                $data = $response->json() ?? [];
                // Compute dollar_value from points if the CRM doesn't return it directly
                if (! isset($data['dollar_value']) && isset($data['points'])) {
                    $data['dollar_value'] = round((float) $data['points'] * 0.05, 2);
                }
                return $data;
            }

            return ['valid' => false, 'message' => $response->json('message') ?? 'Token invalid or expired.'];
        } catch (\Throwable $e) {
            Log::warning('PortalStakeService::verifyToken error: ' . $e->getMessage());
            return ['valid' => false, 'message' => 'Could not verify token.'];
        }
    }

    /**
     * Consume a redemption token after a successful registration.
     * Non-blocking — a failure never rolls back a completed registration.
     */
    public function consumeToken(string $token, ?string $registrationRef = null): bool
    {
        try {
            $response = $this->client()->post('/stake/consume-token', array_filter([
                'token'            => $token,
                'registration_ref' => $registrationRef,
            ]));

            if ($response->successful() && $response->json('ok') === true) {
                return true;
            }

            Log::warning('PortalStakeService::consumeToken failed', [
                'status'   => $response->status(),
                'response' => $response->json(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('PortalStakeService::consumeToken error: ' . $e->getMessage());
        }

        return false;
    }
}
