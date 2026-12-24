<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sorts a column with what is not known always at the end. Each database puts nulls on its own side,
 * and PostgreSQL would open the list of the best attended activities with «No se sabe».
 */
final class UnknownLast
{
    /**
     * @param  literal-string  $column
     * @return Closure(Builder<covariant \Illuminate\Database\Eloquent\Model>, string): Builder<covariant \Illuminate\Database\Eloquent\Model>
     */
    public static function sort(string $column): Closure
    {
        return static fn (Builder $query, string $direction): Builder => $query
            ->orderByRaw("case when {$column} is null then 1 else 0 end")
            ->orderBy($column, $direction === 'desc' ? 'desc' : 'asc');
    }
}
