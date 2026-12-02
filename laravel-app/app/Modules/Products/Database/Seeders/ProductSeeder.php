<?php

namespace App\Modules\Products\Database\Seeders;

use App\Modules\Products\Models\Product;
use App\Shared\Contracts\WarehouseGateway;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    public function run(WarehouseGateway $warehouse): void
    {
        if (Product::query()->exists()) {
            return;
        }

        $items = [
            ['Laptop 14"', 'Lightweight laptop', '899.00', 'electronics', 5],
            ['Wireless Mouse', 'Ergonomic mouse', '19.90', 'electronics', 50],
            ['Notebook A5', 'Hardcover notebook', '4.50', 'stationery', 200],
            ['Last Piece Lamp', 'قطعة واحدة فقط: لتجربة Race Condition', '25.00', 'home', 1],
        ];

        foreach ($items as [$name, $description, $price, $category, $stock]) {
            $product = Product::create(compact('name', 'description', 'price', 'category'));
            $warehouse->setStock($product->id, $stock);
        }
    }
}
