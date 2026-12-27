<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\OrderAvailabilityDatesRequest;
use App\Http\Requests\OrderAvailabilityHoursRequest;
use App\Http\Requests\OrderAvailabilityMinutesRequest;
use App\Http\Requests\OrderAvailabilitySlotsRequest;
use App\Http\Requests\OrderStoreRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\OrderTagResource;
use App\Models\Order;
use App\Services\AdminOrderTagService;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orders,
        protected AdminOrderTagService $orderTags,
    ) {}

    public function settings()
    {
        $settings = $this->orders->orderSettings();
        $settings['status_labels'] = $this->orders->statusLabels();
        $settings['slot_labels'] = $this->orders->slotLabels();
        $user = request()->user();
        $settings['active_tags'] = [];
        $settings['available_tags'] = [];

        if ($user?->isStaff()) {
            $settings['active_tags'] = OrderTagResource::collection(
                $this->orderTags->options(true)
            )->resolve();
            $settings['available_tags'] = OrderTagResource::collection(
                $this->orderTags->options()
            )->resolve();
        }

        return response()->json([
            'data' => $settings,
        ]);
    }

    public function availabilityDates(OrderAvailabilityDatesRequest $request)
    {
        return response()->json([
            'data' => $this->orders->availabilityDates($request->validated()),
        ]);
    }

    public function availabilityHours(OrderAvailabilityHoursRequest $request)
    {
        return response()->json([
            'data' => $this->orders->availabilityHours($request->validated()),
        ]);
    }

    public function availabilityMinutes(OrderAvailabilityMinutesRequest $request)
    {
        return response()->json([
            'data' => $this->orders->availabilityMinutes($request->validated()),
        ]);
    }

    public function availabilitySlots(OrderAvailabilitySlotsRequest $request)
    {
        return response()->json([
            'data' => $this->orders->availabilitySlots($request->validated()),
        ]);
    }

    public function fryingAvailability(Request $request)
    {
        Gate::authorize('orders.create');
        $data = $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'allow_schedule_exception' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
        ]);
        if (isset($data['order_id']) && ! $request->user()->isStaff()) {
            abort(403);
        }
        if (! $request->user()->isStaff()) {
            $data['allow_schedule_exception'] = false;
        }

        return response()->json(['data' => $this->orders->fryingAvailability($data)]);
    }

    public function index(Request $request)
    {
        $orders = $this->orders->listForUser($request->user()->id);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);

        return new OrderResource($this->orders->findForUser($order));
    }

    public function store(OrderStoreRequest $request)
    {
        Gate::authorize('orders.create');

        $order = $this->orders->createForUser($request->user(), $request->validated());

        return new OrderResource($order);
    }

    public function cancel(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);

        return new OrderResource($this->orders->cancelForUser($order));
    }

    protected function authorizeOrder(Request $request, Order $order): void
    {
        if ($order->parent_order_id !== null) {
            abort(404);
        }

        if ($order->user_id !== $request->user()->id) {
            abort(403);
        }
    }
}
