<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_settings', function (Blueprint $table) {
            // /m2 switch: on = Home reminds which rooms of this property still need this month's invoice.
            // On for every property, existing ones included (owner, 2026-12-01).
            $table->boolean('invoice_reminder_enabled')->default(true)->after('booking_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('property_settings', function (Blueprint $table) {
            $table->dropColumn('invoice_reminder_enabled');
        });
    }
};
