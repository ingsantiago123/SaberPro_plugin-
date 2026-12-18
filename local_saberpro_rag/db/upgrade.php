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
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_saberpro_rag_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026092300) {
        // MVP2: tabla de configuracion de agentes (un agente por competencia).
        $table = new xmldb_table('local_saberpro_rag_agent');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('systemprompt', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('userprompttemplate', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('isactive', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        $table->add_index('competencytag', XMLDB_INDEX_UNIQUE, ['competencytag']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026092300, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026092400) {
        // Fase de calidad: marco de referencia MBE (afirmacion -> evidencia) y
        // taxonomia cerrada de distractores.
        $table = new xmldb_table('local_saberpro_rag_marco_afirmacion');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('afirmacion', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('descripcion', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('orden', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        $table->add_index('competencytag', XMLDB_INDEX_NOTUNIQUE, ['competencytag']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_saberpro_rag_marco_evidencia');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('afirmacionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('evidencia', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('descripcion', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('afirmacionid', XMLDB_KEY_FOREIGN, ['afirmacionid'], 'local_saberpro_rag_marco_afirmacion', ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_saberpro_rag_distractor_tipo');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('codigo', XMLDB_TYPE_CHAR, '60', null, XMLDB_NOTNULL, null, null);
        $table->add_field('nombre', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('descripcion', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('isactive', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('codigo', XMLDB_INDEX_UNIQUE, ['codigo']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026092400, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026092401) {
        // Cada tipo de item (con o sin estimulo separado) necesita un
        // contrato JSON y un render distintos - no es un detalle de prompt.
        $table = new xmldb_table('local_saberpro_rag_agent');
        $field = new xmldb_field('formatoitem', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'autocontenido', 'competencytag');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026092401, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026092404) {
        // La taxonomia de distractores era una sola bolsa compartida entre
        // competencias, sin ninguna nocion de en cual modulo aplica de
        // verdad cada tipo - confirmado con datos reales generados antes de
        // este cambio (ej. 'lectura_literal_descontextualizada', un error de
        // comprension lectora, se uso 9 veces en preguntas de Razonamiento
        // Cuantitativo porque era lo unico "parecido" disponible en la lista
        // compartida). Se agrega la relacion muchos-a-muchos; get_string
        // (via seed_marco.php) es quien carga las relaciones correctas para
        // los tipos ya existentes.
        $table = new xmldb_table('local_saberpro_rag_distractor_competencia');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('distractortipoid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key(
            'distractortipoid',
            XMLDB_KEY_FOREIGN,
            ['distractortipoid'],
            'local_saberpro_rag_distractor_tipo',
            ['id']
        );
        $table->add_index('distractortipoid-competencytag', XMLDB_INDEX_UNIQUE, ['distractortipoid', 'competencytag']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026092404, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026092900) {
        // Examen por bloques: el formato del item (autocontenido | con_estimulo)
        // se reemplaza por la estructura del examen (% de preguntas en grupos
        // y tamano de los grupos) y por una lista de recursos habilitados con
        // prioridad, por agente. Los agentes existentes se migran con valores
        // iniciales editables desde el panel.
        $table = new xmldb_table('local_saberpro_rag_agent');

        $field = new xmldb_field('pctgrupos', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '0', 'competencytag');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('mingrupo', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '2', 'pctgrupos');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('maxgrupo', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '3', 'mingrupo');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('local_saberpro_rag_agent_recurso');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('agentid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('recurso', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('prioridad', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '2');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('agentid', XMLDB_KEY_FOREIGN, ['agentid'], 'local_saberpro_rag_agent', ['id']);
        $table->add_index('agentid-recurso', XMLDB_INDEX_UNIQUE, ['agentid', 'recurso']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Migracion de los agentes existentes (solo si todavia tienen formatoitem).
        $agenttable = new xmldb_table('local_saberpro_rag_agent');
        $formatfield = new xmldb_field('formatoitem');
        if ($dbman->field_exists($agenttable, $formatfield)) {
            foreach ($DB->get_records('local_saberpro_rag_agent') as $agent) {
                [$pct, $min, $max, $recursos] = local_saberpro_rag_upgrade_agent_preset($agent);
                $DB->update_record('local_saberpro_rag_agent', (object) [
                    'id' => $agent->id,
                    'pctgrupos' => $pct,
                    'mingrupo' => $min,
                    'maxgrupo' => $max,
                ]);
                foreach ($recursos as $codigo => $prioridad) {
                    if (!$DB->record_exists('local_saberpro_rag_agent_recurso', ['agentid' => $agent->id, 'recurso' => $codigo])) {
                        $DB->insert_record('local_saberpro_rag_agent_recurso', (object) [
                            'agentid' => $agent->id,
                            'recurso' => $codigo,
                            'prioridad' => $prioridad,
                        ]);
                    }
                }
            }
            $dbman->drop_field($agenttable, $formatfield);
        }

        upgrade_plugin_savepoint(true, 2026092900, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026093002) {
        // Nivel del examen (Saber TyT / Saber Pro) y dificultad objetivo. El nivel cambia el registro, el material, los
        // recursos, la demanda cognitiva y la mezcla de dificultad: perfil por agente y nivel, enfoque y peso por
        // afirmacion, recursos por nivel y tipo de material del RAG. Ver dificultad-saberpro-tyt.md.

        // Perfil del agente por nivel.
        $table = new xmldb_table('local_saberpro_rag_agent_nivel');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('agentid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('nivel', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, null);
        $table->add_field('contexto', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('demanda', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('dif1', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('dif2', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('dif3', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('evitar', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('minpalabras', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('maxpalabras', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('mix1', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('mix2', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('mix3', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('agentid', XMLDB_KEY_FOREIGN, ['agentid'], 'local_saberpro_rag_agent', ['id']);
        $table->add_index('agentid-nivel', XMLDB_INDEX_UNIQUE, ['agentid', 'nivel']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Recursos por nivel.
        $table = new xmldb_table('local_saberpro_rag_agent_recurso');
        $field = new xmldb_field('niveles', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'ambos', 'prioridad');
        $firsttime = !$dbman->field_exists($table, $field);
        if ($firsttime) {
            $dbman->add_field($table, $field);
            // Una sola vez: los graficos de varias series o lectura exigente pasan a ser solo de Saber Pro. Si el
            // admin los vuelve a abrir a "ambos" desde el panel, esto no se repite.
            [$insql, $params] = $DB->get_in_or_equal(
                \local_saberpro_rag\local\niveles_seed::RECURSOS_SOLO_PRO, SQL_PARAMS_NAMED);
            $DB->set_field_select('local_saberpro_rag_agent_recurso', 'niveles', 'pro', "recurso $insql", $params);
        }

        // Peso y enfoque por nivel de cada afirmacion.
        $table = new xmldb_table('local_saberpro_rag_marco_afirmacion');
        $field = new xmldb_field('peso', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '0', 'orden');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('enfoquetyt', XMLDB_TYPE_TEXT, null, null, null, null, null, 'peso');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('enfoquepro', XMLDB_TYPE_TEXT, null, null, null, null, null, 'enfoquetyt');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Documentos: tipo de material y nivel controlado (antes el nivel era texto libre).
        $table = new xmldb_table('local_saberpro_rag_knowledge_asset');
        $field = new xmldb_field('materialkind', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'marco', 'leveltag');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Solo se conservan los niveles reconocibles; el resto ('medio', '1', etc.) queda como material general.
        $DB->execute("UPDATE {local_saberpro_rag_knowledge_asset}
                         SET leveltag = NULL
                       WHERE leveltag IS NOT NULL AND leveltag NOT IN ('tyt', 'pro')");

        // Perfiles, enfoques, pesos y tipos de distractor iniciales (idempotente: solo crea lo que falta).
        \local_saberpro_rag\local\niveles_seed::apply();

        upgrade_plugin_savepoint(true, 2026093002, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026100100) {
        // Banco de preguntas (v3): bloques y preguntas listos para servir sin IA. La carga inicial con las preguntas
        // ya generadas la hace mod_saberpro (tarea import_bank), que es quien conoce sus intentos.
        $table = new xmldb_table('local_saberpro_rag_bank_block');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('nivel', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'pro');
        $table->add_field('tipo', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'individual');
        $table->add_field('recurso', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('questioncount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('tema', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('estimulo', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'aprobado');
        $table->add_field('pool', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'general');
        $table->add_field('origen', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'importado');
        $table->add_field('batchid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('sourceref', XMLDB_TYPE_CHAR, '100', null, null, null, null);
        $table->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('auditflags', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('tag-nivel-status-pool', XMLDB_INDEX_NOTUNIQUE, ['competencytag', 'nivel', 'status', 'pool']);
        $table->add_index('contenthash', XMLDB_INDEX_UNIQUE, ['contenthash']);
        $table->add_index('sourceref', XMLDB_INDEX_NOTUNIQUE, ['sourceref']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_saberpro_rag_bank_item');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('blockid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('posicion', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('evidenciaid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('afirmacionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('dificultad', XMLDB_TYPE_INTEGER, '1', null, null, null, null);
        $table->add_field('payload', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('blockid', XMLDB_KEY_FOREIGN, ['blockid'], 'local_saberpro_rag_bank_block', ['id']);
        $table->add_index('blockid-posicion', XMLDB_INDEX_UNIQUE, ['blockid', 'posicion']);
        $table->add_index('evidenciaid', XMLDB_INDEX_NOTUNIQUE, ['evidenciaid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026100100, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026100200) {
        // Generacion automatica del banco: configuracion por seccion, registro de lotes y contador diario de llamadas.
        $table = new xmldb_table('local_saberpro_rag_bank_config');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('nivel', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, null);
        $table->add_field('target', XMLDB_TYPE_INTEGER, '6', null, XMLDB_NOTNULL, null, '250');
        $table->add_field('reservepct', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '20');
        $table->add_field('enabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('failures', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('pauseduntil', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('lasterror', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('lastbatch', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('tag-nivel', XMLDB_INDEX_UNIQUE, ['competencytag', 'nivel']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_saberpro_rag_bank_batch');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('competencytag', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('nivel', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, null);
        $table->add_field('requested', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('generatedcount', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('approved', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('similar', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('flagged', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('blocks', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('calls', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('status', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'ok');
        $table->add_field('detail', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timefinished', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);
        $table->add_index('tag-nivel', XMLDB_INDEX_NOTUNIQUE, ['competencytag', 'nivel']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_saberpro_rag_ia_uso');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('dia', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('proposito', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, null);
        $table->add_field('llamadas', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('dia-proposito', XMLDB_INDEX_UNIQUE, ['dia', 'proposito']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Valores iniciales pedidos por el usuario: 250 preguntas por competencia y nivel, lotes de 10 (la tarea corre
        // cada 5 minutos). Solo se fijan si nadie los configuro antes.
        foreach (\local_saberpro_rag\services\bank_service::GEN_DEFAULTS as $name => $value) {
            if (get_config('local_saberpro_rag', $name) === false) {
                set_config($name, $value, 'local_saberpro_rag');
            }
        }
        \local_saberpro_rag\services\bank_service::ensure_config();

        upgrade_plugin_savepoint(true, 2026100200, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026100600) {
        // Ingesta por etapas (0.9.0): el documento pasa por extract -> (ocr) -> chunk -> embed con puntos de control en la base
        // de datos, en lugar de procesarse entero en una sola tarea adhoc.
        $table = new xmldb_table('local_saberpro_rag_knowledge_asset');
        $newfields = [
            new xmldb_field('phase', XMLDB_TYPE_CHAR, '12', null, null, null, null, 'timemodified'),
            new xmldb_field('extractmode', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'auto', 'phase'),
            new xmldb_field('pagecount', XMLDB_TYPE_INTEGER, '8', null, XMLDB_NOTNULL, null, '0', 'extractmode'),
            new xmldb_field('pagesdone', XMLDB_TYPE_INTEGER, '8', null, XMLDB_NOTNULL, null, '0', 'pagecount'),
            new xmldb_field('attempts', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'pagesdone'),
            new xmldb_field('pauseduntil', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'attempts'),
            new xmldb_field('lastrun', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'pauseduntil'),
            new xmldb_field('aifileuri', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'lastrun'),
            new xmldb_field('aifileexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'aifileuri'),
        ];
        foreach ($newfields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        $table = new xmldb_table('local_saberpro_rag_knowledge_chunk');
        foreach ([
            new xmldb_field('pagefrom', XMLDB_TYPE_INTEGER, '8', null, XMLDB_NOTNULL, null, '0', 'timecreated'),
            new xmldb_field('pageto', XMLDB_TYPE_INTEGER, '8', null, XMLDB_NOTNULL, null, '0', 'pagefrom'),
        ] as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        // El RAG cruza los resultados de Supabase con esta columna en cada consulta: con libros grandes ya no cabe un recorrido completo.
        $index = new xmldb_index('externalvectorid', XMLDB_INDEX_NOTUNIQUE, ['externalvectorid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        $table = new xmldb_table('local_saberpro_rag_knowledge_page');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('assetid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('pagenum', XMLDB_TYPE_INTEGER, '8', null, XMLDB_NOTNULL, null, null);
        $table->add_field('source', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'php');
        $table->add_field('quality', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'ok');
        $table->add_field('wordcount', XMLDB_TYPE_INTEGER, '8', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('content', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('assetid', XMLDB_KEY_FOREIGN, ['assetid'], 'local_saberpro_rag_knowledge_asset', ['id']);
        $table->add_index('assetid-pagenum', XMLDB_INDEX_UNIQUE, ['assetid', 'pagenum']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Las tareas adhoc del motor anterior (una por documento, con 12 reintentos y espera de hasta 24 h) ya no se usan: se
        // borran las que hayan quedado, vivas o agotadas. Un documento que estaba en error o en espera sigue en ese estado.
        $DB->delete_records_select('task_adhoc', "component = ? AND classname LIKE ?", ['local_saberpro_rag', '%ingest_document']);

        foreach (\local_saberpro_rag\local\ingest_config::DEFAULTS as $name => $value) {
            if (get_config('local_saberpro_rag', $name) === false) {
                set_config($name, $value, 'local_saberpro_rag');
            }
        }

        upgrade_plugin_savepoint(true, 2026100600, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026100601) {
        // El motor anterior guardaba tal cual el mensaje de error de Guzzle, que copia la URL de la peticion con la llave de Gemini
        // (?key=...): quedo en el estado de los documentos con error y en la salida de las tareas fallidas. Se tapa la llave en lo ya
        // guardado (gemini_client::redact lo evita de aqui en adelante).
        $pattern = '/([?&]key=)[^&\s"\')]+/i';
        $assets = $DB->get_records_select('local_saberpro_rag_knowledge_asset', $DB->sql_like('statusdetail', ':p'),
            ['p' => '%key=%'], '', 'id, statusdetail');
        foreach ($assets as $asset) {
            $DB->set_field('local_saberpro_rag_knowledge_asset', 'statusdetail',
                preg_replace($pattern, '$1[oculta]', (string) $asset->statusdetail), ['id' => $asset->id]);
        }
        $logs = $DB->get_recordset_select('task_log', $DB->sql_like('classname', ':c') . ' AND ' . $DB->sql_like('output', ':p'),
            ['c' => '%saberpro_rag%', 'p' => '%key=%'], '', 'id, output');
        foreach ($logs as $log) {
            $DB->set_field('task_log', 'output', preg_replace($pattern, '$1[oculta]', (string) $log->output), ['id' => $log->id]);
        }
        $logs->close();

        upgrade_plugin_savepoint(true, 2026100601, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026100700) {
        // El modelo, en modo JSON, a veces escribe \u0000 (u otro caracter de control) donde iba una letra con tilde. Un solo
        // bloque asi en un intento hacia fallar la pantalla entera ("Invalid external api response"). Los que ya estan en el
        // banco se retiran (no se pueden reparar: no se sabe que letra era); a partir de esta version el validador los
        // rechaza al generar, bank_service no los guarda y recurso_validator::limpiar() los quita al mostrar.
        $bad = [];
        $hascontrol = static function ($value) use (&$hascontrol): bool {
            if (is_array($value)) {
                foreach ($value as $v) {
                    if ($hascontrol($v)) {
                        return true;
                    }
                }
                return false;
            }
            return is_string($value) && (bool) preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value);
        };
        foreach ($DB->get_recordset_select('local_saberpro_rag_bank_block', "status <> 'retirado'", null, '', 'id, estimulo') as $block) {
            if ($block->estimulo !== null && $hascontrol(json_decode((string) $block->estimulo, true))) {
                $bad[(int) $block->id] = true;
            }
        }
        $items = $DB->get_recordset_sql("SELECT i.id, i.blockid, i.payload
                                           FROM {local_saberpro_rag_bank_item} i
                                           JOIN {local_saberpro_rag_bank_block} b ON b.id = i.blockid
                                          WHERE b.status <> 'retirado'");
        foreach ($items as $item) {
            if ($hascontrol(json_decode((string) $item->payload, true))) {
                $bad[(int) $item->blockid] = true;
            }
        }
        $items->close();
        if (!empty($bad)) {
            \local_saberpro_rag\services\bank_service::set_status(array_keys($bad), \local_saberpro_rag\services\bank_service::STATUS_RETIRADO);
        }

        upgrade_plugin_savepoint(true, 2026100700, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026101400) {
        // Gobernanza: registro de accesos negados, acciones de gestion y consultas de datos de otras personas.
        $table = new xmldb_table('local_saberpro_rag_audit');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('realuserid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('func', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('area', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('outcome', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('contextid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('script', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('detail', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('ip', XMLDB_TYPE_CHAR, '45', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        $table->add_index('outcome-time', XMLDB_INDEX_NOTUNIQUE, ['outcome', 'timecreated']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026101400, 'local', 'saberpro_rag');
    }

    if ($oldversion < 2026101402) {
        // 'generated' es palabra reservada en MySQL 8 (la tabla no se podia crear alli): pasa a generatedcount.
        $table = new xmldb_table('local_saberpro_rag_bank_batch');
        $field = new xmldb_field('generated', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'generatedcount');
        }
        upgrade_plugin_savepoint(true, 2026101402, 'local', 'saberpro_rag');
    }

    return true;
}

/**
 * Valores iniciales de estructura y recursos para un agente que se migra
 * desde formatoitem. Los codigos de recurso se escriben aqui a proposito (y no
 * se leen de classes/local/recursos.php): un paso de upgrade debe seguir
 * dando el mismo resultado aunque el catalogo cambie despues.
 *
 * Prioridades: 3 alta, 2 media, 1 baja.
 *
 * @param stdClass $agent Fila de local_saberpro_rag_agent con competencytag y formatoitem.
 * @return array [pctgrupos, mingrupo, maxgrupo, [recurso => prioridad]]
 */
function local_saberpro_rag_upgrade_agent_preset(stdClass $agent): array {
    switch ($agent->competencytag) {
        case 'lectura-critica':
            return [80, 3, 5, [
                'narrativo_literario' => 3,
                'expositivo' => 3,
                'argumentativo_opinion' => 3,
                'dialogo_entrevista' => 2,
                'tabla' => 1,
            ]];

        case 'competencias-ciudadanas':
            return [60, 2, 4, [
                'caso_situacion' => 3,
                'argumentativo_opinion' => 2,
                'fragmento_normativo' => 2,
                'dialogo_entrevista' => 2,
                'tabla' => 1,
            ]];

        case 'razonamiento-cuantitativo':
            return [50, 2, 4, [
                'enunciado_autocontenido' => 3,
                'tabla' => 3,
                'barras_verticales' => 2,
                'barras_horizontales' => 2,
                'barras_apiladas' => 2,
                'histograma' => 2,
                'lineas' => 2,
                'area' => 2,
                'torta' => 2,
                'dona' => 2,
                'dispersion' => 2,
                'combinado_barras_lineas' => 2,
                'radar' => 1,
                'area_polar' => 1,
                'burbujas' => 1,
                'caso_situacion' => 2,
                'formulas' => 2,
            ]];

        case 'diseno-de-software':
            return [40, 2, 3, [
                'caso_situacion' => 3,
                'fragmento_codigo' => 3,
                'tabla' => 2,
                'enunciado_autocontenido' => 2,
            ]];
    }

    if (($agent->formatoitem ?? 'autocontenido') === 'con_estimulo') {
        return [50, 2, 3, ['expositivo' => 2, 'caso_situacion' => 2]];
    }
    return [0, 2, 3, ['enunciado_autocontenido' => 3]];
}
