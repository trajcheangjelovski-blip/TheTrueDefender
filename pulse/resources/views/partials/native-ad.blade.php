{{-- First-party native ad (direct advertising, NOT AdSense).
     Clearly labeled as sponsored — never presented as an editorial article.
     Usage: @include('partials.native-ad', ['placement' => 'home_below_slider'])
     Optional: 'variant' => 'inline' (default) | 'card' | 'sidebar' --}}
@php
    $nad = \App\Support\NativeAds::pick($placement ?? '');
    $nadVariant = $variant ?? 'inline';
@endphp
@if($nad)
  @php
      $nadUrl = $nad->destinationUrl($placement ?? null);
      $nadSponsor = $nad->campaign?->sponsorLabel() ?? 'Sponsored';
  @endphp
  <aside class="native-ad native-ad--{{ $nadVariant }}" data-native-ad
         data-nad="{{ $nad->id }}" data-nad-placement="{{ $placement }}"
         role="complementary" aria-label="Advertisement">
    <a class="native-ad__link" href="{{ $nadUrl }}" target="_blank"
       rel="sponsored nofollow noopener" data-nad-link>
      <span class="native-ad__media">
        <img class="native-ad__img" src="{{ asset($nad->image_path) }}"
             alt="{{ $nad->headline }}" loading="lazy" decoding="async"
             @if($nad->image_width) width="{{ $nad->image_width }}" @endif
             @if($nad->image_height) height="{{ $nad->image_height }}" @endif />
        <span class="native-ad__badge">Ad</span>
      </span>
      <span class="native-ad__body">
        <span class="native-ad__sponsor">{{ $nadSponsor }}</span>
        <span class="native-ad__headline">{{ $nad->headline }}</span>
        @if($nad->description)
          <span class="native-ad__desc">{{ $nad->description }}</span>
        @endif
        <span class="native-ad__cta">{{ $nad->cta_label }} <span aria-hidden="true">→</span></span>
      </span>
    </a>
  </aside>
@endif
