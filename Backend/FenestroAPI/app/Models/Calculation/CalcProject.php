<?php

namespace App\Models\Calculation;

use App\Models\OrderManagement\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A calculation project: its months and carry-forward never mix with another project's.
 * Since 2026-12-02 a project is started from an Analytics project (a Customer & Orders record, order_id, unique);
 * projects created before that keep working unlinked until they are linked by hand.
 */
class CalcProject extends Model
{
    protected $table = 'calc_projects';

    protected $fillable = ['name', 'reference', 'start_month', 'notes', 'created_by'];

    public function months(): HasMany
    {
        return $this->hasMany(CalcMonth::class, 'project_id')->orderBy('month');
    }

    /** The Analytics project (Customer & Orders record) this calculation belongs to; null for an unlinked older project. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** Name shown everywhere: the linked project's current name, else the stored name. */
    public function displayName(): string
    {
        return $this->order ? (string) $this->order->project : (string) $this->name;
    }
}
