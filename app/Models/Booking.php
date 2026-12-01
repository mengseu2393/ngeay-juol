<?php

namespace App\Models;

use App\Enums\BookingStatus;
use App\Models\Concerns\BelongsToLandlord;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money paid to hold a room before the tenant moves in; refundable, less
 * itemised deductions. See the create_bookings_table migration.
 */
class Booking extends Model
{
    use BelongsToLandlord;

    protected $fillable = [
        'landlord_id', 'property_id', 'unit_id', 'rental_id', 'applied_invoice_id',
        'guest_name', 'guest_phone', 'note',
        'amount', 'currency', 'amount_usd', 'amount_khr', 'exchange_rate',
        'paid_at', 'expires_at', 'status', 'refund_amount', 'closed_at', 'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'amount_usd' => 'decimal:2',
            'amount_khr' => 'decimal:0',
            'exchange_rate' => 'decimal:4',
            'refund_amount' => 'decimal:2',
            'paid_at' => 'date',
            'expires_at' => 'date',
            'closed_at' => 'date',
            'status' => BookingStatus::class,
        ];
    }

    protected static function booted(): void
    {
        // Denormalized scoping columns follow the room.
        static::saving(function (Booking $booking) {
            if ($booking->unit_id && (empty($booking->property_id) || $booking->isDirty('unit_id'))) {
                $booking->property_id = Unit::withoutGlobalScopes()->whereKey($booking->unit_id)->value('property_id');
            }
        });
    }

    // --- Relationships ---

    public function resolveLandlordId(): ?int
    {
        return Unit::withoutGlobalScopes()->whereKey($this->unit_id)->value('landlord_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }

    public function appliedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'applied_invoice_id');
    }

    public function deductions(): HasMany
    {
        return $this->hasMany(BookingDeduction::class);
    }

    // --- Money ---

    public function deductionsTotal(): float
    {
        return round((float) $this->deductions()->sum('amount'), Money::decimals($this->currency));
    }

    /** What the tenant gets back: the money held minus every deduction (never below zero). */
    public function refundDue(): float
    {
        return round(max(0.0, (float) $this->amount - $this->deductionsTotal()), Money::decimals($this->currency));
    }

    public function format(float|string $value): string
    {
        return Money::format($value, $this->currency);
    }

    public function isExpired(): bool
    {
        return $this->status === BookingStatus::Held && $this->expires_at && $this->expires_at->isPast() && ! $this->expires_at->isToday();
    }
}
