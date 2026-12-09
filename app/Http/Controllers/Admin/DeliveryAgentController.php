<?php

namespace App\Http\Controllers\Admin;

use App\Models\DeliveryAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class DeliveryAgentController extends BaseCrudController
{
    protected $model = DeliveryAgent::class;

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'=>'required',
            'phone'=>'required|unique:delivery_agents',
            'email'=>'nullable|email',
            'password'=>'required|min:6',
            'vehicle_number'=>'nullable'
        ]);

        $validated['password'] =
            Hash::make($validated['password']);

        $agent = DeliveryAgent::create($validated);

        return response()->json([
            'status'=>true,
            'message'=>'Agent created',
            'data'=>$agent
        ]);
    }

    public function update(Request $request,$id)
    {
        $agent = DeliveryAgent::findOrFail($id);

        $validated = $request->validate([
            'name'=>'required',
            'phone'=>'required|unique:delivery_agents,phone,'.$id,
            'email'=>'nullable|email',
            'vehicle_number'=>'nullable',
            'is_active'=>'boolean'
        ]);

        $agent->update($validated);

        return response()->json([
            'status'=>true,
            'message'=>'Updated',
            'data'=>$agent
        ]);
    }

    public function showDelivaryDetails($id)
{
    $agent = DeliveryAgent::with([
        'orders' => function ($q) {
            $q->latest();
        }
    ])->findOrFail($id);

    return response()->json([
        'status' => true,
        'data' => [
            'agent' => $agent,
            'total_orders' =>
                $agent->orders()->count(),

            'completed_orders' =>
                $agent->orders()
                    ->where('status','delivered')
                    ->count(),

            'current_orders' =>
                $agent->orders()
                    ->whereNotIn('status',[
                        'delivered',
                        'cancelled'
                    ])
                    ->count()
        ]
    ]);
}
}