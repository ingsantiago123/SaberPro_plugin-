<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Sirve los archivos del diseno (plus/css, js, icons, img, fonts) con cache de un ano, ETag y gzip, sin cargar Moodle
 * (es estatico y publico: no hay datos de nadie). Asi no dependen de que el Apache del servidor tenga mod_expires y
 * mod_deflate (auditoria de rendimiento 2026-10-15: sin ellos cada visita volvia a bajar ~300 KB sin comprimir).
 *
 * URL: plus/asset.php/<version>/<carpeta>/<archivo>. La version cambia con cada actualizacion del plugin, asi que el
 * navegador puede guardar el archivo para siempre. Las rutas relativas dentro del CSS (url(../fonts/...)) siguen
 * funcionando porque la URL conserva la estructura de carpetas.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing -- archivos estaticos y publicos del diseno, sin datos de usuario.

$path = $_SERVER['PATH_INFO'] ?? '';
if ($path === '' && isset($_GET['f'])) {
    $path = '/' . (string) $_GET['f'];
}
if (!preg_match('#^/([0-9]+)/((?:css|js|icons|img|assets/fonts|assets/images)/[A-Za-z0-9._-]+)$#', $path, $m)) {
    http_response_code(404);
    exit;
}
$base = realpath(__DIR__);
$file = realpath(__DIR__ . '/' . $m[2]);
if ($file === false || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    http_response_code(404);
    exit;
}

$types = [
    'css' => 'text/css; charset=utf-8', 'js' => 'application/javascript; charset=utf-8', 'svg' => 'image/svg+xml',
    'woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'png' => 'image/png',
    'jpg' => 'image/jpeg', 'webp' => 'image/webp',
];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($types[$ext])) {
    http_response_code(404);
    exit;
}

$mtime = (int) filemtime($file);
$etag = '"' . md5($m[2] . '|' . $mtime . '|' . filesize($file)) . '"';
header('Content-Type: ' . $types[$ext]);
header('Cache-Control: public, max-age=31536000, immutable');
header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('ETag: ' . $etag);
header('Vary: Accept-Encoding');
header('X-Content-Type-Options: nosniff');
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}

$content = (string) file_get_contents($file);
if ($ext === 'css') {
    // Minificado seguro: sin comentarios y sin espacios repetidos (no se tocan los espacios dentro de los selectores).
    $content = preg_replace('#/\*.*?\*/#s', '', $content);
    $content = preg_replace('/\s+/', ' ', $content);
    $content = preg_replace('/\s*([{};,])\s*/', '$1', $content);
    $content = trim($content);
}
$compress = in_array($ext, ['css', 'js', 'svg'], true) && function_exists('gzencode')
    && strpos((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false
    && !ini_get('zlib.output_compression');
if ($compress) {
    $content = gzencode($content, 6);
    header('Content-Encoding: gzip');
}
header('Content-Length: ' . strlen($content));
echo $content;
