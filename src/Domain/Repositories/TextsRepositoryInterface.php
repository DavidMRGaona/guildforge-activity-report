<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Repositories;

use Modules\ActivityReport\Domain\Texts\BoardTexts;

/**
 * The texts of the board, whole. Written in the transaction that holds the report's row.
 */
interface TextsRepositoryInterface
{
    /**
     * None written is an empty one
     */
    public function of(string $reportId): BoardTexts;

    public function save(string $reportId, BoardTexts $texts): void;
}
