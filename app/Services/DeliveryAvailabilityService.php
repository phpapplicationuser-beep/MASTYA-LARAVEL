<?php

namespace App\Services;

use App\Models\DeliveryZone;
use App\Models\WebSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DeliveryAvailabilityService
{
    /**
     * Check a customer address against active delivery zones
     * and their configured distance rules.
     */
    public function checkLocation(
        float $latitude,
        float $longitude,
        ?float $orderAmount = null
    ): array {
        $settings = WebSetting::first();

        if (!$settings || empty($settings->google_map_api_key)) {
            return $this->failure(
                'Google Maps API key is not configured.'
            );
        }

        $apiKey = trim($settings->google_map_api_key);

        // Get candidate zones, ordered by straight-line distance.
        $zones = DeliveryZone::query()
            ->where('is_active', 1)
            //  ->where('pause_orders', 0)
            ->select('delivery_zones.*')
            ->selectRaw(
                '(6371 * ACOS(LEAST(1, GREATEST(-1,
                    COS(RADIANS(?))
                    * COS(RADIANS(latitude))
                    * COS(RADIANS(longitude) - RADIANS(?))
                    + SIN(RADIANS(?))
                    * SIN(RADIANS(latitude))
                )))) AS straight_distance',
                [$latitude, $longitude, $latitude]
            )
            ->orderBy('straight_distance')
            ->get();

        if ($zones->isEmpty()) {
            return $this->failure(
                'Delivery is not available at your location.'
            );
        }

        $nearestDistance = null;
        $pausedZoneResponse = null;
        foreach ($zones as $zone) {
            // Calculate actual driving distance to this zone.
            $distance = $this->getGoogleDrivingDistance(
                $latitude,
                $longitude,
                (float) $zone->latitude,
                (float) $zone->longitude,
                $apiKey
            );

            if ($distance === null) {
                continue;
            }

            $distance = round($distance, 2);
            // Log::info('Delivery zone distance check', [
            //     'customer_latitude' => $latitude,
            //     'customer_longitude' => $longitude,
            //     'zone_id' => (int) $zone->id,
            //     'zone_name' => $zone->name,
            //     'straight_distance_km' => round(
            //         (float) $zone->straight_distance,
            //         2
            //     ),
            //     'driving_distance_km' => $distance,
            // ]);
            if (
                $nearestDistance === null ||
                $distance < $nearestDistance
            ) {
                $nearestDistance = $distance;
            }

            // Match the configured distance rule.
            $rule = $this->findDistanceRule(
                (int) $zone->id,
                $distance
            );

            // This zone cannot serve the calculated distance.
            if (!$rule) {
                continue;
            }
            // Check whether this matching zone is paused.
            if ((int) $zone->pause_orders === 1) {
                $pausedZoneResponse = [
                    'success' => false,
                    'delivery_available' => false,
                    'minimum_order_met' => false,
                    'message' => 'Delivery is temporarily paused in this area due to high demand. Please try again later.',
                    'zone' => [
                        'id' => (int) $zone->id,
                        'name' => $zone->name,
                        'pincode' => $zone->pincode,
                        'latitude' => (float) $zone->latitude,
                        'longitude' => (float) $zone->longitude,
                    ],
                    'zone_id' => (int) $zone->id,
                    'zone_ids' => collect([(int) $zone->id]),
                    'distance' => $distance,
                    'distance_rule' => [
                        'id' => (int) $rule->id,
                        'from_km' => (float) $rule->from_km,
                        'to_km' => (float) $rule->to_km,
                        'delivery_charge' => (float) $rule->delivery_charge,
                        'minimum_order_amount' => (float) $rule->minimum_order_amount,
                        'free_delivery_above' => $rule->free_delivery_above,
                    ],
                    'delivery_charge' => 0,
                    'minimum_order_amount' => max(
                        (float) ($settings->minimum_order_amount ?? 0),
                        (float) ($rule->minimum_order_amount ?? 0)
                    ),
                    'free_delivery_above' => $rule->free_delivery_above
                        ?? $settings->free_delivery_above,
                ];

               break;
            }
            $minimumOrder = (float) $rule->minimum_order_amount;

            $globalMinimum = (float) (
                $settings->minimum_order_amount ?? 0
            );

            $minimumOrder = max(
                $minimumOrder,
                $globalMinimum
            );

            $deliveryFee = (float) $rule->delivery_charge;

            $freeDeliveryAbove = $rule->free_delivery_above !== null
                ? (float) $rule->free_delivery_above
                : (float) ($settings->free_delivery_above ?? 0);

            if (
                $freeDeliveryAbove > 0 &&
                $orderAmount !== null &&
                $orderAmount >= $freeDeliveryAbove
            ) {
                $deliveryFee = 0;
            }

            $minimumOrderMet = $orderAmount === null
                || $orderAmount >= $minimumOrder;
            // Log::info('Delivery zone selected', [
            //     'customer_latitude' => $latitude,
            //     'customer_longitude' => $longitude,
            //     'selected_zone_id' => (int) $zone->id,
            //     'selected_zone_name' => $zone->name,
            //     'driving_distance_km' => $distance,
            //     'distance_rule_id' => (int) $rule->id,
            // ]);
            return [
                'success' => true,
                'delivery_available' => true,
                'minimum_order_met' => $minimumOrderMet,

                'message' => !$minimumOrderMet
                    ? 'Minimum order amount of ₹'
                    . number_format($minimumOrder, 2)
                    . ' is required for this delivery distance.'
                    : 'Delivery available.',

                'zone' => [
                    'id' => (int) $zone->id,
                    'name' => $zone->name,
                    'pincode' => $zone->pincode,
                    'latitude' => (float) $zone->latitude,
                    'longitude' => (float) $zone->longitude,
                ],

                'zone_id' => (int) $zone->id,
                'zone_ids' => collect([(int) $zone->id]),

                'distance' => $distance,

                'distance_rule' => [
                    'id' => (int) $rule->id,
                    'from_km' => (float) $rule->from_km,
                    'to_km' => (float) $rule->to_km,
                    'delivery_charge' => (float) $rule->delivery_charge,
                    'minimum_order_amount' => $minimumOrder,
                    'free_delivery_above' =>
                    $rule->free_delivery_above !== null
                        ? (float) $rule->free_delivery_above
                        : null,
                ],

                'delivery_charge' => round($deliveryFee, 2),
                'minimum_order_amount' => $minimumOrder,
                'free_delivery_above' => $freeDeliveryAbove,
            ];
        }
        if ($pausedZoneResponse !== null) {
            return $pausedZoneResponse;
        }
        return [
            ...$this->failure(
                'Delivery is not available for this distance.'
            ),
            'distance' => $nearestDistance,
        ];
    }

    /**
     * Find the distance rule.
     * Ranges are [from_km, to_km), except the final endpoint
     * of the highest matching range is inclusive.
     */
    private function findDistanceRule(
        int $zoneId,
        float $distance
    ): ?object {
        $rule = DB::table('delivery_zone_distance_rules')
            ->where('delivery_zone_id', $zoneId)
            ->where('from_km', '<=', $distance)
            ->where('to_km', '>', $distance)
            ->orderBy('from_km')
            ->first();

        if ($rule) {
            return $rule;
        }

        return DB::table('delivery_zone_distance_rules')
            ->where('delivery_zone_id', $zoneId)
            ->where('from_km', '<=', $distance)
            ->where('to_km', '>=', $distance)
            ->orderByDesc('to_km')
            ->first();
    }

    /**
     * Get Google driving distance in kilometres.
     */
    // private function getGoogleDrivingDistance(
    //     float $originLat,
    //     float $originLng,
    //     float $destinationLat,
    //     float $destinationLng,
    //     string $apiKey
    // ): ?float {
    //     try {
    //         $response = Http::timeout(20)->get(
    //             'https://maps.googleapis.com/maps/api/directions/json',
    //             [
    //                 'origin' => "{$originLat},{$originLng}",
    //                 'destination' => "{$destinationLat},{$destinationLng}",
    //                 'mode' => 'driving',
    //                 'units' => 'metric',
    //                 'key' => $apiKey,
    //             ]
    //         );

    //         $data = $response->json();

    //         if (
    //             !$response->successful() ||
    //             ($data['status'] ?? null) !== 'OK'
    //         ) {
    //             Log::warning('Google driving distance failed', [
    //                 'http_status' => $response->status(),
    //                 'google_status' => $data['status'] ?? null,
    //                 'error_message' => $data['error_message'] ?? null,
    //             ]);

    //             return null;
    //         }

    //         $meters = 0;

    //         foreach ($data['routes'][0]['legs'] ?? [] as $leg) {
    //             $meters += (float) (
    //                 $leg['distance']['value'] ?? 0
    //             );
    //         }

    //         return $meters > 0
    //             ? round($meters / 1000, 2)
    //             : null;
    //     } catch (\Throwable $e) {
    //         Log::error('Driving distance exception', [
    //             'error' => $e->getMessage(),
    //         ]);

    //         return null;
    //     }
    // }

    /**
     * Get the shortest available Google driving route in kilometres.
     */
    private function getGoogleDrivingDistance(
        float $originLat,
        float $originLng,
        float $destinationLat,
        float $destinationLng,
        string $apiKey
    ): ?float {
        try {
            $response = Http::timeout(20)->get(
                'https://maps.googleapis.com/maps/api/directions/json',
                [
                    'origin' => "{$originLat},{$originLng}",
                    'destination' => "{$destinationLat},{$destinationLng}",
                    'mode' => 'driving',
                    'units' => 'metric',
                    'alternatives' => 'true',
                    'key' => $apiKey,
                ]
            );

            $data = $response->json();

            if (
                !$response->successful() ||
                ($data['status'] ?? null) !== 'OK'
            ) {
                // Log::warning('Google driving distance failed', [
                //     'http_status' => $response->status(),
                //     'google_status' => $data['status'] ?? null,
                //     'error_message' => $data['error_message'] ?? null,
                //     'origin' => "{$originLat},{$originLng}",
                //     'destination' => "{$destinationLat},{$destinationLng}",
                // ]);

                return null;
            }

            // Calculate total driving distance for every returned route.
            $routeDistances = collect($data['routes'] ?? [])
                ->map(function ($route) {
                    $meters = collect($route['legs'] ?? [])
                        ->sum(
                            fn($leg) =>
                            (float) ($leg['distance']['value'] ?? 0)
                        );

                    return $meters > 0
                        ? round($meters / 1000, 3)
                        : null;
                })
                ->filter(fn($distance) => $distance !== null)
                ->values();

            if ($routeDistances->isEmpty()) {
                Log::warning('Google returned no valid route distances', [
                    'origin' => "{$originLat},{$originLng}",
                    'destination' => "{$destinationLat},{$destinationLng}",
                ]);

                return null;
            }

            // Select the shortest available driving route.
            $shortestDistance = (float) $routeDistances->min();

            // Log::info('MASTYA GOOGLE DRIVING DISTANCE', [
            //     'zone_coordinates' => "{$destinationLat},{$destinationLng}",
            //     'customer_coordinates' => "{$originLat},{$originLng}",
            //     'available_route_distances_km' => $routeDistances->all(),
            //     'selected_driving_distance_km' => $shortestDistance,
            // ]);

            return $shortestDistance;
        } catch (\Throwable $e) {
            Log::error('Driving distance exception', [
                'origin' => "{$originLat},{$originLng}",
                'destination' => "{$destinationLat},{$destinationLng}",
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Backward-compatible delivery availability method.
     */
    public function check(float $latitude, float $longitude): array
    {
        return $this->checkLocation($latitude, $longitude);
    }


    private function failure(string $message): array
    {
        return [
            'success' => false,
            'delivery_available' => false,
            'minimum_order_met' => false,
            'message' => $message,
            'zone' => null,
            'zone_id' => null,
            'zone_ids' => collect(),
            'distance' => null,
            'distance_rule' => null,
            'delivery_charge' => 0,
            'minimum_order_amount' => 0,
            'free_delivery_above' => null,
        ];
    }
}
