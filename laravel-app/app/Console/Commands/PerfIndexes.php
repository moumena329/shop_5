<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PerfIndexes extends Command
{
    protected $signature = 'perf:indexes {action : create or drop}';

    protected $description = 'Create or drop the performance indexes found with EXPLAIN';

    private const INDEXES = [
        'idx_orders_user_id_id' => 'orders (user_id, id DESC)',
        'idx_orders_status_id' => 'orders (status, id DESC)',
        'idx_order_items_order_id' => 'order_items (order_id)',
        'idx_order_items_product_id' => 'order_items (product_id)',
        'idx_products_category_id' => 'products (category, id)',
    ];

    public function handle(): int
    {
        $action = $this->argument('action');
        if (! in_array($action, ['create', 'drop'], true)) {
            $this->error('action must be create or drop');

            return self::INVALID;
        }

        foreach (self::INDEXES as $name => $definition) {
            DB::statement($action === 'create'
                ? "CREATE INDEX IF NOT EXISTS {$name} ON {$definition}"
                : "DROP INDEX IF EXISTS {$name}");
            $this->line(($action === 'create' ? 'created ' : 'dropped ').$name);
        }

        foreach (['orders', 'order_items', 'products'] as $table) {
            DB::statement("ANALYZE {$table}");
        }

        return self::SUCCESS;
    }
}
