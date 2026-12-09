<?php

namespace App\Services;

use App\Models\DeliveryZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DeliveryZoneService
{
    /**
     * Check whether delivery is available at the given location.
     */
    public function checkLocation(
        float $latitude,
        float $longitude,
        ?float $orderAmount = null
    ): array {
        $settings = DB::table('web_settings')->first();

        $globalMinimum = (float) ($settings->minimum_order_amount ?? 0);
        $globalFreeDelivery = $settings->free_delivery_above ?? null;

        $defaultResponse = [
            'success' => false,
            'delivery_available' => false,
            'minimum_order_met' => true,
            'message' => 'Delivery is not available for this location.',
            'zone' => null,
            'zone_id' => null,
            'zone_ids' => collect(),
            'distance' => null,
            'distance_rule' => null,
            'delivery_charge' => 0,
            'minimum_order_amount' => $globalMinimum,
            'free_delivery_above' => $globalFreeDelivery,
        ];

        try {
            // Get active, non-paused zones ordered by straight-line distance.
            // max_distance_km is intentionally not used here.
            $zones = DeliveryZone::query()
                ->where('is_active', 1)
                //  ->where('pause_orders', 0)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->select('delivery_zones.*')
                ->selectRaw(
                    '(
                        6371 * ACOS(
                            LEAST(1, GREATEST(-1,
                                COS(RADIANS(?))
                                * COS(RADIANS(latitude))
                                * COS(RADIANS(longitude) - RADIANS(?))
                                + SIN(RADIANS(?))
                                * SIN(RADIANS(latitude))
                            ))
                        )
                    ) AS straight_distance',
                    [$latitude, $longitude, $latitude]
                )
                ->orderBy('straight_distance')
                ->get();

            if ($zones->isEmpty()) {
                return $defaultResponse;
            }
            $pausedZoneResponse = null;
            foreach ($zones as $zone) {
                // Use road distance when Google Maps API is configured.
                $distance = $this->getDrivingDistance(
                    $latitude,
                    $longitude,
                    (float) $zone->latitude,
                    (float) $zone->longitude,
                    $settings->google_map_api_key ?? null
                );

                // If road distance could not be obtained, use straight-line distance.
                if ($distance === null) {
                    $distance = (float) $zone->straight_distance;
                }

                $distance = round($distance, 2);

                // Find the applicable distance rule for this zone.
                $rule = $this->findDistanceRule((int) $zone->id, $distance);

                // No matching distance rule means this zone cannot serve the address.
                if (!$rule) {
                    continue;
                }
                // Remember a matching paused zone, but check other active zones first.
                if ((int) $zone->pause_orders === 1) {
                    $pausedZoneResponse = [
                        'success' => false,
                        'delivery_available' => false,
                        'minimum_order_met' => false,
                        'message' => 'Delivery is temporarily paused in this area due to high demand. Please try again later.',
                        'zone' => $zone,
                        'zone_id' => $zone->id,
                        'zone_ids' => collect([(int) $zone->id]),
                        'distance' => $distance,
                        'distance_rule' => [
                            'id' => $rule->id,
                            'delivery_zone_id' => $rule->delivery_zone_id,
                            'from_km' => $rule->from_km,
                            'to_km' => $rule->to_km,
                            'delivery_charge' => $rule->delivery_charge,
                            'minimum_order_amount' => $rule->minimum_order_amount,
                            'free_delivery_above' => $rule->free_delivery_above,
                        ],
                        'delivery_charge' => 0,
                        'minimum_order_amount' => max(
                            $globalMinimum,
                            (float) ($rule->minimum_order_amount ?? 0)
                        ),
                        'free_delivery_above' => $rule->free_delivery_above
                            ?? $globalFreeDelivery,
                    ];

                    break;
                }
                $ruleMinimum = (float) ($rule->minimum_order_amount ?? 0);
                $minimumOrder = max($globalMinimum, $ruleMinimum);

                $freeDeliveryAbove = $rule->free_delivery_above
                    ?? $globalFreeDelivery;

                $minimumOrderMet = $orderAmount === null
                    || $orderAmount >= $minimumOrder;

                $deliveryCharge = (float) ($rule->delivery_charge ?? 0);

                if (
                    $orderAmount !== null
                    && $freeDeliveryAbove !== null
                    && $orderAmount >= (float) $freeDeliveryAbove
                ) {
                    $deliveryCharge = 0;
                }

                $message = $minimumOrderMet
                    ? 'Delivery is available for this location.'
                    : 'Minimum order amount is ₹' .
                    number_format($minimumOrder, 2) .
                    ' for this delivery location.';

                return [
                    'success' => true,
                    'delivery_available' => true,
                    'minimum_order_met' => $minimumOrderMet,
                    'message' => $message,
                    'zone' => $zone,
                    'zone_id' => $zone->id,
                    'zone_ids' => collect([(int) $zone->id]),
                    'distance' => $distance,
                    'distance_rule' => [
                        'id' => $rule->id,
                        'delivery_zone_id' => $rule->delivery_zone_id,
                        'from_km' => $rule->from_km,
                        'to_km' => $rule->to_km,
                        'delivery_charge' => $rule->delivery_charge,
                        'minimum_order_amount' => $rule->minimum_order_amount,
                        'free_delivery_above' => $rule->free_delivery_above,
                    ],
                    'delivery_charge' => $deliveryCharge,
                    'minimum_order_amount' => $minimumOrder,
                    'free_delivery_above' => $freeDeliveryAbove,
                ];
            }
            if ($pausedZoneResponse !== null) {
                return $pausedZoneResponse;
            }
            return $defaultResponse;
        } catch (\Throwable $e) {
            Log::error('DeliveryZoneService checkLocation failed', [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'error' => $e->getMessage(),
            ]);

            return array_merge($defaultResponse, [
                'message' => 'Unable to verify delivery availability. Please try again.',
            ]);
        }
    }

    /**
     * Find the nearest active zone using straight-line distance.
     * Kept for existing code that still calls findZone().
     */
    public function findZone(float $latitude, float $longitude): ?array
    {
        $result = $this->checkLocation($latitude, $longitude);

        if (!$result['delivery_available']) {
            return null;
        }

        return [
            'zone' => $result['zone'],
            'distance' => $result['distance'],
        ];
    }

    /**
     * Get a matching distance rule.
     *
     * Uses [from_km, to_km) first, then allows an exact upper boundary
     * if no next rule starts at that distance.
     */
    private function findDistanceRule(int $zoneId, float $distance): ?object
    {
        $rules = DB::table('delivery_zone_distance_rules')
            ->where('delivery_zone_id', $zoneId)
            ->orderBy('from_km')
            ->get();

        $rule = $rules->first(function ($rule) use ($distance) {
            return $distance >= (float) $rule->from_km
                && $distance < (float) $rule->to_km;
        });

        if ($rule) {
            return $rule;
        }

        return $rules->first(function ($rule) use ($distance, $rules) {
            if (abs($distance - (float) $rule->to_km) > 0.0001) {
                return false;
            }

            // Do not let a previous rule claim a boundary that belongs
            // to the next rule.
            return !$rules->contains(function ($next) use ($rule) {
                return (float) $next->from_km === (float) $rule->to_km;
            });
        });
    }

    /**
     * Get Google Maps driving distance in kilometres.
     * Returns null when the API key/request/result is unavailable.
     */

    private function getDrivingDistance(
        float $customerLat,
        float $customerLng,
        float $zoneLat,
        float $zoneLng,
        ?string $apiKey
    ): ?float {
        if (!$apiKey) {
            Log::warning('Google Maps API key is missing for delivery distance.');
            return null;
        }

        try {
            $response = Http::timeout(15)->get(
                'https://maps.googleapis.com/maps/api/directions/json',
                [
                    // Match Google Maps: store to customer
                    'origin' => "{$zoneLat},{$zoneLng}",
                    'destination' => "{$customerLat},{$customerLng}",
                    'mode' => 'driving',
                    'alternatives' => 'true',
                    'units' => 'metric',
                    'key' => $apiKey,
                ]
            );

            $data = $response->json();

            if (!$response->successful() || ($data['status'] ?? null) !== 'OK') {
                Log::warning('Google Directions API did not return a route', [
                    'http_status' => $response->status(),
                    'google_status' => $data['status'] ?? null,
                    'google_error' => $data['error_message'] ?? null,
                    'zone_coordinates' => "{$zoneLat},{$zoneLng}",
                    'customer_coordinates' => "{$customerLat},{$customerLng}",
                ]);

                return null;
            }

            $routes = $data['routes'] ?? [];

            if (empty($routes)) {
                Log::warning('Google Directions API returned no routes.');
                return null;
            }

            $distances = [];

            foreach ($routes as $route) {
                $meters = $route['legs'][0]['distance']['value'] ?? null;

                if ($meters !== null) {
                    $distances[] = $meters / 1000;
                }
            }

            if (empty($distances)) {
                return null;
            }

            // Select the shortest driving route returned by Google.
            $distance = min($distances);

            // Log::info('MASTYA GOOGLE DRIVING DISTANCE', [
            //     'zone_coordinates' => "{$zoneLat},{$zoneLng}",
            //     'customer_coordinates' => "{$customerLat},{$customerLng}",
            //     'available_route_distances_km' => $distances,
            //     'selected_driving_distance_km' => round($distance, 3),
            // ]);

            return $distance;
        } catch (\Throwable $e) {
            Log::error('Google Maps distance request failed', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
