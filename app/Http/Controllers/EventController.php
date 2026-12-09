<?php

namespace App\Http\Controllers;

use App\Http\Requests\EventRegistrationRequest;
use App\Models\EventRegistrationLog;
use App\Services\AmcobEventsService;
use App\Services\PortalStakeService;
use App\Support\Events\EventDetailNormalizer;
use App\Support\EventsDiscovery\DiscoveryHomepage;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EventController extends Controller
{
    public function __construct(
        protected AmcobEventsService $events,
        protected DiscoveryHomepage $discoveryHomepage,
        protected PortalStakeService $portalStake,
    ) {}

    public function index(Request $request)
    {
        $discovery = $this->discoveryHomepage->build([
            'tag' => $request->query('tag'),
            'q' => $request->query('q'),
            'direction' => $request->query('direction'),
            'city' => $request->query('city'),
            'state' => $request->query('state'),
            'country' => $request->query('country'),
            'platform' => $request->query('platform'),
            'page' => $request->query('page', 1),
        ], [
            'feed_url' => route('events.discovery'),
            'config' => [
                'default_view' => 'calendar',
                'default_tab' => 'all',
                'detail_url_template' => '/{slug}',
                'features' => [
                    'hero' => true,
                    'load_more' => true,
                ],
            ],
        ]);

        return view('events.index', [
            'discovery' => $discovery,
        ]);
    }

    /**
     * JSON feed for discovery Load more / tab pagination.
     */
    public function discovery(Request $request): \Illuminate\Http\JsonResponse
    {
        return response()->json($this->discoveryHomepage->feed([
            'tab' => $request->query('tab'),
            'page' => $request->query('page', 1),
            'per_page' => $request->query('per_page', DiscoveryHomepage::PER_PAGE),
            'tag' => $request->query('tag'),
            'city' => $request->query('city'),
            'state' => $request->query('state'),
            'country' => $request->query('country'),
            'q' => $request->query('q'),
        ]));
    }

    public function cards(Request $request): \Illuminate\Http\JsonResponse
    {
        $tab       = in_array($request->query('tab'), ['upcoming', 'current', 'past', 'all']) ? $request->query('tab') : 'upcoming';
        $page      = max((int) $request->query('page', 1), 1);
        $direction = in_array($request->query('direction'), ['asc', 'desc']) ? $request->query('direction') : 'asc';
        $tag       = $request->query('tag');
        $city      = $request->query('city');
        $state     = $request->query('state');
        $country   = $request->query('country');
        $platform  = $request->query('platform');

        $params = array_filter([
            'sort'      => 'starts_at',
            'direction' => $direction,
            'per_page'  => 6,
            'tag'       => $tag,
            'city'      => $city,
            'state'     => $state,
            'country'   => $country,
            'platform'  => $platform,
        ]);

        if ($tab !== 'all') {
            match ($tab) {
                'current' => $params['current']  = 1,
                'past'    => $params['past']     = 1,
                default   => $params['upcoming'] = 1,
            };
        }

        if ($tab !== 'current' && $page > 1) {
            $params['page'] = $page;
        }

        $cacheKey = 'amcob:events:cards:' . md5(json_encode($params));
        $result   = Cache::remember($cacheKey, 120, fn () => $this->events->listEvents($params));
        $events   = $result['data'] ?? [];
        $meta     = $result['meta'] ?? null;
        $isPast   = $tab === 'past';

        $html = '';
        foreach ($events as $event) {
            $html .= view('events._card', ['event' => $event, 'past' => $isPast])->render();
        }

        $hasMore = $tab !== 'current' && $meta && ($meta['current_page'] ?? 1) < ($meta['last_page'] ?? 1);

        return response()->json([
            'html'      => $html,
            'meta'      => $meta,
            'count'     => count($events),
            'has_more'  => $hasMore,
            'next_page' => $hasMore ? (($meta['current_page'] ?? 1) + 1) : null,
        ]);
    }

    public function filterOptions(Request $request): \Illuminate\Http\JsonResponse
    {
        $params = array_filter([
            'country' => $request->query('country'),
            'state'   => $request->query('state'),
            'city'    => $request->query('city'),
        ]);

        $key  = 'amcob:events:filters:' . md5(json_encode($params));
        $data = Cache::remember($key, 3600, fn () => $this->events->filters($params));

        return response()->json($data);
    }

    public function show(Request $request, string $slug)
    {
        $event = $this->cachedEvent($slug);

        abort_if(is_null($event), 404);

        $stakeDiscount = null;
        $stakeToken    = trim((string) $request->query('stake_token', ''));

        if ($stakeToken !== '') {
            $result = $this->portalStake->verifyToken($stakeToken);
            if (! empty($result['valid'])) {
                $stakeDiscount = [
                    'token'       => $stakeToken,
                    'points'      => (int) $result['points'],
                    'dollar_value'=> (float) $result['dollar_value'],
                    'event_id'    => (int) $result['event_id'],
                ];
            }
        }

        return view('events.show', [
            'event'         => EventDetailNormalizer::normalize($event),
            'stakeDiscount' => $stakeDiscount,
        ]);
    }

    private function cachedEvent(string $slug): ?array
    {
        $key = 'amcob:event:' . $slug;
        $cached = Cache::get($key);

        if ($cached !== null) {
            return $cached;
        }

        $event = $this->events->find($slug);

        if ($event !== null) {
            Cache::put($key, $event, 300);
        }

        return $event;
    }

    public function previewCoupon(Request $request, string $slug): \Illuminate\Http\JsonResponse
    {
        $couponCode = trim((string) $request->input('coupon_code', ''));
        $ticketId   = $request->input('ticket_id');

        if ($couponCode === '' || !$ticketId) {
            return response()->json(['message' => 'coupon_code and ticket_id are required.'], 422);
        }

        $result = $this->events->previewCoupon($slug, [
            'coupon_code' => $couponCode,
            'ticket_id'   => (int) $ticketId,
        ]);

        return response()->json(
            ['success' => $result['success'], 'message' => $result['message'], 'data' => $result['data']],
            $result['success'] ? 200 : ($result['status'] ?: 422)
        );
    }

    public function checkRegistration(Request $request, string $slug): \Illuminate\Http\JsonResponse
    {
        $email = strtolower(trim((string) $request->input('email', '')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'A valid email is required.', 'data' => null], 422);
        }

        $result = $this->events->checkRegistration($slug, $email);
        $data = is_array($result['data'] ?? null) ? $result['data'] : null;

        if (!$result['success'] || $data === null || !array_key_exists('can_continue', $data)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Registration could not be checked. Please try again.',
                'data' => null,
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function register(EventRegistrationRequest $request, string $slug)
    {
        $data = $request->validated();
        $stakeToken = trim((string) ($data['stake_token'] ?? ''));
        $event = $this->cachedEvent($slug) ?? [];
        $allowMultipleGuests = !empty($event['allow_multiple_guests']);
        $maxGuestsPerRegistration = max(1, (int) ($event['max_guests_per_registration'] ?? 1));

        $guestFields = ['email', 'first_name', 'last_name', 'phone', 'job_title', 'company_name', 'linkedin_url'];
        $cleanGuest = function (array $guest) use ($guestFields): array {
            $row = [];
            foreach ($guestFields as $field) {
                if (!array_key_exists($field, $guest)) {
                    continue;
                }
                $value = is_string($guest[$field]) ? trim($guest[$field]) : $guest[$field];
                if ($value !== null && $value !== '') {
                    $row[$field] = $value;
                }
            }

            return $row;
        };

        if (!empty($data['guests']) && is_array($data['guests'])) {
            if (!$allowMultipleGuests) {
                return back()
                    ->withInput()
                    ->withErrors(['registration' => 'This event does not allow multi-guest registration.']);
            }

            $guests = array_values(array_filter(array_map(
                fn ($g) => is_array($g) ? $cleanGuest($g) : [],
                $data['guests']
            )));
            if (count($guests) > $maxGuestsPerRegistration) {
                return back()
                    ->withInput()
                    ->withErrors(['registration' => 'You can register up to ' . $maxGuestsPerRegistration . ' guests for this event.']);
            }

            $payload = array_filter([
                'ticket_id'   => $data['ticket_id'],
                'guests'      => $guests,
                'coupon_code' => $data['coupon_code'] ?? null,
                'stake_token' => $stakeToken ?: null,
            ], fn ($v) => $v !== null && $v !== '');

            $primary = $guests[0] ?? [];
        } else {
            $primary = $cleanGuest($data);
            $payload = array_filter(array_merge($primary, [
                'ticket_id'   => $data['ticket_id'],
                'coupon_code' => $data['coupon_code'] ?? null,
                'stake_token' => $stakeToken ?: null,
            ]), fn ($v) => $v !== null && $v !== '');
        }

        if (!empty($data['card_number'])) {
            $payload['payment'] = [
                'card' => [
                    'number'     => $data['card_number'],
                    'expiration' => $data['card_expiration'],
                    'cvv'        => $data['card_cvv'] ?? null,
                ],
            ];
        }

        $people = $this->registrationPeople($data, $primary);
        $gate = $this->gateRegistrationCheckout($slug, $people);
        if ($gate instanceof RedirectResponse) {
            return $gate;
        }
        if (empty($gate['payment_required'])) {
            unset($payload['payment']);
        }

        $claim = $this->claimRegistrationCharge($slug, $people, $data['ticket_id']);
        if ($claim instanceof RedirectResponse) {
            return $claim;
        }

        // Checkout can wait on the payment gateway longer than the default PHP limit.
        set_time_limit(90);

        try {
            $result = $this->events->register($slug, $payload);
            $resultData = is_array($result['data'] ?? null) ? $result['data'] : [];

            $tickets = [];
            if (!empty($resultData['tickets']) && is_array($resultData['tickets'])) {
                $tickets = array_values(array_filter($resultData['tickets'], 'is_array'));
            } elseif (!empty($resultData['ticket']) && is_array($resultData['ticket'])) {
                $tickets = [$resultData['ticket']];
            }

            $this->settleRegistrationCharge($claim['logs'], $tickets, $result, $resultData);
        } catch (\Throwable $e) {
            $this->settleRegistrationCharge($claim['logs'], [], [
                'success' => false,
                'status' => 504,
                'may_have_charged' => true,
            ], []);
            throw $e;
        } finally {
            $this->releaseRegistrationLocks($claim['locks']);
        }

        $primaryTicket = $tickets[0] ?? null;
        $guestCount = (int) ($resultData['guest_count']
            ?? (!empty($data['guests']) ? count($data['guests']) : 1));

        if (!$result['success']) {
            return back()
                ->withInput()
                ->withErrors(['registration' => $result['message'] ?? 'Registration could not be completed.']);
        }

        // STAKE token is consumed by the CRM within the registration transaction.

        // Award 2,000 ticket-purchase STAKE points via CRM (fire-and-forget, never blocks registration)
        $registrantEmail = $primary['email'] ?? null;
        $crmEventId      = $primaryTicket['event_id'] ?? ($event['id'] ?? null);
        if ($registrantEmail && $crmEventId) {
            try {
                Http::baseUrl(rtrim(config('services.amcob_events.base_url'), '/'))
                    ->withHeaders(['X-Events-Api-Key' => config('services.amcob_events.api_key')])
                    ->timeout(5)
                    ->post('/stake/award-ticket-points', [
                        'email'    => $registrantEmail,
                        'event_id' => (int) $crmEventId,
                    ]);
            } catch (\Throwable $e) {
                Log::warning('STAKE ticket-points award failed', [
                    'slug'  => $slug,
                    'email' => $registrantEmail,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Cache::forget('amcob:event:' . $slug);

        return redirect()
            ->route('events.show', $slug)
            ->with('success', $result['message'] ?? 'Registration successful! Check your email for your ticket.')
            ->with('registration_ticket', $primaryTicket)
            ->with('registration_tickets', $tickets)
            ->with('registration_guest_count', $guestCount);
    }

    /**
     * One row per guest email. A second checkout for any of these emails is
     * refused while a charge is in flight, confirmed, or may already have settled.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $primary
     * @return list<array{email: string, first_name: ?string, last_name: ?string, phone: ?string}>
     */
    private function registrationPeople(array $data, array $primary): array
    {
        $people = [];
        $guests = (!empty($data['guests']) && is_array($data['guests'])) ? $data['guests'] : [$primary];

        foreach ($guests as $guest) {
            if (!is_array($guest)) {
                continue;
            }
            $email = strtolower(trim((string) ($guest['email'] ?? '')));
            if ($email === '' || isset($people[$email])) {
                continue;
            }
            $people[$email] = [
                'email' => $email,
                'first_name' => isset($guest['first_name']) ? trim((string) $guest['first_name']) : null,
                'last_name' => isset($guest['last_name']) ? trim((string) $guest['last_name']) : null,
                'phone' => isset($guest['phone']) ? trim((string) $guest['phone']) : null,
            ];
        }

        return array_values($people);
    }

    /**
     * Apply check-registration before any charge.
     * can_continue false stops checkout. payment_required false drops card data
     * so CRM members register as free guests. A failed lookup does not block.
     *
     * @param  list<array{email: string, first_name: ?string, last_name: ?string, phone: ?string}>  $people
     * @return array{payment_required: bool}|RedirectResponse
     */
    private function gateRegistrationCheckout(string $slug, array $people): array|RedirectResponse
    {
        $messages = [];
        $paymentRequired = false;
        $sawSuccessfulCheck = false;

        foreach ($people as $person) {
            $result = $this->events->checkRegistration($slug, $person['email']);
            $data = is_array($result['data'] ?? null) ? $result['data'] : null;
            if (!$result['success'] || $data === null || !array_key_exists('can_continue', $data)) {
                $paymentRequired = true;
                continue;
            }

            $sawSuccessfulCheck = true;

            if (!$data['can_continue']) {
                $message = trim((string) ($data['message'] ?? ''));
                $messages[] = $message !== ''
                    ? $message
                    : 'This email is already registered for this event.';
                continue;
            }

            if (!array_key_exists('payment_required', $data) || $data['payment_required'] !== false) {
                $paymentRequired = true;
            }
        }

        if ($messages !== []) {
            return back()
                ->withInput()
                ->withErrors(['registration' => implode(' ', array_values(array_unique($messages)))]);
        }

        return [
            // Unknown lookup keeps payment if the browser sent a card.
            'payment_required' => $paymentRequired || !$sawSuccessfulCheck,
        ];
    }

    /**
     * @param  list<array{email: string, first_name: ?string, last_name: ?string, phone: ?string}>  $people
     * @return array{locks: list<Lock>, logs: list<EventRegistrationLog>}|RedirectResponse
     */
    private function claimRegistrationCharge(string $slug, array $people, mixed $ticketId): array|RedirectResponse
    {
        if ($people === []) {
            return back()
                ->withInput()
                ->withErrors(['registration' => 'A guest email is required before payment can be taken.']);
        }

        $locks = [];
        foreach ($people as $person) {
            $lock = Cache::lock('event-register:' . sha1($slug . '|' . $person['email']), 90);
            if (!$lock->get()) {
                $this->releaseRegistrationLocks($locks);

                return back()
                    ->withInput()
                    ->withErrors(['registration' => 'A payment for this email is already being processed. Check your email before trying again so you are not charged twice.']);
            }
            $locks[] = $lock;
        }

        $alreadyCharged = EventRegistrationLog::query()
            ->where('event_slug', $slug)
            ->whereIn('email', array_column($people, 'email'))
            ->whereIn('status', ['confirmed', 'processing', 'uncertain'])
            ->exists();

        if ($alreadyCharged) {
            $this->releaseRegistrationLocks($locks);

            return back()
                ->withInput()
                ->withErrors(['registration' => 'This email already has a registration or a payment that may still be processing. Check your email before trying again so you are not charged twice.']);
        }

        $logs = [];
        foreach ($people as $person) {
            $logs[] = EventRegistrationLog::create([
                'event_slug' => $slug,
                'ticket_id' => $ticketId,
                'email' => $person['email'],
                'first_name' => $person['first_name'],
                'last_name' => $person['last_name'],
                'phone' => $person['phone'],
                'status' => 'processing',
            ]);
        }

        return ['locks' => $locks, 'logs' => $logs];
    }

    /**
     * @param  list<EventRegistrationLog>  $logs
     * @param  list<array<string, mixed>>  $tickets
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $resultData
     */
    private function settleRegistrationCharge(array $logs, array $tickets, array $result, array $resultData): void
    {
        $statusCode = (int) ($result['status'] ?? 0);
        if (!empty($result['success'])) {
            $status = 'confirmed';
        } elseif ($statusCode >= 400 && $statusCode < 500) {
            $status = 'failed';
        } elseif ($statusCode === 504 && empty($result['may_have_charged'])) {
            $status = 'failed';
        } else {
            $status = 'uncertain';
        }

        $ticketsByEmail = [];
        foreach ($tickets as $ticket) {
            $email = strtolower(trim((string) ($ticket['email'] ?? '')));
            if ($email !== '') {
                $ticketsByEmail[$email] = $ticket;
            }
        }

        foreach ($logs as $index => $log) {
            $ticket = $ticketsByEmail[$log->email] ?? ($index === 0 ? ($tickets[0] ?? null) : null);
            $log->update([
                'event_id' => $ticket['event_id'] ?? null,
                'event_title' => $ticket['event_title'] ?? null,
                'ticket_name' => $ticket['ticket_name'] ?? null,
                'status' => $status,
                'amount' => $resultData['payment']['amount'] ?? null,
                'currency' => $resultData['payment']['currency'] ?? null,
                'transaction_id' => $resultData['payment']['transaction_id'] ?? null,
                'check_in_token' => $ticket['check_in_token'] ?? null,
                'raw_response' => $index === 0 ? $resultData : null,
            ]);
        }
    }

    /**
     * @param  list<Lock>  $locks
     */
    private function releaseRegistrationLocks(array $locks): void
    {
        foreach ($locks as $lock) {
            try {
                $lock->release();
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
