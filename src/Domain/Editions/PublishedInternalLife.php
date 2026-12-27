<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\InternalSource;

/**
 * How alive the association was inside, which only the members are told
 */
final readonly class PublishedInternalLife
{
    /**
     * @param  list<PublishedTotals>  $sources
     * @param  bool  $mayBeIncomplete  something could not even be asked, so nobody knows whether it had figures
     */
    private function __construct(
        public array $sources,
        public bool $mayBeIncomplete,
    ) {}

    /**
     * @param  InternalLife|null  $life  null when the report was generated before there was any
     * @param  DateTimeImmutable  $end  the first instant after the period
     * @return self|null null when there is nothing to say
     */
    public static function of(?InternalLife $life, DateTimeImmutable $end): ?self
    {
        if (! $life instanceof InternalLife) {
            return null;
        }

        $mayBeIncomplete = $life->modulesUnreadable || $life->unavailableModules !== [];

        return $life->sources === [] && ! $mayBeIncomplete
            ? null
            : new self(array_map(static fn (InternalSource $source): PublishedTotals => PublishedTotals::of($source, $end), $life->sources), $mayBeIncomplete);
    }
}
