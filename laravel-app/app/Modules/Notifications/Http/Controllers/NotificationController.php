<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);

        $page = UserNotification::where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 15, ['id', 'type', 'message', 'payload', 'created_at']);

        return response()->json($page);
    }
}
