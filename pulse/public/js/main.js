// ═══════════════════════════════════════════════════
// THE DAILY PULSE — main.js
// Renders category sections from data.js and wires up
// 3D tilt, scroll reveal, nav, search, and ticker.
// ═══════════════════════════════════════════════════

// ── Layout templates (each category gets its own look) ──

function initials(name) {
  return name.replace('Dr. ', '').split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase();
}

const LAYOUTS = {

  // One big overlay story + compact side list
  feature: (cat, articles) => {
    const [main, ...rest] = articles;
    return `
      <div class="feat-grid">
        <article class="story-card tilt-card feat-main" data-tilt>
          <div class="story-bg img-ph ${cat.ph}"><span class="ph-icon">${main.icon}</span></div>
          <div class="story-scrim"></div>
          <div class="card-glare"></div>
          <div class="story-content">
            <span class="badge ${cat.badge}">${cat.name.toUpperCase()}</span>
            <h3 class="feat-title">${main.title}</h3>
            <p>${main.excerpt}</p>
            <span class="story-author">By ${main.author} · ${main.time}</span>
          </div>
        </article>
        <div class="feat-list">
          ${rest.map(a => `
            <article class="feat-item tilt-card" data-tilt>
              <div class="card-glare"></div>
              <div class="feat-thumb img-ph ${cat.ph}"><span class="ph-icon">${a.icon}</span></div>
              <div class="feat-body">
                <h3>${a.title}</h3>
                <span class="meta-time">By ${a.author} · ${a.time}</span>
              </div>
            </article>
          `).join('')}
        </div>
      </div>`;
  },

  // Hero-style overlay tiles
  overlay: (cat, articles) => `
    <div class="overlay-grid">
      ${articles.map(a => `
        <article class="story-card tilt-card ov-card" data-tilt>
          <div class="story-bg img-ph ${cat.ph}"><span class="ph-icon">${a.icon}</span></div>
          <div class="story-scrim"></div>
          <div class="card-glare"></div>
          <div class="story-content">
            <span class="badge ${cat.badge}">${cat.name.toUpperCase()}</span>
            <h3>${a.title}</h3>
            <span class="meta-time">By ${a.author} · ${a.time}</span>
          </div>
        </article>
      `).join('')}
    </div>`,

  // Horizontal rows, thumbnail left
  rows: (cat, articles) => `
    <div class="rows-list">
      ${articles.map(a => `
        <article class="row-card tilt-card" data-tilt>
          <div class="card-glare"></div>
          <div class="row-img img-ph ${cat.ph}"><span class="ph-icon">${a.icon}</span></div>
          <div class="row-body">
            <span class="badge ${cat.badge}">${cat.name.toUpperCase()}</span>
            <h3>${a.title}</h3>
            <p>${a.excerpt}</p>
            <div class="news-foot"><span>By ${a.author}</span><span>${a.time}</span></div>
          </div>
        </article>
      `).join('')}
    </div>`,

  // Clean text cards with colored top bar
  briefs: (cat, articles) => `
    <div class="briefs-grid">
      ${articles.map(a => `
        <article class="brief-card tilt-card" data-tilt>
          <span class="brief-bar" style="background:${cat.color}"></span>
          <div class="card-glare"></div>
          <span class="brief-icon">${a.icon}</span>
          <h3>${a.title}</h3>
          <p>${a.excerpt}</p>
          <div class="news-foot"><span>By ${a.author}</span><span>${a.time}</span></div>
        </article>
      `).join('')}
    </div>`,

  // Author-first opinion cards with big quote mark
  quotes: (cat, articles) => `
    <div class="quote-grid">
      ${articles.map(a => `
        <article class="quote-card tilt-card" data-tilt>
          <div class="card-glare"></div>
          <span class="quote-mark" style="color:${cat.color}">“</span>
          <h3>${a.title}</h3>
          <p>${a.excerpt}</p>
          <div class="quote-author">
            <span class="avatar" style="background:linear-gradient(135deg, ${cat.color}, #1a1030)">${initials(a.author)}</span>
            <div><strong>${a.author}</strong><span>${cat.name} · ${a.time}</span></div>
          </div>
        </article>
      `).join('')}
    </div>`,
};

