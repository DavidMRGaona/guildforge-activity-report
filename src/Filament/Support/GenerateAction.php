<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\GenerationUnavailableException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * «Generar», and «Regenerar» once it has been. The policy is asked to show it and again to run it, and
 * the service decides what the report allows: whoever arrives late is told why nothing happens.
 */
final class GenerateAction
{
    public const string NAME = 'generate';

    public static function make(): Action
    {
        return Action::make(self::NAME)
            ->label(static fn (ActivityReportModel $record): string => DraftTexts::text($record->generated_at === null ? 'actions.generate' : 'actions.regenerate'))
            ->icon('heroicon-o-arrow-path')
            ->authorize('generate')
            ->requiresConfirmation()
            // The first time there is nothing to warn about
            ->modalHidden(static fn (ActivityReportModel $record): bool => $record->generated_at === null && ! self::isImpersonating())
            ->modalHeading(static fn (): string => DraftTexts::text(self::isImpersonating() ? 'notifications.impersonating' : 'actions.regenerate_heading'))
            ->modalDescription(static fn (): string => DraftTexts::text(self::isImpersonating() ? 'notifications.impersonating_body' : 'actions.regenerate_description'))
            ->modalSubmitActionLabel(DraftTexts::text('actions.regenerate'))
            // Said in the dialog itself, which has nothing to press: a notification of the panel goes
            // through the cache, and an impersonation keeps none from one request to the next
            ->modalSubmitAction(static fn (Action $action): Action|false => self::isImpersonating() ? false : $action)
            ->action(static function (Action $action, ActivityReportModel $record): void {
                try {
                    resolve(ReportGenerationServiceInterface::class)->request($record->id);
                } catch (ReportLockedException $refused) {
                    self::notify($refused->status === ReportStatus::Generating ? 'already_generating' : 'not_a_draft')->warning()->send();

                    return;
                } catch (GenerationUnavailableException $refused) {
                    self::notify($refused->impersonating ? 'impersonating' : 'not_queued', withBody: true)->danger()->persistent()->send();

                    return;
                } catch (ActivityReportNotFoundException) {
                    self::notify('gone')->warning()->send();

                    return;
                }

                // A queue that runs jobs at once has already ended
                if ($record->refresh()->status === ReportStatus::Generating) {
                    self::notify('started', withBody: true)->success()->send();
                }

                // The whole page again: its table of activities asks for news on its own
                $action->redirect(ActivityReportResource::getUrl('view', ['record' => $record]));
            });
    }

    private static function isImpersonating(): bool
    {
        return resolve(ImpersonationContextInterface::class)->isActive();
    }

    private static function notify(string $key, bool $withBody = false): Notification
    {
        $notification = Notification::make()->title(DraftTexts::text('notifications.'.$key));

        return $withBody ? $notification->body(DraftTexts::text('notifications.'.$key.'_body')) : $notification;
    }
}
