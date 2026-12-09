<?php
/**
 * Sincronizador XML de Inmoweb en PHP para Hosting (Cron cada 5 o 10 minutos)
 * Fincas Maricel · https://www.fincasmaricel.com
 *
 * Qué hace automáticamente en cada ejecución:
 *  1. Descarga el feed XML de Inmoweb (sin descargar imágenes; usa enlaces directos).
 *  2. Comprueba hash MD5: si el XML no cambió respecto a hace 5 min, termina en <0.5s sin tocar disco.
 *  3. Actualiza de forma atómica:
 *     - data/properties.json  (catálogo completo)
 *     - data/featured.json    (12 destacados ultraligeros para el Inicio)
 *     - propiedades/*.html    (crea/actualiza fichas con SEO JSON-LD, 6 idiomas, lightbox y send-mail.php)
 *     - Borra fichas HTML de inmuebles que ya no estén en el XML
 *     - Actualiza sitemap.xml
 *
 * Ejemplo de Cron Job en Dinahosting / cPanel (cada 15 minutos):
 *   php /home/fincasmaricel/www/sync-inmoweb.php
 *
 * Ejecución manual por navegador (opcional):
 *   https://www.fincasmaricel.com/sync-inmoweb.php?token=FM_SYNC_2026_CAMBIAR&force=1
 */

@set_time_limit(180);
@ini_set('memory_limit', '256M');

// ============================================================================
// CONFIGURACIÓN
// ============================================================================
define('INMOWEB_FEED_URL', 'https://feed.inmoweb.es/?key=6037F691FBEBDCFBE371679D7EC26864B3E625FC');
define('SITE_URL', 'https://www.fincasmaricel.com');
define('SYNC_SECRET_TOKEN', 'FM_SYNC_2026_CAMBIAR'); // Cámbialo si vas a usarlo por URL

$isCli = (PHP_SAPI === 'cli');
$force = false;

if ($isCli) {
    $force = in_array('--force', $argv ?? [], true);
} else {
    header('Content-Type: text/plain; charset=UTF-8');
    $token = $_GET['token'] ?? '';
    if (!hash_equals(SYNC_SECRET_TOKEN, (string) $token)) {
        http_response_code(403);
        echo "Acceso denegado.\n";
        exit;
    }
    $force = !empty($_GET['force']);
}

$publicDir = __DIR__;
$dataDir   = $publicDir . '/data';
$pagesDir  = $publicDir . '/propiedades';

if (!is_dir($dataDir))  mkdir($dataDir, 0755, true);
if (!is_dir($pagesDir)) mkdir($pagesDir, 0755, true);

// Bloqueo para evitar ejecuciones solapadas en crons de 5 minutos
$lockHandle = fopen($dataDir . '/.sync.lock', 'c');
if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo "[sync-inmoweb] Ya hay una sincronización en curso. Saliendo.\n";
    exit(0);
}

// ============================================================================
// FUNCIONES AUXILIARES
// ============================================================================

function fm_log($msg) {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
}

function fm_esc($str) {
    return htmlspecialchars((string) $str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fm_clean_text($str, $preserveNewlines = false) {
    $text = (string) $str;
    // Decodificar entidades HTML dobles o simples (ej. &Ccedil;, &Aacute;, &Oacute;, &acute;)
    for ($i = 0; $i < 2; $i++) {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $text) break;
        $text = $decoded;
    }
    // Inmoweb usa &acute; (´) como apóstrofe en catalán (ej. CA L´ANTONIET, PLANS D´AIGUADOLÇ)
    $text = str_replace(["\xC2\xB4", "\xC2\xA0"], ["'", ' '], $text);
    if ($preserveNewlines) {
        $text = preg_replace('/[ \t]+/', ' ', $text);
    } else {
        $text = preg_replace('/\s+/', ' ', $text);
    }
    return trim($text);
}

function fm_slugify($str) {
    $str = (string) $str;
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str);
        if ($converted !== false) $str = $converted;
    }
    $str = strtolower($str);
    $str = preg_replace('/[^a-z0-9]+/', '-', $str);
    $str = trim($str, '-');
    return substr($str, 0, 72);
}

function fm_num($val) {
    $clean = preg_replace('/[^\d.,-]/', '', (string) $val);
    $clean = str_replace(',', '.', $clean);
    return is_numeric($clean) ? (float) $clean : 0.0;
}

function fm_format_price($price, $opKey) {
    if ($price <= 0) return 'Consultar';
    $formatted = number_format((float) round($price), 0, ',', '.');
    return $opKey === 'alquiler' ? ($formatted . ' €/mes') : ($formatted . ' €');
}

function fm_parse_es_date($dateStr) {
    if (preg_match('/(\d{2})\/(\d{2})\/(\d{4})(?:\s+(\d{2}):(\d{2}))?/', (string) $dateStr, $m)) {
        $hh = $m[4] ?? '00';
        $mm = $m[5] ?? '00';
        return strtotime("{$m[3]}-{$m[2]}-{$m[1]} {$hh}:{$mm}:00") ?: 0;
    }
    return strtotime((string) $dateStr) ?: 0;
}

