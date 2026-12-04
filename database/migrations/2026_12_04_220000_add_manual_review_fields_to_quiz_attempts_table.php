<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quiz_attempts')) {
            return;
        }

        Schema::table('quiz_attempts', function (Blueprint $table) {
            if (! Schema::hasColumn('quiz_attempts', 'graded_by_id')) {
                $table->foreignId('graded_by_id')
                    ->nullable()
                    ->after('graded_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('quiz_attempts', 'trainer_feedback')) {
                $table->text('trainer_feedback')
                    ->nullable()
                    ->after('graded_by_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('quiz_attempts')) {
            return;
        }

        Schema::table('quiz_attempts', function (Blueprint $table) {
            if (Schema::hasColumn('quiz_attempts', 'graded_by_id')) {
                $table->dropConstrainedForeignId('graded_by_id');
            }

            if (Schema::hasColumn('quiz_attempts', 'trainer_feedback')) {
                $table->dropColumn('trainer_feedback');
            }
        });
    }
};
