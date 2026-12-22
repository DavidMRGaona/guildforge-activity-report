<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Enums;

/**
 * A draft is reviewed by the board; while its activities are being read nothing touches it; a
 * closed one is final until it is reopened.
 */
enum ReportStatus: string
{
    case Draft = 'draft';
    case Generating = 'generating';
    case Closed = 'closed';

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    public function isDeletable(): bool
    {
        return $this !== self::Generating;
    }
}
