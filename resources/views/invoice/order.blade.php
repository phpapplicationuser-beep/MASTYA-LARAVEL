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
    size: A4 portrait;
    margin: 15mm 20mm 15mm 20mm;
}

html,
body {
    margin: 0;
    padding: 0;
    width: 100%;
    font-family: DejaVu Sans, sans-serif;
    font-size: 12px;
    color: #222;
    background: #fff;
}
        .invoice {

            width: 100%;
            border: 1px solid #d9dee3;
            overflow: hidden;
            background: #fff;

        }

        table {

            width: 100%;
            border-collapse: collapse;

        }

        td,
        th {

            vertical-align: top;

        }

        /*==================================================
                    COLORS
        ==================================================*/

        .primary {

            color: #00588e;

        }

        .secondary {

            color: #02abed;

        }

        .bg-primary {

            background: #00588e;

        }

        .bg-secondary {

            background: #02abed;

        }

        /*==================================================
                    HEADER
        ==================================================*/

        .header {

            position: relative;
            height: 165px;
            overflow: hidden;
            background: #ffffff;

        }

        /* Navy Ribbon */

        .header-blue {

            position: absolute;
            right: -35;
            top: 0;
            width: 72%;
            height: 80px;
            background: #00588e;
            transform: skew(-32deg);
            transform-origin: right top;

        }

        .header-blue-inner {

            position: absolute;
            right: 35px;
            top: 18px;
            /* transform:skew(32deg); */

            color: #fff;

            font-size: 34px;

            font-weight: bold;

            letter-spacing: 1px;

        }

        /* Orange Ribbon */

        .header-orange {

            position: absolute;
            right: 245px;
            top: 0;
            width: 85px;
            height: 80px;
            background: #02abed;
            transform: skew(-32deg);

        }

        /* Bottom Line */

        .header-line {

            position: absolute;
            bottom: 0;
            left: 0;
            width: 100%;
            height: 5px;
            background: #02abed;

        }

        /*==================================================
                    LOGO
        ==================================================*/

        .logo-area {

            position: absolute;
            left: 35px;
            top: 25px;

        }

        .logo {

            width: 180px;

        }

        .company-tag {

            margin-top: 8px;

            color: #666;

            font-size: 11px;

            letter-spacing: 1px;

        }

        /*==================================================
                BODY WRAPPER
        ==================================================*/

        .content {

            padding: 35px;

        }

        /*==================================================
                SECTION TITLE
        ==================================================*/

        .section-title {

            color: #00588e;

            font-size: 16px;

            font-weight: bold;

            margin-bottom: 12px;

            border-left: 5px solid #02abed;

            padding-left: 10px;

        }

        /*==================================================
                INFO BOX
        ==================================================*/

        .info-table {

            margin-bottom: 28px;

        }

        .info-box {

            border: 1px solid #dce2e7;

            border-radius: 8px;

            overflow: hidden;

        }

        .info-header {

            background: #00588e;

            color: #fff;

            padding: 10px 15px;

            font-size: 13px;

            font-weight: bold;

        }

        .info-body {

            padding: 15px;

            font-size: 12px;

            line-height: 22px;

        }

        .customer-name {

            font-size: 16px;

            color: #00588e;

            font-weight: bold;

            margin-bottom: 8px;

        }

        .label {

            display: inline-block;

            width: 85px;

            font-weight: bold;

            color: #777;

        }

        /*==================================================
                INVOICE DETAILS
        ==================================================*/

        .invoice-box {

            width: 290px;

            float: right;

            border: 1px solid #dce2e7;

            border-radius: 8px;

            overflow: hidden;

        }

        .invoice-box table {

            width: 100%;

        }

        .invoice-box td {

            border: 1px solid #edf2f5;

            padding: 10px;

            font-size: 12px;

        }

        .invoice-box td:first-child {

            background: #f8fafc;

            font-weight: bold;

            color: #00588e;

            width: 45%;

        }

        /*==================================================
                ITEMS TABLE
        ==================================================*/

        .items {

            margin-top: 25px;

        }

        .items table {

            width: 100%;

            border-collapse: collapse;

        }

        .items thead {

            background: #00588e;

            color: #fff;

        }

        .items thead th {

            padding: 12px 8px;

            font-size: 12px;

            border: 1px solid #15355f;

        }

        .items tbody td {

            padding: 10px;

            border: 1px solid #e5eaef;

        }

        .items tbody tr:nth-child(even) {

            background: #fafafa;

        }

        .text-center {

            text-align: center;

        }

        .text-right {

            text-align: right;

        }

        /*==================================================
                SUMMARY
        ==================================================*/

        .summary {

            margin-top: 30px;

        }

        .summary-box {

            width: 330px;

            float: right;

            border: 1px solid #dce2e7;

            border-radius: 8px;

            overflow: hidden;

        }

        .summary-box table {

            width: 100%;

        }

        .summary-box td {

            padding: 10px 15px;

            border-bottom: 1px solid #edf2f5;

        }

        .summary-box tr:last-child {

            background: #00588e;

            color: #fff;

            font-size: 15px;

            font-weight: bold;

        }

        /*==================================================
                TERMS
        ==================================================*/

        .terms {

            margin-top: 40px;

        }

        .terms-title {

            font-size: 15px;

            color: #00588e;

            font-weight: bold;

            margin-bottom: 10px;

        }

        .terms ul {

            padding-left: 18px;

        }

        .terms li {

            font-size: 11px;

            line-height: 21px;

            color: #666;

        }

        /*==================================================
                FOOTER
        ==================================================*/

        .footer {

            position: relative;

            margin-top: 45px;

            height: 115px;

            overflow: hidden;

        }

        .footer-blue {

            position: absolute;

            left: -25px;

            bottom: 0;

            width: 100%;

            height: 150px;

            background: #00588e;

            transform: skew(-32deg);

        }

        .footer-table {
            width: 95%;
        }

        .footer-orange {

            position: absolute;

            left: 235px;

            bottom: 0;

            width: 80px;

            height: 80px;

            background: #02abed;

            transform: skew(-32deg);

        }

        .footer-content {

            position: absolute;

            bottom: 15px;

            left: 40px;

            right: 40px;

            color: #fff;

            font-size: 11px;

        }

        .footer-table td {

            border: none;

        }

        .right {

            text-align: right;

        }

        .clearfix {

            clear: both;

        }

        img {

            max-width: 100%;

        }
    </style>

