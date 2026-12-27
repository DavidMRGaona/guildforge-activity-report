<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Illuminate\Support\HtmlString;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\CorrectedField;
use Modules\ActivityReport\Domain\Review\CorrectionProblem;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;

/**
 * The fields the board writes of an activity. Of one of the web, a blank field is not corrected: under
 * each goes what the web says, and emptying it goes back to that. Of one added by hand they are the
 * activity itself, and a blank is not known.
 */
final class ReviewFields
{
    /** The version of the activity the form was filled with */
    public const string VERSION = 'version';

    private const int MAX_PEOPLE = 1_000_000;

    private const int MAX_EUROS = 100_000;

    /**
     * @return list<Component>
     */
    public static function ofTheWeb(ReviewedActivity $activity): array
    {
        return [
            Hidden::make(self::VERSION),
            ...$activity->isToldAsItsTournament() ? [Callout::make(self::text('told_as_tournament'))->description(self::text('told_as_tournament_help'))->warning()] : [],
            Section::make([
                self::title()->helperText(self::web($activity, CorrectedField::Title)),
                self::place()->helperText($activity->web->state === ActivityState::Gone && $activity->web->facts->place === null
                    ? self::text('place_gone')
                    : self::web($activity, CorrectedField::Place)),
                self::description(),
            ]),
            self::people()->schema([
                self::figure('attendees')->helperText(self::web($activity, CorrectedField::Attendance)),
                self::figure('volunteers')->helperText(self::web($activity, CorrectedField::Volunteers)),
                ...self::split(),
            ]),
            self::terms()->schema([
                self::access()->helperText(self::web($activity, CorrectedField::Access))->columnSpanFull(),
                self::price('member_price')->helperText(self::web($activity, CorrectedField::MemberPrice)),
                self::price('non_member_price')->helperText(self::web($activity, CorrectedField::NonMemberPrice)),
            ]),
            Section::make([self::editions()]),
        ];
    }

    /**
     * @return list<Component>
     */
    public static function byHand(): array
    {
        return [
            Hidden::make(self::VERSION),
            Section::make([
                Select::make('kind')
                    ->label(self::text('kind'))
                    ->options(self::kinds())
                    ->native(false)
                    ->required()
                    ->columnSpanFull(),
                self::title()->required()->columnSpanFull(),
                DateTimePicker::make('starts_at')->label(self::text('starts_at'))->native(false)->seconds(false)->displayFormat('d/m/Y H:i')->required(),
                DateTimePicker::make('ends_at')->label(self::text('ends_at'))->native(false)->seconds(false)->displayFormat('d/m/Y H:i')->helperText(self::text('ends_at_help')),
                self::place()->columnSpanFull(),
                self::description()->columnSpanFull(),
            ])->columns(['default' => 1, 'sm' => 2]),
            self::people()->schema([self::figure('attendees'), self::figure('volunteers'), ...self::split()]),
            self::terms()->schema([self::access()->columnSpanFull(), self::price('member_price'), self::price('non_member_price')]),
            Section::make([self::editions()]),
        ];
    }

