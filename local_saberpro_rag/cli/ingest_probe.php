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
 * Prueba la lectura y el troceo de un archivo SIN base de datos, sin red y sin gastar cuota: abre el PDF, docx o txt con el
 * mismo codigo que usa el motor de ingesta, mide la calidad de cada pagina y muestra como quedarian los fragmentos.
 *
 * Uso:
 *   php local/saberpro_rag/cli/ingest_probe.php --file=C:/ruta/libro.pdf
 *   php local/saberpro_rag/cli/ingest_probe.php --file=cuadernillo.pdf --kind=preguntas --dump=5
 *   php local/saberpro_rag/cli/ingest_probe.php --file=libro.pdf --page=12     (texto limpio de la pagina 12)
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_saberpro_rag\local\chunker;
use local_saberpro_rag\local\extractor\page_source;
use local_saberpro_rag\local\ingest_config;
use local_saberpro_rag\local\page_quality;
use local_saberpro_rag\local\text_util;
use local_saberpro_rag\services\rag_orchestrator;

[$options] = cli_get_params(
    ['help' => false, 'file' => '', 'kind' => 'marco', 'target' => 0, 'dump' => 0, 'page' => 0, 'noise' => false],
    ['h' => 'help']
);

if ($options['help'] || $options['file'] === '') {
    cli_writeln("Prueba la lectura y el troceo de un archivo (sin base de datos ni IA).\n\n"
        . "Opciones:\n"
        . "      --file=RUTA      PDF, .docx, .txt o .md.\n"
        . "      --kind=TIPO      marco (por defecto) | preguntas: cambia el tamano objetivo y las reglas de corte.\n"
        . "      --target=N       Palabras objetivo por fragmento (por defecto el ajuste de la ingesta).\n"
        . "      --dump=N         Muestra completos los primeros N fragmentos y el ultimo.\n"
        . "      --page=N         Muestra el texto limpio de la pagina N.\n"
        . "      --noise          Lista los fragmentos que se descartan como ruido (portadas, avisos legales, claves).\n"
        . "  -h, --help           Esta ayuda.");
    exit(0);
}

$path = $options['file'];
if (!is_file($path)) {
    cli_error("No existe el archivo: {$path}");
}
$kind = page_source::kind_for(basename($path));
if ($kind === '') {
    cli_error('Tipo de archivo no soportado (PDF, .docx, .txt o .md).');
}
$chunkkind = $options['kind'] === 'preguntas' ? chunker::KIND_PREGUNTAS : chunker::KIND_MARCO;
$target = (int) $options['target'] ?: ingest_config::get($chunkkind === chunker::KIND_PREGUNTAS
    ? 'ingest_chunkwords_q' : 'ingest_chunkwords');

$t0 = microtime(true);
$source = page_source::open($path, $kind);
$pagecount = $source->page_count();
$topen = microtime(true) - $t0;

$pages = [];
$qualities = [];
$totalwords = 0;
$t1 = microtime(true);
for ($n = 1; $n <= $pagecount; $n++) {
    $text = text_util::clean($source->read_page($n));
    $quality = page_quality::assess($text);
    $qualities[$n] = $quality;
    $totalwords += text_util::words($text);
    $pages[] = ['page' => $n, 'text' => $text];
}
$source->close();
$tread = microtime(true) - $t1;

$counts = array_count_values($qualities);
cli_writeln(sprintf('%s (%s, %.1f MB)', basename($path), $kind, filesize($path) / 1048576));
cli_writeln(sprintf('  paginas: %d | palabras: %d | abrir: %.2fs, leer: %.2fs | memoria pico: %.0f MB', $pagecount, $totalwords,
    $topen, $tread, memory_get_peak_usage(true) / 1048576));
cli_writeln(sprintf('  calidad: ok %d, vacias %d, ilegibles %d | necesita lectura con IA: %s', $counts[page_quality::OK] ?? 0,
    $counts[page_quality::VACIA] ?? 0, $counts[page_quality::ILEGIBLE] ?? 0, page_quality::needs_ai($qualities) ? 'SI' : 'no'));

if ($options['page'] > 0) {
    $p = (int) $options['page'];
    cli_writeln("\n----- pagina {$p} (" . ($qualities[$p] ?? '?') . ") -----\n" . ($pages[$p - 1]['text'] ?? '(no existe)'));
}

$t2 = microtime(true);
$chunks = chunker::split($pages, ['kind' => $chunkkind, 'target' => $target]);
$tchunk = microtime(true) - $t2;

$noise = 0;
$kept = [];
foreach ($chunks as $c) {
    if (rag_orchestrator::es_ruido($c['text'])) {
        $noise++;
        if ($options['noise']) {
            cli_writeln(sprintf("  [ruido] %d palabras, paginas %d-%d: %s", $c['words'], $c['pagefrom'], $c['pageto'],
                mb_substr(preg_replace('/\s+/u', ' ', $c['text']), 0, 170)));
        }
    } else {
        $kept[] = $c;
    }
}
$words = array_column($kept, 'words');
cli_writeln(sprintf("\nfragmentos: %d (descartados como ruido: %d) | troceo: %.2fs | objetivo %d palabras", count($kept), $noise,
    $tchunk, $target));
if (!empty($words)) {
    sort($words);
    cli_writeln(sprintf('  palabras por fragmento: min %d | mediana %d | media %d | max %d | menos de 40: %d | mas de %d: %d',
        $words[0], $words[(int) floor(count($words) / 2)], (int) (array_sum($words) / count($words)), end($words),
        count(array_filter($words, static fn($w) => $w < 40)), (int) round($target * 1.4) + 1,
        count(array_filter($words, static fn($w) => $w > round($target * 1.4)))));
    $hist = [];
    foreach ($words as $w) {
        $b = (int) (floor($w / 50) * 50);
        $hist[$b] = ($hist[$b] ?? 0) + 1;
    }
    ksort($hist);
    $line = '';
    foreach ($hist as $b => $n) {
        $line .= sprintf('%d-%d: %d  ', $b, $b + 49, $n);
    }
    cli_writeln('  histograma (palabras): ' . trim($line));
}

$dump = (int) $options['dump'];
if ($dump > 0 && !empty($kept)) {
    $show = array_slice($kept, 0, $dump);
    $show[] = end($kept);
    foreach ($show as $i => $c) {
        cli_writeln(sprintf("\n----- fragmento %s (%d palabras, paginas %d-%d) -----\n%s", $i === count($show) - 1 ? 'ultimo' : $i + 1,
            $c['words'], $c['pagefrom'], $c['pageto'], $c['text']));
    }
}
