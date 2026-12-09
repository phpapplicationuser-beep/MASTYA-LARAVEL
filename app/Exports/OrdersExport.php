<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithMapping;

class OrdersExport implements FromCollection, WithHeadings, ShouldAutoSize
{
    protected $query;

    public function __construct($query)
    {
        $this->query = $query;
    }

    public function collection()
    {
        $orders = $this->query
            ->with([
                'user',
                'address',
                'deliveryZone',
                'slot',
                'deliveryAgent',
                'coupon',
                'items',
                'payment',
                'payments',
                'proof',
            ])
            ->get();

        $rows = collect();

        foreach ($orders as $order) {
            $items = $order->items;

            // Keep orders without products in the export too.
            if ($items->isEmpty()) {
                $items = collect([null]);
            }

            foreach ($items as $item) {
                $user = $order->user;
                $address = $order->address;
                $zone = $order->deliveryZone;
                $slot = $order->slot;
                $agent = $order->deliveryAgent;
                $coupon = $order->coupon;

                $rows->push([
                    // Order details
                    'Order ID' => $order->id,
                    'Order Number' => $order->order_number,
                    'Order Status' => $order->status,
                    'Order Through' => $order->order_through,
                    'Order Date' => $order->created_at?->format('Y-m-d H:i:s'),
                    'Last Updated' => $order->updated_at?->format('Y-m-d H:i:s'),
                    'Confirmed At' => $order->confirmed_at?->format('Y-m-d H:i:s'),
                    'Out for Delivery At' => $order->out_for_delivery_at,
                    'Delivered At' => $order->delivered_at,
                    'Cancelled At' => $order->cancelled_at?->format('Y-m-d H:i:s'),
                    'Cancellation Reason' => $order->cancelled_reason,

                    // Customer details
                    'Customer ID' => $user?->id ?? $order->user_id,
                    'Customer Name' => $user?->name ?? $address?->name,
                    'Customer Email' => $user?->email,
                    'Customer Phone' => $user?->phone ?? $address?->phone,
                    'Customer Gender' => $user?->gender,
                    'Customer Date of Birth' => $user?->date_of_birth,
                    'Customer Active' => $user?->is_active,

                    // Delivery address
                    'Address ID' => $address?->id ?? $order->customer_address_id,
                    'Address Type' => $address?->type,
                    'Address Name' => $address?->name,
                    'Address Phone' => $address?->phone,
                    'Address' => $address?->address,
                    'Landmark' => $address?->landmark,
                    'City' => $address?->city,
                    'State' => $address?->state,
                    'Pincode' => $address?->pincode,
                    'Country' => $address?->country,
                    'Latitude' => $address?->latitude,
                    'Longitude' => $address?->longitude,

                    // Delivery zone / store
                    'Delivery Zone ID' => $zone?->id ?? $order->delivery_zone_id,
                    'Delivery Zone / Store' => $zone?->name,
                    'Store Pincode' => $zone?->pincode,
                    'Store Address' => $zone?->address,
                    'Store Latitude' => $zone?->latitude,
                    'Store Longitude' => $zone?->longitude,
                    'Maximum Delivery Distance KM' => $zone?->max_distance_km,

                    // Delivery distance
                    'Delivery Distance KM' => $order->delivery_distance_km,
                    'Delivery Charge' => $order->delivery_charge,

                    // Delivery date / slot
                    'Delivery Date' => $order->delivery_date,
                    'Delivery Day' => $order->delivery_day,
                    'Delivery Slot ID' => $slot?->id ?? $order->delivery_slot_id,
                    'Delivery Slot' => $slot?->title,
                    'Slot Start Time' => $slot?->formatted_start_time ?? $slot?->start_time,
                    'Slot End Time' => $slot?->formatted_end_time ?? $slot?->end_time,
                    'Delivery Start Time' => $slot?->formatted_delivery_start_time ?? $slot?->delivery_start_time,
                    'Delivery End Time' => $slot?->formatted_delivery_end_time ?? $slot?->delivery_end_time,

                    // Delivery partner
                    'Delivery Partner ID' => $agent?->id ?? $order->delivery_agent_id,
                    'Delivery Partner Name' => $agent?->name,
                    'Delivery Partner Phone' => $agent?->phone,

                    // Payment / coupon
                    'Payment Method' => $order->payment_method,
                    'Payment Status' => $order->payment_status,
                    'Coupon ID' => $order->coupon_id,
                    'Coupon Code' => $coupon?->code,
                    'Subtotal' => $order->subtotal,
                    'Discount Amount' => $order->discount_amount,
                    'Tax Amount' => $order->tax_amount,
                    'Total Amount' => $order->total_amount,

                    // Product details — one row per order item
                    'Order Item ID' => $item?->id,
                    'Product ID' => $item?->product_id,
                    'Product Name' => $item?->product_name,
                    'Weight Variant ID' => $item?->weight_variant_id,
                    'Weight / Variant' => $item?->weight_label,
                    'Cutting Style ID' => $item?->cutting_style_id,
                    'Cutting Style' => $item?->cutting_style_name,
                    'Size' => $item?->size,
                    'Unit Price' => $item?->price,
                    'Quantity' => $item?->quantity,
                    'Product Total' => $item?->total,
                    'Product Note' => $item?->note,

                    // Delivery proof
                    'Delivery Proof URL' => $order->proof?->image_url,
                ]);
            }
        }

        return $rows;
    }

    public function headings(): array
    {
        return [
            'Order ID',
            'Order Number',
            'Order Status',
            'Order Through',
            'Order Date',
            'Last Updated',
            'Confirmed At',
            'Out for Delivery At',
            'Delivered At',
            'Cancelled At',
            'Cancellation Reason',

            'Customer ID',
            'Customer Name',
            'Customer Email',
            'Customer Phone',
            'Customer Gender',
            'Customer Date of Birth',
            'Customer Active',

            'Address ID',
            'Address Type',
            'Address Name',
            'Address Phone',
            'Address',
            'Landmark',
            'City',
            'State',
            'Pincode',
            'Country',
            'Latitude',
            'Longitude',

            'Delivery Zone ID',
            'Delivery Zone / Store',
            'Store Pincode',
            'Store Address',
            'Store Latitude',
            'Store Longitude',
            'Maximum Delivery Distance KM',

            'Delivery Distance KM',
            'Delivery Charge',

            'Delivery Date',
            'Delivery Day',
            'Delivery Slot ID',
            'Delivery Slot',
            'Slot Start Time',
            'Slot End Time',
            'Delivery Start Time',
            'Delivery End Time',

            'Delivery Partner ID',
            'Delivery Partner Name',
            'Delivery Partner Phone',

            'Payment Method',
            'Payment Status',
            'Coupon ID',
            'Coupon Code',
            'Subtotal',
            'Discount Amount',
            'Tax Amount',
            'Total Amount',

            'Order Item ID',
            'Product ID',
            'Product Name',
            'Weight Variant ID',
            'Weight / Variant',
            'Cutting Style ID',
            'Cutting Style',
            'Size',
            'Unit Price',
            'Quantity',
            'Product Total',
            'Product Note',

            'Delivery Proof URL',
        ];
    }
}