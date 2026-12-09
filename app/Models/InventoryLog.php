<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryLog extends Model
{
    protected $fillable = [
        'delivery_zone_id',
        'product_id',
        'product_variant_id',
        'action',
        'quantity',
        'previous_stock',
        'new_stock',
        'reference_type',
        'reference_id',
        'performed_by',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'previous_stock' => 'integer',
            'new_stock' => 'integer',
        ];
    }
}
