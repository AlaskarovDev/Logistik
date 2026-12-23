<?php

namespace App\Models\Wms;

use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pick lists of several trips walked in one round. */
class Wave extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function pickLists(): HasMany
    {
        return $this->hasMany(PickList::class)->orderBy('id');
    }
}
