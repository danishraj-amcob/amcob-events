<?php

namespace App\Services;

use App\Support\EventsDiscovery\EventsCatalogClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class AmcobEventsService implements EventsCatalogClient
{
    protected string $baseUrl;
    protected string $apiKey;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.amcob_events.base_url'), '/');
        $this->apiKey = config('services.amcob_events.api_key');
    }

    protected function client(int $timeout = 15)
    {
        return Http::baseUrl($this->baseUrl)
            ->withHeaders(['X-Events-Api-Key' => $this->apiKey])
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout($timeout);
    }

    /**
     * Catalog reads fail closed. Checkout must not surface a raw connection error.
     *
     * @param  callable(): Response  $request
     */
    protected function attempt(callable $request): ?Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            report($e);

            return null;
        }
    }

    protected function outcome(?Response $response, string $unreachableMessage): array
    {
        if (! $response) {
            return [
                'success' => false,
                'status' => 504,
                'message' => $unreachableMessage,
                'data' => null,
            ];
        }

        return [
            'success' => $response->successful(),
            'status' => $response->status(),
            'message' => $response->json('message'),
            'data' => $response->json('data'),
        ];
    }

    /**
     * GET /events — list published events.
     */
    public function listEvents(array $params = []): array
    {
        $response = $this->attempt(fn () => $this->client()->get('/events', $params));

        if (! $response || $response->failed()) {
            if ($response) {
                report(new \RuntimeException('AMCOB events list failed: ' . $response->status()));
            }
            return ['data' => [], 'meta' => null];
        }

        return $response->json();
    }

    /**
     * GET /events/filters — countries, states, cities, categories for dropdowns.
     * Supports optional cascade: ?country=US, ?country=US&state=IL, etc.
     */
    public function filters(array $params = []): array
    {
        $response = $this->attempt(fn () => $this->client()->get('/events/filters', $params));

        if (! $response || $response->failed()) {
            return ['countries' => [], 'states' => [], 'cities' => [], 'categories' => []];
        }

        return $response->json('data') ?? ['countries' => [], 'states' => [], 'cities' => [], 'categories' => []];
    }

    /**
     * GET /events/{slug} — single event detail.
     */
    public function find(string $slug, ?string $invite = null): ?array
    {
        $response = $this->attempt(fn () => $this->client()->get("/events/{$slug}", array_filter([
            'invite' => $invite,
        ])));

        if (! $response || $response->status() === 404) {
            return null;
        }

        if ($response->failed()) {
            report(new \RuntimeException("AMCOB event detail failed for {$slug}: " . $response->status()));
            return null;
        }

        return $response->json('data');
    }

    /**
     * POST /events/{slug}/check-registration — look up an email before checkout.
     * This does not charge or enroll. A 200 body is branched on data.can_continue.
     */
    public function checkRegistration(string $slug, string $email): array
    {
        $response = $this->attempt(fn () => $this->client()->post("/events/{$slug}/check-registration", [
            'email' => $email,
        ]));

        return $this->outcome($response, 'Registration could not be checked because the events service did not respond. Please try again.');
    }

    /**
     * POST /events/{slug}/preview-coupon — validate coupon + preview discounted price.
     */
    public function previewCoupon(string $slug, array $payload): array
    {
        $response = $this->attempt(fn () => $this->client()->post("/events/{$slug}/preview-coupon", $payload));

        return $this->outcome($response, 'The coupon could not be checked because the events service did not respond. Please try again.');
    }

    /**
     * POST /events/{slug}/register — register + pay.
     * Returns a normalized array so the controller doesn't need to know
     * about HTTP status codes.
     *
     * Checkout waits on Authorize.net and sends no bytes until the charge
     * finishes, so this call gets a longer timeout than catalog reads.
     */
    public function register(string $slug, array $payload): array
    {
        try {
            $response = $this->client(60)->post("/events/{$slug}/register", $payload);
        } catch (ConnectionException $e) {
            report($e);

            // "Operation timed out" means the charge was sent and the gateway
            // never answered. A retry could bill the same person again.
            $mayHaveCharged = str_contains($e->getMessage(), 'Operation timed out');

            return [
                'success' => false,
                'status' => 504,
                'message' => $mayHaveCharged
                    ? 'The payment service did not respond in time. Check your email for a ticket before trying again, so you are not charged twice.'
                    : 'Registration could not be completed because the events service could not be reached. Please try again.',
                'data' => null,
                'may_have_charged' => $mayHaveCharged,
            ];
        }

        return [
            'success' => $response->successful(),
            'status' => $response->status(),
            'message' => $response->json('message'),
            'data' => $response->json('data'),
            'may_have_charged' => false,
        ];
    }

    /**
     * GET /events/{slug}/feedback — load feedback form (prefill + token validation).
     */
    public function getFeedback(string $slug, string $token): array
    {
        $response = $this->attempt(fn () => $this->client()->get("/events/{$slug}/feedback", [
            'token' => $token,
        ]));

        return $this->outcome($response, 'Feedback could not be loaded because the events service did not respond. Please try again.');
    }

    /**
     * POST /events/{slug}/feedback — submit post-event feedback.
     */
    public function submitFeedback(string $slug, array $payload): array
    {
        $response = $this->attempt(fn () => $this->client()->post("/events/{$slug}/feedback", $payload));

        return $this->outcome($response, 'Feedback could not be submitted because the events service did not respond. Please try again.');
    }
}
