<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('batches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('queued')->check(
                "status IN ('queued', 'processing', 'running', 'paused', 'completed', 'failed')"
            );
            $table->string('file_path')->nullable();
            $table->timestamps();
        });

        Schema::table('emails', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->constrained()->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->dropConstrainedForeignId('batch_id');
        });
        Schema::dropIfExists('batches');
    }
};
