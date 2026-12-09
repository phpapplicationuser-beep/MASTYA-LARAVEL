<?php

namespace App\Exports;

use App\Models\Order;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class SalesReportExport implements FromCollection, WithHeadings
{
    protected $request;

    public function __construct(Request $request)
    {
        $this->request = $request;
    }

    public function collection()
    {
        $query = Order::with('user');

        if ($this->request->filled('from_date')) {

            $query->whereDate(
                'created_at',
                '>=',
                $this->request->from_date
            );

        }

        if ($this->request->filled('to_date')) {

            $query->whereDate(
                'created_at',
                '<=',
                $this->request->to_date
            );

        }

        if ($this->request->filled('status')) {

            $query->where(
                'status',
                $this->request->status
            );

        }

        if ($this->request->filled('payment_status')) {

            $query->where(
                'payment_status',
                $this->request->payment_status
            );

        }

        return $query->latest()->get()->map(function ($order) {

            return [

                $order->order_number,

                optional($order->user)->name,

                optional($order->user)->phone,

                $order->payment_method,

                $order->payment_status,

                $order->status,

                $order->subtotal,

                $order->tax_amount,

                $order->delivery_charge,

                $order->discount_amount,

                $order->total_amount,

                $order->created_at->format('d-m-Y H:i'),

            ];

        });
    }

    public function headings(): array
    {
        return [

            'Order No',

            'Customer',

            'Phone',

            'Payment Method',

            'Payment Status',

            'Order Status',

            'Subtotal',

            'Tax',

            'Delivery Charge',

            'Discount',

            'Grand Total',

            'Order Date'

        ];
    }
}