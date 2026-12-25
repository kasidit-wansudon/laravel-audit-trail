<?php

namespace Audit;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;

/**
 * @property int $id
 * @property string $event created, updated, deleted or restored
 * @property string $auditable_type
 * @property string $auditable_id
 * @property string|null $user_id
 * @property array<string, mixed>|null $old_values as in the database; null when the record did not exist before
 * @property array<string, mixed>|null $new_values as in the database; null when the record is gone
 * @property list<string>|null $tags
 * @property CarbonInterface $created_at
 *
 * @method static Builder<static> forModel(Model|string $model, int|string|null $id = null)
 * @method static Builder<static> tagged(string $tag)
 */
class AuditLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'tags' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Audit logs are never changed. Old ones go with AuditService::purge().');

        static::updating($refuse);
        static::deleting($refuse);
    }

    /**
     * The column behind latest() and oldest(). Several changes in one second share their created_at,
     * the id has the order in which they happened.
     */
    public function getCreatedAtColumn(): string
    {
        return 'id';
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): MorphTo
    {
        return $this->morphTo();
    }

    /** @param Model|string $model a record, or a class name (or morph alias) with or without an id */
    public function scopeForModel(Builder $query, Model|string $model, int|string|null $id = null): void
    {
        $type = $model instanceof Model
            ? $model->getMorphClass()
            : (array_search($model, Relation::morphMap(), true) ?: $model);
        $id ??= $model instanceof Model ? $model->getKey() : null;

        $query->where('auditable_type', $type)
            ->when($id !== null, fn (Builder $query) => $query->where('auditable_id', (string) $id));
    }

    public function scopeTagged(Builder $query, string $tag): void
    {
        $query->whereJsonContains('tags', $tag);
    }

    /** An empty instance of the class that was changed, null when it does not exist (any more). */
    public function blankModel(): ?Model
    {
        $class = Relation::getMorphedModel($this->auditable_type) ?? $this->auditable_type;

        return is_subclass_of($class, Model::class) ? new $class : null;
    }

    /**
     * The changed columns, for people. What the model excludes today is left out, even if it was
     * recorded at a time when it was not excluded yet.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function diff(): array
    {
        $model = $this->blankModel();
        $hidden = $model !== null && method_exists($model, 'auditExcluded') ? $model->auditExcluded() : config('audit.exclude');
        $columns = array_keys(($this->old_values ?? []) + ($this->new_values ?? []));
        $diff = [];

        foreach (array_diff($columns, $hidden) as $column) {
            $diff[$column] = [
                'old' => self::readable($model, $column, $this->old_values[$column] ?? null),
                'new' => self::readable($model, $column, $this->new_values[$column] ?? null),
            ];
        }

        return $diff;
    }

    /** Databases return booleans as 0 and 1, and JSON as text. */
    private static function readable(?Model $model, string $column, mixed $value): mixed
    {
        return match (true) {
            $value === null || $model === null => $value,
            $model->hasCast($column, ['bool', 'boolean']) => (bool) $value,
            is_string($value) && $model->hasCast($column, ['array', 'json', 'object', 'collection']) => json_decode($value, true),
            default => $value,
        };
    }
}
