<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\DTOs;

use Modules\ActivityReport\Domain\Settings\ReportSettings;

/**
 * The settings to look at and change
 */
final readonly class EditableSettingsDTO
{
    /**
     * @param  bool  $isUsable  whether they are as stored; if not, what could not be read is the default
     * @param  string  $version  of what is stored, to save only over it
     */
    public function __construct(
        public ReportSettings $settings,
        public bool $isUsable,
        public string $version,
    ) {}
}
