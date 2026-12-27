<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use App\Application\Spreadsheets\DTOs\SpreadsheetTemplateDTO;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use DateTimeImmutable;
use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Editions\PublishedActivity;

/**
 * An edition of a report as a table to copy into other forms: a row for each activity, from the first to the
 * last, with figures that are numbers. What is not known is blank, never a 0, and whatever keeps a figure
 * from being exact is said in the last column of its row.
 */
final readonly class EditionSpreadsheet
{
    private const array COLUMNS = [
        'day', 'starts_at', 'ends_at', 'kind', 'title', 'event', 'campaign', 'place', 'access', 'member_price', 'non_member_price',
        'attendees', 'members', 'non_members', 'no_data', 'volunteers', 'how_counted',
    ];

    private function __construct(
        private EditionContents $contents,
        private TimezoneServiceInterface $timezones,
    ) {}

    /**
     * @param  bool  $withTheOnesWithin  also what is part of an event, which the report does not add up apart
     */
    public static function of(EditionContents $contents, bool $withTheOnesWithin): SpreadsheetTemplateDTO
    {
        $spreadsheet = new self($contents, resolve(TimezoneServiceInterface::class));
        $sheet = self::text('sheets.'.$contents->edition->value);

        return new SpreadsheetTemplateDTO(
            array_map(static fn (string $column): string => self::text('columns.'.$column), self::COLUMNS),
            array_map($spreadsheet->row(...), $contents->activities($withTheOnesWithin)),
            $contents->isFinal ? $sheet : self::text('draft_sheet', ['sheet' => $sheet]),
            title: EditionSheet::name($contents),
        );
    }

    /**
     * Named like the printed one. The year is written by hand, and may have what no file can.
     */
    public static function fileName(EditionContents $contents): string
    {
        return str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', EditionSheet::name($contents)).'.xlsx';
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __('activity-report::messages.spreadsheet.'.$key, $replace);
    }

    /**
     * In the order of COLUMNS
     *
     * @return list<string|int|float|null>
     */
    private function row(PublishedActivity $activity): array
    {
        return [
            $this->timezones->toDisplay($activity->startsAt)->format('Y-m-d'),
            $this->timezones->toDisplay($activity->startsAt)->format('H:i'),
            $this->end($activity),
            DraftTexts::text('activities.form.kinds.'.$activity->kind->value),
            $activity->title,
            $activity->event,
            $activity->campaign,
            $activity->place,
            $activity->access instanceof PeriodActivityAccess ? ActivityTexts::access($activity->access) : null,
            $this->euros($activity->memberCents),
            $this->euros($activity->nonMemberCents),
            $activity->attendees,
            $activity->members,
            $activity->nonMembers,
            $activity->noData,
            $activity->volunteers,
            $this->howCounted($activity),
        ];
    }

    /**
     * With its day when it is another one, or it would read as if it had ended the same day
     */
    private function end(PublishedActivity $activity): ?string
    {
        if (! $activity->endsAt instanceof DateTimeImmutable || $activity->endsAt <= $activity->startsAt) {
            return null;
        }

        $end = $this->timezones->toDisplay($activity->endsAt);
        $isSameDay = $end->format('Y-m-d') === $this->timezones->toDisplay($activity->startsAt)->format('Y-m-d');

        return $end->format($isSameDay ? 'H:i' : 'Y-m-d H:i');
    }

    private function howCounted(PublishedActivity $activity): string
    {
        return implode(' ', array_filter([
            self::text('how_counted.'.$activity->howCounted->value),
            $this->contents->isSplitApproximate($activity) ? self::text('approximate') : null,
            $activity->areVolunteersByTheBoard ? self::text('volunteers_by_the_board') : null,
            $activity->volunteers === null ? self::text('volunteers_unknown') : null,
            $activity->isVolunteersMinimum ? self::text('volunteers_minimum') : null,
            $activity->isWithin ? self::text('within') : null,
        ]));
    }

    private function euros(?int $cents): ?float
    {
        return $cents === null ? null : $cents / 100;
    }
}
