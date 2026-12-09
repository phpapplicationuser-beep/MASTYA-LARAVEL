<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\InventoryLog;
use App\Models\DeliveryZone;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class InventoryHistoryController extends Controller
{
    public function index(Request $request, string $product)
    {
        $validated = $request->validate([
            'delivery_zone_id' => [
                'nullable',
                'integer',
                'exists:delivery_zones,id',
            ],
            'from_date' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            'to_date' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:from_date',
            ],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $productModel = Product::query()
            ->where(function ($query) use ($product) {
                $query->where('id', $product)
                    ->orWhere('slug', $product);
            })
            ->firstOrFail();

        $query = InventoryLog::query()
            ->where('inventory_logs.product_id', $productModel->id)
            ->leftJoin(
                'delivery_zones',
                'delivery_zones.id',
                '=',
                'inventory_logs.delivery_zone_id'
            )
            ->leftJoin(
                'product_variants',
                'product_variants.id',
                '=',
                'inventory_logs.product_variant_id'
            )
            ->leftJoin(
                'admins',
                'admins.id',
                '=',
                'inventory_logs.performed_by'
            )
            ->select([
                'inventory_logs.*',
                'delivery_zones.name as zone_name',
                'product_variants.weight as variant_weight',
                'product_variants.size as variant_size',
                'admins.name as performed_by_name',
            ]);

        if (!empty($validated['delivery_zone_id'])) {
            $query->where(
                'inventory_logs.delivery_zone_id',
                $validated['delivery_zone_id']
            );
        }

        if (!empty($validated['from_date'])) {
            $query->whereDate(
                'inventory_logs.created_at',
                '>=',
                $validated['from_date']
            );
        }

        if (!empty($validated['to_date'])) {
            $query->whereDate(
                'inventory_logs.created_at',
                '<=',
                $validated['to_date']
            );
        }

        $logs = $query
            ->orderByDesc('inventory_logs.created_at')
            ->orderByDesc('inventory_logs.id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'product' => [
                'id' => $productModel->id,
                'name' => $productModel->name,
                'slug' => $productModel->slug,
            ],
            'filters' => [
                'delivery_zone_id' =>
                    $validated['delivery_zone_id'] ?? null,
                'from_date' => $validated['from_date'] ?? null,
                'to_date' => $validated['to_date'] ?? null,
            ],
            'zones' => DeliveryZone::query()
                ->select('id', 'name')
                ->orderBy('name')
                ->get(),
            'logs' => $logs,
        ]);
    }
}
