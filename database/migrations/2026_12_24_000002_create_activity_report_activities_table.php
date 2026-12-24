<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The activities of a report with the figures the web gives, one row per activity of the web (source
 * and id there), kept for ever: generating the report again writes these columns on the same row.
 * What the board corrects never goes here, so a generation cannot overwrite it.
 *
 * Figures only: nobody's id, name or anything made from them. A null figure is not known, never a 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_report_activities', function (Blueprint $table): void {
            $table->uuid('id');
            // Before the key of the table to itself: PostgreSQL needs it to be there already
            $table->primary('id');
            $table->foreignUuid('report_id')->constrained('activity_report_reports')->cascadeOnDelete();
            $table->string('source', 100);
            $table->string('source_id', 191);
            $table->string('state', 20);
            // The activity it is shown within, whose attendance already has its people
            $table->foreignUuid('parent_id')->nullable()->index()->constrained('activity_report_activities')->nullOnDelete();

            $table->string('kind', 30);
            $table->text('title');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->text('place')->nullable();
            $table->uuid('event_id')->nullable();
            $table->string('campaign_id', 191)->nullable();
            $table->text('campaign_title')->nullable();
            $table->string('game_system_id', 191)->nullable();
            $table->text('game_system_name')->nullable();
            $table->integer('member_price_cents')->nullable();
            $table->integer('non_member_price_cents')->nullable();
            $table->string('access', 20)->nullable();

            $table->string('attendance_basis', 30);
            $table->string('attendance_notice', 20)->nullable();
            $table->unsignedInteger('attendees')->nullable();
            $table->unsignedInteger('attendees_members')->nullable();
            $table->unsignedInteger('attendees_non_members')->nullable();
            $table->unsignedInteger('attendees_no_data')->nullable();
            // Of the non-members, the ones without an account
            $table->unsignedInteger('attendees_guests')->nullable();
            // Of the no data, the ones who are no account
            $table->unsignedInteger('attendees_unidentified')->nullable();
            // How many different people there were for sure: an event may count somebody twice
            $table->unsignedInteger('attendees_least_people')->nullable();
            // The modules that could tell people of an event when it was read, by name
            $table->json('attendance_modules');
            $table->unsignedInteger('volunteers')->nullable();
            $table->boolean('volunteers_partial')->default(false);
            // Of this activity alone, not of what it holds, and how many of them have no account
            $table->unsignedInteger('volunteers_own')->nullable();
            $table->unsignedInteger('volunteers_guests')->default(0);
            $table->timestamps();

            $table->unique(['report_id', 'source', 'source_id']);
            $table->index(['report_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_report_activities');
    }
};
