<!DOCTYPE html>
<html>
<head>
    <title>Orders Report</title>

    <style>
        body{
            font-family: sans-serif;
        }

        table{
            width:100%;
            border-collapse: collapse;
        }

        th,td{
            border:1px solid #ddd;
            padding:8px;
            font-size:12px;
        }

        th{
            background:#f5f5f5;
        }
    </style>
</head>
<body>

<h2>Orders Report</h2>

<table>
    <thead>
        <tr>
            <th>Order No</th>
            <th>Customer</th>
            <th>Status</th>
            <th>Payment</th>
            <th>Amount</th>
            <th>Date</th>
        </tr>
    </thead>

    <tbody>

    @foreach($orders as $order)

        <tr>
            <td>{{ $order->order_number }}</td>
            <td>{{ $order->customer_name }}</td>
            <td>{{ $order->status }}</td>
            <td>{{ $order->payment_status }}</td>
            <td>{{ $order->total_amount }}</td>
            <td>{{ $order->created_at }}</td>
        </tr>

    @endforeach

    </tbody>

</table>

</body>
</html>