// ── Render category sections ──
function renderCategories() {
  const container = document.getElementById('categorySections');
  if (!container) return;

  CATEGORIES.forEach(cat => {
    const articles = ARTICLES[cat.id] || [];
    if (!articles.length) return;

    const section = document.createElement('section');
    section.className = 'section reveal';
    section.id = cat.id;

    const layout = LAYOUTS[cat.layout] || LAYOUTS.rows;
    section.innerHTML = `
      <div class="section-head">
        <h2>
          <span class="head-icon" style="background:${cat.color}1f; border-color:${cat.color}55">${cat.icon}</span>
          ${cat.name}
        </h2>
        <div class="head-line" style="background:linear-gradient(90deg, ${cat.color}66, transparent)"></div>
        <a href="#${cat.id}" class="head-link" style="color:${cat.color}">View all →</a>
      </div>
      ${layout(cat, articles)}
    `;
    container.appendChild(section);
  });
}

// ── 3D tilt effect ──
function initTilt() {
  const maxTilt = 7; // degrees
  const cards = document.querySelectorAll('[data-tilt]');

  cards.forEach(card => {
    card.addEventListener('mousemove', e => {
      const rect = card.getBoundingClientRect();
      const px = (e.clientX - rect.left) / rect.width;
      const py = (e.clientY - rect.top) / rect.height;

      const rx = (0.5 - py) * maxTilt;
      const ry = (px - 0.5) * maxTilt;

      card.style.transform = `perspective(900px) rotateX(${rx}deg) rotateY(${ry}deg) translateZ(6px)`;
      card.style.setProperty('--mx', `${px * 100}%`);
      card.style.setProperty('--my', `${py * 100}%`);
    });

    card.addEventListener('mouseleave', () => {
      card.style.transform = 'perspective(900px) rotateX(0deg) rotateY(0deg) translateZ(0)';
    });
  });
}

// ── Scroll reveal ──
function initReveal() {
  const observer = new IntersectionObserver(entries => {
    entries.forEach(entry => {
      if (entry.isIntersecting) {
        entry.target.classList.add('visible');
        observer.unobserve(entry.target);
      }
    });
  }, { threshold: 0.08 });

  document.querySelectorAll('.reveal').forEach(el => observer.observe(el));
}

// ── Nav: scrolled shadow + active link highlight ──
function initNav() {
  const navWrap = document.getElementById('navWrap');
  if (!navWrap) return;
  const links = document.querySelectorAll('.nav-links a');

  window.addEventListener('scroll', () => {
    navWrap.classList.toggle('scrolled', window.scrollY > 10);
  }, { passive: true });

  links.forEach(link => {
    link.addEventListener('click', () => {
      links.forEach(l => l.classList.remove('active'));
      link.classList.add('active');
      document.getElementById('navLinks').classList.remove('open');
      document.getElementById('hamburger').classList.remove('open');
    });
  });

  // Mobile hamburger
  const hamburger = document.getElementById('hamburger');
  hamburger.addEventListener('click', () => {
    hamburger.classList.toggle('open');
    document.getElementById('navLinks').classList.toggle('open');
  });
}

