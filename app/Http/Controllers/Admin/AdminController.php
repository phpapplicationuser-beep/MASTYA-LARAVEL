<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class AdminController extends Controller
{
    /**
     * Admin List
     */
    public function index()
    {
        $admins = Admin::with('roles')
            ->latest()
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $admins
        ]);
    }

    /**
     * Roles Dropdown
     */
    public function roles()
    {
        return response()->json([
            'success' => true,
            'data' => Role::select('id','name')
                ->where('guard_name','admin-api')
                ->orderBy('name')
                ->get()
        ]);
    }

    /**
     * Store Admin
     */
    public function store(Request $request)
    {
        $request->validate([

            'name'=>'required|string|max:100',

            'email'=>'required|email|unique:admins,email',

            'password'=>'required|min:6',

            'role'=>'required|exists:roles,name'

        ]);

        $admin = Admin::create([

            'name'=>$request->name,

            'email'=>$request->email,

            'password'=>Hash::make($request->password)

        ]);

        $admin->assignRole($request->role);

        return response()->json([
            'success'=>true,
            'message'=>'Admin created successfully',
            'data'=>$admin->load('roles')
        ]);
    }

    /**
     * Show Admin
     */
    public function show($id)
    {
        $admin = Admin::with('roles')->findOrFail($id);

        return response()->json([
            'success'=>true,
            'data'=>$admin
        ]);
    }

    /**
     * Update Admin
     */
    public function update(Request $request,$id)
    {
        $admin = Admin::findOrFail($id);

        $request->validate([

            'name'=>'required',

            'email'=>[
                'required',
                'email',
                Rule::unique('admins')->ignore($admin->id)
            ],

            'password'=>'nullable|min:6',

            'role'=>'required|exists:roles,name'

        ]);

        $admin->name=$request->name;
        $admin->email=$request->email;

        if($request->filled('password')){
            $admin->password=Hash::make($request->password);
        }

        $admin->save();

        $admin->syncRoles([$request->role]);

        return response()->json([
            'success'=>true,
            'message'=>'Admin updated successfully',
            'data'=>$admin->load('roles')
        ]);
    }

    /**
     * Delete
     */
    public function destroy($id)
    {
        $admin = Admin::findOrFail($id);

        if($admin->id==1){
            return response()->json([
                'success'=>false,
                'message'=>'Super Admin cannot be deleted.'
            ],422);
        }

        $admin->delete();

        return response()->json([
            'success'=>true,
            'message'=>'Admin deleted successfully'
        ]);
    }

    /**
     * Assign Role
     */
    public function assignRole(Request $request,$id)
    {
        $request->validate([
            'role'=>'required|exists:roles,name'
        ]);

        $admin = Admin::findOrFail($id);

        if($admin->id==1){
            return response()->json([
                'success'=>false,
                'message'=>'Cannot modify Super Admin role.'
            ],422);
        }

        $admin->syncRoles([$request->role]);

        return response()->json([
            'success'=>true,
            'message'=>'Role assigned successfully',
            'data'=>$admin->load('roles')
        ]);
    }
}