</head>

<body>

    <div class="invoice">

        <!-- ===========================
            PART 1B STARTS HERE
    ============================ -->

        <!-- ===========================
            HEADER
    ============================ -->

        <div class="header">

            <!-- Navy Ribbon -->
            <div class="header-blue"></div>

            <!-- Orange Ribbon -->
            <div class="header-orange"></div>

            <!-- Bottom Accent Line -->
            <div class="header-line"></div>

            <!-- Logo -->
            <div class="logo-area">

                @if(!empty($settings?->site_logo))
                <img src="{{ public_path('storage/'.$settings->site_logo) }}" class="logo">
                @endif

                <div class="company-tag">
                    FRESH SEAFOOD DELIVERED TO YOUR DOORSTEP
                </div>

            </div>

            <!-- Invoice Title -->
            <div class="header-blue-inner">
                INVOICE
            </div>

        </div>

        <!-- ===========================
            CONTENT
    ============================ -->

        <div class="content">

            <table>

                <tr>

                    <td width="55%">

                        <div class="section-title">
                            Company Details
                        </div>

                        <strong style="font-size:18px;color:#00588e;">
                            {{ $settings->site_name ?? 'Mastya Mart' }}
                        </strong>

                        <br><br>

                        Seafood Delivery Service

                        <br>

                        Kochi, Kerala

                        <br>

                        India

                        <br><br>

                        <strong>Phone :</strong>
                        {{ $settings->support_phone ?? '-' }}

                        <br>

                        <strong>Address :</strong>
                        {!! nl2br(e($settings->address ?? '')) !!}

                        <br>

                        <strong>Website :</strong>
                        www.mastyamart.com

                    </td>

                    <td width="45%" align="right">

                        <div class="invoice-box">

                            <table>

                                <tr>

                                    <td>Invoice No</td>

                                    <td>{{ $order->order_number }}</td>

                                </tr>

                                <tr>

                                    <td>Invoice Date</td>

                                    <td>{{ $order->created_at->format('d M Y') }}</td>

                                </tr>

                                <tr>

                                    <td>Order Status</td>

                                    <td>{{ ucfirst($order->status) }}</td>

                                </tr>

                                <tr>

                                    <td>Payment</td>

                                    <td>{{ ucfirst($order->payment_status) }}</td>

                                </tr>

                                <tr>

                                    <td>Method</td>

                                    <td>{{ ucfirst($order->payment_method) }}</td>

                                </tr>

                            </table>

                        </div>

                    </td>

                </tr>

            </table>

            <div class="clearfix"></div>

            <br><br>

            <!-- ===========================
                BILL TO
        ============================ -->

            <table class="info-table">

                <tr>

                    <td width="48%">

                        <div class="info-box">

                            <div class="info-header">

                                BILL TO

                            </div>

                            <div class="info-body">

                                <div class="customer-name">

                                    {{ $order->user->name }}

                                </div>

                                <div>

                                    <span class="label">

                                        Mobile

                                    </span>

                                    {{ $order->user->phone }}

                                </div>

                                <div>

                                    <span class="label">

                                        Email

                                    </span>

                                    {{ $order->user->email ?? '-' }}

                                </div>

                                <div>

                                    <span class="label">

                                        Customer ID

                                    </span>

                                    #{{ str_pad($order->user->id,5,'0',STR_PAD_LEFT) }}

                                </div>

                            </div>

                        </div>

                    </td>

                    <td width="4%"></td>

                    <td width="48%">

                        <div class="info-box">

                            <div class="info-header">

                                DELIVERY ADDRESS

                            </div>

                            <div class="info-body">

                                <div class="customer-name">

                                    {{ $order->address->name }}

                                </div>

                                {{ $order->address->address }}

                                <br>

                                @if($order->address->landmark)

                                {{ $order->address->landmark }}

                                <br>

                                @endif

                                {{ $order->address->city }},
                                {{ $order->address->state }}

                                <br>

                                {{ $order->address->country }}

                                -

                                {{ $order->address->pincode }}

                                <br><br>

                                <span class="label">

                                    Phone

                                </span>

                                {{ $order->address->phone }}

                            </div>

                        </div>

                    </td>

                </tr>

            </table>

            <!-- ===========================
                ORDER INFORMATION
        ============================ -->

            <table class="info-table">

                <tr>

                    <td>

                        <div class="section-title">

                            Order Information

                        </div>

                    </td>

                </tr>

            </table>

            <table style="border:1px solid #dce2e7;">

                <tr style="background:#f8fafc;">

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        <strong>Order Number</strong>

                    </td>

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        {{ $order->order_number }}

                    </td>

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        <strong>Delivery Slot</strong>

                    </td>

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        {{ optional($order->slot)->slot ?? '-' }}

                    </td>

                </tr>

                <tr>

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        <strong>Distance</strong>

                    </td>

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        {{ number_format($order->delivery_distance_km,1) }} KM

                    </td>

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        <strong>Delivery Agent</strong>

                    </td>

                    <td style="padding:12px;border:1px solid #dce2e7;">

                        {{ optional($order->deliveryAgent)->name ?? 'Not Assigned' }}

                    </td>

                </tr>

            </table>

            <br>

            <div class="section-title">
                Order Items
            </div>

            <!-- ===========================
                PART 2 STARTS HERE
        ============================ -->

            <!-- ===========================
        PRODUCT ITEMS TABLE
