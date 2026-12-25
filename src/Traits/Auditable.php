<?php

namespace Audit\Traits;

use Audit\AuditLog;
use Audit\AuditService;
use Audit\History;
use Audit\Row;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Writes an entry for every insert, update and delete that goes through the model.
 *
 * Eloquent calls fireModelEvent() around each write, also for the "quiet" methods, which only mute the
 * listeners. That is where the row is read. The write methods below are overridden for one reason: the
 * change and its entry share a transaction, so there is never one without the other.
 *
 * @mixin Model
 */
trait Auditable
{
    /** @var array<string, mixed>|null the row before the write that is running, null for an insert */
    protected ?array $auditBefore = null;

    protected bool $auditPending = false;

    /** Newest entry first with latest(). */
    public function auditLogs(): MorphMany
    {
        $log = new AuditLog;

        return new History($log->newQuery(), $this, $log->qualifyColumn('auditable_type'), $log->qualifyColumn('auditable_id'), $this->getKeyName());
    }

    /** @return list<string> columns that must not appear in the log */
    public function auditExcluded(): array
    {
        $secret = array_keys(array_filter(
            $this->getCasts(),
            fn (string $cast) => preg_match('/^hashed|encrypted/i', $cast) === 1,
        ));

        return array_values(array_filter([
            ...config('audit.exclude'),
            ...(property_exists($this, 'auditExclude') ? $this->auditExclude : []),
            ...$secret,
            $this->getUpdatedAtColumn(), // the entry has its own time
        ]));
    }

    protected function fireModelEvent($event, $halt = true)
    {
        // First of all listeners: one that saves this model again must find its predecessor in the log.
        if ($this->auditPending && in_array($event, ['created', 'updated', 'deleted'], true)) {
            $this->auditPending = false;
            [$before, $this->auditBefore] = [$this->auditBefore, null];
            AuditService::record($this, $before, Row::read($this, $this->getKey()));
        }

        $result = parent::fireModelEvent($event, $halt);

        if (in_array($event, ['creating', 'updating', 'deleting'], true)) {
            $this->auditPending = $result !== false && ! AuditService::isPaused();
            $this->auditBefore = $this->auditPending && $event !== 'creating'
                ? Row::lock($this, $this->getKeyForSaveQuery())
                : null;
        }

        return $result;
    }

    public function delete()
    {
        return $this->withAudit(fn () => parent::delete());
    }

    protected function performInsert(Builder $query)
    {
        return $this->withAudit(fn () => parent::performInsert($query));
    }

    /** Only called by Laravel versions that have saveOrIgnore(). */
    protected function performInsertOrIgnore(Builder $query, array|string|null $uniqueBy)
    {
        return $this->withAudit(fn () => parent::performInsertOrIgnore($query, $uniqueBy));
    }

    protected function performUpdate(Builder $query)
    {
        return $this->withAudit(fn () => parent::performUpdate($query));
    }

    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        return $this->withAudit(fn () => parent::incrementOrDecrement($column, $amount, $extra, $method));
    }

    /** Only called by Laravel versions whose models have incrementEach(). */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        return $this->withAudit(fn () => parent::incrementOrDecrementEach($columns, $extra, $method));
    }

    private function withAudit(Closure $write): mixed
    {
        return AuditService::isPaused() ? $write() : $this->getConnection()->transaction($write);
    }
}
