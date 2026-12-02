<?php

namespace App\Shared\Http\Controllers;

use App\Shared\Contracts\BroadcastChannelRegistrar;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class BroadcastAuthController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $data = $request->validate([
            'channel_name' => ['required', 'string', 'max:120'],
            'socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/'],
        ]);

        if (! str_starts_with($data['channel_name'], 'private-')) {
            throw new AccessDeniedHttpException('الاشتراك متاح للقنوات الخاصة المصرح بها فقط.');
        }

        $driver = (string) config('broadcasting.default', 'reverb');
        $broadcaster = Broadcast::driver(in_array($driver, ['null', 'log', ''], true) ? 'reverb' : $driver);

        if (method_exists($broadcaster, 'getChannels') && $broadcaster->getChannels()->isEmpty()) {
            foreach (app()->tagged('broadcast.channels') as $registrar) {
                $registrar->register($broadcaster);
            }
        }

        $request->setUserResolver(fn () => auth('api')->user());
        $result = $broadcaster->auth($request);

        if ($result instanceof Response) {
            return $result;
        }

        if (is_string($result)) {
            return response($result, 200, ['Content-Type' => 'application/json']);
        }

        return response()->json($result);
    }
}
