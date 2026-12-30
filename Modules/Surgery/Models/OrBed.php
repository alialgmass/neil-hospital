<?php

namespace Modules\Surgery\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Surgery\States\InProgressState;
use Modules\Surgery\States\PrepState;
use Modules\Surgery\States\ScheduledState;

class OrBed extends Model
{
    protected $table = 'or_beds';

    protected $fillable = ['room_id', 'bed_number', 'status'];

    public function room(): BelongsTo
    {
        return $this->belongsTo(OrRoom::class, 'room_id');
    }

    /** Beds no open case is on. */
    public function scopeFree(Builder $query): Builder
    {
        return $query->whereDoesntHave('surgery', fn (Builder $surgery) => $surgery
            ->whereHas('booking')
            ->whereIn('status', [ScheduledState::$name, PrepState::$name, InProgressState::$name]));
    }

    public function surgery(): HasOne
    {
        return $this->hasOne(Surgery::class, 'or_bed_id');
    }
}
