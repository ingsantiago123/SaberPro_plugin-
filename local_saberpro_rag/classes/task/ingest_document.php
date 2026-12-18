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

namespace local_saberpro_rag\task;

use local_saberpro_rag\services\ingest_engine;

defined('MOODLE_INTERNAL') || die();

/**
 * Tarea adhoc del motor de ingesta ANTERIOR a 0.9.0 (una por documento: leia y troceaba el documento entero con una llamada a
 * Gemini). Ya no se encola: la ingesta la lleva la cadena task\ingest_run con estados en la base de datos.
 *
 * La clase se conserva solo para que una fila vieja que haya quedado en task_adhoc no falle al ejecutarse: termina de inmediato,
 * sin reintentos (retry_until_success() es falso) y deja que el motor nuevo se ocupe de lo que haya pendiente. La actualizacion
 * del plugin ya borra esas filas.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ingest_document extends \core\task\adhoc_task {

    /**
     * @return bool
     */
    public function retry_until_success(): bool {
        return false;
    }

    /**
     * @return void
     */
    public function execute() {
        mtrace('local_saberpro_rag: ingest_document es del motor anterior y ya no hace nada; la ingesta la lleva ingest_run.');
        ingest_engine::kick();
    }
}
