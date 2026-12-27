<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much there was of what the modules count (surveys, messages, bookings), with its names and what could
 * not be asked. Null in a report generated before: nobody asked, which is neither nothing nor a failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_report_drafts', function (Blueprint $table): void {
            $table->json('internal_life')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('activity_report_drafts', function (Blueprint $table): void {
            $table->dropColumn('internal_life');
        });
    }
};
