<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">

    <style>
        body{
            font-family: DejaVu Sans, sans-serif;
            font-size:12px;
        }

        table{
            width:100%;
            border-collapse:collapse;
            margin-top:15px;
        }

        th,td{
            border:1px solid #ddd;
            padding:6px;
        }

        th{
            background:#f5f5f5;
        }

        h2{
            margin-bottom:10px;
        }
    </style>
</head>

<body>

<h2>Sales Report</h2>

<table>

    <thead>
    <tr>
        <th>Order No</th>
        <th>Customer</th>
        <th>Phone</th>
        <th>Payment</th>
        <th>Status</th>
        <th>Total</th>
        <th>Date</th>
    </tr>
    </thead>

    <tbody>

    @foreach($orders as $order)

        <tr>
            <td>{{ $order->order_number }}</td>
            <td>{{ optional($order->user)->name }}</td>
            <td>{{ optional($order->user)->phone }}</td>
            <td>{{ $order->payment_status }}</td>
            <td>{{ $order->status }}</td>
            <td>₹{{ $order->total_amount }}</td>
            <td>{{ $order->created_at->format('d-m-Y H:i') }}</td>
        </tr>

    @endforeach

    </tbody>

</table>

</body>
</html>