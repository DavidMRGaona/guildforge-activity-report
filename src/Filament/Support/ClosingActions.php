<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\UnorderedList;
use Filament\Support\Enums\Width;
use Illuminate\Support\HtmlString;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotClosedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * «Cerrar» and «Reabrir». The dialog says what would stay as it is, or why it cannot be closed yet, and the
 * service decides again with the row of the report held: whoever arrives late is told why nothing happens.
 */
final class ClosingActions
{
    public const string CLOSE = 'closeReport';

    public const string REOPEN = 'reopenReport';

    private const string VERSION = 'version';

    public static function close(): Action
    {
        return self::action(self::CLOSE, 'heroicon-o-lock-closed', ReportStatus::Draft)
            ->modalHeading(static fn (ViewActivityReport $livewire): string => self::text($livewire->closingProspect()->blocker instanceof ClosingBlocker ? 'blocked_heading' : 'close_heading'))
            ->modalDescription(static fn (ViewActivityReport $livewire): string => ($blocker = $livewire->closingProspect()->blocker) instanceof ClosingBlocker
                ? DraftTexts::text('closing.blocked.'.$blocker->value, ['date' => DraftTexts::moment($livewire->closingProspect()->generatedAt)])
                : self::text('close_description'))
            ->fillForm(static fn (ViewActivityReport $livewire): array => [self::VERSION => $livewire->closingProspect()->version])
            ->schema(static fn (ActivityReportModel $record, ViewActivityReport $livewire): array => [Hidden::make(self::VERSION), ...self::notices($record, $livewire), ...self::deletion($livewire)])
            // With nothing to press: called anyway, the service refuses too
            ->modalSubmitAction(static fn (Action $action, ViewActivityReport $livewire): Action|false => $livewire->closingProspect()->blocker instanceof ClosingBlocker ? false : $action)
            ->modalSubmitActionLabel(self::text('close'))
            ->modalCancelActionLabel(static fn (ViewActivityReport $livewire): ?string => $livewire->closingProspect()->blocker instanceof ClosingBlocker ? self::text('understood') : null)
            ->action(static function (Action $action, ActivityReportModel $record, array $data): void {
                $version = is_string($data[self::VERSION] ?? null) ? $data[self::VERSION] : '';
                self::run($action, $record, static fn (ReportClosingServiceInterface $closing) => $closing->close($record->id, $version), 'closed');
            });
    }

    /**
     * What was final can change again: a dialog with a box to tick
     */
    public static function reopen(): Action
    {
        return self::action(self::REOPEN, 'heroicon-o-lock-open', ReportStatus::Closed)
            ->modalHeading(self::text('reopen_heading'))
            ->modalDescription(self::text('reopen_description'))
            ->schema([self::confirmation('reopen_confirmation')])
            ->modalSubmitActionLabel(self::text('reopen'))
            ->action(static function (Action $action, ActivityReportModel $record): void {
                self::run($action, $record, static fn (ReportClosingServiceInterface $closing) => $closing->reopen($record->id), 'reopened');
            });
    }

    /**
     * Shown in one status. With its dialog open it stays, or Filament would close it without a word when the
     * report changed meanwhile.
     */
    private static function action(string $name, string $icon, ReportStatus $status): Action
    {
        return Action::make($name)
            ->label(self::text($name === self::CLOSE ? 'close' : 'reopen'))
            ->icon($icon)
            ->color('gray')
            ->authorize(static fn (): bool => ActivityReportResource::canViewAny())
            ->visible(static function (ActivityReportModel $record, ViewActivityReport $livewire) use ($name, $status): bool {
                $open = array_last($livewire->mountedActions ?? []);

                return $record->status === $status || (is_array($open) && ($open['name'] ?? null) === $name);
            })
            ->modalWidth(Width::TwoExtraLarge);
    }

    /**
     * @return list<Component>
     */
    private static function notices(ActivityReportModel $record, ViewActivityReport $livewire): array
    {
        $prospect = $livewire->closingProspect();
        $notices = $prospect->blocker instanceof ClosingBlocker ? [] : ClosingNotices::of($record, $prospect);

        return $notices === [] ? [] : [
            Callout::make(self::text('notices_heading'))->description(self::text('notices_description'))->warning(),
            UnorderedList::make(array_map(ActivityTexts::wrapped(...), $notices))->columns(1),
        ];
    }

