<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Illuminate\Support\Number;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;

/**
 * What is said of an activity under its title: where, for whom and at what price, what it includes,
 * and whatever the board has to know before trusting its figures
 */
final class ActivityTexts
{
    /**
     * «Local · Abierta · Gratuita»
     */
    public static function facts(ActivityReportActivityModel $activity): string
    {
        return implode(' · ', array_filter([
            $activity->place,
            $activity->access instanceof PeriodActivityAccess ? DraftTexts::text('activities.access.'.$activity->access->value) : null,
            self::price($activity),
        ]));
    }

    /**
     * «Incluye 9 partidas y 1 torneo», or the event a tournament is one with
     */
    public static function includes(ActivityReportActivityModel $activity): ?string
    {
        $event = $activity->within->firstWhere('kind', PeriodActivityKind::Event);

        if ($event instanceof ActivityReportActivityModel) {
            return $event->title === $activity->title ? null : DraftTexts::text('activities.held_in', ['event' => $event->title]);
        }

        $included = [];
        foreach ([PeriodActivityKind::Tournament, PeriodActivityKind::CampaignSession, PeriodActivityKind::GameSession] as $kind) {
            $count = $activity->within->where('kind', $kind)->count();

            if ($count > 0) {
                $included[] = DraftTexts::choice('activities.included.'.$kind->value, $count);
            }
        }

        return $included === [] ? null : DraftTexts::text('activities.includes', ['what' => implode(', ', $included)]);
    }

    /**
     * @return list<string>
     */
    public static function notices(ActivityReportActivityModel $activity): array
    {
        $notices = [];

        if ($activity->state !== ActivityState::Current) {
            $notices[] = self::notice($activity->state->value);
        }

        if ($activity->attendance_notice instanceof AttendanceNotice) {
            $notices[] = self::notice($activity->attendance_notice->value);
        }

        if ($activity->attendance_basis === AttendanceBasis::ConfirmedRegistrations) {
            $notices[] = self::notice('confirmed_registrations');
        }

        // Without an address nobody can tell that the guest of two games is one person
        if ($activity->kind === PeriodActivityKind::Event && (int) $activity->attendees_unidentified > 0 && (int) $activity->attendees > 1) {
            $notices[] = self::notice('counted_twice');
        }

        if ((int) $activity->attendees_no_data > 0) {
            $notices[] = DraftTexts::choice('activities.notices.no_data', (int) $activity->attendees_no_data);
        }

        return $notices;
    }

    private static function notice(string $key): string
    {
        return DraftTexts::text('activities.notices.'.$key);
    }

    private static function price(ActivityReportActivityModel $activity): ?string
    {
        $member = $activity->member_price_cents;
        $nonMember = $activity->non_member_price_cents;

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
