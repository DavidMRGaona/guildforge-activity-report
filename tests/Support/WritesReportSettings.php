<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use App\Application\Services\SettingsServiceInterface;

/**
 * The settings straight in the row the core keeps for the module, right or wrong
 */
trait WritesReportSettings
{
    /**
     * @param  array<string, mixed>  $settings
     */
    protected function storeSettings(array $settings): void
    {
        $this->storeRawSettings(json_encode($settings, JSON_THROW_ON_ERROR));
    }

    protected function storeRawSettings(string $settings): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('module_settings:activity-report', $settings);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    protected function storedSettings(): ?array
    {
        $stored = $this->app->make(SettingsServiceInterface::class)->getStored('module_settings:activity-report');
        $decoded = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    protected function storedSetting(string $key): mixed
    {
        return $this->storedSettings()[$key] ?? null;
    }
}
