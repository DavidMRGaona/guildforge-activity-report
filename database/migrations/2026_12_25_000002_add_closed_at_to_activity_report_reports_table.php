<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Since when a report is closed; null while it is not. Who closed it is not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_report_reports', function (Blueprint $table): void {
            $table->timestamp('closed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('activity_report_reports', function (Blueprint $table): void {
            $table->dropColumn('closed_at');
        });
    }
};