    /**
     * What the board wrote before. Of one added by hand, the activity itself.
     *
     * @return array<string, mixed>
     */
    public static function fill(ReviewedActivity $activity, ?string $version): array
    {
        $corrections = $activity->review->corrections;
        $isByHand = $activity->isByHand();
        $attendance = $activity->attendance;
        $hasSplit = $isByHand ? $attendance->isKnown() && ! $attendance->isSplitUnknown() : $corrections->attendance?->hasSplit() === true;
        $member = $isByHand ? $activity->facts->memberCents : $corrections->memberCents;
        $nonMember = $isByHand ? $activity->facts->nonMemberCents : $corrections->nonMemberCents;

        return [
            self::VERSION => $version,
            'kind' => $activity->facts->kind->value,
            'starts_at' => $activity->facts->startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $activity->facts->endsAt?->format('Y-m-d H:i:s'),
            'title' => $isByHand ? $activity->facts->title : $corrections->title,
            'place' => $isByHand ? $activity->facts->place : $corrections->place,
            'description' => $corrections->description,
            'attendees' => $isByHand ? $attendance->total : $corrections->attendance?->total,
            'attendees_members' => $hasSplit ? $attendance->members : null,
            'attendees_non_members' => $hasSplit ? $attendance->nonMembers : null,
            'attendees_no_data' => $hasSplit ? $attendance->noData : null,
            'volunteers' => $isByHand ? $activity->volunteers->count : $corrections->volunteers,
            'access' => ($isByHand ? $activity->facts->access : $corrections->access)?->value,
            'member_price' => $member === null ? null : $member / 100,
            'non_member_price' => $nonMember === null ? null : $nonMember / 100,
            'editions' => array_values(array_filter([
                $activity->review->inExternal ? Edition::External->value : null,
                $activity->review->inMembers ? Edition::Members->value : null,
            ])),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidCorrectionException
     */
    public static function read(array $data): ActivityReviewDTO
    {
        $editions = is_array($data['editions'] ?? null) ? $data['editions'] : [];
        $access = self::string($data, 'access');

        return new ActivityReviewDTO(
            new Corrections(
                title: self::string($data, 'title'),
                place: self::string($data, 'place'),
                description: self::string($data, 'description'),
                attendance: AttendanceCorrection::written(
                    self::integer($data, 'attendees'),
                    self::integer($data, 'attendees_members'),
                    self::integer($data, 'attendees_non_members'),
                    self::integer($data, 'attendees_no_data'),
                ),
                volunteers: self::integer($data, 'volunteers'),
                access: $access === null ? null : PeriodActivityAccess::from($access),
                memberCents: self::cents($data, 'member_price'),
                nonMemberCents: self::cents($data, 'non_member_price'),
            ),
            in_array(Edition::External->value, $editions, true),
            in_array(Edition::Members->value, $editions, true),
        );
    }

    /**
     * @param  array<array-key, mixed>  $data  the days in the storage zone, as Filament gives them
     *
     * @throws InvalidCorrectionException
     */
    public static function readByHand(array $data): ActivityByHandDTO
    {
        $endsAt = self::string($data, 'ends_at');

        return new ActivityByHandDTO(
            PeriodActivityKind::from((string) self::string($data, 'kind')),
            new DateTimeImmutable((string) self::string($data, 'starts_at')),
            $endsAt === null ? null : new DateTimeImmutable($endsAt),
            self::read($data),
        );
    }

    /**
     * The field a refusal is about
     */
    public static function about(CorrectionProblem $problem): string
    {
        return match ($problem) {
            CorrectionProblem::IncompleteSplit, CorrectionProblem::SplitDoesNotAddUp => 'attendees_no_data',
            CorrectionProblem::SplitWithoutTotal, CorrectionProblem::Negative => 'attendees',
            CorrectionProblem::WithoutTitle => 'title',
            CorrectionProblem::NoEdition => 'editions',
            CorrectionProblem::OutOfPeriod, CorrectionProblem::StillToCome => 'starts_at',
            CorrectionProblem::EndsBeforeItStarts, CorrectionProblem::TooLong => 'ends_at',
            CorrectionProblem::PriceDecimals => 'member_price',
        };
    }

    private static function web(ReviewedActivity $activity, CorrectedField $field): HtmlString
    {
        $web = self::text('web', ['value' => ActivityTexts::webValue($activity, $field)]);

        return ActivityTexts::wrapped(in_array($field, $activity->review->changedOnTheWeb($activity->web), true) ? $web.' '.self::text('web_changed') : $web);
    }

    private static function title(): TextInput
    {
        return TextInput::make('title')->label(self::text('title'))->maxLength(255);
    }

    private static function place(): TextInput
    {
        return TextInput::make('place')->label(self::text('place'))->maxLength(255);
    }

    private static function description(): Textarea
    {
        return Textarea::make('description')->label(self::text('description'))->helperText(self::text('description_help'))->rows(3)->maxLength(1000);
    }

    private static function people(): Section
    {
        return Section::make(self::text('people'))->description(self::text('people_help'))->columns(['default' => 1, 'sm' => 2]);
    }

    private static function terms(): Section
    {
        return Section::make(self::text('terms'))->columns(['default' => 1, 'sm' => 2]);
    }

    /**
     * @return list<TextInput>
     */
    private static function split(): array
    {
        return [
            self::figure('attendees_members'),
            self::figure('attendees_non_members'),
            self::figure('attendees_no_data')->helperText(self::text('attendees_no_data_help')),
        ];
    }

    private static function figure(string $name): TextInput
    {
        return TextInput::make($name)->label(self::text($name))->integer()->minValue(0)->maxValue(self::MAX_PEOPLE);
    }

    private static function price(string $name): TextInput
    {
        return TextInput::make($name)->label(self::text($name))->numeric()->step(0.01)->rule('decimal:0,2')->validationMessages(['decimal' => self::text('problems.price_decimals')])->minValue(0)->maxValue(self::MAX_EUROS)->suffix('€');
    }

    private static function access(): Select
    {
        $options = [];
        foreach (PeriodActivityAccess::cases() as $access) {
            $options[$access->value] = ActivityTexts::access($access);
        }

        return Select::make('access')->label(self::text('access'))->options($options)->native(false);
    }

    private static function editions(): CheckboxList
    {
        return CheckboxList::make('editions')
            ->label(self::text('editions'))
            ->options([
                Edition::External->value => DraftTexts::text('editions.external'),
                Edition::Members->value => DraftTexts::text('editions.members'),
            ])
            ->default([Edition::External->value, Edition::Members->value])
            ->required()
            ->validationMessages(['required' => self::text('problems.no_edition')]);
    }

    /**
     * @return array<string, string>
     */
    private static function kinds(): array
    {
        $kinds = [];
        foreach (PeriodActivityKind::cases() as $kind) {
            $kinds[$kind->value] = self::text('kinds.'.$kind->value);
        }

        return $kinds;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * Blank is nothing written, never a 0
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function integer(array $data, string $key): ?int
    {
        $value = self::string($data, $key);

        return $value === null ? null : (int) $value;
    }

    /**
     * Never rounded: half a cent is refused, here too if the field let it through
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidCorrectionException
     */
    private static function cents(array $data, string $key): ?int
    {
        $value = self::string($data, $key);

        if ($value === null) {
            return null;
        }

        return preg_match('/^-?\d+(?:\.\d{1,2})?$/D', $value) === 1
            ? (int) round((float) $value * 100)
            : throw InvalidCorrectionException::because(CorrectionProblem::PriceDecimals);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return DraftTexts::text('activities.form.'.$key, $replace);
    }
}
