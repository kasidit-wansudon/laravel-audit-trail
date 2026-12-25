<?php

namespace Audit\Http;

use Audit\AuditLog;
use Audit\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Three gates, one per thing a person can do here. A gate the application did not define refuses. */
class AuditLogController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAudits');

        $filter = $request->validate([
            'user_id' => ['string', 'max:64'],
            'model' => ['string'],
            'event' => [Rule::in(['created', 'updated', 'deleted', 'restored'])],
            'tag' => ['string'],
            'from' => ['date'],
            'to' => ['date'],
            'per_page' => ['integer', 'between:1,100'],
        ]);

        $logs = AuditLog::with('user')->latest();

        foreach ($filter as $name => $value) {
            match ($name) {
                'user_id', 'event' => $logs->where($name, $value),
                'model' => $logs->forModel($value),
                'tag' => $logs->tagged($value),
                'from' => $logs->where('created_at', '>=', $this->moment($value)),
                'to' => $logs->where('created_at', '<=', $this->moment($value, endOfDay: true)),
                'per_page' => null,
            };
        }

        return $this->page($logs, $filter);
    }

    public function forModel(Request $request, string $type, string $id): AnonymousResourceCollection
    {
        Gate::authorize('viewAudits');

        $filter = $request->validate(['per_page' => ['integer', 'between:1,100']]);

        return $this->page(AuditLog::with('user')->forModel($type, $id)->latest(), $filter);
    }

    public function show(int $id): AuditLogResource
    {
        Gate::authorize('viewAudits');

        return new AuditLogResource(AuditLog::findOrFail($id));
    }

    /** Answers with the newest entry of the record, which is the one the rollback has written. */
    public function rollback(Request $request, int $id): AuditLogResource
    {
        Gate::authorize('rollbackAudits', AuditLog::findOrFail($id));

        $request->validate(['before' => ['boolean']]);
        $model = AuditService::rollback($id, $request->boolean('before'));

        return new AuditLogResource(AuditLog::forModel($model)->latest()->firstOrFail());
    }

    public function purge(Request $request): JsonResponse
    {
        Gate::authorize('purgeAudits');

        $input = $request->validate([
            'before' => ['required', 'date', 'before_or_equal:'.AuditService::purgeableBefore()->toIso8601String()],
        ]);

        return new JsonResponse(['deleted' => AuditService::purge(Carbon::parse($input['before']))]);
    }

    /** Pages by cursor: with page numbers, entries written meanwhile would push old ones onto the next page. */
    private function page($logs, array $filter): AnonymousResourceCollection
    {
        return AuditLogResource::collection($logs->cursorPaginate($filter['per_page'] ?? 50)->withQueryString());
    }

    /** "to=2026-04-11" includes that day. */
    private function moment(string $value, bool $endOfDay = false): Carbon
    {
        $moment = Carbon::instance(AuditService::local(Carbon::parse($value)));

        return $endOfDay && preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $value) ? $moment->endOfDay() : $moment;
    }
}
