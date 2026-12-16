<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BookBoost Campaign Summary - {{ $campaignDate }}</title>
</head>
<body style="margin:0;padding:0;background-color:#F8FAFC;color:#0F172A;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F8FAFC;padding:28px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%;background-color:#FFFFFF;border:1px solid #E2E8F0;border-radius:10px;overflow:hidden;">
                    <tr>
                        <td style="padding:26px 32px 20px;border-bottom:1px solid #E2E8F0;">
                            <p style="margin:0 0 6px;font-size:11px;font-weight:700;letter-spacing:0.12em;text-transform:uppercase;color:#3B499B;">
                                BookBoost Campaign Report &middot; {{ strtoupper($runType) }}
                            </p>
                            <h1 style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:24px;line-height:1.25;color:#0F172A;">
                                Campaign Summary ({{ $campaignDate }})
                            </h1>
                            <p style="margin:8px 0 0;font-size:14px;color:#475569;">
                                Hello {{ $recipientName }}, status is <strong>{{ $statusLabel }}</strong> for "{{ $campaignSubject }}".
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:24px 32px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;font-size:14px;">
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Eligible Subscribers</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#0F172A;">{{ number_format($metrics['total_eligible']) }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Sent</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#0F172A;">{{ number_format($metrics['sent_count']) }} ({{ $rates['delivery_rate'] }}%)</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Failed</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#0F172A;">{{ number_format($metrics['failed_count']) }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Opened</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#3B499B;">{{ number_format($metrics['opened_count']) }} ({{ $rates['open_rate'] }}%)</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Interested (Clicked)</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#3B499B;">{{ number_format($metrics['clicked_count']) }} ({{ $rates['interest_rate'] }}%)</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Proceeded</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#0F172A;">{{ number_format($metrics['proceeded_count']) }} ({{ $rates['proceed_rate'] }}%)</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Ignored</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#0F172A;">{{ number_format($metrics['ignored_count']) }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;color:#475569;">Unsubscribed</td>
                                    <td style="padding:9px 0;border-bottom:1px solid #E2E8F0;text-align:right;font-weight:600;color:#0F172A;">{{ number_format($metrics['unsubscribed_count']) }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;color:#475569;">Bounced</td>
                                    <td style="padding:9px 0;text-align:right;font-weight:600;color:#0F172A;">{{ number_format($metrics['bounced_count']) }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td align="center" style="padding:4px 32px 28px;">
                            <a href="{{ $dashboardUrl }}" style="display:inline-block;background-color:#3B499B;color:#FFFFFF;font-size:14px;font-weight:600;text-decoration:none;padding:12px 22px;border-radius:6px;">
                                Open Admin Campaign Analytics
                            </a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
