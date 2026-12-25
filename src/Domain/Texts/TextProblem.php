<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Texts;

/**
 * Why a text of the board cannot be written as it is
 */
enum TextProblem: string
{
    case Missing = 'missing';

    case TooLong = 'too_long';

    case TooMany = 'too_many';

    case NoEdition = 'no_edition';

    /** A place or a day to sign, and no role that signs */
    case NobodySigns = 'nobody_signs';
}
