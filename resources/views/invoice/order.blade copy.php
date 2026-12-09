<!DOCTYPE html>
<html>

<head>

<meta charset="utf-8">

<style>

body{
font-family: DejaVu Sans,sans-serif;
font-size:13px;
color:#333;
}

.header{
width:100%;
border-bottom:2px solid #0B7A3D;
padding-bottom:10px;
margin-bottom:20px;
}

.logo{
width:170px;
}

.title{
float:right;
font-size:28px;
font-weight:bold;
color:#0B7A3D;
}

table{
width:100%;
border-collapse:collapse;
margin-top:15px;
}

th{
background:#0B7A3D;
color:white;
padding:8px;
}

td{
padding:8px;
border:1px solid #ddd;
}

.total-table{
width:40%;
float:right;
margin-top:20px;
}

.footer{
margin-top:60px;
text-align:center;
font-size:11px;
color:#777;
}

.address-box{
margin-top:20px;
}

</style>

</head>

<body>

<div class="header">

<table border="0">

<tr>

<td width="50%">

<img
src="{{ public_path('logo-full.png') }}"
class="logo">

</td>

<td width="50%" align="right">

<h1>INVOICE</h1>

Invoice No

<b>{{ $order->order_number }}</b>

<br><br>

Date

{{ $order->created_at->format('d M Y') }}

</td>

</tr>

</table>

</div>

<table border="0">

<tr>

<td width="50%">

<b>Customer</b>

<br>

{{ $order->user->name }}

<br>

{{ $order->user->phone }}

<br>

{{ $order->address->address }}

<br>

{{ $order->address->city }}

<br>

{{ $order->address->state }}

<br>

{{ $order->address->pincode }}

</td>

<td width="50%">

<b>Payment Method</b>

<br>

{{ ucfirst($order->payment_method) }}

<br><br>

<b>Payment Status</b>

<br>

{{ ucfirst($order->payment_status) }}

<br><br>

<b>Order Status</b>

<br>

{{ ucfirst($order->status) }}

</td>

</tr>

</table>

<table>

<tr>

<th>#</th>

<th>Product</th>

<th>Weight</th>

<th>Cutting Style</th>

<th>Qty</th>

<th>Price</th>

<th>Total</th>

</tr>

@foreach($order->items as $item)

<tr>

<td>{{ $loop->iteration }}</td>

<td>{{ $item->product_name }}</td>

<td>{{ $item->weight_label }}</td>

<td>{{ $item->cutting_style_name }}</td>

<td>{{ $item->quantity }}</td>

<td>₹ {{ number_format($item->price,2) }}</td>

<td>₹ {{ number_format($item->total,2) }}</td>

</tr>

@endforeach

</table>

<table class="total-table">

<tr>

<td>Subtotal</td>

<td align="right">

₹ {{ number_format($order->subtotal,2) }}

</td>

</tr>

<tr>

<td>Tax</td>

<td align="right">

₹ {{ number_format($order->tax_amount,2) }}

</td>

</tr>

<tr>

<td>Delivery Charge</td>

<td align="right">

₹ {{ number_format($order->delivery_charge,2) }}

</td>

</tr>

<tr>

<td>Discount</td>

<td align="right">

- ₹ {{ number_format($order->discount_amount,2) }}

</td>

</tr>

<tr>

<td>

<b>Grand Total</b>

</td>

<td align="right">

<b>

₹ {{ number_format($order->total_amount,2) }}

</b>

</td>

</tr>

</table>

<div style="clear:both"></div>

<div class="footer">

Thank you for shopping with

<b>Mastya Mart</b>

<br>

Fresh Seafood Delivered to Your Doorstep

</div>

</body>

</html>