=========================== -->

            <div class="items">

                <table>

                    <thead>

                        <tr>

                            <th width="6%">#</th>

                            <th width="30%" align="left">Product</th>

                            <th width="14%">Weight</th>

                            <th width="15%">Cutting</th>

                            <th width="8%">Qty</th>

                            <th width="12%">Price</th>

                            <th width="15%">Amount</th>

                        </tr>

                    </thead>

                    <tbody>

                        @foreach($order->items as $item)

                        <tr>

                            <td class="text-center">
                                {{ $loop->iteration }}
                            </td>

                            <td>

                                <strong style="font-size:13px;color:#00588e;">

                                    {{ $item->product_name }}

                                </strong>

                                @if($item->note)

                                <br>

                                <span style="font-size:10px;color:#888;">

                                    Note : {{ $item->note }}

                                </span>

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

                                <strong>

                                    ₹ {{ number_format($item->total,2) }}

                                </strong>

                            </td>

                        </tr>

                        @endforeach

                        @if($order->items->count()==0)

                        <tr>

                            <td colspan="7"
                                style="padding:25px;text-align:center;color:#999;">

                                No Products Found

                            </td>

                        </tr>

                        @endif

                    </tbody>

                </table>

            </div>

            <div style="height:30px;"></div>

            <!-- ===========================
        PAYMENT + TOTALS
