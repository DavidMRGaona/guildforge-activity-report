<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\CorrectedField;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;

/**
 * What is said of an activity under its title: where, for whom and at what price, what it includes, what
 * the board changed of it, and whatever the board has to know before trusting its figures
 */
final class ActivityTexts
{
    /**
     * «Local · Abierta · Gratuita»
     */
    public static function facts(ReviewedActivity $activity): string
    {
        return self::terms($activity->facts->place, $activity->facts->access, $activity->facts->memberCents, $activity->facts->nonMemberCents);
    }

    public static function terms(?string $place, ?PeriodActivityAccess $access, ?int $memberCents, ?int $nonMemberCents): string
    {
        return implode(' · ', array_filter([
            $place,
            $access instanceof PeriodActivityAccess ? self::access($access) : null,
            self::price($memberCents, $nonMemberCents),
        ]));
    }

    public static function access(PeriodActivityAccess $access): string
    {
        return DraftTexts::text('activities.access.'.$access->value);
    }

    /**
     * «Incluye 9 partidas y 1 torneo», or the event a tournament is one with. A hidden one is not named.
     *
     * @param  list<ReviewedActivity>  $within
     */
    public static function includes(ReviewedActivity $activity, array $within): ?string
    {
        $shown = array_filter($within, static fn (ReviewedActivity $part): bool => ! $part->review->isHidden);
        $event = array_find($shown, static fn (ReviewedActivity $part): bool => $part->facts->kind === PeriodActivityKind::Event);

        if ($event instanceof ReviewedActivity) {
            return $event->facts->title === $activity->facts->title ? null : DraftTexts::text('activities.held_in', ['event' => $event->facts->title]);
        }

        return self::included(array_count_values(array_map(static fn (ReviewedActivity $part): string => $part->facts->kind->value, $shown)));
    }

    /**
     * @param  array<string, int>  $counts  by PeriodActivityKind
     */
    public static function included(array $counts): ?string
    {
        $included = [];

        foreach ([PeriodActivityKind::Tournament, PeriodActivityKind::CampaignSession, PeriodActivityKind::GameSession] as $kind) {
            if (($counts[$kind->value] ?? 0) > 0) {
                $included[] = DraftTexts::choice('activities.included.'.$kind->value, $counts[$kind->value]);
            }
        }

        return $included === [] ? null : DraftTexts::text('activities.includes', ['what' => implode(', ', $included)]);
    }

    /**
     * What the board said of it, with what the web says next to it
     *
     * @return list<string>
     */
    public static function review(ReviewedActivity $activity): array
    {
        $lines = [];

        if ($activity->isByHand()) {
            $lines[] = DraftTexts::text('activities.review.by_hand');
        }

        if ($activity->isHidden) {
            $lines[] = DraftTexts::text(match (true) {
                $activity->review->isHidden => 'activities.review.hidden',
                $activity->formerEvent instanceof ActivityKey => 'activities.review.hidden_with_gone_event',
                default => 'activities.review.hidden_with_parent',
            });
        } elseif ($activity->editions === [] && $activity->counts) {
            $lines[] = DraftTexts::text('activities.review.in_none');
        } elseif (count($activity->editions) === 1) {
            $lines[] = DraftTexts::text($activity->isShownIn(Edition::Members) ? 'activities.review.only_members' : 'activities.review.only_external');
        }

        if ($activity->formerEvent instanceof ActivityKey && ! $activity->isHidden) {
            $lines[] = DraftTexts::text('activities.review.as_gone_event');
        }

        if ($activity->isKept()) {
            $lines[] = DraftTexts::text('activities.review.kept');
        }

        $corrected = array_map(static fn (CorrectedField $field): string => DraftTexts::text('activities.review.field', [
            'field' => self::field($field),
            'web' => self::webValue($activity, $field),
        ]), $activity->review->corrections->fields());

        if ($corrected !== []) {
            $lines[] = DraftTexts::text('activities.review.corrected', ['fields' => implode(', ', $corrected)]);
        }

        $description = $activity->review->corrections->description;

        return $description === null ? $lines : [...$lines, DraftTexts::text('activities.review.description', ['text' => Str::limit(Str::squish($description), 80)])];
    }

