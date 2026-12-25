<?php

namespace Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * The entries of a record. The log holds keys as text, and a number in the query would be an error on
 * PostgreSQL and would keep MySQL from using the index.
 *
 * @internal use $model->auditLogs()
 */
final class History extends MorphMany
{
    public function getParentKey()
    {
        $key = parent::getParentKey();

        return $key === null ? null : (string) $key;
    }

    protected function getKeys(array $models, $key = null)
    {
        return array_map(strval(...), parent::getKeys($models, $key));
    }

    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIn';
    }
}
