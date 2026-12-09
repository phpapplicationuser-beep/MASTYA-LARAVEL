<?php

namespace App\Http\Controllers\Admin;

use App\Models\DeliveryZone;
use Illuminate\Http\Request;
use App\Models\DeliveryZoneDistanceRule;

use App\Models\Category;
class DeliveryZoneController extends BaseCrudController
{
    protected $model = DeliveryZone::class;

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'pincode' => 'required|string|max:20',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'address' => 'nullable|string',

            'max_distance_km' => 'required|numeric|min:0',
            // 'delivery_charge' => 'required|numeric|min:0',
            'distance_rules' => 'required|array|min:1',

            'distance_rules.*.from_km' => 'required|numeric',

            'distance_rules.*.to_km' => 'required|numeric',

            'distance_rules.*.delivery_charge' => 'required|numeric',

            'distance_rules.*.minimum_order_amount' => 'nullable|numeric',

            'distance_rules.*.free_delivery_above' => 'nullable|numeric',
            'is_active' => 'required|boolean',
        ]);

        $zone = DeliveryZone::create($validated);
        DeliveryZoneDistanceRule::where(
            'delivery_zone_id',
            $zone->id
        )->delete();

        foreach ($request->distance_rules as $rule) {

            DeliveryZoneDistanceRule::create([

                'delivery_zone_id' => $zone->id,

                'from_km' => $rule['from_km'],

                'to_km' => $rule['to_km'],

                'delivery_charge' => $rule['delivery_charge'],

                'minimum_order_amount' => $rule['minimum_order_amount'] ?? 0,

                'free_delivery_above' => $rule['free_delivery_above']
            ]);
        }
        return response()->json([
            'status' => true,
            'message' => 'Delivery zone created successfully.',
            'data' => $zone
        ]);
    }

    public function update(Request $request, $id)
    {
        $zone = DeliveryZone::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'pincode' => 'required|string|max:20',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'address' => 'nullable|string',

            'max_distance_km' => 'required|numeric|min:0',
            // 'delivery_charge' => 'required|numeric|min:0',
            'distance_rules' => 'required|array|min:1',

            'distance_rules.*.from_km' => 'required|numeric',

            'distance_rules.*.to_km' => 'required|numeric',

            'distance_rules.*.delivery_charge' => 'required|numeric',

            'distance_rules.*.minimum_order_amount' => 'nullable|numeric',

            'distance_rules.*.free_delivery_above' => 'nullable|numeric',
            'is_active' => 'required|boolean',
        ]);

        $zone->update($validated);
        DeliveryZoneDistanceRule::where(
            'delivery_zone_id',
            $zone->id
        )->delete();

        foreach ($request->distance_rules as $rule) {

            DeliveryZoneDistanceRule::create([
                'delivery_zone_id'      => $zone->id,
                'from_km'               => $rule['from_km'],
                'to_km'                 => $rule['to_km'],
                'delivery_charge'       => $rule['delivery_charge'],
                'minimum_order_amount'  => $rule['minimum_order_amount'] ?? 0,
                'free_delivery_above'   => $rule['free_delivery_above'],
            ]);
        }
        return response()->json([
            'status' => true,
            'message' => 'Delivery zone updated successfully.',
            'data' => $zone
        ]);
    }
    public function show($id)
    {
        $zone = DeliveryZone::with('distanceRules')
            ->findOrFail($id);

        return response()->json([
            'status' => true,
            'data' => $zone
        ]);
    }
    public function footer()
{
    return response()->json([
        'status' => true,

'category'=>Category::select('slug','name')->where('is_active',1)->get(),
        'data' => DeliveryZone::where('is_active', 1)
            ->get()
    ]);
}
    public function index()
{
    return response()->json([
        'status' => true,
        'data' => DeliveryZone::where('is_active', 1)
            ->orderBy('name')
           // ->select('id', 'name')
            ->get()
    ]);
}
public function toggleOrderPause(Request $request, $id)
{
    $zone = DeliveryZone::find($id);

    if (!$zone) {
        return response()->json([
            'status' => false,
            'message' => 'Shop not found'
        ], 404);
    }

    $request->validate([
        'pause_orders' => 'required|boolean',
    ]);

    $pauseOrders = $request->boolean('pause_orders');

    $zone->update([
        'pause_orders' => $pauseOrders,
    ]);

    return response()->json([
        'status' => true,
        'message' => $pauseOrders
            ? 'Orders have been paused successfully.'
            : 'Orders have been resumed successfully.',
        'data' => [
            'id' => $zone->id,
            'pause_orders' => (bool) $zone->pause_orders,
        ],
    ]);
}
}
