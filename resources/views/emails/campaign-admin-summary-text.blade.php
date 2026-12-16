BOOKBOOST CAMPAIGN SUMMARY - {{ $campaignDate }} ({{ strtoupper($runType) }})
==================================================

Hello {{ $recipientName }},

Campaign: {{ $campaignSubject }}
Status: {{ $statusLabel }}

Metrics:
- Eligible Subscribers: {{ number_format($metrics['total_eligible']) }}
- Sent: {{ number_format($metrics['sent_count']) }} ({{ $rates['delivery_rate'] }}%)
- Failed: {{ number_format($metrics['failed_count']) }}
- Opened: {{ number_format($metrics['opened_count']) }} ({{ $rates['open_rate'] }}%)
- Interested (Clicked): {{ number_format($metrics['clicked_count']) }} ({{ $rates['interest_rate'] }}%)
- Proceeded: {{ number_format($metrics['proceeded_count']) }} ({{ $rates['proceed_rate'] }}%)
- Ignored: {{ number_format($metrics['ignored_count']) }}
- Unsubscribed: {{ number_format($metrics['unsubscribed_count']) }}
- Bounced: {{ number_format($metrics['bounced_count']) }}

View full analytics: {{ $dashboardUrl }}
