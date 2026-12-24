<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the board says of an activity, apart from what the web gives so that generating the report again
 * cannot overwrite it. A null value is not corrected and the one of the web holds; a 0 is a correction.
 * `seen` is what the web said of each corrected field then, `placement` where the activity was shown, and
 * `revision` goes up with every change, so nobody writes over one they have not seen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_report_reviews', function (Blueprint $table): void {
            $table->foreignUuid('activity_id')->primary()->constrained('activity_report_activities')->cascadeOnDelete();
            $table->text('title')->nullable();
            $table->text('place')->nullable();
            $table->text('description')->nullable();
            $table->string('access', 20)->nullable();
            $table->integer('member_price_cents')->nullable();
            $table->integer('non_member_price_cents')->nullable();
            $table->unsignedInteger('attendees')->nullable();
            // The three or none
            $table->unsignedInteger('attendees_members')->nullable();
            $table->unsignedInteger('attendees_non_members')->nullable();
            $table->unsignedInteger('attendees_no_data')->nullable();
            $table->unsignedInteger('volunteers')->nullable();
            $table->boolean('is_hidden');
            $table->boolean('in_external');
            $table->boolean('in_members');
            // Counts although the web no longer gives it
            $table->boolean('is_kept');
            $table->json('seen');
            $table->string('placement', 20);
            $table->unsignedInteger('revision');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_report_reviews');
    }
};
