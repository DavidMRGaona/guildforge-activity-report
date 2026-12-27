<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use DateTimeImmutable;

/**
 * How much there was in the period of what the modules count (surveys, messages, bookings), only totals.
 * What could not be asked is kept here and not in ReadingNotes, which the external edition reads: a notice
 * there would tell of something it does not have.
 */
final readonly class InternalLife
{
    /**
     * @param  list<InternalSource>  $sources
     * @param  list<string>  $unavailableModules  may count something and could not be asked, by the name people read
     * @param  bool  $modulesUnreadable  nobody can tell which modules should be running
     */
    public function __construct(
        public array $sources = [],
        public array $unavailableModules = [],
        public bool $modulesUnreadable = false,
    ) {}

    public function of(string $type): ?InternalSource
    {
        return array_find($this->sources, static fn (InternalSource $source): bool => $source->type === $type);
    }

    /**
     * @return list<InternalSource>
     */
    public function unread(): array
    {
        return array_values(array_filter($this->sources, static fn (InternalSource $source): bool => ! $source->isRead));
    }

    /**
     * @return array{sources: list<array{type: string, label: string, is_read: bool, read_at: string|null, totals: list<array{key: string, label: string, count: int}>|null}>, unavailable_modules: list<string>, modules_unreadable: bool}
     */
    public function toArray(): array
    {
        return [
            'sources' => array_map(static fn (InternalSource $source): array => [
                'type' => $source->type,
                'label' => $source->label,
                'is_read' => $source->isRead,
                'read_at' => $source->readAt?->format(DATE_ATOM),
                'totals' => $source->totals === null ? null : array_map(static fn (InternalTotal $total): array => ['key' => $total->key, 'label' => $total->label, 'count' => $total->count], $source->totals),
            ], $this->sources),
            'unavailable_modules' => $this->unavailableModules,
            'modules_unreadable' => $this->modulesUnreadable,
        ];
    }

    /**
     * @param  array{sources: list<array{type: string, label: string, is_read: bool, read_at: string|null, totals: list<array{key: string, label: string, count: int}>|null}>, unavailable_modules: list<string>, modules_unreadable: bool}  $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self(
            array_map(static fn (array $source): InternalSource => new InternalSource(
                $source['type'],
                $source['label'],
                $source['is_read'],
                $source['read_at'] === null ? null : new DateTimeImmutable($source['read_at']),
                $source['totals'] === null ? null : array_map(static fn (array $total): InternalTotal => new InternalTotal($total['key'], $total['label'], $total['count']), $source['totals']),
            ), $stored['sources']),
            $stored['unavailable_modules'],
            $stored['modules_unreadable'],
        );
    }
}