// ── Search overlay ──
function initSearch() {
  const overlay = document.getElementById('searchOverlay');
  const input = document.getElementById('searchInput');
  if (!overlay || !input) return;

  document.getElementById('searchBtn').addEventListener('click', () => {
    overlay.classList.toggle('open');
    if (overlay.classList.contains('open')) input.focus();
  });
  document.getElementById('searchClose').addEventListener('click', () => {
    overlay.classList.remove('open');
  });

  // Frontend-only: filter visible articles/products by title as you type
  input.addEventListener('input', () => {
    const q = input.value.trim().toLowerCase();
    document.querySelectorAll('#categorySections article, #shopGrid article').forEach(card => {
      const title = card.querySelector('h3');
      if (!title) return;
      card.style.display = !q || title.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
  });
}

// ── Ticker: duplicate content for seamless loop ──
function initTicker() {
  const track = document.getElementById('tickerContent');
  if (track) track.innerHTML += track.innerHTML;
}

// ── Newsletter (frontend-only stub) ──
function initNewsletter() {
  const form = document.getElementById('nlForm');
  if (!form) return;
  form.addEventListener('submit', e => {
    e.preventDefault();
    const btn = form.querySelector('button');
    btn.textContent = '✓ Subscribed!';
    btn.style.background = 'linear-gradient(135deg, #10b981, #047857)';
    form.querySelector('input').value = '';
    setTimeout(() => {
      btn.textContent = 'Sign Up Free';
      btn.style.background = '';
    }, 3000);
  });
}

// ── Animated background: drifting particle field ──
function initBgFx() {
  const canvas = document.getElementById('bgCanvas');
  if (!canvas) return;
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  // Skip the per-frame particle animation on small screens — the CSS aura orbs
  // stay for ambiance, and mobile avoids the main-thread cost/battery drain.
  if (window.innerWidth < 768) return;

  const ctx = canvas.getContext('2d');
  const DPR = Math.min(window.devicePixelRatio || 1, 1.5);
  const LINK_DIST = 120;
  let w, h, particles;

  function build() {
    w = window.innerWidth;
    h = window.innerHeight;
    canvas.width = w * DPR;
    canvas.height = h * DPR;
    ctx.setTransform(DPR, 0, 0, DPR, 0, 0);

    // Density scales with viewport, hard-capped for performance
    const count = Math.min(75, Math.floor((w * h) / 24000));
    particles = Array.from({ length: count }, () => ({
      x: Math.random() * w,
      y: Math.random() * h,
      r: Math.random() * 1.7 + 0.6,
      vx: (Math.random() - 0.5) * 0.16,
      vy: -(Math.random() * 0.22 + 0.06),
      base: Math.random() * 0.45 + 0.15,
      twinkle: Math.random() * Math.PI * 2,
      red: Math.random() < 0.28,
    }));
  }

  build();
  window.addEventListener('resize', build);

  function tick() {
    ctx.clearRect(0, 0, w, h);

    // Faint constellation links
    for (let i = 0; i < particles.length; i++) {
      for (let j = i + 1; j < particles.length; j++) {
        const a = particles[i], b = particles[j];
        const dx = a.x - b.x, dy = a.y - b.y;
        const d2 = dx * dx + dy * dy;
        if (d2 < LINK_DIST * LINK_DIST) {
          const o = (1 - Math.sqrt(d2) / LINK_DIST) * 0.09;
          ctx.strokeStyle = `rgba(160, 170, 220, ${o})`;
          ctx.lineWidth = 1;
          ctx.beginPath();
          ctx.moveTo(a.x, a.y);
          ctx.lineTo(b.x, b.y);
          ctx.stroke();
        }
      }
    }

    // Glowing dots, drifting upward with a soft twinkle
    for (const p of particles) {
      p.x += p.vx;
      p.y += p.vy;
      p.twinkle += 0.014;
      if (p.y < -12) { p.y = h + 12; p.x = Math.random() * w; }
      if (p.x < -12) p.x = w + 12;
      else if (p.x > w + 12) p.x = -12;

      const alpha = p.base * (0.55 + 0.45 * Math.sin(p.twinkle));
      ctx.beginPath();
      ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
      ctx.fillStyle = p.red
        ? `rgba(227, 59, 78, ${alpha})`
        : `rgba(212, 220, 255, ${alpha * 0.85})`;
      ctx.fill();
    }

    requestAnimationFrame(tick);
  }

  requestAnimationFrame(tick);
}

// ── Hero post slider ──
function initSlider() {
  const slider = document.getElementById('heroSlider');
  if (!slider) return;

  const track = document.getElementById('sliderTrack');
  const slides = Array.from(track.children);
  const dotsWrap = document.getElementById('sliderDots');
  const counter = document.getElementById('sliderCount');
  const total = slides.length;
  const AUTOPLAY_MS = 6000;
  let idx = 0;
  let timer = null;

  slides.forEach((_, i) => {
    const dot = document.createElement('button');
    dot.className = 'dot' + (i === 0 ? ' active' : '');
    dot.setAttribute('aria-label', `Go to story ${i + 1}`);
    dot.innerHTML = '<i></i>';
    dot.addEventListener('click', () => { goTo(i); restart(); });
    dotsWrap.appendChild(dot);
  });
  const dots = Array.from(dotsWrap.children);

  function goTo(i) {
    idx = (i + total) % total;
    track.style.transform = `translateX(-${idx * 100}%)`;
    slides.forEach((s, j) => s.classList.toggle('active', j === idx));
    dots.forEach((d, j) => d.classList.toggle('active', j === idx));
    counter.textContent = `${String(idx + 1).padStart(2, '0')} / ${String(total).padStart(2, '0')}`;
  }

  const next = () => goTo(idx + 1);
  const prev = () => goTo(idx - 1);

  function restart() {
    clearInterval(timer);
    timer = setInterval(next, AUTOPLAY_MS);
  }

  document.getElementById('sliderNext').addEventListener('click', () => { next(); restart(); });
  document.getElementById('sliderPrev').addEventListener('click', () => { prev(); restart(); });

  // Pause autoplay while hovering (progress bar pauses via CSS)
  slider.addEventListener('mouseenter', () => clearInterval(timer));
  slider.addEventListener('mouseleave', restart);

  // Touch swipe
  let touchX = null;
  slider.addEventListener('touchstart', e => { touchX = e.touches[0].clientX; }, { passive: true });
  slider.addEventListener('touchend', e => {
    if (touchX === null) return;
    const dx = e.changedTouches[0].clientX - touchX;
    if (Math.abs(dx) > 45) { dx < 0 ? next() : prev(); restart(); }
    touchX = null;
  }, { passive: true });

  // Keyboard arrows when slider is focused/hovered
  slider.tabIndex = 0;
  slider.addEventListener('keydown', e => {
    if (e.key === 'ArrowRight') { next(); restart(); }
    if (e.key === 'ArrowLeft') { prev(); restart(); }
  });

  goTo(0);
  restart();
}

// ── Article page: reading progress + copy link ──
function initArticle() {
  const bar = document.getElementById('readProgress');
  if (bar) {
    const onScroll = () => {
      const h = document.documentElement;
      const max = h.scrollHeight - h.clientHeight;
      bar.style.width = (max > 0 ? (h.scrollTop / max) * 100 : 0) + '%';
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
  }

  document.querySelectorAll('[data-copy]').forEach(btn => {
    btn.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(btn.dataset.copy);
        const original = btn.innerHTML;
        btn.classList.add('copied');
        btn.innerHTML = '✓';
        setTimeout(() => { btn.innerHTML = original; btn.classList.remove('copied'); }, 1600);
      } catch (e) { /* clipboard unavailable */ }
    });
  });

  // "Copy for Truth Social": copy the caption + link to the clipboard and open
  // Truth so you can paste and post in a couple of seconds (Truth blocks direct
  // API posting, so this is the fast manual path).
  document.querySelectorAll('[data-copy-truth]').forEach(btn => {
    const original = btn.innerHTML;
    btn.addEventListener('click', async () => {
      try { await navigator.clipboard.writeText(btn.dataset.copyTruth); } catch (e) { /* ignore */ }
      btn.classList.add('copied');
      btn.innerHTML = '✓ Copied — paste into Truth';
      window.open('https://truthsocial.com/', '_blank', 'noopener');
      setTimeout(() => { btn.innerHTML = original; btn.classList.remove('copied'); }, 3500);
    });
  });
}

