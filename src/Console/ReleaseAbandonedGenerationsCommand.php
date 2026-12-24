<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Console;

use Illuminate\Console\Command;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;

/**
 * No report stays «generating» for ever: a job that is lost, or whose process dies, tells nobody
 */
final class ReleaseAbandonedGenerationsCommand extends Command
{
    protected $signature = 'activity-report:release-abandoned-generations';

    protected $description = 'Turn back into drafts the activity reports whose generation will never end';

    public function handle(ReportGenerationServiceInterface $generations): int
    {
        $this->info(sprintf('Released: %d', $generations->releaseAbandoned()));

        return self::SUCCESS;
    }
}