=========================== -->

            <table>

                <tr>

                    <!-- LEFT SIDE -->

                    <td width="52%" style="padding-right:20px;">

                        <div class="info-box">

                            <div class="info-header">

                                PAYMENT INFORMATION

                            </div>

                            <div class="info-body">

                                <table style="border:none;">

                                    <tr>

                                        <td style="border:none;padding:6px 0;width:45%;">

                                            <strong>Payment Method</strong>

                                        </td>

                                        <td style="border:none;padding:6px 0;">

                                            {{ ucfirst($order->payment_method) }}

                                        </td>

                                    </tr>

                                    <tr>

                                        <td style="border:none;padding:6px 0;">

                                            <strong>Payment Status</strong>

                                        </td>

                                        <td style="border:none;padding:6px 0;">

                                            @if($order->payment_status=='paid')

                                            <span style="color:#28a745;font-weight:bold;">

                                                PAID

                                            </span>

                                            @else

                                            <span style="color:#dc3545;font-weight:bold;">

                                                {{ strtoupper($order->payment_status) }}

                                            </span>

                                            @endif

                                        </td>

                                    </tr>

                                    <tr>

                                        <td style="border:none;padding:6px 0;">

                                            <strong>Order Status</strong>

                                        </td>

                                        <td style="border:none;padding:6px 0;">

                                            {{ ucfirst($order->status) }}

                                        </td>

                                    </tr>

                                    <tr>

                                        <td style="border:none;padding:6px 0;">

                                            <strong>Delivery Slot</strong>

                                        </td>

                                        <td style="border:none;padding:6px 0;">

                                            {{ optional($order->slot)->slot ?? '-' }}

                                        </td>

                                    </tr>

                                    @if($order->deliveryAgent)

                                    <tr>

                                        <td style="border:none;padding:6px 0;">

                                            <strong>Delivery Agent</strong>

                                        </td>

                                        <td style="border:none;padding:6px 0;">

                                            {{ $order->deliveryAgent->name }}

                                        </td>

                                    </tr>

                                    @endif

                                    @if($order->delivery_distance_km)

                                    <tr>

                                        <td style="border:none;padding:6px 0;">

                                            <strong>Distance</strong>

                                        </td>

                                        <td style="border:none;padding:6px 0;">

                                            {{ number_format($order->delivery_distance_km,1) }} KM

                                        </td>

                                    </tr>

                                    @endif

                                </table>

                            </div>

                        </div>

                    </td>

                    <!-- RIGHT SIDE -->

                    <td width="48%">

                        <div class="summary-box">

                            <table>

                                <tr>

                                    <td>

                                        Subtotal

                                    </td>

                                    <td class="text-right">

                                        ₹ {{ number_format($order->subtotal,2) }}

                                    </td>

                                </tr>

                                <tr>

                                    <td>

                                        Tax

                                    </td>

                                    <td class="text-right">

                                        ₹ {{ number_format($order->tax_amount,2) }}

                                    </td>

                                </tr>

                                <tr>

                                    <td>

                                        Delivery Charge

                                    </td>

                                    <td class="text-right">

                                        ₹ {{ number_format($order->delivery_charge,2) }}

                                    </td>

                                </tr>

                                @if($order->discount_amount>0)

                                <tr>

                                    <td>

                                        Discount

                                    </td>

                                    <td class="text-right" style="color:#28a745;">

                                        - ₹ {{ number_format($order->discount_amount,2) }}

                                    </td>

                                </tr>

                                @endif

                                <tr>

                                    <td>

                                        <b>Total Payable</b>

                                    </td>

                                    <td class="text-right">

                                        <b>

                                            ₹ {{ number_format($order->total_amount,2) }}

                                        </b>

                                    </td>

                                </tr>

                            </table>

                        </div>

                    </td>

                </tr>

            </table>

            <div class="clearfix"></div>

            <br>

            <!-- ===========================
        ORDER NOTES
