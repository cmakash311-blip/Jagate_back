<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Permission;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SocietyRoleController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function roles(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $templates = Role::query()
            ->with('permissions:id,slug,module,action,description')
            ->where('scope', 'society')
            ->whereNull('society_id')
            ->orderBy('id')
            ->get();

        $overrides = Role::query()
            ->with('permissions:id,slug,module,action,description')
            ->where('scope', 'society')
            ->where('society_id', $society->id)
            ->get()
            ->keyBy('slug');

        $countsByRoleId = UserSociety::query()
            ->where('society_id', $society->id)
            ->where('status', 'active')
            ->selectRaw('role_id, COUNT(*) as total')
            ->groupBy('role_id')
            ->pluck('total', 'role_id');

        $roles = $templates->map(function (Role $template) use ($overrides, $countsByRoleId) {
            /** @var Role|null $override */
            $override = $overrides->get($template->slug);
            $effective = $override ?? $template;

            return [
                'id' => $template->id,
                'slug' => $template->slug,
                'name' => $template->name,
                'description' => $template->description,
                'is_customized' => $override !== null,
                'active_members_count' => (int) ($countsByRoleId->get($template->id, 0) + ($override ? $countsByRoleId->get($override->id, 0) : 0)),
                'permissions' => $effective->permissions->pluck('slug')->values(),
            ];
        })->values();

        return ApiResponse::success(['roles' => $roles]);
    }

    public function permissions(): JsonResponse
    {
        $permissions = Permission::query()
            ->where('scope', 'society')
            ->orderBy('module')
            ->orderBy('action')
            ->get(['id', 'module', 'action', 'slug', 'description']);

        return ApiResponse::success(['permissions' => $permissions]);
    }

    public function updateRolePermissions(Request $request, string $slug): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if ($slug === 'society_admin') {
            return ApiResponse::error(
                'Society Admin retains full permissions and cannot be restricted.',
                422,
                'IMMUTABLE_ADMIN_ROLE'
            );
        }

        $template = Role::query()
            ->where('scope', 'society')
            ->whereNull('society_id')
            ->where('slug', $slug)
            ->first();

        if ($template === null) {
            return ApiResponse::error('Society role not found.', 404, 'ROLE_NOT_FOUND');
        }

        $validated = $request->validate([
            'permission_slugs' => ['required', 'array'],
            'permission_slugs.*' => ['string'],
        ]);

        $validPermissions = Permission::query()
            ->where('scope', 'society')
            ->whereIn('slug', $validated['permission_slugs'])
            ->pluck('id', 'slug');

        if ($validPermissions->count() !== count(array_unique($validated['permission_slugs']))) {
            return ApiResponse::error('One or more permission slugs are invalid.', 422, 'INVALID_PERMISSIONS');
        }

        // Clone into society-scoped Role row so customization never leaks to other societies
        $societyRole = Role::query()->firstOrCreate(
            ['scope' => 'society', 'society_id' => $society->id, 'slug' => $template->slug],
            [
                'name' => $template->name,
                'description' => $template->description,
                'is_system' => true,
            ]
        );

        $oldSlugs = $societyRole->permissions()->pluck('slug')->all();
        $societyRole->permissions()->sync($validPermissions->values()->all());

        $this->auditLogger->log(
            'society_role.permissions_updated',
            'roles',
            $request->user()?->id,
            $society->id,
            Role::class,
            $societyRole->id,
            ['permissions' => $oldSlugs],
            ['permissions' => $validPermissions->keys()->values()->all()],
            $request
        );

        return ApiResponse::success([
            'slug' => $societyRole->slug,
            'is_customized' => true,
            'permissions' => $validPermissions->keys()->values(),
        ], 'Role permissions updated for this society.');
    }
}

