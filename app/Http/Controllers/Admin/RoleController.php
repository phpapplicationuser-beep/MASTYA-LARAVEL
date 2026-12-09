<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

class RoleController extends Controller
{

    //========================================
    // Roles
    //========================================

    public function index()
    {
        $roles = Role::where('guard_name','admin-api')
            ->with('permissions')
            ->get();

        return response()->json([
            'success'=>true,
            'data'=>$roles
        ]);
    }

    public function show($id)
    {
        $role = Role::where('guard_name','admin-api')
            ->with('permissions')
            ->findOrFail($id);

        return response()->json([
            'success'=>true,
            'data'=>$role
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'=>'required|unique:roles,name',
        ]);

        $role = Role::create([
            'name'=>$request->name,
            'guard_name'=>'admin-api'
        ]);

        return response()->json([
            'success'=>true,
            'message'=>'Role Created',
            'data'=>$role
        ]);
    }

    public function update(Request $request,$id)
    {
        $request->validate([
            'name'=>'required|unique:roles,name,'.$id,
        ]);

        $role = Role::findOrFail($id);

        $role->update([
            'name'=>$request->name
        ]);

        return response()->json([
            'success'=>true,
            'message'=>'Role Updated',
            'data'=>$role
        ]);
    }

    public function destroy($id)
    {
        $role = Role::findOrFail($id);

        $role->delete();

        return response()->json([
            'success'=>true,
            'message'=>'Role Deleted'
        ]);
    }

    //========================================
    // Permissions
    //========================================

    public function permissions()
    {
        return response()->json([
            'success'=>true,
            'data'=>Permission::where('guard_name','admin-api')->get()
        ]);
    }

    public function storePermission(Request $request)
    {
        $request->validate([
            'name'=>'required|unique:permissions,name'
        ]);

        $permission = Permission::create([
            'name'=>$request->name,
            'guard_name'=>'admin-api'
        ]);

        return response()->json([
            'success'=>true,
            'message'=>'Permission Created',
            'data'=>$permission
        ]);
    }

    public function updatePermission(Request $request,$id)
    {
        $request->validate([
            'name'=>'required|unique:permissions,name,'.$id
        ]);

        $permission = Permission::findOrFail($id);

        $permission->update([
            'name'=>$request->name
        ]);

        return response()->json([
            'success'=>true,
            'message'=>'Permission Updated',
            'data'=>$permission
        ]);
    }

    public function deletePermission($id)
    {
        Permission::findOrFail($id)->delete();

        return response()->json([
            'success'=>true,
            'message'=>'Permission Deleted'
        ]);
    }

    //========================================
    // Assign Role
    //========================================

    public function assignRole(Request $request, Admin $admin)
    {
        $request->validate([
            'role'=>'required|exists:roles,name'
        ]);

        $admin->assignRole($request->role);

        return response()->json([
            'success'=>true,
            'message'=>'Role Assigned Successfully'
        ]);
    }

    public function removeRole(Request $request, Admin $admin)
    {
        $request->validate([
            'role'=>'required'
        ]);

        $admin->removeRole($request->role);

        return response()->json([
            'success'=>true,
            'message'=>'Role Removed Successfully'
        ]);
    }

    //========================================
    // Sync Permissions
    //========================================

    public function syncPermissions(Request $request,$roleId)
    {
        $request->validate([
            'permissions'=>'required|array'
        ]);

        $role = Role::findOrFail($roleId);

        $role->syncPermissions($request->permissions);

        return response()->json([
            'success'=>true,
            'message'=>'Permissions Synced Successfully'
        ]);
    }

    //========================================
    // Admin Permissions
    //========================================

    public function adminPermissions(Admin $admin)
    {
        return response()->json([
            'success'=>true,
            'roles'=>$admin->getRoleNames(),
            'permissions'=>$admin->getAllPermissions()->pluck('name')
        ]);
    }

}