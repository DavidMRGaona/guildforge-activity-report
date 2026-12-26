<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\EditionSheet;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * An edition of a report on paper: a page of the panel drawn on its own sheet, without the panel around
 * it, that the browser prints or saves as PDF. A report that is not closed says on every sheet that it is
 * a draft. It only reads, so it opens while an administrator only looks, and then says so on screen.
 *
 * The browser gets nothing but the edition: whatever has to be done before printing is said on the page of
 * the report, not here.
 */
final class PrintActivityReport extends Page
{
    protected static string $resource = ActivityReportResource::class;

    protected string $view = 'activity-report::filament.edition-print';

    #[Locked]
    public string $reportId = '';

    #[Locked]
    public string $edition = '';

    #[Locked]
    public bool $hasAnnex = false;

    /**
     * On every request, not only when it opens
     */
    public function boot(): void
    {
        // Whoever may not see it learns nothing, not even whether it exists
        abort_unless(Gate::allows('viewAny', ActivityReportModel::class), 403);
    }

    public function mount(int|string $record): void
    {
        abort_unless(is_string($record) && Str::isUuid($record), 404);

        $edition = request()->query('edicion');

        $this->reportId = $record;
        // What says least, unless the other is asked for
        $this->edition = (Edition::tryFrom(is_string($edition) ? $edition : '') ?? Edition::External)->value;
        $this->hasAnnex = request()->query('anexo') === '1';
    }

    public function render(): View
    {
        $contents = $this->contents();
        /** @var view-string $view */
        $view = $this->view;

        return view($view, [
            ...EditionSheet::of($contents, $this->hasAnnex),
            'backUrl' => ActivityReportResource::getUrl('view', ['record' => $this->reportId]),
            'editions' => array_map(fn (Edition $edition): array => [
                'label' => (string) __('activity-report::messages.draft.editions.'.$edition->value),
                'url' => $this->address($edition, $this->hasAnnex),
                'isCurrent' => $edition === $contents->edition,
            ], Edition::cases()),
            'annexes' => array_map(fn (bool $hasAnnex): array => [
                'label' => EditionSheet::text($hasAnnex ? 'toolbar.annex_with' : 'toolbar.annex_without'),
                'url' => $this->address($contents->edition, $hasAnnex),
                'isCurrent' => $hasAnnex === $this->hasAnnex,
            ], [false, true]),
            'impersonation' => $this->impersonationNotice(),
        ])->layout('activity-report::filament.print-layout', ['title' => EditionSheet::name($contents)]);
    }

    private function contents(): EditionContents
    {
        try {
            return resolve(EditionContentsServiceInterface::class)->of($this->reportId, Edition::from($this->edition));
        } catch (ActivityReportNotFoundException|ReportNotReadyException) {
            abort(404);
        }
    }

    private function address(Edition $edition, bool $hasAnnex): string
    {
        return ActivityReportResource::getUrl('print', ['record' => $this->reportId, 'edicion' => $edition->value, ...$hasAnnex ? ['anexo' => 1] : []]);
    }

    /**
     * There is no panel around the sheet to say it. Without the name of anybody, since the page may be saved.
     */
    private function impersonationNotice(): ?string
    {
        $impersonation = resolve(ImpersonationContextInterface::class);
        $mode = $impersonation->mode();

        return $impersonation->isActive() && $mode instanceof ImpersonationMode
            ? EditionSheet::text('impersonating', ['mode' => EditionSheet::text('impersonation_modes.'.$mode->value)])
            : null;
    }
}
