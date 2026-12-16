<?php

namespace Modules\Accounting\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Booking\Models\Booking;

class TreasuryEntry extends Model
{
    use HasUlids;

    protected $fillable = [
        'type', 'description', 'amount', 'date',
        'reference_no', 'beneficiary', 'account_id',
        'source', 'booking_id', 'created_by',
        'reversal_of_id', 'reversed_at', 'journal_entry_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'date' => 'date',
        'type' => TreasuryType::class,
        'reversed_at' => 'datetime',
    ];

    /** @var list<string> */
    protected $appends = ['source_label'];

    /**
     * Arabic label for the row's source, so screens never show raw values such as "auto_booking".
     *
     * @return Attribute<string, never>
     */
    protected function sourceLabel(): Attribute
    {
        return Attribute::get(fn (): string => JournalSource::tryFrom((string) $this->source)?->label() ?? (string) $this->source);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Human-readable voucher number: RCV- for receipts (inflows), PAY- for payments (outflows).
     */
    public function voucherNumber(): string
    {
        $prefix = $this->type === TreasuryType::In ? 'RCV' : 'PAY';

        return $prefix.'-'.$this->date->format('Ymd').'-'.strtoupper(substr($this->id, -5));
    }

    /** The 1010 journal entry this treasury row mirrors. */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** The entry this one reverses, if any. */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }
}
