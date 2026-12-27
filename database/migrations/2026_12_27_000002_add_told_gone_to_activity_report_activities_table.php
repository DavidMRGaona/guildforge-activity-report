<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_report_activities', function (Blueprint $table): void {
            // The last generation was told so, and it is not only that nobody could tell otherwise
            $table->boolean('is_told_gone')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('activity_report_activities', function (Blueprint $table): void {
            $table->dropColumn('is_told_gone');
        });
    }
};
