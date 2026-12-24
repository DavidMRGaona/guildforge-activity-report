<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use App\Domain\PeriodActivities\PeriodActivityAccess;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;

/**
 * What the board writes over what the web says of an activity, each field on its own. Null is not
 * corrected, so the value of the web holds; a 0 is a correction. The description is only the board's:
 * the web gives none.
 */
final readonly class Corrections
{
    public ?string $title;

    public ?string $place;

    public ?string $description;

    /**
     * @throws InvalidCorrectionException
     */
    public function __construct(
        ?string $title = null,
        ?string $place = null,
        ?string $description = null,
        public ?AttendanceCorrection $attendance = null,
        public ?int $volunteers = null,
        public ?PeriodActivityAccess $access = null,
        public ?int $memberCents = null,
        public ?int $nonMemberCents = null,
    ) {
        if (min($volunteers ?? 0, $memberCents ?? 0, $nonMemberCents ?? 0) < 0) {
            throw InvalidCorrectionException::because(CorrectionProblem::Negative);
        }

        $this->title = $this->text($title);
        $this->place = $this->text($place);
        $this->description = $this->text($description);
    }

    /**
     * The ones that go over a value of the web
     *
     * @return list<CorrectedField>
     */
    public function fields(): array
    {
        return array_values(array_filter(CorrectedField::cases(), fn (CorrectedField $field): bool => match ($field) {
            CorrectedField::Title => $this->title,
            CorrectedField::Place => $this->place,
            CorrectedField::Attendance => $this->attendance,
            CorrectedField::Volunteers => $this->volunteers,
            CorrectedField::Access => $this->access,
            CorrectedField::MemberPrice => $this->memberCents,
            CorrectedField::NonMemberPrice => $this->nonMemberCents,
        } !== null));
    }

    /**
     * Without what would show nothing: only blanks is nothing written
     */
    private function text(?string $text): ?string
    {
        $text = mb_trim((string) $text);

        return $text === '' ? null : $text;
    }
}
