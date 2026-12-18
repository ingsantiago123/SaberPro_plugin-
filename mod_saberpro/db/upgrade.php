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
 * Upgrade steps.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * @param int $oldversion
 * @return bool
 */
function xmldb_saberpro_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026092400) {
        // Fase de calidad: cada item queda ligado a una evidencia del marco
        // MBE y al tipo de error del distractor elegido.
        $table = new xmldb_table('saberpro_attempt_item');

        $field = new xmldb_field('evidenciaid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'questionpayload');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('tipoerrorseleccionado', XMLDB_TYPE_CHAR, '60', null, null, null, null, 'iscorrect');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Perfil de habilidades por evidencia, para personalizar la siguiente generacion.
        $table = new xmldb_table('saberpro_skill_profile');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('evidenciaid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timesattempted', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timescorrect', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('masterylevel', XMLDB_TYPE_NUMBER, '5,2', null, XMLDB_NOTNULL, null, '0.5');
        $table->add_field('lastdiagnostico', XMLDB_TYPE_CHAR, '60', null, null, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('userid-evidenciaid', XMLDB_INDEX_UNIQUE, ['userid', 'evidenciaid']);
        $table->add_index('userid-competencytag-mastery', XMLDB_INDEX_NOTUNIQUE, ['userid', 'competencytag', 'masterylevel']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026092400, 'saberpro');
    }

    if ($oldversion < 2026092402) {
        // Estimulos visuales opcionales (tabla/grafico), configurables por
        // actividad, y su "plan B": si Chart.js no logra renderizar un
        // grafico en el navegador del estudiante, esa pregunta se oculta y
        // se marca skipped en vez de bloquear el intento.
        $table = new xmldb_table('saberpro');
        $field = new xmldb_field('permitirestimulosvisuales', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'questionsperattempt');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('saberpro_attempt_item');
        $field = new xmldb_field('skipped', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timeanswered');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026092402, 'saberpro');
    }

    if ($oldversion < 2026092500) {
        // Generacion por lotes (BATCH_SIZE preguntas a la vez, no todas de
        // una sola llamada) - cada lote se persiste antes de pedir el
        // siguiente, para que un fallo a mitad de camino no pierda las
        // preguntas de los lotes anteriores. questionsgenerated es el
        // contador de progreso que expone report.php/get_attempt_status.php
        // mientras el intento sigue en status=pending.
        $table = new xmldb_table('saberpro_attempt');
        $field = new xmldb_field('questionsgenerated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'errormessage');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026092500, 'saberpro');
    }

    if ($oldversion < 2026092900) {
        // Examen por bloques: un bloque es un grupo de preguntas que comparten
        // estimulo (o una pregunta individual). El estimulo se guarda UNA vez
        // en el bloque y cada pregunta apunta a su bloque (blockid).
        $table = new xmldb_table('saberpro_attempt_block');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('blockorder', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('tipo', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'individual');
        $table->add_field('recurso', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('questioncount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('firstsortorder', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('plan', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('estimulo', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'pending');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('attemptid', XMLDB_KEY_FOREIGN, ['attemptid'], 'saberpro_attempt', ['id']);
        $table->add_index('attemptid-blockorder', XMLDB_INDEX_UNIQUE, ['attemptid', 'blockorder']);
        $table->add_index('attemptid-status', XMLDB_INDEX_NOTUNIQUE, ['attemptid', 'status']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('saberpro_attempt_item');
        $field = new xmldb_field('blockid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'attemptid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $dbman->add_key($table, new xmldb_key('blockid', XMLDB_KEY_FOREIGN, ['blockid'], 'saberpro_attempt_block', ['id']));
        }

        // El interruptor por actividad de estimulos visuales desaparece: que recursos se usan ahora lo
        // decide cada agente (local_saberpro_rag), no un checkbox de la actividad.
        $table = new xmldb_table('saberpro');
        $field = new xmldb_field('permitirestimulosvisuales');
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026092900, 'saberpro');
    }

    if ($oldversion < 2026093002) {
        // Nivel del examen (Saber TyT / Saber Pro) y exigencia por actividad. Las actividades existentes quedan en
        // Saber Pro / estandar (decision del usuario). El intento guarda una copia, y cada pregunta su banda de
        // dificultad objetivo (las anteriores quedan en null: no se hace backfill).
        $table = new xmldb_table('saberpro');
        $field = new xmldb_field('examlevel', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'pro', 'questionsperattempt');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('dificultad', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'estandar', 'examlevel');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('saberpro_attempt');
        $field = new xmldb_field('examlevel', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'pro', 'questionsgenerated');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('dificultad', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'estandar', 'examlevel');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('saberpro_attempt_item');
        $field = new xmldb_field('dificultad', XMLDB_TYPE_INTEGER, '1', null, null, null, null, 'evidenciaid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026093002, 'saberpro');
    }

    if ($oldversion < 2026100100) {
        // V3: una actividad para todas las competencias, ruta del estudiante, examenes por modulos con tiempo y
        // banco de preguntas. Las actividades existentes quedan como "clasicas" (ruta = 0: solo reto IA por
        // competencia, como antes) y sin portada; sus intentos pasan a ser retos generados por IA.

        // --- saberpro: configuracion de la ruta ---
        $table = new xmldb_table('saberpro');
        $fields = [
            new xmldb_field('ruta', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1'),
            new xmldb_field('realextra', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '0'),
            new xmldb_field('gymsize', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '10'),
            new xmldb_field('iaattempts', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '1'),
            new xmldb_field('iasize', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '15'),
            new xmldb_field('iaumbral', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '70'),
            new xmldb_field('iaminpractica', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '20'),
            new xmldb_field('finalenabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1'),
            new xmldb_field('finalminpractica', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '20'),
            new xmldb_field('portada', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1'),
        ];
        $existing = $DB->count_records('saberpro');
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        if ($existing > 0) {
            $DB->execute("UPDATE {saberpro} SET ruta = 0, portada = 0, iasize = questionsperattempt");
        }

        // --- saberpro_comp ---
        $table = new xmldb_table('saberpro_comp');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('saberproid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sortorder', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('enabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('questionsfull', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '35');
        $table->add_field('minutes', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '60');
        $table->add_field('questionsshort', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '10');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('saberproid', XMLDB_KEY_FOREIGN, ['saberproid'], 'saberpro', ['id']);
        $table->add_index('saberproid-competencytag', XMLDB_INDEX_UNIQUE, ['saberproid', 'competencytag']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
            foreach ($DB->get_records('saberpro', null, 'id', 'id, competencytag, questionsperattempt') as $s) {
                if ((string) $s->competencytag === '') {
                    continue;
                }
                $DB->insert_record('saberpro_comp', (object) [
                    'saberproid' => $s->id,
                    'competencytag' => $s->competencytag,
                    'sortorder' => 0,
                    'enabled' => 1,
                    'questionsfull' => max(1, (int) $s->questionsperattempt),
                    'minutes' => 0,
                    'questionsshort' => 10,
                ]);
            }
        }

        // --- saberpro_attempt: modo, fuente, competencia y total ---
        $table = new xmldb_table('saberpro_attempt');
        $fields = [
            new xmldb_field('mode', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'reto'),
            new xmldb_field('source', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'ia'),
            new xmldb_field('competencytag', XMLDB_TYPE_CHAR, '255', null, null, null, null),
            new xmldb_field('questionstotal', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $DB->execute("UPDATE {saberpro_attempt}
                         SET competencytag = (SELECT s.competencytag FROM {saberpro} s WHERE s.id = {saberpro_attempt}.saberproid),
                             questionstotal = (SELECT s.questionsperattempt FROM {saberpro} s WHERE s.id = {saberpro_attempt}.saberproid)
                       WHERE competencytag IS NULL");
        $index = new xmldb_index('saberproid-userid', XMLDB_INDEX_NOTUNIQUE, ['saberproid', 'userid']);
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        $index = new xmldb_index('saberproid-userid-mode-status', XMLDB_INDEX_NOTUNIQUE, ['saberproid', 'userid', 'mode', 'status']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // --- saberpro_attempt_section ---
        $table = new xmldb_table('saberpro_attempt_section');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sortorder', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('questioncount', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timelimit', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timestarted', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timedue', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timefinished', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'pendiente');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('attemptid', XMLDB_KEY_FOREIGN, ['attemptid'], 'saberpro_attempt', ['id']);
        $table->add_index('attemptid-sortorder', XMLDB_INDEX_UNIQUE, ['attemptid', 'sortorder']);
        $table->add_index('status-timedue', XMLDB_INDEX_NOTUNIQUE, ['status', 'timedue']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // --- saberpro_attempt_block: modulo, competencia y bloque del banco ---
        $table = new xmldb_table('saberpro_attempt_block');
        $fields = [
            new xmldb_field('sectionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null),
            new xmldb_field('competencytag', XMLDB_TYPE_CHAR, '255', null, null, null, null),
            new xmldb_field('bankblockid', XMLDB_TYPE_INTEGER, '10', null, null, null, null),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $DB->execute("UPDATE {saberpro_attempt_block}
                         SET competencytag = (SELECT a.competencytag FROM {saberpro_attempt} a WHERE a.id = {saberpro_attempt_block}.attemptid)
                       WHERE competencytag IS NULL");

        // --- saberpro_attempt_item: competencia, pregunta del banco y permutacion de opciones ---
        $table = new xmldb_table('saberpro_attempt_item');
        $fields = [
            new xmldb_field('competencytag', XMLDB_TYPE_CHAR, '255', null, null, null, null),
            new xmldb_field('bankitemid', XMLDB_TYPE_INTEGER, '10', null, null, null, null),
            new xmldb_field('optionmap', XMLDB_TYPE_CHAR, '4', null, null, null, null),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $field = new xmldb_field('questionpayload', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $dbman->change_field_notnull($table, $field);
        $DB->execute("UPDATE {saberpro_attempt_item}
                         SET competencytag = (SELECT a.competencytag FROM {saberpro_attempt} a WHERE a.id = {saberpro_attempt_item}.attemptid)
                       WHERE competencytag IS NULL");

        // --- saberpro_user_comp ---
        $table = new xmldb_table('saberpro_user_comp');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('saberproid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('diagpct', XMLDB_TYPE_INTEGER, '3', null, null, null, null);
        $table->add_field('diagtime', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('lastpct', XMLDB_TYPE_INTEGER, '3', null, null, null, null);
        $table->add_field('bestpct', XMLDB_TYPE_INTEGER, '3', null, null, null, null);
        $table->add_field('finalpct', XMLDB_TYPE_INTEGER, '3', null, null, null, null);
        $table->add_field('finaltime', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('practiceanswered', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('practicecorrect', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('retosused', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('mastery', XMLDB_TYPE_INTEGER, '3', null, null, null, null);
        $table->add_field('lastactivity', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('saberproid', XMLDB_KEY_FOREIGN, ['saberproid'], 'saberpro', ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('saberproid-userid-competencytag', XMLDB_INDEX_UNIQUE, ['saberproid', 'userid', 'competencytag']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // --- saberpro_agg ---
        $table = new xmldb_table('saberpro_agg');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('saberproid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('scope', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('dim', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, null);
        $table->add_field('dkey', XMLDB_TYPE_CHAR, '60', null, XMLDB_NOTNULL, null, null);
        $table->add_field('answered', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('correct', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('students', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecomputed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('saberproid', XMLDB_KEY_FOREIGN, ['saberproid'], 'saberpro', ['id']);
        $table->add_index('saberproid-scope-comp-dim-dkey', XMLDB_INDEX_UNIQUE, ['saberproid', 'scope', 'competencytag', 'dim', 'dkey']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Carga inicial del banco con las preguntas ya generadas. Va en una tarea porque Moodle actualiza los modulos
        // antes que los plugins locales: aqui las tablas del banco todavia pueden no existir.
        \core\task\manager::queue_adhoc_task(new \mod_saberpro\task\import_bank(), true);

        upgrade_mod_savepoint(true, 2026100100, 'saberpro');
    }

    return true;
}
