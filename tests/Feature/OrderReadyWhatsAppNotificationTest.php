<?php

namespace Tests\Feature;

use App\Jobs\SendOrderReadyWhatsAppJob;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppQueueItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderReadyWhatsAppNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'Europe/Lisbon'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_schedules_the_ready_message_for_the_pickup_time_when_the_order_is_ready_early(): void
    {
        Queue::fake();
        $store = $this->storeWithReadyMessage();
        $scheduledAt = now('Europe/Lisbon')->addHour();
        $order = $this->acceptedOrder($store, $scheduledAt);

        Sanctum::actingAs(User::factory()->create(['role' => 'operacional']));

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        $queueItem = WhatsAppQueueItem::query()->where('type', WhatsAppQueueItem::TYPE_ORDER_READY)->firstOrFail();

        $this->assertSame($order->id, $queueItem->entity_id);
        $this->assertSame('+351912345678', $queueItem->phone);
        $this->assertSame('A sua encomenda está pronta para levantamento.', $queueItem->message);
        $this->assertSame($scheduledAt->copy()->utc()->toIso8601String(), $queueItem->payload['delivery_at']);
        Queue::assertPushed(SendOrderReadyWhatsAppJob::class, function (SendOrderReadyWhatsAppJob $job) use ($queueItem, $scheduledAt): bool {
            return $job->queueItemId === $queueItem->id
                && $job->delay instanceof \DateTimeInterface
                && Carbon::instance($job->delay)->equalTo($scheduledAt->copy()->utc());
        });
    }

    public function test_it_sends_the_ready_message_immediately_at_or_after_the_pickup_time(): void
    {
        Queue::fake();
        $store = $this->storeWithReadyMessage();
        $order = $this->acceptedOrder($store, now('Europe/Lisbon'));

        Sanctum::actingAs(User::factory()->create(['role' => 'operacional']));

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'ready'])
            ->assertOk();

        $queueItem = WhatsAppQueueItem::query()->where('type', WhatsAppQueueItem::TYPE_ORDER_READY)->firstOrFail();

        $this->assertNull($queueItem->payload);
        Queue::assertPushed(SendOrderReadyWhatsAppJob::class, function (SendOrderReadyWhatsAppJob $job) use ($queueItem): bool {
            return $job->queueItemId === $queueItem->id && $job->delay === null;
        });
    }

    public function test_order_can_move_from_ready_to_preparing_and_then_done(): void
    {
        $store = $this->storeWithReadyMessage();
        $order = $this->acceptedOrder($store, now('Europe/Lisbon')->addHour());
        $order->update(['status' => 'ready']);
        Sanctum::actingAs(User::factory()->create(['role' => 'operacional']));

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('data.status', 'preparing');

        $this->assertDatabaseHas('order_histories', [
            'order_id' => $order->id,
            'action' => 'status_changed',
        ]);

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'done'])
            ->assertOk()
            ->assertJsonPath('data.status', 'done');
    }

    protected function storeWithReadyMessage(): Store
    {
        return Store::create([
            'name' => 'Loja Pronta',
            'address' => 'Rua 1',
            'city' => 'Lisboa',
            'latitude' => 38.7169,
            'longitude' => -9.1399,
            'type' => 'principal',
            'is_active' => true,
            'accepts_orders' => true,
            'ready_order_message' => 'A sua encomenda está pronta para levantamento.',
        ]);
    }

    protected function acceptedOrder(Store $store, Carbon $scheduledAt): Order
    {
        return Order::create([
            'store_id' => $store->id,
            'status' => 'accepted',
            'customer_name' => 'Maria Silva',
            'customer_contact' => '912345678',
            'scheduled_at' => $scheduledAt->copy()->utc(),
            'total' => 12.50,
        ]);
    }
}
