<?php

namespace Weap\Junction\Http\Controllers\Filters;

use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\ValidationException;
use Weap\Junction\Http\Controllers\Controller;
use Weap\Junction\Http\Controllers\Helpers\Table;

class Wheres extends Filter
{
    protected const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like', 'ilike', 'not ilike'];

    protected const NULL_OPERATORS = ['is', 'is not'];

    /**
     * @param Controller $controller
     * @param Builder|Relation $query
     *
     * @throws Exception
     */
    public static function apply(Controller $controller, Builder|Relation $query): void
    {
        $wheres = request()?->input('wheres');

        if (! $wheres) {
            return;
        }

        foreach ($wheres as $where) {
            $column = $where['column'] ?? null;
            $operator = $where['operator'] ?? null;
            $value = $where['value'] ?? null;

            if (! is_string($column) || ! is_string($operator)) {
                throw ValidationException::withMessages([
                    'wheres' => 'A "where" must contain a column and an operator.',
                ]);
            }

            static::validateOperator($operator, $value);

            // Laravel compares with the first element of a list and ignores the rest, which returns the wrong rows.
            if (is_array($value)) {
                throw ValidationException::withMessages([
                    'wheres' => 'The value of a "where" must be a single value, use "where_in" for a list of values.',
                ]);
            }

            self::traverse($query, $column, $operator, $value);
        }
    }

    /**
     * Only plain comparisons of a column with one value. Laravel reads an operator it does not know as the value to
     * compare with `=` (`in` filtered on `column = 'in'`), and passes others it knows, such as `between` or `regexp`, to
     * the database, which rejects them.
     *
     * @param string $operator
     * @param mixed $value
     * @return void
     *
     * @throws ValidationException
     */
    protected static function validateOperator(string $operator, mixed $value): void
    {
        $normalizedOperator = strtolower($operator);

        if (in_array($normalizedOperator, static::OPERATORS, true)) {
            return;
        }

        // `is` with a value is invalid SQL; with `null` the filter becomes `whereNull` or `whereNotNull`.
        if ($value === null && in_array($normalizedOperator, static::NULL_OPERATORS, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'wheres' => "Invalid operator: {$operator}",
        ]);
    }

    /**
     * @param Builder|Relation $query
     * @param string $column
     * @param string $operator
     * @param mixed $value
     */
    protected static function traverse(Builder|Relation $query, string $column, string $operator, mixed $value): void
    {
        $columnParts = explode('.', $column);

        // If there's no relation (single column name), apply the where condition and exit early.
        if (count($columnParts) === 1) {
            static::validateColumn($query->getModel(), $column, 'wheres');
            static::applyWhere($query, $query->getModel()->getTable() . '.' . $column, $operator, $value);

            return;
        }

        $actualColumn = array_pop($columnParts);
        $relationPath = implode('.', $columnParts);
        static::validateRelationPath($query, $relationPath, 'wheres');
        $relation = Table::getRelation($query->getModel()::class, $columnParts);

        // Checked inside the closure, because behind a `morphTo` it runs once for each related model type.
        $query->whereHas($relationPath, function (Builder $innerQuery) use ($actualColumn, $operator, $value, $relation) {
            static::validateColumn(static::columnModel($relation, $innerQuery), $actualColumn, 'wheres');

            $tableName = $relation instanceof BelongsToMany ? $relation->getTable() : $innerQuery->getModel()->getTable();
            $fullColumn = $tableName . '.' . $actualColumn;

            static::applyWhere($innerQuery, $fullColumn, $operator, $value);
        });
    }

    /**
     * @param $query
     * @param string $column
     * @param string $operator
     * @param mixed $value
     * @return void
     */
    protected static function applyWhere($query, string $column, string $operator, mixed $value): void
    {
        if ($value === null) {
            if (in_array(strtolower($operator), ['!=', '<>', 'is not'], true)) {
                $query->whereNotNull($column);
            } else {
                $query->whereNull($column);
            }

            return;
        }

        $query->where($column, $operator, $value);
    }
}
