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

  function initHolidaySnow() {
    if (document.body?.dataset?.page !== 'inicio') return;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
    if (conn && conn.saveData) return;
    if (document.getElementById('snowflakes-layer')) return;

    const layer = document.createElement('div');
    layer.id = 'snowflakes-layer';
    layer.className = 'snowflakes-layer';
    layer.setAttribute('aria-hidden', 'true');

    const isMobile = window.matchMedia && window.matchMedia('(max-width: 768px)').matches;
    const count = isMobile ? 14 : 26;
    const frag = document.createDocumentFragment();
    const flakeSvg =
      '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' +
      '<path d="M12 2v20M4.93 7l14.14 10M19.07 7L4.93 17"/>' +
      '<path d="M9.5 4.5L12 7l2.5-2.5M9.5 19.5L12 17l2.5 2.5"/>' +
      '<path d="M4.5 10l2.8-.6L6.7 6.5M19.5 14l-2.8.6.6 2.9"/>' +
      '<path d="M19.5 10l-2.8-.6.6-2.9M4.5 14l2.8.6-.6 2.9"/>' +
      '</svg>';

    for (let i = 0; i < count; i += 1) {
      const flake = document.createElement('span');
      flake.className = 'snowflake';
      flake.innerHTML = flakeSvg;
      const size = (12 + Math.random() * 11).toFixed(1);
      const left = (Math.random() * 100).toFixed(2);
      const opacity = (0.55 + Math.random() * 0.35).toFixed(2);
      const duration = (11 + Math.random() * 9).toFixed(1);
      const delay = (-Math.random() * 18).toFixed(1);
      const sway = ((Math.random() > 0.5 ? 1 : -1) * (18 + Math.random() * 28)).toFixed(0);
      const dir = Math.random() > 0.5 ? 1 : -1;

      flake.style.width = `${size}px`;
      flake.style.height = `${size}px`;
      flake.style.left = `${left}%`;
      flake.style.opacity = opacity;
      flake.style.setProperty('--snow-dur', `${duration}s`);
      flake.style.setProperty('--snow-delay', `${delay}s`);
      flake.style.setProperty('--snow-sway', `${sway}px`);
      flake.style.setProperty('--snow-rot-mid', `${dir * 180}deg`);
      flake.style.setProperty('--snow-rot-end', `${dir * 360}deg`);
      frag.appendChild(flake);
    }

    layer.appendChild(frag);
    document.body.appendChild(layer);
  }

  function init() {
    initScrollTop();
    initCookieBar();
    initDeferredHeroVideo();
    initHolidaySnow();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

