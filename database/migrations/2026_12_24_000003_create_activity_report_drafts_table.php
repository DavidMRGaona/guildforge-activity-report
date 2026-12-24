<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a report says as a whole, from the last time it was generated: its totals, the members of the
 * association and what the web could not answer. One row per report, written whole each time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_report_drafts', function (Blueprint $table): void {
            $table->foreignUuid('report_id')->primary()->constrained('activity_report_reports')->cascadeOnDelete();
            // The period it was generated for: the report's may have changed since
            $table->date('starts_on');
            $table->date('ends_on');

            $table->unsignedInteger('activities');
            $table->unsignedInteger('upcoming');
            $table->unsignedInteger('apart');
            $table->unsignedInteger('attendances')->nullable();
            $table->unsignedInteger('attendances_members')->nullable();
            $table->unsignedInteger('attendances_non_members')->nullable();
            $table->unsignedInteger('attendances_no_data')->nullable();
            $table->unsignedInteger('attendances_guests')->nullable();
            $table->unsignedInteger('without_attendance');
            $table->unsignedInteger('people')->nullable();
            $table->unsignedInteger('volunteers')->nullable();
            $table->unsignedInteger('volunteers_guests');
            $table->unsignedInteger('without_volunteers');
            $table->boolean('is_partial');
            // Checked attendances together with registrations
            $table->boolean('is_mixed');

            // Who was a member at each activity
            $table->boolean('membership_unreadable');
            $table->boolean('membership_approximate');
            $table->json('membership_gaps');

            // The members of the association in the period
            $table->boolean('members_unreadable');
            $table->unsignedInteger('members_opening')->nullable();
            $table->unsignedInteger('members_joined')->nullable();
            $table->unsignedInteger('members_left')->nullable();
            $table->unsignedInteger('members_closing')->nullable();
            $table->date('members_closing_day')->nullable();
            $table->json('members_by_age')->nullable();
            $table->unsignedInteger('members_without_age')->nullable();
            $table->string('members_source', 20)->nullable();
            $table->boolean('members_approximate')->default(false);
            $table->string('members_gap', 40)->nullable();

            // What answered and what did not
            $table->json('sources');
            $table->json('unavailable_modules');
            $table->boolean('modules_unreadable');
            $table->json('inactive_modules');
            $table->json('uninstalled_modules');
            $table->timestamps();
        });

        Schema::create('activity_report_campaigns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('report_id')->constrained('activity_report_reports')->cascadeOnDelete();
            $table->string('source', 100);
            $table->string('campaign_id', 191);
            $table->text('title');
            $table->unsignedInteger('sessions');
            $table->unsignedInteger('sessions_in_events');
            $table->unsignedInteger('players')->nullable();
            $table->unsignedInteger('players_members')->nullable();
            $table->unsignedInteger('players_non_members')->nullable();
            $table->unsignedInteger('players_no_data')->nullable();
            // How many times people without an account came
            $table->unsignedInteger('players_guest_attendances')->nullable();
            $table->unsignedInteger('players_unidentified_attendances')->nullable();
            $table->boolean('players_partial')->default(false);
            $table->timestamps();

            $table->unique(['report_id', 'source', 'campaign_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_report_campaigns');
        Schema::dropIfExists('activity_report_drafts');
    }
};
