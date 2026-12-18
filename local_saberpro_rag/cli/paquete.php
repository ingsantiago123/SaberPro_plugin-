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
 * Exporta o carga el paquete de instalacion del motor (ver classes/local/paquete.php).
 *
 * Uso:
 *   php local/saberpro_rag/cli/paquete.php --export --dir=RUTA [--sin-vectores]
 *   php local/saberpro_rag/cli/paquete.php --import --dir=RUTA [--force] [--sin-vectores] [--solo-vectores]
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    ['export' => false, 'import' => false, 'dir' => '', 'force' => false, 'sin-vectores' => false, 'solo-vectores' => false,
        'help' => false],
    ['h' => 'help']
);
if ($options['help'] || (!$options['export'] && !$options['import']) || $options['dir'] === '') {
    cli_writeln("Uso:\n  php local/saberpro_rag/cli/paquete.php --export --dir=RUTA [--sin-vectores]\n"
        . "  php local/saberpro_rag/cli/paquete.php --import --dir=RUTA [--force] [--sin-vectores] [--solo-vectores]");
    exit(0);
}

$say = static function(string $line): void {
    cli_writeln($line);
};
\core\session\manager::set_user(get_admin());
try {
    if ($options['export']) {
        cli_writeln('Exportando a ' . $options['dir']);
        $counts = \local_saberpro_rag\local\paquete::export($options['dir'], !$options['sin-vectores'], $say);
    } else {
        cli_writeln('Cargando desde ' . $options['dir']);
        $counts = \local_saberpro_rag\local\paquete::import($options['dir'], ['force' => $options['force'],
            'novectors' => $options['sin-vectores'], 'onlyvectors' => $options['solo-vectores']], $say);
        purge_all_caches();
    }
} catch (Throwable $e) {
    cli_error($e->getMessage());
}
cli_writeln('Listo: ' . json_encode($counts));
