<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Invoice - {{ $order->order_number }}</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        @page {
            margin: 18px;
        }

        body {
            font-family: DejaVu Sans, sans-serif;
            color: #2d3748;
            font-size: 12px;
            line-height: 1.6;
            background: #ffffff;
        }

        .invoice {
            width: 100%;
            border: 1px solid #dce3e8;
            background: #fff;
            overflow: hidden;
        }

        /*--------------------------------------------------------------
            HEADER
        --------------------------------------------------------------*/

        .header {
            position: relative;
            background: #0d8b87;
            height: 165px;
            overflow: hidden;
        }

        /* Large White Curve */

        .header:before {

            content: "";

            position: absolute;

            width: 130%;

            height: 220px;

            background: #ffffff;

            border-radius: 0 0 100% 0;

            top: 45px;

            left: -8%;

            transform: rotate(-2deg);

        }

        /* Accent Curve */

        .header:after {

            content: "";

            position: absolute;

            width: 130%;

            height: 210px;

            border-bottom: 3px solid #6fd6d2;

            border-radius: 0 0 100% 0;

            top: 43px;

            left: -8%;

            transform: rotate(-2deg);

        }

        .header-content {

            position: relative;

            z-index: 10;

            padding: 22px 35px;

        }

        .header-table {

            width: 100%;

            border: none;

        }

        .header-table td {

            border: none;

            vertical-align: top;

        }

        .logo {

            width: 170px;

            margin-bottom: 12px;

        }

        .company-name {

            font-size: 26px;

            color: #ffffff;

            font-weight: bold;

            letter-spacing: 1px;

        }

        .company-tagline {

            color: #dffdfc;

            font-size: 12px;

            margin-top: 4px;

        }

        .invoice-title {

            font-size: 42px;

            color: #0d8b87;

            font-weight: bold;

            text-align: right;

            margin-top: 45px;

            letter-spacing: 2px;

        }

        /*--------------------------------------------------------------
            COMPANY INFO
        --------------------------------------------------------------*/

        .company-info {

            padding: 25px 35px 10px;

        }

        .company-table {

            width: 100%;

            border: none;

        }

        .company-table td {

            border: none;

            vertical-align: top;

        }

        .company-address h4 {

            color: #0d8b87;

            font-size: 16px;

            margin-bottom: 8px;

        }

        .company-address {

            font-size: 12px;

            color: #555;

            line-height: 22px;

        }

        .invoice-info {

            width: 250px;

            float: right;

            border: 1px solid #d9e4e8;

            border-radius: 8px;

            overflow: hidden;

        }

        .invoice-info table {

            width: 100%;

            border-collapse: collapse;

        }

        .invoice-info td {

            border: 1px solid #eef3f5;

            padding: 8px 12px;

            font-size: 12px;

        }

        .invoice-info td:first-child {

            background: #f7fbfb;

            font-weight: bold;

            color: #0d8b87;

            width: 45%;

        }

        /*--------------------------------------------------------------
            BILL TO SECTION
        --------------------------------------------------------------*/

        .customer-section {

            padding: 20px 35px 10px;

        }

        .customer-table {

            width: 100%;

            border-collapse: collapse;

        }

        .customer-table td {

            width: 48%;

            vertical-align: top;

            padding: 0;

            border: none;

        }

        .info-card {

            border: 1px solid #dfe7eb;

            border-radius: 8px;

            overflow: hidden;

            min-height: 175px;

        }

        .card-header {

            background: #0d8b87;

            color: #fff;

            padding: 10px 15px;

            font-size: 14px;

            font-weight: bold;

        }

        .card-body {

            padding: 15px;

            line-height: 24px;

            font-size: 12px;

        }

        .customer-name {

            font-size: 16px;

            color: #0d8b87;

            font-weight: bold;

            margin-bottom: 8px;

        }

        .label {

            color: #888;

            font-weight: bold;

            width: 85px;

            display: inline-block;

        }

        .divider {

            height: 18px;

        }

        .section-title {

            margin: 30px 35px 10px;

            font-size: 18px;

            color: #0d8b87;

            font-weight: bold;

            border-left: 5px solid #0d8b87;

            padding-left: 12px;

        }

        .clearfix {

            clear: both;

        }
    </style>

</head>

<body>

