<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * How much there was of something a module counts, by the name the module gives it
 */
final readonly class InternalTotal
{
    public function __construct(
        public string $key,
        public string $label,
        public int $count,
    ) {}
}
