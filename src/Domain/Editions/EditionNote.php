<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

/**
 * What an edition says under its figures so that none passes for more than it is. In the order they are
 * said.
 */
enum EditionNote: string
{
    /** Some attendees are the ones who registered */
    case Registrations = 'registrations';
    /** Of some attendees it is not known whether they were members */
    case NoData = 'no_data';
    /** The different people and volunteers are a minimum */
    case AtLeast = 'at_least';
    /** Who was a member on past days is approximate */
    case Approximate = 'approximate';
    /** Something of the web could not be read, so there may be activities missing */
    case MayBeIncomplete = 'may_be_incomplete';
}
