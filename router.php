<?php
/**
 * Router local para el servidor embebido de PHP.
 * Sirve el sitio completo (SPA + API) igual que Apache en producción:
 *
 *     php -S 127.0.0.1:8080 router.php
 *
 * - /backapi/*  → backapi/public (Laravel + fotos de storage/)
 * - /*          → SPA compilado de la raíz (fallback a index.html)
 */

$root = __DIR__;
$uri  = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$head = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD';

$mime = [
    'html'  => 'text/html; charset=utf-8',
    'js'    => 'text/javascript; charset=utf-8',
    'css'   => 'text/css; charset=utf-8',
    'json'  => 'application/json',
    'map'   => 'application/json',
    'xml'   => 'application/xml',
    'jpg'   => 'image/jpeg',
    'jpeg'  => 'image/jpeg',
    'png'   => 'image/png',
    'gif'   => 'image/gif',
    'webp'  => 'image/webp',
    'svg'   => 'image/svg+xml',
    'ico'   => 'image/x-icon',
    'txt'   => 'text/plain; charset=utf-8',
    'woff'  => 'font/woff',
    'woff2' => 'font/woff2',
    'ttf'   => 'font/ttf',
    'otf'   => 'font/otf',
    'pdf'   => 'application/pdf',
];

$serve = function (string $file) use ($mime, $head): void {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($mime[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    if (!$head) {
        readfile($file);
    }
};

// ---------------------------------------------------------------------------
// API Laravel bajo /backapi
// ---------------------------------------------------------------------------
if ($uri === '/backapi' || str_starts_with($uri, '/backapi/')) {
    $public  = realpath($root . '/backapi/public');
    $storage = realpath($root . '/backapi/storage/app');
    $sub     = substr($uri, strlen('/backapi')) ?: '/';
    $target  = realpath($public . $sub);

    if ($target !== false && is_file($target)) {
        // Igual que el .htaccess: solo se sirve lo que viva en public/ o en storage/app
        $allowed = str_starts_with($target, $public . DIRECTORY_SEPARATOR)
                || str_starts_with($target, $storage . DIRECTORY_SEPARATOR);
        if (!$allowed) {
            http_response_code(403);
            exit('Forbidden');
        }
        if (str_ends_with($target, '.php')) {
            chdir(dirname($target));
            require $target;
            exit;
        }
        $serve($target);
        exit;
    }

    // Rutas Laravel (/backapi/api/*, /backapi/up, /backapi/storage vía symlink…)
    chdir($public);
    $_SERVER['SCRIPT_NAME']     = '/backapi/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $public . '/index.php';
    require $public . '/index.php';
    exit;
}

// ---------------------------------------------------------------------------
// SPA compilado en la raíz (en producción /frontend/ está bloqueado con 403)
// ---------------------------------------------------------------------------
if (str_starts_with($uri, '/frontend') || preg_match('#/(^|/)\.#', $uri)) {
    http_response_code(403);
    exit('Forbidden');
}

$rootReal = realpath($root);
$file     = realpath($root . $uri);

if ($uri !== '/' && $file !== false && is_file($file)
    && str_starts_with($file, $rootReal . DIRECTORY_SEPARATOR)) {
    $serve($file);
    exit;
}

// Fallback: rutas del router de React (/admin, /vendedor, /deposito, /client…)
header('Content-Type: text/html; charset=utf-8');
if (!$head) {
    readfile($root . '/index.html');
}
