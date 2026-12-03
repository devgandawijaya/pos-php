<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>QRIS {{ $merchant->merchant_name }}</title>
    <style>
        @page { margin: 14px; }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            margin: 0;
            padding: 0;
            background: #ffffff;
            color: #0f172a;
        }
        .card {
            border: 3px solid #1e293b;
            border-radius: 14px;
            overflow: hidden;
        }
        .header {
            background: #dc2626;
            color: #ffffff;
            padding: 14px 18px;
            text-align: center;
        }
        .header-brand {
            font-size: 26px;
            font-weight: bold;
            letter-spacing: 3px;
            margin: 0;
        }
        .header-sub {
            font-size: 9px;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            margin-top: 3px;
            opacity: 0.95;
        }
        .body {
            padding: 16px 18px;
            text-align: center;
        }
        .merchant-name {
            font-size: 18px;
            font-weight: bold;
            text-transform: uppercase;
            color: #0f172a;
            margin: 0 0 4px 0;
        }
        .nmid-badge {
            display: inline-block;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 11px;
            font-weight: bold;
            color: #334155;
            margin-bottom: 12px;
        }
        .qr-box {
            display: inline-block;
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            padding: 10px;
            background: #ffffff;
        }
        .qr-box img {
            width: 225px;
            height: 225px;
            display: block;
        }
        .tagline {
            margin-top: 12px;
            font-size: 12px;
            font-weight: bold;
            color: #dc2626;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .channels {
            margin-top: 10px;
            font-size: 9px;
            color: #475569;
            line-height: 1.5;
        }
        .pill {
            display: inline-block;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            padding: 2px 6px;
            margin: 2px;
            font-weight: bold;
            color: #1e293b;
        }
        .footer {
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            padding: 8px 14px;
            text-align: center;
            font-size: 9px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="header">
            <div class="header-brand">QRIS</div>
            <div class="header-sub">Quick Response Code Indonesian Standard</div>
        </div>
        <div class="body">
            <div class="merchant-name">{{ $merchant->merchant_name }}</div>
            <div class="nmid-badge">NMID : {{ $merchant->nmid }}</div>

            <div>
                <div class="qr-box">
                    <img src="{{ $qrImage }}" alt="QRIS {{ $merchant->merchant_name }}">
                </div>
            </div>

            <div class="tagline">Satu QRIS Untuk Semua Pembayaran</div>

            <div class="channels">
                <div>Menerima pembayaran dari aplikasi berlogo QRIS:</div>
                <div style="margin-top: 4px;">
                    <span class="pill">GoPay</span>
                    <span class="pill">OVO</span>
                    <span class="pill">DANA</span>
                    <span class="pill">ShopeePay</span>
                    <span class="pill">LinkAja</span>
                    <span class="pill">Mobile Banking</span>
                </div>
            </div>
        </div>
        <div class="footer">
            Kota: {{ $merchant->merchant_city }} &bull; Sub-Merchant: {{ $merchant->sub_merchant_id }}<br>
            Dicetak oleh RIPos Enterprise &bull; Standar Bank Indonesia & ASPI
        </div>
    </div>
</body>
</html>
