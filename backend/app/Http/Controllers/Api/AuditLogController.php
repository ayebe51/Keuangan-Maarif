<?php

namespace App\Http\Controllers\Api;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    /**
     * Read-only paginated audit trail scoped strictly to the active tenant (GAP-FE03).
     */
    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin audit.view diperlukan untuk melihat jejak audit.');
        }

        $tenantId = (int) TenantContext::getTenantId();
        $query = AuditLog::query()
            ->where('organization_id', $tenantId)
            ->with(['user:id,name,email']);

        if ($request->filled('action')) {
            $query->where('action', 'LIKE', '%'.trim((string) $request->query('action')).'%');
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->query('user_id'));
        }

        if ($request->filled('model_type')) {
            $query->where('model_type', 'LIKE', '%'.trim((string) $request->query('model_type')).'%');
        }

        if ($request->filled('date_from')) {
            $query->whereDate('occurred_at', '>=', (string) $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('occurred_at', '<=', (string) $request->query('date_to'));
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->query('search'));
            $query->where(function ($sub) use ($term) {
                $sub->where('action', 'LIKE', "%{$term}%")
                    ->orWhere('model_type', 'LIKE', "%{$term}%")
                    ->orWhere('notes', 'LIKE', "%{$term}%");
            });
        }

        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);
        $logs = $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate($perPage);

        return response()->json($logs);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin audit.view diperlukan untuk melihat detail log audit.');
        }

        $tenantId = (int) TenantContext::getTenantId();
        $log = AuditLog::query()
            ->where('organization_id', $tenantId)
            ->with(['user:id,name,email'])
            ->findOrFail($id);

        return response()->json(['data' => $log]);
    }
}
