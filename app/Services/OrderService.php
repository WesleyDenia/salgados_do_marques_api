<?php

namespace App\Services;

use App\Jobs\SendOrderPlacedWhatsAppJob;
use App\Jobs\SendOrderReadyWhatsAppJob;
use App\Models\Flavor;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPartialWithdrawal;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppQueueItem;
use App\Repositories\OrderRepository;
use App\Repositories\ProductRepository;
use App\Services\Notifications\WhatsAppMessageFormatter;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderService
{
    private const STATUS_LABELS = [
        'placed' => 'Realizado',
        'accepted' => 'Aceito',
        'rejected' => 'Rejeitado',
        'ready' => 'Pronto',
        'preparing' => 'Em preparação',
        'done' => 'Concluído',
        'canceled' => 'Cancelado',
    ];

    private const STATUS_TRANSITIONS = [
        'placed' => ['accepted', 'rejected', 'canceled'],
        'accepted' => ['ready', 'canceled'],
        'rejected' => [],
        'ready' => ['preparing', 'done'],
        'preparing' => ['done'],
        'done' => [],
        'canceled' => [],
    ];

    public function __construct(
        protected OrderRepository $repository,
        protected ProductRepository $products,
        protected AdminFlavorService $flavors,
        protected PlanningSlotCapacityService $slotCapacities,
        protected PreparationCapacityService $preparationCapacities,
        protected SettingService $settings,
        protected StoreService $stores,
        protected WhatsAppMessageFormatter $messages,
        protected WhatsAppQueueService $whatsAppQueue,
        protected CustomerDirectoryService $customerDirectory,
        protected ?CatalogPriceService $catalogPrices = null,
    ) {}

    public function orderSettings(): array
    {
        return [
            'start_time' => $this->settings->get(
                'ORDER_START_TIME',
                $this->settings->get('order_start_time', '12:00')
            ),
            'end_time' => $this->settings->get(
                'ORDER_END_TIME',
                $this->settings->get('order_end_time', '20:00')
            ),
            'minimum_minutes' => (int) $this->settings->get(
                'ORDER_MINIMUM_MINUTES',
                $this->settings->get('order_minimum_minutes', 30)
            ),
            'cancel_minutes' => (int) $this->settings->get(
                'ORDER_CANCEL_MINUTES',
                $this->settings->get('order_cancel_minutes', 60)
            ),
            'timezone' => $this->settings->get(
                'ORDER_TIMEZONE',
                $this->settings->get('order_timezone', 'Europe/Lisbon')
            ),
            'scheduling_window_days' => max(1, (int) $this->settings->get(
                'ORDER_SCHEDULING_WINDOW_DAYS', 15)
            ),
            'settings_version' => (int) $this->settings->get('SETTINGS_VERSION', 1),
        ];
    }

    public function listForUser(int $userId, int $perPage = 20): LengthAwarePaginator
    {
        return $this->repository->paginateForUser($userId, $perPage);
    }

    public function findForUser(Order $order): Order
    {
        return $this->repository->findForUser($order);
    }

    public function whatsappOrderRecipient(): string
    {
        return trim((string) $this->settings->get('WHATSAPP_ORDER_TO', ''));
    }

    public function createForUser(User $actor, array $data): Order
    {
        $orderSettings = $this->orderSettings();
        $pickupSchedule = $this->resolvePickupSchedule($data, $orderSettings['timezone']);
        $scheduled = $pickupSchedule['scheduled_at'];
        $store = $this->stores->findById((int) $data['store_id']);
        $tagIds = $this->normalizeOrderTagIdsForActor($actor, $data['tag_ids'] ?? []);
        $allowScheduleException = $this->shouldAllowScheduleExceptionForActor($actor, $data);
        $allowPreparationOverflow = $this->shouldAllowPreparationCapacityOverflowForActor($actor, $data);
        $sendCustomerMessage = filter_var($data['send_customer_message'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $store) {
            throw ValidationException::withMessages([
                'store_id' => 'A loja selecionada não existe.',
            ]);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $data, $orderSettings, $pickupSchedule, $scheduled, $store, $tagIds, $allowScheduleException, $allowPreparationOverflow, $sendCustomerMessage) {
            $limit = app(FryingAdvanceLimitService::class);
            $date = $scheduled?->copy()->timezone($orderSettings['timezone'])->format('Y-m-d');
            if ($date !== null) {
                Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            }
            $beforeFrying = $date === null ? [] : $limit->snapshot($date, $store);
            $slot = null;

            if ($scheduled !== null) {
                $slot = $this->resolveSlotFromSchedule($scheduled->copy()->timezone($orderSettings['timezone']));

                // Apply slot-specific lead time precedence: Slot Rule > Global Rule (whichever is more restrictive/larger)
                $slotRules = $this->slotCapacities->getOperationalRules();
                $slotLeadTime = (int) ($slotRules['lead_times'][$slot] ?? 0);
                if ($slotLeadTime > (int) $orderSettings['minimum_minutes']) {
                    $orderSettings['minimum_minutes'] = $slotLeadTime;
                }

                $this->stores->validateScheduledPickup($store, $scheduled, $orderSettings, $allowScheduleException);
                $this->assertSlotAvailableForSchedule(
                    $store,
                    $scheduled,
                    $slot,
                    $orderSettings,
                    null,
                    $allowScheduleException
                );
            }

            $items = collect($data['items']);
            $productIds = $items->pluck('product_id')->unique()->values()->all();
            $variantIds = $items->pluck('variant_id')->filter()->unique()->values()->all();
            $products = $this->products->findActiveForOrder($productIds);
            $variants = $this->products->findActiveVariantsForOrder($variantIds);

            if ($products->count() !== count($productIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Um ou mais produtos não estão disponíveis.',
                ]);
            }

            if ($variants->count() !== count($variantIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Uma ou mais opções de pack não estão disponíveis.',
                ]);
            }

            $lineItems = $this->buildOrderLineItems($items, $products, $variants, true, $tagIds, Carbon::now());
            $payment = $this->resolveOrderPayment($data, $lineItems);
            $resolvedCustomer = $this->resolveCustomerContext($actor, $data);

            $order = $this->repository->createWithItems(
                $resolvedCustomer['user_id'],
                (int) $data['store_id'],
                $resolvedCustomer['customer_name'],
                $resolvedCustomer['customer_contact'],
                $payment['status'],
                $slot,
                $scheduled?->copy()->timezone('UTC'),
                $pickupSchedule['pickup_date'],
                $pickupSchedule['pickup_time'],
                $data['notes'] ?? null,
                $lineItems,
                $tagIds,
                null,
                $actor->isStaff() ? 'accepted' : 'placed'
            );
            $order->update(['paid_amount' => $payment['paid_amount']]);

            if ($scheduled !== null) {
                $this->preparationCapacities->allocateOrder($order, $allowPreparationOverflow);
                $limit->assertNotWorsened($beforeFrying, $limit->snapshot($date, $store), $allowPreparationOverflow);
            }
            $order = $order->fresh(['items.variant', 'store', 'user', 'tags', 'preparationAllocations.preparationSlot']);

            if ($resolvedCustomer['notification_contact']) {
                try {
                    $recipient = $this->whatsappOrderRecipient();
                    $flavorIds = $items
                        ->flatMap(fn (array $item) => isset($item['flavors']) && is_array($item['flavors']) ? $item['flavors'] : [])
                        ->map(fn ($flavorId) => (int) $flavorId)
                        ->filter(fn (int $flavorId) => $flavorId > 0)
                        ->unique()
                        ->values()
                        ->all();
                    $flavorNamesById = $this->flavors->namesByIds($flavorIds);
                    $message = $this->messages->orderPlacedSnapshot(
                        (string) $resolvedCustomer['notification_name'],
                        (string) $resolvedCustomer['notification_contact'],
                        $scheduled?->copy()->timezone($orderSettings['timezone']),
                        $lineItems,
                        $flavorNamesById,
                        (float) $order->total,
                        $store->name,
                        $order->payment_status,
                        $payment['paid_amount'],
                        $store->address,
                        $store->latitude,
                        $store->longitude,
                        $pickupSchedule['pickup_date'],
                        $pickupSchedule['pickup_time'],
                    );

                    $recipients = [$recipient];

                    if ($sendCustomerMessage) {
                        $customerRecipient = $this->normalizeCustomerWhatsAppRecipient(
                            (string) $resolvedCustomer['notification_contact']
                        );

                        if ($customerRecipient !== null) {
                            $recipients[] = $customerRecipient;
                        }
                    }

                    foreach ($recipients as $recipient) {
                        $queueItem = $this->whatsAppQueue->enqueue([
                            'type' => WhatsAppQueueItem::TYPE_ORDER_PLACED,
                            'entity_type' => 'order',
                            'entity_id' => $order->id,
                            'recipient_name' => $resolvedCustomer['notification_name'],
                            'phone' => $recipient,
                            'message' => $message,
                        ]);

                        if ($recipient === '') {
                            $this->whatsAppQueue->markFailed($queueItem, 'WHATSAPP_ORDER_TO não configurado.');

                            continue;
                        }

                        SendOrderPlacedWhatsAppJob::dispatch($queueItem->id)
                            ->onQueue('notifications')
                            ->afterCommit();
                    }
                } catch (\Throwable $exception) {
                    Log::warning('[OrderService] Falha ao enfileirar WhatsApp do pedido', [
                        'order_id' => $order->id,
                        'user_id' => $resolvedCustomer['user_id'],
                        'message' => $exception->getMessage(),
                    ]);
                }
            }

            return $order;
        });
    }

    public function availabilityDates(array $data): array
    {
        $settings = $this->orderSettings();
        $store = $this->findAvailableStore((int) $data['store_id']);

        return [
            'store_id' => $store->id,
            'timezone' => $settings['timezone'],
            'dates' => $this->stores->availablePickupDates($store, $settings),
        ];
    }

    /** Simulate the submitted products for each pickup time without saving an order. */
    public function fryingAvailability(array $data): array
    {
        $settings = $this->orderSettings();
        $store = $this->findAvailableStore((int) $data['store_id']);
        $date = Carbon::createFromFormat('Y-m-d', $data['date'], $settings['timezone'])->startOfDay();
        $limit = app(FryingAdvanceLimitService::class);
        $limitSeconds = ($data['skip_frying'] ?? false) ? 0 : $limit->limitSeconds();
        $existing = isset($data['order_id']) ? Order::query()->findOrFail((int) $data['order_id']) : null;
        $ignoredId = $existing && (int) $existing->store_id === (int) $store->id
            && $existing->pickupDateForDisplay($settings['timezone']) === $date->format('Y-m-d') ? (int) $existing->id : null;
        $context = app(FryingPlanningService::class)->simulationContext($date->format('Y-m-d'), $store);
        $before = $limitSeconds === 0 ? [] : $limit->snapshot($date->format('Y-m-d'), $store, force: true, context: $context);
        $minuteOptions = $this->stores->availablePickupSlots($store, $date, $settings);
        $allowScheduleException = (bool) ($data['allow_schedule_exception'] ?? false);
        $candidateTimes = $minuteOptions;
        if ($allowScheduleException) {
            $candidateTimes = [];
            for ($minute = 0; $minute < 1440; $minute += 5) {
                $candidateTimes[] = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
            }
        }
        $consumedCapacity = $this->consumedCapacityForStoreDay($store->id, $date, $ignoredId);
        $candidate = new Order(['store_id' => $store->id, 'status' => 'accepted', 'pickup_date' => $date->format('Y-m-d')]);
        $candidate->id = $existing?->id ?? PHP_INT_MAX;
        $candidate->setRelation('store', $store);
        $candidate->setRelation('user', null);
        $items = new \Illuminate\Database\Eloquent\Collection();
        foreach ($data['items'] as $index => $input) {
            $product = Product::query()->findOrFail($input['product_id']);
            $variant = isset($input['variant_id']) ? ProductVariant::query()->findOrFail($input['variant_id']) : null;
            if ($variant && (int) $variant->product_id !== (int) $product->id) {
                throw ValidationException::withMessages(['items' => 'A opção selecionada não pertence ao artigo.']);
            }
            $item = new OrderItem(['product_id' => $product->id, 'name_snapshot' => $product->name, 'quantity' => $input['quantity'], 'options' => []]);
            $item->id = $index + 1;
            $item->setRelation('variant', $variant);
            $items->push($item);
        }
        $candidate->setRelation('items', $items);
        $fingerprint = [
            'store' => $store->id,
            'date' => $date->format('Y-m-d'),
            'revision' => \Illuminate\Support\Facades\Cache::get('frying_availability_revision_'.$store->id.'_'.$date->format('Y-m-d'), 0),
            'items' => $data['items'],
            'candidate_units' => $items->map(fn (OrderItem $item) => $item->variant?->unit_count)->all(),
            'ignored_order' => $ignoredId,
            'candidate_id' => $candidate->id,
            'limit' => $limitSeconds,
            'settings' => $settings,
            'packaging' => $this->settings->get('FRYING_PACKAGING_MINUTES', 15),
            'cooling' => $this->settings->get('FRYING_COOLING_MINUTES', 15),
            'rules' => $this->slotCapacities->getOperationalRules(),
            'capacities' => $this->slotCapacities->getBaseCapacities(),
            'minutes' => $minuteOptions,
            'schedule_exception' => $allowScheduleException,
            'consumed' => $consumedCapacity,
            'orders' => $context['orders']->map(fn (Order $order) => [
                $order->id, $order->status, $order->scheduled_at?->toIso8601String(), $order->pickupDateForDisplay($settings['timezone']),
                $order->items->map(fn (OrderItem $item) => [$item->id, $item->product_id, $item->quantity, $item->variant?->unit_count, $item->options])->all(),
            ])->all(),
            'cubas' => $context['slots']->map(fn ($slot) => [
                $slot->id, $slot->display_order, $slot->heating_time_seconds,
                $slot->productSettings->map(fn ($setting) => [$setting->product_id, $setting->batch_size, $setting->preparation_time_seconds])->all(),
            ])->all(),
        ];
        $cacheKey = 'frying_availability_'.hash('sha256', json_encode($fingerprint, JSON_THROW_ON_ERROR));
        return \Illuminate\Support\Facades\Cache::remember($cacheKey, now()->addMinutes(10), function () use ($date, $store, $settings, $minuteOptions, $candidateTimes, $allowScheduleException, $consumedCapacity, $candidate, $limitSeconds, $limit, $before, $ignoredId, $context): array {
            $available = [];
            $exceptionTimes = [];
            $reasonsBySlot = [];
            foreach ($candidateTimes as $time) {
                $scheduled = Carbon::createFromFormat('Y-m-d H:i', $date->format('Y-m-d').' '.$time, $settings['timezone']);
                try {
                    $slot = $this->resolveSlotFromSchedule($scheduled);
                    $this->stores->validateScheduledPickup($store, $scheduled, $settings, $allowScheduleException);
                    if (! array_key_exists($slot, $reasonsBySlot)) {
                        $reasonsBySlot[$slot] = $this->slotCapacities->getSlotBlockReason($slot, $minuteOptions, $this->slotCapacities->slotWindow($slot) ?? [], (int) ($consumedCapacity[$slot] ?? 0), $date);
                    }
                    $reason = $reasonsBySlot[$slot];
                    if ($allowScheduleException && in_array($reason, ['SLOT_LEAD_TIME_VIOLATION', 'SLOT_NO_WINDOW'], true)) {
                        $reason = (int) ($consumedCapacity[$slot] ?? 0) >= $this->slotCapacities->capacityForSlot($slot) ? 'SLOT_CAPACITY_FULL' : null;
                    }
                    if ($reason !== null) {
                        continue;
                    }
                    $candidate->scheduled_at = $scheduled->copy()->utc();
                    $candidate->syncOriginalAttribute('scheduled_at');
                    $after = $limitSeconds === 0 ? [] : $limit->snapshot($date->format('Y-m-d'), $store, $candidate, $ignoredId, force: true, context: $context);
                    try {
                        $limit->assertNotWorsened($before, $after, false, $limitSeconds);
                    } catch (ValidationException $exception) {
                        $exceptionTimes[] = $time;
                        continue;
                    }
                    $available[] = $time;
                } catch (ValidationException $exception) {
                    continue;
                }
            }

            return ['store_id' => $store->id, 'date' => $date->format('Y-m-d'), 'times' => $available, 'exception_times' => $exceptionTimes];
        });
    }

    public function partialFryingAvailability(Order $order, array $data): array
    {
        $order->loadMissing(['items.product.allowedFlavors', 'items.product.category', 'items.variant', 'items.partialWithdrawals', 'store', 'user', 'tags']);
        $plan = $this->resolvePartialWithdrawalAllocationPlan($order, $data, (int) $data['requested_units']);
        $generateChild = (bool) ($data['generate_child_order'] ?? true);
        $items = collect($plan)->flatMap(fn (array $allocation) => $generateChild
            ? $this->buildDerivedWithdrawalLineItems($allocation['item'], $allocation['requested_units'], $allocation['flavor_ids'])
            : [['product_id' => $allocation['item']->product_id, 'quantity' => $allocation['requested_units'], 'variant_id' => null]])
            ->map(fn (array $item) => ['product_id' => $item['product_id'], 'quantity' => $item['quantity'], 'variant_id' => $item['variant_id']])->all();

        return $this->fryingAvailability([
            'store_id' => $data['store_id'],
            'date' => $data['date'],
            'items' => $items,
            'allow_schedule_exception' => $data['allow_schedule_exception'] ?? false,
            'skip_frying' => ! $generateChild,
        ]);
    }

    public function availabilityHours(array $data): array
    {
        $settings = $this->orderSettings();
        $store = $this->findAvailableStore((int) $data['store_id']);
        $date = Carbon::createFromFormat('Y-m-d', $data['date'], $settings['timezone']);

        return [
            'store_id' => $store->id,
            'date' => $date->format('Y-m-d'),
            'timezone' => $settings['timezone'],
            'hours' => $this->stores->availablePickupHours($store, $date, $settings),
        ];
    }

    public function availabilityMinutes(array $data): array
    {
        $settings = $this->orderSettings();
        $store = $this->findAvailableStore((int) $data['store_id']);
        $date = Carbon::createFromFormat('Y-m-d', $data['date'], $settings['timezone']);

        return [
            'store_id' => $store->id,
            'date' => $date->format('Y-m-d'),
            'hour' => $data['hour'],
            'timezone' => $settings['timezone'],
            'minute_options' => $this->stores->availablePickupMinutes($store, $date, $data['hour'], $settings),
        ];
    }

    public function availabilitySlots(array $data): array
    {
        $settings = $this->orderSettings();
        $store = $this->findAvailableStore((int) $data['store_id']);
        $date = Carbon::createFromFormat('Y-m-d', $data['date'], $settings['timezone']);
        $minuteOptions = $this->stores->availablePickupSlots($store, $date, $settings);
        $consumedCapacity = $this->consumedCapacityForStoreDay($store->id, $date);
        $baseCapacities = $this->slotCapacities->getBaseCapacities();

        return [
            'store_id' => $store->id,
            'date' => $date->format('Y-m-d'),
            'timezone' => $settings['timezone'],
            'slot_capacities' => $baseCapacities,
            'slots' => array_map(
                fn (string $slot): array => [
                    'slot' => $slot,
                    'state' => $this->slotStateFromMinuteOptions(
                        $slot,
                        $minuteOptions,
                        (int) ($consumedCapacity[$slot] ?? 0),
                        $date
                    ),
                    'capacity' => $baseCapacities[$slot] ?? 0,
                    'consumed' => (int) ($consumedCapacity[$slot] ?? 0),
                    'remaining' => max(0, (int) (($baseCapacities[$slot] ?? 0) - ($consumedCapacity[$slot] ?? 0))),
                ],
                $this->slotCapacities->slotKeys()
            ),
        ];
    }

    public function cancelForUser(Order $order): Order
    {
        if (! in_array($order->status, ['placed', 'accepted'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Este pedido não pode ser cancelado.',
            ]);
        }

        $orderSettings = $this->orderSettings();
        $timezone = $orderSettings['timezone'];

        // A cancellation deadline only exists for a fully scheduled pickup.
        if ($order->scheduled_at === null) {
            return $this->repository->cancel($order, [
                'status' => 'canceled',
                'cancelled_at' => Carbon::now('UTC'),
            ]);
        }

        $cancelMinutes = max(0, (int) $orderSettings['cancel_minutes']);
        $now = Carbon::now($timezone);
        $scheduled = Carbon::parse($order->scheduled_at, 'UTC')->timezone($timezone);
        $deadline = $scheduled->copy()->subMinutes($cancelMinutes);

        if ($now->greaterThan($deadline)) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'O prazo para cancelamento deste pedido expirou.',
            ]);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($order) {
            Store::query()->whereKey($order->store_id)->lockForUpdate()->firstOrFail();
            return $this->repository->cancel($order, [
                'status' => 'canceled',
                'cancelled_at' => Carbon::now('UTC'),
            ]);
        });
    }

    public function paginateForAdmin(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return $this->repository->paginateForAdmin(
            $this->normalizeAdminFilters($filters),
            $perPage
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *   orders: LengthAwarePaginator,
     *   filters: array<string, mixed>,
     *   slotLabels: array<string, string>,
     *   selectedDayLabel: string,
     *   summary: array<string, mixed>
     * }
     */
    public function dailyPlanning(array $filters, int $perPage = 20): array
    {
        $preparedFilters = $this->prepareDailyPlanningFilters($filters);
        $normalizedFilters = $this->normalizeAdminFilters($preparedFilters);
        $orders = $this->repository->paginateForAdmin($normalizedFilters, $perPage);
        $allOrders = $this->repository->listForAdmin($normalizedFilters);

        return [
            'orders' => $orders,
            'filters' => $preparedFilters,
            'slotLabels' => $this->slotLabels(),
            'selectedDayLabel' => Carbon::createFromFormat('Y-m-d', $preparedFilters['day'], $this->orderSettings()['timezone'])
                ->translatedFormat('d/m/Y'),
            'summary' => $this->buildDailyPlanningSummary($allOrders),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *   orders: Collection<int, Order>,
     *   filters: array<string, mixed>,
     *   slotLabels: array<string, string>,
     *   selectedDayLabel: string,
     *   summary: array<string, mixed>,
     *   slotOccupancy: array<string, array<string, mixed>>
     * }
     */
    public function dailyPlanningDataset(array $filters): array
    {
        $preparedFilters = $this->prepareDailyPlanningFilters($filters);
        $normalizedFilters = $this->normalizeAdminFilters($preparedFilters);
        $orders = $this->repository->listForAdmin($normalizedFilters);
        $summary = $this->buildPlanningSummary($orders);
        $day = Carbon::createFromFormat('Y-m-d', $preparedFilters['day'], $this->orderSettings()['timezone'])->startOfDay();
        $storeContext = $this->resolvePlanningSlotOccupancyContext(
            $orders,
            isset($preparedFilters['store_id']) ? (int) $preparedFilters['store_id'] : null
        );

        return [
            'orders' => $orders,
            'filters' => $preparedFilters,
            'slotLabels' => $this->slotLabels(),
            'selectedDayLabel' => Carbon::createFromFormat('Y-m-d', $preparedFilters['day'], $this->orderSettings()['timezone'])
                ->translatedFormat('d/m/Y'),
            'summary' => $summary,
            'slotOccupancy' => $this->buildPlanningSlotOccupancyForDay(
                $orders,
                $day,
                $summary['slotCounts'],
                $storeContext['store'] ?? null
            ),
            'operationalAttention' => $this->repository->pickupAttention(
                $normalizedFilters,
                $preparedFilters['day'],
                $preparedFilters['day']
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *   orders: Collection<int, Order>,
     *   filters: array<string, mixed>,
     *   slotLabels: array<string, string>,
     *   selectedWeekLabel: string,
     *   summary: array<string, mixed>,
     *   slotOccupancy: array<string, array<string, mixed>>,
     *   daySummaries: array<string, array<string, mixed>>
     * }
     */
    public function weeklyPlanningDataset(array $filters): array
    {
        $preparedFilters = $this->prepareWeeklyPlanningFilters($filters);
        $normalizedFilters = $this->normalizeAdminFilters($preparedFilters);
        $orders = $this->repository->listForAdmin($normalizedFilters);
        $summary = $this->buildPlanningSummary($orders);
        $consumedCounts = $this->slotCapacities->countConsumedCapacity($orders);
        $storeContext = $this->resolvePlanningSlotOccupancyContext(
            $orders,
            isset($preparedFilters['store_id']) ? (int) $preparedFilters['store_id'] : null
        );

        return [
            'orders' => $orders,
            'filters' => $preparedFilters,
            'slotLabels' => $this->slotLabels(),
            'selectedWeekLabel' => $this->buildPlanningPeriodLabel(
                $preparedFilters['week_start'],
                $preparedFilters['week_end']
            ),
            'summary' => $summary,
            'slotOccupancy' => $this->buildAggregatePlanningSlotOccupancy(
                array_merge(['sem_slot' => (int) ($summary['slotCounts']['sem_slot'] ?? 0)], $consumedCounts),
                'O agregado semanal combina vários dias operacionais; consulte a ocupação oficial por dia para validar disponibilidade.'
            ),
            'daySummaries' => $this->buildPlanningDaySummaries(
                $orders,
                $preparedFilters['week_start'],
                $preparedFilters['week_end'],
                $storeContext['store'] ?? null
            ),
            'operationalAttention' => $this->repository->pickupAttention(
                $normalizedFilters,
                $preparedFilters['week_start'],
                $preparedFilters['week_end']
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *   orders: Collection<int, Order>,
     *   filters: array<string, mixed>,
     *   slotLabels: array<string, string>,
     *   selectedPeriodLabel: string,
     *   summary: array<string, mixed>,
     *   slotOccupancy: array<string, array<string, mixed>>,
     *   daySummaries: array<string, array<string, mixed>>
     * }
     */
    public function periodPlanningDataset(array $filters): array
    {
        $preparedFilters = $this->preparePeriodPlanningFilters($filters);
        $normalizedFilters = $this->normalizeAdminFilters($preparedFilters);
        $orders = $this->repository->listForAdmin($normalizedFilters);
        $summary = $this->buildPlanningSummary($orders);
        $consumedCounts = $this->slotCapacities->countConsumedCapacity($orders);
        $storeContext = $this->resolvePlanningSlotOccupancyContext(
            $orders,
            isset($preparedFilters['store_id']) ? (int) $preparedFilters['store_id'] : null
        );
        $periodStartDay = Carbon::createFromFormat('Y-m-d', $preparedFilters['start_date'], $this->orderSettings()['timezone'])->startOfDay();
        $isSingleDayPeriod = $preparedFilters['start_date'] === $preparedFilters['end_date'];

        return [
            'orders' => $orders,
            'filters' => [
                'start_date' => $preparedFilters['start_date'],
                'end_date' => $preparedFilters['end_date'],
            ],
            'slotLabels' => $this->slotLabels(),
            'selectedPeriodLabel' => $this->buildPlanningPeriodLabel(
                $preparedFilters['start_date'],
                $preparedFilters['end_date']
            ),
            'summary' => $summary,
            'slotOccupancy' => $isSingleDayPeriod
                ? $this->buildPlanningSlotOccupancyForDay(
                    $orders,
                    $periodStartDay,
                    $summary['slotCounts'],
                    $storeContext['store'] ?? null
                )
                : $this->buildAggregatePlanningSlotOccupancy(
                    array_merge(['sem_slot' => (int) ($summary['slotCounts']['sem_slot'] ?? 0)], $consumedCounts),
                    'O agregado do período combina vários dias operacionais; consulte a ocupação oficial por dia para validar disponibilidade.'
                ),
            'daySummaries' => $this->buildPlanningDaySummaries(
                $orders,
                $preparedFilters['start_date'],
                $preparedFilters['end_date'],
                $storeContext['store'] ?? null
            ),
            'operationalAttention' => $this->repository->pickupAttention(
                $normalizedFilters,
                $preparedFilters['start_date'],
                $preparedFilters['end_date']
            ),
        ];
    }

    public function findForAdmin(Order $order): Order
    {
        return $this->repository->findForAdmin($order);
    }

    public function resendWhatsAppMessageForAdmin(Order $order): WhatsAppQueueItem
    {
        $order = $this->repository->findForAdmin($order);
        $recipient = $this->whatsappOrderRecipient();

        if ($recipient === '') {
            throw ValidationException::withMessages([
                'whatsapp' => 'O destino de WhatsApp das encomendas não está configurado.',
            ]);
        }

        $flavorIds = $order->items
            ->flatMap(fn (OrderItem $item) => is_array($item->options['flavors'] ?? null)
                ? $item->options['flavors']
                : [])
            ->map(fn ($flavorId) => (int) $flavorId)
            ->filter(fn (int $flavorId) => $flavorId > 0)
            ->unique()
            ->values()
            ->all();
        $orderSettings = $this->orderSettings();
        $customerName = $this->normalizeNullableText($order->customer_name)
            ?? $this->normalizeNullableText($order->user?->name)
            ?? '-';
        $customerContact = $this->normalizeNullableText($order->customer_contact)
            ?? $this->normalizeNullableText($order->user?->phone)
            ?? '-';
        $message = $this->messages->orderPlacedSnapshot(
            $customerName,
            $customerContact,
            $order->scheduled_at?->copy()->timezone($orderSettings['timezone']),
            $order->items,
            $this->flavors->namesByIds($flavorIds),
            (float) $order->total,
            $order->store?->name,
            $order->payment_status,
            (float) $order->paid_amount,
            $order->store?->address,
            $order->store?->latitude,
            $order->store?->longitude,
            $order->pickupDateForDisplay($orderSettings['timezone']),
            $order->pickupTimeForDisplay($orderSettings['timezone']),
        );

        $queueItem = $this->whatsAppQueue->enqueue([
            'type' => WhatsAppQueueItem::TYPE_ORDER_PLACED,
            'entity_type' => 'order',
            'entity_id' => $order->id,
            'recipient_name' => $customerName,
            'phone' => $recipient,
            'message' => $message,
        ]);

        SendOrderPlacedWhatsAppJob::dispatch($queueItem->id)
            ->onQueue('notifications');

        return $queueItem;
    }

    public function listStoresForFilter(): Collection
    {
        return $this->repository->listStoresForFilter();
    }

    public function statusLabels(): array
    {
        return self::STATUS_LABELS;
    }

    public function allowedTransitions(Order $order): array
    {
        return self::STATUS_TRANSITIONS[$order->status] ?? [];
    }

    public function updateStatus(Order $order, string $newStatus): Order
    {
        $this->assertStatusTransition($order, $newStatus);

        if ($newStatus === $order->status) {
            return $this->repository->findForAdmin($order);
        }

        $updatedOrder = \Illuminate\Support\Facades\DB::transaction(function () use ($order, $newStatus) {
            if ($order->store_id !== null && $order->scheduled_at !== null) {
                Store::query()->whereKey($order->store_id)->lockForUpdate()->firstOrFail();
            }
            // If the new status consumes capacity and the old one didn't, we must check capacity.
            $consumingStatuses = PlanningSlotCapacityService::CAPACITY_CONSUMING_STATUSES;
            $willConsume = in_array($newStatus, $consumingStatuses, true);
            $didConsume = in_array($order->status, $consumingStatuses, true);

            if ($willConsume && ! $didConsume && $order->scheduled_at !== null && $order->slot !== null) {
                $this->assertSlotAvailableForSchedule(
                    $order->store,
                    Carbon::parse($order->scheduled_at),
                    $order->slot,
                    $this->orderSettings(),
                    $order->id
                );
            }

            $before = [
                'status' => $order->status,
                'cancelled_at' => $this->normalizeStoredOrderDateTime($order, 'cancelled_at'),
            ];

            $payload = ['status' => $newStatus];

            if ($newStatus === 'canceled') {
                $payload['cancelled_at'] = $order->cancelled_at ?? now('UTC');
            } elseif ($order->cancelled_at !== null) {
                $payload['cancelled_at'] = null;
            }

            $after = [
                'status' => $newStatus,
                'cancelled_at' => $this->normalizeDateTimeValue($payload['cancelled_at'] ?? $order->cancelled_at),
            ];

            return $this->repository->updateStatus($order, $payload, $this->makeHistoryPayload(
                'status_changed',
                $this->calculateChanges($before, $after)
            ));
        });

        if ($newStatus === 'ready') {
            $this->enqueueReadyOrderMessage($updatedOrder);
        }

        return $updatedOrder;
    }

    protected function enqueueReadyOrderMessage(Order $order): void
    {
        $order->loadMissing(['store', 'user']);

        $message = trim((string) $order->store?->ready_order_message);

        if ($message === '') {
            return;
        }

        $recipient = $this->normalizeCustomerWhatsAppRecipient(
            (string) ($order->customerContactForDisplay() ?? '')
        );

        if ($recipient === null) {
            Log::warning('[OrderService] Mensagem de encomenda pronta não enviada: contacto do cliente indisponível.', [
                'order_id' => $order->id,
            ]);

            return;
        }

        $existing = $this->whatsAppQueue->findOutboundByEntity(
            WhatsAppQueueItem::TYPE_ORDER_READY,
            'order',
            $order->id
        );

        if ($existing !== null) {
            return;
        }

        $timezone = $this->orderSettings()['timezone'];
        $scheduledAt = $order->scheduledAtForDisplay($timezone);
        $deliveryAt = $scheduledAt !== null && $scheduledAt->greaterThan(Carbon::now($timezone))
            ? $scheduledAt->copy()->utc()
            : null;

        $queueItem = $this->whatsAppQueue->enqueue([
            'type' => WhatsAppQueueItem::TYPE_ORDER_READY,
            'entity_type' => 'order',
            'entity_id' => $order->id,
            'recipient_name' => $order->customerNameForDisplay(),
            'phone' => $recipient,
            'message' => $message,
            'payload' => $deliveryAt === null ? null : [
                'delivery_at' => $deliveryAt->toIso8601String(),
            ],
        ]);

        $dispatch = SendOrderReadyWhatsAppJob::dispatch($queueItem->id)
            ->onQueue('notifications');

        if ($deliveryAt !== null) {
            $dispatch->delay($deliveryAt);
        }
    }

    public function updateForAdmin(Order $order, array $data): Order
    {
        $this->assertOrderEditable($order);
        $order->loadMissing(['items', 'store', 'tags']);

        if ($order->parent_order_id === null && $order->partialWithdrawals()->exists()) {
            throw ValidationException::withMessages([
                'status' => 'Esta encomenda já tem retiradas parciais registadas e não pode ser corrigida.',
            ]);
        }

        $orderSettings = $this->orderSettings();
        $pickupSchedule = $this->resolvePickupSchedule($data, $orderSettings['timezone']);
        $scheduled = $pickupSchedule['scheduled_at'];
        $store = $this->stores->findById((int) $data['store_id']);
        $allowScheduleException = (bool) ($data['allow_schedule_exception'] ?? false);
        $allowPreparationOverflow = (bool) ($data['allow_preparation_capacity_overflow'] ?? false);

        if (! $store) {
            throw ValidationException::withMessages([
                'store_id' => 'A loja selecionada não existe.',
            ]);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($order, $data, $orderSettings, $pickupSchedule, $scheduled, $store, $allowScheduleException, $allowPreparationOverflow) {
            $limit = app(FryingAdvanceLimitService::class);
            $oldStore = $order->store;
            $oldDate = $order->pickupDateForDisplay($orderSettings['timezone']);
            $newDate = $scheduled?->copy()->timezone($orderSettings['timezone'])->format('Y-m-d');
            $storeIds = array_values(array_unique([(int) $oldStore->id, (int) $store->id]));
            sort($storeIds);
            Store::query()->whereIn('id', $storeIds)->orderBy('id')->lockForUpdate()->get();
            $currentOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $currentOrder->load('items');
            $originalItems = $order->items->sortBy('id')->map(fn (OrderItem $item) => $item->getAttributes())->values()->all();
            $currentItems = $currentOrder->items->sortBy('id')->map(fn (OrderItem $item) => $item->getAttributes())->values()->all();
            if ($currentOrder->getAttributes() !== $order->getAttributes() || $currentItems !== $originalItems) {
                throw ValidationException::withMessages(['scheduled_at' => 'A encomenda foi alterada entretanto. Atualize os dados e tente novamente.']);
            }
            $beforeFrying = $newDate === null ? [] : $limit->snapshot($newDate, $store);
            $oldBeforeFrying = $oldDate === null || ($oldDate === $newDate && $oldStore->id === $store->id)
                ? null : $limit->snapshot($oldDate, $oldStore);
            $slot = null;

            if ($scheduled !== null) {
                $slot = $this->resolveSlotFromSchedule($scheduled->copy()->timezone($orderSettings['timezone']));

                $this->stores->validateScheduledPickup($store, $scheduled, $orderSettings, $allowScheduleException);
                $this->assertSlotAvailableForSchedule(
                    $store,
                    $scheduled,
                    $slot,
                    $orderSettings,
                    $order->id,
                    $allowScheduleException
                );
            }

            $items = collect($data['items']);
            $productIds = $items->pluck('product_id')->unique()->values()->all();
            $variantIds = $items->pluck('variant_id')->filter()->unique()->values()->all();
            $products = $this->products->findActiveForOrder($productIds);
            $variants = $this->products->findActiveVariantsForOrder($variantIds);

            if ($products->count() !== count($productIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Um ou mais produtos não estão disponíveis.',
                ]);
            }

            if ($variants->count() !== count($variantIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Uma ou mais opções de pack não estão disponíveis.',
                ]);
            }

            $tagIds = $this->normalizeOrderTagIds($data['tag_ids'] ?? []);
            $lineItems = $this->buildOrderLineItems($items, $products, $variants, true, $tagIds, Carbon::now());
            $payment = $this->resolveOrderPayment($data, $lineItems, (float) $order->paid_amount);
            $before = $this->snapshotOrderForHistory($order);
            $after = $this->snapshotOrderForHistory($order, [
                'customer_name' => $this->normalizeNullableText($data['customer_name'] ?? null),
                'customer_contact' => $this->normalizeNullableText($data['customer_contact'] ?? null),
                'store_id' => $this->storeSnapshotForHistory((int) $data['store_id'], $store->name),
                'payment_status' => $payment['status'],
                'paid_amount' => $payment['paid_amount'],
                'slot' => $slot,
                'scheduled_at' => $scheduled?->copy()->timezone('UTC'),
                'pickup_date' => $pickupSchedule['pickup_date'],
                'pickup_time' => $pickupSchedule['pickup_time'],
                'notes' => $this->normalizeNullableText($data['notes'] ?? null),
                'items' => $lineItems,
                'tags' => $tagIds,
            ]);

            $updatedOrder = $this->repository->updateWithItems($order, [
                'customer_name' => $this->normalizeNullableText($data['customer_name'] ?? null),
                'customer_contact' => $this->normalizeNullableText($data['customer_contact'] ?? null),
                'store_id' => (int) $data['store_id'],
                'payment_status' => $payment['status'],
                'paid_amount' => $payment['paid_amount'],
                'slot' => $slot,
                'scheduled_at' => $scheduled?->copy()->timezone('UTC'),
                'pickup_date' => $pickupSchedule['pickup_date'],
                'pickup_time' => $pickupSchedule['pickup_time'],
                'notes' => $this->normalizeNullableText($data['notes'] ?? null),
            ], $lineItems, $tagIds, $this->makeHistoryPayload(
                'updated',
                $this->calculateChanges($before, $after)
            ));

            if ($scheduled !== null) {
                $this->preparationCapacities->allocateOrder($updatedOrder, $allowPreparationOverflow);
            } else {
                $this->preparationCapacities->releaseOrder($updatedOrder);
            }

            if ($newDate !== null) {
                $limit->assertNotWorsened($beforeFrying, $limit->snapshot($newDate, $store), $allowPreparationOverflow);
            }
            if ($oldBeforeFrying !== null) {
                $limit->assertNotWorsened($oldBeforeFrying, $limit->snapshot($oldDate, $oldStore), $allowPreparationOverflow);
            }

            return $updatedOrder->fresh(['items.variant', 'store', 'user', 'history.user', 'tags', 'preparationAllocations.preparationSlot']);
        });
    }

    /**
     * @return array{
     *   withdrawal: OrderPartialWithdrawal,
     *   withdrawals: array<int, OrderPartialWithdrawal>,
     *   generated_order: Order|null,
     *   parent_order: Order
     * }
     */
    public function createPartialWithdrawalForAdmin(Order $order, array $data): array
    {
        $order->loadMissing([
            'items.product.allowedFlavors',
            'items.variant',
            'items.partialWithdrawals',
            'store',
            'user',
            'tags',
        ]);

        if ($order->parent_order_id !== null) {
            throw ValidationException::withMessages([
                'order' => 'As encomendas derivadas não permitem novas retiradas.',
            ]);
        }

        if (in_array($order->status, ['done', 'canceled', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'status' => 'O estado atual da encomenda não permite registar retiradas parciais.',
            ]);
        }

        $requestedUnits = (int) ($data['requested_units'] ?? 0);
        $allocationPlan = $this->resolvePartialWithdrawalAllocationPlan($order, $data, $requestedUnits);

        $orderSettings = $this->orderSettings();
        $scheduled = $this->parseScheduledAt($data['scheduled_at'], $orderSettings['timezone']);
        $store = $this->stores->findById((int) ($data['store_id'] ?? $order->store_id));
        $allowScheduleException = $this->shouldAllowScheduleExceptionForActor(Auth::user(), $data);
        $allowPreparationOverflow = $this->shouldAllowPreparationCapacityOverflowForActor(Auth::user(), $data);

        if (! $store) {
            throw ValidationException::withMessages([
                'store_id' => 'A loja associada à encomenda mãe já não existe.',
            ]);
        }

        $slot = $this->resolveSlotFromSchedule($scheduled->copy()->timezone($orderSettings['timezone']));

        $this->stores->validateScheduledPickup($store, $scheduled, $orderSettings, $allowScheduleException);
        $this->assertSlotAvailableForSchedule(
            $store,
            $scheduled,
            $slot,
            $orderSettings,
            null,
            $allowScheduleException
        );

        return \Illuminate\Support\Facades\DB::transaction(function () use ($data, $order, $store, $requestedUnits, $scheduled, $slot, $allocationPlan, $allowPreparationOverflow, $orderSettings) {
            Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->refresh()->load(['items.product.allowedFlavors', 'items.variant', 'items.partialWithdrawals', 'store', 'user', 'tags']);
            $allocationPlan = $this->resolvePartialWithdrawalAllocationPlan($order, $data, $requestedUnits);
            $this->assertSlotAvailableForSchedule($store, $scheduled, $slot, $orderSettings, null, $this->shouldAllowScheduleExceptionForActor(Auth::user(), $data));
            $limit = app(FryingAdvanceLimitService::class);
            $date = $scheduled->copy()->timezone($orderSettings['timezone'])->format('Y-m-d');
            $beforeFrying = $limit->snapshot($date, $store);
            $withdrawals = [];

            foreach ($allocationPlan as $allocation) {
                $withdrawals[] = $order->partialWithdrawals()->create([
                    'parent_order_item_id' => $allocation['item']->id,
                    'store_id' => $store->id,
                    'created_by' => Auth::id(),
                    'requested_units' => $allocation['requested_units'],
                    'flavor_ids' => $allocation['flavor_ids'] !== [] ? $allocation['flavor_ids'] : null,
                    'scheduled_at' => $scheduled->copy()->timezone('UTC'),
                    'status' => OrderPartialWithdrawal::STATUS_PLANNED,
                    'notes' => $this->normalizeNullableText($data['notes'] ?? null),
                ]);
            }

            $generatedOrder = null;

            if ((bool) ($data['generate_child_order'] ?? true)) {
                $generatedOrder = $this->repository->createWithItems(
                    $order->user_id,
                    (int) $store->id,
                    $this->normalizeNullableText($order->customer_name),
                    $this->normalizeNullableText($order->customer_contact),
                    $order->payment_status,
                    $slot,
                    $scheduled->copy()->timezone('UTC'),
                    $scheduled->copy()->timezone($orderSettings['timezone'])->format('Y-m-d'),
                    $scheduled->copy()->timezone($orderSettings['timezone'])->format('H:i'),
                    $this->buildDerivedOrderNotes($order, $withdrawals),
                    collect($allocationPlan)
                        ->flatMap(fn (array $allocation): array => $this->buildDerivedWithdrawalLineItems(
                            $allocation['item'],
                            $allocation['requested_units'],
                            $allocation['flavor_ids']
                        ))
                        ->values()
                        ->all(),
                    $order->tags->pluck('id')->map(fn ($tagId) => (int) $tagId)->all(),
                    $order->id
                );

                foreach ($withdrawals as $withdrawal) {
                    $withdrawal->forceFill([
                        'generated_order_id' => $generatedOrder->id,
                    ])->save();
                }

                $this->preparationCapacities->allocateOrder($generatedOrder, $allowPreparationOverflow);
                $limit->assertNotWorsened($beforeFrying, $limit->snapshot($date, $store), $allowPreparationOverflow);
                $generatedOrder = $generatedOrder->fresh(['items.variant', 'store', 'user', 'tags', 'preparationAllocations.preparationSlot']);
            }

            $order->history()->create([
                'user_id' => Auth::id(),
                'action' => 'partial_withdrawal_planned',
                'changes' => [
                    'partial_withdrawal' => [
                        'requested_units' => $requestedUnits,
                        'store_id' => $store->id,
                        'allocations' => collect($allocationPlan)
                            ->map(fn (array $allocation): array => [
                                'parent_order_item_id' => $allocation['item']->id,
                                'requested_units' => $allocation['requested_units'],
                                'flavor_ids' => $allocation['flavor_ids'],
                                'flavor_names' => $this->resolveFlavorNames(
                                    $allocation['flavor_ids'],
                                    $allocation['item']
                                ),
                            ])
                            ->values()
                            ->all(),
                        'scheduled_at' => $scheduled->copy()->timezone('UTC')->format('Y-m-d\TH:i:sP'),
                        'generated_order_id' => $generatedOrder?->id,
                        'notes' => $this->normalizeNullableText($data['notes'] ?? null),
                    ],
                ],
            ]);

            return [
                'withdrawal' => $withdrawals[0]->fresh(['generatedOrder']),
                'withdrawals' => collect($withdrawals)
                    ->map(fn (OrderPartialWithdrawal $withdrawal): OrderPartialWithdrawal => $withdrawal->fresh(['generatedOrder']))
                    ->all(),
                'generated_order' => $generatedOrder ? $this->repository->findForAdmin($generatedOrder) : null,
                'parent_order' => $this->repository->findForAdmin($order),
            ];
        });
    }

    protected function assertStatusTransition(Order $order, string $newStatus): void
    {
        if (! array_key_exists($newStatus, self::STATUS_LABELS)) {
            throw ValidationException::withMessages([
                'status' => 'Status inválido para o pedido.',
            ]);
        }

        if ($newStatus === $order->status) {
            return;
        }

        $allowed = $this->allowedTransitions($order);
        if (in_array($newStatus, $allowed, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => sprintf(
                'Transição inválida de "%s" para "%s".',
                self::STATUS_LABELS[$order->status] ?? $order->status,
                self::STATUS_LABELS[$newStatus] ?? $newStatus
            ),
        ]);
    }

    protected function assertOrderEditable(Order $order): void
    {
        if (! $this->canEdit($order)) {
            throw ValidationException::withMessages([
                'status' => 'Esta encomenda já não pode ser corrigida no fluxo operacional atual.',
            ]);
        }
    }

    public function canEdit(Order $order, ?Carbon $now = null): bool
    {
        if ($order->parent_order_id === null && $order->partialWithdrawals()->exists()) {
            return false;
        }

        if (! in_array($order->status, ['placed', 'accepted'], true)) {
            return false;
        }

        if (! $order->scheduled_at) {
            return true;
        }

        $settings = $this->orderSettings();
        $timezone = $settings['timezone'];
        $editMinutes = max(0, (int) $settings['cancel_minutes']);
        $current = ($now ?? Carbon::now($timezone))->copy()->timezone($timezone);
        $scheduled = Carbon::parse($order->scheduled_at, 'UTC')->timezone($timezone);
        $deadline = $scheduled->copy()->subMinutes($editMinutes);

        return $current->lessThanOrEqualTo($deadline);
    }

    protected function parseScheduledAt(string $value, string $timezone): Carbon
    {
        return Carbon::parse($value, $timezone);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{pickup_date: ?string, pickup_time: ?string, scheduled_at: ?Carbon}
     */
    protected function resolvePickupSchedule(array $data, string $timezone): array
    {
        $hasExplicitParts = array_key_exists('pickup_date', $data) || array_key_exists('pickup_time', $data);

        if (! $hasExplicitParts && ! empty($data['scheduled_at'])) {
            $scheduled = $this->parseScheduledAt((string) $data['scheduled_at'], $timezone);

            return [
                'pickup_date' => $scheduled->copy()->timezone($timezone)->format('Y-m-d'),
                'pickup_time' => $scheduled->copy()->timezone($timezone)->format('H:i'),
                'scheduled_at' => $scheduled,
            ];
        }

        $pickupDate = $this->normalizePickupDate($data['pickup_date'] ?? null);
        $pickupTime = $this->normalizePickupTime($data['pickup_time'] ?? null);

        if ($pickupDate === null || $pickupTime === null) {
            return [
                'pickup_date' => $pickupDate,
                'pickup_time' => $pickupTime,
                'scheduled_at' => null,
            ];
        }

        return [
            'pickup_date' => $pickupDate,
            'pickup_time' => $pickupTime,
            'scheduled_at' => Carbon::createFromFormat('Y-m-d H:i', "{$pickupDate} {$pickupTime}", $timezone),
        ];
    }

    protected function normalizePickupDate(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    protected function normalizePickupTime(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 5);
    }

    protected function assertSlotAvailableForSchedule(
        $store,
        Carbon $scheduled,
        ?string $slot,
        array $settings,
        ?int $ignoreOrderId = null,
        bool $allowScheduleException = false
    ): void {
        if ($slot === null || $slot === '') {
            return;
        }

        $reason = $this->slotBlockReasonFromSchedule(
            $store,
            $scheduled,
            $slot,
            $settings,
            $ignoreOrderId,
            $allowScheduleException
        );

        if ($reason !== null) {
            throw ValidationException::withMessages([
                'scheduled_at' => [$reason],
            ]);
        }
    }

    protected function slotBlockReasonFromSchedule(
        $store,
        Carbon $scheduled,
        string $slot,
        array $settings,
        ?int $ignoreOrderId = null,
        bool $allowScheduleException = false
    ): ?string {
        $date = $scheduled->copy()->timezone($settings['timezone'])->startOfDay();
        $minuteOptions = $this->stores->availablePickupSlots(
            $store,
            $date,
            $settings,
            $allowScheduleException ? $date->copy()->subDay() : null
        );
        $consumedCapacity = $this->consumedCapacityForStoreDay($store->id, $date, $ignoreOrderId);

        $reason = $this->slotCapacities->getSlotBlockReason(
            $slot,
            $minuteOptions,
            $this->slotCapacities->slotWindow($slot) ?? [],
            (int) ($consumedCapacity[$slot] ?? 0),
            $date
        );

        if ($allowScheduleException && in_array($reason, ['SLOT_LEAD_TIME_VIOLATION', 'SLOT_NO_WINDOW'], true)) {
            // A lead-time violation is evaluated before capacity, so keep the
            // hard capacity limit authoritative even when the exception is on.
            if ((int) ($consumedCapacity[$slot] ?? 0) >= $this->slotCapacities->capacityForSlot($slot)) {
                return 'SLOT_CAPACITY_FULL';
            }

            return null;
        }

        return $reason;
    }

    protected function findAvailableStore(int $storeId)
    {
        $store = $this->stores->findById($storeId);

        if (! $store) {
            throw ValidationException::withMessages([
                'store_id' => 'A loja selecionada não existe.',
            ]);
        }

        return $store;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *   user_id: int|null,
     *   customer_name: string|null,
     *   customer_contact: string|null,
     *   notification_name: string|null,
     *   notification_contact: string|null
     * }
     */
    protected function resolveCustomerContext(User $actor, array $data): array
    {
        $requestedUserId = isset($data['user_id']) ? (int) $data['user_id'] : null;
        $requestedCustomer = $requestedUserId ? User::query()->find($requestedUserId) : null;

        if ($requestedCustomer) {
            if ($requestedCustomer->role !== User::ROLE_CLIENTE) {
                throw ValidationException::withMessages([
                    'user_id' => 'O utilizador selecionado não é um cliente.',
                ]);
            }

            return [
                'user_id' => $requestedCustomer->id,
                'customer_name' => $data['customer_name'] ?? null,
                'customer_contact' => $data['customer_contact'] ?? null,
                'notification_name' => $data['customer_name'] ?? $requestedCustomer->name,
                'notification_contact' => $data['customer_contact'] ?? $requestedCustomer->phone,
            ];
        }

        $customerName = $this->normalizeNullableText($data['customer_name'] ?? null);
        $customerContact = $this->normalizeNullableText($data['customer_contact'] ?? null);

        if (filter_var($data['save_customer'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            if ($customerName === null || $customerContact === null) {
                throw ValidationException::withMessages([
                    'customer_name' => 'Indique nome e telemóvel para guardar o cliente.',
                ]);
            }

            $customer = $this->customerDirectory->findOrCreateOperationalCustomer(
                $customerName,
                $customerContact,
            );
            $customerContact = $this->customerDirectory->normalizePhone($customerContact);

            return [
                'user_id' => $customer->id,
                'customer_name' => $customerName,
                'customer_contact' => $customerContact,
                'notification_name' => $customerName,
                'notification_contact' => $customerContact,
            ];
        }

        if ($customerName !== null || $customerContact !== null) {
            return [
                'user_id' => null,
                'customer_name' => $customerName,
                'customer_contact' => $customerContact,
                'notification_name' => $customerName,
                'notification_contact' => $customerContact,
            ];
        }

        return [
            'user_id' => $actor->id,
            'customer_name' => null,
            'customer_contact' => null,
            'notification_name' => $actor->name,
            'notification_contact' => $actor->phone,
        ];
    }

    protected function normalizeCustomerWhatsAppRecipient(string $contact): ?string
    {
        $digits = preg_replace('/\D+/', '', $contact) ?? '';

        if ($digits === '') {
            return null;
        }

        return str_starts_with($digits, '351') ? '+'.$digits : '+351'.$digits;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function normalizeAdminFilters(array $filters): array
    {
        $timezone = $this->orderSettings()['timezone'];

        foreach (['scheduled_from', 'scheduled_to'] as $key) {
            if (empty($filters[$key])) {
                continue;
            }

            $filters[$key] = Carbon::parse((string) $filters[$key], $timezone)->timezone('UTC');
        }

        if (! empty($filters['scheduled_from']) && empty($filters['pickup_date_from'])) {
            $filters['pickup_date_from'] = Carbon::parse($filters['scheduled_from'], 'UTC')
                ->timezone($timezone)
                ->format('Y-m-d');
        }

        if (! empty($filters['scheduled_to']) && empty($filters['pickup_date_to'])) {
            $filters['pickup_date_to'] = Carbon::parse($filters['scheduled_to'], 'UTC')
                ->timezone($timezone)
                ->format('Y-m-d');
        }

        if (! empty($filters['tag_ids']) && is_array($filters['tag_ids'])) {
            $filters['tag_ids'] = $this->normalizeOrderTagIds($filters['tag_ids']);
        }

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function prepareDailyPlanningFilters(array $filters): array
    {
        $timezone = $this->orderSettings()['timezone'];
        $day = isset($filters['day']) && is_string($filters['day']) && $filters['day'] !== ''
            ? $filters['day']
            : Carbon::now($timezone)->format('Y-m-d');

        $dayStart = Carbon::createFromFormat('Y-m-d', $day, $timezone)->startOfDay();
        $dayEnd = $dayStart->copy()->endOfDay();

        $filters['day'] = $day;
        $filters['pickup_date_from'] = $day;
        $filters['pickup_date_to'] = $day;
        $filters['scheduled_from'] = $dayStart->format('Y-m-d H:i:s');
        $filters['scheduled_to'] = $dayEnd->format('Y-m-d H:i:s');

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function prepareWeeklyPlanningFilters(array $filters): array
    {
        $timezone = $this->orderSettings()['timezone'];
        $weekStart = isset($filters['week_start']) && is_string($filters['week_start']) && $filters['week_start'] !== ''
            ? Carbon::createFromFormat('Y-m-d', $filters['week_start'], $timezone)->startOfWeek(Carbon::MONDAY)
            : Carbon::now($timezone)->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addDays(6)->endOfDay();

        $filters['week_start'] = $weekStart->format('Y-m-d');
        $filters['week_end'] = $weekEnd->format('Y-m-d');
        $filters['pickup_date_from'] = $filters['week_start'];
        $filters['pickup_date_to'] = $filters['week_end'];
        $filters['scheduled_from'] = $weekStart->format('Y-m-d H:i:s');
        $filters['scheduled_to'] = $weekEnd->format('Y-m-d H:i:s');

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function preparePeriodPlanningFilters(array $filters): array
    {
        $timezone = $this->orderSettings()['timezone'];
        $startDate = isset($filters['start_date']) && is_string($filters['start_date']) && $filters['start_date'] !== ''
            ? Carbon::createFromFormat('Y-m-d', $filters['start_date'], $timezone)->startOfDay()
            : Carbon::now($timezone)->startOfDay();
        $endDate = isset($filters['end_date']) && is_string($filters['end_date']) && $filters['end_date'] !== ''
            ? Carbon::createFromFormat('Y-m-d', $filters['end_date'], $timezone)->endOfDay()
            : $startDate->copy()->endOfDay();

        $filters['start_date'] = $startDate->format('Y-m-d');
        $filters['end_date'] = $endDate->format('Y-m-d');
        $filters['pickup_date_from'] = $filters['start_date'];
        $filters['pickup_date_to'] = $filters['end_date'];
        $filters['scheduled_from'] = $startDate->format('Y-m-d H:i:s');
        $filters['scheduled_to'] = $endDate->format('Y-m-d H:i:s');

        return $filters;
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<string, mixed>
     */
    protected function buildDailyPlanningSummary(Collection $orders): array
    {
        return $this->buildPlanningSummary($orders);
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<string, mixed>
     */
    protected function buildPlanningSummary(Collection $orders): array
    {
        $slotCounts = $this->emptyPlanningSlotCounts();

        $itemQuantity = 0;

        foreach ($orders as $order) {
            if ($order->scheduled_at !== null) {
                $slot = $order->slot ?: 'sem_slot';
                $slotCounts[$slot] = ($slotCounts[$slot] ?? 0) + 1;
            }
            if ($order->scheduled_at !== null) {
                $itemQuantity += (int) $order->items->sum('quantity');
            }
        }

        return [
            'orderCount' => $orders->count(),
            'itemQuantity' => $itemQuantity,
            'paidCount' => $orders->where('payment_status', 'paid')->count(),
            'attentionCount' => $orders->filter(fn (Order $order): bool => in_array($order->status, ['placed', 'accepted'], true))->count(),
            'slotCounts' => $slotCounts,
            'preparationSummary' => $this->preparationCapacities->summarizeOrders($orders),
        ];
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<string, array<string, mixed>>
     */
    protected function buildPlanningDaySummaries(
        Collection $orders,
        string $startDate,
        string $endDate,
        ?Store $contextStore = null
    ): array {
        $timezone = $this->orderSettings()['timezone'];
        $periodStart = Carbon::createFromFormat('Y-m-d', $startDate, $timezone)->startOfDay();
        $periodEnd = Carbon::createFromFormat('Y-m-d', $endDate, $timezone)->startOfDay();
        $daySummaries = [];
        $ordersByDay = [];

        for ($day = $periodStart->copy(); $day->lessThanOrEqualTo($periodEnd); $day->addDay()) {
            $daySummaries[$day->format('Y-m-d')] = [
                'label' => $day->translatedFormat('l · d/m'),
                'orderCount' => 0,
                'itemQuantity' => 0,
                'paidCount' => 0,
                'attentionCount' => 0,
                'slotCounts' => $this->emptyPlanningSlotCounts(),
            ];
        }

        foreach ($orders as $order) {
            $dayKey = $order->pickupDateForDisplay($timezone)
                ?? $order->scheduledAtForDisplay($timezone)?->format('Y-m-d');

            if ($dayKey === null) {
                continue;
            }

            if (! isset($daySummaries[$dayKey])) {
                continue;
            }

            $ordersByDay[$dayKey] ??= collect();
            $ordersByDay[$dayKey]->push($order);

            $daySummaries[$dayKey]['orderCount']++;
            if ($order->scheduled_at !== null) {
                $daySummaries[$dayKey]['itemQuantity'] += (int) $order->items->sum('quantity');
            }

            if ($order->scheduled_at !== null) {
                $slot = $order->slot ?: 'sem_slot';
                $daySummaries[$dayKey]['slotCounts'][$slot] = ($daySummaries[$dayKey]['slotCounts'][$slot] ?? 0) + 1;
            }

            if ($order->payment_status === 'paid') {
                $daySummaries[$dayKey]['paidCount']++;
            }

            if (in_array($order->status, ['placed', 'accepted'], true)) {
                $daySummaries[$dayKey]['attentionCount']++;
            }
        }

        foreach ($daySummaries as $dayKey => $summary) {
            $dayOrders = $ordersByDay[$dayKey] ?? collect();
            $daySummaries[$dayKey]['slotOccupancy'] = $this->buildPlanningSlotOccupancyForDay(
                $dayOrders,
                Carbon::createFromFormat('Y-m-d', $dayKey, $timezone)->startOfDay(),
                $summary['slotCounts'],
                $contextStore
            );

            $daySummaries[$dayKey]['slot_counts'] = $daySummaries[$dayKey]['slotCounts'];
            $daySummaries[$dayKey]['slot_occupancy'] = $daySummaries[$dayKey]['slotOccupancy'];
            $daySummaries[$dayKey]['preparation_summary'] = $this->preparationCapacities->summarizeOrders($dayOrders);
            unset($daySummaries[$dayKey]['slotCounts'], $daySummaries[$dayKey]['slotOccupancy']);
        }

        ksort($daySummaries);

        return $daySummaries;
    }

    /**
     * @return array<string, int>
     */
    protected function emptyPlanningSlotCounts(): array
    {
        return array_merge(array_fill_keys($this->slotCapacities->slotKeys(), 0), [
            'sem_slot' => 0,
        ]);
    }

    /**
     * @param  array<string, int>  $slotCounts
     * @return array<string, array<string, mixed>>
     */
    protected function buildPlanningSlotOccupancyForDay(
        iterable $orders,
        CarbonInterface $day,
        array $slotCounts,
        ?Store $contextStore = null
    ): array {
        $orders = collect($orders);
        $consumedCounts = $this->slotCapacities->countConsumedCapacity($orders);
        $context = $this->resolvePlanningSlotOccupancyContext(
            $orders,
            $contextStore?->id
        );

        if (($context['status'] ?? null) !== 'ready') {
            return $this->buildPlanningSlotOccupancyEntries(
                array_merge(['sem_slot' => (int) ($slotCounts['sem_slot'] ?? 0)], $consumedCounts),
                null,
                (string) ($context['reason'] ?? 'Contexto oficial insuficiente para determinar disponibilidade.'),
                $this->preparationCapacities->summarizeOrders($orders)
            );
        }

        return $this->buildPlanningSlotOccupancyEntries(
            array_merge(['sem_slot' => (int) ($slotCounts['sem_slot'] ?? 0)], $consumedCounts),
            $this->buildOfficialSlotStatesForDay($context['store'], $day, $consumedCounts),
            null,
            $this->preparationCapacities->summarizeOrders($orders)
        );
    }

    /**
     * @param  array<string, int>  $slotCounts
     * @return array<string, array<string, mixed>>
     */
    protected function buildAggregatePlanningSlotOccupancy(array $slotCounts, string $reason): array
    {
        return $this->buildPlanningSlotOccupancyEntries($slotCounts, null, $reason);
    }

    /**
     * @return array{status: 'ready', store: Store}|array{status: 'insufficient_context', reason: string}
     */
    protected function resolvePlanningSlotOccupancyContext(iterable $orders, ?int $preferredStoreId = null): array
    {
        $orders = collect($orders);

        if ($preferredStoreId !== null && $preferredStoreId > 0) {
            $store = $this->stores->findById($preferredStoreId);

            if ($store instanceof Store) {
                return [
                    'status' => 'ready',
                    'store' => $store,
                ];
            }
        }

        if ($orders->isEmpty()) {
            return [
                'status' => 'insufficient_context',
                'reason' => 'Sem encomendas suficientes neste conjunto para determinar um contexto oficial único de disponibilidade.',
            ];
        }

        $storeIds = $orders
            ->pluck('store_id')
            ->filter(fn ($storeId): bool => is_numeric($storeId) && (int) $storeId > 0)
            ->map(fn ($storeId): int => (int) $storeId)
            ->unique()
            ->values();

        if ($storeIds->count() !== 1) {
            return [
                'status' => 'insufficient_context',
                'reason' => 'O conjunto atual inclui várias lojas; o backend não afirma um estado oficial agregado de disponibilidade sem contexto único.',
            ];
        }

        $store = $this->stores->findById($storeIds->first());

        if (! $store instanceof Store) {
            return [
                'status' => 'insufficient_context',
                'reason' => 'As encomendas atuais não trazem contexto oficial de loja suficiente para afirmar disponibilidade.',
            ];
        }

        return [
            'status' => 'ready',
            'store' => $store,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function buildOfficialSlotStatesForDay(Store $store, CarbonInterface $day, array $consumedCounts): array
    {
        $settings = $this->orderSettings();
        $date = Carbon::createFromFormat('Y-m-d', $day->format('Y-m-d'), $settings['timezone']);
        $minuteOptions = $this->stores->availablePickupSlots($store, $date, $settings);

        return collect($this->slotCapacities->slotKeys())
            ->mapWithKeys(fn (string $slot): array => [
                $slot => $this->slotStateFromMinuteOptions(
                    $slot,
                    $minuteOptions,
                    (int) ($consumedCounts[$slot] ?? 0),
                    $date
                ),
            ])
            ->all();
    }

    /**
     * @param  array<string, int>  $slotCounts
     * @param  array<string, string>|null  $slotStates
     * @return array<string, array<string, mixed>>
     */
    protected function buildPlanningSlotOccupancyEntries(
        array $slotCounts,
        ?array $slotStates,
        ?string $insufficientContextReason = null,
        array $preparationSummary = []
    ): array {
        $occupancy = [];
        $slotKeys = array_values(array_unique(array_merge(
            array_keys($this->emptyPlanningSlotCounts()),
            array_keys($slotCounts)
        )));

        foreach ($slotKeys as $slot) {
            $count = (int) ($slotCounts[$slot] ?? 0);

            if ($slot === 'sem_slot') {
                $occupancy[$slot] = [
                    'count' => $count,
                    'label' => $this->slotLabels()[$slot] ?? $slot,
                    'state' => null,
                    'context_status' => 'not_applicable',
                    'context_reason' => 'Sem slot atribuído não representa uma janela oficial de capacidade.',
                    'preparation' => $preparationSummary[$slot] ?? null,
                ];

                continue;
            }

            if ($slotStates !== null && array_key_exists($slot, $slotStates)) {
                $occupancy[$slot] = [
                    'count' => $count,
                    'label' => $this->slotLabels()[$slot] ?? $slot,
                    'state' => $slotStates[$slot],
                    'context_status' => 'official',
                    'context_reason' => null,
                    'preparation' => $preparationSummary[$slot] ?? null,
                ];

                continue;
            }

            $occupancy[$slot] = [
                'count' => $count,
                'label' => $this->slotLabels()[$slot] ?? $slot,
                'state' => null,
                'context_status' => 'insufficient_context',
                'context_reason' => $insufficientContextReason
                    ?? 'Contexto oficial insuficiente para afirmar disponibilidade neste conjunto.',
                'preparation' => $preparationSummary[$slot] ?? null,
            ];
        }

        return $occupancy;
    }

    protected function buildPlanningPeriodLabel(string $startDate, string $endDate): string
    {
        $timezone = $this->orderSettings()['timezone'];

        return sprintf(
            '%s - %s',
            Carbon::createFromFormat('Y-m-d', $startDate, $timezone)->translatedFormat('d/m/Y'),
            Carbon::createFromFormat('Y-m-d', $endDate, $timezone)->translatedFormat('d/m/Y')
        );
    }

    /**
     * @return array<string, string>
     */
    public function slotLabels(): array
    {
        return array_merge($this->slotCapacities->slotLabels(), [
            'sem_slot' => 'Sem slot',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lineItems
     * @return array{status: string, paid_amount: float}
     */
    protected function resolveOrderPayment(array $data, array $lineItems, float $existingPaidAmount = 0): array
    {
        $total = round(
            (float) collect($lineItems)->sum(fn (array $item): float => (float) ($item['total'] ?? 0)),
            2,
        );
        $status = (string) ($data['payment_status'] ?? 'pending');
        $hasPaidAmount = array_key_exists('paid_amount', $data) && $data['paid_amount'] !== null;
        $paidAmount = $hasPaidAmount
            ? round((float) $data['paid_amount'], 2)
            : ($status === 'partial' ? $existingPaidAmount : 0.0);

        if ($status === 'paid') {
            return ['status' => 'paid', 'paid_amount' => $total];
        }

        if ($paidAmount > $total) {
            throw ValidationException::withMessages([
                'paid_amount' => 'O valor pago não pode ultrapassar o total da encomenda.',
            ]);
        }

        return [
            'status' => in_array($status, ['pending', 'partial'], true) ? $status : 'pending',
            'paid_amount' => max(0, $paidAmount),
        ];
    }

    protected function normalizeNullableText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function snapshotOrderForHistory(Order $order, array $overrides = []): array
    {
        $items = array_key_exists('items', $overrides)
            ? $this->normalizeLineItemsForHistory($overrides['items'])
            : $this->normalizeExistingItemsForHistory($order->items);
        $tags = array_key_exists('tags', $overrides)
            ? $this->normalizeTagIdsForHistory($overrides['tags'])
            : $this->normalizeExistingTagsForHistory($order);

        $total = array_key_exists('items', $overrides)
            ? round((float) collect($overrides['items'])->sum(fn (array $item): float => (float) ($item['total'] ?? 0)), 2)
            : round((float) $order->total, 2);

        return [
            'customer_name' => $overrides['customer_name'] ?? $order->customer_name,
            'customer_contact' => $overrides['customer_contact'] ?? $order->customer_contact,
            'store_id' => array_key_exists('store_id', $overrides)
                ? $this->normalizeStoreSnapshotForHistory($overrides['store_id'])
                : $this->storeSnapshotForHistory((int) $order->store_id, $order->store?->name),
            'payment_status' => $overrides['payment_status'] ?? $order->payment_status,
            'paid_amount' => array_key_exists('paid_amount', $overrides)
                ? round((float) $overrides['paid_amount'], 2)
                : round((float) $order->paid_amount, 2),
            'slot' => $overrides['slot'] ?? $order->slot,
            'scheduled_at' => array_key_exists('scheduled_at', $overrides)
                ? $this->normalizeDateTimeValue($overrides['scheduled_at'])
                : $this->normalizeStoredOrderDateTime($order, 'scheduled_at'),
            'pickup_date' => array_key_exists('pickup_date', $overrides)
                ? $overrides['pickup_date']
                : $order->pickupDateForDisplay(),
            'pickup_time' => array_key_exists('pickup_time', $overrides)
                ? $overrides['pickup_time']
                : $order->pickupTimeForDisplay(),
            'notes' => $overrides['notes'] ?? $order->notes,
            'total' => $total,
            'items' => $items,
            'tags' => $tags,
        ];
    }

    /**
     * @return array<int, array{id:int,name:string,color:string}>
     */
    protected function normalizeExistingTagsForHistory(Order $order): array
    {
        return $order->tags
            ->map(fn ($tag): array => [
                'id' => (int) $tag->id,
                'name' => (string) $tag->name,
                'color' => (string) $tag->color,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int|string>  $tagIds
     * @return array<int, array{id:int,name:string,color:string|null}>
     */
    protected function normalizeTagIdsForHistory(array $tagIds): array
    {
        $normalizedIds = $this->normalizeOrderTagIds($tagIds);

        if ($normalizedIds === []) {
            return [];
        }

        return \App\Models\OrderTag::query()
            ->whereIn('id', $normalizedIds)
            ->orderBy('name')
            ->get(['id', 'name', 'color'])
            ->map(fn ($tag): array => [
                'id' => (int) $tag->id,
                'name' => (string) $tag->name,
                'color' => $tag->color ? (string) $tag->color : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int|string>  $tagIds
     * @return array<int, int>
     */
    protected function normalizeOrderTagIds(array $tagIds): array
    {
        return collect($tagIds)
            ->map(fn ($tagId) => (int) $tagId)
            ->filter(fn (int $tagId) => $tagId > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int|string>  $tagIds
     * @return array<int, int>
     */
    protected function normalizeOrderTagIdsForActor(User $actor, array $tagIds): array
    {
        if (! $actor->isStaff()) {
            return [];
        }

        return $this->normalizeOrderTagIds($tagIds);
    }

    protected function shouldAllowScheduleExceptionForActor(?User $actor, array $data): bool
    {
        if (! $actor?->isStaff()) {
            return false;
        }

        return (bool) ($data['allow_schedule_exception'] ?? false);
    }

    protected function shouldAllowPreparationCapacityOverflowForActor(?User $actor, array $data): bool
    {
        if (! $actor?->isStaff()) {
            return false;
        }

        return (bool) ($data['allow_preparation_capacity_overflow'] ?? false);
    }

    /**
     * @param  iterable<int, OrderItem>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeExistingItemsForHistory(iterable $items): array
    {
        return collect($items)
            ->map(fn (OrderItem $item): array => [
                'product_id' => $item->product_id,
                'variant_id' => $item->variant_id,
                'variant_name_snapshot' => $item->variant_id !== null ? $item->name_snapshot : null,
                'name_snapshot' => $item->name_snapshot,
                'price_snapshot' => round((float) $item->price_snapshot, 2),
                'quantity' => (int) $item->quantity,
                'options' => $item->options,
                'total' => round((float) $item->total, 2),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeLineItemsForHistory(array $items): array
    {
        return collect($items)
            ->map(fn (array $item): array => [
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'variant_name_snapshot' => $item['variant_name_snapshot'] ?? null,
                'name_snapshot' => $item['name_snapshot'],
                'price_snapshot' => round((float) $item['price_snapshot'], 2),
                'quantity' => (int) $item['quantity'],
                'options' => $item['options'] ?? null,
                'total' => round((float) $item['total'], 2),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from:mixed,to:mixed}>
     */
    protected function calculateChanges(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $key => $afterValue) {
            $beforeValue = $before[$key] ?? null;

            if ($beforeValue == $afterValue) {
                continue;
            }

            $changes[$key] = [
                'from' => $beforeValue,
                'to' => $afterValue,
            ];
        }

        return $changes;
    }

    /**
     * @return array{id:int,name:string|null}
     */
    protected function storeSnapshotForHistory(int $id, ?string $name): array
    {
        return [
            'id' => $id,
            'name' => $this->normalizeNullableText($name),
        ];
    }

    /**
     * @return array{id:int,name:string|null}|mixed
     */
    protected function normalizeStoreSnapshotForHistory(mixed $value): mixed
    {
        if (is_array($value)) {
            return [
                'id' => (int) ($value['id'] ?? 0),
                'name' => $this->normalizeNullableText($value['name'] ?? null),
            ];
        }

        return $this->storeSnapshotForHistory((int) $value, null);
    }

    /**
     * @param  array<string, array{from:mixed,to:mixed}>  $changes
     * @return array<string, mixed>|null
     */
    protected function makeHistoryPayload(string $action, array $changes): ?array
    {
        if ($changes === []) {
            return null;
        }

        return [
            'user_id' => Auth::id(),
            'action' => $action,
            'changes' => $changes,
        ];
    }

    protected function normalizeDateTimeValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value->copy()->utc()->format('Y-m-d\TH:i:sP');
        }

        return Carbon::parse((string) $value)->utc()->format('Y-m-d\TH:i:sP');
    }

    protected function normalizeStoredOrderDateTime(Order $order, string $attribute): ?string
    {
        $raw = $order->getRawOriginal($attribute);

        if ($raw === null || $raw === '') {
            return null;
        }

        return Carbon::parse((string) $raw, 'UTC')->format('Y-m-d\TH:i:sP');
    }

    /**
     * @param  array<int, string>  $minuteOptions
     */
    protected function slotStateFromMinuteOptions(string $slot, array $minuteOptions, int $consumedCount = 0, ?Carbon $date = null): string
    {
        return $this->slotCapacities->resolveSlotState(
            $slot,
            $minuteOptions,
            $this->slotCapacities->slotWindow($slot),
            $consumedCount,
            $date
        );
    }

    /**
     * @return array<string, int>
     */
    protected function consumedCapacityForStoreDay(int $storeId, CarbonInterface $day, ?int $ignoreOrderId = null): array
    {
        $settings = $this->orderSettings();
        $dayStartUtc = $day->copy()->timezone($settings['timezone'])->startOfDay()->utc();
        $dayEndUtc = $day->copy()->timezone($settings['timezone'])->endOfDay()->utc();

        return $this->repository->countScheduledBySlotForStoreDay(
            $storeId,
            $dayStartUtc,
            $dayEndUtc,
            PlanningSlotCapacityService::CAPACITY_CONSUMING_STATUSES,
            $ignoreOrderId
        );
    }

    protected function assertValidPartialWithdrawalUnits(int $requestedUnits): void
    {
        if ($requestedUnits < 25 || $requestedUnits % 25 !== 0) {
            throw ValidationException::withMessages([
                'requested_units' => 'A retirada parcial deve ser registada em múltiplos de 25 unidades.',
            ]);
        }
    }

    protected function resolveOrderItemUnits(OrderItem $item): int
    {
        if ($item->variant?->unit_count !== null && (int) $item->variant->unit_count > 0) {
            return (int) $item->quantity * (int) $item->variant->unit_count;
        }

        return (int) $item->quantity;
    }

    protected function reservedUnitsForOrderItem(OrderItem $item): int
    {
        return (int) $item->partialWithdrawals()
            ->where('status', '!=', OrderPartialWithdrawal::STATUS_CANCELLED)
            ->sum('requested_units');
    }

    protected function resolveSlotFromSchedule(Carbon $scheduled): string
    {
        return $this->slotCapacities->resolveSlotFromSchedule($scheduled);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildDerivedWithdrawalLineItems(OrderItem $parentItem, int $requestedUnits, array $selectedFlavorIds): array
    {
        $originalUnits = max(1, $this->resolveOrderItemUnits($parentItem));
        $targetTotal = round(((float) $parentItem->total / $originalUnits) * $requestedUnits, 2);

        if ($selectedFlavorIds === [] || (int) ($parentItem->variant?->unit_count ?? 0) < 25) {
            return [
                $this->buildDerivedWithdrawalLineItem(
                    $parentItem,
                    $requestedUnits,
                    $selectedFlavorIds,
                    null,
                    $targetTotal
                ),
            ];
        }

        $variantPlan = $this->resolveDerivedWithdrawalVariantPlan($parentItem, $requestedUnits);

        if ($variantPlan === []) {
            throw ValidationException::withMessages([
                'requested_units' => 'Não há packs ativos configurados para representar a quantidade desta retirada parcial.',
            ]);
        }

        $lineItems = [];
        $allocatedTotal = 0.0;
        $flavorCursor = 0;
        $repeatSingleFlavor = count($selectedFlavorIds) === 1 && count($variantPlan) > 1;

        foreach ($variantPlan as $index => $variant) {
            $lineUnits = (int) $variant->unit_count;
            $isLastLine = $index === array_key_last($variantPlan);
            $lineTotal = $isLastLine
                ? round($targetTotal - $allocatedTotal, 2)
                : round(((float) $parentItem->total / $originalUnits) * $lineUnits, 2);
            $allocatedTotal += $lineTotal;
            $lineFlavorIds = $repeatSingleFlavor
                ? [$selectedFlavorIds[0]]
                : $this->sliceDerivedWithdrawalFlavorIds(
                    $selectedFlavorIds,
                    $flavorCursor,
                    $variant,
                    count($variantPlan) - $index - 1
                );
            $flavorCursor += $repeatSingleFlavor ? 0 : count($lineFlavorIds);
            $lineItems[] = $this->buildDerivedWithdrawalLineItem(
                $parentItem,
                $lineUnits,
                $lineFlavorIds,
                $variant,
                $lineTotal
            );
        }

        if (! $repeatSingleFlavor && $flavorCursor !== count($selectedFlavorIds)) {
            throw ValidationException::withMessages([
                'flavor_ids' => 'Os sabores selecionados não cabem nos packs configurados para esta retirada parcial.',
            ]);
        }

        return $lineItems;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildDerivedWithdrawalLineItem(
        OrderItem $parentItem,
        int $requestedUnits,
        array $selectedFlavorIds,
        ?ProductVariant $derivedVariant,
        float $lineTotal
    ): array {
        $nameSnapshot = $derivedVariant?->name ?? ($parentItem->product?->name ?? $parentItem->name_snapshot);
        $quantity = $derivedVariant !== null ? 1 : $requestedUnits;
        $priceSnapshot = $derivedVariant !== null ? $lineTotal : round($lineTotal / max(1, $requestedUnits), 2);
        $options = $selectedFlavorIds !== [] ? ['flavors' => $selectedFlavorIds] : [];
        $categoryNameSnapshot = trim((string) ($parentItem->options['category_name_snapshot'] ?? ''));
        $isFrozen = $derivedVariant?->is_frozen
            ?? (bool) ($parentItem->options['is_frozen'] ?? false);

        if ($categoryNameSnapshot === '') {
            $categoryNameSnapshot = trim((string) ($parentItem->product?->category?->name ?? ''));
        }

        if ($categoryNameSnapshot !== '') {
            $options['category_name_snapshot'] = $categoryNameSnapshot;
        }

        $options['is_frozen'] = $isFrozen;

        return [
            'parent_order_item_id' => $parentItem->id,
            'product_id' => $parentItem->product_id,
            'variant_id' => $derivedVariant?->id,
            'variant_name_snapshot' => $derivedVariant?->name,
            'name_snapshot' => $nameSnapshot,
            'price_snapshot' => $priceSnapshot,
            'quantity' => $quantity,
            'options' => $options !== [] ? $options : null,
            'total' => $lineTotal,
        ];
    }

    /**
     * @return array<int, ProductVariant>
     */
    protected function resolveDerivedWithdrawalVariantPlan(OrderItem $parentItem, int $requestedUnits): array
    {
        if (! $parentItem->product_id) {
            return [];
        }

        $variants = $this->products->findActiveVariantsForProductUnitsUpTo(
            (int) $parentItem->product_id,
            $requestedUnits
        );

        $remainingUnits = $requestedUnits;
        $plan = [];

        while ($remainingUnits > 0) {
            /** @var ProductVariant|null $variant */
            $variant = $variants->first(
                fn (ProductVariant $candidate): bool => (int) $candidate->unit_count <= $remainingUnits
            );

            if ($variant === null) {
                return [];
            }

            $plan[] = $variant;
            $remainingUnits -= (int) $variant->unit_count;
        }

        return $plan;
    }

    /**
     * @param  array<int, int>  $selectedFlavorIds
     * @return array<int, int>
     */
    protected function sliceDerivedWithdrawalFlavorIds(
        array $selectedFlavorIds,
        int $cursor,
        ProductVariant $variant,
        int $remainingLineCount
    ): array {
        $remainingFlavorIds = count($selectedFlavorIds) - $cursor;
        $lineFlavorCount = min(
            (int) $variant->max_flavors,
            max(1, $remainingFlavorIds - $remainingLineCount)
        );

        if ($lineFlavorCount < 1 || $lineFlavorCount > (int) $variant->max_flavors) {
            throw ValidationException::withMessages([
                'flavor_ids' => 'Os sabores selecionados não cabem nos packs configurados para esta retirada parcial.',
            ]);
        }

        $lineFlavorIds = array_slice($selectedFlavorIds, $cursor, $lineFlavorCount);

        if (count($lineFlavorIds) !== $lineFlavorCount) {
            throw ValidationException::withMessages([
                'flavor_ids' => 'Os sabores selecionados não cabem nos packs configurados para esta retirada parcial.',
            ]);
        }

        return $lineFlavorIds;
    }

    /**
     * @param  array<int, OrderPartialWithdrawal>  $withdrawals
     */
    protected function buildDerivedOrderNotes(Order $parentOrder, array $withdrawals): string
    {
        $selectedFlavorIds = collect($withdrawals)
            ->flatMap(fn (OrderPartialWithdrawal $withdrawal) => $withdrawal->flavor_ids ?? [])
            ->map(fn ($flavorId) => (int) $flavorId)
            ->filter(fn (int $flavorId) => $flavorId > 0)
            ->values()
            ->all();
        $selectedFlavorNames = $this->resolveFlavorNames($selectedFlavorIds, null);
        $requestedUnits = (int) collect($withdrawals)->sum('requested_units');
        $remainingUnits = $this->resolveRemainingPartialWithdrawalUnitsForOrder($parentOrder);
        $lines = array_filter([
            sprintf('Retirada parcial derivada da encomenda #%d.', $parentOrder->id),
            sprintf('Quantidade reservada: %d unidades.', $requestedUnits),
            sprintf('Saldo restante na encomenda mãe: %d unidades.', $remainingUnits),
            $selectedFlavorNames !== []
                ? sprintf('Sabores da retirada: %s', implode(', ', $selectedFlavorNames))
                : null,
            collect($withdrawals)->pluck('notes')->filter()->first()
                ? sprintf('Notas da retirada: %s', (string) collect($withdrawals)->pluck('notes')->filter()->first())
                : null,
            $parentOrder->notes ? sprintf('Notas da encomenda mãe: %s', $parentOrder->notes) : null,
        ]);

        return implode("\n", $lines);
    }

    protected function resolveRemainingPartialWithdrawalUnitsForOrder(Order $order): int
    {
        $order->loadMissing('items.partialWithdrawals');

        return (int) $order->items
            ->filter(function (OrderItem $item): bool {
                $originalUnits = $this->resolveOrderItemUnits($item);

                return $originalUnits > 0;
            })
            ->sum(function (OrderItem $item): int {
                $originalUnits = $this->resolveOrderItemUnits($item);
                $reservedUnits = $this->reservedUnitsForOrderItem($item);

                return max(0, $originalUnits - $reservedUnits);
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{item: OrderItem, requested_units: int, flavor_ids: array<int, int>}>
     */
    protected function resolvePartialWithdrawalAllocationPlan(Order $order, array $data, int $requestedUnits): array
    {
        $preferredItemId = isset($data['parent_order_item_id']) ? (int) $data['parent_order_item_id'] : null;
        $eligibleItems = $order->items
            ->filter(fn (OrderItem $item): bool => $this->canItemWithdrawPartially($item))
            ->values();

        if ($eligibleItems->isEmpty()) {
            throw ValidationException::withMessages([
                'parent_order_item_id' => 'A encomenda não possui itens compatíveis com retiradas parciais.',
            ]);
        }

        $preferredItem = null;

        if ($preferredItemId !== null) {
            /** @var OrderItem|null $preferredItem */
            $preferredItem = $order->items->firstWhere('id', $preferredItemId);

            if (! $preferredItem) {
                throw ValidationException::withMessages([
                    'parent_order_item_id' => 'O item selecionado não pertence à encomenda informada.',
                ]);
            }

            if (! $this->canItemWithdrawPartially($preferredItem)) {
                throw ValidationException::withMessages([
                    'parent_order_item_id' => 'O item selecionado não suporta retiradas parciais.',
                ]);
            }
        }

        $candidateItems = $preferredItem
            ? $eligibleItems
                ->filter(fn (OrderItem $item): bool => $this->belongsToPartialWithdrawalGroup($item, $preferredItem))
                ->sortBy(fn (OrderItem $item): array => [$item->id === $preferredItem->id ? 0 : 1, $item->id])
                ->values()
            : $this->resolveImplicitPartialWithdrawalItems($eligibleItems, $requestedUnits, $data['flavor_ids'] ?? []);

        $referenceItem = $candidateItems->first();
        $step = (int) ($referenceItem->variant?->unit_count ?? 0) >= 25
            && $this->resolveRequiredWithdrawalFlavorCount($referenceItem, $requestedUnits) > 0 ? 25 : 1;

        if ($requestedUnits < $step || $requestedUnits % $step !== 0) {
            throw ValidationException::withMessages([
                'requested_units' => 'A quantidade deve ser um múltiplo de '.$step.' unidades.',
            ]);
        }

        $totalRemainingUnits = (int) $candidateItems
            ->sum(fn (OrderItem $item): int => $this->remainingUnitsForOrderItem($item));

        if ($requestedUnits > $totalRemainingUnits) {
            throw ValidationException::withMessages([
                'requested_units' => 'A quantidade pedida excede o saldo disponível para retirada.',
            ]);
        }

        $unitsLeft = $requestedUnits;
        $allocations = [];

        foreach ($candidateItems as $item) {
            if ($unitsLeft <= 0) {
                break;
            }

            $remainingUnits = $this->remainingUnitsForOrderItem($item);

            if ($remainingUnits < $step) {
                continue;
            }

            $allocatedUnits = min($remainingUnits, $unitsLeft);
            $allocatedUnits -= $allocatedUnits % $step;

            if ($allocatedUnits < $step) {
                continue;
            }

            $allocations[] = [
                'item' => $item,
                'requested_units' => $allocatedUnits,
                'flavor_ids' => [],
            ];
            $unitsLeft -= $allocatedUnits;
        }

        if ($unitsLeft > 0) {
            throw ValidationException::withMessages([
                'requested_units' => 'A quantidade pedida excede o saldo disponível para retirada.',
            ]);
        }

        return $this->assignFlavorIdsToWithdrawalAllocations($allocations, $data['flavor_ids'] ?? []);
    }

    protected function canItemWithdrawPartially(OrderItem $item): bool
    {
        if ($item->parent_order_item_id !== null) {
            return false;
        }

        $originalUnits = $this->resolveOrderItemUnits($item);

        return $originalUnits > 0;
    }

    protected function remainingUnitsForOrderItem(OrderItem $item): int
    {
        $originalUnits = $this->resolveOrderItemUnits($item);
        $reservedUnits = $this->reservedUnitsForOrderItem($item);

        return max(0, $originalUnits - $reservedUnits);
    }

    protected function belongsToPartialWithdrawalGroup(OrderItem $item, OrderItem $reference): bool
    {
        return (int) $item->product_id === (int) $reference->product_id
            && (int) ($item->variant_id ?? 0) === (int) ($reference->variant_id ?? 0)
            && (string) $item->name_snapshot === (string) $reference->name_snapshot;
    }

    /**
     * @param  SupportCollection<int, OrderItem>  $eligibleItems
     * @param  array<int, mixed>  $selectedFlavorIds
     * @return SupportCollection<int, OrderItem>
     */
    protected function resolveImplicitPartialWithdrawalItems(
        SupportCollection $eligibleItems,
        int $requestedUnits,
        array $selectedFlavorIds
    ): SupportCollection {
        $normalizedFlavorIds = collect($selectedFlavorIds)
            ->map(fn ($flavorId) => (int) $flavorId)
            ->filter(fn (int $flavorId) => $flavorId > 0)
            ->values()
            ->all();

        $groups = $eligibleItems
            ->groupBy(fn (OrderItem $item): string => implode(':', [
                (int) $item->product_id,
                (int) ($item->variant_id ?? 0),
                (string) $item->name_snapshot,
            ]))
            ->map(function (SupportCollection $items) use ($normalizedFlavorIds): ?SupportCollection {
                /** @var OrderItem $firstItem */
                $firstItem = $items->first();
                $allowedFlavorIds = $firstItem->product?->allowedFlavors?->pluck('id')
                    ->map(fn ($flavorId) => (int) $flavorId)
                    ->all() ?? [];

                if ($normalizedFlavorIds !== [] && collect($normalizedFlavorIds)->contains(
                    fn (int $flavorId): bool => ! in_array($flavorId, $allowedFlavorIds, true)
                )) {
                    return null;
                }

                return $items->sortBy('id')->values();
            })
            ->filter()
            ->values();

        $matchingGroups = $groups
            ->filter(function (SupportCollection $items) use ($requestedUnits): bool {
                $remainingUnits = (int) $items->sum(
                    fn (OrderItem $item): int => $this->remainingUnitsForOrderItem($item)
                );

                return $remainingUnits >= $requestedUnits;
            })
            ->values();

        if ($matchingGroups->count() === 1) {
            return $matchingGroups->first();
        }

        if ($groups->count() === 1) {
            return $groups->first();
        }

        throw ValidationException::withMessages([
            'parent_order_item_id' => 'Selecione um item de referência para esta retirada parcial.',
        ]);
    }

    /**
     * @param  array<int, array{item: OrderItem, requested_units: int, flavor_ids: array<int, int>}>  $allocations
     * @param  array<int, mixed>  $selectedFlavorIds
     * @return array<int, array{item: OrderItem, requested_units: int, flavor_ids: array<int, int>}>
     */
    protected function assignFlavorIdsToWithdrawalAllocations(array $allocations, array $selectedFlavorIds): array
    {
        $normalizedFlavorIds = collect($selectedFlavorIds)
            ->map(fn ($flavorId) => (int) $flavorId)
            ->filter(fn (int $flavorId) => $flavorId > 0)
            ->values()
            ->all();
        $requiredFlavorCount = (int) collect($allocations)
            ->sum(fn (array $allocation): int => $this->resolveRequiredWithdrawalFlavorCount(
                $allocation['item'],
                $allocation['requested_units']
            ));

        if ($requiredFlavorCount === 0) {
            return $allocations;
        }

        if (count($normalizedFlavorIds) !== $requiredFlavorCount) {
            throw ValidationException::withMessages([
                'flavor_ids' => sprintf(
                    'Selecione exatamente %d sabor(es) para registar esta retirada parcial.',
                    $requiredFlavorCount
                ),
            ]);
        }

        $cursor = 0;

        foreach ($allocations as $index => $allocation) {
            $count = $this->resolveRequiredWithdrawalFlavorCount(
                $allocation['item'],
                $allocation['requested_units']
            );

            if ($count === 0) {
                continue;
            }

            $slice = array_slice($normalizedFlavorIds, $cursor, $count);
            $allocations[$index]['flavor_ids'] = $this->resolveWithdrawalFlavorIds(
                $allocation['item'],
                $allocation['requested_units'],
                $slice
            );
            $cursor += $count;
        }

        return $allocations;
    }

    /**
     * @param  array<int, mixed>  $flavorIds
     * @return array<int, int>
     */
    protected function resolveWithdrawalFlavorIds(OrderItem $parentItem, int $requestedUnits, array $flavorIds): array
    {
        $normalizedFlavorIds = collect($flavorIds)
            ->map(fn ($flavorId) => (int) $flavorId)
            ->filter(fn (int $flavorId) => $flavorId > 0)
            ->values()
            ->all();
        $requiredFlavorCount = $this->resolveRequiredWithdrawalFlavorCount($parentItem, $requestedUnits);

        if ($requiredFlavorCount === 0) {
            return $normalizedFlavorIds;
        }

        if (count($normalizedFlavorIds) !== $requiredFlavorCount) {
            throw ValidationException::withMessages([
                'flavor_ids' => sprintf(
                    'Selecione exatamente %d sabor(es) para registar esta retirada parcial.',
                    $requiredFlavorCount
                ),
            ]);
        }

        $allowedFlavorIds = $parentItem->product?->allowedFlavors?->pluck('id')
            ->map(fn ($flavorId) => (int) $flavorId)
            ->all() ?? [];

        $hasInvalidFlavor = collect($normalizedFlavorIds)->contains(
            fn (int $flavorId) => ! in_array($flavorId, $allowedFlavorIds, true)
        );

        if ($hasInvalidFlavor) {
            throw ValidationException::withMessages([
                'flavor_ids' => 'Um ou mais sabores selecionados não são permitidos para este artigo.',
            ]);
        }

        return $normalizedFlavorIds;
    }

    protected function resolveRequiredWithdrawalFlavorCount(OrderItem $parentItem, int $requestedUnits): int
    {
        $originalUnits = max(1, $this->resolveOrderItemUnits($parentItem));
        $parentFlavorCount = count($parentItem->options['flavors'] ?? []);

        if ($parentFlavorCount > 0) {
            return max(1, (int) round(($parentFlavorCount * $requestedUnits) / $originalUnits));
        }

        $variantMaxFlavors = (int) ($parentItem->variant?->max_flavors ?? 0);
        $variantUnitCount = (int) ($parentItem->variant?->unit_count ?? 0);

        if ($variantMaxFlavors > 0 && $variantUnitCount > 0) {
            return max(1, (int) round(($variantMaxFlavors * $requestedUnits) / $variantUnitCount));
        }

        return 0;
    }

    /**
     * @param  array<int, int>  $flavorIds
     * @return array<int, string>
     */
    protected function resolveFlavorNames(array $flavorIds, ?OrderItem $parentItem): array
    {
        if ($flavorIds === []) {
            return [];
        }

        $namesById = $parentItem?->product?->allowedFlavors?->pluck('name', 'id')->all()
            ?? Flavor::query()->whereIn('id', $flavorIds)->pluck('name', 'id')->all();

        return collect($flavorIds)
            ->map(fn (int $flavorId) => $namesById[$flavorId] ?? null)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  SupportCollection<int, array<string, mixed>>  $items
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, ProductVariant>  $variants
     * @return array<int, array<string, mixed>>
     */
    protected function buildOrderLineItems(
        SupportCollection $items,
        Collection $products,
        Collection $variants,
        bool $expandMultiplier = false,
        array $tagIds = [],
        ?CarbonInterface $createdAt = null,
    ): array {
        $createdAt ??= Carbon::now();

        return $items->flatMap(function (array $item) use ($products, $variants, $expandMultiplier, $tagIds, $createdAt): array {
            /** @var Product $product */
            $product = $products->get($item['product_id']);
            /** @var ProductVariant|null $variant */
            $variantId = $item['variant_id'] ?? null;
            $variant = $variantId ? $variants->get($variantId) : null;
            $quantity = (int) $item['quantity'];

            if ($variant && $variant->product_id !== $product->id) {
                throw ValidationException::withMessages([
                    'items' => 'A opção selecionada não pertence ao produto escolhido.',
                ]);
            }

            $flavors = isset($item['flavors']) && is_array($item['flavors']) ? $item['flavors'] : [];
            $allowedFlavorIds = $product->allowedFlavors->pluck('id');

            if (! $variant && $flavors !== []) {
                throw ValidationException::withMessages([
                    'items' => 'Os sabores só podem ser informados para packs.',
                ]);
            }

            if ($variant) {
                if (count($flavors) < 1) {
                    throw ValidationException::withMessages([
                        'items' => 'Selecione pelo menos 1 sabor para o pack escolhido.',
                    ]);
                }

                $maxFlavors = (int) $variant->max_flavors;
                if ($maxFlavors < 1) {
                    throw ValidationException::withMessages([
                        'items' => 'O pack selecionado não aceita sabores no momento.',
                    ]);
                }

                if (count($flavors) > $maxFlavors) {
                    throw ValidationException::withMessages([
                        'items' => 'Você selecionou mais sabores do que o permitido para este pack.',
                    ]);
                }

                $hasInvalidFlavor = collect($flavors)->contains(
                    fn ($flavorId) => ! $allowedFlavorIds->contains((int) $flavorId)
                );

                if ($hasInvalidFlavor) {
                    throw ValidationException::withMessages([
                        'items' => 'Um ou mais sabores informados não são permitidos para este artigo.',
                    ]);
                }
            }

            $price = $this->catalogPrices !== null
                ? (float) $this->catalogPrices->resolve($product, $variant, $tagIds, $createdAt)->amount
                : ($variant ? (float) $variant->price : (float) $product->price);
            $categoryNameSnapshot = trim((string) ($product->category?->name ?? ''));
            $options = $flavors !== [] ? ['flavors' => $flavors] : [];

            if ($categoryNameSnapshot !== '') {
                $options['category_name_snapshot'] = $categoryNameSnapshot;
            }

            if ($variant) {
                $options['is_frozen'] = (bool) $variant->is_frozen;
            }

            $baseLineItem = [
                'parent_order_item_id' => isset($item['parent_order_item_id'])
                    ? (int) $item['parent_order_item_id']
                    : null,
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'variant_name_snapshot' => $variant?->name,
                'name_snapshot' => $variant ? $variant->name : $product->name,
                'price_snapshot' => $price,
                'quantity' => $quantity,
                'options' => $options !== [] ? $options : null,
                'total' => $price * $quantity,
            ];

            if (! $expandMultiplier || ! $variant || $quantity <= 1) {
                return [$baseLineItem];
            }

            return collect(range(1, $quantity))
                ->map(fn (): array => [
                    ...$baseLineItem,
                    'quantity' => 1,
                    'total' => $price,
                ])
                ->all();
        })->values()->all();
    }
}
