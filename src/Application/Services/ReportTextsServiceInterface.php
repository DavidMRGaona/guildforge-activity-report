<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\TextsChangedException;
use Modules\ActivityReport\Domain\Texts\BoardTexts;

/**
 * What the board writes of its own in a report: introduction, sections and who signs
 */
interface ReportTextsServiceInterface
{
    public function of(string $reportId): BoardTexts;

    /**
     * Writes them whole, over the revision whoever writes had in front
     *
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException unless it is a draft
     * @throws TextsChangedException when somebody else wrote them meanwhile
     */
    public function save(string $reportId, int $revision, BoardTexts $texts): void;
}
