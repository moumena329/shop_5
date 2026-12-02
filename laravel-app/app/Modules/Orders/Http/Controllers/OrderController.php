<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Http\Requests\StoreOrderRequest;
use App\Modules\Orders\Http\Requests\UpdateOrderStatusRequest;
use App\Modules\Orders\Http\Resources\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders)
    {
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'status' => ['nullable', 'string', 'in:'.implode(',', array_column(OrderStatus::cases(), 'value'))],
        ]);
        $user = $request->user();

        $query = Order::query()
            ->when($user->role !== 'admin', fn ($q) => $q->where('user_id', $user->id))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id');

        if (config('perf.eager_loading')) {
            $query->with('items');
        }

        $orders = $query->paginate($data['per_page'] ?? 15)->withQueryString();

        return OrderResource::collection($orders);
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        $order = $this->orders->create($request->user()->id, $request->validated('items'));

        return OrderResource::make($order)->response()->setStatusCode(201)
            ->header('Location', url("/api/v1/orders/{$order->id}"));
    }

    public function show(Order $order): OrderResource
    {
        Gate::authorize('view', $order);

        return OrderResource::make($order->load('items'));
    }

    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): OrderResource
    {
        Gate::authorize('updateStatus', $order);

        $updated = $this->orders->updateStatus($order, OrderStatus::from($request->validated('status')));

        return OrderResource::make($updated);
    }
}
