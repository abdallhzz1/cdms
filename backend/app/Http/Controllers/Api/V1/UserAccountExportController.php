<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\UserAccountsExport;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Services\SecurityAuditService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class UserAccountExportController extends Controller
{
    public function __invoke(Request $request, SecurityAuditService $audit)
    {
        $filters = $request->validate([
            'role' => ['nullable', 'string', 'exists:roles,code'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $role = $filters['role'] ?? null;
        $search = trim($filters['search'] ?? '');
        $users = User::query()->select(['id', 'name', 'email', 'is_active'])
            ->with([
                'roles' => fn ($q) => $q->select('roles.id', 'roles.code')->withPivot('scope_type', 'scope_id'),
                'person:id,user_id,full_name_ar,full_name_en,department_id,primary_site_id,specialty',
                'person.department:id,name_ar,name_en', 'person.primarySite:id,name_ar,name_en',
                'person.trainingSites:id,name_ar,name_en',
                'clinicalSupervisorProfile:id,user_id,department_id,specialty',
                'clinicalSupervisorProfile.department:id,name_ar,name_en',
            ])
            ->when($role, fn ($q) => $q->whereHas('roles', fn ($roles) => $roles->where('code', $role)))
            ->when($search !== '', fn ($q) => $q->where(fn ($where) => $where
                ->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')))
            ->orderBy('name')->orderBy('id')->get();

        $scopedDepartments = Department::query()->whereIn('id', $users->flatMap(fn ($user) => $user->roles
            ->filter(fn ($role) => $role->pivot->scope_type === 'department')->pluck('pivot.scope_id'))->filter()->unique())->get()->keyBy('id');
        $name = fn ($record) => $record ? (app()->getLocale() === 'ar' ? $record->name_ar : ($record->name_en ?: $record->name_ar)) : '';
        $roleName = fn ($code) => trans()->has('user_export.roles.'.$code) ? __('user_export.roles.'.$code) : $code;
        $rows = $users->map(function ($user) use ($scopedDepartments, $name, $roleName) {
            $person = $user->person;
            $profile = $user->clinicalSupervisorProfile;
            $departments = collect([$person?->department, $profile?->department])->concat($user->roles
                ->filter(fn ($role) => $role->pivot->scope_type === 'department')
                ->map(fn ($role) => $scopedDepartments->get($role->pivot->scope_id)))->filter()->unique('id');
            $sites = collect($person?->trainingSites ?? [])->concat([$person?->primarySite])->filter()->unique('id');

            return [
                (string) $user->id, $user->name, $person?->full_name_ar ?? '', $person?->full_name_en ?? '', $user->email,
                $user->roles->pluck('code')->sort()->map($roleName)->implode(' | '),
                $user->is_active ? __('user_export.active') : __('user_export.suspended'),
                $departments->map($name)->implode(' | '), $person?->specialty ?: ($profile?->specialty ?? ''),
                $sites->map($name)->implode(' | '), $person ? (string) $person->id : '',
            ];
        })->all();
        $filterLabel = __('user_export.role').': '.($role ? $roleName($role) : __('user_export.all_roles'))
            .($search !== '' ? ' | '.__('user_export.search').': '.$search : '');
        $response = Excel::download(new UserAccountsExport($rows, $filterLabel),
            'user-accounts-'.($role ?: 'all').'-'.now()->format('Y-m-d').'.xlsx',
            \Maatwebsite\Excel\Excel::XLSX, ['Cache-Control' => 'private, no-store']);
        $response->setPrivate();
        $audit->record('user.accounts_exported', User::class, $request->user()->id, [
            'role' => $role, 'search' => $search, 'count' => count($rows),
        ]);
        return $response;
    }
}
