<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Http\Controllers;

use App\Application\Spreadsheets\Services\SpreadsheetWriterInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Filament\Support\EditionSpreadsheet;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * An edition of a report as a file. By its own address and with the rules of the printed one, so it only reads
 * and needs no exception while an administrator only looks.
 */
final readonly class EditionSpreadsheetController
{
    public function __construct(
        private EditionContentsServiceInterface $editions,
        private SpreadsheetWriterInterface $writer,
    ) {}

    public function __invoke(Request $request, string $record): Response
    {
        // Whoever may not see it learns nothing, not even whether it exists
        abort_unless(Gate::allows('viewAny', ActivityReportModel::class), 403);
        abort_unless(Str::isUuid($record), 404);

        $edition = $request->query('edicion');

        try {
            // What says least, unless the other is asked for
            $contents = $this->editions->of($record, Edition::tryFrom(is_string($edition) ? $edition : '') ?? Edition::External);
        } catch (ActivityReportNotFoundException|ReportNotReadyException) {
            abort(404);
        }

        $name = EditionSpreadsheet::fileName($contents);

        return response($this->writer->write(EditionSpreadsheet::of($contents, $request->query('incluidas') === '1')), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            // For browsers that read no other name: in ASCII, where a letter may have become a slash
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, str_replace(['%', '/', '\\', '"'], '-', Str::ascii($name))),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
