<?php

namespace App\Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

class UserNotification extends Model
{
    protected $table = 'user_notifications';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
