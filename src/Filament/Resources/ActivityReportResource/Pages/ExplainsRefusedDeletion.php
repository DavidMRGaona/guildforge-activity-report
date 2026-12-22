<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use Filament\Notifications\Notification;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\ReportTexts;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * Says why «Borrar» does nothing when the report changed since the page was drawn: it started to
 * be generated, or somebody else deleted it. Filament hides the action by then and closes its
 * dialog without a word. Only a notice: the policy and the service refuse on their own, and
 * whoever lost the permission is left to them.
 */
trait ExplainsRefusedDeletion
{
    /**
     * The context of the deletion whose dialog was open when the request arrived
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $openDeletion = null;

    /**
     * Livewire's hook: read here because Filament forgets the dialog of a hidden action before the
     * call that confirms it runs
     */
    public function hydrateExplainsRefusedDeletion(): void
    {
        $mounted = array_last($this->mountedActions ?? []);

        if (is_array($mounted) && ($mounted['name'] ?? null) === 'delete') {
            $this->openDeletion = (array) ($mounted['context'] ?? []);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     */
    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        if ($name === 'delete' && $this->explainRefusedDeletion($context)) {
            return null;
        }

        return parent::mountAction($name, $arguments, $context);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function callMountedAction(array $arguments = []): mixed
    {
        if ($this->openDeletion !== null && $this->explainRefusedDeletion($this->openDeletion)) {
            return null;
        }

        return parent::callMountedAction($arguments);
    }

    /**
     * The id of the report «Borrar» is about, given the context Filament keeps of the action
     *
     * @param  array<array-key, mixed>  $context
     */
    abstract protected function deletedReportId(array $context): ?string;

    /**
     * @param  array<array-key, mixed>  $context
     */
    private function explainRefusedDeletion(array $context): bool
    {
        $id = $this->deletedReportId($context);

        if ($id === null || ! ActivityReportResource::canViewAny()) {
            return false;
        }

        $report = ActivityReportModel::query()->find($id);

        if (! $report instanceof ActivityReportModel) {
            // Gone, as asked
            Notification::make()->success()->title(__('filament-actions::delete.single.notifications.deleted.title'))->send();

            return true;
        }

        if ($report->status->isDeletable()) {
            return false;
        }

        Notification::make()->danger()->title(ReportTexts::text('delete.refused'))->send();

        return true;
    }
}
