<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use Tests\Support\EventParticipants\FakeEventParticipantSource;

/**
 * Stands for the sources of the modules people register for events through
 */
final class RegistrationSource extends FakeEventParticipantSource {}
