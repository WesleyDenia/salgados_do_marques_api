<?php

namespace Tests\Unit;

use App\Jobs\SendOrderPlacedWhatsAppJob;
use App\Models\Order;
use App\Models\WhatsAppQueueItem;
use App\Repositories\OrderRepository;
use App\Repositories\ProductRepository;
use App\Services\AdminFlavorService;
use App\Services\CustomerDirectoryService;
use App\Services\Notifications\WhatsAppMessageFormatter;
use App\Services\OrderService;
use App\Services\PlanningSlotCapacityService;
use App\Services\PreparationCapacityService;
use App\Services\SettingService;
use App\Services\StoreService;
use App\Services\WhatsAppQueueService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class OrderServiceTest extends TestCase
{
    private function makeService(OrderRepository $repository): OrderService
    {
        return new OrderService(
            $repository,
            Mockery::mock(ProductRepository::class),
            Mockery::mock(AdminFlavorService::class),
            Mockery::mock(PlanningSlotCapacityService::class),
            Mockery::mock(PreparationCapacityService::class),
            Mockery::mock(SettingService::class),
            Mockery::mock(StoreService::class),
            Mockery::mock(WhatsAppMessageFormatter::class),
            Mockery::mock(WhatsAppQueueService::class),
            Mockery::mock(CustomerDirectoryService::class),
        );
    }

    public function test_it_rejects_invalid_status_transition(): void
    {
        $repository = Mockery::mock(OrderRepository::class);
        $repository->shouldNotReceive('updateStatus');

        $service = $this->makeService($repository);
        $order = new Order(['status' => 'done']);

        $this->expectException(ValidationException::class);

        $service->updateStatus($order, 'accepted');
    }

    public function test_it_allows_valid_status_transition(): void
    {
        $repository = Mockery::mock(OrderRepository::class);
        $order = new Order(['status' => 'placed']);

        $repository->shouldReceive('updateStatus')
            ->once()
            ->with($order, Mockery::on(function (array $payload): bool {
                return ($payload['status'] ?? null) === 'accepted'
                    && ! array_key_exists('cancelled_at', $payload);
            }), Mockery::on(function (?array $history): bool {
                return is_array($history)
                    && ($history['action'] ?? null) === 'status_changed'
                    && ($history['changes']['status']['from'] ?? null) === 'placed'
                    && ($history['changes']['status']['to'] ?? null) === 'accepted';
            }))
            ->andReturn($order);

        $service = $this->makeService($repository);
        $updated = $service->updateStatus($order, 'accepted');

        $this->assertSame($order, $updated);
    }

    public function test_it_normalizes_order_settings_contract(): void
    {
        $repository = Mockery::mock(OrderRepository::class);
        $products = Mockery::mock(ProductRepository::class);
        $settings = Mockery::mock(SettingService::class);
        $stores = Mockery::mock(StoreService::class);

        $settings->shouldReceive('get')->once()->with('order_start_time', '12:00')->andReturn('11:00');
        $settings->shouldReceive('get')->once()->with('ORDER_START_TIME', '11:00')->andReturn('12:30');
        $settings->shouldReceive('get')->once()->with('order_end_time', '20:00')->andReturn('19:00');
        $settings->shouldReceive('get')->once()->with('ORDER_END_TIME', '19:00')->andReturn('21:30');
        $settings->shouldReceive('get')->once()->with('order_minimum_minutes', 30)->andReturn('45');
        $settings->shouldReceive('get')->once()->with('ORDER_MINIMUM_MINUTES', '45')->andReturn('50');
        $settings->shouldReceive('get')->once()->with('order_cancel_minutes', 60)->andReturn('90');
        $settings->shouldReceive('get')->once()->with('ORDER_CANCEL_MINUTES', '90')->andReturn('120');
        $settings->shouldReceive('get')->once()->with('order_timezone', 'Europe/Lisbon')->andReturn('UTC');
        $settings->shouldReceive('get')->once()->with('ORDER_TIMEZONE', 'UTC')->andReturn('Europe/Madrid');
        $settings->shouldReceive('get')->once()->with('ORDER_SCHEDULING_WINDOW_DAYS', 15)->andReturn('30');
        $settings->shouldReceive('get')->once()->with('SETTINGS_VERSION', 1)->andReturn('4');

        $service = new OrderService(
            $repository,
            $products,
            Mockery::mock(AdminFlavorService::class),
            Mockery::mock(PlanningSlotCapacityService::class),
            Mockery::mock(PreparationCapacityService::class),
            $settings,
            $stores,
            Mockery::mock(WhatsAppMessageFormatter::class),
            Mockery::mock(WhatsAppQueueService::class),
            Mockery::mock(CustomerDirectoryService::class),
        );

        $this->assertSame([
            'start_time' => '12:30',
            'end_time' => '21:30',
            'minimum_minutes' => 50,
            'cancel_minutes' => 120,
            'timezone' => 'Europe/Madrid',
            'scheduling_window_days' => 30,
            'settings_version' => 4,
        ], $service->orderSettings());
    }

    public function test_it_dispatches_whatsapp_notification_after_creating_order(): void
    {
        Queue::fake();

        $repository = Mockery::mock(OrderRepository::class);
        $products = Mockery::mock(ProductRepository::class);
        $settings = Mockery::mock(SettingService::class);
        $stores = Mockery::mock(StoreService::class);
        $flavors = Mockery::mock(AdminFlavorService::class);
        $messages = Mockery::mock(WhatsAppMessageFormatter::class);
        $queue = Mockery::mock(WhatsAppQueueService::class);

        $service = Mockery::mock(OrderService::class, [
            $repository,
            $products,
            $flavors,
            Mockery::mock(PlanningSlotCapacityService::class),
            Mockery::mock(PreparationCapacityService::class),
            $settings,
            $stores,
            $messages,
            $queue,
            Mockery::mock(CustomerDirectoryService::class),
        ])->makePartial();

        $service->shouldReceive('orderSettings')->andReturn([
            'start_time' => '12:00',
            'end_time' => '20:00',
            'minimum_minutes' => 30,
            'cancel_minutes' => 60,
            'timezone' => 'UTC',
            'scheduling_window_days' => 15,
        ]);
        $settings->shouldReceive('get')->once()->with('WHATSAPP_ORDER_TO', '')->andReturn('+351123456789');
        $flavors->shouldReceive('namesByIds')
            ->once()
            ->with([])
            ->andReturn([]);

        $user = new \App\Models\User;
        $user->id = 10;
        $user->name = 'Joao';
        $user->email = 'joao@example.com';
        $user->phone = '351911928481';
        $store = new \App\Models\Store(['id' => 20, 'name' => 'Loja', 'accepts_orders' => true]);
        $product = new \App\Models\Product(['id' => 30, 'name' => 'Coxinha', 'price' => 2.50]);
        $product->setRelation('allowedFlavors', new \Illuminate\Database\Eloquent\Collection);
        $stores->shouldReceive('findById')->once()->with(20)->andReturn($store);
        $stores->shouldNotReceive('validateScheduledPickup');
        $products->shouldReceive('findActiveForOrder')
            ->once()
            ->andReturn(new \Illuminate\Database\Eloquent\Collection([30 => $product]));
        $products->shouldReceive('findActiveVariantsForOrder')
            ->once()
            ->andReturn(new \Illuminate\Database\Eloquent\Collection);

        $createdOrder = Mockery::mock(Order::class)->makePartial();
        $createdOrder->id = 99;
        $createdOrder->total = 5;
        $createdOrder->shouldReceive('update')->once()->with(['paid_amount' => 0.0])->andReturnTrue();
        $createdOrder->shouldReceive('fresh')->once()->andReturnSelf();

        $repository->shouldReceive('createWithItems')
            ->once()
            ->withArgs(function (
                ?int $userId,
                int $storeId,
                ?string $customerName,
                ?string $customerContact,
                ?string $paymentStatus,
                ?string $slot,
                ?\Carbon\CarbonInterface $scheduledAtUtc,
                ?string $pickupDate,
                ?string $pickupTime,
                ?string $notes,
                array $lineItems,
                array $tagIds
            ): bool {
                return $userId === 10
                    && $storeId === 20
                    && $customerName === null
                    && $customerContact === null
                    && $paymentStatus === 'pending'
                    && $slot === null
                    && count($lineItems) === 1
                    && $tagIds === [];
            })
            ->andReturn($createdOrder);

        $messages->shouldReceive('orderPlacedSnapshot')
            ->once()
            ->withArgs(fn (...$args): bool => count($args) === 14
                && $args[0] === 'Joao'
                && $args[1] === '351911928481'
                && $args[2] === null
                && count($args[3]) === 1
                && $args[4] === []
                && $args[6] === 'Loja'
                && $args[12] === null
                && $args[13] === null)
            ->andReturn("Nome: Joao\nTel: 351911928481\nData/Hora: 15/01/2026 12:30\nPedido:\n2x Coxinha");

        $queueItem = new WhatsAppQueueItem(['id' => 555]);
        $queueItem->id = 555;

        $queue->shouldReceive('enqueue')
            ->once()
            ->with(Mockery::on(function (array $payload): bool {
                return ($payload['phone'] ?? null) === '+351123456789'
                    && ($payload['type'] ?? null) === \App\Models\WhatsAppQueueItem::TYPE_ORDER_PLACED;
            }))
            ->andReturn($queueItem);

        $service->createForUser($user, [
            'store_id' => 20,
            'pickup_date' => null,
            'pickup_time' => null,
            'items' => [
                [
                    'product_id' => 30,
                    'quantity' => 2,
                ],
            ],
        ]);

        Queue::assertPushed(SendOrderPlacedWhatsAppJob::class, fn (SendOrderPlacedWhatsAppJob $job) => $job->queueItemId === 555);
    }

    public function test_it_passes_tag_ids_to_repository_when_creating_order(): void
    {
        Queue::fake();

        $repository = Mockery::mock(OrderRepository::class);
        $products = Mockery::mock(ProductRepository::class);
        $settings = Mockery::mock(SettingService::class);
        $stores = Mockery::mock(StoreService::class);
        $flavors = Mockery::mock(AdminFlavorService::class);
        $messages = Mockery::mock(WhatsAppMessageFormatter::class);
        $queue = Mockery::mock(WhatsAppQueueService::class);
        $slotCapacities = Mockery::mock(PlanningSlotCapacityService::class);

        $service = Mockery::mock(OrderService::class, [
            $repository,
            $products,
            $flavors,
            $slotCapacities,
            Mockery::mock(PreparationCapacityService::class),
            $settings,
            $stores,
            $messages,
            $queue,
            Mockery::mock(CustomerDirectoryService::class),
        ])->makePartial();

        $service->shouldReceive('orderSettings')->andReturn([
            'start_time' => '12:00',
            'end_time' => '20:00',
            'minimum_minutes' => 30,
            'cancel_minutes' => 60,
            'timezone' => 'UTC',
            'scheduling_window_days' => 15,
        ]);

        $user = new \App\Models\User;
        $user->id = 10;
        $user->role = 'atendimento';
        $user->name = 'Joao';
        $user->email = 'joao@example.com';
        $user->phone = null;
        $store = new \App\Models\Store(['id' => 20, 'name' => 'Loja', 'accepts_orders' => true]);
        $product = new \App\Models\Product(['id' => 30, 'name' => 'Coxinha', 'price' => 2.50]);
        $product->setRelation('allowedFlavors', new \Illuminate\Database\Eloquent\Collection);

        $stores->shouldReceive('findById')->once()->with(20)->andReturn($store);
        $stores->shouldNotReceive('validateScheduledPickup');
        $products->shouldReceive('findActiveForOrder')
            ->once()
            ->andReturn(new \Illuminate\Database\Eloquent\Collection([30 => $product]));
        $products->shouldReceive('findActiveVariantsForOrder')
            ->once()
            ->andReturn(new \Illuminate\Database\Eloquent\Collection);

        $createdOrder = Mockery::mock(Order::class)->makePartial();
        $createdOrder->id = 100;
        $createdOrder->shouldReceive('update')->once()->with(['paid_amount' => 0.0])->andReturnTrue();
        $createdOrder->shouldReceive('fresh')->once()->andReturnSelf();

        $repository->shouldReceive('createWithItems')
            ->once()
            ->withArgs(function (
                ?int $userId,
                int $storeId,
                ?string $customerName,
                ?string $customerContact,
                ?string $paymentStatus,
                ?string $slot,
                ?\Carbon\CarbonInterface $scheduledAtUtc,
                ?string $pickupDate,
                ?string $pickupTime,
                ?string $notes,
                array $lineItems,
                array $tagIds
            ): bool {
                return $userId === 10
                    && $storeId === 20
                    && $customerName === null
                    && $customerContact === null
                    && $paymentStatus === 'pending'
                    && $slot === null
                    && count($lineItems) === 1
                    && $tagIds === [3, 7];
            })
            ->andReturn($createdOrder);

        $service->createForUser($user, [
            'store_id' => 20,
            'pickup_date' => null,
            'pickup_time' => null,
            'tag_ids' => [3, '7', 7],
            'items' => [
                [
                    'product_id' => 30,
                    'quantity' => 1,
                ],
            ],
        ]);
    }
}