=========================== -->

            @if($order->cancelled_reason)

            <div class="info-box">

                <div class="info-header">

                    Remarks

                </div>

                <div class="info-body">

                    {{ $order->cancelled_reason }}

                </div>

            </div>

            @endif

            <!-- ===========================
        PART 3 STARTS HERE
=========================== -->
            <!-- ===========================
        TERMS & CONDITIONS
=========================== -->

            <div class="terms">

                <table width="100%">

                    <tr>

                        <!-- Terms -->

                        <td width="100%" style="padding-right:30px;">

                            <div class="terms-title">

                                Terms & Conditions

                            </div>

                            <ul>

                                <li>
                                    Fresh seafood should be refrigerated immediately after delivery.
                                </li>

                                <li>
                                    Please verify the quantity and quality of products at the time of delivery.
                                </li>

                                <li>
                                    Refunds or replacements are applicable only for damaged or incorrect products reported within the allowed time.
                                </li>

                                <li>
                                    Delivery charges are non-refundable after dispatch.
                                </li>

                                <li>
                                    Thank you for choosing Mastya Mart. We appreciate your trust.
                                </li>

                            </ul>

                        </td>

                        <!-- Signature -->
                        <!-- 
            <td width="40%" align="center">

                <div style="margin-top:60px;">

                    {{-- Optional Company Seal --}}
                    {{-- <img src="{{ public_path('seal.png') }}" height="70"> --}}

                </div>

                <div style="margin-top:45px;border-top:1px solid #777;width:220px;"></div>

                <div style="margin-top:8px;font-weight:bold;">

                    Authorized Signature

                </div>

            </td> -->

                    </tr>

                </table>

            </div>

            <!-- ===========================
        THANK YOU
=========================== -->

            <div style="margin-top:40px;text-align:center;">

                <div style="font-size:28px;
                font-weight:bold;
                color:#00588e;
                letter-spacing:1px;">

                    THANK YOU!

                </div>

                <div style="margin-top:8px;
                color:#666;
                font-size:12px;">

                    Thank you for shopping with <strong>Mastya Mart</strong>.
                    We look forward to serving you again.

                </div>

            </div>

            <!-- ===========================
        FOOTER
=========================== -->
  </div>
            <div class="footer">

                <div class="footer-blue"></div>

                <div class="footer-orange"></div>

                <div class="footer-content">

                    <table class="footer-table">

                        <tr>

                            <td width="50%">

                                <div style="font-size:16px;font-weight:bold;">

                                    <div class="footer-title">

                                        {{ $settings->site_name ?? 'Mastya Mart' }}

                                    </div>

                                </div>

                                <div style="margin-top:4px;">

                                    Fresh Seafood Delivered to Your Doorstep

                                </div>

                            </td>

                            <td width="50%" class="right">

                                <div>

                                    📞 {{ $settings->support_phone ?? '-' }}, ✉ {{ $settings->support_email ?? '-' }}

                                </div>

                                <!-- <div>

                                    

                                </div> -->

                                <div>

                                    🌐 www.mastyamart.com

                                </div>

                                <div>

                                    {{ $settings->address ?? '-' }}

                                </div>

                            </td>

                        </tr>

                    </table>

                </div>

            </div>

      

</body>

</html>