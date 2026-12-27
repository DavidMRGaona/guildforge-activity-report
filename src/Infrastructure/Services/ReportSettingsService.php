<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\DTOs\EditableSettingsDTO;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\InvalidSettingsException;
use Modules\ActivityReport\Domain\Exceptions\SettingsChangedException;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\ReportPeriodLock;

/**
 * They are in the row the core keeps for the module and goes with it, written through the core's own
 * service so the rest of the site sees them
 */
final readonly class ReportSettingsService implements ReportSettingsServiceInterface
{
    private const string MODULE = 'activity-report';

    private const string STORED_KEY = 'module_settings:'.self::MODULE;

    public function __construct(
        private SettingsServiceInterface $settings,
        private ModuleManagerServiceInterface $modules,
        private ReportPeriodLock $lock,
    ) {}

    public function current(): ReportSettings
    {
        return $this->usable($this->stored()) ?? throw UnusableSettingsException::create();
    }

    public function forEditing(): EditableSettingsDTO
    {
        $stored = $this->stored();
        $usable = $this->usable($stored);

        return new EditableSettingsDTO(
            $usable ?? ReportSettings::whatCanBeRead($this->decoded($stored) ?? []),
            $usable instanceof ReportSettings,
            $this->version($stored),
        );
    }

    public function save(ReportSettings $settings, string $version): void
    {
        DB::transaction(function () use ($settings, $version): void {
            // Reports are created holding it too, so none is with half of the old ones
            $this->lock->acquire();
            $stored = $this->stored();

            if ($this->version($stored) !== $version) {
                throw SettingsChangedException::sinceTheyWereRead();
            }

            // Over what is stored, so what this release does not know is kept
            $this->modules->updateSettings(new ModuleName(self::MODULE), [
                ...array_filter($this->decoded($stored) ?? [], is_string(...), ARRAY_FILTER_USE_KEY),
                ...$settings->toStored(),
            ]);
        });
    }

    private function usable(?string $stored): ?ReportSettings
    {
        $decoded = $this->decoded($stored);

        try {
            return $decoded === null ? null : ReportSettings::fromStored($decoded);
        } catch (InvalidSettingsException) {
            return null;
        }
    }

    private function stored(): ?string
    {
        $stored = $this->settings->getStored(self::STORED_KEY);

        return is_scalar($stored) ? (string) $stored : null;
    }

    /**
     * Nothing stored is nothing in it; null when it is no object
     *
     * @return array<array-key, mixed>|null
     */
    private function decoded(?string $stored): ?array
    {
        $decoded = json_decode($stored ?? '{}', true);

        return is_array($decoded) && ($decoded === [] || ! array_is_list($decoded)) ? $decoded : null;
    }

    private function version(?string $stored): string
    {
        return hash('sha256', $stored ?? '');
    }
}
