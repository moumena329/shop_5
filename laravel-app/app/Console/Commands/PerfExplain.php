<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PerfExplain extends Command
{
    protected $signature = 'perf:explain {--user= : user id (default: customer1@example.com)}';

    protected $description = 'Print EXPLAIN ANALYZE plans of the main queries';

    public function handle(): int
    {
        $user = (int) ($this->option('user')
            ?: (DB::selectFromWriteConnection("SELECT id FROM users WHERE email = 'customer1@example.com'")[0]->id ?? 0));
        if ($user === 0) {
            $this->error('customer1 not found. Run: php artisan perf:seed --hot-users-only');

            return self::FAILURE;
        }
        $this->line("Orders of user id {$user}");
        $ids = collect(DB::selectFromWriteConnection(
            "SELECT id FROM orders WHERE user_id = {$user} ORDER BY id DESC LIMIT 15"
        ))->pluck('id')->implode(',') ?: '0';

        $queries = [
            '1) My orders (page of 15, newest first)' => "SELECT * FROM orders WHERE user_id = {$user} ORDER BY id DESC LIMIT 15",
            '2) My orders total count (pagination)' => "SELECT count(*) FROM orders WHERE user_id = {$user}",
            '3) Items of those 15 orders (the query N+1 repeats 15 times)' => "SELECT * FROM order_items WHERE order_id IN ({$ids})",
            '4) Admin: pending orders, newest first' => "SELECT * FROM orders WHERE status = 'pending' ORDER BY id DESC LIMIT 15",
            '5) Products by category' => "SELECT * FROM products WHERE category = 'electronics' ORDER BY id LIMIT 15",
        ];

        foreach ($queries as $title => $sql) {
            $this->newLine();
            $this->info($title);
            $this->line($sql);
            foreach (DB::selectFromWriteConnection('EXPLAIN (ANALYZE, BUFFERS) '.$sql) as $row) {
                $this->line('    '.array_values((array) $row)[0]);
            }
        }

        return self::SUCCESS;
    }
}
