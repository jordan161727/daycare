<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One meal or snack on one day: what is on the menu, and whether it went out. */
class KitchenMeal extends Model
{
    public const SLOTS = [
        'breakfast' => 'Breakfast',
        'am_snack' => 'Morning snack',
        'lunch' => 'Lunch',
        'pm_snack' => 'Afternoon snack',
    ];

    protected $fillable = ['served_on', 'slot', 'menu', 'served_at', 'served_by'];

    protected $casts = ['served_on' => 'date:Y-m-d', 'served_at' => 'datetime'];

    public function server(): BelongsTo
    {
        return $this->belongsTo(User::class, 'served_by');
    }
}
