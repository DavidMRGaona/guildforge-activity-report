<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use JsonSerializable;
use LogicException;

/**
 * Who took part in something, only while the figures are worked out: accounts by id, how many people
 * without an account and how many nobody can identify any more. The ids are never stored, logged,
 * queued nor cached: dumping this hides them, and it refuses to be serialized.
 */
final readonly class People implements JsonSerializable
{
    /** @var list<string> each once */
    public array $accounts;

    /**
     * @param  list<string>  $accounts
     */
    public function __construct(
        #[\SensitiveParameter]
        array $accounts = [],
        public int $guests = 0,
        public int $unidentified = 0,
    ) {
        $this->accounts = array_values(array_unique(array_map(strtolower(...), $accounts)));
    }

    public function withoutAccount(): int
    {
        return $this->guests + $this->unidentified;
    }

    public function count(): int
    {
        return count($this->accounts) + $this->withoutAccount();
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('Who took part is never stored: keep the figures.');
    }

    /**
     * @param  array<mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Who took part is never stored: keep the figures.');
    }

    /**
     * @return never
     */
    public function jsonSerialize(): mixed
    {
        throw new LogicException('Who took part is never stored: keep the figures.');
    }

    /**
     * @return array<string, int|string>
     */
    public function __debugInfo(): array
    {
        return [
            'accounts' => sprintf('[%d hidden]', count($this->accounts)),
            'guests' => $this->guests,
            'unidentified' => $this->unidentified,
        ];
    }
}
