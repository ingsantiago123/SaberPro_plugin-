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

namespace local_saberpro_rag\services;

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\local\niveles;

/**
 * Banco de preguntas (plan v3): guarda bloques ya generados para servirlos en cualquier intento sin volver a llamar a
 * la IA. Es interno del motor: mod_saberpro entra siempre por rag_orchestrator (bank_*).
 *
 * Reglas:
 *  - El contenido no se edita. Un bloque malo se retira (status=retirado) y deja de servirse, pero no se borra: los
 *    intentos que ya lo usaron lo siguen mostrando (bank_blocks() devuelve tambien los retirados).
 *  - Las preguntas se guardan con letras CANONICAS; cada intento las muestra con su propia permutacion.
 *  - Insertar no valida (decision del usuario): solo se descartan copias exactas (contenthash) y se limpian las
 *    retroalimentaciones que citan letras de opciones, porque el motor baraja las letras despues de generar y esas
 *    citas quedan apuntando a la opcion equivocada (bandera "letras").
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bank_service {

    /** @var string Se sirve en los examenes. */
    const STATUS_APROBADO = 'aprobado';
    /** @var string En revision: no se sirve. */
    const STATUS_BORRADOR = 'borrador';
    /** @var string Retirado: no se vuelve a servir, pero se conserva. */
    const STATUS_RETIRADO = 'retirado';

    /** @var string Pool de uso general (diagnostico, practica, examenes reales). */
    const POOL_GENERAL = 'general';
    /** @var string Reserva del simulacro final. */
    const POOL_FINAL = 'final';

    /** @var string Preguntas de intentos anteriores, cargadas por mod_saberpro. */
    const ORIGEN_IMPORTADO = 'importado';
    /** @var string Generadas en un reto IA personalizado. */
    const ORIGEN_RETO = 'reto_ia';
    /** @var string Generadas por la tarea programada del banco (bank_generator). */
    const ORIGEN_LOTE = 'lote';

    /** @var string Bandera: la retroalimentacion citaba letras de opciones y se limpio. */
    const FLAG_LETRAS = 'letras';

    /**
     * Valores iniciales de la generacion automatica (config_plugins de local_saberpro_rag). Se editan en la pestana
     * Banco del panel.
     *
     * - bankgen_enabled: la tarea programada genera (1) o esta en pausa (0).
     * - bankgen_batchsize: preguntas de cada lote (la tarea corre cada 5 minutos: un lote por ejecucion).
     * - bankgen_dailycap: tope de llamadas a la IA por dia de cuota para el banco (0 = sin tope). Deja cuota libre
     *   para los retos de los estudiantes, que usan la misma llave.
     * - bankgen_target: objetivo de preguntas aprobadas por seccion (competencia x nivel) al crear su fila.
     * - bankgen_reserve: porcentaje de lo generado que entra a la reserva del simulacro final.
     */
    const GEN_DEFAULTS = [
        'bankgen_enabled' => 1,
        'bankgen_batchsize' => 10,
        'bankgen_dailycap' => 600,
        'bankgen_target' => 250,
        'bankgen_reserve' => 20,
    ];

    /**
     * @param string $name Clave de self::GEN_DEFAULTS.
     * @return int Valor configurado, o el inicial si nadie lo cambio.
     */
    public static function gen_setting(string $name): int {
        $value = get_config('local_saberpro_rag', $name);
        return $value === false || $value === '' ? (int) self::GEN_DEFAULTS[$name] : (int) $value;
    }

    /**
     * Inserta bloques en el banco. Cada bloque entra completo o no entra (transaccion por bloque). Una copia exacta
     * de un bloque que ya existe no se duplica: se devuelven los ids del existente.
     *
     * @param array $bloques Lista de [
     *     'competencytag', 'nivel', 'tipo' (grupo|individual), 'recurso', 'tema', 'estimulo' (array|null),
     *     'sourceref' (opcional), 'pool' (opcional), 'status' (opcional), 'flags' (opcional: avisos
     *     de calidad, string[], que se guardan en auditflags),
     *     'items' => [['evidenciaid', 'dificultad' (int|null), 'payload' (array: enunciado, opciones, ...)]]
     * ]
     * @param string $origen self::ORIGEN_*
     * @param int|null $batchid
     * @return array Un resultado por bloque, con la misma clave: ['blockid' => int, 'itemids' => int[] (en el orden
     *               de items), 'duplicate' => bool], o null si el bloque no traia preguntas utilizables.
     */
    public static function add_blocks(array $bloques, string $origen, ?int $batchid = null): array {
        global $DB;

        $evidenciaids = [];
        foreach ($bloques as $bloque) {
            foreach ($bloque['items'] ?? [] as $item) {
                if (!empty($item['evidenciaid'])) {
                    $evidenciaids[] = (int) $item['evidenciaid'];
                }
            }
        }
        $afirmaciones = [];
        if (!empty($evidenciaids)) {
            [$insql, $params] = $DB->get_in_or_equal(array_unique($evidenciaids));
            $afirmaciones = $DB->get_records_select_menu('local_saberpro_rag_marco_evidencia', "id $insql", $params,
                '', 'id, afirmacionid');
        }

        $results = [];
        $touched = [];
        $now = time();
        foreach ($bloques as $key => $bloque) {
            // Se conservan las claves originales: itemids sale con la misma clave que cada pregunta de entrada.
            $items = array_filter(array_values($bloque['items'] ?? []), static function ($item): bool {
                $p = $item['payload'] ?? null;
                return is_array($p) && trim((string) ($p['enunciado'] ?? '')) !== '' && is_array($p['opciones'] ?? null);
            });
            // Texto con caracteres de control en lugar de letras (el modelo escribe \u0000 donde iba una tilde): no se guarda,
            // porque una sola de esas pregunta hace fallar la pantalla del intento que la sirva. Un bloque descartado
            // cuenta como "sin preguntas utilizables" y el generador lo pide de nuevo.
            if (empty($items) || self::tiene_controles($bloque['estimulo'] ?? null) || self::tiene_controles($items)) {
                $results[$key] = null;
                continue;
            }

            $tag = (string) $bloque['competencytag'];
            $nivel = niveles::normalize((string) ($bloque['nivel'] ?? ''));
            $estimulo = is_array($bloque['estimulo'] ?? null) ? $bloque['estimulo'] : null;
            $hash = self::content_hash($tag, $nivel, $estimulo, $items);

            $existing = $DB->get_record('local_saberpro_rag_bank_block', ['contenthash' => $hash], 'id');
            if ($existing) {
                $itemids = $DB->get_fieldset_select('local_saberpro_rag_bank_item', 'id', 'blockid = ? ORDER BY posicion',
                    [$existing->id]);
                $results[$key] = ['blockid' => (int) $existing->id, 'itemids' => array_map('intval', $itemids),
                    'duplicate' => true];
                continue;
            }

            $flags = [];
            foreach ((array) ($bloque['flags'] ?? []) as $flag) {
                $flags[\core_text::substr(trim((string) $flag), 0, 30)] = true;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $blockid = $DB->insert_record('local_saberpro_rag_bank_block', (object) [
                    'competencytag' => $tag,
                    'nivel' => $nivel,
                    'tipo' => count($items) > 1 ? 'grupo' : (string) ($bloque['tipo'] ?? 'individual'),
                    'recurso' => (string) ($bloque['recurso'] ?? ''),
                    'questioncount' => count($items),
                    'tema' => \core_text::substr(trim((string) ($bloque['tema'] ?? '')), 0, 255) ?: null,
                    'estimulo' => $estimulo === null ? null : self::json($estimulo),
                    'status' => (string) ($bloque['status'] ?? self::STATUS_APROBADO),
                    'pool' => (string) ($bloque['pool'] ?? self::POOL_GENERAL),
                    'origen' => $origen,
                    'batchid' => $batchid,
                    'sourceref' => isset($bloque['sourceref']) ? \core_text::substr((string) $bloque['sourceref'], 0, 100) : null,
                    'contenthash' => $hash,
                    'auditflags' => null,
                    'timecreated' => $now,
                    'timemodified' => $now,
                ]);

                $itemids = [];
                $posicion = 0;
                foreach ($items as $itemkey => $item) {
                    $payload = $item['payload'];
                    [$retro, $cambio] = self::limpiar_letras((string) ($payload['retroalimentacion'] ?? ''));
                    if ($cambio) {
                        $payload['retroalimentacion'] = $retro;
                        $flags[self::FLAG_LETRAS] = true;
                    }
                    // El estimulo vive en el bloque: no se repite en cada pregunta.
                    unset($payload['estimulo'], $payload['formatoitem'], $payload['qa']);
                    $evidenciaid = !empty($item['evidenciaid']) ? (int) $item['evidenciaid'] : null;
                    $dificultad = isset($item['dificultad']) && (int) $item['dificultad'] >= 1 ? (int) $item['dificultad'] : null;
                    $itemids[$itemkey] = (int) $DB->insert_record('local_saberpro_rag_bank_item', (object) [
                        'blockid' => $blockid,
                        'posicion' => $posicion++,
                        'evidenciaid' => $evidenciaid,
                        'afirmacionid' => $evidenciaid && isset($afirmaciones[$evidenciaid]) ? (int) $afirmaciones[$evidenciaid] : null,
                        'dificultad' => $dificultad,
                        'payload' => self::json($payload),
                        'timecreated' => $now,
                    ]);
                }
                if (!empty($flags)) {
                    $DB->set_field('local_saberpro_rag_bank_block', 'auditflags',
                        \core_text::substr(implode(',', array_keys($flags)), 0, 255), ['id' => $blockid]);
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }

            $touched[$tag . '|' . $nivel] = [$tag, $nivel];
            $results[$key] = ['blockid' => (int) $blockid, 'itemids' => $itemids, 'duplicate' => false];
        }

        foreach ($touched as [$tag, $nivel]) {
            self::invalidate($tag, $nivel);
        }
        return $results;
    }

    /**
     * Metadatos livianos de los bloques que se pueden servir (aprobados) de una competencia y nivel, sin el
     * contenido. Es lo que lee el ensamblador; vive en cache hasta que el banco de esa competencia cambia.
     *
     * @param string $tag
     * @param string $nivel
     * @return array blockid => ['id', 'tipo', 'recurso', 'pool', 'questioncount',
     *               'items' => [['id', 'evidenciaid', 'dificultad'], ...] en el orden del bloque]
     */
    public static function index(string $tag, string $nivel): array {
        global $DB;

        $nivel = niveles::normalize($nivel);
        $cache = \cache::make('local_saberpro_rag', 'bankindex');
        $key = self::cache_key($tag, $nivel);
        $index = $cache->get($key);
        if ($index !== false) {
            return $index;
        }

        $index = [];
        $sql = "SELECT i.id AS itemid, i.posicion, i.evidenciaid, i.dificultad,
                       b.id AS blockid, b.tipo, b.recurso, b.pool
                  FROM {local_saberpro_rag_bank_block} b
                  JOIN {local_saberpro_rag_bank_item} i ON i.blockid = b.id
                 WHERE b.competencytag = :tag AND b.nivel = :nivel AND b.status = :status
              ORDER BY b.id, i.posicion";
        $rs = $DB->get_recordset_sql($sql, ['tag' => $tag, 'nivel' => $nivel, 'status' => self::STATUS_APROBADO]);
        foreach ($rs as $row) {
            $bid = (int) $row->blockid;
            if (!isset($index[$bid])) {
                $index[$bid] = [
                    'id' => $bid,
                    'tipo' => (string) $row->tipo,
                    'recurso' => (string) $row->recurso,
                    'pool' => (string) $row->pool,
                    'questioncount' => 0,
                    'items' => [],
                ];
            }
            $index[$bid]['items'][] = [
                'id' => (int) $row->itemid,
                'evidenciaid' => (int) $row->evidenciaid,
                'dificultad' => $row->dificultad === null ? null : (int) $row->dificultad,
            ];
            $index[$bid]['questioncount']++;
        }
        $rs->close();

        $cache->set($key, $index);
        return $index;
    }

    /**
     * Contenido completo de bloques del banco, incluidos los retirados (un intento viejo los sigue mostrando).
     *
     * @param int[] $ids
     * @return array blockid => ['id', 'competencytag', 'nivel', 'tipo', 'recurso', 'tema', 'estimulo' (array|null),
     *               'status', 'pool', 'origen', 'auditflags', 'items' => [itemid => ['id', 'posicion', 'evidenciaid',
     *               'afirmacionid', 'dificultad', 'payload' (array)]]]
     */
    public static function blocks(array $ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids);
        $out = [];
        foreach ($DB->get_records_select('local_saberpro_rag_bank_block', "id $insql", $params) as $b) {
            $estimulo = $b->estimulo === null ? null : json_decode($b->estimulo, true);
            $out[(int) $b->id] = [
                'id' => (int) $b->id,
                'competencytag' => (string) $b->competencytag,
                'nivel' => (string) $b->nivel,
                'tipo' => (string) $b->tipo,
                'recurso' => (string) $b->recurso,
                'tema' => (string) $b->tema,
                'estimulo' => is_array($estimulo) ? $estimulo : null,
                'status' => (string) $b->status,
                'pool' => (string) $b->pool,
                'origen' => (string) $b->origen,
                'auditflags' => (string) $b->auditflags,
                'questioncount' => (int) $b->questioncount,
                'timecreated' => (int) $b->timecreated,
                'items' => [],
            ];
        }
        foreach ($DB->get_records_select('local_saberpro_rag_bank_item', "blockid $insql", $params, 'blockid, posicion') as $i) {
            if (!isset($out[(int) $i->blockid])) {
                continue;
            }
            $out[(int) $i->blockid]['items'][(int) $i->id] = self::item_row($i);
        }
        return $out;
    }

    /**
     * Preguntas del banco por id (con el id de su bloque).
     *
     * @param int[] $ids
     * @return array itemid => ['id', 'blockid', 'posicion', 'evidenciaid', 'afirmacionid', 'dificultad', 'payload']
     */
    public static function items(array $ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids);
        $out = [];
        foreach ($DB->get_records_select('local_saberpro_rag_bank_item', "id $insql", $params) as $i) {
            $out[(int) $i->id] = self::item_row($i);
        }
        return $out;
    }

    /**
     * Cambia el estado de varios bloques (retirar, restaurar).
     *
     * @param int[] $ids
     * @param string $status self::STATUS_*
     * @return void
     */
    public static function set_status(array $ids, string $status): void {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids) || !in_array($status, [self::STATUS_APROBADO, self::STATUS_BORRADOR, self::STATUS_RETIRADO], true)) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($ids);
        $touched = $DB->get_records_select('local_saberpro_rag_bank_block', "id $insql", $params, '',
            'DISTINCT ' . $DB->sql_concat('competencytag', "'|'", 'nivel') . ' AS k, competencytag, nivel');
        $DB->execute("UPDATE {local_saberpro_rag_bank_block} SET status = ?, timemodified = ? WHERE id $insql",
            array_merge([$status, time()], $params));
        foreach ($touched as $t) {
            self::invalidate((string) $t->competencytag, (string) $t->nivel);
        }
    }

    /**
     * Conteos del banco por competencia, nivel, pool y estado.
     *
     * @return array tag => nivel => ['aprobado' => ['general' => preguntas, 'final' => preguntas, 'bloques' => n],
     *               'borrador' => preguntas, 'retirado' => preguntas]
     */
    public static function counts(): array {
        global $DB;

        $sql = "SELECT " . $DB->sql_concat('competencytag', "'|'", 'nivel', "'|'", 'status', "'|'", 'pool') . " AS k,
                       competencytag, nivel, status, pool, COUNT(1) AS bloques, SUM(questioncount) AS preguntas
                  FROM {local_saberpro_rag_bank_block}
              GROUP BY competencytag, nivel, status, pool";
        $out = [];
        foreach ($DB->get_records_sql($sql) as $r) {
            $tag = (string) $r->competencytag;
            $nivel = (string) $r->nivel;
            if (!isset($out[$tag][$nivel])) {
                $out[$tag][$nivel] = [
                    self::STATUS_APROBADO => [self::POOL_GENERAL => 0, self::POOL_FINAL => 0, 'bloques' => 0],
                    self::STATUS_BORRADOR => 0,
                    self::STATUS_RETIRADO => 0,
                ];
            }
            if ($r->status === self::STATUS_APROBADO) {
                $pool = $r->pool === self::POOL_FINAL ? self::POOL_FINAL : self::POOL_GENERAL;
                $out[$tag][$nivel][self::STATUS_APROBADO][$pool] += (int) $r->preguntas;
                $out[$tag][$nivel][self::STATUS_APROBADO]['bloques'] += (int) $r->bloques;
            } else if (isset($out[$tag][$nivel][$r->status])) {
                $out[$tag][$nivel][$r->status] += (int) $r->preguntas;
            }
        }
        return $out;
    }

    /**
     * Pagina del listado del panel.
     *
     * @param array $filters ['tag', 'nivel', 'status', 'origen', 'flag'] (vacios = todos)
     * @param int $page Desde 0.
     * @param int $perpage
     * @return array [bloques (stdClass con firststem), total]
     */
    public static function search(array $filters, int $page, int $perpage): array {
        global $DB;

        $where = [];
        $params = [];
        foreach (['tag' => 'competencytag', 'nivel' => 'nivel', 'status' => 'status', 'origen' => 'origen'] as $key => $field) {
            if (!empty($filters[$key])) {
                $where[] = "b.$field = :$key";
                $params[$key] = $filters[$key];
            }
        }
        if (!empty($filters['flag'])) {
            $where[] = $DB->sql_like('b.auditflags', ':flag', false);
            $params['flag'] = '%' . $DB->sql_like_escape($filters['flag']) . '%';
        }
        $wheresql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $total = $DB->count_records_sql("SELECT COUNT(1) FROM {local_saberpro_rag_bank_block} b $wheresql", $params);
        $rows = $DB->get_records_sql("SELECT b.* FROM {local_saberpro_rag_bank_block} b $wheresql ORDER BY b.id DESC",
            $params, $page * $perpage, $perpage);

        if (!empty($rows)) {
            [$insql, $inparams] = $DB->get_in_or_equal(array_keys($rows));
            $firsts = $DB->get_records_select('local_saberpro_rag_bank_item', "blockid $insql AND posicion = 0", $inparams,
                '', 'blockid, payload');
            foreach ($rows as $row) {
                $payload = isset($firsts[$row->id]) ? json_decode($firsts[$row->id]->payload, true) : [];
                $row->firststem = (string) ($payload['enunciado'] ?? '');
            }
        }
        return [array_values($rows), $total];
    }

    /**
     * Crea la configuracion de las secciones que todavia no la tienen: una por competencia con agente activo y por
     * nivel. Idempotente y barata; la llaman el panel, la tarea y el upgrade.
     *
     * @return void
     */
    public static function ensure_config(): void {
        global $DB;

        $now = time();
        $existing = [];
        foreach ($DB->get_records('local_saberpro_rag_bank_config', null, '', 'id, competencytag, nivel') as $row) {
            $existing[$row->competencytag . '|' . $row->nivel] = true;
        }
        foreach (rag_orchestrator::get_available_competencies() as $tag) {
            foreach (niveles::codes() as $nivel) {
                if (isset($existing[$tag . '|' . $nivel])) {
                    continue;
                }
                $DB->insert_record('local_saberpro_rag_bank_config', (object) [
                    'competencytag' => $tag,
                    'nivel' => $nivel,
                    'target' => self::gen_setting('bankgen_target'),
                    'reservepct' => self::gen_setting('bankgen_reserve'),
                    'enabled' => 1,
                    'failures' => 0,
                    'pauseduntil' => 0,
                    'lasterror' => null,
                    'lastbatch' => 0,
                    'timemodified' => $now,
                ]);
            }
        }
    }

    /**
     * Las secciones del banco (competencia x nivel) con su configuracion y cuanto hay.
     *
     * @return array Lista de ['id', 'tag', 'nivel', 'target', 'reservepct', 'enabled', 'failures', 'pauseduntil',
     *               'lasterror', 'lastbatch', 'approved' (preguntas aprobadas, todos los pools), 'general', 'final',
     *               'available' (si la competencia sigue teniendo agente activo)], por competencia y nivel.
     */
    public static function sections(): array {
        global $DB;

        self::ensure_config();
        $counts = self::counts();
        $available = array_flip(rag_orchestrator::get_available_competencies());
        $out = [];
        foreach ($DB->get_records('local_saberpro_rag_bank_config', null, 'competencytag, nivel') as $c) {
            $aprobado = $counts[$c->competencytag][$c->nivel][self::STATUS_APROBADO] ?? null;
            $general = $aprobado ? (int) $aprobado[self::POOL_GENERAL] : 0;
            $final = $aprobado ? (int) $aprobado[self::POOL_FINAL] : 0;
            $out[] = [
                'id' => (int) $c->id,
                'tag' => (string) $c->competencytag,
                'nivel' => (string) $c->nivel,
                'target' => (int) $c->target,
                'reservepct' => (int) $c->reservepct,
                'enabled' => (int) $c->enabled === 1,
                'failures' => (int) $c->failures,
                'pauseduntil' => (int) $c->pauseduntil,
                'lasterror' => (string) $c->lasterror,
                'lastbatch' => (int) $c->lastbatch,
                'approved' => $general + $final,
                'general' => $general,
                'final' => $final,
                'available' => isset($available[$c->competencytag]),
            ];
        }
        return $out;
    }

    /**
     * Guarda lo que el admin edito de una seccion (objetivo, reserva final, activa) y la saca de una pausa por fallos:
     * si cambio algo es porque quiere que vuelva a intentarlo.
     *
     * @param int $id
     * @param int $target 0 a 5000.
     * @param int $reservepct 0 a 90.
     * @param bool $enabled
     * @return void
     */
    public static function save_section(int $id, int $target, int $reservepct, bool $enabled): void {
        global $DB;

        $row = $DB->get_record('local_saberpro_rag_bank_config', ['id' => $id], '*', MUST_EXIST);
        $row->target = max(0, min(5000, $target));
        $row->reservepct = max(0, min(90, $reservepct));
        $row->enabled = $enabled ? 1 : 0;
        if ($enabled) {
            $row->failures = 0;
            $row->pauseduntil = 0;
            $row->lasterror = null;
        }
        $row->timemodified = time();
        $DB->update_record('local_saberpro_rag_bank_config', $row);
    }

    /**
     * Neutraliza las citas a letras de opciones en un texto de retroalimentacion ("La opcion B es correcta",
     * "Las opciones A, C y D..."). No se puede saber a que opcion apuntaba la cita (las letras se barajaron despues
     * de generar), asi que se reemplaza por una referencia sin letra. La letra debe ser mayuscula y aislada: "la
     * respuesta a la pregunta" no se toca.
     *
     * @param string $texto
     * @return array [texto limpio, si hubo cambios]
     */
    public static function limpiar_letras(string $texto): array {
        if ($texto === '') {
            return [$texto, false];
        }
        $letra = '\(?(?-i:[A-D])\)?(?![\p{L}\p{N}])';
        $palabra = '(?:opci(?:o|ó)n(?:es)?|alternativas?|literal(?:es)?|respuestas?|incisos?)';
        $original = $texto;

        // 1. Listas: "las opciones B, C y D" -> "las demas opciones".
        $texto = preg_replace_callback(
            '/(\b(?:las|Las|LAS)\s+)?\b' . $palabra . '\s+' . $letra . '(?:\s*(?:,|\by\b|\be\b|\bo\b|\bu\b)\s*' . $letra . ')+/iu',
            static function (array $m): string {
                $mayuscula = isset($m[1]) && $m[1] !== '' && ctype_upper($m[1][0]);
                return ($mayuscula ? 'Las' : 'las') . ' demas opciones';
            },
            $texto
        );

        // 2. "La opcion B es (la) correcta" -> "Esta es la opcion correcta".
        $texto = preg_replace_callback(
            '/(\b(?:la|La|LA)\s+)?\b' . $palabra . '\s+' . $letra . '\s+es\s+(?:la\s+)?(?:correcta|acertada|adecuada|v(?:a|á)lida)/iu',
            static function (array $m): string {
                $mayuscula = isset($m[1]) && $m[1] !== '' && ctype_upper($m[1][0]);
                return ($mayuscula ? 'Esta' : 'esta') . ' es la opcion correcta';
            },
            $texto
        );

        // 3. Cualquier otra cita suelta: "la opcion C" -> "esa opcion".
        $texto = preg_replace_callback(
            '/(\b(?:la|La|LA|el|El|EL)\s+)?\b' . $palabra . '\s+' . $letra . '/iu',
            static function (array $m): string {
                $mayuscula = isset($m[1]) && $m[1] !== '' && ctype_upper($m[1][0]);
                return ($mayuscula ? 'Esa' : 'esa') . ' opcion';
            },
            $texto
        );

        // 4. Letra sola despues de "la": "la C distorsiona" -> "esa opcion distorsiona". Solo si el texto ya habla de
        // opciones: en un texto de matematicas "la A" puede ser un punto o una variable.
        if (preg_match('/\bopci(?:o|ó)n(?:es)?\b/iu', $texto)) {
            $texto = preg_replace_callback(
                '/\b(la|La|LA)\s+\(?(?-i:[A-D])\)?(?=[\s,.;:])/u',
                static fn(array $m): string => (ctype_upper($m[1][0]) ? 'Esa' : 'esa') . ' opcion',
                $texto
            );
        }

        return [$texto, $texto !== $original];
    }

    /**
     * @param \stdClass $i Fila de bank_item.
     * @return array
     */
    private static function item_row(\stdClass $i): array {
        $payload = json_decode((string) $i->payload, true);
        return [
            'id' => (int) $i->id,
            'blockid' => (int) $i->blockid,
            'posicion' => (int) $i->posicion,
            'evidenciaid' => (int) $i->evidenciaid,
            'afirmacionid' => (int) $i->afirmacionid,
            'dificultad' => $i->dificultad === null ? null : (int) $i->dificultad,
            'payload' => is_array($payload) ? $payload : [],
        ];
    }

    /**
     * @param string $tag
     * @param string $nivel
     * @param array|null $estimulo
     * @param array $items
     * @return string
     */
    private static function content_hash(string $tag, string $nivel, ?array $estimulo, array $items): string {
        $stems = array_map(static fn(array $item): string => trim(preg_replace('/\s+/', ' ',
            \core_text::strtolower((string) ($item['payload']['enunciado'] ?? '')))), $items);
        return sha1($tag . '|' . $nivel . '|' . ($estimulo === null ? '' : self::json($estimulo)) . '|' . implode('||', $stems));
    }

    /**
     * @param string $tag
     * @param string $nivel
     * @return string Clave valida para un cache con simplekeys.
     */
    private static function cache_key(string $tag, string $nivel): string {
        return 'idx_' . md5($tag . '|' . $nivel);
    }

    /**
     * @param string $tag
     * @param string $nivel
     * @return void
     */
    private static function invalidate(string $tag, string $nivel): void {
        \cache::make('local_saberpro_rag', 'bankindex')->delete(self::cache_key($tag, $nivel));
    }

    /**
     * @param mixed $value Texto, o arreglo de textos (a cualquier profundidad).
     * @return bool Si algun texto trae caracteres de control que no son salto de linea, tabulacion ni retorno.
     */
    private static function tiene_controles($value): bool {
        if (is_array($value)) {
            foreach ($value as $v) {
                if (self::tiene_controles($v)) {
                    return true;
                }
            }
            return false;
        }
        return is_string($value) && (bool) preg_match(\local_saberpro_rag\local\recurso_validator::CONTROLES, $value);
    }

    /**
     * @param mixed $data
     * @return string
     */
    private static function json($data): string {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
