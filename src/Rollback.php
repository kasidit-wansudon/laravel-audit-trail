<?php

namespace Audit;

use Audit\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * Entries hold differences, so an earlier state has to be put together: a column that was changed
 * after the entry had the "old" value of the first change that followed. Columns that nobody touched
 * since then are right already.
 *
 * @internal use AuditService::rollback()
 */
final class Rollback
{
    public function __construct(private readonly AuditLog $entry, private readonly bool $before) {}

    public function run(): Model
    {
        $blank = $this->entry->blankModel();

        if ($blank === null || ! in_array(Auditable::class, class_uses_recursive($blank), true)) {
            throw new RollbackFailed("{$this->entry->auditable_type} is not an auditable model.");
        }

        if (! $this->before && $this->entry->new_values === null) {
            throw new RollbackFailed('This entry is the deletion itself. Roll back to the state before it.');
        }

        try {
            return $blank->getConnection()->transaction(fn () => $this->restore($blank));
        } catch (QueryException $e) {
            throw new RollbackFailed('The database refused the earlier values, for example because a unique value is taken by now.', previous: $e);
        }
    }

    private function restore(Model $blank): Model
    {
        // The lock comes before the history is read, otherwise a change in between would be missed.
        $exists = Row::lock($blank, $this->entry->auditable_id) !== null;
        [$values, $complete] = $this->earlierValues();

        if (! $exists && ! $complete) {
            throw new RollbackFailed('The record is gone and its deletion was not recorded.');
        }

        $model = $exists ? $blank->newQueryWithoutScopes()->lockForUpdate()->findOrFail($this->entry->auditable_id) : $blank;
        $model->setRawAttributes(array_merge($model->getAttributes(), $this->writable($model, $values)));

        if (! $model->save()) {
            throw new RollbackFailed('A listener of the model stopped the save.');
        }

        return $model;
    }

    /** @return array{array<string, mixed>, bool} the values, and whether they are the whole row */
    private function earlierValues(): array
    {
        $values = $this->before ? [] : $this->entry->new_values;
        $complete = $this->before ? false : $this->entry->old_values === null;

        $later = AuditLog::where('auditable_type', $this->entry->auditable_type)
            ->where('auditable_id', $this->entry->auditable_id)
            ->where('id', $this->before ? '>=' : '>', $this->entry->id)
            ->orderBy('id')
            ->lockForUpdate(); // the newest entries, see Row::read()

        foreach ($later->cursor() as $change) {
            if ($change->old_values === null) {
                throw new RollbackFailed('The record did not exist at that time.');
            }

            $values += $change->old_values;

            if ($change->new_values === null) {
                return [$values, true];
            }
        }

        return [$values, $complete];
    }

    /** Without columns that were dropped since, that the database computes, or that are excluded by now. */
    private function writable(Model $model, array $values): array
    {
        $columns = collect($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()))
            ->whereNull('generation')
            ->pluck('name')
            ->diff($model->auditExcluded());

        return array_map(Row::decode(...), array_intersect_key($values, $columns->flip()->all()));
    }
}
