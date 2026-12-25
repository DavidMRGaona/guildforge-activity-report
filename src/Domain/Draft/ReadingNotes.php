<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\Authorization\Enums\MemberHistoryGap;

/**
 * What the web could and could not answer, to be said next to the figures
 */
final readonly class ReadingNotes
{
    /**
     * @param  list<SourceAnswer>  $sources
     * @param  list<string>  $unavailableModules  should be running and are not, or cannot be asked; by the name people read, as all of them
     * @param  bool  $modulesUnreadable  nobody can tell which modules should be running
     * @param  list<string>  $inactiveModules  installed and turned off, or refused by the core
     * @param  list<string>  $uninstalledModules
     * @param  bool  $membershipUnreadable  who was a member at some activity could not be read
     * @param  bool  $membershipApproximate  who was a member at some activity is approximate
     * @param  list<MemberHistoryGap>  $membershipGaps  why who was a member some day is not known
     */
    public function __construct(
        public array $sources = [],
        public array $unavailableModules = [],
        public bool $modulesUnreadable = false,
        public array $inactiveModules = [],
        public array $uninstalledModules = [],
        public bool $membershipUnreadable = false,
        public bool $membershipApproximate = false,
        public array $membershipGaps = [],
    ) {}
}
