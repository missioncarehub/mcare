<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_site_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('public_site_settings', 'soa_show_trainee_id')) {
                $table->boolean('soa_show_trainee_id')->default(false)->after('tor_title');
            }
            if (! Schema::hasColumn('public_site_settings', 'soa_show_signatories')) {
                $table->boolean('soa_show_signatories')->default(false)->after('soa_show_trainee_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('public_site_settings', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['soa_show_trainee_id', 'soa_show_signatories'],
                static fn (string $col): bool => Schema::hasColumn('public_site_settings', $col)
            ));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
