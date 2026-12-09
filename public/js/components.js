/**
 * Cargador de componentes HTML externos (Header y Footer)
 * Permite reutilizar components/header.html y components/footer.html en todas las páginas.
 */
(function () {
  async function loadComponent(containerId, url) {
    const container = document.getElementById(containerId);
    if (!container) return null;

    try {
      const response = await fetch(url);
      if (!response.ok) {
        throw new Error(`No se pudo cargar ${url} (${response.status})`);
      }
      container.innerHTML = await response.text();
      return container;
    } catch (error) {
      console.error(`[components.js] Error cargando ${url}:`, error);
      return null;
    }
  }

  function initHeader(headerRoot) {
    if (!headerRoot) return;

    const siteHeader = headerRoot.querySelector('#site-header');
    const heroSection = document.querySelector('.hero');
    const pageHeroSection = document.querySelector('.page-hero');

    // Cambiar cabecera a barra blanca sticky horizontal al salir del Hero
    if (siteHeader) {
      if (heroSection) {
        const updateStickyState = () => {
          const triggerPoint = heroSection.offsetHeight - 90;
          siteHeader.classList.toggle('is-sticky', window.scrollY >= triggerPoint);
        };
        window.addEventListener('scroll', updateStickyState, { passive: true });
        window.addEventListener('resize', updateStickyState);
        updateStickyState();
      } else if (pageHeroSection) {
        siteHeader.classList.add('site-header--inner');
        const updateInnerSticky = () => {
          const triggerPoint = pageHeroSection.offsetHeight - 80;
          siteHeader.classList.toggle('is-sticky', window.scrollY >= triggerPoint);
        };
        window.addEventListener('scroll', updateInnerSticky, { passive: true });
        window.addEventListener('resize', updateInnerSticky);
        updateInnerSticky();
      } else {
        siteHeader.classList.add('is-sticky');
      }
    }

    // Marcar enlace activo según data-page en <body>
    const activePage = document.body.dataset.page || 'inicio';
    const navLinks = headerRoot.querySelectorAll('.main-nav__link');
    navLinks.forEach((link) => {
      if (link.dataset.nav === activePage) {
        link.classList.add('is-active');
        link.setAttribute('aria-current', 'page');
      }
    });

    // Menú móvil
    const navToggle = headerRoot.querySelector('#nav-toggle');
    const mainNav = headerRoot.querySelector('#main-nav');
    if (navToggle && mainNav) {
      navToggle.addEventListener('click', () => {
        const expanded = navToggle.getAttribute('aria-expanded') === 'true';
        navToggle.setAttribute('aria-expanded', String(!expanded));
        navToggle.classList.toggle('is-open', !expanded);
        mainNav.classList.toggle('is-open', !expanded);
      });

      mainNav.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', () => {
          navToggle.setAttribute('aria-expanded', 'false');
          navToggle.classList.remove('is-open');
          mainNav.classList.remove('is-open');
        });
      });
    }

    // Selector de idioma
    const langSwitcher = headerRoot.querySelector('#lang-switcher');
    const langBtn = headerRoot.querySelector('#lang-switcher-btn');
    const langMenu = headerRoot.querySelector('#lang-switcher-menu');
    const currentCode = headerRoot.querySelector('#lang-current-code');
    const currentFlag = headerRoot.querySelector('#lang-current-flag');

    if (langSwitcher && langBtn && langMenu) {
      const closeLangMenu = () => {
        langSwitcher.classList.remove('is-open');
        langBtn.setAttribute('aria-expanded', 'false');
      };

      langBtn.addEventListener('click', (event) => {
        event.stopPropagation();
        const isOpen = langSwitcher.classList.toggle('is-open');
        langBtn.setAttribute('aria-expanded', String(isOpen));
      });

      const syncLangUI = (lang) => {
        const targetBtn = langMenu.querySelector(`.lang-switcher__option[data-lang="${lang}"]`);
        if (!targetBtn) return;
        const optionFlag = targetBtn.querySelector('.lang-switcher__flag');
        if (currentCode) currentCode.textContent = lang;
        if (currentFlag && optionFlag) currentFlag.innerHTML = optionFlag.innerHTML;
        langMenu.querySelectorAll('.lang-switcher__option').forEach((btn) => {
          btn.classList.toggle('is-selected', btn === targetBtn);
          btn.closest('li')?.setAttribute('aria-selected', String(btn === targetBtn));
        });
      };

      if (window.FincasI18n) {
        syncLangUI(window.FincasI18n.getLang());
      }

      langMenu.querySelectorAll('.lang-switcher__option').forEach((option) => {
        option.addEventListener('click', () => {
          const lang = (option.dataset.lang || 'ES').toUpperCase();
          syncLangUI(lang);
          if (window.FincasI18n) {
            window.FincasI18n.setLang(lang);
          } else {
            document.documentElement.lang = lang.toLowerCase();
          }
          closeLangMenu();

          // Redirigir a la carpeta de idioma correspondiente (/cat/, /en/, /fr/, /zh/, /ru/ o raíz para ES)
          const path = window.location.pathname;
          if (!path.includes('/propiedades/')) {
            const folder = window.FincasI18n ? window.FincasI18n.getFolderForLang(lang) : '';
            const rawLast = path.replace(/\/+$/, '').split('/').pop() || '';
            const knownSlugs = new Set(['nosotros', 'venda', 'compre', 'alquile', 'contacto']);
            const baseName = rawLast.replace(/\.html$/i, '');
            const slug = knownSlugs.has(baseName) ? baseName : '';
            const targetUrl = folder ? `/${folder}/${slug}` : `/${slug}`;
            if (targetUrl && targetUrl !== path) {
              window.location.href = targetUrl;
            }
          }
        });
      });

      document.addEventListener('click', (event) => {
        if (!langSwitcher.contains(event.target)) {
          closeLangMenu();
        }
      });

      document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
          closeLangMenu();
        }
      });
    }
  }

  function initFooter(footerRoot) {
    if (!footerRoot) return;

    // Carga perezosa real del iframe de Google Maps solo al acercarse al footer
    const mapFrame = footerRoot.querySelector('.footer-map__frame[data-map-src]');
    if (mapFrame) {
      const mountMap = () => {
        if (mapFrame.querySelector('iframe')) return;
        const iframe = document.createElement('iframe');
        iframe.title = 'Ubicación de Fincas Maricel en Sitges';
        iframe.src = mapFrame.dataset.mapSrc;
        iframe.loading = 'lazy';
        iframe.referrerPolicy = 'no-referrer-when-downgrade';
        iframe.allowFullscreen = true;
        mapFrame.appendChild(iframe);
      };

      if ('IntersectionObserver' in window) {
        const io = new IntersectionObserver(
          (entries) => {
            if (entries.some((e) => e.isIntersecting)) {
              mountMap();
              io.disconnect();
            }
          },
          { rootMargin: '250px' }
        );
        io.observe(mapFrame);
      } else {
        mountMap();
      }
    }

    // Acordeón de información básica RGPD
    const gdprToggle = footerRoot.querySelector('#gdpr-toggle');
    const gdprPanel = footerRoot.querySelector('#gdpr-panel');
    if (gdprToggle && gdprPanel) {
      gdprToggle.addEventListener('click', () => {
        const expanded = gdprToggle.getAttribute('aria-expanded') === 'true';
        gdprToggle.setAttribute('aria-expanded', String(!expanded));
        gdprPanel.hidden = expanded;
        const plus = gdprToggle.querySelector('.footer-gdpr__plus');
        if (plus) plus.textContent = expanded ? '+' : '−';
      });
    }

    // Validación básica del formulario de newsletter
    const form = footerRoot.querySelector('#newsletter-form');
    const emailInput = footerRoot.querySelector('#newsletter-email');
    const privacyInput = footerRoot.querySelector('#newsletter-privacy');
    const feedback = footerRoot.querySelector('#newsletter-feedback');

    if (form && emailInput && privacyInput && feedback) {
      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const email = emailInput.value.trim();

        if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
          feedback.textContent = 'Por favor, introduce un correo electrónico válido.';
          feedback.className = 'footer-newsletter__feedback is-error';
          emailInput.focus();
          return;
        }

        if (!privacyInput.checked) {
          feedback.textContent = 'Debes aceptar la Política de Privacidad para suscribirte.';
          feedback.className = 'footer-newsletter__feedback is-error';
          privacyInput.focus();
          return;
        }

        const submitBtn = form.querySelector('button[type="submit"]');
        const basePath = document.body.dataset.basePath || '';
        const formData = new FormData(form);
        formData.set('type', 'newsletter');

        if (submitBtn) submitBtn.disabled = true;
        feedback.textContent = 'Enviando...';
        feedback.className = 'footer-newsletter__feedback';

        try {
          const res = await fetch(`${basePath}send-mail.php`, {
            method: 'POST',
            body: formData,
          });
          const data = await res.json();
          if (res.ok && data.success) {
            feedback.textContent = '¡Gracias por suscribirte! Te mantendremos informado.';
            feedback.className = 'footer-newsletter__feedback is-success';
            form.reset();
          } else {
            throw new Error(data.message || 'Error al enviar.');
          }
        } catch (err) {
          feedback.textContent = err.message || 'No se pudo completar la suscripción.';
          feedback.className = 'footer-newsletter__feedback is-error';
        } finally {
          if (submitBtn) submitBtn.disabled = false;
        }
      });
    }
  }

  function prefixRelativePaths(root, basePath) {
    if (!root || !basePath) return;
    const isLangFolder = Boolean(document.body.dataset.lang && document.body.dataset.lang !== 'ES');

    root.querySelectorAll('[href], [src]').forEach((el) => {
      ['href', 'src'].forEach((attr) => {
        const val = el.getAttribute(attr);
        if (
          !val ||
          val.startsWith('http://') ||
          val.startsWith('https://') ||
          val.startsWith('#') ||
          val.startsWith('mailto:') ||
          val.startsWith('tel:') ||
          val.startsWith('data:') ||
          val.startsWith('/') ||
          val.startsWith('../')
        ) {
          return;
        }
        // Dentro de /cat, /en, /fr, /zh, /ru los enlaces de página se quedan en la carpeta de idioma actual
        const langPages = new Set(['./', 'index.html', 'nosotros', 'venda', 'compre', 'alquile', 'contacto']);
        if (isLangFolder && attr === 'href' && (val.endsWith('.html') || langPages.has(val))) {
          return;
        }
        el.setAttribute(attr, `${basePath}${val}`);
      });
    });
  }

  function getEasterDate(year) {
    // Algoritmo de Meeus/Jones/Butcher para domingo de Pascua
    const a = year % 19;
    const b = Math.floor(year / 100);
    const c = year % 100;
    const d = Math.floor(b / 4);
    const e = b % 4;
    const f = Math.floor((b + 8) / 25);
    const g = Math.floor((b - f + 1) / 3);
    const h = (19 * a + b - d - g + 15) % 30;
    const i = Math.floor(c / 4);
    const k = c % 4;
    const l = (32 + 2 * e + 2 * i - h - k) % 7;
    const m = Math.floor((a + 11 * h + 22 * l) / 451);
    const month = Math.floor((h + l - 7 * m + 114) / 31);
    const day = ((h + l - 7 * m + 114) % 31) + 1;
    return new Date(Date.UTC(year, month - 1, day));
  }

  function isSitgesHoliday(year, month, day) {
    const pad = (n) => String(n).padStart(2, '0');
    const mmdd = `${pad(month)}-${pad(day)}`;
    // Festivos fijos nacionales, Cataluña y Sitges (Sant Bartomeu 24/08, Santa Tecla 23/09)
    const fixedHolidays = new Set([
      '01-01', // Año Nuevo
      '01-06', // Reyes
      '05-01', // Día del Trabajo
      '06-24', // Sant Joan
      '08-15', // Asunción
      '08-24', // Festa Major Sitges (Sant Bartomeu)
      '09-11', // Diada de Catalunya
      '09-23', // Santa Tecla Sitges
      '10-12', // Fiesta Nacional
      '11-01', // Todos los Santos
      '12-06', // Día de la Constitución
      '12-08', // Inmaculada Concepción
      '12-25', // Navidad
      '12-26', // Sant Esteve
    ]);
    if (fixedHolidays.has(mmdd)) return true;

    // Festivos móviles de Semana Santa: Viernes Santo (-2) y Lunes de Pascua (+1)
    const easter = getEasterDate(year);
    const goodFriday = new Date(easter.getTime() - 2 * 86400000);
    const easterMonday = new Date(easter.getTime() + 1 * 86400000);
    const movable = [goodFriday, easterMonday].map(
      (dt) => `${pad(dt.getUTCMonth() + 1)}-${pad(dt.getUTCDate())}`
    );
    return movable.includes(mmdd);
  }

  function isOfficeOpenNow() {
    const now = new Date();
    const parts = new Intl.DateTimeFormat('en-GB', {
      timeZone: 'Europe/Madrid',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      weekday: 'short',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).formatToParts(now);

    const map = {};
    parts.forEach((p) => {
      if (p.type !== 'literal') map[p.type] = p.value;
    });

    const year = parseInt(map.year, 10);
    const month = parseInt(map.month, 10);
    const day = parseInt(map.day, 10);
    const hour = parseInt(map.hour, 10) % 24;
    const minute = parseInt(map.minute, 10);
    const weekday = map.weekday; // Mon, Tue, Wed, Thu, Fri, Sat, Sun
    const minutes = hour * 60 + minute;

    if (weekday === 'Sun') return false;
    if (isSitgesHoliday(year, month, day)) return false;

    if (weekday === 'Sat') {
      // Sábados: 10:00–14:00
      return minutes >= 600 && minutes < 840;
    }

    // Lunes a Viernes (incluidos martes no festivos): 10:00–14:00 y 16:00–20:00
    return (minutes >= 600 && minutes < 840) || (minutes >= 960 && minutes < 1200);
  }

  function initFloatingPhoneWidget(basePath) {
    if (document.getElementById('floating-phone-btn')) return;

    const btn = document.createElement('a');
    btn.id = 'floating-phone-btn';
    btn.className = 'floating-phone-btn';
    btn.href = 'tel:+34938943247';
    btn.setAttribute('aria-label', 'Llamar a Fincas Maricel: +34 938 94 32 47');
    btn.innerHTML = `
      <span class="floating-phone-btn__icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path>
        </svg>
      </span>
      <span class="floating-phone-btn__text">
        <span class="floating-phone-btn__status"><span class="floating-phone-btn__dot"></span><span class="floating-phone-btn__status-label"></span></span>
        <span class="floating-phone-btn__number">+34 938 94 32 47</span>
      </span>
    `;

    const modal = document.createElement('div');
    modal.id = 'callback-modal';
    modal.className = 'modal-backdrop callback-modal';
    modal.hidden = true;
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.setAttribute('aria-labelledby', 'callback-modal-title');
    modal.innerHTML = `
      <div class="modal-dialog callback-modal__dialog">
        <button type="button" class="modal-close" id="callback-modal-close" aria-label="Cerrar ventana">&times;</button>
        <div class="callback-modal__badge">Oficina cerrada en este momento</div>
        <h2 class="modal-title" id="callback-modal-title">Déjanos tu teléfono y te llamamos</h2>
        <p class="modal-subtitle">
          Nuestro horario de atención en Sitges es de <strong>lunes a viernes de 10:00 a 14:00 y de 16:00 a 20:00</strong>, y <strong>sábados de 10:00 a 14:00</strong> (excepto festivos). Déjanos tus datos y un asesor te llamará en cuanto abramos.
        </p>
        <form class="modal-form" id="callback-form" novalidate>
          <input type="text" name="website_hp" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px;" aria-hidden="true" />
          <label for="cb-name" class="sr-only">Nombre</label>
          <input type="text" id="cb-name" name="name" placeholder="Tu nombre *" required autocomplete="name" />

          <label for="cb-phone" class="sr-only">Teléfono</label>
          <input type="tel" id="cb-phone" name="phone" placeholder="Tu teléfono *" required autocomplete="tel" />

          <label for="cb-topic" class="sr-only">Motivo de la llamada</label>
          <select id="cb-topic" name="topic" required>
            <option value="" disabled selected>Motivo de la llamada *</option>
            <option value="Venta">Venta</option>
            <option value="Alquiler">Alquiler</option>
            <option value="Compra">Compra</option>
            <option value="Otros">Otros</option>
          </select>

          <label class="modal-form__consent">
            <input type="checkbox" id="cb-privacy" required />
            <span>He leído y acepto la <a href="/pages/legal/politica-de-privacidad/">Política de Privacidad</a>.</span>
          </label>

          <button type="submit" class="modal-form__submit">Solicitar llamada</button>
          <p class="modal-form__feedback" id="cb-feedback" role="status" aria-live="polite"></p>
        </form>
        <p class="callback-modal__direct">
          Teléfono fijo de oficina: <a href="tel:+34938943247">+34 938 94 32 47</a>
        </p>
      </div>
    `;

    document.body.appendChild(btn);
    document.body.appendChild(modal);

    const statusLabel = btn.querySelector('.floating-phone-btn__status-label');
    const syncStatus = () => {
      const open = isOfficeOpenNow();
      btn.classList.toggle('is-open', open);
      btn.classList.toggle('is-closed', !open);
      if (statusLabel) {
        statusLabel.textContent = open ? 'Abierto ahora' : 'Te llamamos';
      }
      btn.title = open
        ? 'Llamar ahora al +34 938 94 32 47'
        : 'Oficina cerrada — Haz clic para que te llamemos';
    };

    syncStatus();
    setInterval(syncStatus, 60000);

    const closeBtn = modal.querySelector('#callback-modal-close');
    const form = modal.querySelector('#callback-form');
    const feedback = modal.querySelector('#cb-feedback');

    const openModal = () => {
      modal.hidden = false;
      document.body.style.overflow = 'hidden';
      const firstInput = modal.querySelector('#cb-name');
      if (firstInput) firstInput.focus();
    };

    const closeModal = () => {
      modal.hidden = true;
      document.body.style.overflow = '';
      btn.focus();
    };

    btn.addEventListener('click', (event) => {
      if (!isOfficeOpenNow()) {
        event.preventDefault();
        openModal();
      }
    });

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', (event) => {
      if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && !modal.hidden) closeModal();
    });

    if (form && feedback) {
      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const name = modal.querySelector('#cb-name')?.value.trim();
        const phone = modal.querySelector('#cb-phone')?.value.trim();
        const topic = modal.querySelector('#cb-topic')?.value;
        const privacy = modal.querySelector('#cb-privacy')?.checked;

        if (!name || !phone || !topic) {
          feedback.textContent = 'Por favor, completa nombre, teléfono y motivo de llamada.';
          feedback.className = 'modal-form__feedback is-error';
          return;
        }
        if (!privacy) {
          feedback.textContent = 'Debes aceptar la Política de Privacidad.';
          feedback.className = 'modal-form__feedback is-error';
          return;
        }

        const submitBtn = form.querySelector('button[type="submit"]');
        const formData = new FormData(form);
        formData.set('type', 'llamada');

        if (submitBtn) submitBtn.disabled = true;
        feedback.textContent = 'Enviando solicitud...';
        feedback.className = 'modal-form__feedback';

        try {
          const res = await fetch(`${basePath}send-mail.php`, { method: 'POST', body: formData });
          const data = await res.json();
          if (res.ok && data.success) {
            window.location.href = '/pages/gracias/';
            return;
          }
          throw new Error(data.message || 'No se pudo registrar tu solicitud.');
        } catch (err) {
          feedback.textContent = err.message || 'Error al enviar la solicitud.';
          feedback.className = 'modal-form__feedback is-error';
        } finally {
          if (submitBtn) submitBtn.disabled = false;
        }
      });
    }
  }

  async function bootComponents() {
    const basePath = document.body.dataset.basePath || '';
    const [headerRoot, footerRoot] = await Promise.all([
      loadComponent('header-placeholder', `${basePath}components/header.html`),
      loadComponent('footer-placeholder', `${basePath}components/footer.html`),
    ]);

    prefixRelativePaths(headerRoot, basePath);
    prefixRelativePaths(footerRoot, basePath);

    initHeader(headerRoot);
    initFooter(footerRoot);
    initFloatingPhoneWidget(basePath);
    document.dispatchEvent(new CustomEvent('components:loaded'));
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootComponents);
  } else {
    bootComponents();
  }
})();

