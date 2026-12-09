<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\BaseCrudController;
use App\Models\DeliverySlot;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneSlotDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
class DeliverySlotController extends BaseCrudController
{
    protected $model = DeliverySlot::class;

    private const DAYS = [
        'Sunday',
        'Monday',
        'Tuesday',
        'Wednesday',
        'Thursday',
        'Friday',
        'Saturday',
    ];

    /**
     * Return zones with the slot list.
     */



public function index()
{
    $slots = DeliverySlot::with('zoneDays')
        ->orderByRaw("
            CASE WHEN TIME(start_time) >= '19:00:00'
            THEN 1 ELSE 2 END
        ")
        ->orderBy('start_time')
        ->paginate(20);

$slots->getCollection()->transform(function ($slot) {

    $slot->start_time = Carbon::parse($slot->start_time)->format('h:i A');
    $slot->end_time = Carbon::parse($slot->end_time)->format('h:i A');

    $slot->delivery_start_time = Carbon::parse(
        $slot->delivery_start_time
    )->format('h:i A');

    $slot->delivery_end_time = Carbon::parse(
        $slot->delivery_end_time
    )->format('h:i A');

    $slot->zone_days = $this->formatZoneDays($slot);

    unset($slot->zoneDays);

    return $slot;
});

    return response()->json([
        'status' => true,
        'data' => $slots,
    ]);
}
    /**
     * Create a slot and save its zone-specific holidays.
     */
    public function store(Request $request)
    {
        $validated = $this->validateSlot($request);

        $slot = DB::transaction(function () use ($validated) {
            $slot = DeliverySlot::create([
                'title' => $validated['title'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'delivery_start_time' => $validated['delivery_start_time'],
                'delivery_end_time' => $validated['delivery_end_time'],
                'max_orders' => $validated['max_orders'] ?? 50,
                'is_active' => $validated['is_active'],
            ]);

            $this->saveZoneDays(
                $slot->id,
                $validated['zone_days'] ?? []
            );

            return $slot;
        });

        $slot->load('zoneDays');

        $slot->zone_days = $this->formatZoneDays($slot);
        unset($slot->zoneDays);

        return response()->json([
            'status' => true,
            'message' => 'Delivery slot created successfully',
            'data' => $slot,
        ], 201);
    }

    /**
     * Show one slot, including every zone's holiday settings.
     */
    public function show($id)
    {
        $slot = DeliverySlot::with('zoneDays')->findOrFail($id);

        $slot->zone_days = $this->formatZoneDays($slot);
        unset($slot->zoneDays);

        return response()->json([
            'status' => true,
            'data' => $slot,
        ]);
    }

    /**
     * Update the slot and its supplied zone settings.
     */
    public function update(Request $request, $id)
    {
        $slot = DeliverySlot::findOrFail($id);
        $validated = $this->validateSlot($request);

        DB::transaction(function () use ($slot, $validated) {
            $slot->update([
                'title' => $validated['title'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'delivery_start_time' => $validated['delivery_start_time'],
                'delivery_end_time' => $validated['delivery_end_time'],
                'max_orders' => $validated['max_orders'] ?? 50,
                'is_active' => $validated['is_active'],
            ]);

            // Only the zones included in the request are changed.
            $this->saveZoneDays(
                $slot->id,
                $validated['zone_days'] ?? []
            );
        });

        $slot->load('zoneDays');

        $slot->zone_days = $this->formatZoneDays($slot);
        unset($slot->zoneDays);

        return response()->json([
            'status' => true,
            'message' => 'Delivery slot updated successfully',
            'data' => $slot,
        ]);
    }

    private function validateSlot(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'delivery_start_time' => ['required', 'date_format:H:i'],
            'delivery_end_time' => ['required', 'date_format:H:i'],
            'max_orders' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['required', 'boolean'],

            'zone_days' => ['sometimes', 'array'],

            'zone_days.*.delivery_zone_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('delivery_zones', 'id'),
            ],

            'zone_days.*.days' => ['required', 'array', 'size:7'],

            'zone_days.*.days.*.day' => [
                'required',
                'string',
                Rule::in(self::DAYS),
            ],

            'zone_days.*.days.*.is_holiday' => [
                'required',
                'boolean',
            ],

            'zone_days.*.days.*.max_orders' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);
    }

    /**
     * Save days for each supplied zone without touching other zones.
     */
  private function saveZoneDays(int $slotId, array $zoneDays): void
{
    foreach ($zoneDays as $zone) {
        $zoneId = (int) $zone['delivery_zone_id'];

        foreach ($zone['days'] as $day) {
            DeliveryZoneSlotDay::updateOrCreate(
                [
                    'delivery_zone_id' => $zoneId,
                    'delivery_slot_id' => $slotId,
                    'day' => $day['day'],
                ],
                [
                    'is_holiday' => filter_var(
                        $day['is_holiday'],
                        FILTER_VALIDATE_BOOLEAN
                    ),
                    'max_orders' => (int) $day['max_orders'],
                ]
            );
        }
    }
}

    /**
     * Format the relation as:
     * [
     *   { delivery_zone_id: 5, days: [...] },
     *   { delivery_zone_id: 6, days: [...] }
     * ]
     */
    private function formatZoneDays(DeliverySlot $slot): array
    {
        return $slot->zoneDays
            ->groupBy('delivery_zone_id')
            ->map(function ($items, $zoneId) {
                $daysByName = $items->keyBy('day');

                return [
                    'delivery_zone_id' => (int) $zoneId,
                    'days' => collect(self::DAYS)->map(function ($day) use ($daysByName) {
                        $record = $daysByName->get($day);

                        return [
                            'day' => $day,
                            'is_holiday' => (bool) ($record?->is_holiday ?? false),
                             'max_orders' => (int) ($record?->max_orders ?? 50),
                        ];
                    })->values()->all(),
                ];
            })
            ->values()
            ->all();
    }
}
