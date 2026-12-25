<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the board writes of its own in a report, whole, apart from what a generation writes. `sections` goes
 * in the order they are read, each with its editions. Whoever signs is only a role: the name is written by
 * hand on the paper. `revision` goes up with every change, so nobody writes over one they have not seen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_report_texts', function (Blueprint $table): void {
            $table->foreignUuid('report_id')->primary()->constrained('activity_report_reports')->cascadeOnDelete();
            $table->text('introduction')->nullable();
            $table->json('sections');
            $table->json('signature_roles');
            $table->text('signature_place')->nullable();
            $table->date('signature_day')->nullable();
            $table->unsignedInteger('revision');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_report_texts');
    }
};
