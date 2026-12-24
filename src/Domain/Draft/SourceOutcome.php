<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * What became of a source of activities when the report was generated. Stored: values never change.
 */
enum SourceOutcome: string
{
    case Read = 'read';
    /** It could not be read */
    case Failed = 'failed';
    /** Nobody offers it any more: its module is off or gone */
    case Missing = 'missing';
}
