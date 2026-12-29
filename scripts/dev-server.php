<?php

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? rawurldecode($path) : '/';

if ($path === '/' || $path === '/intranet/' || $path === '/intranet') {
    require dirname(__DIR__) . '/public/index.php';
    return true;
}

$publicName = ltrim($path, '/');
$publicName = preg_replace('#^intranet/#', '', $publicName);
if (is_string($publicName)) {
    $publicName = rtrim($publicName, '/');
}
if ($publicName === 'rh/' || $publicName === 'rh') {
    require dirname(__DIR__) . '/public/modulo_rh.php';
    return true;
}

if (preg_match('#(?:^|/)shared/theme/theme\.css$#', $path) === 1) {
    $themeFile = dirname(__DIR__) . '/shared/theme/theme.css';
    if (is_file($themeFile) && is_readable($themeFile)) {
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        readfile($themeFile);
        return true;
    }
}

$publicDirectory = realpath(dirname(__DIR__) . '/public');
$publicPrefix = $publicDirectory === false
    ? ''
    : $publicDirectory . DIRECTORY_SEPARATOR;

if (is_string($publicName) && preg_match('/\.php$/', $publicName)) {
    $publicFile = $publicDirectory === false
        ? false
        : realpath($publicDirectory . DIRECTORY_SEPARATOR . $publicName);
    if (
        $publicFile !== false
        && $publicPrefix !== ''
        && str_starts_with($publicFile, $publicPrefix)
        && is_file($publicFile)
    ) {
        require $publicFile;
        return true;
    }
}

$publicFile = $publicDirectory === false
    ? false
    : realpath($publicDirectory . DIRECTORY_SEPARATOR . ltrim($path, '/\\'));

if (
    $publicFile !== false
    && $publicPrefix !== ''
    && str_starts_with($publicFile, $publicPrefix)
    && is_file($publicFile)
    && !str_ends_with(strtolower($publicFile), '.php')
) {
    return false;
}

http_response_code(404);
echo 'Página não encontrada';
return true;
