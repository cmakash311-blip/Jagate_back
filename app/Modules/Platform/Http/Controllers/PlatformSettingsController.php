<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\AuditLog;
use App\Modules\Platform\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PlatformSettingsController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(): JsonResponse
    {
        $settings = PlatformSetting::query()->orderBy('group')->orderBy('key')->get();

        return ApiResponse::success(['settings' => $settings]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings' => ['required', 'array', 'min:1'],
            'settings.*.key' => ['required', 'string', 'max:100', 'exists:platform_settings,key'],
            'settings.*.value' => ['nullable', 'string', 'max:2000'],
        ]);

        foreach ($validated['settings'] as $item) {
            PlatformSetting::query()
                ->where('key', $item['key'])
                ->update([
                    'value' => $item['value'],
                    'updated_by' => $request->user()?->id,
                ]);
        }

        $this->auditLogger->log('platform_settings.updated', 'settings', $request->user()?->id, null, PlatformSetting::class, null, null, $validated['settings'], $request);

        return ApiResponse::success([
            'settings' => PlatformSetting::query()->orderBy('group')->orderBy('key')->get(),
        ], 'Platform settings updated.');
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 20)));
        $query = AuditLog::query()
            ->with(['user:id,name,email', 'society:id,name,code'])
            ->orderByDesc('created_at');

        if ($request->filled('module')) {
            $query->where('module', $request->input('module'));
        }
        if ($request->filled('society_id')) {
            $query->where('society_id', $request->integer('society_id'));
        }
        if ($request->filled('action')) {
            $query->where('action', 'like', '%'.$request->input('action').'%');
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function systemHealth(): JsonResponse
    {
        $dbStatus = 'ok';
        $dbDriver = config('database.default');
        $dbVersion = null;
        try {
            DB::select('SELECT 1');
            if ($dbDriver === 'mysql') {
                $row = DB::selectOne('SELECT VERSION() AS v');
                $dbVersion = $row->v ?? null;
            } elseif ($dbDriver === 'sqlite') {
                $row = DB::selectOne('SELECT sqlite_version() AS v');
                $dbVersion = $row->v ?? null;
            }
        } catch (\Throwable) {
            $dbStatus = 'error';
        }

        $storageWritable = is_writable(storage_path('app'));
        $freeBytes = @disk_free_space(storage_path('app')) ?: 0;
        $pendingJobs = DB::table('jobs')->count();
        $failedJobs = DB::table('failed_jobs')->count();

        // Ensure storage disks work
        $localDiskOk = Storage::disk('local')->exists('.') || is_dir(storage_path('app/private'));

        return ApiResponse::success([
            'status' => ($dbStatus === 'ok' && $storageWritable) ? 'healthy' : 'degraded',
            'checked_at' => now()->toIso8601String(),
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'timezone' => config('app.timezone'),
            'database' => [
                'status' => $dbStatus,
                'driver' => $dbDriver,
                'version' => $dbVersion,
            ],
            'storage' => [
                'driver' => config('filesystems.default'),
                'writable' => $storageWritable && $localDiskOk,
                'free_gb' => round($freeBytes / (1024 * 1024 * 1024), 2),
            ],
            'queue' => [
                'connection' => config('queue.default'),
                'pending_jobs' => $pendingJobs,
                'failed_jobs' => $failedJobs,
            ],
        ]);
    }
}
