{{-- Floating bottom-right native ad (first-party, TerraGuards).
     Rendered hidden; main.js reveals it after 20s or 40% scroll, once per
     session, and respects dismissal. Reuses the shared native-ad tracking
     (data-native-ad / placement="floating"). --}}
@php $fad = \App\Support\NativeAds::pickFloating(); @endphp
@if($fad)
  <aside class="float-ad" id="floatAd" data-native-ad data-nad="{{ $fad->id }}"
         data-nad-placement="floating" role="complementary" aria-label="Advertisement" hidden>
    <button class="float-ad__close" type="button" aria-label="Close advertisement" data-float-close>&times;</button>
    <a class="float-ad__link" href="{{ $fad->destinationUrl('floating') }}" target="_blank"
       rel="sponsored nofollow noopener" data-nad-link>
      <span class="float-ad__media">
        <img class="float-ad__img" src="{{ asset($fad->image_path) }}" alt="{{ $fad->headline }}"
             loading="lazy" decoding="async"
             @if($fad->image_width) width="{{ $fad->image_width }}" @endif
             @if($fad->image_height) height="{{ $fad->image_height }}" @endif />
        <span class="float-ad__badge">Ad</span>
      </span>
      <span class="float-ad__body">
        <span class="float-ad__sponsor">{{ $fad->campaign?->sponsorLabel() ?? 'Sponsored' }}</span>
        <span class="float-ad__headline">{{ $fad->headline }}</span>
        <span class="float-ad__cta">{{ $fad->cta_label }} <span aria-hidden="true">→</span></span>
      </span>
    </a>
  </aside>
@endif
