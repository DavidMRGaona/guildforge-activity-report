<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The totals of a report are added up from its activities whenever they are read, with what the board
 * says, so they are no longer stored. What only a generation can work out stays, once per edition: the
 * different people and volunteers, and the players of each campaign. `counted` is what each activity added
 * to them, by edition, so a later change of the board is told by comparing. A report generated before has
 * none of that, so it says less until it is generated again: never more than what is known.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_report_activities', function (Blueprint $table): void {
            $table->json('counted')->nullable();
            // Whether it was one of the activities of the report then
            $table->boolean('was_counted')->default(false);
            // The web gave it as another kind of activity then
            $table->boolean('is_replaced')->default(false);
            // It came out of one the board had hidden, or taken out of an edition
            $table->boolean('has_escaped')->default(false);
        });

        Schema::table('activity_report_drafts', function (Blueprint $table): void {
            $table->dropColumn([
                'activities', 'apart', 'attendances', 'attendances_members', 'attendances_non_members', 'attendances_no_data', 'attendances_guests',
                'without_attendance', 'people', 'volunteers', 'volunteers_guests', 'without_volunteers', 'is_partial', 'is_mixed',
            ]);
        });

        Schema::table('activity_report_drafts', function (Blueprint $table): void {
            foreach (['external', 'members'] as $edition) {
                $table->unsignedInteger('people_'.$edition)->nullable();
                $table->unsignedInteger('volunteers_'.$edition)->nullable();
                $table->boolean('is_partial_'.$edition)->default(false);
                // Something counted has been deleted since
                $table->boolean('is_outdated_'.$edition)->default(false);
            }
        });

        Schema::table('activity_report_campaigns', function (Blueprint $table): void {
            $table->string('edition', 20)->default('members');
            $table->dropUnique(['report_id', 'source', 'campaign_id']);
            $table->unique(['report_id', 'edition', 'source', 'campaign_id'], 'activity_report_campaigns_edition_unique');
        });

        // Nothing tells which sessions they were counted in, so a later change could not be taken away
        DB::table('activity_report_campaigns')->update([
            'players' => null,
            'players_members' => null,
            'players_non_members' => null,
            'players_no_data' => null,
            'players_guest_attendances' => null,
            'players_unidentified_attendances' => null,
            'players_partial' => false,
        ]);
    }

    public function down(): void
    {
        Schema::table('activity_report_campaigns', function (Blueprint $table): void {
            $table->dropUnique('activity_report_campaigns_edition_unique');
        });

        // Two editions of a campaign are one row there
        DB::table('activity_report_campaigns')->where('edition', 'external')->delete();

        Schema::table('activity_report_campaigns', function (Blueprint $table): void {
            $table->dropColumn('edition');
            $table->unique(['report_id', 'source', 'campaign_id']);
        });

        Schema::table('activity_report_drafts', function (Blueprint $table): void {
            $table->dropColumn(['people_external', 'volunteers_external', 'is_partial_external', 'is_outdated_external', 'people_members', 'volunteers_members', 'is_partial_members', 'is_outdated_members']);
        });

        Schema::table('activity_report_drafts', function (Blueprint $table): void {
            foreach (['activities', 'apart', 'without_attendance', 'volunteers_guests', 'without_volunteers'] as $column) {
                $table->unsignedInteger($column)->default(0);
            }
            foreach (['attendances', 'attendances_members', 'attendances_non_members', 'attendances_no_data', 'attendances_guests', 'people', 'volunteers'] as $column) {
                $table->unsignedInteger($column)->nullable();
            }
            $table->boolean('is_partial')->default(false);
            $table->boolean('is_mixed')->default(false);
        });

        Schema::table('activity_report_activities', function (Blueprint $table): void {
            $table->dropColumn(['counted', 'was_counted', 'is_replaced', 'has_escaped']);
        });
    }
};
