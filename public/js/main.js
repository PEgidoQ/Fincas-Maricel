/**
 * Interacciones globales de la página de inicio:
 * - Botón flotante de volver arriba
 * - Barra de consentimiento de cookies
 */
(function () {
  function initScrollTop() {
    const btn = document.getElementById('scroll-top-btn');
    if (!btn) return;

    const toggleVisibility = () => {
      btn.classList.toggle('is-visible', window.scrollY > 360);
    };

    window.addEventListener('scroll', toggleVisibility, { passive: true });
    toggleVisibility();

    btn.addEventListener('click', () => {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
  }

  function initCookieBar() {
    const bar = document.getElementById('cookie-bar');
    if (!bar) return;

    const STORAGE_KEY = 'fincas_maricel_cookie_consent';
    if (localStorage.getItem(STORAGE_KEY)) {
      bar.hidden = true;
      document.body.classList.remove('has-cookie-bar');
      return;
    }

    document.body.classList.add('has-cookie-bar');

    bar.querySelectorAll('[data-cookie-action]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const action = btn.dataset.cookieAction;
        if (action === 'accept' || action === 'reject') {
          localStorage.setItem(STORAGE_KEY, action);
        }
        bar.hidden = true;
        document.body.classList.remove('has-cookie-bar');
      });
    });
  }

  function initDeferredHeroVideo() {
    const video = document.getElementById('hero-video');
    if (!video || !video.dataset.src) return;

    // En móvil o ahorro de datos mantenemos el póster WebP ultraligero para máximo rendimiento
    const conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
    if (conn && conn.saveData) return;
    if (window.matchMedia && window.matchMedia('(max-width: 768px)').matches) return;

    let loaded = false;
    const loadVideo = () => {
      if (loaded) return;
      loaded = true;
      video.src = video.dataset.src;
      video.addEventListener(
        'canplay',
        () => {
          video.classList.add('is-ready');
        },
        { once: true }
      );
      video.load();
    };

    // Cargar vídeo en escritorio al primer gesto del usuario o tras 3.5s en reposo (sin penalizar LCP/Speed Index)
    ['pointermove', 'scroll', 'keydown'].forEach((evt) => {
      window.addEventListener(evt, loadVideo, { once: true, passive: true });
    });
    window.addEventListener('load', () => setTimeout(loadVideo, 3500), { once: true });
  }

  function initSnowfall() {
    if (
      window.matchMedia &&
      window.matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
      return;
    }

    if (document.querySelector('.snow-canvas')) return;

    const canvas = document.createElement('canvas');
    canvas.className = 'snow-canvas';
    canvas.setAttribute('aria-hidden', 'true');
    document.body.appendChild(canvas);

    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    let width = window.innerWidth;
    let height = window.innerHeight;
    let dpr = Math.min(window.devicePixelRatio || 1, 2);
    let flakes = [];
    let rafId = null;
    let lastTime = performance.now();

    const getFlakeCount = (w) => {
      if (w < 640) return 28;
      if (w < 1024) return 42;
      return 60;
    };

    const createFlake = (randomY) => {
      const isCrystal = Math.random() < 0.28;
      const radius = isCrystal ? 2.8 + Math.random() * 2.6 : 1.4 + Math.random() * 2.4;
      return {
        x: Math.random() * width,
        y: randomY ? Math.random() * height : -10 - Math.random() * 40,
        radius,
        speedY: 18 + Math.random() * 28,
        swayAmp: 10 + Math.random() * 20,
        swaySpeed: 0.6 + Math.random() * 1.1,
        phase: Math.random() * Math.PI * 2,
        opacity: 0.45 + Math.random() * 0.4,
        rotation: Math.random() * Math.PI * 2,
        rotSpeed: (Math.random() - 0.5) * 0.6,
        isCrystal,
      };
    };

    const resize = () => {
      width = window.innerWidth;
      height = window.innerHeight;
      dpr = Math.min(window.devicePixelRatio || 1, 2);
      canvas.width = Math.floor(width * dpr);
      canvas.height = Math.floor(height * dpr);
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

      const targetCount = getFlakeCount(width);
      if (flakes.length < targetCount) {
        while (flakes.length < targetCount) {
          flakes.push(createFlake(true));
        }
      } else if (flakes.length > targetCount) {
        flakes.length = targetCount;
      }
    };

    const drawCrystal = (x, y, r, rotation, opacity) => {
      ctx.save();
      ctx.translate(x, y);
      ctx.rotate(rotation);
      ctx.strokeStyle = `rgba(225, 240, 248, ${opacity})`;
      ctx.shadowColor = 'rgba(75, 115, 138, 0.32)';
      ctx.shadowBlur = 3;
      ctx.lineWidth = 1;
      ctx.lineCap = 'round';
      for (let i = 0; i < 3; i++) {
        ctx.rotate(Math.PI / 3);
        ctx.beginPath();
        ctx.moveTo(-r, 0);
        ctx.lineTo(r, 0);
        ctx.stroke();
      }
      ctx.restore();
    };

    const drawDot = (x, y, r, opacity) => {
      ctx.save();
      ctx.beginPath();
      ctx.arc(x, y, r, 0, Math.PI * 2);
      ctx.fillStyle = `rgba(235, 245, 250, ${opacity})`;
      ctx.shadowColor = 'rgba(75, 115, 138, 0.35)';
      ctx.shadowBlur = 4;
      ctx.fill();
      ctx.restore();
    };

    const tick = (now) => {
      const dt = Math.min((now - lastTime) / 1000, 0.05);
      lastTime = now;
      const t = now / 1000;

      ctx.clearRect(0, 0, width, height);

      for (let i = 0; i < flakes.length; i++) {
        const f = flakes[i];
        f.y += f.speedY * dt;
        f.rotation += f.rotSpeed * dt;
        const driftX = Math.sin(t * f.swaySpeed + f.phase) * f.swayAmp * dt;
        f.x += driftX;

        if (f.y > height + 12) {
          flakes[i] = createFlake(false);
          continue;
        }
        if (f.x > width + 12) f.x = -12;
        if (f.x < -12) f.x = width + 12;

        if (f.isCrystal) {
          drawCrystal(f.x, f.y, f.radius, f.rotation, f.opacity);
        } else {
          drawDot(f.x, f.y, f.radius, f.opacity);
        }
      }

      rafId = requestAnimationFrame(tick);
    };

    const start = () => {
      if (rafId !== null) return;
      lastTime = performance.now();
      rafId = requestAnimationFrame(tick);
    };

    const stop = () => {
      if (rafId === null) return;
      cancelAnimationFrame(rafId);
      rafId = null;
    };

    resize();
    window.addEventListener('resize', resize, { passive: true });
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) {
        stop();
      } else {
        start();
      }
    });

    start();
  }

  function init() {
    initScrollTop();
    initCookieBar();
    initDeferredHeroVideo();
    initSnowfall();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

