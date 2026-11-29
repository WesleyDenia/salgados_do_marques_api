<?php

namespace Tests\Unit;

use App\Contracts\Notifications\WhatsAppClient;
use App\Jobs\SendOrderReadyWhatsAppJob;
use App\Models\WhatsAppQueueItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class SendOrderReadyWhatsAppJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_sends_the_configured_ready_message_to_the_customer(): void
    {
        $item = WhatsAppQueueItem::create([
            'type' => WhatsAppQueueItem::TYPE_ORDER_READY,
            'entity_type' => 'order',
            'entity_id' => 99,
            'recipient_name' => 'João Silva',
            'phone' => '+351912345678',
            'message' => 'A sua encomenda está pronta para levantamento.',
            'status' => WhatsAppQueueItem::STATUS_QUEUED,
            'queued_at' => now(),
        ]);

        $whatsAppClient = Mockery::mock(WhatsAppClient::class);
        $whatsAppClient->shouldReceive('sendMessage')
            ->once()
            ->with('+351912345678', 'A sua encomenda está pronta para levantamento.')
            ->andReturn(true);

        $this->app->instance(WhatsAppClient::class, $whatsAppClient);

        $this->app->call([new SendOrderReadyWhatsAppJob($item->id), 'handle']);

        $item->refresh();

        $this->assertSame(WhatsAppQueueItem::STATUS_SENT, $item->status);
        $this->assertNotNull($item->sent_at);
    }
}
