<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use Modules\ActivityReport\Domain\Exceptions\SettingsChangedException;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Infrastructure\Services\ReportSettingsService;
use Modules\ActivityReport\Tests\Support\RacesOnTwoConnections;
use Tests\TestCase;

/**
 * Two people saving the settings at once from the same ones. The second waits for the first and then
 * finds that they are others.
 */
final class SettingsRaceTest extends TestCase
{
    use RacesOnTwoConnections;

    private ?string $stored = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The tables of the core are not in the schema of the race
        $settings = $this->createStub(SettingsServiceInterface::class);
        $settings->method('getStored')->willReturnCallback(fn (): ?string => $this->stored);
        $modules = $this->createStub(ModuleManagerServiceInterface::class);
        $modules->method('updateSettings')->willReturnCallback(function (ModuleName $module, array $values): void {
            $this->stored = json_encode($values, JSON_THROW_ON_ERROR);
        });
        $this->app->instance(SettingsServiceInterface::class, $settings);
        $this->app->instance(ModuleManagerServiceInterface::class, $modules);
        $this->setUpRace();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();

        parent::tearDown();
    }

    public function test_the_second_does_not_write_over_the_first(): void
    {
        $service = $this->app->make(ReportSettingsService::class);
        $version = $service->forEditing()->version;
        $second = static fn () => $service->save(new ReportSettings(startMonth: 9), $version);

        $this->secondWaitsForFirst(
            static fn () => $service->save(new ReportSettings(startMonth: 7), $version),
            $second,
            '/^(insert into "activity_report_locks" .* on conflict do nothing|select .* from "activity_report_locks" .* for update)$/',
        );

        try {
            $second();
            $this->fail('The second write should be refused');
        } catch (SettingsChangedException) {
            $this->assertSame(7, $service->current()->startMonth);
        }
    }
}
