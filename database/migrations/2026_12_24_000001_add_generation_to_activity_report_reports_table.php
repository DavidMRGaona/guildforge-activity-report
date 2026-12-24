<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The generation under way, if any: only the job that carries its id may write, and since when it
 * waits or runs tells one that will never end. `generation_problem` is why the last one gave up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_report_reports', function (Blueprint $table): void {
            $table->uuid('generation_id')->nullable();
            $table->timestamp('generation_requested_at')->nullable();
            $table->timestamp('generation_started_at')->nullable();
            $table->string('generation_problem', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('activity_report_reports', function (Blueprint $table): void {
            $table->dropColumn(['generation_id', 'generation_requested_at', 'generation_started_at', 'generation_problem']);
        });
    }
};