    /**
     * @param  bool  $isFinal  of a closed report: what asks to do something is not said
     * @return list<string>
     */
    public static function notices(ReviewedActivity $activity, bool $isFinal = false): array
    {
        $notices = [];

        if ($activity->web->state !== ActivityState::Current && ! $activity->isKept()) {
            $why = $activity->isReplaced ? 'replaced' : $activity->web->state->value;
            $notices[] = implode(' ', array_filter([
                self::notice($why),
                match (true) {
                    // Closed, nothing more happens to it
                    $isFinal || $activity->web->state !== ActivityState::Gone => null,
                    $activity->goesOnClosing() => self::notice($why.'_goes'),
                    default => self::notice('gone_unchecked'),
                },
            ]));
        }

        if ($activity->hasUnusedInput() && ! $isFinal) {
            $notices[] = self::notice('unused_input');
        }

        if ($activity->web->hasEscaped && ! $isFinal) {
            $notices[] = self::notice('escaped');
        }

        $changed = $activity->review->changedOnTheWeb($activity->web);
        if ($changed !== []) {
            $notices[] = DraftTexts::text('activities.notices.changed_on_the_web', ['fields' => implode(', ', array_map(self::field(...), $changed))]);
        }

        $attendance = $activity->attendance;

        if ($attendance->notice instanceof AttendanceNotice) {
            $notices[] = self::notice($attendance->notice->value);
        }

        // What the board wrote is not registrations
        if ($attendance->basis === AttendanceBasis::ConfirmedRegistrations && ! $activity->review->corrections->attendance instanceof AttendanceCorrection) {
            $notices[] = self::notice('confirmed_registrations');
        }

        // Without an address nobody can tell that the guest of two games is one person
        if ($activity->facts->kind === PeriodActivityKind::Event && (int) $attendance->unidentified > 0 && (int) $attendance->total > 1) {
            $notices[] = self::notice('counted_twice');
        }

        if ((int) $attendance->noData > 0) {
            $notices[] = DraftTexts::choice('activities.notices.no_data', (int) $attendance->noData);
        }

        return $notices;
    }

    /**
     * «asistentes (85 en la web)»: what the web says of a field, in words
     */
    public static function webValue(ReviewedActivity $activity, CorrectedField $field): string
    {
        $facts = $activity->web->facts;

        return match ($field) {
            CorrectedField::Title => $facts->title,
            CorrectedField::Place => $facts->place ?? DraftTexts::number(null),
            CorrectedField::Attendance => DraftTexts::number($activity->web->attendance->total),
            CorrectedField::Volunteers => DraftTexts::number($activity->web->volunteers->count),
            CorrectedField::Access => $facts->access instanceof PeriodActivityAccess ? self::access($facts->access) : DraftTexts::number(null),
            CorrectedField::MemberPrice => $facts->memberCents === null ? DraftTexts::number(null) : self::euros($facts->memberCents),
            CorrectedField::NonMemberPrice => $facts->nonMemberCents === null ? DraftTexts::number(null) : self::euros($facts->nonMemberCents),
        };
    }

    public static function field(CorrectedField $field): string
    {
        return DraftTexts::text('activities.review.fields.'.$field->value);
    }

    /**
     * For a heading or a help text: Filament breaks no word of them, and keeps the heading of a group on one
     * line, so an address would widen the table or go out of the dialog
     */
    public static function wrapped(string $text): HtmlString
    {
        return new HtmlString('<span style="white-space: normal; overflow-wrap: anywhere">'.e($text).'</span>');
    }

    /**
     * A text with its paragraphs. On the text alone, or the line breaks of Filament's own markup would show too.
     */
    public static function paragraphs(string $text): HtmlString
    {
        return new HtmlString('<span style="white-space: pre-line; overflow-wrap: anywhere">'.e($text).'</span>');
    }

    private static function notice(string $key): string
    {
        return DraftTexts::text('activities.notices.'.$key);
    }

    private static function price(?int $member, ?int $nonMember): ?string
    {
        return match (true) {
            $member === null && $nonMember === null => null,
            $member === 0 && $nonMember === 0 => DraftTexts::text('activities.price.free'),
            $member === $nonMember => DraftTexts::text('activities.price.same', ['price' => self::euros($member)]),
            $nonMember === null => DraftTexts::text('activities.price.member', ['member' => self::euros($member)]),
            $member === null => DraftTexts::text('activities.price.non_member', ['non_member' => self::euros($nonMember)]),
            default => DraftTexts::text('activities.price.both', ['member' => self::euros($member), 'non_member' => self::euros($nonMember)]),
        };
    }

    private static function euros(?int $cents): string
    {
        return (int) $cents === 0
            ? DraftTexts::text('activities.price.nothing')
            : (string) Number::currency((int) $cents / 100, 'EUR', app()->getLocale());
    }
}
