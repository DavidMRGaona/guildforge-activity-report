<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use DateTimeInterface;
use Illuminate\Support\Number;
use Throwable;

/**
 * How the figures of a report and what has to be said about them read in the panel. A figure that is
 * not known is written as such, never as a 0.
 */
final class DraftTexts
{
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
     * Modules by the name people read; the core is the site itself
     *
     * @param  list<string>  $modules
     */
    public static function modules(array $modules): string
    {
        return implode(', ', array_map(static function (string $module): string {
            if ($module === 'core') {
                return self::text('notices.core');
            }

            try {
                return resolve(ModuleManagerServiceInterface::class)->find(new ModuleName($module))?->displayName() ?? $module;
            } catch (Throwable) {
                return $module;
            }
        }, $modules));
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
