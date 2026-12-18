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
 * Genera un lote del banco a mano (la tarea programada hace lo mismo cada 5 minutos) o lista el estado de las
 * secciones. Sirve para probar una competencia sin esperar a la tarea y para ver el avance desde la consola.
 *
 * Uso:
 *   php local/saberpro_rag/cli/generate_bank_batch.php --list
 *   php local/saberpro_rag/cli/generate_bank_batch.php --competency=lectura-critica --level=tyt --count=10
 *   php local/saberpro_rag/cli/generate_bank_batch.php            (el lote que le tocaria a la tarea)
 *
 * Una corrida manual ignora el tope diario y el interruptor de pausa, pero respeta el candado: no corre si ya hay
 * un lote en curso. Gasta llamadas reales a la IA.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_saberpro_rag\local\niveles;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\local\usage;
use local_saberpro_rag\services\bank_generator;
use local_saberpro_rag\services\bank_service;

[$options] = cli_get_params(
    ['help' => false, 'list' => false, 'competency' => '', 'level' => '', 'count' => 0],
    ['h' => 'help', 'l' => 'list']
);

if ($options['help']) {
    cli_writeln("Genera un lote del banco de preguntas a mano.\n\n"
        . "Opciones:\n"
        . "  -l, --list           Lista las secciones: cuantas preguntas tienen y su objetivo.\n"
        . "      --competency=    Competencia (ej. lectura-critica). Sin ella, la seccion que le toca a la tarea.\n"
        . "      --level=         Nivel: tyt | pro.\n"
        . "      --count=N        Preguntas del lote (por defecto el tamano de lote configurado).\n"
        . "  -h, --help           Esta ayuda.");
    exit(0);
}

$secciones = bank_service::sections();

if ($options['list']) {
    $now = time();
    foreach ($secciones as $s) {
        $estado = !$s['available'] ? 'sin agente' : (!$s['enabled'] ? 'pausada' : ($s['approved'] >= $s['target'] ? 'completa'
            : ($s['pauseduntil'] > $now ? 'en espera' : 'generando')));
        cli_writeln(sprintf('%-28s %-10s %4d / %-4d (general %d, final %d)  %s%s', overview::label($s['tag']),
            niveles::label($s['nivel']), $s['approved'], $s['target'], $s['general'], $s['final'], $estado,
            $s['lasterror'] !== '' ? '  - ' . $s['lasterror'] : ''));
    }
    $porllave = [];
    foreach (\local_saberpro_rag\api\gemini_client::key_slots() as $llave) {
        $porllave[] = ($llave === 2 ? 'secundaria ' : 'principal ') . usage::today(usage::BANCO, $llave);
    }
    cli_writeln(sprintf("\nLlamadas de hoy: banco %d (%s; tope %s por llave), otros %d.", usage::today(usage::BANCO),
        implode(', ', $porllave), bank_service::gen_setting('bankgen_dailycap') ?: 'sin tope', usage::today(usage::OTROS)));
    exit(0);
}

$elegida = null;
if ($options['competency'] !== '' || $options['level'] !== '') {
    foreach ($secciones as $s) {
        if ($s['tag'] === $options['competency'] && $s['nivel'] === niveles::normalize($options['level'])) {
            $elegida = $s;
        }
    }
    if ($elegida === null) {
        cli_error('No existe esa seccion. Usa --list para ver las disponibles.');
    }
} else {
    $elegida = bank_generator::choose_section($secciones, time());
    if ($elegida === null) {
        cli_writeln('Ninguna seccion necesita preguntas.');
        exit(0);
    }
}

$cantidad = (int) $options['count'] > 0 ? (int) $options['count'] : bank_service::gen_setting('bankgen_batchsize');
$lote = bank_generator::run_batch($elegida, $cantidad, true);
exit($lote === null ? 1 : 0);
