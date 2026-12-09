<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Complaint;

class ComplaintController extends Controller
{
    public function index(Request $request)
{
    $query = Complaint::with([
        'user',
        'order',
        'deliveryZone'
    ]);

    /*
    |--------------------------------------------------------------------------
    | General Search
    | User Name / Phone / Email / Order Number
    |--------------------------------------------------------------------------
    */
    if ($request->filled('search')) {

        $search = trim($request->search);

        $query->where(function ($q) use ($search) {

            $q->whereHas('user', function ($userQuery) use ($search) {

                $userQuery
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");

            })->orWhereHas('order', function ($orderQuery) use ($search) {

                $orderQuery->where(
                    'order_number',
                    'like',
                    "%{$search}%"
                );

            });

        });
    }

    /*
    |--------------------------------------------------------------------------
    | Order Number
    |--------------------------------------------------------------------------
    */
    if ($request->filled('order_number')) {

        $orderNumber = trim($request->order_number);

        $query->whereHas('order', function ($q) use ($orderNumber) {

            $q->where(
                'order_number',
                'like',
                "%{$orderNumber}%"
            );

        });
    }

    /*
    |--------------------------------------------------------------------------
    | Delivery Zone
    |--------------------------------------------------------------------------
    */
    if ($request->filled('delivery_zone_id')) {

        $query->where(
            'delivery_zone_id',
            $request->delivery_zone_id
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Date From
    |--------------------------------------------------------------------------
    */
    if ($request->filled('date_from')) {

        $query->whereDate(
            'created_at',
            '>=',
            $request->date_from
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Date To
    |--------------------------------------------------------------------------
    */
    if ($request->filled('date_to')) {

        $query->whereDate(
            'created_at',
            '<=',
            $request->date_to
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    */
    $complaints = $query
        ->latest()
        ->paginate($request->get('per_page', 15))
        ->withQueryString();

    return response()->json([
        'status' => true,
        'data' => $complaints
    ]);
}

    public function show($id)
    {
        return response()->json([
            'status' => true,
            'data' => Complaint::with([
                'user',
                'order'
            ])->findOrFail($id)
        ]);
    }

    public function reply(Request $request, $id)
    {
        $request->validate([
            'response' => 'required'
        ]);

        $complaint = Complaint::findOrFail($id);

        $complaint->update([
            'admin_response' => $request->response,
            'status' => 'resolved'
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Reply sent'
        ]);
    }

    public function destroy($id)
    {
        $complaint = Complaint::findOrFail($id);

        $complaint->delete();

        return response()->json([
            'status' => true,
            'message' => 'Complaint deleted successfully'
        ]);
    }
    public function changeStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required'
        ]);

        $complaint = Complaint::findOrFail($id);

        $complaint->status = $request->status;
        $complaint->save();

        return response()->json([
            'status' => true,
            'message' => 'Status updated'
        ]);
    }
}