<div class="invoice">

    <!-- ================= HEADER ================= -->

    <div class="header">

        <div class="header-content">

            <table class="header-table">

                <tr>

                    <td width="55%">

                        <img src="{{ public_path('logo-full.png') }}" class="logo">

                        <div class="company-name">
                            MASTYA MART
                        </div>

                        <div class="company-tagline">
                            Fresh Seafood Delivered to Your Doorstep
                        </div>

                    </td>

                    <td width="45%">

                        <div class="invoice-title">
                            INVOICE
                        </div>

                    </td>

                </tr>

            </table>

        </div>

    </div>

    <!-- ================= COMPANY DETAILS ================= -->

    <div class="company-info">

        <table class="company-table">

            <tr>

                <td>

                    <div class="company-address">

                        <h4>Mastya Mart</h4>

                        Seafood Delivery Service<br>

                        Kochi, Kerala<br>

                        Phone : +91 9876543210<br>

                        Email : support@mastyamart.com<br>

                        Website : www.mastyamart.com

                    </div>

                </td>

                <td align="right">

                    <div class="invoice-info">

                        <table>

                            <tr>

                                <td>Invoice No</td>

                                <td>{{ $order->order_number }}</td>

                            </tr>

                            <tr>

                                <td>Order Date</td>

                                <td>{{ $order->created_at->format('d M Y') }}</td>

                            </tr>

                            <tr>

                                <td>Status</td>

                                <td>{{ ucfirst($order->status) }}</td>

                            </tr>

                            <tr>

                                <td>Payment</td>

                                <td>{{ ucfirst($order->payment_status) }}</td>

                            </tr>

                        </table>

                    </div>

                </td>

            </tr>

        </table>

    </div>

    <!-- ================= BILL TO ================= -->

    <div class="customer-section">

        <table class="customer-table">

            <tr>

                <td>

                    <div class="info-card">

                        <div class="card-header">
                            BILL TO
                        </div>

                        <div class="card-body">

                            <div class="customer-name">
                                {{ $order->user->name }}
                            </div>

                            <span class="label">Phone</span>

                            {{ $order->user->phone }}

                            <br><br>

                            <span class="label">Email</span>

                            {{ $order->user->email ?? '-' }}

                        </div>

                    </div>

                </td>

                <td></td>

                <td>

                    <div class="info-card">

                        <div class="card-header">
                            DELIVERY ADDRESS
                        </div>

                        <div class="card-body">

                            <div class="customer-name">

                                {{ $order->address->name }}

                            </div>

                            {{ $order->address->address }}<br>

                            @if($order->address->landmark)
                                {{ $order->address->landmark }}<br>
                            @endif

                            {{ $order->address->city }},
                            {{ $order->address->state }}<br>

                            {{ $order->address->country }}
                            -
                            {{ $order->address->pincode }}

                            <br><br>

                            <span class="label">Phone</span>

                            {{ $order->address->phone }}

                        </div>

                    </div>

                </td>

            </tr>

        </table>

    </div>

    <div class="section-title">
        Order Items
    </div>

    <!-- Part 2 starts here -->

        <style>
        /*--------------------------------------------------------------
            ITEMS TABLE
        --------------------------------------------------------------*/

        .items-section {
            padding: 0 35px;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
            font-size: 12px;
        }

        .items-table thead {
            background: #0d8b87;
            color: #fff;
        }

        .items-table thead th {
            padding: 12px 8px;
            font-size: 12px;
            font-weight: bold;
            text-align: center;
            border: 1px solid #0b7774;
        }

        .items-table tbody td {
            padding: 10px 8px;
            border: 1px solid #e4ecef;
            vertical-align: top;
        }

        .items-table tbody tr:nth-child(even) {
            background: #f8fbfb;
        }

        .items-table tbody tr:hover {
            background: #eef9f9;
        }

        .text-center {
            text-align: center;
        }

        .text-right {
            text-align: right;
        }

        .product-name {
            font-weight: bold;
            color: #333;
            font-size: 13px;
        }

        .variant {
            color: #777;
            font-size: 11px;
            margin-top: 3px;
        }

        .note {
            color: #888;
            font-size: 10px;
            margin-top: 4px;
            font-style: italic;
        }

        /*--------------------------------------------------------------
            SUMMARY
        --------------------------------------------------------------*/

        .summary-wrapper {
            padding: 25px 35px;
        }

        .summary-table {
            width: 100%;
            border: none;
        }

        .summary-table td {
            border: none;
            vertical-align: top;
        }

        .payment-box {
            width: 48%;
            border: 1px solid #dfe8ea;
            border-radius: 8px;
            overflow: hidden;
        }

        .payment-header {
            background: #0d8b87;
            color: #fff;
            padding: 10px 15px;
            font-weight: bold;
            font-size: 14px;
        }

        .payment-body {
            padding: 15px;
            line-height: 25px;
            font-size: 12px;
        }

        .payment-body span {
            display: inline-block;
            width: 120px;
            color: #666;
            font-weight: bold;
        }

        .total-box {
            width: 320px;
            float: right;
            border: 1px solid #dfe8ea;
            border-radius: 8px;
            overflow: hidden;
        }

        .total-box table {
            width: 100%;
            border-collapse: collapse;
        }

        .total-box td {
            padding: 10px 15px;
            border-bottom: 1px solid #edf2f4;
            font-size: 12px;
        }

        .total-box td:first-child {
            font-weight: bold;
            color: #555;
        }

        .total-box td:last-child {
            text-align: right;
        }

        .grand-total {
            background: #0d8b87;
            color: #fff;
            font-size: 15px;
            font-weight: bold;
        }

        .grand-total td {
            color: #fff !important;
            border-bottom: none;
        }

        .currency {
            font-weight: bold;
        }

        .mt20 {
            margin-top: 20px;
        }
    </style>

    <!-- ===================== ITEMS TABLE ===================== -->

    <div class="items-section">

        <table class="items-table">

            <thead>

            <tr>

                <th width="6%">SL</th>

                <th width="35%">Product Description</th>

                <th width="14%">Weight</th>

                <th width="15%">Cutting</th>

                <th width="8%">Qty</th>

                <th width="11%">Price</th>

                <th width="11%">Total</th>

            </tr>

            </thead>

            <tbody>

            @foreach($order->items as $item)

                <tr>

                    <td class="text-center">
                        {{ $loop->iteration }}
                    </td>

                    <td>

                        <div class="product-name">
                            {{ $item->product_name }}
                        </div>

                        @if($item->note)
                            <div class="note">
                                Note : {{ $item->note }}
                            </div>
                        @endif

                    </td>

                    <td class="text-center">

                        {{ $item->weight_label }}

                    </td>

                    <td class="text-center">

                        {{ $item->cutting_style_name }}

                    </td>

                    <td class="text-center">

                        {{ $item->quantity }}

                    </td>

                    <td class="text-right">

                        ₹ {{ number_format($item->price,2) }}

                    </td>

                    <td class="text-right">

                        ₹ {{ number_format($item->total,2) }}

                    </td>

                </tr>

            @endforeach

            </tbody>

        </table>

    </div>

    <!-- ===================== SUMMARY ===================== -->

    <div class="summary-wrapper">

        <table class="summary-table">

            <tr>

                <td width="55%">

                    <div class="payment-box">

                        <div class="payment-header">
                            PAYMENT INFORMATION
                        </div>

                        <div class="payment-body">

                            <div>

                                <span>Method</span>

                                {{ ucfirst($order->payment_method) }}

                            </div>

                            <div>

                                <span>Status</span>

                                {{ ucfirst($order->payment_status) }}

                            </div>

                            <div>

                                <span>Order Status</span>

                                {{ ucfirst($order->status) }}

                            </div>

                            <div>

                                <span>Delivery Slot</span>

                                {{ optional($order->slot)->slot ?? '-' }}

                            </div>

                            <div>

                                <span>Distance</span>

                                {{ number_format($order->delivery_distance_km,1) }} KM

                            </div>

                        </div>

                    </div>

                </td>

                <td width="45%">

                    <div class="total-box">

                        <table>

                            <tr>

                                <td>Subtotal</td>

                                <td>

                                    <span class="currency">

                                        ₹ {{ number_format($order->subtotal,2) }}

                                    </span>

                                </td>

                            </tr>

                            <tr>

                                <td>Tax</td>

                                <td>

                                    ₹ {{ number_format($order->tax_amount,2) }}

                                </td>

                            </tr>

                            <tr>

                                <td>Delivery Charge</td>

                                <td>

                                    ₹ {{ number_format($order->delivery_charge,2) }}

                                </td>

                            </tr>

                            <tr>

                                <td>Discount</td>

                                <td>

                                    - ₹ {{ number_format($order->discount_amount,2) }}

                                </td>

                            </tr>

                            <tr class="grand-total">

                                <td>

                                    GRAND TOTAL

                                </td>

                                <td>

                                    ₹ {{ number_format($order->total_amount,2) }}

                                </td>

                            </tr>

                        </table>

                    </div>

                </td>

            </tr>

        </table>

    </div>

    <!-- Part 3 starts here -->

        <style>

        /*--------------------------------------------------------------
            TERMS & SIGNATURE
        --------------------------------------------------------------*/

        .bottom-section{
            padding:20px 35px 0;
        }

        .bottom-table{
            width:100%;
            border-collapse:collapse;
        }

        .bottom-table td{
            border:none;
            vertical-align:top;
        }

        .terms-box{

            width:60%;
            padding-right:25px;

        }

        .terms-title{

            font-size:15px;
            color:#0d8b87;
            font-weight:bold;
            margin-bottom:10px;

        }

        .terms-box ul{

            padding-left:18px;

        }

        .terms-box li{

            font-size:11px;
            color:#555;
            line-height:22px;
            margin-bottom:4px;

        }

        .signature-box{

            width:40%;
            text-align:center;

        }

        .signature-line{

            margin-top:65px;
            border-top:1px solid #999;
            width:220px;
            display:inline-block;
            padding-top:8px;
            font-size:12px;
            font-weight:bold;
            color:#444;

        }

        .thank-you{

            margin-top:25px;
            font-size:26px;
            color:#0d8b87;
            font-weight:bold;
            text-align:center;
            letter-spacing:1px;

        }

        .thank-msg{

            text-align:center;
            color:#666;
            margin-top:8px;
            font-size:12px;

        }


        /*--------------------------------------------------------------
            FOOTER
        --------------------------------------------------------------*/

        .footer{

            position:relative;
            margin-top:35px;
            height:130px;
            overflow:hidden;

        }

        .footer-bg{

            position:absolute;
            bottom:0;
            left:0;
            width:100%;
            height:130px;
            background:#0d8b87;

        }

        .footer-bg:before{

            content:"";
            position:absolute;
            width:130%;
            height:170px;
            background:#ffffff;
            border-radius:100% 0 0 0;
            top:-115px;
            right:-10%;
            transform:rotate(2deg);

        }

        .footer-bg:after{

            content:"";
            position:absolute;
            width:130%;
            height:170px;
            border-top:3px solid #6fd6d2;
            border-radius:100% 0 0 0;
            top:-117px;
            right:-10%;
            transform:rotate(2deg);

        }

        .footer-content{

            position:relative;
            z-index:5;
            color:#fff;
            padding:68px 35px 20px;

        }

        .footer-table{

            width:100%;
            border:none;

        }

        .footer-table td{

            border:none;
            color:#fff;
            font-size:11px;

        }

        .footer-title{

            font-size:16px;
            font-weight:bold;
            margin-bottom:6px;

        }

        .footer-right{

            text-align:right;

        }

        .footer-small{

            font-size:11px;
            line-height:22px;
            color:#e8ffff;

        }

        /*--------------------------------------------------------------
            PRINT
        --------------------------------------------------------------*/

        .page-break{
            page-break-inside:avoid;
        }

        table{
            page-break-inside:auto;
        }

        tr{
            page-break-inside:avoid;
            page-break-after:auto;
        }

        img{
            max-width:100%;
        }

    </style>

    <!-- ================= TERMS ================= -->

    <div class="bottom-section page-break">

        <table class="bottom-table">

            <tr>

                <td class="terms-box">

                    <div class="terms-title">

                        Terms & Conditions

                    </div>

                    <ul>

                        <li>
                            Fresh seafood once delivered cannot be returned unless damaged or incorrect.
                        </li>

                        <li>
                            Please verify all products at the time of delivery.
                        </li>

                        <li>
                            Refunds, if applicable, will be processed to the original payment method.
                        </li>

                        <li>
                            Delivery charges are non-refundable once the order is dispatched.
                        </li>

                        <li>
                            Thank you for choosing Mastya Mart.
                        </li>

                    </ul>

                </td>

                <td class="signature-box">

                    <img src="{{ public_path('signature.png') }}"
                         height="55"
                         onerror="this.style.display='none'">

                    <div class="signature-line">

                        Authorized Signature

                    </div>

                </td>

            </tr>

        </table>

        <div class="thank-you">

            THANK YOU!

        </div>

        <div class="thank-msg">

            We appreciate your business and look forward to serving you again.

        </div>

    </div>

    <!-- ================= FOOTER ================= -->

    <div class="footer">

        <div class="footer-bg"></div>

        <div class="footer-content">

            <table class="footer-table">

                <tr>

                    <td width="55%">

                        <div class="footer-title">

                            Mastya Mart

                        </div>

                        <div class="footer-small">

                            Fresh Seafood Delivered to Your Doorstep

                        </div>

                    </td>

                    <td width="45%" class="footer-right">

                        <div class="footer-small">

                            📞 +91 9876543210

                        </div>

                        <div class="footer-small">

                            ✉ support@mastyamart.com

                        </div>

                        <div class="footer-small">

                            🌐 www.mastyamart.com

                        </div>

                        <div class="footer-small">

                            Kochi, Kerala, India

                        </div>

                    </td>

                </tr>

            </table>

        </div>

    </div>

</div>

</body>
</html>