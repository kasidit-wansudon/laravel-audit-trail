<?php

namespace Audit;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class AuditService
{
    private const PURGE_BATCH = 1000;

    private static bool $paused = false;

    /** @var list<string> */
    private static array $tags = [];

    /**
     * Brings the record back to the state it had right after this entry, or right before it.
     * The way back is itself recorded, with the tag "rollback:<id>".
     *
     * @throws RollbackFailed when that state cannot be reached; nothing has changed then
     */
    public static function rollback(int $auditLogId, bool $before = false): Model
    {
        $entry = AuditLog::findOrFail($auditLogId);

        return self::tagged("rollback:$auditLogId", fn () => (new Rollback($entry, $before))->run());
    }

    /**
     * Everything saved inside the callback carries these tags.
     *
     * @template T
     *
     * @param  string|list<string>  $tags
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function tagged(string|array $tags, Closure $callback): mixed
    {
        $outer = self::$tags;
        self::$tags = array_values(array_unique([...$outer, ...(array) $tags]));

        try {
            return $callback();
        } finally {
            self::$tags = $outer;
        }
    }

    /**
     * For seeders and data repairs that should leave no trace.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function withoutAuditing(Closure $callback): mixed
    {
        $outer = self::$paused;
        self::$paused = true;

        try {
            return $callback();
        } finally {
            self::$paused = $outer;
        }
    }

    public static function isPaused(): bool
    {
        return self::$paused;
    }

    /**
     * Deletes the entries before that moment and returns how many there were.
     *
     * It cuts by id at the first entry that stays. A clock that was wrong for a while can therefore
     * keep a few entries too long, but never tear a hole into the history.
     */
    public static function purge(CarbonInterface $before): int
    {
        if ($before->greaterThan(self::purgeableBefore())) {
            throw new InvalidArgumentException('Entries of the last '.config('audit.keep_days').' days cannot be purged.');
        }

        $end = AuditLog::where('created_at', '>=', self::local($before))->min('id') ?? AuditLog::max('id') + 1;
        $total = 0;

        do {
            $deleted = AuditLog::query()->toBase()->where('id', '<', $end)->orderBy('id')->limit(self::PURGE_BATCH)->delete();
            $total += $deleted;
        } while ($deleted === self::PURGE_BATCH);

        Log::notice('Audit log purged', ['before' => $before->toIso8601String(), 'entries' => $total, 'user' => auth()->id()]);

        return $total;
    }

    public static function purgeableBefore(): CarbonInterface
    {
        return now()->subDays((int) config('audit.keep_days'));
    }

    /** Eloquent writes a date as it stands, so it has to be in the time zone of the application first. */
    public static function local(CarbonInterface $moment): CarbonInterface
    {
        return $moment->copy()->setTimezone(config('app.timezone'));
    }

    /**
     * Compares two versions of a row and writes the difference.
     *
     * @internal called by the Auditable trait
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public static function record(Model $model, ?array $old, ?array $new): void
    {
        $event = self::event($model, $old, $new);

        if ($old !== null && $new !== null) {
            $changed = array_filter($new, fn ($value, $column) => $value !== ($old[$column] ?? null), ARRAY_FILTER_USE_BOTH);
            [$old, $new] = [array_intersect_key($old, $changed), $changed];
        }

        $hidden = $model->auditExcluded();
        $old = $old === null ? null : Arr::except($old, $hidden);
        $new = $new === null ? null : Arr::except($new, $hidden);

        if ($event === null || ($event === 'updated' && $new === [])) {
            return;
        }

        $user = auth()->user();

        AuditLog::create([
            'event' => $event,
            'auditable_type' => $model->getMorphClass(),
            'auditable_id' => (string) $model->getKey(),
            'user_type' => $user instanceof Model ? $user->getMorphClass() : null,
            'user_id' => $user?->getAuthIdentifier(),
            'old_values' => $old,
            'new_values' => $new,
            'tags' => self::$tags ?: null,
            'created_at' => now(),
        ] + self::origin(request()));
    }

    /** What happened is read from the rows, so it does not matter which method was called. */
    private static function event(Model $model, ?array $old, ?array $new): ?string
    {
        if ($old === null || $new === null) {
            return $new !== null ? 'created' : ($old !== null ? 'deleted' : null);
        }

        if (! method_exists($model, 'getDeletedAtColumn')) {
            return 'updated';
        }

        $wasDeleted = isset($old[$model->getDeletedAtColumn()]);
        $isDeleted = isset($new[$model->getDeletedAtColumn()]);

        return $wasDeleted === $isDeleted ? 'updated' : ($isDeleted ? 'deleted' : 'restored');
    }

    /** @return array<string, string|null> */
    private static function origin(Request $request): array
    {
        // Commands and queue workers have a request object too, but it was never routed.
        if ($request->route() === null) {
            return [];
        }

        // Sent by the client: a long text or broken UTF-8 must not make the save fail. mb_substr() alone
        // leaves broken bytes in place before PHP 8.3.
        $clean = fn (?string $text, int $length) => $text === null ? null : mb_substr(mb_scrub($text, 'UTF-8'), 0, $length, 'UTF-8');

        return [
            'url' => $clean($request->url(), 1000), // without the query string, which may hold tokens
            'ip_address' => $request->ip(),
            'user_agent' => $clean($request->userAgent(), 500),
        ];
    }
}
