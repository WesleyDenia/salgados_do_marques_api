<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PreparationCapacityUpdateRequest;
use App\Http\Requests\Admin\PreparationSlotProductTimeStoreRequest;
use App\Http\Requests\Admin\PreparationSlotStoreRequest;
use App\Models\OperationalPreparationSlot;
use App\Models\ProductPreparationSetting;
use App\Models\Store;
use App\Services\PreparationCapacityService;
use App\Services\FryingAdvanceLimitService;
use Illuminate\Http\Request;

class AdminPreparationCapacityController extends Controller
{
    public function __construct(protected PreparationCapacityService $service, protected FryingAdvanceLimitService $limit) {}

    public function show(Request $request)
    {
        $request->validate(['store_id' => ['nullable', 'integer', 'exists:stores,id']]);

        return response()->json([
            'data' => $this->service->getAdminPayload($request->integer('store_id') ?: null),
        ]);
    }

    public function update(PreparationCapacityUpdateRequest $request)
    {
        return response()->json([
            'data' => $this->limit->guardConfiguration(Store::query()->pluck('id')->all(), fn () => $this->service->updateAdminPayload($request->validated()), $request->boolean('allow_frying_limit_exception')),
        ]);
    }

    public function storeSlot(PreparationSlotStoreRequest $request)
    {
        $data = $request->validated();
        $slot = $this->limit->guardConfiguration([(int) $data['store_id']], fn () => $this->service->createSlot(
            (int) $data['store_id'],
            (string) $data['name'],
            isset($data['clone_from_slot_id']) ? (int) $data['clone_from_slot_id'] : null,
            array_key_exists('heating_minutes', $data) ? (int) ceil(((float) $data['heating_minutes']) * 60) : null,
        ), (bool) ($data['allow_frying_limit_exception'] ?? false));

        return response()->json([
            'data' => [
                'id' => $slot->id,
                'store_id' => $slot->store_id,
                'name' => $slot->name,
                'heating_time_seconds' => $slot->heating_time_seconds,
            ],
        ], 201);
    }

    public function storeProductTime(PreparationSlotProductTimeStoreRequest $request)
    {
        $data = $request->validated();
        $slot = OperationalPreparationSlot::query()
            ->whereKey((int) $data['operational_preparation_slot_id'])
            ->where('store_id', (int) $data['store_id'])
            ->firstOrFail();
        $setting = $this->limit->guardConfiguration([(int) $data['store_id']], fn () => $this->service->saveProductTime(
            $slot,
            (int) $data['product_id'],
            (int) $data['batch_size'],
            (int) ceil(((float) $data['preparation_minutes']) * 60),
        ), (bool) ($data['allow_frying_limit_exception'] ?? false));

        return response()->json([
            'data' => [
                'id' => $setting->id,
                'operational_preparation_slot_id' => $setting->operational_preparation_slot_id,
                'product_id' => $setting->product_id,
                'batch_size' => $setting->batch_size,
                'preparation_time_seconds' => $setting->preparation_time_seconds,
            ],
        ], 201);
    }

    public function updateSlot(PreparationSlotStoreRequest $request, OperationalPreparationSlot $slot)
    {
        $data = $request->validated();
        abort_unless($slot->store_id === (int) $data['store_id'], 404);

        $this->limit->guardConfiguration([(int) $data['store_id']], fn () => $slot->update([
            'name' => trim((string) $data['name']),
            'heating_time_seconds' => array_key_exists('heating_minutes', $data)
                ? (int) ceil(((float) $data['heating_minutes']) * 60)
                : (int) $slot->heating_time_seconds,
        ]), (bool) ($data['allow_frying_limit_exception'] ?? false));

        return response()->json([
            'data' => [
                'id' => $slot->id,
                'store_id' => $slot->store_id,
                'name' => $slot->name,
                'heating_time_seconds' => $slot->heating_time_seconds,
            ],
        ]);
    }

    public function destroySlot(Request $request, OperationalPreparationSlot $slot)
    {
        $request->validate(['store_id' => ['required', 'integer', 'exists:stores,id'], 'allow_frying_limit_exception' => ['sometimes', 'boolean']]);
        abort_unless($slot->store_id === $request->integer('store_id'), 404);

        $this->limit->guardConfiguration([$request->integer('store_id')], fn () => $slot->delete(), $request->boolean('allow_frying_limit_exception'));

        return response()->noContent();
    }

    public function updateProductTime(
        PreparationSlotProductTimeStoreRequest $request,
        ProductPreparationSetting $setting,
    ) {
        $data = $request->validated();
        $slot = OperationalPreparationSlot::query()
            ->whereKey($setting->operational_preparation_slot_id)
            ->where('store_id', (int) $data['store_id'])
            ->firstOrFail();

        abort_unless(
            $setting->product_id === (int) $data['product_id']
                && $setting->operational_preparation_slot_id === $slot->id,
            404,
        );

        $this->limit->guardConfiguration([(int) $data['store_id']], fn () => $setting->update([
            'batch_size' => (int) $data['batch_size'],
            'preparation_time_seconds' => (int) ceil(((float) $data['preparation_minutes']) * 60),
        ]), (bool) ($data['allow_frying_limit_exception'] ?? false));

        return response()->json(['data' => $this->productTimePayload($setting)]);
    }

    public function destroyProductTime(Request $request, ProductPreparationSetting $setting)
    {
        $request->validate(['store_id' => ['required', 'integer', 'exists:stores,id'], 'allow_frying_limit_exception' => ['sometimes', 'boolean']]);
        $belongsToStore = OperationalPreparationSlot::query()
            ->whereKey($setting->operational_preparation_slot_id)
            ->where('store_id', $request->integer('store_id'))
            ->exists();
        abort_unless($belongsToStore, 404);

        $this->limit->guardConfiguration([$request->integer('store_id')], fn () => $setting->delete(), $request->boolean('allow_frying_limit_exception'));

        return response()->noContent();
    }

    private function productTimePayload(ProductPreparationSetting $setting): array
    {
        return [
            'id' => $setting->id,
            'operational_preparation_slot_id' => $setting->operational_preparation_slot_id,
            'product_id' => $setting->product_id,
            'batch_size' => $setting->batch_size,
            'preparation_time_seconds' => $setting->preparation_time_seconds,
        ];
    }
}