function fm_fetch_xml($url) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING       => '',
            CURLOPT_TIMEOUT        => 35,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT      => 'FincasMaricel-InmowebSync-PHP/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code >= 400) {
            throw new RuntimeException("Error cURL ($code): $err");
        }
        return $body;
    }

    $ctx = stream_context_create([
        'http' => ['timeout' => 35, 'header' => "User-Agent: FincasMaricel-InmowebSync-PHP/1.0\r\n"]
    ]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        throw new RuntimeException('No se pudo descargar el feed XML.');
    }
    return $body;
}

function fm_get_car(SimpleXMLElement $prop, $id) {
    if (!isset($prop->caracteristicas->caracteristica)) return '';
    foreach ($prop->caracteristicas->caracteristica as $car) {
        if ((string) $car['id'] === $id) {
            return trim((string) $car);
        }
    }
    return '';
}

function fm_format_desc_paragraphs($text) {
    $text = trim((string) $text);
    if ($text === '') {
        return '<p>Consulte con nuestro equipo para más información sobre este inmueble.</p>';
    }
    $parts = preg_split('/\R{2,}/', $text);
    $html = [];
    foreach ($parts as $p) {
        $html[] = '<p>' . nl2br(fm_esc(trim($p)), true) . '</p>';
    }
    return implode("\n", $html);
}

function fm_write_atomic($path, $content) {
    $tmp = $path . '.tmp';
    file_put_contents($tmp, $content, LOCK_EX);
    rename($tmp, $path);
}

