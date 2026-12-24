<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Services\EventParticipantsInterface;

/**
 * Who attended each event; nobody unless said
 */
final class FakeEventParticipants implements EventParticipantsInterface
{
    /** @var array<string, EventParticipantsResultDTO> */
    public array $events = [];

    /** @var list<string> */
    public array $asked = [];

    public function participantsOf(string $eventId): EventParticipantsResultDTO
    {
        $this->asked[] = $eventId;

        return $this->events[$eventId] ?? EventParticipantsResultDTO::read([], []);
    }
}
