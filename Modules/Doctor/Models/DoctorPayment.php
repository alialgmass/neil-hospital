<?php

namespace Modules\Doctor\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Accounting\Models\TreasuryEntry;

class DoctorPayment extends Model
{
    use HasUlids, SoftDeletes;

    protected $table = 'dr_payments';

    protected $fillable = [
        'doctor_id', 'amount', 'period_from', 'period_to',
        'paid_at', 'method', 'notes', 'created_by', 'request_id', 'cancelled_by',
        'treasury_entry_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'period_from' => 'date',
        'period_to' => 'date',
        'paid_at' => 'date',
    ];

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The treasury payment voucher this payout came from, if any.
     */
    public function treasuryEntry(): BelongsTo
    {
        return $this->belongsTo(TreasuryEntry::class);
    }

    /**
     * A payout taken from a treasury voucher is undone only from the treasury.
     */
    public function isFromTreasuryVoucher(): bool
    {
        return $this->treasury_entry_id !== null;
    }
}
