<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminNotificationController extends Controller
{
    public function index(Request $request)
    {
        $admin = auth('admin-api')->user();

        $query = Notification::where('receiver_type', 'admin')
            ->where(function ($q) use ($admin) {
                $q->whereNull('user_id')
                    ->orWhere('user_id', $admin->id);
            });

        // Delivery zone filter
        if ($request->filled('delivery_zone_id')) {

            $zoneId = $request->delivery_zone_id;

            $query->where(function ($q) use ($zoneId) {

                // Directly stored zone
                $q->where('notifications.delivery_zone_id', $zoneId)

                    // Zone comes from referenced order
                    ->orWhere(function ($q) use ($zoneId) {

                        $q->whereNull('notifications.delivery_zone_id')
                            ->where('notifications.reference_type', 'order')
                            ->whereExists(function ($sub) use ($zoneId) {

                                $sub->select(DB::raw(1))
                                    ->from('orders')
                                    ->whereColumn(
                                        'orders.id',
                                        'notifications.reference_id'
                                    )
                                    ->where('orders.delivery_zone_id', $zoneId);
                            });
                    })

                    // Zone comes from referenced complaint
                    ->orWhere(function ($q) use ($zoneId) {

                        $q->whereNull('notifications.delivery_zone_id')
                            ->where('notifications.reference_type', 'complaint')
                            ->whereExists(function ($sub) use ($zoneId) {

                                $sub->select(DB::raw(1))
                                    ->from('complaints')
                                    ->whereColumn(
                                        'complaints.id',
                                        'notifications.reference_id'
                                    )
                                    ->where('complaints.delivery_zone_id', $zoneId);
                            });
                    })

                    // Zone comes from referenced callback request
                    ->orWhere(function ($q) use ($zoneId) {

                        $q->whereNull('notifications.delivery_zone_id')
                            ->where('notifications.reference_type', 'callback_request')
                            ->whereExists(function ($sub) use ($zoneId) {

                                $sub->select(DB::raw(1))
                                    ->from('callback_requests')
                                    ->whereColumn(
                                        'callback_requests.id',
                                        'notifications.reference_id'
                                    )
                                    ->where('callback_requests.delivery_zone_id', $zoneId);
                            });
                    });
            });
        }


        // Notification type filter
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        $notifications = $query
            ->with('deliveryZone:id,name')
            ->latest()
            ->get()
            ->map(function ($item) {

                $zoneId = $this->getNotificationZoneId($item);

                $zoneName = $item->deliveryZone?->name;

                if (!$zoneName && $zoneId) {
                    $zoneName = DB::table('delivery_zones')
                        ->where('id', $zoneId)
                        ->value('name');
                }

                return [
                    'id'               => $item->id,
                    'delivery_zone_id' => $zoneId,
                    'delivery_zone'    => $zoneName,
                    'type'             => $item->type,
                    'title'            => $item->title,
                    'message'          => $item->message,
                    'reference_id'     => $item->reference_id,
                    'reference_type'   => $item->reference_type,
                    'is_read'          => !is_null($item->read_at),
                    'created_at'       => $item->created_at?->diffForHumans(),
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $notifications
        ]);
    }

    private function getNotificationZoneId($notification)
    {
        if ($notification->delivery_zone_id) {
            return $notification->delivery_zone_id;
        }

        if (!$notification->reference_id || !$notification->reference_type) {
            return null;
        }

        return match ($notification->reference_type) {

            'order' => DB::table('orders')
                ->where('id', $notification->reference_id)
                ->value('delivery_zone_id'),

            'complaint' => DB::table('complaints')
                ->where('id', $notification->reference_id)
                ->value('delivery_zone_id'),

            'callback_request' => DB::table('callback_requests')
                ->where('id', $notification->reference_id)
                ->value('delivery_zone_id'),

            default => null,
        };
    }

    public function types()
    {
        $types = Notification::where('receiver_type', 'admin')
            ->whereNotNull('type')
            ->where('type', '!=', '')
            ->select('type')
            ->distinct()
            ->orderBy('type')
            ->pluck('type');

        return response()->json([
            'success' => true,
            'data' => $types
        ]);
    }
    public function unreadCount()
    {
        $admin = auth('admin-api')->user();

        $count = Notification::where('receiver_type', 'admin')
            ->where(function ($q) use ($admin) {
                $q->whereNull('user_id')
                    ->orWhere('user_id', $admin->id);
            })
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'success' => true,
            'count' => $count
        ]);
    }

    public function markAsRead($id)
    {
        $admin = auth('admin-api')->user();

        $notification = Notification::where('receiver_type', 'admin')
            ->where(function ($q) use ($admin) {
                $q->whereNull('user_id')
                    ->orWhere('user_id', $admin->id);
            })
            ->findOrFail($id);

        $notification->update([
            'read_at' => now()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as read'
        ]);
    }

    public function markAllRead()
    {
        $admin = auth('admin-api')->user();

        Notification::where('receiver_type', 'admin')
            ->where(function ($q) use ($admin) {
                $q->whereNull('user_id')
                    ->orWhere('user_id', $admin->id);
            })
            ->whereNull('read_at')
            ->update([
                'read_at' => now()
            ]);

        return response()->json([
            'success' => true,
            'message' => 'All notifications marked as read'
        ]);
    }
}
