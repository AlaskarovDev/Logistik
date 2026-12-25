<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Days a driver does not work (leave, sickness), both ends included. */
class DriverAbsence extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date_from' => 'date', 'date_to' => 'date'];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    /** "Məzuniyyət, 01.02–05.02" */
    public function describe(): string
    {
        return ($this->label ?: __('işdə deyil')).', '.$this->date_from->format('d.m').'–'.$this->date_to->format('d.m');
    }
}
