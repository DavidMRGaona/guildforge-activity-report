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

    /**
     * By a figure worked out for each row, since no column holds it
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, int|null>  $figures  by the key of the row
     * @param  literal-string  $key  the column of the key
     * @return Builder<TModel>
     */
    public static function sortFigures(Builder $query, array $figures, string $key, string $direction): Builder
    {
        $rows = [];
        foreach ($figures as $id => $figure) {
            $rows[$figure ?? ''][] = $id;
        }

        ksort($rows);
        $rows = $direction === 'desc' ? array_reverse($rows, true) : $rows;
        $unknown = $rows[''] ?? [];
        unset($rows['']);
        $places = $bindings = [];

        foreach ([...array_values($rows), ...$unknown === [] ? [] : [$unknown]] as $place => $ids) {
            // The place goes as a number: bound as it is, PostgreSQL would sort it as a text
            $places[] = "when {$key} in (".implode(', ', array_fill(0, count($ids), '?')).') then cast(? as integer)';
            $bindings = [...$bindings, ...$ids, $place];
        }

        return $places === [] ? $query : $query->orderByRaw('case '.implode(' ', $places).' end', $bindings);
    }
}
