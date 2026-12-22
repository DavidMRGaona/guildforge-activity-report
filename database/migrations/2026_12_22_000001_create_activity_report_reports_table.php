<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One report per fiscal year. `starts_on` and `ends_on` are calendar days, both included;
 * `generated_at` is an instant. No account is kept, not even who created it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_report_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('fiscal_year', 50);
            $table->date('starts_on')->index();
            $table->date('ends_on');
            $table->string('status', 20);
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_report_reports');
    }
};
