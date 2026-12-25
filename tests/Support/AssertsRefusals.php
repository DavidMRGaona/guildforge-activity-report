<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use Closure;
use Throwable;

/**
 * That something is not written, and for the reason expected
 */
trait AssertsRefusals
{
    /**
     * @template T of Throwable
     *
     * @param  class-string<T>  $exception
     * @param  Closure(): mixed  $write
     * @return T
     */
    private function assertRefused(string $exception, Closure $write): Throwable
    {
        try {
            $write();
        } catch (Throwable $refused) {
            $this->assertInstanceOf($exception, $refused);

            return $refused;
        }

        $this->fail('It was written');
    }
}
