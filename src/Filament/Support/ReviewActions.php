<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityChangedException;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers\ActivitiesRelationManager;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;

/**
 * What the board does to the activities of a report. Shown while the report is a draft; the service decides
 * again, and whoever arrives late is told why nothing was saved instead of seeing the dialog close.
 */
final class ReviewActions
{
    public const string CORRECT = 'correct';

    public const string CHANGE = 'changeByHand';

    public const string ADD = 'addByHand';

    public const string HIDE = 'hide';

    public const string SHOW = 'show';

    public const string KEEP = 'keep';

    public const string LET_GO = 'letGo';

    public const string DELETE = 'deleteByHand';

    /**
     * @return list<Action> of a row, in the order of its menu
     */
    public static function ofRow(): array
    {
        return [self::correct(), self::change(), self::keep(), self::letGo(), self::hide(), self::show(), self::delete()];
    }

    public static function add(): Action
    {
        return self::action(self::ADD, 'heroicon-o-plus')
            ->visible(self::isOpenOr(static fn (): bool => true))
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(self::text('addByHand_help'))
            ->schema(ReviewFields::byHand())
            ->modalSubmitActionLabel(self::text('add'))
            ->action(static function (ActivitiesRelationManager $livewire, array $data): void {
                self::run($livewire, static fn (ActivityReviewServiceInterface $reviews): string => $reviews->addByHand($livewire->reportId(), ReviewFields::readByHand($data)), 'added');
            });
    }

    private static function correct(): Action
    {
        return self::form(self::CORRECT)
            ->visible(self::isOpenOr(static fn (ReviewedActivity $activity): bool => ! $activity->isByHand()))
            ->modalDescription(self::text('correct_help'))
            ->schema(static fn (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire): array => ($activity = $livewire->activity($record)) instanceof ReviewedActivity ? ReviewFields::ofTheWeb($activity) : [])
            ->action(static function (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire, array $data): void {
                self::run($livewire, static fn (ActivityReviewServiceInterface $reviews) => $reviews->correct($record->report_id, $record->id, self::version($data), ReviewFields::read($data)), 'saved');
            });
    }

    private static function change(): Action
    {
        return self::form(self::CHANGE)
            ->visible(self::isOpenOr(static fn (ReviewedActivity $activity): bool => $activity->isByHand()))
            ->schema(ReviewFields::byHand())
            ->action(static function (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire, array $data): void {
                self::run($livewire, static fn (ActivityReviewServiceInterface $reviews) => $reviews->changeByHand($record->report_id, $record->id, self::version($data), ReviewFields::readByHand($data)), 'saved');
            });
    }

    private static function hide(): Action
    {
        return self::atOnce(self::HIDE, 'heroicon-o-eye-slash', static fn (ReviewedActivity $activity): bool => ! $activity->isHidden, static fn (ActivityReviewServiceInterface $reviews, ActivityReportActivityModel $row, string $version) => $reviews->hide($row->report_id, $row->id, $version), 'hidden');
    }

    private static function show(): Action
    {
        return self::atOnce(self::SHOW, 'heroicon-o-arrow-uturn-left', static fn (ReviewedActivity $activity): bool => $activity->review->isHidden, static fn (ActivityReviewServiceInterface $reviews, ActivityReportActivityModel $row, string $version) => $reviews->hide($row->report_id, $row->id, $version, false), 'shown');
    }

    private static function keep(): Action
    {
        return self::atOnce(self::KEEP, 'heroicon-o-bookmark', static fn (ReviewedActivity $activity): bool => $activity->canBeKept() && ! $activity->isKept(), static fn (ActivityReviewServiceInterface $reviews, ActivityReportActivityModel $row, string $version) => $reviews->keep($row->report_id, $row->id, $version), 'kept')
            ->tooltip(self::text('keep_help'));
    }

    private static function letGo(): Action
    {
        return self::atOnce(self::LET_GO, 'heroicon-o-bookmark-slash', static fn (ReviewedActivity $activity): bool => $activity->isKept(), static fn (ActivityReviewServiceInterface $reviews, ActivityReportActivityModel $row, string $version) => $reviews->keep($row->report_id, $row->id, $version, false), 'let_go');
    }

    /**
     * It cannot be undone: a dialog with a box to tick
     */
    private static function delete(): Action
    {
        return self::action(self::DELETE, 'heroicon-o-trash')
            ->color('danger')
            ->visible(self::isOpenOr(static fn (ReviewedActivity $activity): bool => $activity->isByHand()))
            ->requiresConfirmation()
            // Its name as it is now, which is what is deleted
            ->modalHeading(static fn (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire): HtmlString => ActivityTexts::wrapped(DraftTexts::text('activities.actions.deleteByHand_heading', ['activity' => $livewire->activity($record)->facts->title ?? ''])))
            ->modalDescription(self::text('deleteByHand_help'))
            ->modalSubmitActionLabel(self::text('deleteByHand'))
            ->fillForm(static fn (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire): array => [ReviewFields::VERSION => $livewire->version($record)])
            ->schema([
                Hidden::make(ReviewFields::VERSION),
                Checkbox::make('confirmation')
                    ->label(self::text('delete_confirmation'))
                    ->accepted()
                    ->required()
                    ->validationMessages(array_fill_keys(['accepted', 'required'], self::text('delete_confirmation_missing'))),
            ])
            ->action(static function (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire, array $data): void {
                self::run($livewire, static fn (ActivityReviewServiceInterface $reviews) => $reviews->deleteByHand($record->report_id, $record->id, self::version($data)), 'deleted');
            });
    }

