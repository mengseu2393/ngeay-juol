<?php

use App\Enums\InvoiceStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoices no longer carry a due date, so nothing is ever "overdue".
 *
 * The column stays (old invoices keep the date they were issued with) but is
 * nullable, because new invoices leave it empty. Invoices already flagged
 * Overdue go back to the status their payments imply: Partial if something was
 * paid, otherwise Pending.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->date('due_date')->nullable()->change();
        });

        // InvoiceStatus: Pending=2, Partial=3, Overdue=5
        DB::table('invoices')
            ->where('payment_status', InvoiceStatus::Overdue->value)
            ->where('amount_paid', '>', 0)
            ->update(['payment_status' => InvoiceStatus::Partial->value]);

        DB::table('invoices')
            ->where('payment_status', InvoiceStatus::Overdue->value)
            ->update(['payment_status' => InvoiceStatus::Pending->value]);
    }

    public function down(): void
    {
        // Overdue statuses can't be rebuilt (no due dates any more); only restore NOT NULL.
        DB::table('invoices')->whereNull('due_date')->update(['due_date' => DB::raw('issue_date')]);

        Schema::table('invoices', function (Blueprint $table) {
            $table->date('due_date')->nullable(false)->change();
        });
    }
};
