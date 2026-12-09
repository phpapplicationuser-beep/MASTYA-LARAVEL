<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CustomerSupportRequest;

class SupportRequestController extends Controller
{
   public function index()
{
    return response()->json([
        'status'=>true,
        'data'=>CustomerSupportRequest::with(
            'user'
        )->latest()->paginate()
    ]);
}

public function changeStatus(Request $request,$id)
{
    $request->validate([
        'status'=>'required'
    ]);

    $support = CustomerSupportRequest::findOrFail($id);

    $support->update([
        'status'=>$request->status
    ]);

    return response()->json([
        'status'=>true,
        'message'=>'Status Updated'
    ]);
}
}
