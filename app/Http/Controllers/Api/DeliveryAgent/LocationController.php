<?php

namespace App\Http\Controllers\Api\DeliveryAgent;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\DeliveryAgentLocation;
use App\Models\Order;
use App\Models\DeliverySlot;
use Illuminate\Support\Facades\Validator;

class LocationController extends Controller
{
    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'latitude'  => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first()
            ], 422);
        }

        $agent = $request->user(); // Authenticated delivery agent

        // Update current location in delivery_agents table
        $agent->update([
            'current_latitude' => $request->latitude,
            'current_longitude' => $request->longitude,
        ]);

        // Save location history
        DeliveryAgentLocation::create([
            'delivery_agent_id' => $agent->id,
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Location updated successfully.',
            'data' => [
                'latitude' => (float)$request->latitude,
                'longitude' => (float)$request->longitude,
                'updated_at' => now()->toDateTimeString()
            ]
        ]);
    }
   
    public function trackOrder(Order $order)
    {
        if (!$order->delivery_agent_id) {
            return response()->json([
                'status' => false,
                'message' => 'Delivery agent not assigned'
            ]);
        }

        $location = DeliveryAgentLocation::where(
            'delivery_agent_id',
            $order->delivery_agent_id
        )
            ->latest()
            ->first();

        return response()->json([
            'status' => true,
            'data' => [
                'order_id' => $order->id,
                'delivery_agent_id' => $order->delivery_agent_id,
                'latitude' => $location?->latitude,
                'longitude' => $location?->longitude,
                'updated_at' => $location?->created_at,
                'customer_latitude' => $order->address?->latitude,
                'customer_longitude' => $order->address?->longitude
            ]
        ]);
    }


    public function tracking(Order $order)
    {
        if (!$order->delivery_agent_id) {
            return response()->json([
                'status' => false,
                'message' => 'Delivery agent not assigned.'
            ]);
        }

        $latest = DeliveryAgentLocation::where(
            'delivery_agent_id',
            $order->delivery_agent_id
        )
            ->latest('id')
            ->first();

        if (!$latest) {
            return response()->json([
                'status' => false,
                'message' => 'Location not found.'
            ]);
        }

        $history = DeliveryAgentLocation::where(
            'delivery_agent_id',
            $order->delivery_agent_id
        )
         //  ->whereDate('created_at', today())
            ->orderBy('id')
            ->get([
                'latitude',
                'longitude',
                'created_at'
            ]);

        return response()->json([
            'status' => true,
            'data' => [
                'delivery_agent_id' => $order->delivery_agent_id,
                'latitude' => $latest->latitude,
                'longitude' => $latest->longitude,
                'updated_at' => $latest->updated_at,
                'customer_latitude' => $order->address->latitude,
                'customer_longitude' => $order->address->longitude,
                'history' => $history
            ]
        ]);
    }
}

