<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking money: a refundable deposit a future tenant pays to hold a room BEFORE
 * any rental exists. It therefore cannot live on `rentals.security_deposit`.
 * When the tenant moves in it is linked to the rental and shows on the first
 * invoice; it is settled (refunded minus itemised deductions) at the end.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete(); // DENORMALIZED for scoping
            $table->foreignId('property_id')->constrained()->cascadeOnDelete(); // DENORMALIZED for scoping
            $table->foreignId('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rental_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('applied_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();

            $table->string('guest_name');
            $table->string('guest_phone', 50)->nullable();
            $table->string('note', 500)->nullable();

            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('USD');
            $table->decimal('amount_usd', 12, 2)->default(0);
            $table->decimal('amount_khr', 12, 0)->default(0);
            $table->decimal('exchange_rate', 12, 4)->nullable(); // saved at booking time

            $table->date('paid_at');
            $table->date('expires_at')->nullable();

            $table->unsignedTinyInteger('status')->default(1); // BookingStatus: Held=1, MovedIn=2, Cancelled=3, Settled=4
            $table->decimal('refund_amount', 12, 2)->nullable();
            $table->date('closed_at')->nullable();

            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('landlord_id');
            $table->index(['unit_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
