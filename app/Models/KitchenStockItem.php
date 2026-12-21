<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A food on the kitchen's stock list: how much, and whether it is running low. */
class KitchenStockItem extends Model
{
    protected $fillable = ['name', 'quantity', 'running_low', 'updated_by'];

    protected $casts = ['running_low' => 'boolean'];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
