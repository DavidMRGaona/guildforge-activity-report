<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Modules\ActivityReport\Tests\Support\WritesReportSettings;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\PersonalData\AssertsNoPersonalData;

final class PersonalDataTest extends ModuleTestCase
{
    use AssertsNoPersonalData;
    use CreatesActivityReports;
    use GeneratesReports;
    use WritesReportSettings;

    private const string EVENT = '019b0000-0000-7000-8000-0000000000e1';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    public function test_the_module_keeps_nothing_about_anybody(): void
    {
        $this->assertModuleKeepsNoPersonalData('activity-report', [
            'activity_report_reports.fiscal_year' => 'What the board calls the year of a report',
            'activity_report_reports.status' => 'Draft, generating or closed',
            'activity_report_reports.generation_id' => 'A random id of the work in the queue, never of who asked for it',
            'activity_report_reports.generation_problem' => 'Why the last generation gave up, from a closed list',
            'activity_report_locks.name' => 'The name of a lock, always the same',
            'activity_report_activities.source' => 'The type of the source an activity comes from',
            'activity_report_activities.source_id' => 'The id of the event, game, session or tournament in its module',
            'activity_report_activities.state' => 'What became of the activity, from a closed list',
            'activity_report_activities.kind' => 'Event, tournament, session or game',
            'activity_report_activities.title' => 'The title of the activity on the website, never read to find anybody: free text of whoever wrote it. Once it is not there it stays only for the board to know which one it is, until the report is closed, or longer if its source could not be asked',
            'activity_report_activities.place' => 'Where the activity was held, as the website says: free text of whoever wrote it. Erased when the report is generated and its source says that the activity is no longer there, unless the board keeps it in the report',
            'activity_report_activities.event_id' => 'The id of the event it was held in',
            'activity_report_activities.campaign_id' => 'The id of the campaign it belongs to',
            'activity_report_activities.campaign_title' => 'The title of the campaign on the website, kept as long as the one of its session',
            'activity_report_activities.game_system_id' => 'The id of the game system played',
            'activity_report_activities.game_system_name' => 'The name of the game system played',
            'activity_report_activities.access' => 'Who could take part, from a closed list',
            'activity_report_activities.attendance_basis' => 'How the attendance was counted, from a closed list',
            'activity_report_activities.attendance_notice' => 'Why the attendance is not known, from a closed list',
            'activity_report_activities.attendance_modules' => 'Names of the modules that could tell the attendees of an event',
            'activity_report_activities.counted' => 'How many people the activity added to the figures of each edition',
            'activity_report_reviews.title' => 'The title the board gives the activity over the one of the website',
            'activity_report_reviews.place' => 'Where the board says the activity was held',
            'activity_report_reviews.description' => 'What was done, in a few lines of the board: its help asks not to name anybody',
            'activity_report_reviews.access' => 'Who could take part, from a closed list',
            'activity_report_reviews.seen' => 'What the website said of each corrected field, to tell when it changes. Its texts are erased with the place of the activity, and all of them when the report is closed',
            'activity_report_reviews.placement' => 'Where the activity was shown, from a closed list',
            'activity_report_texts.introduction' => 'What the board says of the year: its help asks not to name anybody',
            'activity_report_texts.sections' => 'What else the board tells of the association, with its titles: its help asks not to name anybody',
            'activity_report_texts.signature_roles' => 'The roles that sign, never who holds them: the name is written by hand on the paper',
            'activity_report_texts.signature_place' => 'The town where it is signed',
            'activity_report_campaigns.edition' => 'Which of the two editions, from a closed list',
            'activity_report_campaigns.source' => 'The type of the source of its sessions',
            'activity_report_campaigns.campaign_id' => 'The id of the campaign in its module',
            'activity_report_campaigns.title' => 'The title of the campaign on the website, while the report has any of its sessions',
            'activity_report_drafts.membership_gaps' => 'Why who was a member some day is not known, from a closed list',
            'activity_report_drafts.members_by_age' => 'How many members there are in each of the age bands of the settings, five at most, and the ages they go from and to',
            'activity_report_drafts.members_without_age' => 'How many members have no date of birth in the register',
            'activity_report_drafts.members_source' => 'Whether the members come from the register or the role',
            'activity_report_drafts.members_gap' => 'Why the members are not known, from a closed list',
            'activity_report_drafts.internal_life' => 'The names of what each module counts and how much there was of it, whole, and the names of the modules that did not answer',
            'activity_report_drafts.sources' => 'The types and names of the sources and what became of each',
            'activity_report_drafts.unavailable_modules' => 'Names of modules',
            'activity_report_drafts.inactive_modules' => 'Names of modules',
            'activity_report_drafts.uninstalled_modules' => 'Names of modules',
        ]);
    }

