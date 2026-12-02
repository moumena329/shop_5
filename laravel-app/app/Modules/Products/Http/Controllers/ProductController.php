<?php

namespace App\Modules\Products\Http\Controllers;

use App\Modules\Products\Http\Requests\StoreProductRequest;
use App\Modules\Products\Http\Requests\UpdateProductRequest;
use App\Modules\Products\Http\Resources\ProductResource;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\ProductCache;
use App\Shared\Contracts\WarehouseGateway;
use App\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProductController extends Controller
{
    public function __construct(
        private readonly WarehouseGateway $warehouse,
        private readonly ProductCache $cache,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        [$payload, $hit] = $this->cache->list(
            $data['category'] ?? null,
            (int) ($data['per_page'] ?? 15),
            (int) ($data['page'] ?? 1),
            $request->only(['category', 'per_page']),
        );

        return response()->json($payload)->header('X-Cache', $hit ? 'HIT' : 'MISS');
    }

    public function show(int $product): JsonResponse
    {
        [$data, $hit] = $this->cache->detail($product);

        try {
            $data['stock'] = ['available' => $this->warehouse->getStock($product), 'status' => 'ok'];
        } catch (ApiException $e) {
            $data['stock'] = ['available' => null, 'status' => 'unavailable', 'message' => $e->getMessage()];
        }

        return response()->json(['data' => $data])->header('X-Cache', $hit ? 'HIT' : 'MISS');
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $data = $request->validated();
        $path = $request->file('image')?->store('products', 'public');

        try {
            $product = DB::transaction(function () use ($data, $path) {
                $product = Product::create([
                    'name' => $data['name'],
                    'description' => $data['description'] ?? null,
                    'price' => $data['price'],
                    'category' => $data['category'],
                    'image_path' => $path,
                ]);
                $this->warehouse->setStock($product->id, (int) ($data['initial_stock'] ?? 0));

                return $product;
            });
        } catch (Throwable $e) {
            if ($path) {
                Storage::disk('public')->delete($path);
            }
            throw $e;
        }

        return ProductResource::make($product)->response()->setStatusCode(201)
            ->header('Location', url("/api/v1/products/{$product->id}"));
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $product->update($request->validated());

        return response()->json(['data' => ProductResource::make($product)->resolve()]);
    }

    public function updateStock(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:1000000']]);
        $this->warehouse->setStock($product->id, $data['quantity']);

        return response()->json(['data' => ['product_id' => $product->id, 'available' => $data['quantity']]]);
    }
}