    private static function form(string $name): Action
    {
        return self::action($name, 'heroicon-o-pencil-square')
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(static fn (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire): HtmlString => ActivityTexts::wrapped($livewire->activity($record)->facts->title ?? ''))
            ->fillForm(static fn (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire): array => ($activity = $livewire->activity($record)) instanceof ReviewedActivity
                ? ReviewFields::fill($activity, $livewire->version($record))
                : [])
            ->modalSubmitActionLabel(self::text('save'));
    }

    /**
     * Undone with its opposite, so it asks nothing. It takes away nothing anybody wrote: the version is
     * the one there is on pressing it.
     *
     * @param  Closure(ReviewedActivity): bool  $isOffered
     * @param  Closure(ActivityReviewServiceInterface, ActivityReportActivityModel, string): void  $write
     */
    private static function atOnce(string $name, string $icon, Closure $isOffered, Closure $write, string $done): Action
    {
        return self::action($name, $icon)
            ->visible(self::isOpenOr($isOffered))
            ->action(static function (ActivityReportActivityModel $record, ActivitiesRelationManager $livewire) use ($write, $done): void {
                self::run($livewire, static function (ActivityReviewServiceInterface $reviews) use ($livewire, $record, $write): void {
                    $write($reviews, $record, (string) $livewire->version($record));
                }, $done);
            });
    }

    private static function action(string $name, string $icon): Action
    {
        return Action::make($name)
            ->label(self::text($name))
            ->icon($icon)
            ->color('gray')
            ->authorize(static fn (ActivitiesRelationManager $livewire): bool => $livewire->mayReview());
    }

    /**
     * Shown for a draft. With its dialog open it stays, or Filament would close it without a word when the
     * report started to be generated meanwhile: the service refuses and says why.
     *
     * @param  Closure(ReviewedActivity): bool  $isOffered
     */
    private static function isOpenOr(Closure $isOffered): Closure
    {
        return static function (Action $action, ActivitiesRelationManager $livewire, ?ActivityReportActivityModel $record) use ($isOffered): bool {
            $open = array_last($livewire->mountedActions ?? []);

            if (is_array($open) && ($open['name'] ?? null) === $action->getName() && ($open['context']['recordKey'] ?? null) === $record?->id) {
                return true;
            }

            if (! $livewire->isReviewable()) {
                return false;
            }

            $activity = $record instanceof ActivityReportActivityModel ? $livewire->activity($record) : null;

            return ! $record instanceof ActivityReportActivityModel || ($activity instanceof ReviewedActivity && $isOffered($activity));
        };
    }

    /**
     * @param  Closure(ActivityReviewServiceInterface): mixed  $write
     */
    private static function run(ActivitiesRelationManager $livewire, Closure $write, string $done): void
    {
        // Asked now and not remembered, whatever was shown
        abort_unless(ActivityReportResource::canViewAny(), 403);

        try {
            $write(resolve(ActivityReviewServiceInterface::class));
        } catch (InvalidCorrectionException $refused) {
            // As Filament does with its own rules: the field may be out of sight in the dialog
            $livewire->dispatch('form-validation-error', livewireId: $livewire->getId());

            throw ValidationException::withMessages([
                'mountedActions.'.array_key_last($livewire->mountedActions ?? []).'.data.'.ReviewFields::about($refused->problem) => ReviewFields::text('problems.'.$refused->problem->value),
            ]);
        } catch (ActivityChangedException) {
            self::refuse($livewire, 'changed');
        } catch (ReportLockedException $refused) {
            self::refuse($livewire, $refused->status === ReportStatus::Generating ? 'generating' : 'closed');
        } catch (ActivityReportNotFoundException) {
            self::refuse($livewire, 'gone');
        }

        $livewire->reviewChanged();
        Notification::make()->success()->title(self::text('done.'.$done))->body($done === 'kept' ? self::text('keep_help') : null)->send();
    }

    /**
     * The dialog stays open, so what was written can still be copied
     */
    private static function refuse(ActivitiesRelationManager $livewire, string $why): never
    {
        $livewire->reviewChanged();
        Notification::make()->danger()->persistent()->title(self::text('refused.'.$why))->body(self::text('refused.'.$why.'_help'))->send();
        throw new Halt;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function version(array $data): string
    {
        return is_string($data[ReviewFields::VERSION] ?? null) ? $data[ReviewFields::VERSION] : '';
    }

    private static function text(string $key): string
    {
        return DraftTexts::text('activities.actions.'.$key);
    }
}
