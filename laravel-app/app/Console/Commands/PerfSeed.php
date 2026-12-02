<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PerfSeed extends Command
{
    protected $signature = 'perf:seed
        {--users=200 : generated customers}
        {--products=2000 : generated products}
        {--orders=100000 : generated orders (spread over all customers)}
        {--hot=1000 : minimum orders for customer1 and customer2}
        {--hot-users-only : only repair/top-up the two main customers, generate nothing else}';

    protected $description = 'Generate a large dataset for performance testing (adds rows; does not delete)';

    private const HOT_EMAILS = ['customer1@example.com', 'customer2@example.com'];

    public function handle(): int
    {
        $t = microtime(true);

        $this->info('Base accounts and products (db:seed)');
        $this->call('db:seed', ['--force' => true]);

        if (! $this->option('hot-users-only')) {
            $this->generateUsers((int) $this->option('users'));
            $this->generateProducts((int) $this->option('products'));
            $this->insertOrders((int) $this->option('orders'));
        }

        $this->topUpHotUsers((int) $this->option('hot'));

        if ((int) DB::selectFromWriteConnection('SELECT count(*) AS n FROM products')[0]->n === 0) {
            $this->error('No products found: cannot build order items.');

            return self::FAILURE;
        }

        $this->buildItemsAndTotals();

        foreach (['users', 'products', 'orders', 'order_items'] as $table) {
            DB::statement("ANALYZE {$table}");
        }

        $this->report();
        $this->info(sprintf('Done in %.1fs', microtime(true) - $t));

        return self::SUCCESS;
    }

    private function generateUsers(int $n): void
    {
        $this->info("Users: {$n}");
        DB::statement(
            "INSERT INTO users (name, email, password, role, created_at, updated_at)
             SELECT 'Perf User '||g, 'perf'||g||'@example.com', ?, 'customer', now(), now()
             FROM generate_series(1, CAST(? AS integer)) g
             ON CONFLICT (email) DO NOTHING",
            [Hash::make('Password123'), $n]
        );
    }

    private function generateProducts(int $n): void
    {
        $this->info("Products: {$n}");
        DB::statement(
            "INSERT INTO products (name, description, price, category, created_at, updated_at)
             SELECT 'Product '||g, 'Generated product '||g,
                    round((random()*990 + 10)::numeric, 2),
                    (ARRAY['electronics','home','books','toys','sports','garden','beauty','stationery'])[1 + (g % 8)],
                    now(), now()
             FROM generate_series(1, CAST(? AS integer)) g",
            [$n]
        );
    }

    private function insertOrders(int $count, ?int $userId = null): void
    {
        if ($count <= 0) {
            return;
        }
        $statuses = "(ARRAY['pending','confirmed','shipped','delivered','cancelled'])[1 + floor(random()*5)::int]";

        if ($userId !== null) {
            DB::statement(
                "INSERT INTO orders (user_id, status, total, reservation_id, created_at, updated_at)
                 SELECT CAST(? AS bigint), {$statuses}, 0, gen_random_uuid(),
                        now() - random() * interval '365 days', now()
                 FROM generate_series(1, CAST(? AS integer)) g",
                [$userId, $count]
            );

            return;
        }

        $this->info("Orders: {$count}");
        DB::statement(
            "WITH u AS (SELECT array_agg(id ORDER BY id) AS ids FROM users WHERE role = 'customer')
             INSERT INTO orders (user_id, status, total, reservation_id, created_at, updated_at)
             SELECT u.ids[1 + floor(random()*cardinality(u.ids))::int], {$statuses}, 0, gen_random_uuid(),
                    now() - random() * interval '365 days', now()
             FROM u CROSS JOIN generate_series(1, CAST(? AS integer)) g",
            [$count]
        );
    }

    private function topUpHotUsers(int $min): void
    {
        foreach (self::HOT_EMAILS as $email) {
            $row = DB::selectFromWriteConnection('SELECT id FROM users WHERE email = ?', [$email]);
            if (! $row) {
                $this->warn("User {$email} not found (run: php artisan db:seed)");

                continue;
            }
            $id = (int) $row[0]->id;
            $have = (int) DB::selectFromWriteConnection('SELECT count(*) AS n FROM orders WHERE user_id = ?', [$id])[0]->n;
            if ($have < $min) {
                $this->info(sprintf('%s: %d orders, adding %d', $email, $have, $min - $have));
                $this->insertOrders($min - $have, $id);
            }
        }
    }

    private function buildItemsAndTotals(): void
    {
        $p = DB::selectFromWriteConnection('SELECT min(id) AS min_id, count(*) AS cnt FROM products')[0];

        $this->info('Order items (1-4 per order)');
        DB::statement(
            "INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, created_at, updated_at)
             SELECT o.id, p.id, p.name, p.price, 1 + (o.id % 3), now(), now()
             FROM orders o
             CROSS JOIN LATERAL generate_series(1, 1 + (o.id % 4)) k
             JOIN products p ON p.id = CAST(? AS bigint) + ((o.id * 7 + k * 13) % CAST(? AS bigint))
             WHERE o.total = 0",
            [$p->min_id, $p->cnt]
        );

        DB::statement(
            'UPDATE orders o SET total = s.t
             FROM (SELECT order_id, sum(unit_price * quantity) AS t FROM order_items GROUP BY order_id) s
             WHERE o.id = s.order_id AND o.total = 0'
        );
    }

    private function report(): void
    {
        foreach (['users', 'products', 'orders', 'order_items'] as $table) {
            $n = DB::selectFromWriteConnection("SELECT count(*) AS n FROM {$table}")[0]->n;
            $this->line(sprintf('  %-12s %s rows', $table, number_format($n)));
        }
        foreach (self::HOT_EMAILS as $email) {
            $n = DB::selectFromWriteConnection(
                'SELECT count(*) AS n FROM orders o JOIN users u ON u.id = o.user_id WHERE u.email = ?', [$email]
            )[0]->n;
            $this->line(sprintf('  %-24s %s orders', $email, number_format($n)));
        }
    }
}
