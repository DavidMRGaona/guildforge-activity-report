<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Draft;

use DateTimeImmutable;
use DateTimeZone;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\InternalSource;
use Modules\ActivityReport\Domain\Draft\InternalTotal;
use PHPUnit\Framework\TestCase;

final class InternalLifeTest extends TestCase
{
    /**
     * A site may change the zone it stores its instants in, and this one is in a JSON that no conversion
     * reaches
     */
    public function test_when_it_was_read_is_the_same_instant_whatever_zone_the_site_stores_in(): void
    {
        $readAt = new DateTimeImmutable('2026-06-15 10:00:00', new DateTimeZone('Europe/Madrid'));
        $life = new InternalLife([
            new InternalSource('forum.activity', 'Foro', true, $readAt, [new InternalTotal('posts', 'Mensajes', 412)]),
            new InternalSource('surveys.survey', 'Encuestas', false, null, null),
        ], ['Reservas'], true);
        $stored = json_decode((string) json_encode($life->toArray()), true);
        $before = date_default_timezone_get();

        try {
            foreach (['UTC', 'Europe/Madrid', 'Asia/Tokyo'] as $zone) {
                date_default_timezone_set($zone);
                /** @phpstan-ignore argument.type */
                $read = InternalLife::fromArray($stored);

                $this->assertSame($readAt->getTimestamp(), $read->sources[0]->readAt?->getTimestamp(), $zone);
                $this->assertEquals($life, $read);
            }
        } finally {
            date_default_timezone_set($before);
        }
    }
}
