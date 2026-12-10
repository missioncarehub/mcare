<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table): void {
            if (! Schema::hasColumn('payment_transactions', 'physical_invoice_number')) {
                $table->string('physical_invoice_number', 100)->nullable()->after('or_number');
                $table->index('physical_invoice_number');
            }
            if (! Schema::hasColumn('payment_transactions', 'physical_invoice_issued_at')) {
                $table->timestamp('physical_invoice_issued_at')->nullable()->after('physical_invoice_number');
            }
            if (! Schema::hasColumn('payment_transactions', 'physical_invoice_issued_by_id')) {
                $table->foreignId('physical_invoice_issued_by_id')
                    ->nullable()
                    ->after('physical_invoice_issued_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table): void {
            if (Schema::hasColumn('payment_transactions', 'physical_invoice_issued_by_id')) {
                $table->dropConstrainedForeignId('physical_invoice_issued_by_id');
            }
            if (Schema::hasColumn('payment_transactions', 'physical_invoice_number')) {
                $table->dropIndex(['physical_invoice_number']);
            }
            $columns = array_values(array_filter(
                ['physical_invoice_number', 'physical_invoice_issued_at'],
                static fn (string $col): bool => Schema::hasColumn('payment_transactions', $col)
            ));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
