@extends('layouts.app')

@php $lcp = $featured->first(); @endphp
@if($lcp && ($lcpUrl = $lcp->imageUrl('hero')))
  @push('head')
    <link rel="preload" as="image" href="{{ $lcpUrl }}"
          @if($ss = $lcp->imageSrcset()) imagesrcset="{{ $ss }}" imagesizes="100vw" @endif
          fetchpriority="high" />
  @endpush
@endif

@section('content')
  <script type="application/json" id="ttdRecentTimes">@json($recentTimes)</script>

  <section class="hero" id="home">
    <div class="hero-bg">
      <div class="orb orb-1"></div>
      <div class="orb orb-2"></div>
      <div class="orb orb-3"></div>
      <div class="grid-floor"></div>
    </div>

    {{-- Returning-visitor welcome — populated client-side from last-visit state.
         Honest + non-creepy: only a count of new stories, never tracking details.
         Lives inside the hero so the hero glow sits behind it (no seam above). --}}
    <div class="return-welcome" id="returnWelcome" hidden>
      <span class="return-welcome-text" id="returnWelcomeText"></span>
      <button type="button" class="return-welcome-x" id="returnWelcomeX" aria-label="Dismiss">✕</button>
    </div>

    <div class="hero-top">
      <div class="hero-eyebrow">
        <span class="live-chip"><i></i>TOP STORIES</span>
        <span class="hero-date" id="heroDate"></span>
      </div>
    </div>

    @if($featured->isEmpty())
      {{-- No stories published yet: a plain, honest empty state (no slider, arrows or counters). --}}
      <div class="hero-empty" style="max-width:720px;margin:48px auto;padding:0 20px;text-align:center">
        <h1 style="font-size:2rem;margin-bottom:.6rem">New reporting is on the way</h1>
        <p style="opacity:.85;line-height:1.7">We have no published stories to show right now. Check back soon, or subscribe to the Morning Brief below and we will email you when we publish.</p>
      </div>
    @else
    <div class="slider" id="heroSlider">
      <div class="slider-track" id="sliderTrack">
        @foreach($featured as $post)
          @php $c = $post->category; @endphp
          <article class="slide {{ $loop->first ? 'active' : '' }}">
            @include('partials.postimg', ['post' => $post, 'class' => 'slide-bg', 'size' => 'hero', 'eager' => $loop->first, 'grad' => 'background: linear-gradient(135deg, ' . ($c?->color ?? '#e33b4e') . '33, #0b0910)'])
            <div class="slide-scrim"></div>
            <div class="slide-content">
              <div class="meta-row">
                <span class="badge" style="background:{{ $c?->color ?? '#e33b4e' }};color:#fff">{{ strtoupper($c?->name ?? 'News') }}</span>
                <span class="meta-time">{{ $post->time_ago }}</span>
              </div>
              @if($loop->first)
                <h1>{{ $post->title }}</h1>
              @else
                <h2>{{ $post->title }}</h2>
              @endif
              <p>{{ $post->excerpt }}</p>
              <div class="story-cta-row">
                <a class="story-cta" href="{{ route('post.show', $post) }}">Read Full Story <span aria-hidden="true">→</span></a>
                <span class="story-author">By {{ $post->public_author }}</span>
              </div>
            </div>
          </article>
        @endforeach
      </div>

      <button class="slider-arrow prev" id="sliderPrev" aria-label="Previous story">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>
      </button>
      <button class="slider-arrow next" id="sliderNext" aria-label="Next story">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"/></svg>
      </button>

      <div class="slider-footer">
        <div class="slider-dots" id="sliderDots"></div>
        <span class="slider-count" id="sliderCount">01 / {{ str_pad($featured->count(), 2, '0', STR_PAD_LEFT) }}</span>
      </div>
    </div>
    @endif
  </section>

  {{-- Native ad (first-party, TerraGuards) — below the featured slider. --}}
  <div class="section" style="padding-top:0;padding-bottom:0">
    @include('partials.native-ad', ['placement' => 'home_below_slider'])
  </div>

  {{-- SEO intro: short, keyword-bearing site description. Gives the homepage real
       indexable copy — the focus keyword in the first paragraph + a heading — that a
       pure headline grid otherwise lacks. --}}
  <section class="section reveal" aria-label="About TheTrueDefender"
           style="text-align:center;max-width:820px;margin-inline:auto">
    <h2 style="font-size:1.35rem;margin-bottom:.5rem">Independent American News You Can Trust</h2>
    <p style="opacity:.82;line-height:1.7">TheTrueDefender delivers independent American news on politics, US national events, world affairs, and uplifting stories of hope. We report the facts plainly and fast. You get the day's biggest headlines without the spin — updated all day, every day.</p>
  </section>

  {{-- Trending --}}
  @if($trending->isNotEmpty())
  <section class="section trending reveal">
    <div class="section-head">
      <h2><span class="head-accent">🔥</span> Trending Now</h2>
      <div class="head-line"></div>
    </div>
    <div class="trend-row">
      @foreach($trending as $i => $post)
        @php $c = $post->category; @endphp
        <a href="{{ route('post.show', $post) }}" class="trend-item">
          <span class="trend-rank">{{ $i + 1 }}</span>
          <div class="trend-body">
            <h4>@if($post->is_trending_now)<span title="Trending">🔥</span> @endif{{ $post->title }}</h4>
            <span class="trend-meta"><i style="background:{{ $c?->color ?? '#e33b4e' }}"></i>{{ $c?->name ?? 'News' }} · {{ $post->time_ago }}</span>
          </div>
        </a>
      @endforeach
    </div>
  </section>
  @endif

  {{-- ☕ Morning Brief — the day's must-know stories (auto-updates; hides if empty) --}}
  @if($brief->isNotEmpty())
    <section class="section reveal">
      <div class="section-head">
        <h2><span class="head-accent">☕</span> Morning Brief</h2>
        <div class="head-line"></div>
        <span class="head-link" style="color:var(--text-dim)">{{ $brief->count() }} things to know today</span>
      </div>
      <ol class="brief-list">
        @foreach($brief as $b)
          @php $bc = $b->category?->color ?? '#e33b4e'; @endphp
          <li class="brief-item">
            <span class="brief-num" style="background:linear-gradient(135deg,{{ $bc }},#1a1030)">{{ $loop->iteration }}</span>
            <a href="{{ route('post.show', $b) }}" class="brief-body">
              <span class="brief-title">{{ $b->title }}</span>
              @if($b->excerpt)<span class="brief-context">{{ \Illuminate\Support\Str::limit($b->excerpt, 110) }}</span>@endif
            </a>
          </li>
        @endforeach
      </ol>
    </section>
  @endif

  {{-- Daily quiz teaser — streak-aware (enhanced client-side from localStorage) --}}
  @if($hasQuiz)
    <section class="section reveal">
      <a href="{{ route('quiz') }}" class="quiz-teaser" data-quiz-teaser>
        <span class="quiz-teaser-icon" data-qt-icon>🧠</span>
        <span class="quiz-teaser-text">
          <strong data-qt-title>Today's News Quiz</strong>
          <span data-qt-sub>Think you followed today's biggest stories? 5 questions · about 2 minutes.</span>
        </span>
        <span class="quiz-teaser-cta" data-qt-cta>Take Today's Quiz →</span>
      </a>
    </section>
  @endif

  {{-- Most read this week + reader poll --}}
  @if($mostRead->isNotEmpty() || $poll)
    <section class="section reveal engage-row">
      @if($mostRead->isNotEmpty())
        <div class="engage-col">
          <div class="section-head"><h2><span class="head-accent">📈</span> Most Read This Week</h2><div class="head-line"></div></div>
          <ol class="mostread-list">
            @foreach($mostRead as $mr)
              <li>
                <span class="mostread-rank">{{ $loop->iteration }}</span>
                <a href="{{ route('post.show', $mr) }}">{{ $mr->title }}</a>
              </li>
            @endforeach
          </ol>
        </div>
      @endif
      @if($poll)
        <div class="engage-col">
          <div class="section-head"><h2><span class="head-accent">🗳️</span> Reader Poll</h2><div class="head-line"></div></div>
          @include('partials.poll', ['poll' => $poll])
        </div>
      @endif
    </section>
  @endif

  {{-- Compact Morning Brief capture — placed after the first engagement block
       (Top Stories → Trending → Quiz → Most Read), before the reader goes deep.
       Naturally in the feed, not a hero. Hidden for existing subscribers via JS. --}}
  <section class="section reveal" data-hide-if-subscribed>
    @include('partials.newsletter', ['variant' => 'compact', 'source' => 'homepage_mid'])
  </section>

  {{-- Most discussed — pulls readers back to active conversations --}}
  @if($mostDiscussed->isNotEmpty())
    <section class="section reveal">
      <div class="section-head"><h2><span class="head-accent">💬</span> Most Discussed</h2><div class="head-line"></div></div>
      <ol class="mostread-list discuss-list">
        @foreach($mostDiscussed as $md)
          <li>
            <span class="mostread-rank">{{ $loop->iteration }}</span>
            <div class="discuss-body">
              <a href="{{ route('post.show', $md) }}#comments">{{ $md->title }}</a>
              @if($md->topApprovedComment)
                <p class="discuss-quote">“{{ \Illuminate\Support\Str::limit(strip_tags($md->topApprovedComment->body), 120) }}”
                  <span class="discuss-author">— {{ $md->topApprovedComment->display_name }}</span></p>
              @endif
            </div>
            <span class="discuss-count">💬 {{ $md->comments_count }}</span>
          </li>
        @endforeach
      </ol>
    </section>
  @endif

  <div class="section" style="padding-top:0;padding-bottom:0">
    @include('partials.ad', ['placement' => 'home_top'])
  </div>

  {{-- Category sections --}}
  <main id="categorySections">
    @foreach($sections as $section)
      @include('partials.category', ['cat' => $section['cat'], 'posts' => $section['posts']])
      {{-- Native ad between major news categories (after the first section). --}}
      @if($loop->iteration === 1 && ! $loop->last)
        <div class="section" style="padding-top:0;padding-bottom:0">
          @include('partials.native-ad', ['placement' => 'home_between_categories'])
        </div>
      @endif
    @endforeach
  </main>

  {{-- Newsletter — The Defender Morning Brief (named editorial product).
       The reader's path is journalism → newsletter. --}}
  <section class="newsletter reveal">
    @include('partials.newsletter', ['variant' => 'full', 'source' => 'homepage_bottom'])

    <div style="max-width:1100px;margin:22px auto 0">
      @include('partials.follow')
    </div>
  </section>

@endsection
