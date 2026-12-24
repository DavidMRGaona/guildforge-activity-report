<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\ValueObjects;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;

/**
 * A generation under way. Its id tells it from any other of the same report, so a late or repeated
 * job never writes over a newer one.
 */
final readonly class Generation
{
    /**
     * The queue may be busy or stopped for a while before the job is taken. Giving up costs nothing
     * but asking again: the late job finds that it is no longer the one.
     */
    public const int MAX_WAIT_MINUTES = 120;

    /**
     * Since the last try began, and longer than one may take: a try whose process dies is taken again
     * by the queue, which starts this over.
     */
    public const int MAX_RUN_MINUTES = 30;

    public function __construct(
        public string $id,
        public DateTimeImmutable $requestedAt,
        public ?DateTimeImmutable $startedAt = null,
    ) {}

    /**
     * The same of a report that is being generated, which without a generation will never end either
     */
    public static function problemOf(?self $generation, DateTimeImmutable $now): ?GenerationProblem
    {
        return $generation instanceof self ? $generation->problemAt($now) : GenerationProblem::NeverStarted;
    }

    public function startedAt(DateTimeImmutable $now): self
    {
        return new self($this->id, $this->requestedAt, $now);
    }

    /**
     * Why it will never end; null while it still may
     */
    public function problemAt(DateTimeImmutable $now): ?GenerationProblem
    {
        if ($this->startedAt instanceof DateTimeImmutable) {
            return $this->startedAt <= $now->modify('-'.self::MAX_RUN_MINUTES.' minutes') ? GenerationProblem::Interrupted : null;
        }

        return $this->requestedAt <= $now->modify('-'.self::MAX_WAIT_MINUTES.' minutes') ? GenerationProblem::NeverStarted : null;
    }
}
