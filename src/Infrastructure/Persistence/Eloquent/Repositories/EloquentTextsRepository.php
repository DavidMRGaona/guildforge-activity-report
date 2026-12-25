<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories;

use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportTextsModel;

final readonly class EloquentTextsRepository implements TextsRepositoryInterface
{
    public function of(string $reportId): BoardTexts
    {
        $model = ActivityReportTextsModel::query()->find($reportId);

        return $model instanceof ActivityReportTextsModel ? new BoardTexts(
            $model->introduction,
            array_map(static fn (array $section): TextSection => new TextSection($section['title'], $section['body'], $section['in_external'], $section['in_members']), $model->sections),
            new Signature($model->signature_roles, $model->signature_place, $model->signature_day?->toDateTimeImmutable()),
            $model->revision,
        ) : new BoardTexts;
    }

    public function save(string $reportId, BoardTexts $texts): void
    {
        ActivityReportTextsModel::query()->findOrNew($reportId)->forceFill([
            'report_id' => $reportId,
            'introduction' => $texts->introduction,
            'sections' => array_map(static fn (TextSection $section): array => [
                'title' => $section->title,
                'body' => $section->body,
                'in_external' => $section->inExternal,
                'in_members' => $section->inMembers,
            ], $texts->sections),
            'signature_roles' => $texts->signature->roles,
            'signature_place' => $texts->signature->place,
            'signature_day' => $texts->signature->day?->format('Y-m-d'),
            'revision' => $texts->revision,
        ])->save();
    }
}
