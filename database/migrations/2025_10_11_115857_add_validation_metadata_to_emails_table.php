<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->json('validation_metadata')->nullable()->after('is_catch_all_tested');
            $table->index(['status', 'batch_id']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->dropColumn('validation_metadata');
            $table->dropIndex(['status', 'batch_id']);
            $table->dropIndex(['created_at']);
        });
    }
};