function fm_build_property_html($prop, $prevProp, $nextProp) {
    $images = !empty($prop['images']) ? $prop['images'] : ['../assets/opt/fachada1.webp'];
    $backUrl = $prop['operationKey'] === 'alquiler' ? '../alquile.html' : '../compre.html';
    $navPage = $prop['operationKey'] === 'alquiler' ? 'alquile' : 'compre';
    $beds = (int) $prop['bedrooms'];
    $baths = (int) $prop['bathrooms'];
    $bedsLabel = $beds === 1 ? 'Habitación' : 'Habitaciones';
    $bathsLabel = $baths === 1 ? 'baño' : 'baños';
    $areaText = $prop['area'] ? ($prop['area'] . ' m²') : ($prop['usefulArea'] ? ($prop['usefulArea'] . ' m²') : '—');
    $metaDesc = mb_substr(preg_replace('/\s+/', ' ', trim($prop['description'] ?: ($prop['title'] . ' en ' . ($prop['location']['city'] ?: 'Sitges')))), 0, 155);

    $baseUrl = rtrim(SITE_URL, '/');
    $canonicalUrl = $baseUrl . '/' . $prop['url'];

    $listingSchema = [
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'RealEstateListing',
                'name' => $prop['title'],
                'description' => $metaDesc,
                'url' => $canonicalUrl,
                'image' => array_slice($images, 0, 6),
                'offers' => [
                    '@type' => 'Offer',
                    'price' => $prop['price'] ?: null,
                    'priceCurrency' => 'EUR',
                    'availability' => 'https://schema.org/InStock',
                    'seller' => [
                        '@type' => 'RealEstateAgent',
                        'name' => 'Fincas Maricel',
                        'telephone' => '+34 938 94 32 47',
                        'email' => 'comercial@fincasmaricel.com',
                        'url' => $baseUrl,
                    ],
                ],
                'about' => [
                    '@type' => 'Residence',
                    'name' => $prop['title'],
                    'numberOfRooms' => $beds ?: null,
                    'numberOfBathroomsTotal' => $baths ?: null,
                    'floorSize' => $prop['area'] ? ['@type' => 'QuantitativeValue', 'value' => $prop['area'], 'unitCode' => 'MTK'] : null,
                    'address' => [
                        '@type' => 'PostalAddress',
                        'addressLocality' => $prop['location']['city'] ?: 'Sitges',
                        'addressRegion' => $prop['location']['province'] ?: 'Barcelona',
                        'postalCode' => $prop['location']['postalCode'] ?: '08870',
                        'addressCountry' => $prop['location']['country'] ?: 'ES',
                        'streetAddress' => $prop['location']['zone'] ?: null,
                    ],
                ],
            ],
            [
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Inicio', 'item' => $baseUrl . '/index.html'],
                    [
                        '@type' => 'ListItem',
                        'position' => 2,
                        'name' => $prop['operationKey'] === 'alquiler' ? 'Alquiler' : 'Compra',
                        'item' => $baseUrl . '/' . ($prop['operationKey'] === 'alquiler' ? 'alquile.html' : 'compre.html'),
                    ],
                    ['@type' => 'ListItem', 'position' => 3, 'name' => $prop['title'], 'item' => $canonicalUrl],
                ],
            ],
        ],
    ];

    $essentials = [];
    if ($prop['updatedAt']) $essentials[] = ['single_updated', 'Actualizado', $prop['updatedAt'], null];
    $essentials[] = ['single_type', 'Tipo', $prop['type'], null];
    $essentials[] = ['single_status', 'Estado', $prop['operation'], $prop['operationKey'] === 'alquiler' ? 'single_status_alquiler' : 'single_status_venta'];
    if ($beds) $essentials[] = ['single_bedrooms', 'Dormitorios', (string) $beds, null];
    if ($baths) $essentials[] = ['single_bathrooms', 'Baños', (string) $baths, null];
    if ($prop['area']) $essentials[] = ['single_area', 'Sup. Construida', $prop['area'] . ' m²', null];
    if ($prop['yearBuilt']) $essentials[] = ['single_year_built', 'Año de construcción', $prop['yearBuilt'], null];
    $essentials[] = ['single_reference', 'Referencia', $prop['reference'], null];
    if ($prop['usefulArea']) $essentials[] = ['single_useful_area', 'Sup. Útil', $prop['usefulArea'] . ' m²', null];
    if ($prop['lotSize']) $essentials[] = ['single_lot_size', 'Sup. Parcela', $prop['lotSize'] . ' m²', null];

    $featDefs = [
        ['vistasAlMar', 'feat_sea', 'Vistas al mar'],
        ['piscina', 'feat_pool', 'Piscina'],
        ['terraza', 'feat_terrace', 'Terraza'],
        ['balcon', 'feat_balcony', 'Balcón'],
        ['parking', 'feat_parking', 'Parking'],
        ['ascensor', 'feat_elevator', 'Ascensor'],
    ];
    $featHtml = '';
    foreach ($featDefs as [$fk, $ik, $lbl]) {
        if (!empty($prop['features'][$fk])) {
            $featHtml .= '<li data-i18n="' . $ik . '">' . fm_esc($lbl) . '</li>';
        }
    }

    $essHtml = '';
    foreach ($essentials as [$ik, $lbl, $val, $valIk]) {
        $valAttr = $valIk ? ' data-i18n="' . $valIk . '"' : '';
        $essHtml .= '<div class="single-essentials__item"><span class="single-essentials__label"><span data-i18n="' . $ik . '">' . fm_esc($lbl) . '</span>:</span> <strong class="single-essentials__val"' . $valAttr . '>' . fm_esc($val) . '</strong></div>';
    }

    $prevHtml = $prevProp
        ? '<a href="' . fm_esc($prevProp['slug']) . '.html" class="single-property__pager-link"><span class="single-property__pager-arrow" aria-hidden="true">&lsaquo;</span><span><small data-i18n="single_prev">ANTERIOR</small><strong>' . fm_esc($prevProp['title']) . '</strong></span></a>'
        : '<span></span>';
    $nextHtml = $nextProp
        ? '<a href="' . fm_esc($nextProp['slug']) . '.html" class="single-property__pager-link single-property__pager-link--next"><span><small data-i18n="single_next">SIGUIENTE</small><strong>' . fm_esc($nextProp['title']) . '</strong></span><span class="single-property__pager-arrow" aria-hidden="true">&rsaquo;</span></a>'
        : '';

    $thumbsHtml = '';
    if (count($images) > 1) {
        $thumbsHtml .= '<div class="single-gallery__thumbs" id="sg-thumbs">';
        foreach ($images as $idx => $imgUrl) {
            $act = $idx === 0 ? ' is-active' : '';
            $thumbsHtml .= '<button type="button" class="single-gallery__thumb' . $act . '" data-idx="' . $idx . '" aria-label="Ver foto ' . ($idx + 1) . '"><img src="' . fm_esc($imgUrl) . '" alt="" loading="lazy" decoding="async" onerror="this.onerror=null;this.src=\'../assets/opt/fachada1.webp\';" /></button>';
        }
        $thumbsHtml .= '</div>';
    }

    $navArrows = count($images) > 1
        ? '<button type="button" class="property-gallery__nav property-gallery__nav--prev" id="sg-prev" aria-label="Foto anterior">&#8249;</button><button type="button" class="property-gallery__nav property-gallery__nav--next" id="sg-next" aria-label="Foto siguiente">&#8250;</button>'
        : '';

    $neighborhood = $prop['location']['zone'] ?: ($prop['location']['city'] ?: 'Sitges');
    if ($prop['location']['zone'] && $prop['location']['city']) {
        $neighborhood .= ' · ' . $prop['location']['city'];
    }

    $schemaJson = json_encode($listingSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $imagesJson = json_encode($images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $titleJson  = json_encode($prop['title'], JSON_UNESCAPED_UNICODE);
    $descJson   = json_encode($prop['description'], JSON_UNESCAPED_UNICODE);
    $trJson     = json_encode($prop['translations'], JSON_UNESCAPED_UNICODE);
    $refJson    = json_encode($prop['reference'], JSON_UNESCAPED_UNICODE);
    $backPage   = $prop['operationKey'] === 'alquiler' ? 'alquile.html' : 'compre.html';
    $bedKey     = $beds === 1 ? 'bed_one' : 'bed_many';
    $bathKey    = $baths === 1 ? 'bath_one' : 'bath_many';
    $imgCount   = count($images);
    $descHtml   = fm_format_desc_paragraphs($prop['description']);
    $featListBlock = $featHtml ? '<ul class="property-features__list single-features-list">' . $featHtml . '</ul>' : '';

    return <<<HTML
<!DOCTYPE html>
<html lang="es">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>{$prop['title']} · Ref. {$prop['reference']} · Fincas Maricel</title>
    <meta name="description" content="{$metaDesc}" />
    <meta name="robots" content="index, follow, max-image-preview:large" />
    <link rel="icon" type="image/png" href="../assets/cropped-Icon-Circle-scaled-1.png" />
    <link rel="canonical" href="{$canonicalUrl}" />
    <meta property="og:type" content="website" />
    <meta property="og:site_name" content="Fincas Maricel" />
    <meta property="og:url" content="{$canonicalUrl}" />
    <meta property="og:title" content="{$prop['title']} · {$prop['priceFormatted']}" />
    <meta property="og:description" content="{$metaDesc}" />
    <meta property="og:image" content="{$images[0]}" />
    <meta name="twitter:card" content="summary_large_image" />
    <script type="application/ld+json">{$schemaJson}</script>
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@400;500;600&family=Montserrat:wght@300;400;500;600;700&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="../css/styles.css" />
  </head>
  <body data-page="{$navPage}" data-base-path="../">
    <div id="header-placeholder"></div>
    <main id="main-content">
      <section class="page-hero" aria-hidden="true">
        <img src="../assets/opt/hero-secondary.webp" alt="" class="page-hero__bg" fetchpriority="high" />
        <div class="page-hero__overlay"></div>
      </section>
      <article class="single-property">
        <header class="single-property__top">
          <h1 class="single-property__main-title">{$prop['title']}</h1>
          <div class="single-property__pager">{$prevHtml}{$nextHtml}</div>
          <nav class="single-property__breadcrumb" aria-label="Migas de pan">
            <a href="{$backUrl}" class="single-property__back" id="single-back-link">&lsaquo; <span data-i18n="single_back">Regresar a los resultados de la búsqueda</span></a>
            <span class="single-property__crumb-trail"><a href="../index.html" id="single-home-link" data-i18n="nav_home">Inicio</a> &rsaquo; <span id="single-crumb-title">{$prop['title']}</span></span>
          </nav>
        </header>
        <section class="single-gallery" aria-label="Galería de fotos">
          <div class="single-gallery__stage">
            <img src="{$images[0]}" alt="{$prop['title']}" id="single-gallery-main" class="single-gallery__main" onerror="this.onerror=null;this.src='../assets/opt/fachada1.webp';" />
            {$navArrows}
            <span class="single-gallery__badge" id="sg-counter">1 / {$imgCount}</span>
          </div>
          {$thumbsHtml}
        </section>
        <section class="single-summary">
          <p class="single-summary__type">{$prop['type']}</p>
          <div class="single-summary__row">
            <h2 class="single-summary__title">{$prop['title']}</h2>
            <p class="single-summary__price">{$prop['priceFormatted']}</p>
          </div>
          <div class="single-summary__specs">
            <span><strong>{$beds}</strong> <span data-i18n="{$bedKey}">{$bedsLabel}</span></span>
            <span><strong>{$baths}</strong> <span data-i18n="{$bathKey}">{$bathsLabel}</span></span>
            <span><strong>{$areaText}</strong></span>
          </div>
        </section>
        <section class="single-block">
          <h3 class="single-block__heading" data-i18n="single_essentials">Lo esencial</h3>
          <div class="single-essentials">{$essHtml}</div>
          {$featListBlock}
        </section>
        <section class="single-block">
          <h3 class="single-block__heading" data-i18n="single_description">Descripción</h3>
          <div class="single-description is-collapsed" id="single-description">{$descHtml}</div>
          <button type="button" class="single-description__toggle" id="single-description-toggle" aria-expanded="false"><span data-i18n="single_show_more">Mostrar toda la descripción</span> &#8964;</button>
        </section>
        <section class="single-block">
          <h3 class="single-block__heading" data-i18n="single_location">Ubicación</h3>
          <div class="single-location">
            <p class="single-location__label" data-i18n="single_neighborhoods">Barrios</p>
            <p class="single-location__value">{$neighborhood}</p>
          </div>
        </section>
        <section class="single-inquiry">
          <div class="single-inquiry__card">
            <h3 class="single-inquiry__title" data-i18n="single_inquiry_title">Consúltenos sobre esta propiedad:</h3>
            <form class="single-inquiry__form" id="single-inquiry-form" novalidate>
              <input type="text" name="website_hp" tabindex="-1" autocomplete="off" style="display:none" aria-hidden="true" />
              <input type="hidden" name="type" value="propiedad" />
              <input type="hidden" name="reference" value="{$prop['reference']}" />
              <input type="hidden" name="property_title" value="{$prop['title']}" />
              <label for="sq-name" data-i18n="single_form_name">Nombre*</label>
              <input type="text" id="sq-name" name="name" required />
              <label for="sq-email" data-i18n="single_form_email">Correo electrónico*</label>
              <input type="email" id="sq-email" name="email" required />
              <label for="sq-phone" data-i18n="single_form_phone">Teléfono</label>
              <input type="tel" id="sq-phone" name="phone" />
              <label for="sq-message" data-i18n="single_form_message">Mensaje*</label>
              <textarea id="sq-message" name="message" rows="4" required>Hola, quisiera más información sobre esta propiedad (Ref. {$prop['reference']}).</textarea>
              <label class="single-inquiry__consent"><input type="checkbox" id="sq-privacy" required /><span><span data-i18n="single_form_consent_prefix">Estoy de acuerdo con las</span> <a href="../contacto.html#privacidad" data-i18n="single_form_consent_link">condiciones de uso y la política de privacidad</a></span></label>
              <button type="submit" class="single-inquiry__submit" data-i18n="single_submit">SOLICITAR INFORMACIÓN</button>
              <p class="single-inquiry__feedback" id="sq-feedback" role="status" aria-live="polite"></p>
            </form>
          </div>
        </section>
      </article>
    </main>
    <div class="gallery-lightbox" id="gallery-lightbox" role="dialog" aria-modal="true" aria-label="Visor de imágenes" hidden>
      <button type="button" class="gallery-lightbox__close" id="lb-close" aria-label="Cerrar visor">&times;</button>
      <button type="button" class="gallery-lightbox__nav gallery-lightbox__nav--prev" id="lb-prev" aria-label="Foto anterior">&#8249;</button>
      <img src="" alt="{$prop['title']}" class="gallery-lightbox__img" id="lb-img" />
      <button type="button" class="gallery-lightbox__nav gallery-lightbox__nav--next" id="lb-next" aria-label="Foto siguiente">&#8250;</button>
      <span class="gallery-lightbox__counter" id="lb-counter"></span>
    </div>
    <div id="footer-placeholder"></div>
    <button type="button" class="scroll-top-btn" id="scroll-top-btn" aria-label="Volver arriba"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M12 18V6M6 12l6-6 6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg></button>
    <script src="../js/i18n.js"></script>
    <script src="../js/components.js"></script>
    <script src="../js/main.js"></script>
    <script>
      (function () {
        const images = {$imagesJson};
        const propertyData = { title: {$titleJson}, description: {$descJson}, translations: {$trJson} };
        let current = 0;
        const mainImg = document.getElementById('single-gallery-main');
        const counter = document.getElementById('sg-counter');
        const thumbs = document.querySelectorAll('.single-gallery__thumb');
        const lightbox = document.getElementById('gallery-lightbox');
        const lbImg = document.getElementById('lb-img');
        const lbCounter = document.getElementById('lb-counter');
        function show(idx) {
          current = (idx + images.length) % images.length;
          if (mainImg) mainImg.src = images[current];
          if (counter) counter.textContent = (current + 1) + ' / ' + images.length;
          thumbs.forEach((t, i) => t.classList.toggle('is-active', i === current));
          if (lightbox && !lightbox.hidden && lbImg) { lbImg.src = images[current]; if (lbCounter) lbCounter.textContent = (current + 1) + ' / ' + images.length; }
        }
        function openLightbox(idx) {
          if (!lightbox || !lbImg) return;
          if (typeof idx === 'number') current = (idx + images.length) % images.length;
          lbImg.src = images[current]; if (lbCounter) lbCounter.textContent = (current + 1) + ' / ' + images.length;
          lightbox.hidden = false; document.body.style.overflow = 'hidden';
        }
        function closeLightbox() { if (!lightbox) return; lightbox.hidden = true; document.body.style.overflow = ''; }
        mainImg?.addEventListener('click', () => openLightbox(current));
        document.getElementById('sg-prev')?.addEventListener('click', () => show(current - 1));
        document.getElementById('sg-next')?.addEventListener('click', () => show(current + 1));
        thumbs.forEach((t) => t.addEventListener('click', () => show(Number(t.dataset.idx || 0))));
        document.getElementById('lb-prev')?.addEventListener('click', (e) => { e.stopPropagation(); show(current - 1); });
        document.getElementById('lb-next')?.addEventListener('click', (e) => { e.stopPropagation(); show(current + 1); });
        document.getElementById('lb-close')?.addEventListener('click', closeLightbox);
        lightbox?.addEventListener('click', (e) => { if (e.target === lightbox) closeLightbox(); });
        document.addEventListener('keydown', (e) => { if (!lightbox || lightbox.hidden) return; if (e.key === 'Escape') closeLightbox(); else if (e.key === 'ArrowLeft') show(current - 1); else if (e.key === 'ArrowRight') show(current + 1); });
        let touchStartX = 0;
        lightbox?.addEventListener('touchstart', (e) => { touchStartX = e.changedTouches[0].clientX; }, { passive: true });
        lightbox?.addEventListener('touchend', (e) => { const dx = e.changedTouches[0].clientX - touchStartX; if (Math.abs(dx) > 45) show(dx < 0 ? current + 1 : current - 1); }, { passive: true });
        function applyPropertyLanguage() {
          if (!window.FincasI18n) return;
          window.FincasI18n.applyDomTranslations(document);
          const localized = window.FincasI18n.getPropertyText(propertyData);
          const h1 = document.querySelector('.single-property__main-title');
          const h2 = document.querySelector('.single-summary__title');
          const crumbTitle = document.getElementById('single-crumb-title');
          const descBox = document.getElementById('single-description');
          const msgArea = document.getElementById('sq-message');
          const backLink = document.getElementById('single-back-link');
          const homeLink = document.getElementById('single-home-link');
          if (h1 && localized.title) h1.textContent = localized.title;
          if (h2 && localized.title) h2.textContent = localized.title;
          if (crumbTitle && localized.title) crumbTitle.textContent = localized.title;
          if (descBox && localized.description) {
            descBox.innerHTML = localized.description.split(/\\n{2,}/).map((p) => { const el = document.createElement('p'); el.textContent = p; return el.outerHTML; }).join('');
          }
          if (msgArea && !msgArea.dataset.userEdited) { msgArea.value = window.FincasI18n.t('single_form_default_msg').replace('{ref}', {$refJson}); }
          const folder = window.FincasI18n.getFolderForLang(window.FincasI18n.getLang());
          const prefix = folder ? '../' + folder + '/' : '../';
          if (backLink) backLink.setAttribute('href', prefix + '{$backPage}');
          if (homeLink) homeLink.setAttribute('href', prefix + 'index.html');
        }
        document.getElementById('sq-message')?.addEventListener('input', (e) => { e.target.dataset.userEdited = '1'; });
        document.addEventListener('language:changed', applyPropertyLanguage);
        applyPropertyLanguage();
        const desc = document.getElementById('single-description');
        const descBtn = document.getElementById('single-description-toggle');
        if (desc && descBtn) {
          descBtn.addEventListener('click', () => {
            const expanded = descBtn.getAttribute('aria-expanded') === 'true';
            descBtn.setAttribute('aria-expanded', String(!expanded));
            desc.classList.toggle('is-collapsed', expanded);
            const moreTxt = window.FincasI18n ? window.FincasI18n.t('single_show_more') : 'Mostrar toda la descripción';
            const lessTxt = window.FincasI18n ? window.FincasI18n.t('single_show_less') : 'Mostrar menos';
            descBtn.innerHTML = expanded ? moreTxt + ' &#8964;' : lessTxt + ' &#8963;';
          });
        }
        const form = document.getElementById('single-inquiry-form');
        const fb = document.getElementById('sq-feedback');
        if (form && fb) {
          form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const name = document.getElementById('sq-name')?.value.trim();
            const email = document.getElementById('sq-email')?.value.trim();
            const msg = document.getElementById('sq-message')?.value.trim();
            const priv = document.getElementById('sq-privacy')?.checked;
            if (!name || !email || !msg || !priv) { fb.textContent = 'Por favor, completa los campos obligatorios y acepta la privacidad.'; fb.className = 'single-inquiry__feedback is-error'; return; }
            const submitBtn = form.querySelector('button[type="submit"]');
            if (submitBtn) submitBtn.disabled = true;
            fb.textContent = 'Enviando...'; fb.className = 'single-inquiry__feedback';
            try {
              const res = await fetch('../send-mail.php', { method: 'POST', body: new FormData(form) });
              const data = await res.json();
              if (res.ok && data.success) { window.location.href = '/pages/gracias/'; return; }
              else { throw new Error(data.message || 'No se pudo enviar la solicitud.'); }
            } catch (err) { fb.textContent = err.message || 'Error al enviar la solicitud.'; fb.className = 'single-inquiry__feedback is-error'; }
            finally { if (submitBtn) submitBtn.disabled = false; }
          });
        }
      })();
    </script>
  </body>