    /**
     * What closing it deletes, with a box to tick: it cannot be undone. Nothing when there is nothing to delete.
     *
     * @return list<Component>
     */
    private static function deletion(ViewActivityReport $livewire): array
    {
        $prospect = $livewire->closingProspect();
        $going = $prospect->blocker instanceof ClosingBlocker ? [] : $prospect->going();

        if ($going === []) {
            return [];
        }

        $isAny = static fn (Closure $passes): bool => array_any($going, $passes);

        return [
            Callout::make(DraftTexts::choice('closing.deletion', count($going)))
                ->description(implode(' ', array_filter([
                    DraftTexts::choice('closing.deletion_help', count($going)),
                    $isAny(static fn (ReviewedActivity $activity): bool => $activity->isReplaced) ? self::text('deletion_replaced') : null,
                    $isAny(static fn (ReviewedActivity $activity): bool => $activity->review->holdsBack()) ? self::text('deletion_held_back') : null,
                    $isAny(static fn (ReviewedActivity $activity): bool => $activity->canBeKept()) ? self::text('deletion_keep') : null,
                ])))
                // Not `danger()`, which a screen reader is told as an error
                ->icon('heroicon-o-trash')
                ->warning(),
            Html::make(self::named($going)),
            self::confirmation('deletion_confirmation'),
        ];
    }

    /**
     * Every one, since none can be recovered, with its day to tell two of the same name. Many scroll in their
     * own box, with the keyboard too, and the box to tick stays at hand.
     *
     * @param  list<ReviewedActivity>  $activities
     */
    private static function named(array $activities): HtmlString
    {
        usort($activities, static fn (ReviewedActivity $a, ReviewedActivity $b): int => $a->facts->startsAt <=> $b->facts->startsAt);
        $items = array_map(static fn (ReviewedActivity $activity): string => '<li>'.e($activity->facts->title.' ('.DraftTexts::moment($activity->facts->startsAt).')').'</li>', $activities);

        return new HtmlString(
            '<div role="region" tabindex="0" aria-label="'.e(self::text('deletion_list')).'" style="max-height: 14rem; overflow-y: auto; overflow-wrap: anywhere">'
            .'<ul style="list-style: disc; padding-inline-start: 1.25rem; font-size: 0.875rem; line-height: 1.5">'.implode('', $items).'</ul></div>',
        );
    }

    private static function confirmation(string $label): Checkbox
    {
        return Checkbox::make('confirmation')
            ->label(self::text($label))
            ->accepted()
            ->required()
            ->validationMessages(array_fill_keys(['accepted', 'required'], self::text($label.'_missing')));
    }

    /**
     * @param  Closure(ReportClosingServiceInterface): mixed  $write
     */
    private static function run(Action $action, ActivityReportModel $record, Closure $write, string $done): void
    {
        $refused = null;

        try {
            $write(resolve(ReportClosingServiceInterface::class));
        } catch (ReportChangedException) {
            $refused = 'changed';
        } catch (ReportNotReadyException) {
            $refused = 'not_ready';
        } catch (ReportLockedException $exception) {
            $refused = $exception->status === ReportStatus::Generating ? 'generating' : 'already_closed';
        } catch (ReportNotClosedException) {
            $refused = 'already_open';
        } catch (ActivityReportNotFoundException) {
            Notification::make()->warning()->title(DraftTexts::text('notifications.gone'))->send();
            $action->redirect(ActivityReportResource::getUrl('index'));

            return;
        }

        $refused === null
            ? Notification::make()->success()->title(self::text('done.'.$done))->send()
            : Notification::make()->warning()->persistent()->title(self::text('refused.'.$refused))->body(self::text('refused.'.$refused.'_help'))->send();

        // The whole page again: its table of activities offers other things now
        $action->redirect(ActivityReportResource::getUrl('view', ['record' => $record]));
    }

    private static function text(string $key): string
    {
        return DraftTexts::text('closing.'.$key);
    }
}
