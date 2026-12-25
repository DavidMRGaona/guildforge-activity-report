<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\Text\LinkedPlainText;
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

        $this->title = $this->line($title);
        $this->place = $this->line($place);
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
     * On one line, without what is not seen. A blank is nothing written.
     */
    private function line(?string $text): ?string
    {
        return $this->written((string) preg_replace('/\s+/u', ' ', (string) $this->text($text)));
    }

    /**
     * Plain text with its line breaks, without control characters, direction marks nor anything else that
     * is not seen; a blank line between paragraphs at most
     */
    private function text(?string $text): ?string
    {
        $text = (string) preg_replace('/[\x{00AD}\x{200B}\x{2060}-\x{2064}\x{FEFF}]/u', '', LinkedPlainText::withoutInvisible((string) $text));
        $text = (string) preg_replace(['/[\x{2028}\x{2029}]/u', '/[ \t]+$/mu', '/\n{3,}/u'], ["\n", '', "\n\n"], $text);

        return $this->written($text);
    }

    private function written(string $text): ?string
    {
        // Joiners alone show nothing either, but between emoji they are part of them
        return preg_match('/[^\s\p{Cf}\p{Z}]/u', $text) === 1 ? mb_trim($text) : null;
    }
}
