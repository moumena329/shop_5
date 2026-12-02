<?php

namespace App\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ReadAfterWrite
{
    public function handle(Request $request, Closure $next): Response
    {
        $ttl = config('perf.read_after_write_seconds');
        $pinned = false;

        if ($ttl > 0 && ($id = $this->subject($request)) && Cache::has($this->key($id))) {
            DB::connection()->recordsHaveBeenModified();
            $pinned = true;
        }

        $response = $next($request);

        if ($ttl > 0 && ! $request->isMethodSafe() && $response->getStatusCode() < 400) {
            $id = $this->subject($request) ?? (auth('api')->hasUser() ? auth('api')->id() : null);
            if ($id) {
                Cache::put($this->key($id), 1, $ttl);
            }
        }

        if (config('perf.debug_headers')) {
            $replicaOn = config('database.connections.pgsql.read.host.0') !== config('database.connections.pgsql.write.host.0');
            $response->headers->set('X-Read-From', ($replicaOn && ! $pinned) ? 'replica' : 'primary');
        }

        return $response;
    }

    private function subject(Request $request): ?string
    {
        if (! $request->bearerToken()) {
            return null;
        }
        try {
            return (string) auth('api')->payload()->get('sub');
        } catch (Throwable) {
            return null;
        }
    }

    private function key(string|int $id): string
    {
        return "rw:pin:{$id}";
    }
}
