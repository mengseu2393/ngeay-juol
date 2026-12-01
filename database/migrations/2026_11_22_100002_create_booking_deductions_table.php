<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One itemised "we kept $X because Y" row against a booking. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('landlord_id')->constrained('users')->restrictOnDelete(); // DENORMALIZED for scoping
            $table->string('reason');
            $table->decimal('amount', 12, 2); // in the booking's currency
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('landlord_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_deductions');
    }
};
