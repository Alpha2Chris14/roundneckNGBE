<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = AuditLog::query();
        foreach (['actor_id', 'action', 'subject_type'] as $f) {
            if ($v = $request->query($f)) {
                $q->where($f, $v);
            }
        }
        $logs = $q->with('actor:id,name')->latest('id')->paginate(50);
        $logs->getCollection()->transform(fn (AuditLog $log): array => [
            'id' => $log->id,
            'action' => $log->action,
            'actor_id' => $log->actor_id,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'meta' => $log->meta,
            'event' => Str::headline(str_replace('.', ' ', $log->action)),
            'actor' => $log->actor?->name ?? 'System',
            'subject' => $log->subject_type
                ? class_basename($log->subject_type).($log->subject_id ? ' #'.$log->subject_id : '')
                : ($log->action === 'settings.updated' ? 'Store settings' : 'No linked record'),
            'created_at' => $log->created_at,
            'details' => $log->meta,
        ]);

        return response()->json(['data' => $logs]);
    }
}
