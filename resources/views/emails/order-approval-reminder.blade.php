<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Orders waiting for your approval</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#111827;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 0;">
    <tr>
        <td align="center">
            <table role="presentation" width="640" cellpadding="0" cellspacing="0" style="max-width:640px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;border:1px solid #e5e7eb;">
                <tr>
                    <td style="background:#b45309;color:#ffffff;padding:18px 24px;">
                        <div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;opacity:.85;">DAVID Inventory System &middot; Automatic reminder</div>
                        <div style="font-size:20px;font-weight:bold;margin-top:4px;">Orders waiting for your approval</div>
                    </td>
                </tr>
                <tr>
                    <td style="background:#fef3c7;color:#92400e;padding:10px 24px;font-size:13px;border-bottom:1px solid #fde68a;">
                        <strong>This is a no-reply email.</strong> It was sent automatically and replies to it are not read.
                    </td>
                </tr>
                <tr>
                    <td style="padding:20px 24px 8px;font-size:14px;line-height:1.5;">
                        <p style="margin:0 0 12px;">Hello {{ $approverName ?: 'Team' }},</p>
                        <p style="margin:0 0 12px;">
                            {{ count($rows) === 1 ? 'The order below is' : 'The '.count($rows).' orders below are' }} still waiting for your approval,
                            and the delivery date is close. <strong>An order that is not approved is not delivered, so the store may run out
                            of stock.</strong>
                        </p>
                        <p style="margin:0 0 4px;">
                            Please approve or reject {{ count($rows) === 1 ? 'it' : 'them' }} in DAVID, under <strong>Mass Orders Approval</strong>.
                        </p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:8px 24px 16px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px;">
                            <thead>
                                <tr style="background:#f9fafb;">
                                    <th align="left" style="padding:8px;border-bottom:2px solid #e5e7eb;">Delivery Date</th>
                                    <th align="left" style="padding:8px;border-bottom:2px solid #e5e7eb;">Store</th>
                                    <th align="left" style="padding:8px;border-bottom:2px solid #e5e7eb;">Ordering Template</th>
                                    <th align="left" style="padding:8px;border-bottom:2px solid #e5e7eb;">Order #</th>
                                    <th align="left" style="padding:8px;border-bottom:2px solid #e5e7eb;">Waiting For</th>
                                </tr>
                            </thead>
                            <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td style="padding:8px;border-bottom:1px solid #f3f4f6;white-space:nowrap;">
                                        {{ $row['delivery'] }}<br>
                                        <span style="font-weight:bold;color:{{ $row['urgent'] ? '#b91c1c' : '#92400e' }};">{{ $row['days'] }}</span>
                                    </td>
                                    <td style="padding:8px;border-bottom:1px solid #f3f4f6;">{{ $row['store'] }}</td>
                                    <td style="padding:8px;border-bottom:1px solid #f3f4f6;">{{ $row['template'] }}</td>
                                    <td style="padding:8px;border-bottom:1px solid #f3f4f6;font-family:monospace;">{{ $row['order_number'] }}</td>
                                    <td style="padding:8px;border-bottom:1px solid #f3f4f6;">{{ $row['level'] }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </td>
                </tr>
                <tr>
                    <td style="background:#f9fafb;padding:12px 24px;font-size:11px;color:#9ca3af;border-top:1px solid #e5e7eb;">
                        Sent from the DAVID no-reply notification mailbox to the approvers of {{ $entityName }} for their assigned stores. Please do not reply.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
