<?php

namespace App\Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2'];
    }
}
