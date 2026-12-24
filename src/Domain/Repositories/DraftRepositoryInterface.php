<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Repositories;

use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;

interface DraftRepositoryInterface
{
    public function earlier(string $reportId): EarlierDraft;

    /**
     * Writes what the web gives. An activity keeps its row from one generation to the next and none is
     * ever deleted. Called in the transaction that holds the report's row.
     */
    public function store(string $reportId, GeneratedDraft $generated): void;
}