</html>
HTML;
}

// ============================================================================
// EJECUCIÓN PRINCIPAL
// ============================================================================

try {
    $xmlBody = fm_fetch_xml(INMOWEB_FEED_URL);
    $hashFile = $dataDir . '/.last-xml.md5';
    $newHash  = md5($xmlBody);
    $oldHash  = is_file($hashFile) ? trim((string) file_get_contents($hashFile)) : '';

    if (!$force && $oldHash !== '' && hash_equals($oldHash, $newHash) && is_file($dataDir . '/properties.json')) {
        fm_write_atomic($dataDir . '/sync-status.json', json_encode([
            'lastRun' => gmdate('c'),
            'status'  => 'unchanged',
            'message' => 'Sin cambios en el XML de Inmoweb.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fm_log('Sin cambios en el XML de Inmoweb. Omitiendo escritura.');
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        exit(0);
    }

    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($xmlBody);
    if (!$xml || !isset($xml->propiedad)) {
        throw new RuntimeException('XML inválido o sin nodos <propiedad>.');
    }

    $properties = [];
    foreach ($xml->propiedad as $p) {
        $reference = trim((string) $p->referencia);
        $id = trim((string) $p['id']) ?: $reference;
        if ($id === '') continue;

        $updatedAt = fm_clean_text($p->fecha_modificacion);
        $operation = fm_clean_text($p->operacion) ?: 'Venta';
        $opLower   = mb_strtolower($operation);
        $opKey     = (strpos($opLower, 'alquil') !== false || strpos($opLower, 'rent') !== false || strpos($opLower, 'traspaso') !== false) ? 'alquiler' : 'venta';
        $type      = fm_clean_text($p->familia) ?: 'Inmueble';

        $price     = fm_num($p->precio);
        $bedrooms  = (int) round(fm_num($p->dormitorios));
        $bathrooms = (int) round(fm_num($p->banos));

        $area       = (int) round(fm_num($p->superficies->construida ?? 0));
        $usefulArea = (int) round(fm_num($p->superficies->habitable ?? 0));
        $lotSize    = (int) round(fm_num($p->superficies->parcela ?? 0));

        $zone       = fm_clean_text($p->localizacion->zona ?? '');
        $city       = fm_clean_text($p->localizacion->poblacion ?? '');
        $postalCode = fm_clean_text($p->localizacion->cp ?? '');
        $province   = fm_clean_text($p->localizacion->provincia ?? '');
        $country    = fm_clean_text($p->localizacion->pais ?? '');
        $address    = implode(', ', array_filter([$zone, $city, $postalCode, $province, $country]));

        $translations = [];
        if (isset($p->descripciones->descripcion)) {
            foreach ($p->descripciones->descripcion as $d) {
                $lang = strtolower(trim((string) $d['idioma'] ?: 'es'));
                $translations[$lang] = [
                    'title'       => fm_clean_text($d->titulo),
                    'description' => fm_clean_text($d->descripcion, true),
                ];
            }
        }
        $primary = $translations['es'] ?? (reset($translations) ?: ['title' => '', 'description' => '']);
        $title   = $primary['title'] ?: ($type . ($zone ? " en $zone" : '')) ?: $reference;
        $desc    = $primary['description'] ?? '';

        $vistasTxt   = mb_strtolower(fm_get_car($p, 'vistas'));
        $vistasAlMar = fm_get_car($p, 'primera_linea') === '1' || strpos($vistasTxt, 'mar') !== false;
        $features = [
            'parking'     => fm_get_car($p, 'parking') === '1',
            'ascensor'    => fm_get_car($p, 'ascensor') === '1',
            'piscina'     => fm_get_car($p, 'piscina') === '1',
            'balcon'      => fm_get_car($p, 'balcon') === '1',
            'terraza'     => fm_get_car($p, 'terraza') === '1',
            'vistasAlMar' => $vistasAlMar,
        ];

        $tags = [];
        if (isset($p->etiquetas->etiqueta)) {
            foreach ($p->etiquetas->etiqueta as $tag) {
                $t = trim((string) $tag);
                if ($t !== '') $tags[] = $t;
            }
        }
        $lowerTags = array_map('mb_strtolower', $tags);
        $featured  = in_array('disponible', $lowerTags, true) || in_array('oferta', $lowerTags, true);

        $principal = [];
        $secondary = [];
        if (isset($p->imagenes->imagen)) {
            foreach ($p->imagenes->imagen as $img) {
                $u = trim((string) $img['url']) ?: trim((string) $img);
                if ($u === '') continue;
                if ((string) $img['principal'] === '1') $principal[] = $u;
                else $secondary[] = $u;
            }
        }
        $images = array_values(array_unique(array_merge($principal, $secondary)));

        $refSlug   = fm_slugify($reference ?: $id);
        $titleSlug = substr(fm_slugify($title), 0, 50);
        $slug      = $titleSlug ? ($refSlug . '-' . $titleSlug) : $refSlug;

        $properties[] = [
            'id'             => $id,
            'reference'      => $reference ?: $id,
            'slug'           => $slug,
            'url'            => 'propiedades/' . $slug . '.html',
            'updatedAt'      => $updatedAt,
            'operation'      => $operation,
            'operationKey'   => $opKey,
            'type'           => $type,
            'title'          => $title,
            'description'    => $desc,
            'translations'   => $translations,
            'price'          => $price,
            'priceFormatted' => fm_format_price($price, $opKey),
            'bedrooms'       => $bedrooms,
            'bathrooms'      => $bathrooms,
            'area'           => $area,
            'usefulArea'     => $usefulArea,
            'lotSize'        => $lotSize,
            'yearBuilt'      => fm_get_car($p, 'ano_construccion'),
            'yearRemodeled'  => fm_get_car($p, 'ano_reforma'),
            'location'       => [
                'zone'       => $zone,
                'city'       => $city,
                'postalCode' => $postalCode,
                'province'   => $province,
                'country'    => $country,
                'address'    => $address,
            ],
            'features'       => $features,
            'tags'           => $tags,
            'featured'       => $featured,
            'images'         => $images,
            'image'          => $images[0] ?? '',
        ];
    }

    // Ordenar del más nuevo al más antiguo (ID descendente, luego fecha)
    usort($properties, function ($a, $b) {
        $diff = ((int) $b['id']) <=> ((int) $a['id']);
        if ($diff !== 0) return $diff;
        return fm_parse_es_date($b['updatedAt']) <=> fm_parse_es_date($a['updatedAt']);
    });

    $ventaList    = array_values(array_filter($properties, function ($x) { return $x['operationKey'] === 'venta'; }));
    $alquilerList = array_values(array_filter($properties, function ($x) { return $x['operationKey'] === 'alquiler'; }));
    $featuredList = array_values(array_filter($properties, function ($x) { return !empty($x['featured']); }));

    $payload = [
        'lastSync'   => gmdate('c'),
        'source'     => 'inmoweb-xml-php',
        'total'      => count($properties),
        'counts'     => [
            'venta'    => count($ventaList),
            'alquiler' => count($alquilerList),
            'featured' => count($featuredList),
        ],
        'properties' => $properties,
    ];
    fm_write_atomic($dataDir . '/properties.json', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // featured.json ultraligero para el Inicio
    $pool = !empty($featuredList) ? $featuredList : $properties;
    $slim = [];
    foreach (array_slice($pool, 0, 12) as $p) {
        $slimTr = [];
        foreach ($p['translations'] as $lk => $lv) {
            if (!empty($lv['title'])) $slimTr[$lk] = ['title' => $lv['title']];
        }
        $slim[] = [
            'id'             => $p['id'],
            'reference'      => $p['reference'],
            'url'            => $p['url'],
            'type'           => $p['type'],
            'title'          => $p['title'],
            'translations'   => $slimTr,
            'priceFormatted' => $p['priceFormatted'],
            'bedrooms'       => $p['bedrooms'],
            'bathrooms'      => $p['bathrooms'],
            'area'           => $p['area'],
            'usefulArea'     => $p['usefulArea'],
            'location'       => ['zone' => $p['location']['zone'], 'city' => $p['location']['city']],
            'image'          => $p['image'],
            'images'         => array_slice($p['images'], 0, 5),
            'featured'       => $p['featured'],
        ];
    }
    fm_write_atomic($dataDir . '/featured.json', json_encode(['lastSync' => gmdate('c'), 'properties' => $slim], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // Generar/actualizar páginas HTML individuales
    $validFiles = [];
    foreach ([$ventaList, $alquilerList] as $group) {
        $len = count($group);
        for ($i = 0; $i < $len; $i++) {
            $prop = $group[$i];
            $prev = $i > 0 ? $group[$i - 1] : null;
            $next = $i < $len - 1 ? $group[$i + 1] : null;
            $file = $prop['slug'] . '.html';
            $validFiles[$file] = true;
            fm_write_atomic($pagesDir . '/' . $file, fm_build_property_html($prop, $prev, $next));
        }
    }

    // Borrar fichas de propiedades retiradas del XML
    $deleted = 0;
    foreach (glob($pagesDir . '/*.html') ?: [] as $existing) {
        $base = basename($existing);
        if (!isset($validFiles[$base])) {
            @unlink($existing);
            $deleted++;
        }
    }

    // Actualizar sitemap.xml
    $baseUrl = rtrim(SITE_URL, '/');
    $staticPages = ['index.html', 'nosotros.html', 'venda.html', 'compre.html', 'alquile.html', 'contacto.html'];
    $langFolders = ['', 'cat', 'en', 'fr', 'zh', 'ru'];
    $urls = [];
    foreach ($langFolders as $folder) {
        foreach ($staticPages as $sp) {
            $urls[] = '  <url><loc>' . $baseUrl . '/' . ($folder ? $folder . '/' : '') . $sp . '</loc></url>';
        }
    }
    foreach (['pages/legal/aviso-legal/', 'pages/legal/politica-de-privacidad/', 'pages/legal/politica-de-cookies/'] as $lp) {
        $urls[] = '  <url><loc>' . $baseUrl . '/' . $lp . '</loc></url>';
    }
    foreach ($properties as $p) {
        $urls[] = '  <url><loc>' . $baseUrl . '/' . $p['url'] . '</loc></url>';
    }
    $sitemap = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n" . implode("\n", $urls) . "\n</urlset>\n";
    fm_write_atomic($publicDir . '/sitemap.xml', $sitemap);

    fm_write_atomic($hashFile, $newHash);
    fm_write_atomic($dataDir . '/sync-status.json', json_encode([
        'lastRun'  => gmdate('c'),
        'status'   => 'ok',
        'total'    => $payload['total'],
        'venta'    => $payload['counts']['venta'],
        'alquiler' => $payload['counts']['alquiler'],
        'deleted'  => $deleted,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fm_log("Sync completado: {$payload['total']} propiedades ({$payload['counts']['venta']} venta, {$payload['counts']['alquiler']} alquiler), {$deleted} páginas eliminadas.");
} catch (Throwable $e) {
    @fm_write_atomic($dataDir . '/sync-status.json', json_encode([
        'lastRun' => gmdate('c'),
        'status'  => 'error',
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fm_log('ERROR: ' . $e->getMessage());
    if (!$isCli) http_response_code(500);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}

