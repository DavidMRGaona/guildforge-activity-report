<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A row only to be locked, so two reports added at once never overlap, even the first two. It is
 * created by whoever needs it first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_report_locks', function (Blueprint $table): void {
            $table->string('name', 50)->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_report_locks');
    }
};
