<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use Modules\ActivityReport\Application\DTOs\EditableSettingsDTO;
use Modules\ActivityReport\Domain\Exceptions\SettingsChangedException;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Domain\Settings\ReportSettings;

/**
 * The settings of the module, read from the table each time: never from the cache nor from what a queue
 * worker had when it started. Who may change them is decided by the page.
 */
interface ReportSettingsServiceInterface
{
    /**
     * @throws UnusableSettingsException when what is stored is no good; never the defaults in its place
     */
    public function current(): ReportSettings;

    public function forEditing(): EditableSettingsDTO;

    /**
     * @param  string  $version  the one of the settings the change was made on
     *
     * @throws SettingsChangedException when they are not the ones stored any more
     */
    public function save(ReportSettings $settings, string $version): void;
}
