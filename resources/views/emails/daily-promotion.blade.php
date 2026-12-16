<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subjectLine }}</title>
</head>
<body style="margin:0;padding:0;background-color:#F8FAFC;color:#0F172A;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F8FAFC;padding:28px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%;background-color:#FFFFFF;border:1px solid #E2E8F0;border-radius:10px;overflow:hidden;">
                    <tr>
                        <td style="padding:28px 32px 20px;border-bottom:1px solid #E2E8F0;background-color:#FFFFFF;">
                            <p style="margin:0 0 8px;font-size:11px;font-weight:700;letter-spacing:0.12em;text-transform:uppercase;color:#3B499B;">
                                BookBoost Daily Edition &middot; {{ $campaignDateLabel }}
                            </p>
                            <h1 style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:26px;line-height:1.25;font-weight:700;color:#0F172A;">
                                {{ $featuredCount > 0 ? "Today's Featured Reads" : 'Fresh Picks from the Catalog' }}
                            </h1>
                            <p style="margin:10px 0 0;font-size:15px;line-height:1.6;color:#475569;">
                                {{ $featuredCount > 0
                                    ? 'Curated independent books promoted by their authors for today.'
                                    : 'Newly published titles worth exploring across our independent catalog.' }}
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:24px 32px 8px;">
                            @forelse ($books as $index => $book)
                                @php
                                    $priceNumeric = (float) $book->price;
                                    $priceLabel = $priceNumeric <= 0 ? 'Free' : '$' . number_format($priceNumeric, 2);
                                @endphp
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:20px;background-color:#F8FAFC;border:1px solid #E2E8F0;border-radius:8px;">
                                    <tr>
                                        <td style="padding:20px 22px;">
                                            <p style="margin:0 0 6px;font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#3B499B;">
                                                {{ $book->genre?->name ?? 'Featured Title' }} &middot; {{ $priceLabel }}
                                            </p>
                                            <h2 style="margin:0 0 6px;font-family:Georgia,'Times New Roman',serif;font-size:20px;line-height:1.3;color:#0F172A;">
                                                <a href="__BOOK_URL_{{ $index }}__" style="color:#0F172A;text-decoration:none;">{{ $book->title }}</a>
                                            </h2>
                                            <p style="margin:0 0 10px;font-size:13px;color:#475569;">
                                                by {{ $book->author?->name ?? 'BookBoost Author' }}
                                            </p>
                                            <p style="margin:0 0 14px;font-size:14px;line-height:1.6;color:#334155;">
                                                {{ \Illuminate\Support\Str::limit((string) $book->description, 180) }}
                                            </p>
                                            <a href="__BOOK_URL_{{ $index }}__" style="display:inline-block;font-size:13px;font-weight:600;color:#3B499B;text-decoration:none;">
                                                Read book details &rarr;
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            @empty
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:20px;background-color:#F8FAFC;border:1px solid #E2E8F0;border-radius:8px;">
                                    <tr>
                                        <td style="padding:22px;font-size:15px;line-height:1.6;color:#334155;">
                                            New independent titles arrive every week on BookBoost. Browse the full catalog to discover your next read.
                                        </td>
                                    </tr>
                                </table>
                            @endforelse
                        </td>
                    </tr>

                    <tr>
                        <td align="center" style="padding:8px 32px 32px;">
                            <a href="__CTA_CATALOG_URL__" style="display:inline-block;background-color:#3B499B;color:#FFFFFF;font-size:15px;font-weight:600;text-decoration:none;padding:13px 26px;border-radius:6px;">
                                Explore Full BookBoost Catalog
                            </a>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:20px 32px;background-color:#F8FAFC;border-top:1px solid #E2E8F0;font-size:12px;line-height:1.6;color:#64748B;">
                            <p style="margin:0 0 6px;">
                                You are receiving this daily digest because you subscribed to BookBoost reader updates.
                            </p>
                            <p style="margin:0;">
                                Prefer fewer emails? <a href="__UNSUBSCRIBE_URL__" style="color:#3B499B;text-decoration:underline;">Unsubscribe</a> in one click.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
    <img src="__OPEN_PIXEL_URL__" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px;" />
</body>
</html>
