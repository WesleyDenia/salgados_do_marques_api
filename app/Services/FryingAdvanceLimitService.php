<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Store;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

/** Compares projections so existing exceptions do not prohibit unrelated work. */
class FryingAdvanceLimitService
{
    public function __construct(
        protected FryingPlanningService $planning,
        protected SettingService $settings,
    ) {}

    /** @return array<int, int> Seconds between the first planned action and pickup, by order. */
    public function snapshot(string $date, Store $store, ?Order $candidate = null, ?int $ignoredOrderId = null, bool $force = false, ?array $context = null): array
    {
        if (! $force && $this->limitSeconds() === 0) {
            return [];
        }

        $plan = $this->planning->forDateAndStore($date, $store, $candidate, $ignoredOrderId, $context);
        $advance = [];
        foreach ($plan['slots'] as $slot) {
            foreach ($slot['tasks'] as $task) {
                if ($task['pickup_at'] === null) {
                    continue;
                }
                $seconds = $task['pickup_at']->getTimestamp()
                    - ($task['heating_start_at'] ?? $task['start_at'])->getTimestamp();
                $orderId = (int) $task['order_id'];
                $advance[$orderId] = max($advance[$orderId] ?? 0, $seconds);
            }
        }

        return $advance;
    }

    /** @param array<int, int> $before @param array<int, int> $after */
    public function assertNotWorsened(array $before, array $after, bool $allowException, ?int $configuredLimitSeconds = null): void
    {
        $limit = $configuredLimitSeconds ?? $this->limitSeconds();
        if ($limit === 0 || $allowException) {
            return;
        }

        foreach ($after as $orderId => $seconds) {
            if ($seconds >= $limit && $seconds > ($before[$orderId] ?? 0)) {
                throw ValidationException::withMessages([
                    'allow_preparation_capacity_overflow' => sprintf(
                        'O planeamento da encomenda #%d atinge o limite de antecipação. Escolha outro horário ou peça uma exceção autorizada.',
                        $orderId,
                    ),
                ]);
            }
        }
    }

    public function limitSeconds(): int
    {
        return max(0, (int) ($this->settings->findRecord('FRYING_MAX_ADVANCE_MINUTES')?->value ?? 0)) * 60;
    }

    public function invalidateAvailability(string $date, Store $store): void
    {
        $key = 'frying_availability_revision_'.$store->id.'_'.$date;
        Cache::add($key, 0, now()->addDays(30));
        Cache::increment($key);
    }

    /** Serialize configuration changes with orders and reject newly exceeded limits. */
    public function guardConfiguration(array $storeIds, callable $change, bool $allowException = false): mixed
    {
        return DB::transaction(function () use ($storeIds, $change, $allowException) {
            sort($storeIds);
            $stores = Store::query()->whereIn('id', $storeIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($this->limitSeconds() === 0 || $allowException) {
                return $change();
            }
            $timezone = (string) $this->settings->get('ORDER_TIMEZONE', 'Europe/Lisbon');
            $today = now($timezone)->startOfDay();
            $orders = Order::query()->whereIn('store_id', $storeIds)->whereIn('status', ['placed', 'accepted', 'ready', 'preparing'])
                ->where(fn ($query) => $query->whereDate('pickup_date', '>=', $today->format('Y-m-d'))
                    ->orWhere(fn ($legacy) => $legacy->whereNull('pickup_date')->where('scheduled_at', '>=', $today->copy()->utc())))
                ->get();
            $days = [];
            foreach ($orders as $order) {
                $date = $order->pickupDateForDisplay($timezone);
                if ($date !== null && $stores->has($order->store_id)) {
                    $days[$order->store_id.':'.$date] = [$stores->get($order->store_id), $date];
                }
            }
            $before = [];
            $warningsBefore = [];
            foreach ($days as $key => [$store, $date]) {
                $before[$key] = $this->snapshot($date, $store);
                $warningsBefore[$key] = $this->planning->forDateAndStore($date, $store)['warnings'];
            }
            $result = $change();
            foreach ($days as $key => [$store, $date]) {
                $after = $this->snapshot($date, $store);
                $this->assertNotWorsened($before[$key], $after, false);
                $warningsAfter = $this->planning->forDateAndStore($date, $store)['warnings'];
                if (array_diff_key($before[$key], $after) || array_diff($warningsAfter, $warningsBefore[$key])) {
                    throw ValidationException::withMessages(['allow_frying_limit_exception' => 'A alteração deixaria encomendas sem planeamento de fritura. Autorize uma exceção para continuar.']);
                }
            }

            return $result;
        });
    }
}