    /**
     * The check above looks at the tables of the module, and its settings are in one of the core. Nor is who
     * saved them there.
     */
    public function test_the_settings_hold_nothing_about_anybody(): void
    {
        $settings = $this->app->make(ReportSettingsServiceInterface::class);
        $settings->save(new ReportSettings([0, 18], 9, 'Somos una asociación juvenil.'), $settings->forEditing()->version);

        $this->assertSame([
            'age_bands' => [0, 18],
            'fiscal_year_start_month' => 9,
            // What the board says of the association in every report: its help asks not to name anybody
            'introduction' => 'Somos una asociación juvenil.',
        ], $this->storedSettings());
    }

    /**
     * A place is free text, and some games are held at somebody's home
     */
    public function test_nothing_is_left_of_what_was_taken_off_the_website(): void
    {
        $this->travelTo($this->at('2027-01-20 10:00'));
        $this->fakeWeb();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Partida en casa de Ana', [$this->account()], place: 'Calle Mayor 3, casa de Ana')]);
        $report = $this->generate($this->report('2026'));
        $id = $this->stored($report, 'g')->id;
        $reviews = $this->app->make(ActivityReviewServiceInterface::class);
        $reviews->correct($report->id, $id, (string) $reviews->report($report->id)->version($id), new ActivityReviewDTO(new Corrections('Una partida', 'Un local')));
        $this->assertSame(2, substr_count($this->everythingStored(), 'Calle Mayor 3'));

        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($report);
        $this->assertStringNotContainsString('Calle Mayor 3', $this->everythingStored());
        // To know which one it is until somebody decides
        $this->assertSame(1, substr_count($this->everythingStored(), 'Partida en casa de Ana'));

        $closing = $this->app->make(ReportClosingServiceInterface::class);
        $closing->close($report->id, $closing->prospect($report->id)->version);
        foreach (['Partida en casa de Ana', 'Una partida', 'Un local'] as $text) {
            $this->assertStringNotContainsString($text, $this->everythingStored());
        }
    }

    public function test_no_account_nor_guest_is_left_anywhere_after_generating(): void
    {
        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->fakeWeb();
        $accounts = [$this->account(), $this->account(), $this->account()];
        $this->members->member($accounts[0])->unknown($accounts[1]);
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: $accounts, guests: 2)]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: $accounts, directors: [$accounts[2]])]);

        $this->generate($this->report('2026'));

        $stored = $this->everythingStored();
        $this->assertStringContainsString('Jornadas', $stored);
        foreach ([...$accounts, 'guest1@example.com', 'Invitado'] as $somebody) {
            $this->assertStringNotContainsString($somebody, $stored);
            $this->assertStringNotContainsString(md5($somebody), $stored);
            $this->assertStringNotContainsString(hash('sha256', $somebody), $stored);
        }
    }

    /**
     * The tables of the module and the ones of the queue
     */
    private function everythingStored(): string
    {
        $tables = array_filter(array_column(Schema::getTables(), 'name'), static fn (string $table): bool => str_starts_with($table, 'activity_report_'));
        $this->assertCount(7, $tables);
        $stored = '';
        foreach ([...$tables, 'jobs', 'failed_jobs'] as $table) {
            $stored .= DB::table($table)->get()->toJson(JSON_UNESCAPED_UNICODE);
        }

        return $stored;
    }
}
