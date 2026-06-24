<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/community.php';

app_send_security_headers(true);
app_start_session();
// Le pagine includono un token CSRF legato alla sessione: non devono finire
// in cache pubbliche o condivise.
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

$home = null;
$events = array();
$uscite = array();
$sponsors = array();
$eventsUnavailable = false;
$usciteUnavailable = false;
$sponsorsUnavailable = false;
$catalogCollections = array();
$catalogProducts = array();
$catalogUnavailable = false;
$requestPath = parse_url(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? rtrim($requestPath, '/') : '/';
$isCatalogRequest = $requestPath === '/catalogo'
    || (isset($_GET['seo_type']) && $_GET['seo_type'] === 'catalogo_index');
$isRideEmbedRequest = isset($_GET['embed'], $_GET['seo_type'])
    && $_GET['embed'] === '1'
    && $_GET['seo_type'] === 'uscita';
$embeddedRideSlug = $isRideEmbedRequest && isset($_GET['slug']) ? seo_slug($_GET['slug']) : '';

if (!$isRideEmbedRequest) {
    $homeResult = fetchPublicHomePageFromSupabase();
    $home = $homeResult['page'];
    $homeSocialsResult = fetchPublicHomeSocialsFromSupabase();
    if (!empty($homeSocialsResult['socials'])) {
        $home = is_array($home) ? array_merge($home, $homeSocialsResult['socials']) : $homeSocialsResult['socials'];
    }

    if (!$isCatalogRequest) {
        $eventsResult = fetchPublicEventsFromSupabase();
        $events = $eventsResult['events'];
        $eventsUnavailable = !$eventsResult['available'];
    }
}

if (!$isCatalogRequest) {
    $usciteResult = fetchPublicRidesFromSupabase();
    $uscite = $usciteResult['rides'];
    $usciteUnavailable = !$usciteResult['available'];
}

if ($isRideEmbedRequest) {
    foreach ($uscite as &$embeddedRide) {
        if (ride_slug($embeddedRide) !== $embeddedRideSlug) {
            continue;
        }
        $stopsResult = fetchPublicRideStopsFromSupabase(isset($embeddedRide['id']) ? $embeddedRide['id'] : '');
        $embeddedRide['stops'] = $stopsResult['stops'];
        $embeddedRide['stops_available'] = $stopsResult['available'];
        break;
    }
    unset($embeddedRide);
    $reports = array();
} else {
    if (!$isCatalogRequest) {
        $uscite = attach_stops_to_rides($uscite);

        $reportsResult = fetchPublicRideReportsFromSupabase();
        $reports = $reportsResult['reports'];
    } else {
        $reports = array();
    }

    $sponsorsResult = fetchPublicSponsorsFromSupabase();
    $sponsors = $sponsorsResult['sponsors'];
    $sponsorsUnavailable = !$sponsorsResult['available'];

    if ($isCatalogRequest) {
        $catalogResult = fetchPublicCatalogFromSupabase();
        $catalogCollections = $catalogResult['collections'];
        $catalogProducts = $catalogResult['products'];
        $catalogUnavailable = !$catalogResult['available'];
    }
}

function html_escape($s)
{
    return e($s);
}

function starts_with($value, $prefix)
{
    return substr((string) $value, 0, strlen($prefix)) === $prefix;
}

function page_value($page, $key, $fallback = '')
{
    $value = '';
    if (is_array($page) && isset($page[$key])) {
        $value = $page[$key];
    }
    return is_string($value) && trim($value) !== '' ? $value : $fallback;
}

function format_public_date($value)
{
    if (!$value) {
        return '';
    }
    $timestamp = strtotime($value);
    return $timestamp ? date('d/m/Y H:i', $timestamp) : $value;
}

function format_public_time($value)
{
    if (!$value) {
        return '';
    }
    $timestamp = strtotime($value);
    return $timestamp ? date('H:i', $timestamp) : $value;
}

function format_duration($minutes)
{
    $minutes = (int) $minutes;
    if ($minutes <= 0) {
        return '';
    }
    $hours = floor($minutes / 60);
    $mins = $minutes % 60;
    if ($hours > 0 && $mins > 0) {
        return $hours . ' ore ' . $mins . ' min';
    }
    return $hours > 0 ? $hours . ' ore' : $mins . ' min';
}

function route_stops($itinerary)
{
    $text = trim((string) $itinerary);
    if ($text === '') {
        return array();
    }
    $parts = preg_split('/\s*(?:-|>|→|,|\n)\s*/', $text);
    $parts = array_filter(array_map('trim', $parts), function ($part) {
        return $part !== '';
    });
    return array_values($parts);
}

function parseRideStops($itinerary)
{
    if (is_array($itinerary)) {
        return clean_stop_names_from_array(extract_stop_items($itinerary));
    }

    $raw = trim((string) $itinerary);

    if ($raw === '') {
        return array();
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        return clean_stop_names_from_array(extract_stop_items($decoded));
    }

    $parts = preg_split('/\s*(?:\r?\n|→|➜|=>|->|,|;|\|)\s*/', $raw);

    return clean_stop_names_from_array(is_array($parts) ? $parts : array());
}

function extract_stop_items($value)
{
    if (!is_array($value)) {
        return array();
    }

    foreach (array('stops', 'tappe', 'waypoints', 'points', 'items', 'itinerary', 'route') as $key) {
        if (isset($value[$key]) && is_array($value[$key])) {
            return $value[$key];
        }
    }

    return $value;
}

function parseGoogleMapsStops($mapsUrl)
{
    $url = trim((string) $mapsUrl);

    if ($url === '') {
        return array();
    }

    $path = parse_url($url, PHP_URL_PATH);

    if (!is_string($path) || strpos($path, '/dir/') === false) {
        return array();
    }

    $path = preg_replace('#^.*?/dir/#', '', $path);
    $path = preg_replace('#/@.*$#', '', (string) $path);
    $parts = array_filter(explode('/', (string) $path), function ($part) {
        return trim((string) $part) !== '';
    });

    $stops = array();

    foreach ($parts as $part) {
        $name = urldecode(str_replace('+', ' ', (string) $part));
        $name = trim(preg_replace('/\s+/', ' ', $name));

        if ($name === '' || preg_match('/^-?\d+(?:\.\d+)?\s*,\s*-?\d+(?:\.\d+)?$/', $name)) {
            continue;
        }

        if (!in_array($name, $stops, true)) {
            $stops[] = $name;
        }
    }

    return $stops;
}

function clean_stop_names_from_array($items)
{
    $stops = array();

    foreach ($items as $item) {
        $name = '';

        if (is_array($item)) {
            foreach (array('name', 'title', 'label', 'address') as $field) {
                if (!empty($item[$field])) {
                    $name = (string) $item[$field];
                    break;
                }
            }

            if ($name === '') {
                foreach ($item as $nestedValue) {
                    if (is_scalar($nestedValue) && trim((string) $nestedValue) !== '') {
                        $name = (string) $nestedValue;
                        break;
                    }
                }
            }
        } else {
            $name = (string) $item;
        }

        $name = trim(preg_replace('/\s+/', ' ', $name));

        if ($name !== '') {
            $stops[] = $name;
        }
    }

    return $stops;
}

function maps_embed_url($mapsLink, $stops, $fallbackTitle)
{
    $mapsLink = trim((string) $mapsLink);

    if ($stops && count($stops) > 1) {
        $origin = array_shift($stops);
        $destination = array_pop($stops);
        $query = array(
            'output' => 'embed',
            'saddr' => $origin,
            'daddr' => $stops ? implode(' to:', $stops) . ' to:' . $destination : $destination,
        );

        return 'https://maps.google.com/maps?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    $query = $fallbackTitle ?: $mapsLink;
    return 'https://maps.google.com/maps?output=embed&q=' . rawurlencode($query);
}

function fetchPublicHomePageFromSupabase()
{
    $result = fetchSupabaseRows(
        'public_site_pages',
        'title,subtitle,description,followers_count,whatsapp_url,instagram_url,tiktok_url,contact_email,meta_title,meta_description',
        '',
        __DIR__ . '/data/cache/public_home_page_social_supabase.json',
        'refresh_home',
        array(
            'slug' => 'eq.home',
        ),
        true,
        false
    );

    if (!$result['available'] || empty($result['rows'])) {
        $result = fetchSupabaseRows(
            'site_pages',
            'title,subtitle,description,followers_count,whatsapp_url,instagram_url,tiktok_url,contact_email,meta_title,meta_description',
            '',
            __DIR__ . '/data/cache/public_home_page_social_table_supabase.json',
            'refresh_home',
            array(
                'slug' => 'eq.home',
                'public_visible' => 'eq.true',
            ),
            true,
            false
        );
    }

    if (!$result['available']) {
        $result = fetchSupabaseRowsWithFallback(
            'public_site_pages',
            'site_pages',
            'title,subtitle,description,followers_count,whatsapp_url,instagram_url,contact_email,meta_title,meta_description',
            '',
            __DIR__ . '/data/cache/public_home_page_supabase.json',
            'refresh_home',
            array(
                'slug' => 'eq.home',
            ),
            true,
            array(
                'slug' => 'eq.home',
                'public_visible' => 'eq.true',
            )
        );
    }

    $page = isset($result['rows'][0]) && is_array($result['rows'][0])
        ? normalize_public_home_page($result['rows'][0])
        : null;

    return array(
        'available' => $result['available'],
        'page' => $page,
    );
}

function fetchPublicHomeSocialsFromSupabase()
{
    $result = fetchSupabaseRows(
        'public_home_socials',
        'instagram_url,tiktok_url',
        '',
        __DIR__ . '/data/cache/public_home_social_links_v3.json',
        'refresh_home_socials',
        array(
            'slug' => 'eq.home',
        ),
        true,
        false
    );

    if (!$result['available'] || empty($result['rows'])) {
        $result = fetchSupabaseRows(
            'public_site_pages',
            'instagram_url,tiktok_url',
            '',
            __DIR__ . '/data/cache/public_home_social_links_v2.json',
            'refresh_home_socials',
            array(
                'slug' => 'eq.home',
            ),
            true,
            false
        );
    }

    if (!$result['available'] || empty($result['rows'])) {
        $result = fetchSupabaseRows(
            'site_pages',
            'instagram_url,tiktok_url',
            '',
            __DIR__ . '/data/cache/public_home_social_links_table_v2.json',
            'refresh_home_socials',
            array(
                'slug' => 'eq.home',
                'public_visible' => 'eq.true',
            ),
            true,
            false
        );
    }

    $row = isset($result['rows'][0]) && is_array($result['rows'][0])
        ? $result['rows'][0]
        : array();
    $socials = array();

    foreach (array('instagram_url', 'tiktok_url') as $field) {
        $url = isset($row[$field]) ? trim((string) $row[$field]) : '';
        if (is_public_http_url($url)) {
            $socials[$field] = $url;
        }
    }

    return array(
        'available' => $result['available'],
        'socials' => $socials,
    );
}

function fetchPublicEventsFromSupabase()
{
    $result = fetchSupabasePublicRows(
        'public_events',
        'events',
        'id,title,event_date,start_datetime,end_datetime,location,meeting_point,itinerary,description,maps_url,info_url,image_url,organizer_contact,capacity,use_candidature,max_participants,candidature_deadline,visibility',
        'start_datetime.desc',
        __DIR__ . '/data/cache/public_events_supabase_v2.json',
        'refresh_events'
    );

    return array(
        'available' => $result['available'],
        'events' => normalize_public_events($result['rows']),
    );
}

function fetchPublicRidesFromSupabase()
{
    $result = fetchSupabasePublicRows(
        'public_rides',
        'rides',
        'id,title,start_datetime,meeting_point,distance_km,duration_minutes,difficulty,description,itinerary,program_details,program_url,maps_url,image_url,route_url,gpx_url',
        'start_datetime.desc',
        __DIR__ . '/data/cache/public_rides_supabase_v2.json',
        'refresh_rides'
    );

    return array(
        'available' => $result['available'],
        'rides' => normalize_public_rides($result['rows']),
    );
}

function fetchPublicRideReportsFromSupabase()
{
    $result = fetchSupabasePublicRows(
        'public_ride_reports',
        'ride_reports',
        'id,ride_id,title,slug,report_date,description,route_done,km_done,participants_count,impressions,tips,gallery,video_url,instagram_reel_url,image_url',
        'report_date.desc',
        __DIR__ . '/data/cache/public_ride_reports_supabase_v1.json',
        'refresh_reports'
    );

    return array(
        'available' => $result['available'],
        'reports' => normalize_public_reports($result['rows']),
    );
}

function fetchPublicRideStopsFromSupabase($rideId)
{
    $rideId = validate_uuid($rideId);

    if ($rideId === null) {
        return array('available' => true, 'stops' => array());
    }

    $cacheKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', $rideId);
    $result = fetchSupabaseRowsWithFallback(
        'public_itinerary_stops',
        'itinerary_stops',
        'itinerary_id,stop_order,name,address',
        'stop_order.asc',
        __DIR__ . '/data/cache/public_ride_stops_v3_' . $cacheKey . '.json',
        'refresh_ride_stops',
        array('itinerary_id' => 'eq.' . $rideId),
        false
    );

    return array(
        'available' => $result['available'],
        'stops' => normalize_public_itinerary_stops($result['rows']),
    );
}

function fetchSupabasePublicRows($table, $fallbackTable, $select, $order, $cachePath, $refreshParam)
{
    return fetchSupabaseRowsWithFallback(
        $table,
        $fallbackTable,
        $select,
        $order,
        $cachePath,
        $refreshParam,
        array(),
        false,
        array('public_visible' => 'eq.true')
    );
}

function fetchSupabaseRowsWithFallback(
    $table,
    $fallbackTable,
    $select,
    $order,
    $cachePath,
    $refreshParam,
    $filters = array(),
    $includeLimit = true,
    $fallbackFilters = null
) {
    $result = fetchSupabaseRows(
        $table,
        $select,
        $order,
        $cachePath,
        $refreshParam,
        $filters,
        $includeLimit,
        false
    );

    if ($result['available'] || $fallbackTable === '') {
        return $result;
    }

    return fetchSupabaseRows(
        $fallbackTable,
        $select,
        $order,
        $cachePath,
        $refreshParam,
        is_array($fallbackFilters) ? $fallbackFilters : $filters,
        $includeLimit,
        true
    );
}

function fetchSupabaseRows(
    $table,
    $select,
    $order,
    $cachePath,
    $refreshParam,
    $filters = array(),
    $includeLimit = true,
    $logErrors = true
)
{
    $cacheTtl = 5 * 60;
    $now = time();
    $skipCache = false;

    if (!$skipCache && is_file($cachePath) && (filemtime($cachePath) + $cacheTtl) >= $now) {
        $cached = json_decode((string) file_get_contents($cachePath), true);
        if (is_array($cached) && isset($cached['rows']) && is_array($cached['rows'])) {
            return array(
                'available' => !empty($cached['available']),
                'rows' => $cached['rows'],
            );
        }
    }

    $supabaseUrl = supabase_config_value('SUPABASE_URL');
    $anonKey = supabase_config_value('SUPABASE_ANON_KEY');

    if ($supabaseUrl === '' || $anonKey === '' || !function_exists('curl_init')) {
        return array('available' => false, 'rows' => array());
    }

    $allowedTables = array(
        'site_pages',
        'events',
        'rides',
        'ride_reports',
        'itinerary_stops',
        'sponsors',
        'public_site_pages',
        'public_events',
        'public_rides',
        'public_ride_reports',
        'public_itinerary_stops',
        'public_sponsors',
        'public_home_socials',
        'catalog_collections',
        'catalog_products',
    );
    if (!in_array($table, $allowedTables, true) || validate_http_url($supabaseUrl) === null) {
        return array('available' => false, 'rows' => array());
    }

    $endpoint = rtrim($supabaseUrl, '/') . '/rest/v1/' . rawurlencode($table) . '?';
    $query = array();

    foreach ($filters as $field => $value) {
        $query[] = rawurlencode((string) $field) . '=' . rawurlencode((string) $value);
    }

    $query[] = 'select=' . rawurlencode($select);

    if ($order !== '') {
        $query[] = 'order=' . rawurlencode($order);
    }

    if ($includeLimit) {
        $query[] = 'limit=100';
    }
    $endpoint .= implode('&', $query);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => array(
            'apikey: ' . $anonKey,
            'Authorization: Bearer ' . $anonKey,
            'Accept: application/json',
            'Content-Type: application/json',
        ),
    ));

    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($ch);
    curl_close($ch);

    if ($curlError || $httpCode < 200 || $httpCode >= 300 || !is_string($body)) {
        if ($logErrors) {
            log_supabase_public_error($table, $httpCode, $curlError);
        }
        return array('available' => false, 'rows' => array());
    }

    $decoded = json_decode($body, true);

    if (!is_array($decoded)) {
        if ($logErrors) {
            log_supabase_public_error($table, $httpCode, 0);
        }
        return array('available' => false, 'rows' => array());
    }

    $payload = array(
        'available' => true,
        'fetched_at' => $now,
        'rows' => $decoded,
    );

    if (is_dir(dirname($cachePath)) && is_writable(dirname($cachePath))) {
        if (file_put_contents($cachePath, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @chmod($cachePath, 0600);
        }
    }

    return array('available' => true, 'rows' => $decoded);
}

function log_supabase_public_error($table, $httpCode, $curlError)
{
    app_log('warning', 'supabase_public_request_failed', array(
        'table' => (string) $table,
        'http_status' => (int) $httpCode,
        'curl_code' => (int) $curlError,
    ));
}

function normalize_public_home_page($page)
{
    $allowedFields = array(
        'slug',
        'title',
        'subtitle',
        'description',
        'content',
        'followers_count',
        'whatsapp_url',
        'instagram_url',
        'tiktok_url',
        'contact_email',
        'meta_title',
        'meta_description',
    );

    $normalized = array();

    foreach ($allowedFields as $field) {
        $value = isset($page[$field]) ? $page[$field] : '';

        if ($field === 'followers_count') {
            $normalized[$field] = is_numeric($value) ? (int) $value : 0;
            continue;
        }

        $normalized[$field] = is_scalar($value) ? trim((string) $value) : '';
    }

    foreach (array('whatsapp_url', 'instagram_url', 'tiktok_url') as $urlField) {
        if ($normalized[$urlField] !== '' && !filter_var($normalized[$urlField], FILTER_VALIDATE_URL)) {
            $normalized[$urlField] = '';
        }
    }

    if ($normalized['contact_email'] !== '' && !filter_var($normalized['contact_email'], FILTER_VALIDATE_EMAIL)) {
        $normalized['contact_email'] = '';
    }

    return $normalized;
}

function normalize_public_events($events)
{
    $allowedFields = array(
        'id',
        'title',
        'event_date',
        'start_datetime',
        'location',
        'meeting_point',
        'itinerary',
        'description',
        'maps_url',
        'info_url',
        'image_url',
        'organizer_contact',
        'capacity',
        'use_candidature',
        'max_participants',
        'candidature_deadline',
        'visibility',
    );

    $normalized = normalize_public_rows($events, $allowedFields, 'title', array('maps_url', 'info_url', 'image_url'));
    foreach ($normalized as &$event) {
        $event['use_candidature'] = isset($event['use_candidature'])
            && filter_var($event['use_candidature'], FILTER_VALIDATE_BOOLEAN);
        $event['max_participants'] = isset($event['max_participants']) && is_numeric($event['max_participants'])
            ? (int) $event['max_participants']
            : 0;
    }
    unset($event);

    return $normalized;
}

function normalize_public_rides($rides)
{
    $allowedFields = array(
        'id',
        'title',
        'start_datetime',
        'meeting_point',
        'distance_km',
        'duration_minutes',
        'difficulty',
        'description',
        'itinerary',
        'program_details',
        'program_url',
        'maps_url',
        'image_url',
        'route_url',
        'gpx_url',
    );

    return normalize_public_rows($rides, $allowedFields, 'title', array('program_url', 'maps_url', 'image_url', 'route_url', 'gpx_url'));
}

function normalize_public_itinerary_stops($stops)
{
    $allowedFields = array('itinerary_id', 'stop_order', 'name', 'address');

    return normalize_public_rows($stops, $allowedFields, 'name', array());
}

function normalize_public_reports($reports)
{
    $allowedFields = array(
        'id',
        'ride_id',
        'title',
        'slug',
        'report_date',
        'description',
        'route_done',
        'km_done',
        'participants_count',
        'impressions',
        'tips',
        'gallery',
        'video_url',
        'instagram_reel_url',
        'image_url',
    );

    return normalize_public_rows($reports, $allowedFields, 'title', array('video_url', 'instagram_reel_url', 'image_url'));
}

function normalize_public_rows($rows, $allowedFields, $requiredField, $urlFields)
{
    $normalized = array();

    foreach ($rows as $row) {
        $requiredValue = is_array($row) && isset($row[$requiredField]) ? $row[$requiredField] : '';

        if (!is_array($row) || trim((string) $requiredValue) === '') {
            continue;
        }

        $clean = array();
        foreach ($allowedFields as $field) {
            if (isset($row[$field]) && is_array($row[$field])) {
                $clean[$field] = $row[$field];
            } else {
                $clean[$field] = trim((string) (isset($row[$field]) ? $row[$field] : ''));
            }
        }

        foreach ($urlFields as $urlField) {
            if ($clean[$urlField] !== '' && !is_public_http_url($clean[$urlField])) {
                $clean[$urlField] = '';
            }
        }

        $normalized[] = $clean;
    }

    return $normalized;
}

function attach_stops_to_rides($rides)
{
    foreach ($rides as &$ride) {
        $rideId = isset($ride['id']) ? $ride['id'] : '';
        $stopsResult = fetchPublicRideStopsFromSupabase($rideId);
        $ride['stops'] = $stopsResult['stops'];
        $ride['stops_available'] = $stopsResult['available'];
    }
    unset($ride);

    return $rides;
}

function fetchPublicSponsorsFromSupabase()
{
    $publicFields = 'id,name,logo_url,partner_level,public_description,instagram_url,website_url,category,city,authorized_at,featured,display_order,publication_status,discount_active,discount_code,discount_description,discount_type,discount_url,discount_pdf_url,membership_visibility';
    $result = fetchSupabaseRows(
        'sponsors',
        $publicFields,
        'name.asc',
        __DIR__ . '/data/cache/public_published_sponsors_v6_supabase.json',
        'refresh_sponsors',
        array(
            'public_visible' => 'eq.true',
            'authorized' => 'eq.true',
            'publication_status' => 'eq.Pubblicato',
        ),
        false,
        false
    );

    if (!$result['available']) {
        $result = fetchSupabaseRows(
            'sponsors',
            'id,name,logo_url,partner_level,public_description,instagram_url,website_url,category,city,authorized_at,membership_visibility',
            'name.asc',
            __DIR__ . '/data/cache/public_visible_authorized_sponsors_v6_supabase.json',
            'refresh_sponsors',
            array(
                'public_visible' => 'eq.true',
                'authorized' => 'eq.true',
            ),
            false,
            false
        );
    }

    if (!$result['available']) {
        $result = fetchSupabaseRows(
            'sponsors',
            'id,name,logo_url,partner_level,public_description,instagram_url,website_url,category,city,authorized_at,featured,display_order,publication_status',
            'name.asc',
            __DIR__ . '/data/cache/public_visible_authorized_sponsors_basic_supabase.json',
            'refresh_sponsors',
            array(
                'public_visible' => 'eq.true',
                'authorized' => 'eq.true',
            ),
            false,
            true
        );
    }

    return array(
        'available' => $result['available'],
        'sponsors' => normalize_public_sponsors($result['rows']),
    );
}

function fetchPublicCatalogFromSupabase()
{
    $collectionsResult = fetchSupabaseRows(
        'catalog_collections',
        'id,name,slug,short_description,long_description,hero_image_url,sort_order,is_featured',
        'sort_order.asc,name.asc',
        __DIR__ . '/data/cache/public_catalog_collections_supabase.json',
        'refresh_catalog',
        array('is_active' => 'eq.true'),
        false,
        true
    );
    $productsResult = fetchSupabaseRows(
        'catalog_products',
        'id,collection_id,name,slug,short_description,long_description,image_url,external_url,provider,badge,sort_order',
        'sort_order.asc,name.asc',
        __DIR__ . '/data/cache/public_catalog_products_supabase.json',
        'refresh_catalog',
        array('is_active' => 'eq.true'),
        false,
        true
    );

    return array(
        'available' => $collectionsResult['available'] && $productsResult['available'],
        'collections' => normalize_public_catalog_collections($collectionsResult['rows']),
        'products' => normalize_public_catalog_products($productsResult['rows']),
    );
}

function normalize_public_catalog_collections($rows)
{
    $collections = array();

    foreach (is_array($rows) ? $rows : array() as $item) {
        if (!is_array($item) || trim((string) ($item['id'] ?? '')) === '' || trim((string) ($item['name'] ?? '')) === '') {
            continue;
        }

        $imageUrl = trim((string) ($item['hero_image_url'] ?? ''));
        $collections[] = array(
            'id' => trim((string) $item['id']),
            'name' => trim((string) $item['name']),
            'slug' => seo_slug($item['slug'] ?? $item['name']),
            'short_description' => trim((string) ($item['short_description'] ?? '')),
            'long_description' => trim((string) ($item['long_description'] ?? '')),
            'hero_image_url' => is_public_http_url($imageUrl) ? $imageUrl : '',
            'sort_order' => isset($item['sort_order']) && is_numeric($item['sort_order']) ? (int) $item['sort_order'] : 0,
            'is_featured' => !empty($item['is_featured']),
        );
    }

    return $collections;
}

function normalize_public_catalog_products($rows)
{
    $products = array();

    foreach (is_array($rows) ? $rows : array() as $item) {
        if (!is_array($item) || trim((string) ($item['collection_id'] ?? '')) === '' || trim((string) ($item['name'] ?? '')) === '') {
            continue;
        }

        $imageUrl = trim((string) ($item['image_url'] ?? ''));
        $externalUrl = trim((string) ($item['external_url'] ?? ''));
        if (!is_public_http_url($imageUrl) || !is_public_http_url($externalUrl)) {
            continue;
        }

        $products[] = array(
            'id' => trim((string) ($item['id'] ?? '')),
            'collection_id' => trim((string) $item['collection_id']),
            'name' => trim((string) $item['name']),
            'slug' => seo_slug($item['slug'] ?? $item['name']),
            'short_description' => trim((string) ($item['short_description'] ?? '')),
            'long_description' => trim((string) ($item['long_description'] ?? '')),
            'image_url' => $imageUrl,
            'external_url' => $externalUrl,
            'provider' => trim((string) ($item['provider'] ?? '')),
            'badge' => trim((string) ($item['badge'] ?? '')),
            'sort_order' => isset($item['sort_order']) && is_numeric($item['sort_order']) ? (int) $item['sort_order'] : 0,
        );
    }

    return $products;
}

function supabase_config_value($name)
{
    if (defined($name)) {
        return trim((string) constant($name));
    }
    return '';
}

function normalize_public_sponsors($sponsors)
{
    $allowedFields = array(
        'id',
        'name',
        'logo_url',
        'partner_level',
        'public_description',
        'instagram_url',
        'website_url',
        'category',
        'city',
        'authorized_at',
        'publication_status',
        'discount_code',
        'discount_description',
        'discount_type',
        'discount_url',
        'discount_pdf_url',
        'membership_visibility',
    );

    $normalized = array();

    foreach ($sponsors as $sponsor) {
        $name = is_array($sponsor) && isset($sponsor['name']) ? $sponsor['name'] : '';

        if (!is_array($sponsor) || trim((string) $name) === '') {
            continue;
        }

        $row = array();
        foreach ($allowedFields as $field) {
            $row[$field] = trim((string) (isset($sponsor[$field]) ? $sponsor[$field] : ''));
        }

        $row['discount_active'] = isset($sponsor['discount_active'])
            && filter_var($sponsor['discount_active'], FILTER_VALIDATE_BOOLEAN);
        $row['featured'] = isset($sponsor['featured'])
            && filter_var($sponsor['featured'], FILTER_VALIDATE_BOOLEAN);
        $row['display_order'] = isset($sponsor['display_order']) && is_numeric($sponsor['display_order'])
            ? (int) $sponsor['display_order']
            : 2147483647;

        if (!in_array($row['discount_type'], array('online_code', 'offline_code', 'custom'), true)) {
            $row['discount_type'] = '';
        }
        if (!in_array($row['membership_visibility'], array('PUBLIC', 'MEMBER'), true)) {
            $hasConventionData = !empty($row['discount_active'])
                || $row['discount_code'] !== ''
                || $row['discount_description'] !== ''
                || $row['discount_url'] !== ''
                || $row['discount_pdf_url'] !== '';
            $row['membership_visibility'] = $hasConventionData ? 'MEMBER' : 'PUBLIC';
        }

        foreach (array('logo_url', 'instagram_url', 'website_url', 'discount_url', 'discount_pdf_url') as $urlField) {
            if ($row[$urlField] !== '' && !is_public_http_url($row[$urlField])) {
                $row[$urlField] = '';
            }
        }

        $normalized[] = $row;
    }

    return $normalized;
}

function is_public_http_url($url)
{
    $parts = parse_url((string) $url);

    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return false;
    }

    return in_array(strtolower((string) $parts['scheme']), array('http', 'https'), true);
}