// ── Hero date ──
function initHeroDate() {
  const el = document.getElementById('heroDate');
  if (!el) return;
  const TZ = 'America/New_York'; // official site time: Washington, D.C. (US Eastern)
  const render = () => {
    const now = new Date();
    const date = now.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric', timeZone: TZ });
    const time = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', timeZone: TZ });
    el.textContent = `${date} · ${time} ET`;
  };
  render();
  setInterval(render, 30000);
}

// ── PWA install prompt — iPhone ONLY ──
// On Android the WebAPK install triggers a Google Play Protect "unsafe app
// blocked" warning (because it's not from the Play Store), which scares
// visitors. iOS "Add to Home Screen" is clean, so we only prompt there.
function initInstallPrompt() {
  const banner = document.getElementById('installBanner');
  if (!banner) return;
  const LS = window.localStorage;
  if (LS.getItem('dp_install')) return; // installed or dismissed
  const standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  if (standalone) return;

  const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  if (!isIos) return; // Android/desktop: no install nudge

  const done = () => { LS.setItem('dp_install', '1'); banner.hidden = true; };
  banner.querySelector('#installDismiss')?.addEventListener('click', done);

  // iOS can't install programmatically — show the Share instructions, no button.
  banner.querySelector('.install-text').textContent = '📱 Tap Share, then "Add to Home Screen" to install TheTrueDefender.';
  const installBtn = banner.querySelector('#installBtn');
  if (installBtn) installBtn.style.display = 'none';

  // Wait a while so it never stacks on top of the privacy message or other prompts.
  const reveal = () => {
    if (document.querySelector('.fc-consent-root, .fc-dialog-overlay')) setTimeout(reveal, 3000);
    else banner.hidden = false;
  };
  setTimeout(reveal, 14000);
}

