<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Repositories;

use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedNotes;

interface DraftRepositoryInterface
{
    public function earlier(string $reportId): EarlierDraft;

    /**
     * What the last generation said of the report as a whole; null when it was never generated
     */
    public function notes(string $reportId): ?GeneratedNotes;

    /**
     * Writes what the web gives. An activity keeps its row from one generation to the next and none is
     * ever deleted. Called in the transaction that holds the report's row.
     */
    public function store(string $reportId, GeneratedDraft $generated): void;
}