function sponsor_initials($name)
{
    $words = preg_split('/\s+/', trim((string) $name));
    $initials = '';
    $count = 0;

    foreach ($words as $word) {
        if ($word === '') {
            continue;
        }

        $initials .= function_exists('mb_substr') ? mb_substr($word, 0, 1, 'UTF-8') : substr($word, 0, 1);
        $count++;

        if ($count >= 2) {
            break;
        }
    }

    $initials = $initials !== '' ? $initials : '6C';

    return function_exists('mb_strtoupper') ? mb_strtoupper($initials, 'UTF-8') : strtoupper($initials);
}

$siteUrl = 'https://6centoteam.it/';
$siteName = '6CENTO TEAM';
$metaTitle = '6CENTOTEAM | Community moto, uscite e mototurismo a Roma e Lazio';
$metaDescription = '6CENTOTEAM è la community motociclistica di Roma e Lazio per uscite moto, itinerari, viaggi, eventi, raduni e mototurismo in gruppo.';
$metaKeywords = 'moto, motociclisti, community moto, gruppo moto, uscite moto, viaggi in moto, eventi moto, raduni moto, mototurismo, itinerari moto, Roma, Lazio, 6CENTOTEAM';
$heroTitle = '6CENTOTEAM, community moto per motociclisti a Roma e nel Lazio';
$heroDescription = 'Uscite moto, itinerari, viaggi in moto, eventi e raduni per chi vive la strada come esperienza di gruppo, rispetto e passione condivisa.';
$logoUrl = $siteUrl . 'assets/logo.jpeg';
$heroImageUrl = $siteUrl . 'assets/hero-moto-community.png';
$instagramUrl = is_array($home) && isset($home['instagram_url'])
    ? trim((string) $home['instagram_url'])
    : '';
$tiktokUrl = is_array($home) && isset($home['tiktok_url'])
    ? trim((string) $home['tiktok_url'])
    : (defined('PUBLIC_TIKTOK_URL') ? PUBLIC_TIKTOK_URL : '');
$instagramUrl = is_public_http_url($instagramUrl) ? $instagramUrl : '';
$tiktokUrl = is_public_http_url($tiktokUrl)
    ? $tiktokUrl
    : (defined('PUBLIC_TIKTOK_URL') && is_public_http_url(PUBLIC_TIKTOK_URL) ? PUBLIC_TIKTOK_URL : '');
$structuredOrganization = array(
    '@context' => 'https://schema.org',
    '@type' => 'Organization',
    'name' => $siteName,
    'url' => $siteUrl,
    'logo' => $logoUrl,
    'description' => $metaDescription,
    'keywords' => $metaKeywords,
    'areaServed' => array(
        array('@type' => 'AdministrativeArea', 'name' => 'Roma'),
        array('@type' => 'AdministrativeArea', 'name' => 'Lazio'),
    ),
    'sameAs' => array_values(array_filter(array(
        $instagramUrl,
        $tiktokUrl,
    ))),
);

function seo_slug($value)
{
    $slug = trim((string) $value);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slug);
        if (is_string($converted) && $converted !== '') {
            $slug = $converted;
        }
    }
    $slug = strtolower((string) $slug);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim((string) $slug, '-');
    return $slug !== '' ? $slug : 'pagina';
}

function seo_excerpt($value, $fallback, $maxLength = 155)
{
    $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)));
    $text = $text !== '' ? $text : $fallback;
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $maxLength) {
        return rtrim(mb_substr($text, 0, $maxLength - 1, 'UTF-8')) . '…';
    }
    if (!function_exists('mb_strlen') && strlen($text) > $maxLength) {
        return rtrim(substr($text, 0, $maxLength - 1)) . '...';
    }
    return $text;
}

function public_url($siteUrl, $path)
{
    return rtrim($siteUrl, '/') . '/' . ltrim($path, '/');
}

