<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeInterface;
use Illuminate\Support\Number;

/**
 * How the figures of a report and what has to be said about them read in the panel. A figure that is
 * not known is written as such, never as a 0.
 */
final class DraftTexts
{
    private const int NAMES = 5;

    public static function number(?int $figure): string
    {
        return $figure === null ? self::text('numbers.unknown') : (string) Number::format($figure, locale: app()->getLocale());
    }

    public static function atLeast(?int $figure): string
    {
        return $figure === null || $figure === 0 ? self::number($figure) : self::text('numbers.at_least', ['count' => self::number($figure)]);
    }

    public static function day(DateTimeInterface $day): string
    {
        return $day->format('d/m/Y');
    }

    /**
     * An instant where people see it; nothing when there is none
     */
    public static function moment(?DateTimeInterface $instant): string
    {
        return $instant instanceof DateTimeInterface ? resolve(TimezoneServiceInterface::class)->format($instant) : '';
    }

    /**
     * Between quotes, and only the first ones when they are many
     *
     * @param  list<string>  $names
     */
    public static function names(array $names): string
    {
        $shown = implode(', ', array_map(static fn (string $name): string => '"'.$name.'"', array_slice($names, 0, self::NAMES)));
        $more = count($names) - self::NAMES;

        return $more > 0 ? self::choice('and_more', $more, ['names' => $shown]) : $shown;
    }

    /**
     * The band asked for by the registers of youth associations, and everybody else together
     *
     * @param  list<array{from: int, to: int|null, count: int}>  $bands
     * @return list<string>
     */
    public static function ages(array $bands, int $unknown): array
    {
        $lines = [];
        $rest = 0;

        foreach ($bands as $band) {
            if ($band['from'] > 0 && $band['to'] !== null) {
                $lines[] = self::text('members.age_between', ['from' => (string) $band['from'], 'to' => (string) $band['to'], 'count' => self::number($band['count'])]);
            } else {
                $rest += $band['count'];
            }
        }

        $lines[] = self::text('members.age_rest', ['count' => self::number($rest)]);

        return $unknown > 0 ? [...$lines, self::text('members.age_unknown', ['count' => self::number($unknown)])] : $lines;
    }

    public static function gap(string $gap): string
    {
        return self::text('gaps.'.$gap);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __('activity-report::messages.draft.'.$key, $replace);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function choice(string $key, int $count, array $replace = []): string
    {
        return trans_choice('activity-report::messages.draft.'.$key, $count, ['count' => self::number($count), ...$replace]);
    }
}
