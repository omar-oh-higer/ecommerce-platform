{{-- Order confirmation e-mail. {{ }} escapes every value, so customer data can never inject HTML. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Order #{{ $order['id'] }} received</title>
</head>
<body style="margin:0;padding:24px;background:#f5f4ef;font-family:Arial,Helvetica,sans-serif;color:#1b2433;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;">
        <h2 style="margin-top:0;">Thank you, {{ $order['customer']['name'] }}!</h2>
        <p>We received your order <strong>#{{ $order['id'] }}</strong>. It is now waiting for review;
            you can follow its status live in the app.</p>

        <table style="width:100%;border-collapse:collapse;margin:16px 0;">
            <thead>
                <tr style="text-align:left;border-bottom:1px solid #ddd;">
                    <th style="padding:6px 0;">Item</th>
                    <th style="padding:6px 0;text-align:right;">Qty</th>
                    <th style="padding:6px 0;text-align:right;">Price</th>
                    <th style="padding:6px 0;text-align:right;">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($order['items'] as $item)
                    <tr style="border-bottom:1px solid #eee;">
                        <td style="padding:6px 0;">{{ $item['name'] }}</td>
                        <td style="padding:6px 0;text-align:right;">{{ $item['quantity'] }}</td>
                        <td style="padding:6px 0;text-align:right;">{{ $item['unit_price'] }}</td>
                        <td style="padding:6px 0;text-align:right;">{{ $item['line_total'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <p style="font-size:18px;text-align:right;margin:0;"><strong>Total: {{ $order['total'] }}</strong></p>
    </div>
</body>
</html>
