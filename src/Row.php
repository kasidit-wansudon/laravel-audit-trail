<?php

namespace Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/**
 * The row of a model as the database has it. A model in memory is no witness: it may have been loaded
 * before somebody else saved, and it does not know the defaults of the columns it never set.
 *
 * @internal
 */
final class Row
{
    /**
     * With a lock although it is held already: on MySQL a plain read inside a longer transaction
     * may answer with the row as it was when that transaction began.
     *
     * @return array<string, mixed>|null
     */
    public static function read(Model $model, mixed $key): ?array
    {
        return self::fetch(self::query($model, $key)->lockForUpdate());
    }

    /**
     * From here on nobody else can change the row until the transaction ends.
     *
     * @return array<string, mixed>|null
     */
    public static function lock(Model $model, mixed $key): ?array
    {
        $connection = $model->getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            // SQLite has no SELECT ... FOR UPDATE. A write that changes nothing takes its lock instead.
            $column = $model->getKeyName();
            self::query($model, $key)->update([$column => $connection->raw($connection->getQueryGrammar()->wrap($column))]);
        }

        return self::read($model, $key);
    }

    /** Undoes what fetch() does to values that JSON cannot carry. */
    public static function decode(mixed $value): mixed
    {
        return is_array($value) ? base64_decode($value['base64']) : $value;
    }

    private static function query(Model $model, mixed $key): Builder
    {
        return $model->getConnection()->table($model->getTable())->where($model->getKeyName(), $key);
    }

    private static function fetch(Builder $query): ?array
    {
        $row = $query->first();

        return $row === null ? null : array_map(self::encode(...), (array) $row);
    }

    private static function encode(mixed $value): mixed
    {
        if (is_resource($value)) { // bytea on PostgreSQL
            $value = stream_get_contents($value);
        }

        return is_string($value) && ! mb_check_encoding($value, 'UTF-8') ? ['base64' => base64_encode($value)] : $value;
    }
}
