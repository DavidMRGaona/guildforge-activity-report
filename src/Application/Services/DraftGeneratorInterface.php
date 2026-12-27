<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * Asks the web for everything a report says and works it out. It writes nothing, and it has to be
 * called outside a transaction: a source that fails would take it down with it.
 */
interface DraftGeneratorInterface
{
    /**
     * @param  DateTimeImmutable  $now  what starts later is only counted
     *
     * @throws UnusableSettingsException before asking anything
     */
    public function generate(ReportPeriod $period, EarlierDraft $earlier, DateTimeImmutable $now): GeneratedDraft;
}