// ── Headline engagement tracking (impressions + clicks → hook CTR) ──
function initEngagementTracking() {
  const token = document.querySelector('meta[name="csrf-token"]')?.content;
  if (!token) return;

  const slugFrom = a => {
    try {
      const m = new URL(a.href, location.origin).pathname.match(/\/post\/([^/?#]+)/);
      return m ? m[1] : null;
    } catch (e) { return null; }
  };
  const send = (url, body) => {
    fetch(url, {
      method: 'POST', keepalive: true,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(body),
    }).catch(() => {});
  };

  // Clicks on any headline/link that points to an article.
  document.addEventListener('click', e => {
    const a = e.target.closest('a[href*="/post/"]');
    if (!a) return;
    const slug = slugFrom(a);
    if (slug) {
      let vid = '';
      try { if (window.ttdConsent && window.ttdConsent.analytics()) vid = localStorage.getItem('ttd_vid') || ''; } catch (_) {}
      send('/track/click', { slug, vid });
    }
  }, true);

  // Impressions: count a headline once when it scrolls into view.
  if (!('IntersectionObserver' in window)) return;
  const seen = new Set(), pending = new Set();
  let timer = null;
  const flush = () => {
    if (!pending.size) return;
    send('/track/impressions', { slugs: Array.from(pending) });
    pending.forEach(s => seen.add(s));
    pending.clear();
  };
  const io = new IntersectionObserver(entries => {
    entries.forEach(en => {
      if (!en.isIntersecting) return;
      const slug = slugFrom(en.target);
      if (slug && !seen.has(slug)) pending.add(slug);
      io.unobserve(en.target);
    });
    clearTimeout(timer); timer = setTimeout(flush, 1200);
  }, { threshold: 0.5 });
  document.querySelectorAll('a[href*="/post/"]').forEach(a => io.observe(a));
  window.addEventListener('pagehide', flush);
}

// ── First-party native ad tracking (TerraGuards) — impressions + clicks ──
// Mirrors the headline tracker above but keyed on creative id + placement.
function initNativeAds() {
  const token = document.querySelector('meta[name="csrf-token"]')?.content;
  if (!token) return;
  const ads = document.querySelectorAll('[data-native-ad]');
  if (!ads.length) return;

  const send = (url, body) => {
    fetch(url, {
      method: 'POST', keepalive: true,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(body),
    }).catch(() => {});
  };

  // Click: record then let the link navigate normally (opens in a new tab).
  document.addEventListener('click', e => {
    if (e.target.closest('[data-float-close]')) return; // closing the float ad isn't a click-through
    const ad = e.target.closest('[data-native-ad]');
    if (!ad) return;
    const c = parseInt(ad.getAttribute('data-nad'), 10);
    const p = ad.getAttribute('data-nad-placement') || '';
    if (c) send('/track/native-click', { c, p });
  }, true);

  // Impressions: count each native ad once when it scrolls into view.
  if (!('IntersectionObserver' in window)) return;
  const seen = new Set(), pending = [];
  let timer = null;
  const flush = () => {
    if (!pending.length) return;
    send('/track/native-impressions', { items: pending.splice(0, pending.length) });
  };
  const io = new IntersectionObserver(entries => {
    entries.forEach(en => {
      if (!en.isIntersecting) return;
      const ad = en.target;
      const c = parseInt(ad.getAttribute('data-nad'), 10);
      const p = ad.getAttribute('data-nad-placement') || '';
      const key = c + '|' + p;
      if (c && !seen.has(key)) { seen.add(key); pending.push({ c, p }); }
      io.unobserve(ad);
    });
    clearTimeout(timer); timer = setTimeout(flush, 1000);
  }, { threshold: 0.5 });
  ads.forEach(a => io.observe(a));
  window.addEventListener('pagehide', flush);
}

// ── Floating native ad: reveal after 20s or 40% scroll, once per session,
//    and remember dismissal across page navigation. Impression/click tracking
//    is handled by initNativeAds (placement "floating"). ──
function initFloatingAd() {
  const el = document.getElementById('floatAd');
  if (!el) return;
  const KEY = 'ttd_float_ad_seen'; // set once it has appeared this session
  try { if (sessionStorage.getItem(KEY) === '1') { el.remove(); return; } } catch (_) {}

  let done = false;
  const cleanup = () => {
    clearTimeout(timer);
    window.removeEventListener('scroll', onScroll);
  };
  const show = () => {
    if (done) return;
    done = true;
    cleanup();
    el.hidden = false;
    requestAnimationFrame(() => el.classList.add('is-visible'));
    try { sessionStorage.setItem(KEY, '1'); } catch (_) {}
  };
  const dismiss = () => {
    el.classList.remove('is-visible');
    try { sessionStorage.setItem(KEY, '1'); } catch (_) {}
    setTimeout(() => el.remove(), 320);
  };
  const onScroll = () => {
    const max = document.documentElement.scrollHeight - window.innerHeight;
    if (max > 0 && window.scrollY / max >= 0.4) show();
  };
  const timer = setTimeout(show, 20000);
  window.addEventListener('scroll', onScroll, { passive: true });
  el.querySelector('[data-float-close]')?.addEventListener('click', e => {
    e.preventDefault();
    e.stopPropagation();
    dismiss();
  });
}

document.addEventListener('DOMContentLoaded', () => {
  // Content (slider, category sections, shop) is now server-rendered by Laravel.
  initBgFx();
  initSlider();
  initHeroDate();
  initArticle();
  initTilt();
  initReveal();
  initNav();
  initSearch();
  initTicker();
  initInstallPrompt();
  initEngagementTracking();
  initNativeAds();
  initFloatingAd();
  // Newsletter subscribe is handled by audience.js (real backend).

  // Register the service worker on load (after the critical render) so the site
  // qualifies as an installable PWA — Android then installs a trusted WebAPK.
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
  }
});