function json_ld($schema)
{
    return json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

function render_head($options, $extraHeadCallback = null)
{
    $title = isset($options['title']) ? $options['title'] : '6CENTO TEAM';
    $description = isset($options['description']) ? $options['description'] : '';
    $canonical = isset($options['canonical']) ? $options['canonical'] : '';
    $siteName = isset($options['site_name']) ? $options['site_name'] : '6CENTO TEAM';
    $ogImage = isset($options['image']) ? $options['image'] : '';
    $ogImageAlt = isset($options['image_alt']) ? $options['image_alt'] : $title;
    $stylesheetHref = isset($options['stylesheet']) ? $options['stylesheet'] : '/styles.css';
    if ($stylesheetHref === '/styles.css' && is_file(__DIR__ . '/styles.css')) {
        $stylesheetHref .= '?v=' . filemtime(__DIR__ . '/styles.css');
    }
    $iconHref = isset($options['icon']) ? $options['icon'] : '/assets/logo.jpeg';
    $schemas = isset($options['schemas']) && is_array($options['schemas']) ? $options['schemas'] : array();
    ?><head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($description !== ''): ?><meta name="description" content="<?= e_attr($description) ?>"><?php endif; ?>
    <?php if (!empty($options['keywords'])): ?><meta name="keywords" content="<?= e_attr($options['keywords']) ?>"><?php endif; ?>
    <?php if (!empty($options['theme_color'])): ?><meta name="theme-color" content="<?= e_attr($options['theme_color']) ?>"><?php endif; ?>
    <?php if (!empty($options['robots'])): ?><meta name="robots" content="<?= e_attr($options['robots']) ?>"><?php endif; ?>
    <title><?= html_escape($title) ?></title>
    <?php if ($canonical !== ''): ?><link rel="canonical" href="<?= e_attr($canonical) ?>"><?php endif; ?>
    <meta property="og:type" content="<?= e_attr(isset($options['og_type']) ? $options['og_type'] : 'website') ?>">
    <meta property="og:locale" content="it_IT">
    <meta property="og:site_name" content="<?= e_attr($siteName) ?>">
    <meta property="og:title" content="<?= e_attr($title) ?>">
    <?php if ($description !== ''): ?><meta property="og:description" content="<?= e_attr($description) ?>"><?php endif; ?>
    <?php if ($canonical !== ''): ?><meta property="og:url" content="<?= e_attr($canonical) ?>"><?php endif; ?>
    <?php if ($ogImage !== ''): ?><meta property="og:image" content="<?= e_attr($ogImage) ?>"><?php endif; ?>
    <?php if ($ogImageAlt !== ''): ?><meta property="og:image:alt" content="<?= e_attr($ogImageAlt) ?>"><?php endif; ?>
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= e_attr($title) ?>">
    <?php if ($description !== ''): ?><meta name="twitter:description" content="<?= e_attr($description) ?>"><?php endif; ?>
    <?php if ($ogImage !== ''): ?><meta name="twitter:image" content="<?= e_attr($ogImage) ?>"><?php endif; ?>
    <link rel="icon" href="<?= e_attr($iconHref) ?>">
    <?php if (!empty($options['apple_touch_icon'])): ?><link rel="apple-touch-icon" href="<?= e_attr($options['apple_touch_icon']) ?>"><?php endif; ?>
    <?php if (!empty($options['preloads']) && is_array($options['preloads'])): ?><?php foreach ($options['preloads'] as $preload): ?><link rel="preload" href="<?= e_attr($preload['href']) ?>" as="<?= e_attr($preload['as']) ?>"><?php endforeach; ?><?php endif; ?>
    <link rel="stylesheet" href="<?= e_attr($stylesheetHref) ?>">
    <style nonce="<?= e_attr(app_security_nonce()) ?>">
      .privacy-banner{position:fixed;z-index:10000;right:1rem;bottom:1rem;left:1rem;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:1.25rem;max-width:1080px;margin:auto;padding:1.25rem;border:1px solid #444;border-radius:16px;background:#111;color:#fff;box-shadow:0 20px 60px rgba(0,0,0,.48);opacity:0;transform:translateY(16px);transition:.18s ease}
      .privacy-banner.is-visible{opacity:1;transform:none}.privacy-banner[hidden]{display:none}.privacy-banner p{margin:.45rem 0;line-height:1.5}.privacy-banner a{color:#ff5a52}.privacy-banner__actions{display:flex;flex-wrap:wrap;align-content:center;justify-content:flex-end;gap:.55rem;max-width:390px}.privacy-banner button,.privacy-settings-button,.external-content-placeholder button{min-height:44px;padding:.7rem 1rem;border:1px solid #e3342f;border-radius:10px;background:#e3342f;color:#fff;font:inherit;font-weight:700;cursor:pointer}.privacy-banner [data-consent-reject],.privacy-banner [data-consent-customize],.privacy-banner [data-consent-save]{background:transparent}.privacy-banner__preferences{display:grid;gap:.5rem;margin-top:.8rem}.privacy-banner__preferences label{display:flex;gap:.7rem;align-items:flex-start;padding:.7rem;border:1px solid #3a3a3a;border-radius:10px}.privacy-banner__preferences input{margin-top:.25rem}.privacy-banner__preferences span{display:grid;gap:.15rem}.privacy-banner__preferences small{color:#ccc}.privacy-settings-button{position:fixed;z-index:9998;right:1rem;bottom:1rem;padding:.55rem .8rem;border-color:#555;background:#171717;font-size:.82rem}.external-content-placeholder{display:grid;place-items:center;gap:.55rem;min-height:260px;padding:1.5rem;border:1px dashed #777;border-radius:12px;background:#171717;color:#fff;text-align:center}.external-content-placeholder p{margin:0}
      .community-badge{display:inline-flex;align-items:center;gap:.35rem;margin:.15rem .25rem .15rem 0;padding:.35rem .65rem;border:1px solid rgba(255,255,255,.18);border-radius:999px;background:rgba(255,255,255,.07);font-size:.83rem;font-weight:800}.community-badge--red{border-color:rgba(227,52,47,.65);background:rgba(227,52,47,.15);color:#ffb6b1}.community-muted{color:#aaa}
      @media(max-width:760px){.privacy-banner{grid-template-columns:1fr;max-height:calc(100vh - 2rem);overflow:auto}.privacy-banner__actions{justify-content:stretch;max-width:none}.privacy-banner__actions button{flex:1 1 100%}}
    </style>
    <?php foreach ($schemas as $schema): ?><script type="application/ld+json" nonce="<?= e_attr(app_security_nonce()) ?>"><?= json_ld($schema) ?></script><?php endforeach; ?>
    <?php if (is_callable($extraHeadCallback)) { $extraHeadCallback(); } ?>
  </head><?php
}

function render_site_header($options = array())
{
    $brandHref = isset($options['brand_href']) ? $options['brand_href'] : '/';
    $logoSrc = isset($options['logo_src']) ? $options['logo_src'] : '/assets/logo.jpeg';
    $navLinks = isset($options['nav_links']) && is_array($options['nav_links']) ? $options['nav_links'] : array(
        array('/', 'Home'),
        array('/eventi', 'Eventi'),
        array('/sponsor', 'Convenzioni'),
        array('/auth.php?mode=login', 'Login'),
        array('/auth.php?mode=register', 'Registrati'),
    );
    if (function_exists('community_public_nav_links') && empty($options['preserve_nav'])) {
        $navLinks = community_public_nav_links();
    }
    $withToggle = !empty($options['with_toggle']);
    ?><header class="site-header" aria-label="Navigazione principale">
      <a class="brand" href="<?= e_attr($brandHref) ?>"<?= !empty($options['brand_label']) ? ' aria-label="' . e_attr($options['brand_label']) . '"' : '' ?>>
        <img class="brand-logo" src="<?= e_attr($logoSrc) ?>" alt="" width="46" height="46">
        <span>
          <strong>6 Cento Team</strong>
          <small>Roma Motor Community</small>
        </span>
      </a>
      <?php if ($withToggle): ?>
      <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="menu" aria-label="Apri menu">
        <span></span>
        <span></span>
        <span></span>
      </button>
      <?php endif; ?>
      <nav<?= $withToggle ? ' id="menu"' : '' ?> class="nav-links">
        <?php foreach ($navLinks as $link): ?><a href="<?= e_attr($link[0]) ?>"<?= !empty($link[2]) ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><?= html_escape($link[1]) ?></a><?php endforeach; ?>
      </nav>
    </header><?php
}

function render_privacy_controls()
{
    ?>
    <aside class="privacy-banner" data-privacy-banner aria-labelledby="privacy-banner-title" aria-describedby="privacy-banner-description" hidden>
      <div class="privacy-banner__content">
        <strong id="privacy-banner-title">La tua privacy, sotto il tuo controllo</strong>
        <p id="privacy-banner-description">Usiamo strumenti tecnici necessari. Google Maps e altri contenuti esterni vengono caricati soltanto con il tuo consenso e possono trasmettere dati ai rispettivi fornitori.</p>
        <div class="privacy-banner__preferences" data-privacy-preferences hidden>
          <label>
            <input type="checkbox" checked disabled>
            <span><strong>Necessari</strong><small>Sicurezza, sessione e memorizzazione delle preferenze. Sempre attivi.</small></span>
          </label>
          <label>
            <input type="checkbox" data-consent-external>
            <span><strong>Contenuti esterni</strong><small>Google Maps e servizi incorporati di terze parti.</small></span>
          </label>
        </div>
        <p class="privacy-banner__links"><a href="/privacy.html">Privacy Policy</a> · <a href="/cookie.html">Cookie Policy</a></p>
      </div>
      <div class="privacy-banner__actions">
        <button type="button" data-consent-accept>Accetta tutto</button>
        <button type="button" data-consent-reject>Rifiuta non necessari</button>
        <button type="button" data-consent-customize>Personalizza</button>
        <button type="button" data-consent-save hidden>Salva preferenze</button>
      </div>
    </aside>
    <button class="privacy-settings-button" type="button" data-open-privacy-settings>Gestisci privacy</button>
    <script nonce="<?= e_attr(app_security_nonce()) ?>">
      (function () {
        var consentVersion = '2026-06-23-v2';
        var consentLifetime = 15552000000;
        var storageKey = '6cento_privacy_preferences';
        var banner = document.querySelector('[data-privacy-banner]');
        var preferences = banner ? banner.querySelector('[data-privacy-preferences]') : null;
        var externalToggle = banner ? banner.querySelector('[data-consent-external]') : null;
        var saveButton = banner ? banner.querySelector('[data-consent-save]') : null;
        var customizeButton = banner ? banner.querySelector('[data-consent-customize]') : null;
        var settingsButton = document.querySelector('[data-open-privacy-settings]');

        function readConsent() {
          try {
            var consent = JSON.parse(localStorage.getItem(storageKey) || 'null');
            if (!consent || consent.version !== consentVersion || !consent.savedAt) return null;
            if ((Date.now() - Number(consent.savedAt)) >= consentLifetime) return null;
            return consent;
          } catch (error) {
            return null;
          }
        }

        function writeConsent(external) {
          var consent = {
            version: consentVersion,
            savedAt: Date.now(),
            necessary: true,
            external: external === true
          };
          try {
            localStorage.setItem(storageKey, JSON.stringify(consent));
          } catch (error) {
            // La scelta resta valida per la sessione corrente.
          }
          applyConsent(consent);
          closeBanner();
        }

        function createExternalPlaceholder(frame) {
          if (frame.previousElementSibling && frame.previousElementSibling.hasAttribute('data-external-placeholder')) return;
          var placeholder = document.createElement('div');
          placeholder.className = 'external-content-placeholder';
          placeholder.setAttribute('data-external-placeholder', '');
          placeholder.innerHTML = '<strong>Contenuto Google Maps bloccato</strong><p>Per visualizzarlo devi consentire i contenuti esterni.</p><button type="button">Gestisci preferenze</button>';
          placeholder.querySelector('button').addEventListener('click', openBanner);
          frame.parentNode.insertBefore(placeholder, frame);
        }

        function applyConsent(consent) {
          var externalAllowed = Boolean(consent && consent.external);
          document.querySelectorAll('iframe[data-consent-src]').forEach(function (frame) {
            createExternalPlaceholder(frame);
            var placeholder = frame.previousElementSibling;
            if (externalAllowed) {
              if (!frame.getAttribute('src')) frame.setAttribute('src', frame.getAttribute('data-consent-src'));
              frame.hidden = false;
              if (placeholder && placeholder.hasAttribute('data-external-placeholder')) placeholder.hidden = true;
            } else {
              frame.removeAttribute('src');
              frame.hidden = true;
              if (placeholder && placeholder.hasAttribute('data-external-placeholder')) placeholder.hidden = false;
            }
          });
        }

        function openBanner() {
          if (!banner) return;
          var current = readConsent();
          if (externalToggle) externalToggle.checked = Boolean(current && current.external);
          banner.hidden = false;
          requestAnimationFrame(function () {
            banner.classList.add('is-visible');
          });
        }

        function closeBanner() {
          if (!banner) return;
          banner.classList.remove('is-visible');
          window.setTimeout(function () { banner.hidden = true; }, 180);
        }

        var currentConsent = readConsent();
        applyConsent(currentConsent);
        if (!currentConsent) openBanner();

        if (banner) {
          banner.querySelector('[data-consent-accept]').addEventListener('click', function () { writeConsent(true); });
          banner.querySelector('[data-consent-reject]').addEventListener('click', function () { writeConsent(false); });
          customizeButton.addEventListener('click', function () {
            preferences.hidden = false;
            customizeButton.hidden = true;
            saveButton.hidden = false;
          });
          saveButton.addEventListener('click', function () { writeConsent(Boolean(externalToggle && externalToggle.checked)); });
        }
        if (settingsButton) settingsButton.addEventListener('click', openBanner);
      })();
    </script>
    <?php
}

function render_social_links($instagramUrl, $tiktokUrl, $modifier = '')
{
    $links = array();
    if ($instagramUrl !== '') {
        $links[] = array(
            'label' => 'Instagram',
            'url' => $instagramUrl,
            'icon' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect class="social-icon-link__outline" x="3.5" y="3.5" width="17" height="17" rx="5"></rect><circle class="social-icon-link__outline" cx="12" cy="12" r="4"></circle><circle class="social-icon-link__dot" cx="17.4" cy="6.7" r="1"></circle></svg>',
        );
    }
    if ($tiktokUrl !== '') {
        $links[] = array(
            'label' => 'TikTok',
            'url' => $tiktokUrl,
            'icon' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path class="social-icon-link__solid" d="M14.5 3c.4 2.4 1.8 3.8 4.2 4.1v3.1a8.2 8.2 0 0 1-4.2-1.3v6.2a5.6 5.6 0 1 1-4.8-5.5v3.2a2.5 2.5 0 1 0 1.7 2.3V3h3.1z"></path></svg>',
        );
    }

    if (!$links) {
        return;
    }

    $className = 'social-icon-links' . ($modifier !== '' ? ' social-icon-links--' . $modifier : '');
    ?>
    <nav class="<?= e_attr($className) ?>" aria-label="Social 6CENTO TEAM">
      <?php foreach ($links as $link): ?>
        <a class="social-icon-link" href="<?= e_url($link['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e_attr($link['label'] . ' 6CENTO TEAM') ?>" title="<?= e_attr($link['label']) ?>">
          <?= $link['icon'] ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <?php
}

function render_simple_error_page($title, $heading)
{
    ?><!doctype html><html lang="it"><?php render_head(array('title' => $title, 'robots' => 'noindex', 'stylesheet' => '/styles.css', 'icon' => '/assets/logo.jpeg')); ?><body class="legal-page"><main class="legal-document"><a class="back-link" href="/">Torna al sito</a><h1><?= html_escape($heading) ?></h1></main></body></html><?php
}

function ride_slug($ride) { return seo_slug(isset($ride['title']) ? $ride['title'] : 'uscita'); }
function event_slug($event) { return seo_slug(isset($event['title']) ? $event['title'] : 'evento'); }
function sponsor_slug($sponsor) { return seo_slug(isset($sponsor['name']) ? $sponsor['name'] : 'sponsor'); }
function report_slug($report) { return seo_slug(!empty($report['slug']) ? $report['slug'] : (isset($report['title']) ? $report['title'] : 'report')); }

function sponsor_level_rank($level)
{
    $value = strtolower(trim((string) $level));

    if (strpos($value, 'gold') !== false || strpos($value, 'main') !== false || strpos($value, 'premium') !== false) {
        return 500;
    }
    if (strpos($value, 'silver') !== false) {
        return 400;
    }
    if (strpos($value, 'community') !== false || strpos($value, 'convenzion') !== false) {
        return 300;
    }
    if (strpos($value, 'sponsor') !== false) {
        return 200;
    }
    if ($value !== '') {
        return 100;
    }

    return 0;
}

function sponsor_has_discount($sponsor)
{
    return !empty($sponsor['discount_active']);
}

function sponsor_is_member_only($sponsor)
{
    return is_array($sponsor)
        && strtoupper((string) ($sponsor['membership_visibility'] ?? 'PUBLIC')) === 'MEMBER';
}

function sponsor_discount_visible($sponsor)
{
    return sponsor_has_discount($sponsor)
        && (!sponsor_is_member_only($sponsor) || community_is_authenticated());
}

function sponsor_discount_benefits($sponsor)
{
    if (empty($sponsor['discount_active']) || ($sponsor['discount_type'] ?? '') !== 'online_code') {
        return array();
    }

    $description = trim((string) ($sponsor['discount_description'] ?? ''));
    if ($description === '') {
        return array();
    }

    $parts = preg_split('/(?:\r\n|\r|\n|;|\s*[•|]\s*)+/', $description);
    $benefits = array();
    foreach ($parts as $part) {
        $part = trim((string) $part, " \t\n\r\0\x0B-");
        if ($part !== '') {
            $benefits[] = $part;
        }
    }

    return array_slice($benefits, 0, 8);
}

function sponsor_catalog_sort($a, $b)
{
    // Gerarchia di visibilità del carosello:
    // 1. sponsor in evidenza;
    // 2. priorità manuale (display_order: 1 è la più alta);
    // 3. livello della partnership;
    // 4. nome, per mantenere un ordine stabile.
    $featuredDiff = (int) (!empty($b['featured'])) - (int) (!empty($a['featured']));

    if ($featuredDiff !== 0) {
        return $featuredDiff;
    }

    $aOrder = isset($a['display_order']) && is_numeric($a['display_order']) ? (int) $a['display_order'] : 2147483647;
    $bOrder = isset($b['display_order']) && is_numeric($b['display_order']) ? (int) $b['display_order'] : 2147483647;
    if ($aOrder !== $bOrder) {
        return $aOrder <=> $bOrder;
    }

    $rankDiff = sponsor_level_rank(isset($b['partner_level']) ? $b['partner_level'] : '') - sponsor_level_rank(isset($a['partner_level']) ? $a['partner_level'] : '');

    if ($rankDiff !== 0) {
        return $rankDiff;
    }

    return strcasecmp(isset($a['name']) ? $a['name'] : '', isset($b['name']) ? $b['name'] : '');
}

function sponsor_featured_list($sponsors, $limit = 8)
{
    $items = array_values(is_array($sponsors) ? $sponsors : array());
    usort($items, 'sponsor_catalog_sort');

    return array_slice($items, 0, $limit);
}

function recent_public_rides($rides, $limit = null)
{
    $items = array_values(is_array($rides) ? $rides : array());
    usort($items, function ($a, $b) {
        $aTime = !empty($a['start_datetime']) ? strtotime($a['start_datetime']) : 0;
        $bTime = !empty($b['start_datetime']) ? strtotime($b['start_datetime']) : 0;
        return $bTime <=> $aTime;
    });

    return $limit === null ? $items : array_slice($items, 0, max(0, (int) $limit));
}

function upcoming_public_rides($rides, $limit = 3)
{
    $today = strtotime('today');
    $upcoming = array_values(array_filter(is_array($rides) ? $rides : array(), function ($ride) use ($today) {
        $timestamp = !empty($ride['start_datetime']) ? strtotime($ride['start_datetime']) : 0;
        return $timestamp >= $today;
    }));

    usort($upcoming, function ($a, $b) {
        return strtotime($a['start_datetime']) <=> strtotime($b['start_datetime']);
    });

    if (!$upcoming) {
        return recent_public_rides($rides, $limit);
    }

    return array_slice($upcoming, 0, max(0, (int) $limit));
}

function unique_sponsor_values($sponsors, $field)
{
    $values = array();

    foreach ($sponsors as $sponsor) {
        $value = trim((string) (isset($sponsor[$field]) ? $sponsor[$field] : ''));
        if ($value !== '') {
            $values[$value] = true;
        }
    }

    $values = array_keys($values);
    natcasesort($values);

    return array_values($values);
}

function find_entity_by_slug($items, $slug, $callback)
{
    foreach ($items as $item) {
        if (call_user_func($callback, $item) === $slug) {
            return $item;
        }
    }
    return null;
}

function ride_public_stops($ride)
{
    if (!empty($ride['stops']) && is_array($ride['stops'])) {
        $stops = array();
        foreach ($ride['stops'] as $stop) {
            $name = trim((string) (isset($stop['name']) ? $stop['name'] : ''));
            $address = trim((string) (isset($stop['address']) ? $stop['address'] : ''));
            if ($name !== '') {
                $stops[] = $name . ($address !== '' ? ', ' . $address : '');
            }
        }
        if ($stops) {
            return $stops;
        }
    }
    $mapsStops = parseGoogleMapsStops(isset($ride['maps_url']) ? $ride['maps_url'] : '');
    return $mapsStops ? $mapsStops : parseRideStops(isset($ride['itinerary']) ? $ride['itinerary'] : '');
}

function report_gallery_images($report)
{
    $gallery = isset($report['gallery']) ? $report['gallery'] : '';
    $images = array();

    if (is_string($gallery) && trim($gallery) !== '') {
        $decoded = json_decode($gallery, true);
        if (is_array($decoded)) {
            $gallery = $decoded;
        } else {
            $gallery = preg_split('/[\r\n,]+/', $gallery);
        }
    }

    if (is_array($gallery)) {
        foreach ($gallery as $item) {
            $url = '';
            $alt = '';
            $width = 640;
            $height = 360;

            if (is_array($item)) {
                $url = isset($item['url']) ? $item['url'] : (isset($item['src']) ? $item['src'] : '');
                $alt = isset($item['alt']) ? $item['alt'] : '';
                $width = !empty($item['width']) ? (int) $item['width'] : $width;
                $height = !empty($item['height']) ? (int) $item['height'] : $height;
            } else {
                $url = trim((string) $item);
            }

            if ($url !== '' && is_public_http_url($url)) {
                $images[] = array(
                    'url' => $url,
                    'alt' => $alt,
                    'width' => $width > 0 ? $width : 640,
                    'height' => $height > 0 ? $height : 360,
                );
            }
        }
    }

    if (!$images && !empty($report['image_url']) && is_public_http_url($report['image_url'])) {
        $images[] = array('url' => $report['image_url'], 'alt' => '', 'width' => 640, 'height' => 360);
    }

    return $images;
}

function find_report_for_ride($reports, $ride)
{
    $rideId = isset($ride['id']) ? (string) $ride['id'] : '';
    $rideSlug = ride_slug($ride);

    foreach ($reports as $report) {
        if ($rideId !== '' && isset($report['ride_id']) && (string) $report['ride_id'] === $rideId) {
            return $report;
        }
        if (report_slug($report) === $rideSlug || starts_with(report_slug($report), $rideSlug . '-')) {
            return $report;
        }
    }

    return null;
}

function faq_schema()
{
    $faqs = array(
        array('Come partecipare alle uscite moto?', 'Consulta le uscite pubblicate, verifica punto di ritrovo, orario e difficoltà, poi contatta 6CENTOTEAM tramite i canali ufficiali per confermare la partecipazione.'),
        array('Le uscite sono gratuite?', 'Le uscite della community sono normalmente momenti di aggregazione gratuiti. Eventuali costi di pranzo, pedaggi, ingresso o attività collegate vengono comunicati prima della partenza.'),
        array('Serve iscrizione?', 'Per partecipare è consigliato presentarsi al gruppo e confermare la presenza. Questo aiuta gli organizzatori a gestire ritmo, tappe e sicurezza del giro.'),
        array('Posso partecipare con qualsiasi moto?', 'La community accoglie moto diverse. È importante che il mezzo sia in regola, adatto al percorso proposto e che il rider rispetti gruppo, strada e indicazioni organizzative.'),
        array('Dove si svolgono le uscite?', 'Le uscite partono soprattutto da Roma e attraversano Lazio, Castelli Romani, Abruzzo e altre mete adatte al mototurismo. Ogni scheda indica il punto di ritrovo.'),
        array('Come proporre un itinerario?', 'Puoi proporre un itinerario usando il modulo contatti, indicando percorso, chilometri, durata, tappe, livello consigliato e informazioni utili per il gruppo.'),
        array('Come funzionano gli eventi e i raduni?', 'Gli eventi e i raduni pubblici vengono descritti con data, luogo, programma e riferimenti utili. Quando necessario, 6CENTOTEAM segnala eventuali requisiti, costi o modalita di partecipazione.'),
    );
    $main = array();
    foreach ($faqs as $faq) {
        $main[] = array('@type' => 'Question', 'name' => $faq[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $faq[1]));
    }
    return array('@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $main);
}

function breadcrumb_schema($siteUrl, $sectionName, $sectionUrl, $name, $url)
{
    return array(
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => array(
            array('@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $siteUrl),
            array('@type' => 'ListItem', 'position' => 2, 'name' => $sectionName, 'item' => $sectionUrl),
            array('@type' => 'ListItem', 'position' => 3, 'name' => $name, 'item' => $url),
        ),
    );
}

function event_schema_for_public_item($name, $description, $date, $place, $image, $url, $siteName, $siteUrl)
{
    $place = trim((string) $place) !== '' ? trim((string) $place) : 'Roma e Lazio';
    $schema = array(
        '@context' => 'https://schema.org',
        '@type' => 'Event',
        'name' => trim((string) $name),
        'description' => trim((string) $description),
        'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
        'eventStatus' => 'https://schema.org/EventScheduled',
        'image' => array($image),
        'url' => $url,
        'location' => array(
            '@type' => 'Place',
            'name' => $place,
            'address' => $place,
        ),
        'organizer' => array(
            '@type' => 'Organization',
            'name' => $siteName,
            'url' => $siteUrl,
        ),
    );

    if (trim((string) $date) !== '') {
        $schema['startDate'] = trim((string) $date);
    }

    return $schema;
}

function sitemap_lastmod($value)
{
    $timestamp = strtotime((string) $value);
    return $timestamp ? date('Y-m-d', $timestamp) : '';
}

$homeEventSchemas = array();
foreach (array_slice($events, 0, 8) as $event) {
    $eventName = isset($event['title']) ? $event['title'] : 'Evento 6CENTOTEAM';
    $eventDate = !empty($event['start_datetime']) ? $event['start_datetime'] : (isset($event['event_date']) ? $event['event_date'] : '');
    $eventPlace = !empty($event['location']) ? $event['location'] : (!empty($event['meeting_point']) ? $event['meeting_point'] : 'Roma e Lazio');
    $eventDescription = seo_excerpt(isset($event['description']) ? $event['description'] : '', 'Evento moto 6CENTOTEAM a Roma e nel Lazio.', 160);
    $homeEventSchemas[] = event_schema_for_public_item($eventName, $eventDescription, $eventDate, $eventPlace, $heroImageUrl, public_url($siteUrl, 'eventi/' . event_slug($event)), $siteName, $siteUrl);
}
foreach (array_slice($uscite, 0, 8) as $ride) {
    $rideName = isset($ride['title']) ? $ride['title'] : 'Uscita 6CENTOTEAM';
    $rideDate = isset($ride['start_datetime']) ? $ride['start_datetime'] : '';
    $ridePlace = !empty($ride['meeting_point']) ? $ride['meeting_point'] : 'Roma e Lazio';
    $rideDescription = seo_excerpt(!empty($ride['program_details']) ? $ride['program_details'] : (isset($ride['description']) ? $ride['description'] : ''), 'Uscita moto 6CENTOTEAM a Roma e nel Lazio.', 160);
    $rideImage = !empty($ride['image_url']) ? $ride['image_url'] : $heroImageUrl;
    $homeEventSchemas[] = event_schema_for_public_item($rideName, $rideDescription, $rideDate, $ridePlace, $rideImage, public_url($siteUrl, 'uscite/' . ride_slug($ride)), $siteName, $siteUrl);
}

function sitemap_xml($siteUrl, $uscite, $events, $sponsors, $reports)
{
    $urls = array(array('loc' => $siteUrl, 'changefreq' => 'weekly', 'priority' => '1.0'));
    $urls[] = array('loc' => public_url($siteUrl, 'uscite'), 'changefreq' => 'weekly', 'priority' => '0.85');
    $urls[] = array('loc' => public_url($siteUrl, 'eventi'), 'changefreq' => 'weekly', 'priority' => '0.8');
    $urls[] = array('loc' => public_url($siteUrl, 'community'), 'changefreq' => 'monthly', 'priority' => '0.65');
    $urls[] = array('loc' => public_url($siteUrl, 'contatti'), 'changefreq' => 'monthly', 'priority' => '0.65');
    $urls[] = array('loc' => public_url($siteUrl, 'sponsor'), 'changefreq' => 'monthly', 'priority' => '0.6');
    foreach ($uscite as $ride) {
        $urls[] = array('loc' => public_url($siteUrl, 'uscite/' . ride_slug($ride)), 'changefreq' => 'weekly', 'priority' => '0.8', 'lastmod' => !empty($ride['start_datetime']) ? sitemap_lastmod($ride['start_datetime']) : '');
    }
    foreach ($events as $event) {
        $date = !empty($event['start_datetime']) ? $event['start_datetime'] : (isset($event['event_date']) ? $event['event_date'] : '');
        $urls[] = array('loc' => public_url($siteUrl, 'eventi/' . event_slug($event)), 'changefreq' => 'weekly', 'priority' => '0.75', 'lastmod' => $date !== '' ? sitemap_lastmod($date) : '');
    }
    foreach ($reports as $report) {
        $date = !empty($report['report_date']) ? $report['report_date'] : '';
        $urls[] = array('loc' => public_url($siteUrl, 'report/' . report_slug($report)), 'changefreq' => 'monthly', 'priority' => '0.7', 'lastmod' => $date !== '' ? sitemap_lastmod($date) : '');
    }
    foreach ($sponsors as $sponsor) {
        $urls[] = array('loc' => public_url($siteUrl, 'sponsor/' . sponsor_slug($sponsor)), 'changefreq' => 'monthly', 'priority' => '0.55');
    }
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($urls as $url) {
        $xml .= "  <url>\n    <loc>" . htmlspecialchars($url['loc'], ENT_XML1, 'UTF-8') . "</loc>\n";
        if (!empty($url['lastmod'])) {
            $xml .= "    <lastmod>" . htmlspecialchars($url['lastmod'], ENT_XML1, 'UTF-8') . "</lastmod>\n";
        }
        $xml .= "    <changefreq>" . $url['changefreq'] . "</changefreq>\n    <priority>" . $url['priority'] . "</priority>\n  </url>\n";
    }
    return $xml . "</urlset>\n";
}

function render_detail_page($type, $item, $siteUrl, $siteName, $logoUrl, $fallbackImage, $relatedItems)
{
    global $reports;

    if (!is_array($item)) {
        http_response_code(404);
        render_simple_error_page('Pagina non trovata | 6CENTOTEAM', 'Pagina non trovata');
        exit;
    }
    $isRide = $type === 'uscita';
    $isEvent = $type === 'evento';
    $isSponsor = $type === 'sponsor';
    $isEmbeddedRide = $isRide && isset($_GET['embed']) && $_GET['embed'] === '1';
    $name = $isSponsor ? $item['name'] : $item['title'];
    $section = $isRide ? 'uscite' : ($isEvent ? 'eventi' : 'sponsor');
    $sectionName = $isRide ? 'Uscite moto' : ($isEvent ? 'Eventi moto' : 'Sponsor');
    $slug = $isRide ? ride_slug($item) : ($isEvent ? event_slug($item) : sponsor_slug($item));
    $url = public_url($siteUrl, $section . '/' . $slug);
    $source = $isSponsor ? (isset($item['public_description']) ? $item['public_description'] : '') : (!empty($item['program_details']) ? $item['program_details'] : (isset($item['description']) ? $item['description'] : ''));
    $fallback = $isRide ? 'Scheda uscita moto 6CENTOTEAM a Roma e nel Lazio con itinerario, tappe, durata, chilometri e punto di ritrovo.' : ($isEvent ? 'Evento moto 6CENTOTEAM a Roma e nel Lazio con data, luogo e dettagli per partecipare.' : 'Sponsor e partner pubblico della community motociclistica 6CENTOTEAM.');
    $description = seo_excerpt($source, $fallback, 160);
    $title = $isRide ? $name . ' | Uscita moto Roma e Lazio | 6CENTOTEAM' : ($isEvent ? $name . ' | Evento moto Roma | 6CENTOTEAM' : $name . ' | Sponsor 6CENTOTEAM');
    $image = ($isRide && !empty($item['image_url'])) ? $item['image_url'] : (($isSponsor && !empty($item['logo_url'])) ? $item['logo_url'] : $fallbackImage);
    $schemas = array(
        array('@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $siteUrl, 'logo' => $logoUrl),
        breadcrumb_schema($siteUrl, $sectionName, public_url($siteUrl, '#' . $section), $name, $url),
    );
	    if ($isRide || $isEvent) {
	        $date = $isRide ? (isset($item['start_datetime']) ? $item['start_datetime'] : '') : (!empty($item['start_datetime']) ? $item['start_datetime'] : (isset($item['event_date']) ? $item['event_date'] : ''));
	        $place = $isRide ? (isset($item['meeting_point']) ? $item['meeting_point'] : 'Roma e Lazio') : (!empty($item['location']) ? $item['location'] : (!empty($item['meeting_point']) ? $item['meeting_point'] : 'Roma e Lazio'));
	        $schemas[] = event_schema_for_public_item($name, $description, $date, $place, $image, $url, $siteName, $siteUrl);
    }
    $stops = $isRide ? ride_public_stops($item) : array();
    $rideReport = $isRide ? find_report_for_ride($reports, $item) : null;
    $rideMapsLink = $isRide && !empty($item['maps_url']) ? $item['maps_url'] : '';
    $rideMapEmbed = $isRide && $rideMapsLink !== '' ? maps_embed_url($rideMapsLink, $stops, $name) : '';
    $discountActive = $isSponsor && sponsor_discount_visible($item);
    $memberOnlyConvention = $isSponsor && sponsor_is_member_only($item);
    $discountType = $discountActive ? ($item['discount_type'] ?? '') : '';
    $discountCode = $discountActive ? trim((string) ($item['discount_code'] ?? '')) : '';
    $discountBenefits = $discountActive ? sponsor_discount_benefits($item) : array();
    $discountPdfUrl = $discountActive ? trim((string) ($item['discount_pdf_url'] ?? '')) : '';
    $voucherDownloadUrl = $discountPdfUrl !== '' && !empty($item['id'])
        ? '/download-voucher.php?id=' . rawurlencode((string) $item['id'])
        : '';
    $discountTargetUrl = '';
    if ($discountActive && !empty($item['discount_url'])) {
        $discountTargetUrl = $item['discount_url'];
    } elseif ($discountActive && in_array($discountType, array('online_code', 'custom'), true) && !empty($item['website_url'])) {
        $discountTargetUrl = $item['website_url'];
    }
    ?><!doctype html>
<html lang="it">
  <?php render_head(array('title' => $title, 'description' => $description, 'canonical' => $url, 'site_name' => $siteName, 'image' => $image, 'image_alt' => $title, 'og_type' => (($isRide || $isEvent) ? 'article' : 'website'), 'robots' => ($isEmbeddedRide ? 'noindex,follow' : ''), 'schemas' => $schemas)); ?>
  <body class="detail-page<?= $isSponsor ? ' sponsor-detail-page' : '' ?><?= $isEvent ? ' event-detail-page' : '' ?><?= $isRide ? ' ride-detail-page' : '' ?><?= $isEmbeddedRide ? ' ride-detail-embed' : '' ?>">
    <?php if (!$isEmbeddedRide): ?><?php render_site_header(array('nav_links' => array(array('/#eventi', 'Eventi'), array('/#uscite', 'Uscite'), array('/#community', 'Community'), array('/#sponsor', 'Sponsor'), array('/#contatti', 'Contatti')))); ?><?php endif; ?>
    <main class="detail-layout">
      <?php if (!$isSponsor && !$isEvent): ?><a class="back-link" href="/#<?= e_attr($section) ?>">Torna a <?= html_escape(strtolower($sectionName)) ?></a><?php endif; ?>
      <?php if ($isSponsor): ?>
      <section class="sponsor-showcase">
        <a class="sponsor-showcase__close" href="/sponsor" aria-label="Torna al catalogo partner">×</a>
        <div class="sponsor-showcase__main">
          <div class="sponsor-showcase__content">
            <a class="sponsor-showcase__back" href="/sponsor">← Torna al catalogo partner</a>
            <p class="eyebrow">Partner 6CENTOTEAM • Roma • Lazio</p>
            <h1><?= html_escape($name) ?></h1>
            <p class="sponsor-showcase__lead"><?= html_escape($description) ?></p>
            <div class="sponsor-showcase__chips" aria-label="Informazioni partner">
              <span><?= html_escape(!empty($item['partner_level']) ? $item['partner_level'] : 'Partner 6CENTOTEAM') ?></span>
              <?php if ($memberOnlyConvention): ?><span class="sponsor-showcase__chip--discount">Riservato ai membri</span><?php elseif ($discountActive): ?><span class="sponsor-showcase__chip--discount">Convenzione attiva</span><?php endif; ?>
              <?php if ($discountPdfUrl !== ''): ?><span class="sponsor-showcase__chip--voucher">🎟️ Voucher disponibile</span><?php endif; ?>
              <?php if (!empty($item['category'])): ?><span><?= html_escape($item['category']) ?></span><?php endif; ?>
              <?php if (!empty($item['city'])): ?><span><?= html_escape($item['city']) ?></span><?php endif; ?>
            </div>
            <div class="sponsor-showcase__cards">
              <article class="sponsor-showcase__card">
                <span class="sponsor-showcase__icon" aria-hidden="true">◎</span>
                <h2>Per la community</h2>
                <p><?= html_escape($source ?: $fallback) ?></p>
              </article>
              <article class="sponsor-showcase__card">
                <span class="sponsor-showcase__icon" aria-hidden="true">✓</span>
                <h2>Servizi principali</h2>
                <ul>
                  <li>Collaborazione dedicata ai membri 6CENTOTEAM</li>
                  <?php if (!empty($item['category'])): ?><li>Categoria: <?= html_escape($item['category']) ?></li><?php endif; ?>
                  <li>Supporto e informazioni tramite i canali ufficiali</li>
                  <li>Presenza nelle iniziative della community</li>
                </ul>
              </article>
              <?php if ($discountActive): ?>
                <article class="sponsor-showcase__card">
                  <span class="sponsor-showcase__icon" aria-hidden="true">◇</span>
                  <h2>Come ottenere la convenzione</h2>
                  <p>Contatta il team o il partner dai link disponibili e indica di far parte della community 6CENTOTEAM per ricevere le informazioni aggiornate.</p>
                </article>
              <?php endif; ?>
              <article class="sponsor-showcase__card">
                <span class="sponsor-showcase__icon" aria-hidden="true">⌖</span>
                <h2>Dove siamo</h2>
                <p><?= html_escape(!empty($item['city']) ? $item['city'] : 'Roma e Lazio') ?></p>
                <?php if (!empty($item['website_url'])): ?><a href="<?= e_url($item['website_url']) ?>" target="_blank" rel="noopener noreferrer">Apri sito del partner</a><?php endif; ?>
              </article>
            </div>
            <?php if ($memberOnlyConvention && !community_is_authenticated()): ?>
              <section class="partner-convention" aria-labelledby="partner-convention-title">
                <div class="partner-convention__heading">
                  <span aria-hidden="true">🔒</span>
                  <div>
                    <p>Riservato ai membri</p>
                    <h2 id="partner-convention-title">Community Benefit 6CENTO TEAM</h2>
                  </div>
                </div>
                <p class="partner-convention__instruction">Questa convenzione è disponibile per gli utenti registrati alla community.</p>
                <div class="partner-convention__actions">
                  <a href="/auth.php?mode=login">Registrati o accedi per visualizzare i vantaggi riservati ai membri</a>
                </div>
              </section>
            <?php elseif ($discountActive): ?>
              <section class="partner-convention" aria-labelledby="partner-convention-title">
                <div class="partner-convention__heading">
                  <span aria-hidden="true">🎁</span>
                  <div>
                    <p>🎁 Convenzione attiva</p>
                    <h2 id="partner-convention-title">Community Benefit 6CENTO TEAM</h2>
                  </div>
                </div>

                <?php if ($discountType === 'online_code' && $discountBenefits): ?>
                  <ul class="partner-convention__benefits">
                    <?php foreach ($discountBenefits as $benefit): ?><li><?= html_escape($benefit) ?></li><?php endforeach; ?>
                  </ul>
                <?php elseif (!empty($item['discount_description'])): ?>
                  <p class="partner-convention__instruction"><?= html_escape($item['discount_description']) ?></p>
                <?php endif; ?>

                <?php if ($discountType === 'offline_code'): ?>
                  <p class="partner-convention__instruction partner-convention__instruction--offline">
                    <?= $discountPdfUrl !== ''
                      ? 'Mostra il Voucher 6CENTO TEAM direttamente al partner per accedere alla convenzione dedicata.'
                      : 'Mostra il codice 6CENTO TEAM direttamente al partner per accedere alla convenzione dedicata.' ?>
                  </p>
                <?php endif; ?>

                <?php if ($discountCode !== ''): ?>
                  <div class="partner-convention__code">
                    <span>Codice</span>
                    <strong><?= html_escape($discountCode) ?></strong>
                    <button type="button" data-copy-discount="<?= e_attr($discountCode) ?>">📋 Copia codice</button>
                  </div>
                <?php endif; ?>

                <?php if ($voucherDownloadUrl !== ''): ?>
                  <div class="partner-voucher" aria-label="Voucher convenzione">
                    <div class="partner-voucher__identity">
                      <span class="partner-voucher__icon" aria-hidden="true">🎟️</span>
                      <div>
                        <small>Voucher convenzione</small>
                        <strong>Benefit esclusivo 6CENTO TEAM</strong>
                      </div>
                    </div>
                    <div class="partner-voucher__status">
                      <span>Stato</span>
                      <strong>Attivo</strong>
                    </div>
                    <?php if ($discountCode !== ''): ?>
                      <div class="partner-voucher__status">
                        <span>Codice</span>
                        <strong><?= html_escape($discountCode) ?></strong>
                      </div>
                    <?php endif; ?>
                    <a class="partner-voucher__download" href="<?= e_attr($voucherDownloadUrl) ?>" download>🎟️ Scarica Voucher</a>
                  </div>
                <?php endif; ?>

                <div class="partner-convention__actions">
                  <?php if ($discountTargetUrl !== ''): ?><a href="<?= e_url($discountTargetUrl) ?>" target="_blank" rel="noopener noreferrer">Vai al partner ↗</a><?php endif; ?>
                </div>
              </section>
            <?php endif; ?>
          </div>
          <aside class="sponsor-showcase__aside" aria-label="Contatti partner">
            <div class="sponsor-showcase__media">
              <?php if (!empty($item['logo_url'])): ?>
                <img src="<?= e_url($item['logo_url']) ?>" alt="Logo <?= e_attr($name) ?>" loading="lazy" width="520" height="390">
              <?php else: ?>
                <span><?= html_escape(sponsor_initials($name)) ?></span>
              <?php endif; ?>
            </div>
            <div class="sponsor-showcase__actions">
              <?php if (!empty($item['website_url'])): ?><a class="sponsor-showcase__button sponsor-showcase__button--primary" href="<?= e_url($item['website_url']) ?>" target="_blank" rel="noopener noreferrer">Visita il sito ↗</a><?php endif; ?>
              <?php if (!empty($item['instagram_url'])): ?><a class="sponsor-showcase__button" href="<?= e_url($item['instagram_url']) ?>" target="_blank" rel="noopener noreferrer">Instagram</a><?php endif; ?>
              <a class="sponsor-showcase__button" href="/#contatti">Contatta il partner</a>
            </div>
            <dl class="sponsor-showcase__meta">
              <div><dt>Categoria</dt><dd><?= html_escape(!empty($item['category']) ? $item['category'] : 'Partner') ?></dd></div>
              <div><dt>Area operativa</dt><dd><?= html_escape(!empty($item['city']) ? $item['city'] : 'Roma e Lazio') ?></dd></div>
              <div><dt>Partnership</dt><dd><?= html_escape(!empty($item['partner_level']) ? $item['partner_level'] : 'Partner 6CENTOTEAM') ?></dd></div>
            </dl>
          </aside>
        </div>
        <?php if ($relatedItems): ?>
        <section class="sponsor-showcase__related" aria-labelledby="sponsor-related-title">
          <h2 id="sponsor-related-title">Altri sponsor</h2>
          <div class="sponsor-showcase__related-grid">
            <?php foreach (array_slice($relatedItems, 0, 4) as $related): ?>
              <?php $relatedSummary = trim((!empty($related['category']) ? $related['category'] : '') . (!empty($related['city']) ? ' • ' . $related['city'] : '')); ?>
              <a class="sponsor-showcase__related-card" href="/sponsor/<?= e_attr(sponsor_slug($related)) ?>">
                <?php if (!empty($related['logo_url'])): ?><img src="<?= e_url($related['logo_url']) ?>" alt="" loading="lazy" width="72" height="72"><?php else: ?><span><?= html_escape(sponsor_initials($related['name'])) ?></span><?php endif; ?>
                <strong><?= html_escape($related['name']) ?></strong>
                <small><?= html_escape($relatedSummary ?: 'Partner 6CENTOTEAM') ?></small>
              </a>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>
        <div class="sponsor-showcase__footer">
          <p>Grazie ai nostri partner possiamo offrire esperienze, servizi e convenzioni dedicate alla community.</p>
          <a href="/#contatti">Diventa partner →</a>
        </div>
      </section>
	      <?php else: ?>
      <?php if ($isEvent): ?>
        <?php
          $eventDateRaw = !empty($item['start_datetime']) ? $item['start_datetime'] : (isset($item['event_date']) ? $item['event_date'] : '');
          $eventDateLabel = format_public_date($eventDateRaw) ?: 'Da confermare';
          $eventTimeLabel = format_public_time($eventDateRaw) ?: 'Da confermare';
          $eventRequiresApplication = !empty($item['use_candidature']);
          $eventPlace = $eventRequiresApplication ? '' : (!empty($item['location']) ? $item['location'] : (!empty($item['meeting_point']) ? $item['meeting_point'] : 'Da confermare'));
        ?>
        <section class="event-showcase">
          <a class="event-showcase__close" href="/#eventi" aria-label="Torna agli eventi">×</a>
          <div class="event-showcase__main">
            <div class="event-showcase__content">
              <a class="event-showcase__back" href="/#eventi">← Torna agli eventi moto</a>
              <p class="eyebrow">Eventi moto • Roma • Lazio • Castelli Romani • Abruzzo</p>
              <h1><?= html_escape($name) ?></h1>
              <p class="event-showcase__lead"><?= html_escape($description) ?></p>
              <div class="event-showcase__chips" aria-label="Informazioni evento">
                <span><?= $eventRequiresApplication ? 'Evento su candidatura' : 'Evento 6CENTOTEAM' ?></span>
                <?php if (!$eventRequiresApplication): ?><span><?= html_escape($eventPlace) ?></span><?php endif; ?>
                <span><?= html_escape($eventDateLabel) ?></span>
                <?php if ($eventRequiresApplication && !empty($item['max_participants'])): ?><span><?= html_escape((string) $item['max_participants']) ?> posti disponibili</span><?php endif; ?>
                <?php if ($eventRequiresApplication && !empty($item['candidature_deadline'])): ?><span>Termine <?= html_escape(format_public_date($item['candidature_deadline'])) ?></span><?php endif; ?>
              </div>
              <div class="event-showcase__cards">
                <article class="event-showcase__card event-showcase__card--wide">
                  <span class="event-showcase__icon" aria-hidden="true">◎</span>
                  <h2>Dettagli evento</h2>
                  <p><?= html_escape($source ?: $fallback) ?></p>
                </article>
                <article class="event-showcase__card">
                  <span class="event-showcase__icon" aria-hidden="true">⌚</span>
                  <h2>Quando</h2>
                  <p><?= html_escape($eventDateLabel) ?></p>
                  <strong><?= html_escape($eventTimeLabel) ?></strong>
                </article>
                <?php if (!$eventRequiresApplication): ?><article class="event-showcase__card">
                  <span class="event-showcase__icon" aria-hidden="true">⌖</span>
                  <h2>Dove</h2>
                  <p><?= html_escape($eventPlace) ?></p>
                </article><?php endif; ?>
              </div>
            </div>
            <aside class="event-showcase__aside" aria-label="Azioni evento">
              <div class="event-showcase__panel">
                <img src="/assets/logo.jpeg" alt="Logo 6 Cento Team" loading="lazy" width="130" height="130">
                <p>Evento community</p>
                <strong><?= html_escape($eventDateLabel) ?></strong>
              </div>
              <div class="event-showcase__actions">
                <?php if ($eventRequiresApplication && !empty($item['id'])): ?><a class="event-showcase__button event-showcase__button--primary" href="/eventi/candidatura?event_id=<?= e_attr($item['id']) ?>">Candidati</a><?php elseif (!empty($item['info_url'])): ?><a class="event-showcase__button event-showcase__button--primary" href="<?= e_url($item['info_url']) ?>" target="_blank" rel="noopener noreferrer">Info evento ↗</a><?php endif; ?>
                <?php if (!$eventRequiresApplication): ?><a class="event-showcase__button" href="/#contatti">Partecipa</a><?php endif; ?>
                <a class="event-showcase__button" href="/#community">Community</a>
              </div>
              <dl class="event-showcase__meta">
                <div><dt>Data</dt><dd><?= html_escape($eventDateLabel) ?></dd></div>
                <div><dt>Orario</dt><dd><?= html_escape($eventTimeLabel) ?></dd></div>
                <?php if (!$eventRequiresApplication): ?><div><dt>Luogo</dt><dd><?= html_escape($eventPlace) ?></dd></div><?php endif; ?>
                <?php if ($eventRequiresApplication && !empty($item['candidature_deadline'])): ?><div><dt>Termine candidature</dt><dd><?= html_escape(format_public_date($item['candidature_deadline'])) ?></dd></div><?php endif; ?>
              </dl>
            </aside>
          </div>
          <?php if ($relatedItems): ?>
          <section class="event-showcase__related" aria-labelledby="event-related-title">
            <h2 id="event-related-title">Eventi correlati</h2>
            <div class="event-showcase__related-grid">
              <?php foreach (array_slice($relatedItems, 0, 4) as $related): ?>
                <?php $relatedDate = !empty($related['start_datetime']) ? $related['start_datetime'] : (isset($related['event_date']) ? $related['event_date'] : ''); ?>
                <a class="event-showcase__related-card" href="/eventi/<?= e_attr(event_slug($related)) ?>">
                  <strong><?= html_escape($related['title']) ?></strong>
                  <small><?= html_escape(format_public_date($relatedDate) ?: 'Data da confermare') ?></small>
                </a>
              <?php endforeach; ?>
            </div>
          </section>
          <?php endif; ?>
          <div class="event-showcase__footer">
            <p>Vuoi partecipare o proporre un evento moto con 6CENTOTEAM?</p>
            <a href="/#contatti">Contatta il team →</a>
          </div>
        </section>
      <?php else: ?>
        <section class="ride-showcase">
          <?php if (!$isEmbeddedRide): ?><a class="ride-showcase__close" href="/uscite" aria-label="Torna al catalogo uscite">×</a><?php endif; ?>
          <div class="ride-showcase__main">
            <div class="ride-showcase__visual">
              <?php if (!empty($item['image_url'])): ?>
                <div class="ride-showcase__hero" style="background-image:url('<?= e_url($item['image_url']) ?>')">
                  <span class="ride-showcase__badge">Scheda uscita</span>
                  <div class="ride-showcase__hero-copy">
                    <h1><?= html_escape($name) ?></h1>
                    <p><?= html_escape($source ?: $fallback) ?></p>
                  </div>
                </div>
              <?php else: ?>
                <div class="ride-showcase__hero ride-showcase__hero--fallback">
                  <span class="ride-showcase__badge">Scheda uscita</span>
                  <div class="ride-showcase__hero-copy">
                    <h1><?= html_escape($name) ?></h1>
                    <p><?= html_escape($source ?: $fallback) ?></p>
                  </div>
                </div>
              <?php endif; ?>

              <div class="ride-showcase__map">
                <?php if ($rideMapEmbed !== ''): ?>
                  <?php if ($rideMapsLink !== ''): ?><a class="ride-showcase__map-link" href="<?= e_url($rideMapsLink) ?>" target="_blank" rel="noopener noreferrer">Apri in Google Maps ↗</a><?php endif; ?>
                  <iframe data-consent-src="<?= e_attr($rideMapEmbed) ?>" title="Mappa itinerario <?= e_attr($name) ?>" loading="lazy" referrerpolicy="no-referrer" allowfullscreen hidden></iframe>
                <?php else: ?>
                  <div class="ride-showcase__map-empty">
                    <img src="/assets/logo.jpeg" alt="" width="88" height="88">
                    <p>Mappa itinerario in aggiornamento</p>
                  </div>
                <?php endif; ?>
              </div>
            </div>

            <div class="ride-showcase__content">
              <div class="ride-showcase__stats">
                <article>
                  <span aria-hidden="true">●</span>
                  <small>Punto di partenza</small>
                  <strong><?= html_escape(!empty($item['meeting_point']) ? $item['meeting_point'] : 'Da confermare') ?></strong>
                </article>
                <article>
                  <span aria-hidden="true">◷</span>
                  <small>Orario partenza</small>
                  <strong><?= html_escape(format_public_time(isset($item['start_datetime']) ? $item['start_datetime'] : '') ?: 'Da confermare') ?></strong>
                </article>
                <article>
                  <span aria-hidden="true">↔</span>
                  <small>Distanza</small>
                  <strong><?= html_escape(!empty($item['distance_km']) ? $item['distance_km'] . ' km' : 'Da confermare') ?></strong>
                </article>
                <article>
                  <span aria-hidden="true">◴</span>
                  <small>Durata</small>
                  <strong><?= html_escape(!empty($item['duration_minutes']) ? format_duration($item['duration_minutes']) : 'Da confermare') ?></strong>
                </article>
              </div>

              <div class="ride-showcase__columns">
                <section class="ride-showcase__box">
                  <h2>Tappe principali</h2>
                  <?php if ($stops): ?>
                    <ol class="ride-showcase__stops"><?php foreach ($stops as $stop): ?><li><?= html_escape($stop) ?></li><?php endforeach; ?></ol>
                  <?php else: ?>
                    <p>Tappe in aggiornamento.</p>
                  <?php endif; ?>
                </section>
                <section class="ride-showcase__box">
                  <h2>Info utili</h2>
                  <ul class="ride-showcase__info">
                    <?php if (!empty($item['difficulty'])): ?><li><strong>Difficoltà</strong><span><?= html_escape($item['difficulty']) ?></span></li><?php endif; ?>
                    <li><strong>Data</strong><span><?= html_escape(format_public_date(isset($item['start_datetime']) ? $item['start_datetime'] : '') ?: 'Da confermare') ?></span></li>
                    <?php if (!empty($item['meeting_point'])): ?><li><strong>Ritrovo</strong><span><?= html_escape($item['meeting_point']) ?></span></li><?php endif; ?>
                    <li><strong>Percorso</strong><span>Strade panoramiche e itinerario di gruppo</span></li>
                  </ul>
                </section>
              </div>

              <aside class="ride-showcase__notice">
                <strong>Note importanti</strong>
                <p>Uscita riservata ai membri della community. Rispettiamo il codice della strada e viaggiamo in sicurezza. Ogni partecipante è responsabile del proprio mezzo e della propria guida.</p>
              </aside>

              <div class="ride-showcase__actions">
                <?php if ($rideMapsLink !== ''): ?><a class="ride-showcase__button ride-showcase__button--primary" href="<?= e_url($rideMapsLink) ?>" target="_blank" rel="noopener noreferrer">Apri in Google Maps ↗</a><?php endif; ?>
                <a class="ride-showcase__button" href="/#contatti">Partecipa alla prossima uscita</a>
                <?php if ($rideReport): ?><a class="ride-showcase__button" href="/report/<?= e_attr(report_slug($rideReport)) ?>">Leggi il report</a><?php endif; ?>
              </div>
            </div>
          </div>

          <?php if ($relatedItems): ?>
            <section class="ride-showcase__related">
              <h2>Altre uscite</h2>
              <div>
                <?php foreach (array_slice($relatedItems, 0, 3) as $related): ?>
                  <a href="/uscite/<?= e_attr(ride_slug($related)) ?>"><?= html_escape($related['title']) ?></a>
                <?php endforeach; ?>
              </div>
            </section>
          <?php endif; ?>
        </section>
      <?php endif; ?>
	      <?php endif; ?>
    </main>
    <?php render_privacy_controls(); ?>
    <?php if ($discountActive && $discountCode !== ''): ?>
      <div class="partner-copy-toast" data-partner-copy-toast role="status" aria-live="polite" hidden>✅ Codice copiato</div>
      <script nonce="<?= e_attr(app_security_nonce()) ?>">
        (function () {
          var toast = document.querySelector('[data-partner-copy-toast]');
          var toastTimer = null;

          function showCopyToast() {
            if (!toast) return;
            toast.hidden = false;
            toast.classList.add('is-visible');
            if (toastTimer) window.clearTimeout(toastTimer);
            toastTimer = window.setTimeout(function () {
              toast.classList.remove('is-visible');
              window.setTimeout(function () {
                toast.hidden = true;
              }, 180);
            }, 2200);
          }

          function fallbackCopy(value) {
            var input = document.createElement('textarea');
            input.value = value;
            input.setAttribute('readonly', '');
            input.style.position = 'fixed';
            input.style.opacity = '0';
            document.body.appendChild(input);
            input.select();
            var copied = document.execCommand('copy');
            input.remove();
            return copied;
          }

          document.querySelectorAll('[data-copy-discount]').forEach(function (button) {
            button.addEventListener('click', function () {
              var code = button.getAttribute('data-copy-discount') || '';
              if (!code) return;
              if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(code).then(showCopyToast).catch(function () {
                  if (fallbackCopy(code)) showCopyToast();
                });
                return;
              }
              if (fallbackCopy(code)) showCopyToast();
            });
          });
        })();
      </script>
    <?php endif; ?>
  </body>
</html><?php
    exit;
}

function render_report_page($report, $siteUrl, $siteName, $logoUrl, $fallbackImage, $uscite)
{
    if (!is_array($report)) {
        http_response_code(404);
        render_simple_error_page('Report non trovato | 6CENTOTEAM', 'Report non trovato');
        exit;
    }

    $name = $report['title'];
    $slug = report_slug($report);
    $url = public_url($siteUrl, 'report/' . $slug);
    $description = seo_excerpt(!empty($report['description']) ? $report['description'] : (!empty($report['impressions']) ? $report['impressions'] : ''), 'Report post-uscita 6CENTOTEAM con percorso, chilometri, partecipanti, impressioni e gallery fotografica della community moto.', 160);
    $title = seo_excerpt($name . ' | Report uscita moto | 6CENTOTEAM', $name . ' | 6CENTOTEAM', 60);
    $galleryImages = report_gallery_images($report);
    $image = $galleryImages ? $galleryImages[0]['url'] : (!empty($report['image_url']) ? $report['image_url'] : $fallbackImage);
    $ride = null;
    $rideId = isset($report['ride_id']) ? (string) $report['ride_id'] : '';

    foreach ($uscite as $candidate) {
        if ($rideId !== '' && isset($candidate['id']) && (string) $candidate['id'] === $rideId) {
            $ride = $candidate;
            break;
        }
    }

    $schemas = array(
        array('@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $siteUrl, 'logo' => $logoUrl),
        breadcrumb_schema($siteUrl, 'Report uscite', public_url($siteUrl, '#uscite'), $name, $url),
        array(
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $name,
            'description' => $description,
            'image' => array($image),
            'datePublished' => !empty($report['report_date']) ? $report['report_date'] : date('Y-m-d'),
            'author' => array('@type' => 'Organization', 'name' => $siteName),
            'publisher' => array('@type' => 'Organization', 'name' => $siteName, 'logo' => array('@type' => 'ImageObject', 'url' => $logoUrl)),
            'mainEntityOfPage' => $url,
        ),
    );
    ?><!doctype html>
<html lang="it">
  <?php render_head(array('title' => $title, 'description' => $description, 'canonical' => $url, 'site_name' => $siteName, 'image' => $image, 'image_alt' => $title, 'og_type' => 'article', 'schemas' => $schemas)); ?>
  <body class="detail-page">
    <?php render_site_header(array('nav_links' => array(array('/#eventi', 'Eventi'), array('/#uscite', 'Uscite'), array('/#community', 'Community'), array('/#sponsor', 'Sponsor'), array('/#contatti', 'Contatti')))); ?>
    <main class="detail-layout">
      <a class="back-link" href="/#uscite">Torna alle uscite</a>
      <p class="eyebrow">Report post-uscita • Roma • Lazio • Abruzzo • Mototurismo</p>
      <h1><?= html_escape($name) ?></h1>
      <p class="detail-lead"><?= html_escape($description) ?></p>
      <dl class="ride-details detail-facts">
        <div><dt>Data report</dt><dd><?= html_escape(format_public_date(isset($report['report_date']) ? $report['report_date'] : '') ?: 'Da confermare') ?></dd></div>
        <div><dt>Km percorsi</dt><dd><?= html_escape(!empty($report['km_done']) ? $report['km_done'] . ' km' : 'Da aggiornare') ?></dd></div>
        <div><dt>Partecipanti</dt><dd><?= html_escape(!empty($report['participants_count']) ? $report['participants_count'] : 'Da aggiornare') ?></dd></div>
        <?php if ($ride): ?><div><dt>Uscita originale</dt><dd><a href="/uscite/<?= e_attr(ride_slug($ride)) ?>"><?= html_escape($ride['title']) ?></a></dd></div><?php endif; ?>
      </dl>
      <section class="detail-section"><h2>Com'e andata</h2><p><?= html_escape(!empty($report['description']) ? $report['description'] : 'Report in aggiornamento con racconto della giornata, ritmo del gruppo e momenti principali dell uscita.') ?></p></section>
      <?php if (!empty($report['route_done'])): ?><section class="detail-section"><h2>Percorso effettuato</h2><p><?= html_escape($report['route_done']) ?></p></section><?php endif; ?>
      <?php if (!empty($report['impressions'])): ?><section class="detail-section"><h2>Impressioni della giornata</h2><p><?= html_escape($report['impressions']) ?></p></section><?php endif; ?>
      <?php if (!empty($report['tips'])): ?><section class="detail-section"><h2>Consigli per rifare il giro</h2><p><?= html_escape($report['tips']) ?></p></section><?php endif; ?>
      <?php if ($galleryImages): ?><section class="detail-section"><h2>Gallery fotografica</h2><div class="report-gallery"><?php foreach ($galleryImages as $index => $imageItem): ?><figure><img src="<?= e_url($imageItem['url']) ?>" alt="<?= e_attr($imageItem['alt'] !== '' ? $imageItem['alt'] : $name . ' foto ' . ($index + 1)) ?>" loading="lazy" width="<?= e_attr((string) $imageItem['width']) ?>" height="<?= e_attr((string) $imageItem['height']) ?>"><figcaption><?= html_escape($siteName) ?> • report uscita moto</figcaption></figure><?php endforeach; ?></div></section><?php endif; ?>
      <?php $videoUrl = !empty($report['instagram_reel_url']) ? $report['instagram_reel_url'] : (!empty($report['video_url']) ? $report['video_url'] : ''); ?>
      <?php if ($videoUrl !== ''): ?><section class="detail-section report-video-consent"><h2>Video e reel</h2><p>Il video esterno non viene caricato automaticamente per mantenere la pagina veloce. Aprilo solo se vuoi visualizzarlo.</p><a class="maps-button" href="<?= e_url($videoUrl) ?>" target="_blank" rel="noopener noreferrer">Apri video o reel</a></section><?php endif; ?>
      <p class="detail-cta"><a class="button primary" href="/#contatti">Partecipa alla prossima uscita</a></p>
      <?php if ($uscite): ?><section class="detail-section"><h2>Altre uscite da scoprire</h2><div class="related-links"><?php foreach (array_slice($uscite, 0, 3) as $relatedRide): ?><a href="/uscite/<?= e_attr(ride_slug($relatedRide)) ?>"><?= html_escape($relatedRide['title']) ?></a><?php endforeach; ?></div></section><?php endif; ?>
    </main>
    <?php render_privacy_controls(); ?>
  </body>
</html><?php
    exit;
}

function render_partner_catalog_page($items, $siteUrl, $siteName, $logoUrl, $fallbackImage)
{
    $section = 'sponsor';
    $url = public_url($siteUrl, $section);
    $title = 'Partner 6CENTO TEAM | Catalogo sponsor moto Roma e Lazio';
    $description = 'Scopri officine, fotografi, negozi, creator e realta che supportano la community motociclistica 6CENTO TEAM tra Roma e Lazio.';
    $items = sponsor_featured_list($items, count($items));
    $categories = unique_sponsor_values($items, 'category');
    $cities = unique_sponsor_values($items, 'city');
    $levels = unique_sponsor_values($items, 'partner_level');
    $itemList = array();
    foreach (array_values($items) as $index => $item) {
        $itemList[] = array('@type' => 'ListItem', 'position' => $index + 1, 'name' => $item['name'], 'url' => public_url($siteUrl, 'sponsor/' . sponsor_slug($item)));
    }
    $schemas = array(
        array('@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $siteUrl, 'logo' => $logoUrl),
        array('@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => 'Partner 6CENTO TEAM', 'itemListElement' => $itemList),
    );
    ?><!doctype html>
<html lang="it">
  <?php render_head(array('title' => $title, 'description' => $description, 'canonical' => $url, 'site_name' => $siteName, 'image' => $fallbackImage, 'image_alt' => $title, 'schemas' => $schemas)); ?>
  <body class="partner-catalog-page">
    <?php render_site_header(); ?>
    <main class="partner-catalog">
      <section class="partner-catalog__hero">
        <div>
          <a class="partner-catalog__back" href="/">← Torna alla homepage</a>
          <p class="eyebrow">Partner • Sponsor • Convenzioni</p>
          <h1>Partner 6CENTO TEAM</h1>
          <p>Scopri officine, fotografi, negozi, creator e realtà che supportano la community.</p>
        </div>
        <a class="partner-catalog__cta" href="/#contatti">Vuoi diventare partner?</a>
      </section>

      <section class="partner-filters" aria-label="Filtri catalogo partner" data-partner-catalog>
        <div class="partner-filters__row">
          <label>
            <span>Cerca partner</span>
            <input type="search" data-partner-search placeholder="Nome sponsor, categoria o città">
          </label>
          <label>
            <span>Categoria</span>
            <select data-partner-filter="category">
              <option value="">Tutte</option>
              <?php foreach ($categories as $category): ?><option value="<?= e_attr($category) ?>"><?= html_escape($category) ?></option><?php endforeach; ?>
            </select>
          </label>
          <label>
            <span>Città / zona</span>
            <select data-partner-filter="city">
              <option value="">Tutte</option>
              <?php foreach ($cities as $city): ?><option value="<?= e_attr($city) ?>"><?= html_escape($city) ?></option><?php endforeach; ?>
            </select>
          </label>
          <label>
            <span>Livello</span>
            <select data-partner-filter="level">
              <option value="">Tutti</option>
              <?php foreach ($levels as $level): ?><option value="<?= e_attr($level) ?>"><?= html_escape($level) ?></option><?php endforeach; ?>
            </select>
          </label>
        </div>
        <div class="partner-filters__row partner-filters__row--compact">
          <label class="partner-filter-check">
            <input type="checkbox" data-partner-discount>
            <span>Solo convenzioni</span>
          </label>
          <label>
            <span>Ordina per</span>
            <select data-partner-sort>
              <option value="featured">Partner in evidenza prima</option>
              <option value="level">Livello partner più alto prima</option>
              <option value="name">Ordine alfabetico</option>
              <option value="latest">Ultimi inseriti</option>
            </select>
          </label>
          <button type="button" data-partner-reset>Reset filtri</button>
        </div>
      </section>

      <section class="partner-catalog__grid" aria-live="polite" data-partner-grid>
        <?php if ($items): ?>
          <?php foreach (array_values($items) as $index => $sponsor): ?>
            <?php
              $sponsorPublicUrl = '/sponsor/' . sponsor_slug($sponsor);
              $category = !empty($sponsor['category']) ? $sponsor['category'] : 'Partner';
              $city = !empty($sponsor['city']) ? $sponsor['city'] : 'Roma e Lazio';
              $level = !empty($sponsor['partner_level']) ? $sponsor['partner_level'] : 'Sponsor';
              $hasDiscount = sponsor_discount_visible($sponsor);
              $memberOnlyConvention = sponsor_is_member_only($sponsor);
              $searchText = trim($sponsor['name'] . ' ' . $category . ' ' . $city . ' ' . $level . ' ' . (!empty($sponsor['public_description']) ? $sponsor['public_description'] : ''));
              $dateValue = !empty($sponsor['authorized_at']) ? $sponsor['authorized_at'] : '';
            ?>
            <article class="partner-card"
              data-partner-card
              data-search="<?= e_attr(strtolower($searchText)) ?>"
              data-category="<?= e_attr(strtolower($category)) ?>"
              data-city="<?= e_attr(strtolower($city)) ?>"
              data-level="<?= e_attr(strtolower($level)) ?>"
              data-rank="<?= e_attr((string) sponsor_level_rank($level)) ?>"
              data-featured="<?= !empty($sponsor['featured']) ? '1' : '0' ?>"
              data-display-order="<?= e_attr((string) (isset($sponsor['display_order']) ? $sponsor['display_order'] : 2147483647)) ?>"
              data-index="<?= e_attr((string) $index) ?>"
              data-date="<?= e_attr($dateValue) ?>"
              data-discount="<?= $hasDiscount ? '1' : '0' ?>">
              <div class="partner-card__media">
                <?php if (!empty($sponsor['logo_url'])): ?>
                  <img src="<?= e_url($sponsor['logo_url']) ?>" alt="Logo <?= e_attr($sponsor['name']) ?>" loading="lazy" width="220" height="150">
                <?php else: ?>
                  <span><?= html_escape(sponsor_initials($sponsor['name'])) ?></span>
                <?php endif; ?>
              </div>
              <div class="partner-card__body">
                <div class="partner-card__badges">
                  <span><?= html_escape($level) ?></span>
                  <?php if ($memberOnlyConvention): ?><span class="partner-card__badge--red">🔒 Riservato ai membri</span><?php elseif ($hasDiscount): ?><span class="partner-card__badge--red">🎁 Convenzione attiva</span><?php endif; ?>
                  <?php if ($hasDiscount && !empty($sponsor['discount_pdf_url'])): ?><span class="partner-card__badge--voucher">🎟️ Voucher</span><?php endif; ?>
                </div>
                <h2><?= html_escape($sponsor['name']) ?></h2>
                <p class="partner-card__meta"><?= html_escape($category) ?> • <?= html_escape($city) ?></p>
                <p><?= html_escape(seo_excerpt(!empty($sponsor['public_description']) ? $sponsor['public_description'] : '', 'Partner della community 6CENTO TEAM.', 130)) ?></p>
              </div>
              <div class="partner-card__actions">
                <?php if (!empty($sponsor['instagram_url'])): ?><a href="<?= e_url($sponsor['instagram_url']) ?>" target="_blank" rel="noopener noreferrer">Instagram</a><?php endif; ?>
                <?php if (!empty($sponsor['website_url'])): ?><a href="<?= e_url($sponsor['website_url']) ?>" target="_blank" rel="noopener noreferrer">Sito web</a><?php endif; ?>
                <a href="/#contatti">Contatta</a>
                <a class="partner-card__primary" href="<?= e_attr($sponsorPublicUrl) ?>">Dettagli</a>
                <?php if ($hasDiscount && !empty($sponsor['discount_pdf_url']) && !empty($sponsor['id'])): ?>
                  <a class="partner-card__voucher" href="/download-voucher.php?id=<?= e_attr($sponsor['id']) ?>" download>🎟️ Scarica Voucher</a>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
      <p class="partner-catalog__empty" data-partner-empty hidden>Nessun partner trovato con questi filtri.</p>
    </main>
    <script nonce="<?= e_attr(app_security_nonce()) ?>">
      (function () {
        var root = document.querySelector('[data-partner-catalog]');
        var grid = document.querySelector('[data-partner-grid]');
        if (!root || !grid) {
          return;
        }
        var search = root.querySelector('[data-partner-search]');
        var filters = Array.prototype.slice.call(root.querySelectorAll('[data-partner-filter]'));
        var discount = root.querySelector('[data-partner-discount]');
        var sort = root.querySelector('[data-partner-sort]');
        var reset = root.querySelector('[data-partner-reset]');
        var empty = document.querySelector('[data-partner-empty]');
        var cards = Array.prototype.slice.call(grid.querySelectorAll('[data-partner-card]'));

        function normalize(value) {
          return String(value || '').toLowerCase().trim();
        }

        function applyCatalogFilters() {
          var query = normalize(search ? search.value : '');
          var visible = 0;
          var sorted = cards.slice();
          var sortValue = sort ? sort.value : 'featured';

          sorted.sort(function (a, b) {
            if (sortValue === 'name') {
              return a.querySelector('h2').textContent.localeCompare(b.querySelector('h2').textContent, 'it');
            }
            if (sortValue === 'latest') {
              if (b.dataset.date || a.dataset.date) {
                return normalize(b.dataset.date).localeCompare(normalize(a.dataset.date));
              }
              return parseInt(b.dataset.index || '0', 10) - parseInt(a.dataset.index || '0', 10);
            }
            if (sortValue === 'level') {
              return (parseInt(b.dataset.rank || '0', 10) - parseInt(a.dataset.rank || '0', 10))
                || (parseInt(a.dataset.displayOrder || '2147483647', 10) - parseInt(b.dataset.displayOrder || '2147483647', 10))
                || a.querySelector('h2').textContent.localeCompare(b.querySelector('h2').textContent, 'it');
            }
            return (parseInt(b.dataset.featured || '0', 10) - parseInt(a.dataset.featured || '0', 10))
              || (parseInt(b.dataset.rank || '0', 10) - parseInt(a.dataset.rank || '0', 10))
              || (parseInt(a.dataset.displayOrder || '2147483647', 10) - parseInt(b.dataset.displayOrder || '2147483647', 10))
              || a.querySelector('h2').textContent.localeCompare(b.querySelector('h2').textContent, 'it');
          });

          sorted.forEach(function (card) {
            grid.appendChild(card);
          });

          cards.forEach(function (card) {
            var matches = !query || normalize(card.dataset.search).indexOf(query) !== -1;
            filters.forEach(function (filter) {
              var value = normalize(filter.value);
              var field = filter.getAttribute('data-partner-filter');
              if (value && normalize(card.dataset[field]) !== value) {
                matches = false;
              }
            });
            if (discount && discount.checked && card.dataset.discount !== '1') {
              matches = false;
            }
            card.hidden = !matches;
            if (matches) {
              visible++;
            }
          });

          if (empty) {
            empty.hidden = visible !== 0;
          }
        }

        [search, discount, sort].forEach(function (control) {
          if (control) {
            control.addEventListener('input', applyCatalogFilters);
            control.addEventListener('change', applyCatalogFilters);
          }
        });
        filters.forEach(function (filter) {
          filter.addEventListener('change', applyCatalogFilters);
        });
        if (reset) {
          reset.addEventListener('click', function () {
            if (search) {
              search.value = '';
            }
            filters.forEach(function (filter) {
              filter.value = '';
            });
            if (discount) {
              discount.checked = false;
            }
            if (sort) {
              sort.value = 'featured';
            }
            applyCatalogFilters();
          });
        }
        applyCatalogFilters();
      })();
    </script>
    <?php render_privacy_controls(); ?>
  </body>
</html><?php
    exit;
}

function render_rides_catalog_page($items, $siteUrl, $siteName, $logoUrl, $fallbackImage)
{
    $items = recent_public_rides($items);
    $url = public_url($siteUrl, 'uscite');
    $title = 'Uscite moto e itinerari Roma e Lazio | 6CENTOTEAM';
    $description = 'Scopri tutte le uscite moto e gli itinerari 6CENTOTEAM tra Roma, Lazio e Abruzzo, con date, chilometri, durata e difficoltà.';
    $itemList = array();

    foreach ($items as $index => $item) {
        $itemList[] = array(
            '@type' => 'ListItem',
            'position' => $index + 1,
            'name' => $item['title'],
            'url' => public_url($siteUrl, 'uscite/' . ride_slug($item)),
        );
    }

    $schemas = array(
        array('@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $siteUrl, 'logo' => $logoUrl),
        array('@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => 'Uscite moto 6CENTOTEAM', 'itemListElement' => $itemList),
    );
    ?><!doctype html>
<html lang="it">
  <?php render_head(array('title' => $title, 'description' => $description, 'canonical' => $url, 'site_name' => $siteName, 'image' => $fallbackImage, 'image_alt' => $title, 'schemas' => $schemas)); ?>
  <body class="ride-catalog-page">
    <?php render_site_header(); ?>
    <main class="ride-catalog">
      <section class="ride-catalog__hero">
        <div>
          <a class="ride-catalog__back" href="/#uscite">← Torna alla homepage</a>
          <p class="eyebrow">Uscite moto • Itinerari • Mototurismo</p>
          <h1>Uscite e itinerari 6CENTOTEAM</h1>
          <p>Percorsi selezionati dalla community tra Roma, Lazio e Abruzzo, con tutte le informazioni utili per preparare il giro.</p>
        </div>
        <a class="ride-catalog__cta" href="/#contatti">Proponi un itinerario</a>
      </section>

      <section class="ride-filters" aria-label="Filtri uscite moto" data-ride-catalog>
        <label>
          <span>Cerca uscita</span>
          <input type="search" data-ride-search placeholder="Titolo, ritrovo o itinerario">
        </label>
        <label>
          <span>Difficoltà</span>
          <select data-ride-difficulty>
            <option value="">Tutte</option>
            <?php
              $difficulties = array();
              foreach ($items as $item) {
                  if (!empty($item['difficulty'])) {
                      $difficulties[$item['difficulty']] = true;
                  }
              }
              foreach (array_keys($difficulties) as $difficulty):
            ?>
              <option value="<?= e_attr(strtolower($difficulty)) ?>"><?= html_escape($difficulty) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>
          <span>Ordina per</span>
          <select data-ride-sort>
            <option value="recent">Più recenti</option>
            <option value="oldest">Meno recenti</option>
            <option value="distance">Distanza maggiore</option>
            <option value="name">Ordine alfabetico</option>
          </select>
        </label>
        <button type="button" data-ride-reset>Reset filtri</button>
      </section>

      <section class="ride-catalog__grid" aria-live="polite" data-ride-grid>
        <?php foreach ($items as $index => $ride): ?>
          <?php
            $rideUrl = '/uscite/' . ride_slug($ride);
            $searchText = trim($ride['title'] . ' ' . $ride['meeting_point'] . ' ' . $ride['itinerary'] . ' ' . $ride['description']);
            $timestamp = !empty($ride['start_datetime']) ? strtotime($ride['start_datetime']) : 0;
          ?>
          <article class="ride-catalog-card"
            data-ride-card
            data-search="<?= e_attr(strtolower($searchText)) ?>"
            data-difficulty="<?= e_attr(strtolower(isset($ride['difficulty']) ? $ride['difficulty'] : '')) ?>"
            data-date="<?= e_attr((string) $timestamp) ?>"
            data-distance="<?= e_attr((string) (!empty($ride['distance_km']) ? (float) $ride['distance_km'] : 0)) ?>">
            <a class="ride-catalog-card__media" href="<?= e_attr($rideUrl) ?>" aria-label="Apri <?= e_attr($ride['title']) ?>">
              <?php if (!empty($ride['image_url'])): ?>
                <img src="<?= e_url($ride['image_url']) ?>" alt="Itinerario moto <?= e_attr($ride['title']) ?>" loading="lazy" width="640" height="400">
              <?php else: ?>
                <span aria-hidden="true">6CT</span>
              <?php endif; ?>
              <time datetime="<?= e_attr(isset($ride['start_datetime']) ? $ride['start_datetime'] : '') ?>"><?= html_escape(format_public_date(isset($ride['start_datetime']) ? $ride['start_datetime'] : '') ?: 'Data da confermare') ?></time>
            </a>
            <div class="ride-catalog-card__body">
              <div class="ride-catalog-card__badges">
                <?php if (!empty($ride['difficulty'])): ?><span><?= html_escape($ride['difficulty']) ?></span><?php endif; ?>
                <?php if (!empty($ride['distance_km'])): ?><span><?= html_escape($ride['distance_km']) ?> km</span><?php endif; ?>
                <?php if (!empty($ride['duration_minutes'])): ?><span><?= html_escape(format_duration($ride['duration_minutes'])) ?></span><?php endif; ?>
              </div>
              <h2><a href="<?= e_attr($rideUrl) ?>"><?= html_escape($ride['title']) ?></a></h2>
              <p class="ride-catalog-card__meeting"><?= html_escape(!empty($ride['meeting_point']) ? 'Ritrovo: ' . $ride['meeting_point'] : 'Punto di ritrovo da confermare') ?></p>
              <p><?= html_escape(seo_excerpt(!empty($ride['description']) ? $ride['description'] : $ride['program_details'], 'Scheda itinerario in aggiornamento.', 150)) ?></p>
            </div>
            <div class="ride-catalog-card__actions">
              <?php if (!empty($ride['maps_url'])): ?><a href="<?= e_url($ride['maps_url']) ?>" target="_blank" rel="noopener noreferrer">Google Maps ↗</a><?php endif; ?>
              <button class="ride-catalog-card__primary" type="button" data-open-ride-detail="<?= e_attr($rideUrl) ?>" data-ride-title="<?= e_attr($ride['title']) ?>">Apri scheda</button>
            </div>
          </article>
        <?php endforeach; ?>
      </section>
      <p class="ride-catalog__empty" data-ride-empty<?= $items ? ' hidden' : '' ?>>Nessuna uscita trovata con questi filtri.</p>
    </main>
    <div class="ride-detail-modal" data-ride-detail-modal hidden>
      <button class="ride-detail-modal__backdrop" type="button" data-close-ride-detail aria-label="Chiudi scheda uscita"></button>
      <section class="ride-detail-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="ride-detail-modal-title">
        <h2 id="ride-detail-modal-title" class="visually-hidden">Scheda uscita</h2>
        <button class="ride-detail-modal__close" type="button" data-close-ride-detail aria-label="Chiudi scheda">×</button>
        <div class="ride-detail-modal__loader" data-ride-detail-loader role="status">Caricamento scheda...</div>
        <iframe data-ride-detail-frame title="Scheda uscita 6CENTOTEAM"></iframe>
      </section>
    </div>
    <script nonce="<?= e_attr(app_security_nonce()) ?>">
      (function () {
        var root = document.querySelector('[data-ride-catalog]');
        var grid = document.querySelector('[data-ride-grid]');
        if (!root || !grid) return;
        var search = root.querySelector('[data-ride-search]');
        var difficulty = root.querySelector('[data-ride-difficulty]');
        var sort = root.querySelector('[data-ride-sort]');
        var reset = root.querySelector('[data-ride-reset]');
        var empty = document.querySelector('[data-ride-empty]');
        var cards = Array.prototype.slice.call(grid.querySelectorAll('[data-ride-card]'));

        function normalize(value) {
          return String(value || '').toLowerCase().trim();
        }

        function updateCatalog() {
          var query = normalize(search ? search.value : '');
          var difficultyValue = normalize(difficulty ? difficulty.value : '');
          var sortValue = sort ? sort.value : 'recent';
          var visible = 0;
          var sorted = cards.slice();

          sorted.sort(function (a, b) {
            if (sortValue === 'name') return a.querySelector('h2').textContent.localeCompare(b.querySelector('h2').textContent, 'it');
            if (sortValue === 'distance') return Number(b.dataset.distance || 0) - Number(a.dataset.distance || 0);
            if (sortValue === 'oldest') return Number(a.dataset.date || 0) - Number(b.dataset.date || 0);
            return Number(b.dataset.date || 0) - Number(a.dataset.date || 0);
          });

          sorted.forEach(function (card) {
            var matches = (!query || normalize(card.dataset.search).indexOf(query) !== -1)
              && (!difficultyValue || normalize(card.dataset.difficulty) === difficultyValue);
            card.hidden = !matches;
            grid.appendChild(card);
            if (matches) visible++;
          });

          if (empty) empty.hidden = visible !== 0;
        }

        [search, difficulty, sort].forEach(function (control) {
          if (!control) return;
          control.addEventListener('input', updateCatalog);
          control.addEventListener('change', updateCatalog);
        });
        if (reset) {
          reset.addEventListener('click', function () {
            if (search) search.value = '';
            if (difficulty) difficulty.value = '';
            if (sort) sort.value = 'recent';
            updateCatalog();
          });
        }
        updateCatalog();

        var detailModal = document.querySelector('[data-ride-detail-modal]');
        var detailFrame = document.querySelector('[data-ride-detail-frame]');
        var detailLoader = document.querySelector('[data-ride-detail-loader]');
        var detailTitle = document.getElementById('ride-detail-modal-title');
        var previousFocus = null;
        var detailLoadTimer = null;

        function embeddedRideUrl(url) {
          return url + (url.indexOf('?') === -1 ? '?embed=1' : '&embed=1');
        }

        function closeRideDetail() {
          if (!detailModal || detailModal.hidden) return;
          detailModal.hidden = true;
          document.body.classList.remove('modal-open');
          if (detailLoadTimer) {
            window.clearTimeout(detailLoadTimer);
            detailLoadTimer = null;
          }
          if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
          previousFocus = null;
        }

        document.querySelectorAll('[data-open-ride-detail]').forEach(function (button) {
          button.addEventListener('click', function () {
            if (!detailModal || !detailFrame) return;
            previousFocus = button;
            var url = button.getAttribute('data-open-ride-detail');
            var title = button.getAttribute('data-ride-title') || 'Scheda uscita';
            var frameUrl = embeddedRideUrl(url);
            if (detailFrame.getAttribute('src') !== frameUrl) {
              detailModal.classList.add('is-loading');
              if (detailLoader) detailLoader.removeAttribute('aria-hidden');
              detailFrame.src = frameUrl;
              if (detailLoadTimer) window.clearTimeout(detailLoadTimer);
              detailLoadTimer = window.setTimeout(function () {
                detailModal.classList.remove('is-loading');
              }, 8000);
            }
            detailFrame.title = title;
            if (detailTitle) detailTitle.textContent = title;
            detailModal.hidden = false;
            document.body.classList.add('modal-open');
            var closeButton = detailModal.querySelector('.ride-detail-modal__close');
            if (closeButton) closeButton.focus();
          });
        });

        if (detailFrame) {
          detailFrame.addEventListener('load', function () {
            if (detailLoadTimer) {
              window.clearTimeout(detailLoadTimer);
              detailLoadTimer = null;
            }
            if (detailModal) detailModal.classList.remove('is-loading');
            if (detailLoader) detailLoader.setAttribute('aria-hidden', 'true');
          });
        }

        document.querySelectorAll('[data-close-ride-detail]').forEach(function (button) {
          button.addEventListener('click', closeRideDetail);
        });

        document.addEventListener('keydown', function (event) {
          if (event.key === 'Escape' && detailModal && !detailModal.hidden) closeRideDetail();
        });
      })();
    </script>
    <?php render_privacy_controls(); ?>
  </body>
</html><?php
    exit;
}

function render_listing_page($type, $items, $siteUrl, $siteName, $logoUrl, $fallbackImage)
{
    $isRideList = $type === 'uscite_index';
    $isEventList = $type === 'eventi_index';
    if ($isRideList) {
        render_rides_catalog_page($items, $siteUrl, $siteName, $logoUrl, $fallbackImage);
    }
    if (!$isRideList && !$isEventList) {
        render_partner_catalog_page($items, $siteUrl, $siteName, $logoUrl, $fallbackImage);
    }
    $section = $isRideList ? 'uscite' : ($isEventList ? 'eventi' : 'sponsor');
    $sectionName = $isRideList ? 'Uscite moto' : ($isEventList ? 'Eventi moto' : 'Sponsor');
    $url = public_url($siteUrl, $section);
    $title = $isRideList ? 'Uscite moto Roma e Lazio | 6CENTOTEAM' : ($isEventList ? 'Eventi moto Roma e Lazio | 6CENTOTEAM' : 'Sponsor moto Roma e Lazio | 6CENTOTEAM');
    $description = $isRideList
        ? 'Scopri le uscite moto 6CENTOTEAM tra Roma, Lazio, Castelli Romani e Abruzzo: itinerari, km, durata, difficolta e punto di ritrovo.'
        : ($isEventList
            ? 'Eventi moto, raduni e appuntamenti 6CENTOTEAM a Roma e nel Lazio, con date, luoghi e dettagli per partecipare alla community.'
            : 'Sponsor, partner e convenzioni pubbliche legate alla community motociclistica 6CENTOTEAM tra Roma e Lazio.');
    $itemList = array();
    foreach (array_values($items) as $index => $item) {
        $name = $isRideList || $isEventList ? $item['title'] : $item['name'];
        $path = $section . '/' . ($isRideList ? ride_slug($item) : ($isEventList ? event_slug($item) : sponsor_slug($item)));
        $itemList[] = array('@type' => 'ListItem', 'position' => $index + 1, 'name' => $name, 'url' => public_url($siteUrl, $path));
    }
    $schemas = array(
        array('@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $siteUrl, 'logo' => $logoUrl),
        array('@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => $sectionName . ' 6CENTOTEAM', 'itemListElement' => $itemList),
    );
    ?><!doctype html>
<html lang="it">
  <?php render_head(array('title' => $title, 'description' => $description, 'canonical' => $url, 'site_name' => $siteName, 'image' => $fallbackImage, 'image_alt' => $title, 'schemas' => $schemas)); ?>
  <body class="detail-page">
    <?php render_site_header(); ?>
    <main class="detail-layout">
      <a class="back-link" href="/">Torna alla homepage</a>
      <p class="eyebrow"><?= html_escape($sectionName) ?> • Roma • Lazio • Castelli Romani • Abruzzo</p>
      <h1><?= html_escape($sectionName) ?> 6CENTOTEAM</h1>
      <p class="detail-lead"><?= html_escape($description) ?></p>
      <?php if ($items): ?><section class="detail-section"><h2><?= html_escape($isRideList ? 'Schede uscita indicizzabili' : ($isEventList ? 'Appuntamenti pubblici' : 'Partner pubblici')) ?></h2><div class="related-links"><?php foreach ($items as $item): ?><?php $name = $isRideList || $isEventList ? $item['title'] : $item['name']; $slug = $isRideList ? ride_slug($item) : ($isEventList ? event_slug($item) : sponsor_slug($item)); $requiresApplication = $isEventList && !empty($item['use_candidature']); ?><a href="<?= e_attr($requiresApplication && !empty($item['id']) ? '/eventi/candidatura?event_id=' . rawurlencode($item['id']) : '/' . $section . '/' . $slug) ?>"><?= html_escape($name) ?><?= $requiresApplication ? ' · Candidati' : '' ?></a><?php endforeach; ?></div></section><?php else: ?><section class="detail-section"><h2>Contenuti in aggiornamento</h2><p>Nuove schede pubbliche saranno disponibili appena confermate dal team.</p></section><?php endif; ?>
    </main>
    <?php render_privacy_controls(); ?>
  </body>
</html><?php
    exit;
}

function render_catalog_page($collections, $products, $sponsors, $catalogUnavailable, $sponsorsUnavailable, $siteUrl, $siteName, $logoUrl, $fallbackImage, $instagramUrl, $tiktokUrl)
{
    $url = public_url($siteUrl, 'catalogo');
    $title = 'Catalogo 6CENTO TEAM | Moto Culture Network';
    $description = 'Collezioni 6CENTO TEAM nate dalla cultura moto, dalla strada e dalla community. Scopri i capi e acquista sui provider ufficiali Print-On-Demand.';
    $productsByCollection = array();
    foreach ($products as $product) {
        $collectionId = isset($product['collection_id']) ? (string) $product['collection_id'] : '';
        if ($collectionId !== '') {
            $productsByCollection[$collectionId][] = $product;
        }
    }

    $heroImage = $fallbackImage;
    foreach ($collections as $collection) {
        if (!empty($collection['is_featured']) && !empty($collection['hero_image_url'])) {
            $heroImage = $collection['hero_image_url'];
            break;
        }
        if ($heroImage === $fallbackImage && !empty($collection['hero_image_url'])) {
            $heroImage = $collection['hero_image_url'];
        }
    }

    $itemList = array();
    foreach (array_values($products) as $index => $product) {
        $itemList[] = array('@type' => 'ListItem', 'position' => $index + 1, 'name' => $product['name'], 'url' => $product['external_url']);
    }
    $schemas = array(
        array('@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $siteUrl, 'logo' => $logoUrl),
        array('@context' => 'https://schema.org', '@type' => 'CollectionPage', 'name' => $title, 'url' => $url, 'description' => $description),
        array('@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => 'Collezioni 6CENTO TEAM', 'itemListElement' => $itemList),
    );
    $featuredSponsors = sponsor_featured_list($sponsors, 4);
    ?><!doctype html>
<html lang="it">
  <?php render_head(array(
      'title' => $title,
      'description' => $description,
      'keywords' => '6CENTO TEAM, abbigliamento moto, moto culture, garage culture, community motociclistica, merchandising moto',
      'theme_color' => '#090909',
      'canonical' => $url,
      'site_name' => $siteName,
      'image' => $heroImage,
      'image_alt' => 'Catalogo e collezioni 6CENTO TEAM',
      'schemas' => $schemas,
  )); ?>
  <body class="catalog-page">
    <a class="skip-link" href="#catalog-main">Vai al contenuto</a>
    <?php render_site_header(array(
        'with_toggle' => true,
        'nav_links' => array(
            array('https://6cento-team-shop.fourthwall.com/en-eur', 'Collezioni', true),
            array('/catalogo#community', 'Community'),
            array('/catalogo#partner', 'Partner'),
            array('/uscite', 'Uscite'),
            array('/', 'Home'),
        ),
    )); ?>

    <main id="catalog-main">
      <section class="catalog-hero" aria-labelledby="catalog-title">
        <?php if ($heroImage !== ''): ?><img class="catalog-hero__image" src="<?= e_url($heroImage) ?>" alt="" fetchpriority="high" decoding="async" width="1600" height="1000"><?php endif; ?>
        <div class="catalog-hero__content">
          <p class="catalog-kicker">Moto Culture Network</p>
          <h1 id="catalog-title">6CENTO<br>TEAM</h1>
          <p class="catalog-claim">Non è merch. È appartenenza.</p>
          <div class="catalog-hero__actions">
            <a class="button primary" href="#collezioni">Scopri la collezione</a>
            <a class="button ghost" href="#community">Unisciti alla community</a>
          </div>
        </div>
        <p class="catalog-hero__note">Designed for the road. Built by the community.</p>
      </section>

      <section id="collezioni" class="catalog-section catalog-collections" aria-labelledby="collections-title">
        <div class="catalog-section__heading">
          <p class="eyebrow">Le collezioni</p>
          <h2 id="collections-title">Segni di strada, garage e appartenenza.</h2>
          <p>Ogni collezione nasce dentro la cultura 6CENTO TEAM. Gli acquisti vengono gestiti direttamente dai provider ufficiali Print-On-Demand.</p>
        </div>

        <?php if ($catalogUnavailable && !$collections): ?>
          <div class="catalog-empty" role="status"><strong>Catalogo in aggiornamento.</strong><span>Le collezioni torneranno disponibili a breve.</span></div>
        <?php elseif (!$collections): ?>
          <div class="catalog-empty"><strong>La prossima collezione sta prendendo forma.</strong><span>Ci vediamo in garage.</span></div>
        <?php else: ?>
          <?php foreach ($collections as $collection): ?>
            <?php $collectionProducts = isset($productsByCollection[$collection['id']]) ? $productsByCollection[$collection['id']] : array(); ?>
            <article id="collection-<?= e_attr($collection['slug']) ?>" class="catalog-collection">
              <div class="catalog-collection__intro">
                <div class="catalog-collection__media">
                  <?php if ($collection['hero_image_url'] !== ''): ?>
                    <img src="<?= e_url($collection['hero_image_url']) ?>" alt="<?= e_attr($collection['name']) ?> — collezione 6CENTO TEAM" loading="lazy" decoding="async" width="1200" height="800">
                  <?php else: ?>
                    <span aria-hidden="true">6C</span>
                  <?php endif; ?>
                </div>
                <div class="catalog-collection__copy">
                  <?php if (!empty($collection['is_featured'])): ?><small>Collezione in evidenza</small><?php endif; ?>
                  <h3><?= html_escape($collection['name']) ?></h3>
                  <?php if ($collection['short_description'] !== ''): ?><p><?= html_escape($collection['short_description']) ?></p><?php endif; ?>
                </div>
              </div>

              <?php if ($collectionProducts): ?>
                <div class="catalog-products" aria-label="Prodotti <?= e_attr($collection['name']) ?>">
                  <?php foreach ($collectionProducts as $product): ?>
                    <article class="catalog-product">
                      <div class="catalog-product__media">
                        <img src="<?= e_url($product['image_url']) ?>" alt="<?= e_attr($product['name']) ?>" loading="lazy" decoding="async" width="720" height="900">
                        <?php if ($product['badge'] !== ''): ?><span class="catalog-product__badge"><?= html_escape($product['badge']) ?></span><?php endif; ?>
                      </div>
                      <div class="catalog-product__body">
                        <div>
                          <h4><?= html_escape($product['name']) ?></h4>
                          <?php if ($product['short_description'] !== ''): ?><p><?= html_escape($product['short_description']) ?></p><?php endif; ?>
                        </div>
                        <a href="<?= e_url($product['external_url']) ?>" target="_blank" rel="noopener noreferrer external" aria-label="<?= e_attr(($product['provider'] !== '' ? 'Acquista ' : 'Scopri ') . $product['name'] . ' — si apre in una nuova scheda') ?>">
                          <?= $product['provider'] !== '' ? 'Acquista' : 'Scopri' ?><span aria-hidden="true">↗</span>
                        </a>
                      </div>
                    </article>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <p class="catalog-collection__waiting">Nuovi pezzi in arrivo.</p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

      <section id="community" class="catalog-community" aria-labelledby="catalog-community-title">
        <div class="catalog-community__statement">
          <p class="eyebrow">6CENTO in movimento</p>
          <h2 id="catalog-community-title">Indossa.<br>Guida.<br>Condividi.</h2>
        </div>
        <div class="catalog-community__content">
          <p>La collezione vive davvero quando esce dal pacco: nei ritrovi, sulle curve, nelle soste e nelle storie della community.</p>
          <div class="feature-grid">
            <article class="feature-card"><h3>Indossa</h3><p>Porta con te il segno del team, dentro e fuori dal garage.</p></article>
            <article class="feature-card"><h3>Guida</h3><p>La strada resta il luogo dove la community prende forma.</p></article>
            <article class="feature-card"><h3>Condividi</h3><p>Tagga 6CENTO TEAM e racconta il tuo modo di vivere la moto.</p></article>
          </div>
          <?php render_social_links($instagramUrl, $tiktokUrl, 'light'); ?>
        </div>
      </section>

      <section id="partner" class="section sponsors catalog-partners" aria-labelledby="catalog-partners-title">
        <div>
          <p class="eyebrow">Partner</p>
          <h2 id="catalog-partners-title">La rete che corre con noi.</h2>
          <p>Officine, brand e realtà che condividono la cultura motociclistica 6CENTO TEAM.</p>
          <p><a class="button ghost on-light" href="/sponsor">Vedi tutti i partner</a></p>
        </div>
        <div class="sponsor-grid" aria-label="Partner 6CENTO TEAM">
          <?php if ($sponsorsUnavailable && !$featuredSponsors): ?>
            <div class="sponsor-empty">Partner in aggiornamento</div>
          <?php elseif ($featuredSponsors): ?>
            <?php foreach ($featuredSponsors as $sponsor): ?>
              <article class="sponsor-card">
                <div class="sponsor-media">
                  <?php if (!empty($sponsor['logo_url'])): ?>
                    <img class="sponsor-logo" src="<?= e_url($sponsor['logo_url']) ?>" alt="Logo <?= e_attr($sponsor['name']) ?>" loading="lazy" decoding="async" width="180" height="120">
                  <?php else: ?>
                    <span class="sponsor-initials" aria-hidden="true"><?= html_escape(sponsor_initials($sponsor['name'])) ?></span>
                  <?php endif; ?>
                </div>
                <small class="sponsor-level"><?= html_escape(!empty($sponsor['partner_level']) ? $sponsor['partner_level'] : 'Partner') ?></small>
                <h3><?= html_escape($sponsor['name']) ?></h3>
                <?php if (!empty($sponsor['public_description'])): ?><p class="sponsor-description"><?= html_escape($sponsor['public_description']) ?></p><?php endif; ?>
                <a class="sponsor-detail-link" href="/sponsor/<?= e_attr(sponsor_slug($sponsor)) ?>">Scopri partner</a>
              </article>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="sponsor-empty">Nuovi partner in arrivo</div>
          <?php endif; ?>
        </div>
      </section>
    </main>

    <footer class="site-footer">
      <div>
        <strong>6cento Team</strong>
        <p>Moto Culture Network • Roma</p>
        <div class="site-footer__socials"><?php render_social_links($instagramUrl, $tiktokUrl); ?></div>
      </div>
      <nav aria-label="Link del sito">
        <a href="/">Home</a>
        <a href="/uscite">Uscite</a>
        <a href="/sponsor">Partner</a>
        <a href="/privacy.html">Privacy</a>
        <a href="/termini.html">Termini</a>
      </nav>
      <p class="legal-note">Gli acquisti sono conclusi sui siti dei provider esterni, responsabili di ordine, pagamento, produzione e spedizione.</p>
    </footer>

    <?php render_privacy_controls(); ?>
    <script nonce="<?= e_attr(app_security_nonce()) ?>">
      (function () {
        var toggle = document.querySelector('.nav-toggle');
        var menu = document.getElementById('menu');
        if (!toggle || !menu) return;
        toggle.addEventListener('click', function () {
          var open = toggle.getAttribute('aria-expanded') === 'true';
          toggle.setAttribute('aria-expanded', open ? 'false' : 'true');
          menu.classList.toggle('is-open', !open);
          document.body.classList.toggle('nav-open', !open);
        });
        menu.querySelectorAll('a').forEach(function (link) {
          link.addEventListener('click', function () {
            toggle.setAttribute('aria-expanded', 'false');
            menu.classList.remove('is-open');
            document.body.classList.remove('nav-open');
          });
        });
      })();
    </script>
  </body>
</html><?php
    exit;
}

function render_static_seo_page($type, $siteUrl, $siteName, $logoUrl, $fallbackImage)
{
    $isCommunity = $type === 'community_index';
    $section = $isCommunity ? 'community' : 'contatti';
    $url = public_url($siteUrl, $section);
    $title = $isCommunity ? 'Community moto Roma e Lazio | 6CENTOTEAM' : 'Contatti 6CENTOTEAM | Community moto Roma';
    $description = $isCommunity
        ? '6CENTOTEAM è una community motociclistica di Roma e Lazio per uscite moto, eventi, itinerari, raduni e mototurismo in gruppo.'
        : 'Contatta 6CENTOTEAM per partecipare a uscite moto, proporre itinerari, eventi, raduni o collaborazioni con la community di Roma e Lazio.';
    $schemas = array(
        array('@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $siteUrl, 'logo' => $logoUrl),
        breadcrumb_schema($siteUrl, $isCommunity ? 'Community' : 'Contatti', $url, $isCommunity ? 'Community' : 'Contatti', $url),
    );
    ?><!doctype html>
<html lang="it">
  <?php render_head(array('title' => $title, 'description' => $description, 'canonical' => $url, 'site_name' => $siteName, 'image' => $fallbackImage, 'image_alt' => $title, 'schemas' => $schemas)); ?>
  <body class="detail-page">
    <?php render_site_header(array('nav_links' => array(array('/eventi', 'Eventi'), array('/uscite', 'Uscite'), array('/community', 'Community'), array('https://6cento-team-shop.fourthwall.com/en-eur', 'Catalogo', true), array('/sponsor', 'Sponsor'), array('/contatti', 'Contatti')))); ?>
    <main class="detail-layout">
      <a class="back-link" href="/#<?= e_attr($section) ?>">Vai alla sezione homepage</a>
      <p class="eyebrow"><?= $isCommunity ? 'Community' : 'Contatti' ?> • Roma • Lazio</p>
      <h1><?= html_escape($isCommunity ? 'Community 6CENTOTEAM' : 'Contatti 6CENTOTEAM') ?></h1>
      <p class="detail-lead"><?= html_escape($description) ?></p>
      <p class="detail-cta"><a class="button primary" href="/#<?= e_attr($section) ?>"><?= html_escape($isCommunity ? 'Scopri la community' : 'Apri il modulo contatti') ?></a></p>
    </main>
    <?php render_privacy_controls(); ?>
  </body>
</html><?php
    exit;
}

if (isset($_GET['seo_sitemap'])) {
    header('Content-Type: application/xml; charset=utf-8');
    echo sitemap_xml($siteUrl, $uscite, $events, $sponsors, $reports);
    exit;
}

$routeType = isset($_GET['seo_type']) ? trim((string) $_GET['seo_type']) : '';
$routeType = $routeType === '' && $isCatalogRequest ? 'catalogo_index' : $routeType;
$routeSlug = isset($_GET['slug']) ? seo_slug($_GET['slug']) : '';
if ($routeType === 'catalogo_index') {
    render_catalog_page($catalogCollections, $catalogProducts, $sponsors, $catalogUnavailable, $sponsorsUnavailable, $siteUrl, $siteName, $logoUrl, $heroImageUrl, $instagramUrl, $tiktokUrl);
} elseif ($routeType === 'uscite_index') {
    render_listing_page($routeType, $uscite, $siteUrl, $siteName, $logoUrl, $heroImageUrl);
} elseif ($routeType === 'eventi_index') {
    render_listing_page($routeType, $events, $siteUrl, $siteName, $logoUrl, $heroImageUrl);
} elseif ($routeType === 'sponsor_index') {
    render_listing_page($routeType, $sponsors, $siteUrl, $siteName, $logoUrl, $heroImageUrl);
} elseif ($routeType === 'community_index' || $routeType === 'contatti_index') {
    render_static_seo_page($routeType, $siteUrl, $siteName, $logoUrl, $heroImageUrl);
}
if ($routeType !== '' && $routeSlug !== '') {
    if ($routeType === 'uscita') {
        $entity = find_entity_by_slug($uscite, $routeSlug, 'ride_slug');
        render_detail_page('uscita', $entity, $siteUrl, $siteName, $logoUrl, $heroImageUrl, array_values(array_filter($uscite, function ($ride) use ($routeSlug) { return ride_slug($ride) !== $routeSlug; })));
    } elseif ($routeType === 'evento') {
        $entity = find_entity_by_slug($events, $routeSlug, 'event_slug');
        render_detail_page('evento', $entity, $siteUrl, $siteName, $logoUrl, $heroImageUrl, array_values(array_filter($events, function ($event) use ($routeSlug) { return event_slug($event) !== $routeSlug; })));
    } elseif ($routeType === 'sponsor') {
        $entity = find_entity_by_slug($sponsors, $routeSlug, 'sponsor_slug');
        render_detail_page('sponsor', $entity, $siteUrl, $siteName, $logoUrl, $heroImageUrl, array_values(array_filter($sponsors, function ($sponsor) use ($routeSlug) { return sponsor_slug($sponsor) !== $routeSlug; })));
    } elseif ($routeType === 'report') {
        $entity = find_entity_by_slug($reports, $routeSlug, 'report_slug');
        render_report_page($entity, $siteUrl, $siteName, $logoUrl, $heroImageUrl, $uscite);
    }
}
?><!doctype html>
<html lang="it">
  <?php render_head(array('title' => $metaTitle, 'description' => $metaDescription, 'keywords' => $metaKeywords, 'theme_color' => '#090909', 'canonical' => $siteUrl, 'site_name' => $siteName, 'image' => $heroImageUrl, 'image_alt' => 'Community motociclistica 6CENTO TEAM', 'icon' => 'assets/logo.jpeg', 'apple_touch_icon' => 'assets/logo.jpeg', 'stylesheet' => 'styles.css?v=' . filemtime(__DIR__ . '/styles.css'), 'preloads' => array(array('href' => 'assets/logo.jpeg', 'as' => 'image'), array('href' => 'assets/hero-moto-community.png', 'as' => 'image')), 'schemas' => array_merge(array($structuredOrganization, faq_schema()), $homeEventSchemas)), function () { ?>
    <style nonce="<?= e_attr(app_security_nonce()) ?>">
      #sponsor.sponsors {
        background: #f6efe2;
      }

      .map-preview img,
      .uscita-map img {
        display: block;
        width: 100%;
        height: 100%;
        object-fit: cover;
      }

      .ride-resource-links {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin: 18px 0;
      }

      #sponsor .sponsor-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(280px, 320px));
        gap: 16px;
        align-items: stretch;
        justify-content: center;
      }

      #sponsor .sponsor-carousel {
        position: relative;
        width: min(100%, 760px);
        margin: 0 auto;
        min-width: 0;
        padding: 14px 14px 12px;
        border: 1px solid rgba(23, 19, 14, 0.1);
        border-radius: 22px;
        background:
          radial-gradient(circle at 50% 0, rgba(255, 255, 255, 0.86), transparent 48%),
          rgba(231, 222, 212, 0.34);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.72);
      }

      #sponsor .sponsor-carousel .sponsor-grid {
        display: flex;
        justify-content: flex-start;
        overflow-x: auto;
        overscroll-behavior-x: contain;
        scroll-behavior: smooth;
        scroll-snap-type: x mandatory;
        scrollbar-width: none;
        padding: 4px 44px 18px;
      }

      #sponsor .sponsor-carousel .sponsor-grid::-webkit-scrollbar {
        display: none;
      }

      #sponsor .sponsor-carousel::before,
      #sponsor .sponsor-carousel::after {
        position: absolute;
        top: 14px;
        bottom: 68px;
        z-index: 2;
        width: 34px;
        pointer-events: none;
        content: "";
      }

      #sponsor .sponsor-carousel::before {
        left: 14px;
        background: linear-gradient(90deg, rgba(236, 226, 213, 0.96), rgba(236, 226, 213, 0));
      }

      #sponsor .sponsor-carousel::after {
        right: 14px;
        background: linear-gradient(270deg, rgba(236, 226, 213, 0.96), rgba(236, 226, 213, 0));
      }

      #sponsor .sponsor-carousel .sponsor-card {
        flex: 0 0 clamp(280px, 30vw, 320px);
        scroll-snap-align: center;
      }

      #sponsor .sponsor-carousel__controls {
        display: flex;
        width: fit-content;
        justify-content: center;
        gap: 10px;
        margin: 0 auto;
      }

      #sponsor .sponsor-carousel__button {
        display: inline-flex !important;
        width: 44px !important;
        height: 44px !important;
        align-items: center;
        justify-content: center;
        border: 1px solid rgba(23, 19, 14, 0.14);
        border-radius: 50%;
        color: #17130e;
        background: rgba(255, 250, 241, 0.92);
        box-shadow: 0 7px 18px rgba(24, 19, 13, 0.08);
        cursor: pointer;
        transition: transform 160ms ease, background-color 160ms ease, border-color 160ms ease;
      }

      #sponsor .sponsor-carousel__button svg {
        width: 18px;
        height: 18px;
      }

      #sponsor .sponsor-card,
      #sponsor .sponsor-empty {
        min-width: 0;
        border: 1px solid rgba(23, 19, 14, 0.12);
        border-radius: 18px;
        background: rgba(255, 252, 246, 0.92);
        box-shadow: none;
      }

      #sponsor .sponsor-card {
        display: flex;
        width: 100%;
        min-height: 0;
        flex-direction: column;
        align-items: center;
        padding: 20px;
        text-align: center;
        transition: transform 180ms ease, box-shadow 180ms ease, border-color 180ms ease;
      }

      #sponsor .sponsor-media {
        display: flex;
        min-height: 104px;
        align-items: center;
        justify-content: center;
        margin-bottom: 10px;
      }

      #sponsor .sponsor-logo {
        display: block;
        width: 104px;
        height: 104px;
        border-radius: 14px;
        object-fit: contain;
        padding: 8px;
        background: #fffaf4;
        box-shadow: 0 10px 22px rgba(24, 19, 13, 0.08);
      }

      #sponsor .sponsor-initials {
        display: grid;
        width: 104px;
        height: 104px;
        place-items: center;
        border-radius: 14px;
        background: linear-gradient(135deg, #17130e, #7c6a48);
        color: #fff8ec;
        font-size: 1.6rem;
        font-weight: 800;
        letter-spacing: 0;
        box-shadow: 0 10px 22px rgba(24, 19, 13, 0.08);
      }

      #sponsor .sponsor-level {
        display: inline-flex;
        width: fit-content;
        max-width: 100%;
        align-items: center;
        justify-content: center;
        border: 1px solid rgba(139, 108, 50, 0.25);
        border-radius: 999px;
        margin: 2px auto 0;
        padding: 5px 10px;
        background: #fff7e8;
        color: #7a5b20;
        font-size: 0.72rem;
        font-weight: 800;
        line-height: 1;
        text-transform: uppercase;
      }

      #sponsor .sponsor-card h3 {
        margin: 12px 0 8px;
        color: #17130e;
        font-size: 1.2rem;
        line-height: 1.15;
      }

      #sponsor .sponsor-description {
        display: -webkit-box;
        overflow: hidden;
        margin: 0;
        color: rgba(23, 19, 14, 0.74);
        font-size: 0.9rem;
        line-height: 1.45;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 4;
      }

      #sponsor .sponsor-meta {
        margin: 12px 0 0;
        color: rgba(23, 19, 14, 0.52);
        font-size: 0.78rem;
        font-weight: 700;
        letter-spacing: 0;
        text-transform: uppercase;
      }

      #sponsor .sponsor-links {
        display: flex;
        justify-content: center;
        gap: 8px;
        margin-top: auto;
        padding-top: 16px;
      }

      #sponsor .sponsor-links a {
        display: inline-flex !important;
        width: 44px !important;
        height: 44px !important;
        min-width: 44px !important;
        min-height: 44px !important;
        max-width: 44px !important;
        max-height: 44px !important;
        align-items: center !important;
        justify-content: center !important;
        flex: 0 0 44px !important;
        padding: 0 !important;
        place-items: center;
        border: 1px solid rgba(23, 19, 14, 0.12);
        border-radius: 50% !important;
        color: #17130e !important;
        background: #fffaf1;
        font-size: 0 !important;
        line-height: 1 !important;
        text-decoration: none;
        transition: transform 160ms ease, background-color 160ms ease, border-color 160ms ease;
      }

	      #sponsor .sponsor-links svg {
	        display: block !important;
	        width: 17px !important;
	        height: 17px !important;
        color: currentColor;
	        flex: 0 0 17px;
	      }

	      #sponsor .sponsor-detail-link {
	        display: inline-flex;
	        min-height: 42px;
	        align-items: center;
	        justify-content: center;
	        margin-top: 14px;
	        padding: 0 16px;
	        border: 1px solid rgba(206, 18, 18, 0.18);
	        border-radius: 999px;
	        color: #17130e;
	        background: rgba(255, 250, 241, 0.88);
	        font-size: 0.84rem;
	        font-weight: 900;
	        text-decoration: none;
	        transition: transform 160ms ease, color 160ms ease, border-color 160ms ease, background-color 160ms ease;
	      }

	      #sponsor .sponsor-detail-link::after {
	        content: "›";
	        margin-left: 8px;
	        color: #ce1212;
	        font-size: 1.15rem;
	        line-height: 1;
	      }

      #sponsor .sponsor-voucher-link {
        display: inline-flex;
        min-height: 42px;
        align-items: center;
        justify-content: center;
        margin-top: 8px;
        padding: 0 16px;
        color: #fff;
        background: linear-gradient(135deg, #ce1212, #ef2a22);
        border: 1px solid rgba(206, 18, 18, 0.42);
        border-radius: 999px;
        font-size: 0.8rem;
        font-weight: 900;
        text-decoration: none;
        transition: transform 160ms ease, box-shadow 160ms ease;
      }

      #sponsor .sponsor-empty {
        grid-column: 1 / -1;
        padding: 26px;
        color: rgba(23, 19, 14, 0.72);
        font-weight: 800;
        text-align: center;
      }

      @media (hover: hover) and (pointer: fine) {
        #sponsor .sponsor-card:hover {
          transform: translateY(-3px);
          border-color: rgba(139, 108, 50, 0.28);
          box-shadow: none;
        }

	        #sponsor .sponsor-links a:hover {
	          transform: translateY(-1px);
	          border-color: rgba(139, 108, 50, 0.32);
	          background: #fff3dc;
	        }

	        #sponsor .sponsor-detail-link:hover {
	          transform: translateY(-1px);
	          color: #ce1212;
	          border-color: rgba(206, 18, 18, 0.32);
	          background: #fff3dc;
	        }

        #sponsor .sponsor-voucher-link:hover {
          transform: translateY(-1px);
          box-shadow: 0 10px 24px rgba(206, 18, 18, 0.2);
        }

        #sponsor .sponsor-carousel__button:hover {
          transform: translateY(-1px);
          border-color: rgba(139, 108, 50, 0.32);
          background: #fff3dc;
        }
      }

      @media (max-width: 980px) {
        #sponsor .sponsor-grid {
          grid-template-columns: repeat(2, minmax(300px, 340px));
        }
      }

      @media (max-width: 640px) {
        #sponsor .sponsor-carousel {
          width: 100%;
          padding: 10px 10px 12px;
          border-radius: 18px;
        }

        #sponsor .sponsor-carousel .sponsor-grid {
          padding-right: 28px;
          padding-left: 28px;
        }

        #sponsor .sponsor-carousel::before,
        #sponsor .sponsor-carousel::after {
          width: 20px;
        }

        #sponsor .sponsor-carousel::before {
          left: 10px;
        }

        #sponsor .sponsor-carousel::after {
          right: 10px;
        }

        #sponsor .sponsor-grid {
          grid-template-columns: minmax(0, 100%);
        }

        #sponsor .sponsor-carousel .sponsor-card {
          flex-basis: min(86vw, 340px);
        }

        #sponsor .sponsor-card {
          padding: 20px;
        }
      }

      #sponsor.sponsors {
        background:
          radial-gradient(circle at 12% 0, rgba(206, 18, 18, 0.18), transparent 34%),
          radial-gradient(circle at 82% 12%, rgba(255, 255, 255, 0.08), transparent 28%),
          linear-gradient(135deg, #080808 0%, #151515 54%, #0b0606 100%);
        color: #fff;
      }

      #sponsor.sponsors h2,
      #sponsor.sponsors p {
        color: #fff;
      }

      #sponsor.sponsors .section-text p,
      #sponsor .sponsor-disclaimer {
        color: rgba(255, 255, 255, 0.74);
      }

      #sponsor .sponsor-disclaimer {
        border-left-color: #ef2a22;
      }

      #sponsor .sponsor-disclaimer a {
        color: #ff514b;
      }

      #sponsor .button.on-light {
        color: #fff;
        border-color: rgba(255, 255, 255, 0.2);
        background: rgba(255, 255, 255, 0.06);
      }

      #sponsor .sponsor-carousel {
        border-color: rgba(255, 255, 255, 0.12);
        background:
          radial-gradient(circle at 50% 0, rgba(206, 18, 18, 0.14), transparent 46%),
          rgba(255, 255, 255, 0.055);
      }

      #sponsor .sponsor-card,
      #sponsor .sponsor-empty {
        background:
          linear-gradient(145deg, rgba(255, 255, 255, 0.075), rgba(255, 255, 255, 0.03)),
          #111;
        border-color: rgba(255, 255, 255, 0.13);
      }

      #sponsor .sponsor-card h3 {
        color: #fff;
      }

      #sponsor .sponsor-description {
        color: rgba(255, 255, 255, 0.72);
      }

      #sponsor .sponsor-meta {
        color: rgba(255, 255, 255, 0.52);
      }

      #sponsor .sponsor-level {
        color: #fff;
        background: rgba(206, 18, 18, 0.18);
        border-color: rgba(239, 42, 34, 0.38);
      }

      #sponsor .sponsor-detail-link,
      #sponsor .sponsor-voucher-link,
      #sponsor .sponsor-links a,
      #sponsor .sponsor-carousel__button {
        color: #fff !important;
        background: rgba(255, 255, 255, 0.06);
        border-color: rgba(255, 255, 255, 0.16);
      }

      #sponsor .sponsor-detail-link {
        border-color: rgba(239, 42, 34, 0.36);
      }

      #sponsor .sponsor-carousel::before {
        background: linear-gradient(90deg, rgba(14, 14, 14, 0.96), rgba(14, 14, 14, 0));
      }

      #sponsor .sponsor-carousel::after {
        background: linear-gradient(270deg, rgba(14, 14, 14, 0.96), rgba(14, 14, 14, 0));
      }
    </style>
  <?php }); ?>
  <body>
    <a class="skip-link" href="#contenuto">Vai al contenuto</a>

    <?php render_site_header(array('brand_href' => '#home', 'brand_label' => '6cento Team home', 'logo_src' => 'assets/logo.jpeg', 'with_toggle' => true, 'nav_links' => array(array('#eventi', 'Eventi'), array('#uscite', 'Uscite'), array('#community', 'Community'), array('https://6cento-team-shop.fourthwall.com/en-eur', 'Catalogo', true), array('#sponsor', 'Sponsor'), array('#contatti', 'Contatti')))); ?>

    <main id="contenuto">
      <section id="home" class="hero" aria-labelledby="hero-title">
        <div class="hero-media" role="img" aria-label="Gruppo di motociclisti pronti per un'uscita a Roma"></div>
        <div class="hero-overlay"></div>
        <div class="hero-content">
          <p class="eyebrow"><?= html_escape(page_value($home, 'subtitle', 'Roma • uscite moto ogni weekend')) ?></p>
          <h1 id="hero-title"><?= html_escape($heroTitle) ?></h1>
          <p class="hero-copy"><?= html_escape($heroDescription) ?></p>
          <div class="hero-actions">
            <a class="button primary" href="<?= e_href(page_value($home, 'whatsapp_url', PUBLIC_WHATSAPP_URL)) ?>" target="_blank" rel="noopener noreferrer">Entra nel gruppo</a>
            <a class="button ghost" href="#eventi">Vedi prossime uscite</a>
          </div>
          <dl class="stats" aria-label="Dati community">
            <div>
              <dt><?= html_escape(number_format((int) (is_array($home) && isset($home['followers_count']) ? $home['followers_count'] : 1000), 0, ',', '.')) ?>+</dt>
              <dd>follower</dd>
            </div>
            <div>
              <dt>Weekend</dt>
              <dd>in strada</dd>
            </div>
            <div>
              <dt>Roma</dt>
              <dd>base team</dd>
            </div>
          </dl>
        </div>
      </section>

      <section class="section intro" aria-labelledby="vetrina-title">
        <div class="section-heading">
          <p class="eyebrow">Community motociclistica</p>
          <h2 id="vetrina-title">Il punto di riferimento per uscite moto, itinerari e mototurismo tra Roma e Lazio</h2>
        </div>
        <div class="seo-card-grid">
          <article class="seo-card" data-seo-card>
            <button class="seo-card__summary" type="button" aria-expanded="false" aria-controls="seo-card-uscite" data-seo-card-toggle>
              <span class="seo-card__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false">
                  <path d="M5 17a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm14 0a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" fill="none" stroke="currentColor" stroke-width="2"></path>
                  <path d="M8 14h3l2-5h2l2 5M10 9h3M14 14h2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                </svg>
              </span>
              <span class="seo-card__title">Uscite Moto</span>
              <span class="seo-card__teaser">Ritrovi chiari, tappe ordinate e spirito di gruppo tra Roma e Lazio.</span>
              <span class="seo-card__more">Scopri di più</span>
            </button>
          </article>
          <article class="seo-card" data-seo-card>
            <button class="seo-card__summary" type="button" aria-expanded="false" aria-controls="seo-card-itinerari" data-seo-card-toggle>
              <span class="seo-card__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false">
                  <path d="M4 19V5l5-2 6 2 5-2v14l-5 2-6-2-5 2Z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"></path>
                  <path d="M9 3v14M15 5v14M7 9h4M13 13h4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                </svg>
              </span>
              <span class="seo-card__title">Itinerari e Viaggi</span>
              <span class="seo-card__teaser">Percorsi, mototurismo e viaggi in moto da scegliere con calma.</span>
              <span class="seo-card__more">Scopri di più</span>
            </button>
          </article>
          <article class="seo-card" data-seo-card>
            <button class="seo-card__summary" type="button" aria-expanded="false" aria-controls="seo-card-community" data-seo-card-toggle>
              <span class="seo-card__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false">
                  <path d="M8 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8.5 1a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z" fill="none" stroke="currentColor" stroke-width="2"></path>
                  <path d="M2.5 21a5.5 5.5 0 0 1 11 0M13.5 19.5a4.5 4.5 0 0 1 8 1.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                </svg>
              </span>
              <span class="seo-card__title">Community</span>
              <span class="seo-card__teaser">Un gruppo moto vero, aperto e costruito sulla partecipazione.</span>
              <span class="seo-card__more">Scopri di più</span>
            </button>
          </article>
          <article class="seo-card" data-seo-card>
            <button class="seo-card__summary" type="button" aria-expanded="false" aria-controls="seo-card-partner" data-seo-card-toggle>
              <span class="seo-card__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false">
                  <path d="M12 3 3 7l9 4 9-4-9-4ZM5 10v6l7 5 7-5v-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"></path>
                  <path d="M12 11v10M8.5 14.5l7-3.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                </svg>
              </span>
              <span class="seo-card__title">Partner e Convenzioni</span>
              <span class="seo-card__teaser">Collaborazioni locali per eventi, raduni e attività del team.</span>
              <span class="seo-card__more">Scopri di più</span>
            </button>
          </article>
        </div>
        <div class="seo-card-panel" data-seo-card-panel>
          <div class="seo-card-panel__item" id="seo-card-uscite" data-seo-card-content>
            <p>Le uscite moto di 6CENTOTEAM partono da Roma e attraversano il Lazio con ritrovi chiari, tappe ordinate e spirito di gruppo. Ogni giro è pensato per motociclisti che cercano strada, sicurezza, ritmo condiviso e informazioni semplici prima di partire, dal punto d’incontro al percorso previsto fino alle soste e al rientro.</p>
          </div>
          <div class="seo-card-panel__item" id="seo-card-itinerari" data-seo-card-content>
            <p>Itinerari moto, viaggi in moto e mototurismo sono il cuore della community: strade panoramiche, borghi, curve, soste e luoghi da scoprire insieme. Le schede percorso aiutano a capire chilometri, durata, difficoltà e tappe, rendendo più facile scegliere il giro giusto nel territorio romano e laziale, anche per nuovi partecipanti del team.</p>
          </div>
          <div class="seo-card-panel__item" id="seo-card-community" data-seo-card-content>
            <p>6CENTOTEAM è una community moto per motociclisti che vogliono sentirsi parte di un gruppo moto vero, non di una lista anonima. Accoglie rider con esperienze diverse, promuove rispetto, partecipazione e comunicazioni trasparenti, creando un riferimento locale per chi cerca compagnia su due ruote a Roma e nel Lazio ogni settimana.</p>
          </div>
          <div class="seo-card-panel__item" id="seo-card-partner" data-seo-card-content>
            <p>Partner, sponsor e convenzioni collegano la community a officine, negozi, locali, brand e realtà vicine al mondo moto. Questo spazio valorizza collaborazioni utili per eventi moto, raduni moto e attività del team, mantenendo informazioni pubbliche, contatti chiari e un rapporto trasparente con motociclisti, sostenitori e attività locali del territorio laziale.</p>
          </div>
        </div>
      </section>

      <section id="eventi" class="section band" aria-labelledby="eventi-title">
        <div class="section-heading">
          <p class="eyebrow">Calendario</p>
          <h2 id="eventi-title">Prossimi eventi moto e raduni della community</h2>
        </div>
        <div class="events" data-events>
          <?php if ($eventsUnavailable): ?>
          <article class="event-card">
            <time datetime="">In aggiornamento</time>
            <div>
              <h3>Eventi in aggiornamento</h3>
              <p>Stiamo aggiornando il calendario pubblico. Torna a controllare tra poco.</p>
            </div>
            <a href="#contatti">Contatti</a>
          </article>
          <?php elseif ($events): ?>
            <?php foreach ($events as $eventIndex => $event): ?>
              <?php
                $eventDate = $event['start_datetime'] ?: $event['event_date'];
                $eventRequiresApplication = !empty($event['use_candidature']);
                $eventPlace = $eventRequiresApplication ? '' : (!empty($event['location']) ? $event['location'] : $event['meeting_point']);
                $eventModalId = 'evento-' . ($event['id'] !== '' ? preg_replace('/[^a-zA-Z0-9_-]/', '', $event['id']) : (string) $eventIndex);
                $eventPublicUrl = '/eventi/' . event_slug($event);
              ?>
              <article class="event-card">
                <time datetime="<?= html_escape($eventDate) ?>"><?= html_escape(format_public_date($eventDate) ?: 'Data in aggiornamento') ?></time>
                <div>
                  <h3><?= html_escape($event['title']) ?></h3>
                  <?php if ($eventRequiresApplication): ?><p><span class="community-badge community-badge--red">Evento su candidatura</span></p><?php endif; ?>
                  <p><?= html_escape($event['description'] ?: ($eventPlace ?: 'Dettagli in aggiornamento.')) ?></p>
                  <?php if ($eventRequiresApplication): ?>
                    <p class="community-muted">
                      <?php if (!empty($event['max_participants'])): ?>Posti disponibili: <?= html_escape((string) $event['max_participants']) ?>. <?php endif; ?>
                      <?php if (!empty($event['candidature_deadline'])): ?>Termine candidature: <?= html_escape(format_public_date($event['candidature_deadline'])) ?>.<?php endif; ?>
                    </p>
                  <?php endif; ?>
                </div>
                <a href="<?= e_attr($eventRequiresApplication && !empty($event['id']) ? '/eventi/candidatura?event_id=' . rawurlencode($event['id']) : $eventPublicUrl) ?>"><?= $eventRequiresApplication ? 'Candidati' : 'Pagina evento' ?></a>
              </article>
              <?php if (empty($event['info_url'])): ?>
                <div class="uscita-modal" id="<?= html_escape($eventModalId) ?>" role="dialog" aria-modal="true" aria-labelledby="<?= html_escape($eventModalId) ?>-title" hidden>
                  <div class="uscita-modal__backdrop" data-close-event></div>
		                <article class="uscita-sheet">
                    <button class="uscita-sheet__close" type="button" data-close-event aria-label="Chiudi dettaglio evento">×</button>
                    <div class="uscita-sheet__content">
                      <p class="eyebrow">Dettaglio evento</p>
                      <h3 id="<?= html_escape($eventModalId) ?>-title"><?= html_escape($event['title']) ?></h3>
                      <p><?= html_escape($event['description'] ?: 'Dettagli in aggiornamento.') ?></p>
                      <dl class="ride-details">
                        <div>
                          <dt>Data</dt>
                          <dd><?= html_escape(format_public_date($eventDate) ?: 'Da confermare') ?></dd>
                        </div>
                        <?php if (!empty($eventPlace)): ?>
                          <div>
                            <dt>Luogo</dt>
                            <dd><?= html_escape($eventPlace) ?></dd>
                          </div>
                        <?php endif; ?>
                      </dl>
                    </div>
                  </article>
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          <?php else: ?>
          <article class="event-card">
            <time datetime="">In arrivo</time>
            <div>
              <h3>Nessun evento pubblicato</h3>
              <p>Il calendario pubblico sara aggiornato appena saranno confermati nuovi appuntamenti.</p>
            </div>
            <a href="#contatti">Contatti</a>
          </article>
          <?php endif; ?>
        </div>
      </section>

      <section id="uscite" class="section split" aria-labelledby="uscite-title">
        <div>
          <p class="eyebrow">Uscite</p>
          <h2 id="uscite-title">Uscite moto e itinerari nel Lazio con percorsi chiari</h2>
          <p>Ogni uscita pubblicata deve indicare orario, punto di ritrovo, chilometri indicativi, soste, livello consigliato e contatto organizzativo.</p>
          <div class="ride-section-actions">
            <a class="button dark" href="/uscite">Vedi tutte le uscite</a>
            <a class="button ghost on-light" href="#contatti">Proponi una uscita</a>
          </div>
        </div>
        <?php $homepageRides = upcoming_public_rides($uscite, 3); ?>
        <div class="home-rides-preview">
          <div class="home-rides-preview__heading">
            <p class="eyebrow">Prossime uscite</p>
            <p>Le prime tre uscite in programma. Nel catalogo trovi anche gli altri itinerari e appuntamenti disponibili.</p>
          </div>
        <div class="events uscita-cards uscita-cards--home" data-uscite>
          <?php if ($usciteUnavailable): ?>
            <article class="uscita-card">
              <div class="uscita-card__date"><time datetime="">In aggiornamento</time></div>
              <div class="uscita-card__body">
                <h3>Uscite in aggiornamento</h3>
                <p>Stiamo aggiornando le prossime uscite pubbliche. Torna a controllare tra poco.</p>
              </div>
              <div class="map-preview">
                <span>6CENTO</span>
                <small>Calendario</small>
              </div>
            </article>
          <?php elseif ($homepageRides): ?>
            <?php foreach ($homepageRides as $uscitaIndex => $uscita): ?>
	              <?php
	                $mapsLink = !empty($uscita['maps_url']) ? $uscita['maps_url'] : '';
	                $modalId = 'uscita-' . ($uscita['id'] !== '' ? preg_replace('/[^a-zA-Z0-9_-]/', '', $uscita['id']) : (string) $uscitaIndex);
	                $rideTableStops = isset($uscita['stops']) && is_array($uscita['stops']) ? $uscita['stops'] : array();
	                $rideStopsAvailable = !empty($uscita['stops_available']);
		                $mapsStops = parseGoogleMapsStops($mapsLink);
		                $rideStops = parseRideStops(isset($uscita['itinerary']) ? $uscita['itinerary'] : '');
		                $tableStopNames = array();
		                foreach ($rideTableStops as $tableStop) {
		                    $tableStopLabel = trim((string) (isset($tableStop['name']) ? $tableStop['name'] : ''));
		                    if ($tableStopLabel !== '') {
		                        $tableStopNames[] = $tableStopLabel . (!empty($tableStop['address']) ? ', ' . $tableStop['address'] : '');
		                    }
		                }
		                $embedStops = $mapsStops ? $mapsStops : ($rideStops ? $rideStops : $tableStopNames);
		                $embedLink = $mapsLink !== '' ? maps_embed_url($mapsLink, $embedStops, $uscita['title']) : '';
	                $ridePublicUrl = '/uscite/' . ride_slug($uscita);
	              ?>
              <article class="uscita-card" data-open-uscita="<?= html_escape($modalId) ?>" tabindex="0" role="button" aria-controls="<?= html_escape($modalId) ?>">
                <div class="uscita-card__date">
                  <time datetime="<?= html_escape($uscita['start_datetime'] ?: '') ?>"><?= html_escape(format_public_date($uscita['start_datetime'])) ?></time>
                  <?php if (!empty($uscita['difficulty'])): ?>
                    <span><?= html_escape($uscita['difficulty']) ?></span>
                  <?php endif; ?>
                </div>
                <div class="uscita-card__body">
                  <h3><?= html_escape($uscita['title']) ?></h3>
                  <p><?= html_escape($uscita['description'] ?: ($uscita['meeting_point'] ?: 'Scheda percorso in aggiornamento.')) ?></p>
                  <div class="uscita-meta">
                    <?php if (!empty($uscita['meeting_point'])): ?><span>Ritrovo: <?= html_escape($uscita['meeting_point']) ?></span><?php endif; ?>
                    <?php if (!empty($uscita['distance_km'])): ?><span><?= html_escape($uscita['distance_km']) ?> km</span><?php endif; ?>
                    <?php if (!empty($uscita['duration_minutes'])): ?><span><?= html_escape(format_duration($uscita['duration_minutes'])) ?></span><?php endif; ?>
                  </div>
                </div>
                <div class="map-preview" aria-label="Anteprima Maps">
                  <?php if (!empty($uscita['image_url'])): ?>
                    <img src="<?= e_url($uscita['image_url']) ?>" alt="Immagine uscita <?= e_attr($uscita['title']) ?>" loading="lazy" width="640" height="360">
                  <?php else: ?>
                    <span>6CENTO</span>
                    <small>Scheda percorso</small>
                  <?php endif; ?>
                  <button class="maps-button" type="button" data-open-uscita="<?= html_escape($modalId) ?>">Apri scheda</button>
                  <a class="maps-button" href="<?= e_attr($ridePublicUrl) ?>">Pagina uscita</a>
                </div>
              </article>
              <div class="uscita-modal" id="<?= html_escape($modalId) ?>" role="dialog" aria-modal="true" aria-labelledby="<?= html_escape($modalId) ?>-title" hidden>
                <div class="uscita-modal__backdrop" data-close-uscita></div>
	                <article class="uscita-sheet uscita-sheet--ride">
                  <button class="uscita-sheet__close" type="button" data-close-uscita aria-label="Chiudi scheda">×</button>
	                  <div class="uscita-map <?= !empty($uscita['image_url']) ? 'has-hero' : 'map-only' ?>">
                    <?php if (!empty($uscita['image_url'])): ?>
                      <div class="uscita-hero" role="img" aria-label="Immagine uscita <?= e_attr($uscita['title']) ?>" style="background-image:url('<?= e_url($uscita['image_url']) ?>')">
                        <span class="hero-badge">SCHEDA USCITA</span>
                        <div class="hero-text">
                          <h2 class="hero-title"><?= html_escape($uscita['title']) ?></h2>
                          <?php if (!empty($uscita['description'])): ?><p class="hero-desc"><?= html_escape($uscita['description']) ?></p><?php endif; ?>
                        </div>
                      </div>
                    <?php endif; ?>

                    <?php if ($embedLink !== ''): ?>
                      <div class="map-frame-wrap">
                        <?php if ($mapsLink !== ''): ?>
                          <a class="map-cta" href="<?= e_url($mapsLink) ?>" target="_blank" rel="noopener noreferrer">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M12 2C8.686 2 6 4.686 6 8c0 5.25 6 12 6 12s6-6.75 6-12c0-3.314-2.686-6-6-6zm0 8.5a2.5 2.5 0 110-5 2.5 2.5 0 010 5z" fill="currentColor"/></svg>
                            Apri in Google Maps
                          </a>
                        <?php endif; ?>
                        <iframe data-consent-src="<?= e_attr($embedLink) ?>" title="Mappa itinerario <?= e_attr($uscita['title']) ?>" loading="lazy" referrerpolicy="no-referrer" allowfullscreen tabindex="0" hidden></iframe>
                      </div>
                    <?php else: ?>
                      <div class="map-preview">
                        <span>6CENTO</span>
                        <small>Mappa in aggiornamento</small>
                      </div>
                    <?php endif; ?>
                  </div>
                  <div class="uscita-sheet__content">
                    <p class="eyebrow">Scheda uscita</p>
                    <h3 id="<?= html_escape($modalId) ?>-title"><?= html_escape($uscita['title']) ?></h3>
                    <p class="detail-lead"><?= html_escape($uscita['program_details'] ?: ($uscita['description'] ?: 'Programma in aggiornamento.')) ?></p>

                    <div class="uscita-panel">
                      <div class="stats-grid">
                        <div class="stat">
                          <div class="stat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M12 21s7-4.5 7-10a7 7 0 10-14 0c0 5.5 7 10 7 10z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" fill="none"/><circle cx="12" cy="11" r="2" fill="currentColor"/></svg>
                          </div>
                          <div class="stat-label">Punto di partenza</div>
                          <div class="stat-value"><?= html_escape($uscita['meeting_point'] ?: 'Da confermare') ?></div>
                        </div>
                        <div class="stat">
                          <div class="stat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M12 7v6l4 2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.6"/></svg>
                          </div>
                          <div class="stat-label">Orario partenza</div>
                          <div class="stat-value"><?= html_escape(format_public_time($uscita['start_datetime']) ?: 'Da confermare') ?></div>
                        </div>
                        <div class="stat">
                          <div class="stat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M3 12h18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><path d="M12 3v18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" opacity="0.2"/></svg>
                          </div>
                          <div class="stat-label">Distanza</div>
                          <div class="stat-value"><?= !empty($uscita['distance_km']) ? html_escape($uscita['distance_km'] . ' km') : 'Da confermare' ?></div>
                        </div>
                        <div class="stat">
                          <div class="stat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M10 2h4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><path d="M12 7v6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.6"/></svg>
                          </div>
                          <div class="stat-label">Durata</div>
                          <div class="stat-value"><?= !empty($uscita['duration_minutes']) ? html_escape(format_duration($uscita['duration_minutes'])) : 'Da confermare' ?></div>
                        </div>
                      </div>

                      <div class="info-columns">
                        <div class="stops-box">
                          <h4>Tappe principali</h4>
                          <?php if ($rideTableStops): ?>
                            <ol class="route-detail">
                              <?php foreach ($rideTableStops as $stop): ?>
                                <?php $stopLabel = trim($stop['name'] . (!empty($stop['address']) ? ', ' . $stop['address'] : '')); $stopNumber = $stop['stop_order'] !== '' ? (int) $stop['stop_order'] : null; ?>
                                <li<?= $stopNumber ? ' value="' . html_escape((string) $stopNumber) . '"' : '' ?>><?= html_escape($stopLabel) ?></li>
                              <?php endforeach; ?>
                            </ol>
                          <?php elseif ($mapsStops): ?>
                            <ol class="route-detail">
                              <?php foreach ($mapsStops as $stop): ?><li><?= html_escape($stop) ?></li><?php endforeach; ?>
                            </ol>
                          <?php elseif ($rideStops): ?>
                            <ol class="route-detail">
                              <?php foreach ($rideStops as $stop): ?><li><?= html_escape($stop) ?></li><?php endforeach; ?>
                            </ol>
                          <?php else: ?>
                            <p>Tappe in aggiornamento.</p>
                          <?php endif; ?>
                        </div>

                        <div class="useful-box">
                          <h4>Info utili</h4>
                          <ul class="useful-list">
                            <?php if (!empty($uscita['distance_km'])): ?>
	                              <li>
	                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M3 12h18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
	                                <span><strong>Distanza:</strong> <?= html_escape($uscita['distance_km']) ?> km</span>
	                              </li>
                            <?php endif; ?>
                            <?php if (!empty($uscita['duration_minutes'])): ?>
	                              <li>
	                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M12 7v6l4 2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.6"/></svg>
	                                <span><strong>Durata:</strong> <?= html_escape(format_duration($uscita['duration_minutes'])) ?></span>
	                              </li>
                            <?php endif; ?>
                            <?php if (!empty($uscita['difficulty'])): ?>
	                              <li>
	                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M3 12h18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
	                                <span><strong>Difficoltà:</strong> <?= html_escape($uscita['difficulty']) ?></span>
	                              </li>
                            <?php endif; ?>
                            <?php if (!empty($uscita['meeting_point'])): ?>
	                              <li>
	                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M12 21s7-4.5 7-10a7 7 0 10-14 0c0 5.5 7 10 7 10z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" fill="none"/><circle cx="12" cy="11" r="2" fill="currentColor"/></svg>
	                                <span><strong>Ritrovo:</strong> <?= html_escape($uscita['meeting_point']) ?></span>
	                              </li>
                            <?php endif; ?>
                          </ul>
                        </div>
                      </div>

                      <div class="note-box">
                        <strong>NOTE IMPORTANTI</strong>
                        <p>Uscita riservata ai membri della community. Rispettiamo il codice della strada e viaggiamo in sicurezza. Ogni partecipante è responsabile del proprio mezzo e della propria guida.</p>
                      </div>

                      <div class="cta-row">
                        <?php if ($mapsLink !== ''): ?>
                          <a class="button primary large" href="<?= e_url($mapsLink) ?>" target="_blank" rel="noopener noreferrer">Apri in Google Maps</a>
                        <?php endif; ?>
                        <a class="button ghost" href="#" onclick="(function(){var t=<?= json_encode($uscita['title']) ?>;var u=<?= json_encode($ridePublicUrl) ?>; if(navigator.share){navigator.share({title:t,url:u}).catch(function(){});}else{window.prompt('Copia il link alla scheda', u);}return false;})();">Condividi uscita</a>
                      </div>
                    </div>
                  </div>
                </article>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <article class="uscita-card">
              <div class="uscita-card__date"><time datetime="">In arrivo</time></div>
              <div class="uscita-card__body">
                <h3>Nessuna uscita pubblicata</h3>
                <p>Le prossime schede percorso saranno pubblicate appena confermate dal team.</p>
              </div>
              <div class="map-preview">
                <span>6CENTO</span>
                <small>Prossimamente</small>
                <a class="maps-button" href="#contatti">Proponi</a>
              </div>
            </article>
          <?php endif; ?>
        </div>
        </div>
      </section>

      <section id="community" class="section band community" aria-labelledby="community-title">
        <div class="section-heading">
          <p class="eyebrow">Community</p>
          <h2 id="community-title">Una community moto a Roma fondata su rispetto, partecipazione e passione</h2>
        </div>
        <div class="feature-grid">
          <article class="feature-card">
            <h3>Per nuovi membri</h3>
            <p>Il team accoglie moto di ogni tipo e rider con esperienza diversa. Prima di partecipare, leggi le regole e presentati nel gruppo.</p>
          </article>
          <article class="feature-card">
            <h3>Per organizzatori</h3>
            <p>Ogni evento deve avere un referente, una descrizione trasparente e una comunicazione preventiva di eventuali costi o limiti.</p>
          </article>
          <article class="feature-card">
            <h3>Per contenuti social</h3>
            <p>Foto e video vanno condivisi rispettando privacy, targhe, volti dei partecipanti e consenso alla pubblicazione.</p>
          </article>
        </div>
      </section>

      <section id="faq" class="section faq-section" aria-labelledby="faq-title">
        <div class="section-heading">
          <p class="eyebrow">FAQ</p>
          <h2 id="faq-title">Domande frequenti su uscite moto, itinerari e community</h2>
	        </div>
	        <div class="faq-accordion" data-faq-accordion>
	          <details class="faq-item"><summary>Come partecipare alle uscite moto?</summary><p>Consulta le uscite pubblicate, verifica punto di ritrovo, orario e difficoltà, poi contatta 6CENTOTEAM tramite i canali ufficiali per confermare la partecipazione.</p></details>
	          <details class="faq-item"><summary>Le uscite sono gratuite?</summary><p>Le uscite della community sono normalmente momenti di aggregazione gratuiti. Eventuali costi di pranzo, pedaggi, ingresso o attività collegate vengono comunicati prima della partenza.</p></details>
	          <details class="faq-item"><summary>Serve iscrizione?</summary><p>Per partecipare è consigliato presentarsi al gruppo e confermare la presenza. Questo aiuta gli organizzatori a gestire ritmo, tappe e sicurezza del giro.</p></details>
	          <details class="faq-item"><summary>Posso partecipare con qualsiasi moto?</summary><p>La community accoglie moto diverse. È importante che il mezzo sia in regola, adatto al percorso proposto e che il rider rispetti gruppo, strada e indicazioni organizzative.</p></details>
	          <details class="faq-item"><summary>Dove si svolgono le uscite?</summary><p>Le uscite partono soprattutto da Roma e attraversano Lazio, Castelli Romani, Abruzzo e altre mete adatte al mototurismo. Ogni scheda indica il punto di ritrovo.</p></details>
	          <details class="faq-item"><summary>Come proporre un itinerario?</summary><p>Puoi proporre un itinerario usando il modulo contatti, indicando percorso, chilometri, durata, tappe, livello consigliato e informazioni utili per il gruppo.</p></details>
	          <details class="faq-item"><summary>Come funzionano gli eventi e i raduni?</summary><p>Gli eventi e i raduni pubblici vengono descritti con data, luogo, programma e riferimenti utili. Quando necessario, il team segnala requisiti, costi o modalita di partecipazione.</p></details>
	        </div>
	      </section>

      <section id="sponsor" class="section sponsors" aria-labelledby="sponsor-title">
        <div>
          <p class="eyebrow">Partner</p>
          <h2 id="sponsor-title">Partner in evidenza</h2>
          <p>Una selezione di sponsor tecnici, officine, negozi, creator e brand che supportano le attivita della community.</p>
          <p class="sponsor-disclaimer">Prodotti, servizi e informazioni sono forniti direttamente dai rispettivi Partner, che ne restano responsabili. <a href="termini.html">Consulta i Termini</a>.</p>
          <p><a class="button ghost on-light" href="/sponsor">Vedi tutti i partner</a></p>
        </div>
        <?php $homepageSponsors = sponsor_featured_list($sponsors, 8); $hasSponsorCarousel = is_array($homepageSponsors) && count($homepageSponsors) > 1; ?>
        <div class="<?= $hasSponsorCarousel ? 'sponsor-carousel' : '' ?>" data-sponsor-carousel>
        <div class="sponsor-grid" aria-label="Categorie sponsor" data-sponsors>
          <?php if ($sponsorsUnavailable && empty($homepageSponsors)): ?>
          <div class="sponsor-empty">Partner in aggiornamento</div>
          <?php elseif ($homepageSponsors): ?>
            <?php foreach ($homepageSponsors as $sponsor): ?>
              <?php $sponsorPublicUrl = '/sponsor/' . sponsor_slug($sponsor); $homeDiscountVisible = sponsor_discount_visible($sponsor); $homeMemberOnly = sponsor_is_member_only($sponsor); ?>
              <article class="sponsor-card">
                <div class="sponsor-media">
                  <?php if (!empty($sponsor['logo_url'])): ?>
                    <img class="sponsor-logo" src="<?= e_url($sponsor['logo_url']) ?>" alt="Logo <?= e_attr($sponsor['name']) ?>" loading="lazy" width="180" height="120">
                  <?php else: ?>
                    <span class="sponsor-initials" aria-hidden="true"><?= html_escape(sponsor_initials($sponsor['name'])) ?></span>
                  <?php endif; ?>
                </div>
                <small class="sponsor-level"><?= html_escape(!empty($sponsor['partner_level']) ? $sponsor['partner_level'] : 'Partner') ?></small>
                <?php if ($homeMemberOnly): ?><small class="sponsor-discount-active">🔒 Riservato ai membri</small><?php elseif ($homeDiscountVisible): ?><small class="sponsor-discount-active">🎁 Convenzione attiva</small><?php endif; ?>
                <?php if ($homeDiscountVisible && !empty($sponsor['discount_pdf_url'])): ?><small class="sponsor-voucher-active">🎟️ Voucher</small><?php endif; ?>
                <h3><?= html_escape($sponsor['name']) ?></h3>
                <?php if (!empty($sponsor['public_description'])): ?>
                  <p class="sponsor-description"><?= html_escape($sponsor['public_description']) ?></p>
                <?php endif; ?>
                <?php if (!empty($sponsor['category']) || !empty($sponsor['city'])): ?>
                  <p class="sponsor-meta"><?= html_escape(trim($sponsor['category'] . ' ' . $sponsor['city'])) ?></p>
                <?php endif; ?>
                <?php if (!empty($sponsor['website_url']) || !empty($sponsor['instagram_url'])): ?>
                  <div class="sponsor-links" aria-label="Link partner">
                    <?php if (!empty($sponsor['instagram_url'])): ?>
                      <a class="sponsor-social sponsor-social--instagram" href="<?= e_url($sponsor['instagram_url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="Instagram <?= e_attr($sponsor['name']) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                          <rect x="3" y="3" width="18" height="18" rx="5" fill="none" stroke="currentColor" stroke-width="2"></rect>
                          <circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="2"></circle>
                          <circle cx="17.4" cy="6.6" r="1.2" fill="currentColor"></circle>
                        </svg>
                      </a>
                    <?php endif; ?>
                    <?php if (!empty($sponsor['website_url'])): ?>
                      <a class="sponsor-social sponsor-social--website" href="<?= e_url($sponsor['website_url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="Sito web <?= e_attr($sponsor['name']) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                          <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"></circle>
                          <path d="M3 12h18M12 3c3 3.2 3 14.8 0 18M12 3c-3 3.2-3 14.8 0 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                        </svg>
                      </a>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
                <a class="sponsor-detail-link" href="<?= e_attr($sponsorPublicUrl) ?>">Scopri partner</a>
                <?php if ($homeDiscountVisible && !empty($sponsor['discount_pdf_url']) && !empty($sponsor['id'])): ?>
                  <a class="sponsor-voucher-link" href="/download-voucher.php?id=<?= e_attr($sponsor['id']) ?>" download>🎟️ Scarica Voucher</a>
                <?php endif; ?>
              </article>
            <?php endforeach; ?>
          <?php else: ?>
          <div class="sponsor-empty">Nuovi partner in arrivo</div>
          <?php endif; ?>
        </div>
        <?php if ($hasSponsorCarousel): ?>
          <div class="sponsor-carousel__controls" aria-label="Controlli carosello partner">
            <button class="sponsor-carousel__button" type="button" data-sponsor-prev aria-label="Partner precedente">
              <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M15 18l-6-6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
              </svg>
            </button>
            <button class="sponsor-carousel__button" type="button" data-sponsor-next aria-label="Partner successivo">
              <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M9 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
              </svg>
            </button>
          </div>
        <?php endif; ?>
        </div>
      </section>

      <section id="contatti" class="section contact" aria-labelledby="contatti-title">
        <div>
          <p class="eyebrow">Contatti</p>
          <h2 id="contatti-title">Parliamo della prossima uscita moto con 6CENTOTEAM</h2>
          <?php
            $publicContactEmail = validate_email_address(page_value($home, 'contact_email', CONTACT_EMAIL));
            $publicContactEmail = $publicContactEmail !== null ? $publicContactEmail : '';
          ?>
          <p>Per iscrizioni, sponsor o proposte evento usa il modulo. Il messaggio sarà inviato via email a 6CENTO TEAM e usato per rispondere alla richiesta.<?php if ($publicContactEmail !== ''): ?> La mail ufficiale è <b><a href="mailto:<?= e_attr($publicContactEmail) ?>" data-contact-email><?= e($publicContactEmail) ?></a></b>.<?php endif; ?></p>
          <div class="contact-actions">
            <a class="button primary" href="<?= e_href(page_value($home, 'whatsapp_url', PUBLIC_WHATSAPP_URL)) ?>" target="_blank" rel="noopener noreferrer">Apri WhatsApp</a>
            <?php render_social_links($instagramUrl, $tiktokUrl, 'light'); ?>
          </div>
        </div>
        <form class="contact-form" data-contact-form>
          <input type="hidden" name="_csrf" value="<?= e_attr(csrf_token()) ?>">
          <input type="hidden" name="_form_started" value="<?= e_attr((string) time()) ?>">
          <input type="hidden" name="privacy_version" value="2026-06-23-v2">
          <label class="form-honeypot" aria-hidden="true">
            Sito web
            <input name="website" tabindex="-1" autocomplete="off">
          </label>
          <label>
            Nome
            <input name="nome" autocomplete="name" required>
          </label>
          <label>
            Email
            <input type="email" name="email" autocomplete="email" required>
          </label>
          <label>
            Motivo
            <select name="motivo" required>
              <option value="">Seleziona</option>
              <option>Partecipare a una uscita</option>
              <option>Proporre un evento</option>
              <option>Diventare sponsor</option>
              <option>Richiesta generale</option>
            </select>
          </label>
	          <label>
	            Messaggio
	            <textarea name="messaggio" rows="5" minlength="10" maxlength="3000" required></textarea>
	          </label>
          <label class="checkbox">
            <input type="checkbox" name="privacy" value="1" required>
            <span>Dichiaro di aver letto l'<a href="privacy.html">informativa privacy</a> versione 2026-06-23-v2.</span>
          </label>
          <p class="form-legal-note">Per la pubblicazione di uno sponsor è richiesta anche una successiva autorizzazione email espressa secondo il modello contenuto nei <a href="termini.html">Termini e condizioni</a>. L'invio di questo modulo non autorizza automaticamente la pubblicazione.</p>
          <button class="button dark" type="submit">Invia richiesta</button>
          <p class="form-status" data-form-status role="status" aria-live="polite"></p>
        </form>
      </section>

      <section id="legale" class="section legal" aria-labelledby="legale-title">
        <div class="section-heading">
          <p class="eyebrow">Informazioni utili</p>
          <h2 id="legale-title">Trasparenza e informazioni</h2>
        </div>
        <div class="legal-grid">
          <article>
            <h3>Privacy</h3>
            <p>Informazioni sul trattamento dei dati inviati tramite moduli di contatto e richieste alla community.</p>
            <a href="privacy.html">Leggi privacy</a>
          </article>
          <article>
            <h3>Cookie</h3>
            <p>Informazioni sull'utilizzo dei cookie tecnici e delle preferenze locali del sito.</p>
            <a href="cookie.html">Leggi cookie</a>
          </article>
          <article>
            <h3>Termini</h3>
            <p>Condizioni generali di utilizzo del sito e delle informazioni pubblicate da 6CENTO TEAM.</p>
            <a href="termini.html">Leggi termini</a>
          </article>
          <article>
            <h3>Disclaimer eventi</h3>
            <p>Regole, responsabilità e avvertenze per la partecipazione alle uscite e agli eventi della community.</p>
            <a href="disclaimer-eventi.html">Leggi disclaimer</a>
          </article>
        </div>
      </section>
    </main>

    <footer class="site-footer">
      <div>
        <strong>6cento Team</strong>
        <p>Roma • Community motociclistica</p>
        <div class="site-footer__socials"><?php render_social_links($instagramUrl, $tiktokUrl); ?></div>
      </div>
      <nav aria-label="Link legali">
        <a href="privacy.html">Privacy</a>
        <a href="cookie.html">Cookie</a>
        <a href="termini.html">Termini</a>
        <a href="disclaimer-eventi.html">Disclaimer eventi</a>
        <a href="#contatti">Contatti</a>
      </nav>
      <p class="legal-note">Community motociclistica informale. Le uscite si svolgono tra appassionati e ogni partecipante resta responsabile della propria guida e del proprio mezzo.</p>
    </footer>

    <?php render_privacy_controls(); ?>

    <script nonce="<?= e_attr(app_security_nonce()) ?>">
      var navToggle = document.querySelector('.nav-toggle');
      var menu = document.getElementById('menu');

	      if (navToggle && menu) {
	        navToggle.addEventListener('click', function () {
	          var isOpen = navToggle.getAttribute('aria-expanded') === 'true';
          navToggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
          navToggle.setAttribute('aria-label', isOpen ? 'Apri menu' : 'Chiudi menu');
          menu.classList.toggle('is-open', !isOpen);
          document.body.classList.toggle('nav-open', !isOpen);
        });

        menu.querySelectorAll('a').forEach(function (link) {
          link.addEventListener('click', function () {
            navToggle.setAttribute('aria-expanded', 'false');
            navToggle.setAttribute('aria-label', 'Apri menu');
            menu.classList.remove('is-open');
            document.body.classList.remove('nav-open');
          });
	        });
	      }

	      var seoCardGrid = document.querySelector('.seo-card-grid');
	      var seoCardPanel = document.querySelector('[data-seo-card-panel]');
	      var seoCards = Array.prototype.slice.call(document.querySelectorAll('[data-seo-card]'));
	      var seoCardContents = Array.prototype.slice.call(document.querySelectorAll('[data-seo-card-content]'));

	      seoCards.forEach(function (card) {
	        var toggle = card.querySelector('[data-seo-card-toggle]');

	        if (!toggle) {
	          return;
	        }

	        card.addEventListener('mouseleave', function () {
	          card.classList.remove('is-hover-suppressed');
	        });

	        toggle.addEventListener('click', function () {
	          var shouldOpen = toggle.getAttribute('aria-expanded') !== 'true';

	          seoCards.forEach(function (otherCard) {
	            var otherToggle = otherCard.querySelector('[data-seo-card-toggle]');
	            otherCard.classList.remove('is-open');
	            otherCard.classList.remove('is-hover-suppressed');
	            if (otherToggle) {
	              otherToggle.setAttribute('aria-expanded', 'false');
	            }
	          });
	          seoCardContents.forEach(function (content) {
	            content.classList.remove('is-active');
	          });

	          if (!shouldOpen) {
	            card.classList.add('is-hover-suppressed');
	          }

	          card.classList.toggle('is-open', shouldOpen);
	          toggle.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
	          if (seoCardGrid) {
	            seoCardGrid.classList.toggle('has-open-card', shouldOpen);
	          }
	          if (seoCardPanel) {
	            seoCardPanel.classList.toggle('is-open', shouldOpen);
	          }
	          if (shouldOpen) {
	            var panelId = toggle.getAttribute('aria-controls');
	            var panel = panelId ? document.getElementById(panelId) : null;
	            if (panel) {
	              panel.classList.add('is-active');
	            }
	          }
	        });
	      });

	      document.querySelectorAll('[data-faq-accordion]').forEach(function (accordion) {
	        var items = Array.prototype.slice.call(accordion.querySelectorAll('details'));

	        items.forEach(function (item) {
	          item.addEventListener('toggle', function () {
	            if (!item.open) {
	              return;
	            }

	            items.forEach(function (otherItem) {
	              if (otherItem !== item) {
	                otherItem.open = false;
	              }
	            });
	          });
	        });
	      });

      var contactForm = document.querySelector('[data-contact-form]');
      var contactStatus = document.querySelector('[data-form-status]');

      if (contactForm) {
        contactForm.addEventListener('submit', function (event) {
          event.preventDefault();

          if (contactStatus) {
            contactStatus.textContent = 'Invio in corso...';
          }

          fetch('api/contact.php', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json'
            },
            body: JSON.stringify({
              nome: contactForm.elements.nome ? contactForm.elements.nome.value : '',
              email: contactForm.elements.email ? contactForm.elements.email.value : '',
              motivo: contactForm.elements.motivo ? contactForm.elements.motivo.value : '',
              messaggio: contactForm.elements.messaggio ? contactForm.elements.messaggio.value : '',
              privacy: contactForm.elements.privacy && contactForm.elements.privacy.checked ? '1' : '',
              privacy_version: contactForm.elements.privacy_version ? contactForm.elements.privacy_version.value : '',
              website: contactForm.elements.website ? contactForm.elements.website.value : '',
              _form_started: contactForm.elements._form_started ? contactForm.elements._form_started.value : '',
              _csrf: contactForm.elements._csrf ? contactForm.elements._csrf.value : ''
            })
          })
            .then(function (response) {
              return response.json().catch(function () {
                return {};
              }).then(function (payload) {
                return {
                  ok: response.ok,
                  payload: payload
                };
              });
            })
	            .then(function (result) {
	              if (!result.ok) {
	                var errorMessage = result.payload.error || 'Invio non riuscito.';
	                if (result.payload.fields) {
	                  var fieldMessages = Object.keys(result.payload.fields).map(function (field) {
	                    return result.payload.fields[field];
	                  });
	                  if (fieldMessages.length) {
	                    errorMessage = fieldMessages.join(' ');
	                  }
	                }
	                throw new Error(errorMessage);
	              }

              if (contactStatus) {
                contactStatus.textContent = result.payload.message || 'Richiesta inviata.';
              }

              contactForm.reset();
              if (result.payload.csrf && contactForm.elements._csrf) {
                contactForm.elements._csrf.value = result.payload.csrf;
              }
              if (contactForm.elements._form_started) {
                contactForm.elements._form_started.value = String(Math.floor(Date.now() / 1000));
              }
            })
	            .catch(function (error) {
	              if (contactStatus) {
	                contactStatus.textContent = error && error.message ? error.message : 'Invio non riuscito. Scrivici direttamente via email.';
	              }
	            });
        });
      }

      var activeDialogTrigger = null;

      function closeDialog(modal) {
        if (!modal) {
          return;
        }

        modal.hidden = true;
        document.body.classList.remove('modal-open');

        if (activeDialogTrigger && typeof activeDialogTrigger.focus === 'function') {
          activeDialogTrigger.focus();
        }
        activeDialogTrigger = null;
      }

      function setupDialogTriggers(openSelector, openAttribute, closeSelector) {
        document.querySelectorAll(openSelector).forEach(function (trigger) {
          trigger.addEventListener('click', function (event) {
            var modalId = trigger.getAttribute(openAttribute);
            var modal = modalId ? document.getElementById(modalId) : null;

            if (!modal) {
              return;
            }

            event.preventDefault();
            event.stopPropagation();
            activeDialogTrigger = trigger;
            modal.hidden = false;
            document.body.classList.add('modal-open');
            var closeButton = modal.querySelector('.uscita-sheet__close');
            if (closeButton) {
              closeButton.focus();
            }
          });

          trigger.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
              event.preventDefault();
              trigger.click();
            }
          });
        });

        document.querySelectorAll(closeSelector).forEach(function (trigger) {
          trigger.addEventListener('click', function () {
            var modal = trigger.closest('.uscita-modal');

            if (!modal) {
              return;
            }

            closeDialog(modal);
          });
        });
      }

      setupDialogTriggers('[data-open-uscita]', 'data-open-uscita', '[data-close-uscita]');
      setupDialogTriggers('[data-open-event]', 'data-open-event', '[data-close-event]');

      document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
          return;
        }

        if (navToggle && menu && menu.classList.contains('is-open')) {
          navToggle.setAttribute('aria-expanded', 'false');
          navToggle.setAttribute('aria-label', 'Apri menu');
          menu.classList.remove('is-open');
          document.body.classList.remove('nav-open');
          navToggle.focus();
          return;
        }

        document.querySelectorAll('.uscita-modal:not([hidden])').forEach(function (modal) {
          closeDialog(modal);
        });
      });

      document.querySelectorAll('[data-sponsor-carousel]').forEach(function (carousel) {
        var track = carousel.querySelector('[data-sponsors]');
        var prev = carousel.querySelector('[data-sponsor-prev]');
        var next = carousel.querySelector('[data-sponsor-next]');

        if (!track || !prev || !next) {
          return;
        }

        var cards = Array.prototype.slice.call(track.querySelectorAll('.sponsor-card'));
        var currentIndex = cards.length > 1 ? Math.floor(cards.length / 2) : 0;

        var centerCard = function (card, behavior) {
          if (!card) {
            return;
          }

          track.scrollTo({
            left: card.offsetLeft - ((track.clientWidth - card.offsetWidth) / 2),
            behavior: behavior || 'smooth'
          });
        };

        var centerInitialCard = function () {
          if (cards.length < 2) {
            return;
          }

          centerCard(cards[currentIndex], 'auto');
        };

        var scrollByCard = function (direction) {
          if (cards.length < 2) {
            return;
          }

          currentIndex = (currentIndex + direction + cards.length) % cards.length;
          centerCard(cards[currentIndex], 'smooth');
        };

        if (document.readyState === 'complete') {
          centerInitialCard();
        } else {
          window.addEventListener('load', centerInitialCard);
        }

        prev.addEventListener('click', function () {
          scrollByCard(-1);
        });

        next.addEventListener('click', function () {
          scrollByCard(1);
        });
      });
    </script>
  </body>
</html>
