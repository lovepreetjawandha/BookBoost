BOOKBOOST DAILY EDITION - {{ $campaignDateLabel }}
==================================================

{{ $featuredCount > 0 ? "Today's Featured Reads" : 'Fresh Picks from the Catalog' }}

@forelse ($books as $index => $book)
@php
    $priceNumeric = (float) $book->price;
    $priceLabel = $priceNumeric <= 0 ? 'Free' : '$' . number_format($priceNumeric, 2);
@endphp
{{ $index + 1 }}. {{ $book->title }} ({{ $priceLabel }})
   Genre: {{ $book->genre?->name ?? 'Featured Title' }} | Author: {{ $book->author?->name ?? 'BookBoost Author' }}
   {{ \Illuminate\Support\Str::limit((string) $book->description, 180) }}
   View book: __BOOK_URL_{{ $index }}__

@empty
New independent titles arrive every week on BookBoost. Browse the full catalog to discover your next read.

@endforelse
Explore the full BookBoost catalog:
__CTA_CATALOG_URL__

---
You are receiving this email because you subscribed to BookBoost reader updates.
Unsubscribe: __UNSUBSCRIBE_URL__
