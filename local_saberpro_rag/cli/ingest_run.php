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
 * Corre unidades de la ingesta a mano (la cadena de tareas adhoc hace lo mismo sola) o muestra el estado de los documentos.
 * Sirve para probar un documento sin esperar al cron y para ver el avance desde la consola.
 *
 * Uso:
 *   php local/saberpro_rag/cli/ingest_run.php --status
 *   php local/saberpro_rag/cli/ingest_run.php --units=5
 *   php local/saberpro_rag/cli/ingest_run.php --asset=7 --units=50
 *   php local/saberpro_rag/cli/ingest_run.php --clear-pause
 *
 * Gasta llamadas reales a Gemini y escribe en Supabase. Respeta el interruptor general, los topes y el ritmo por minuto; la
 * pausa global y los candados tambien. Si la siguiente unidad toca mas tarde (ritmo, cuota), se detiene y lo dice.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_saberpro_rag\local\ingest_config;
use local_saberpro_rag\services\ingest_engine;
use local_saberpro_rag\services\ingestion_service;

[$options] = cli_get_params(
    ['help' => false, 'status' => false, 'units' => 1, 'asset' => 0, 'clear-pause' => false, 'wait' => false, 'force' => false],
    ['h' => 'help', 's' => 'status']
);

if ($options['help']) {
    cli_writeln("Corre unidades de la ingesta de documentos o muestra su estado.\n\n"
        . "Opciones:\n"
        . "  -s, --status         Lista los documentos con su etapa y avance, y el uso del dia.\n"
        . "      --units=N        Corre hasta N unidades seguidas (por defecto 1).\n"
        . "      --asset=ID       Limita a un documento.\n"
        . "      --wait           Si la siguiente unidad toca en menos de 2 minutos, espera y sigue.\n"
        . "      --force          Corre aunque la ingesta este apagada o en pausa global.\n"
        . "      --clear-pause    Quita la pausa global (caida de Gemini o de Supabase).\n"
        . "  -h, --help           Esta ayuda.");
    exit(0);
}

if ($options['clear-pause']) {
    ingest_config::set_global_pause(0);
    cli_writeln('Pausa global quitada.');
}

if ($options['status']) {
    global $DB;
    $now = time();
    $assets = $DB->get_records('local_saberpro_rag_knowledge_asset', null, 'id ASC');
    $progress = ingestion_service::progress($assets);
    foreach ($assets as $a) {
        $wait = (int) $a->pauseduntil > $now ? ' | espera hasta ' . userdate((int) $a->pauseduntil) : '';
        cli_writeln(sprintf('#%-3d %-10s %-8s %-28s intentos %d%s | %s', $a->id, $a->status, (string) $a->phase ?: '-',
            $progress[$a->id]['stage'], $a->attempts, $wait, mb_substr((string) $a->name, 0, 40)));
        if (!empty($a->statusdetail)) {
            cli_writeln('      ' . mb_substr(preg_replace('/\s+/', ' ', (string) $a->statusdetail), 0, 160));
        }
    }
    $ov = ingest_engine::overview();
    cli_writeln(sprintf("\nIngesta %s%s | documentos con trabajo: %d | fragmentos por vectorizar: %d | vectores hoy: %d (tope %s) | lecturas IA hoy: %d (tope %s)",
        $ov['enabled'] ? 'activa' : 'APAGADA', $ov['pauseuntil'] > $now ? ' (pausa global hasta ' . userdate($ov['pauseuntil']) . ')' : '',
        $ov['pending'], $ov['chunksleft'], array_sum($ov['embed']), $ov['embedcap'] ?: 'sin', array_sum($ov['ai']), $ov['aicap'] ?: 'sin'));
    exit(0);
}

$units = max(1, (int) $options['units']);
$only = (int) $options['asset'] ?: null;
for ($i = 1; $i <= $units; $i++) {
    $start = microtime(true);
    $next = ingest_engine::run_unit($only, (bool) $options['force']);
    cli_writeln(sprintf('-- unidad %d: %.1fs | siguiente: %s', $i, microtime(true) - $start,
        $next === null ? 'ninguna (no hay trabajo o la ingesta esta apagada)'
            : ($next <= time() ? 'ahora' : 'a las ' . userdate($next))));
    if ($next === null) {
        break;
    }
    if ($next > time()) {
        $left = $next - time();
        if ($options['wait'] && $left <= 120) {
            cli_writeln("   esperando {$left}s...");
            sleep($left + 1);
            continue;
        }
        break;
    }
}
