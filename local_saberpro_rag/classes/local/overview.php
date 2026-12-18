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

namespace local_saberpro_rag\local;

use local_saberpro_rag\api\secrets;

/**
 * Estado consolidado del motor por competencia, compartido por todas las
 * pantallas del panel (tablero, pestañas con aviso, tarjetas de agentes).
 *
 * "Lista para generar" replica EXACTAMENTE lo que exigen
 * rag_orchestrator::design_attempt() y generate_blocks() antes de llamar a
 * Gemini: agente activo con al menos un recurso habilitado + al menos una
 * evidencia + al menos un tipo de distractor activo con esa competencia. Los
 * documentos NO son requisito - sin ellos la generacion degrada a Zero-Shot
 * (ver build_context_block()), por eso se muestran como "opcional" y no
 * como faltante.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview {

    /** @var \stdClass[]|null Cache por peticion - varias pantallas lo piden mas de una vez. */
    private static ?array $competencies = null;

    /**
     * Una fila por competencia que aparece en el marco, en los agentes o en
     * los documentos (misma union que usaba el tablero original).
     *
     * @return \stdClass[] Indexado por competencytag, ordenado alfabeticamente.
     */
    public static function competencies(): array {
        global $DB;

        if (self::$competencies !== null) {
            return self::$competencies;
        }

        $rows = [];
        $row = static function (string $tag) use (&$rows): \stdClass {
            if (!isset($rows[$tag])) {
                $rows[$tag] = (object) [
                    'tag' => $tag,
                    'afirmaciones' => 0,
                    'evidencias' => 0,
                    'distractores' => 0,
                    'recursos' => 0,
                    'perfiles' => 0,
                    'ejemplarestyt' => 0,
                    'ejemplarespro' => 0,
                    'agent' => null,
                    'docstotal' => 0,
                    'docsprocessed' => 0,
                    'docspending' => 0,
                    'docserror' => 0,
                    'chunks' => 0,
                ];
            }
            return $rows[$tag];
        };

        foreach ($DB->get_records_sql(
            "SELECT competencytag, COUNT(id) AS total
               FROM {local_saberpro_rag_marco_afirmacion}
           GROUP BY competencytag"
        ) as $r) {
            $row($r->competencytag)->afirmaciones = (int) $r->total;
        }

        foreach ($DB->get_records_sql(
            "SELECT af.competencytag, COUNT(ev.id) AS total
               FROM {local_saberpro_rag_marco_afirmacion} af
               JOIN {local_saberpro_rag_marco_evidencia} ev ON ev.afirmacionid = af.id
           GROUP BY af.competencytag"
        ) as $r) {
            $row($r->competencytag)->evidencias = (int) $r->total;
        }

        foreach ($DB->get_records('local_saberpro_rag_agent') as $agent) {
            $row($agent->competencytag)->agent = $agent;
        }

        // Recursos habilitados que se asignan a bloques (las capacidades como formulas no cuentan: un agente
        // solo con formulas no tiene con que armar ni un bloque).
        foreach ($DB->get_records_sql(
            "SELECT a.competencytag, COUNT(r.id) AS total
               FROM {local_saberpro_rag_agent} a
               JOIN {local_saberpro_rag_agent_recurso} r ON r.agentid = a.id
              WHERE r.recurso <> :formulas
           GROUP BY a.competencytag",
            ['formulas' => recursos::FORMULAS]
        ) as $r) {
            $row($r->competencytag)->recursos = (int) $r->total;
        }

        foreach ($DB->get_records_sql(
            "SELECT competencytag,
                    COUNT(id) AS total,
                    SUM(CASE WHEN status = 'processed' THEN 1 ELSE 0 END) AS processed,
                    SUM(CASE WHEN status IN ('pending', 'processing', 'deleting') THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS errors,
                    SUM(CASE WHEN status = 'processed' THEN chunkcount ELSE 0 END) AS chunks
               FROM {local_saberpro_rag_knowledge_asset}
           GROUP BY competencytag"
        ) as $r) {
            $c = $row($r->competencytag);
            $c->docstotal = (int) $r->total;
            $c->docsprocessed = (int) $r->processed;
            $c->docspending = (int) $r->pending;
            $c->docserror = (int) $r->errors;
            $c->chunks = (int) $r->chunks;
        }

        // Solo tipos activos, y solo para competencias que ya existen por
        // otra via: una relacion huerfana (competencia borrada del marco) no
        // debe "crear" una competencia fantasma en el tablero.
        foreach ($DB->get_records_sql(
            "SELECT dc.competencytag, COUNT(DISTINCT dt.id) AS total
               FROM {local_saberpro_rag_distractor_competencia} dc
               JOIN {local_saberpro_rag_distractor_tipo} dt ON dt.id = dc.distractortipoid
              WHERE dt.isactive = 1
           GROUP BY dc.competencytag"
        ) as $r) {
            if (isset($rows[$r->competencytag])) {
                $rows[$r->competencytag]->distractores = (int) $r->total;
            }
        }

        // Perfiles por nivel configurados (0 a 2): sin perfil el agente genera con las reglas generales.
        foreach ($DB->get_records_sql(
            "SELECT a.competencytag, COUNT(p.id) AS total
               FROM {local_saberpro_rag_agent} a
               JOIN {local_saberpro_rag_agent_nivel} p ON p.agentid = a.id
           GROUP BY a.competencytag"
        ) as $r) {
            $row($r->competencytag)->perfiles = (int) $r->total;
        }

        // Ejemplares (cuadernillos con preguntas reales) ya procesados, por nivel; los generales cuentan en los dos.
        foreach ($DB->get_records_sql(
            "SELECT competencytag,
                    SUM(CASE WHEN leveltag = 'tyt' OR leveltag IS NULL OR leveltag = '' THEN 1 ELSE 0 END) AS tyt,
                    SUM(CASE WHEN leveltag = 'pro' OR leveltag IS NULL OR leveltag = '' THEN 1 ELSE 0 END) AS pro
               FROM {local_saberpro_rag_knowledge_asset}
              WHERE status = 'processed' AND materialkind = 'preguntas'
           GROUP BY competencytag"
        ) as $r) {
            $c = $row($r->competencytag);
            $c->ejemplarestyt = (int) $r->tyt;
            $c->ejemplarespro = (int) $r->pro;
        }
        foreach ($rows as $c) {
            $c->agentactive = $c->agent && (int) $c->agent->isactive === 1;
            // Un agente activo sin recursos no puede armar el examen: cuenta como agente sin terminar.
            $c->agentready = $c->agentactive && $c->recursos > 0;
            $c->ready = $c->agentready && $c->evidencias > 0 && $c->distractores > 0;
            $c->requiredok = (int) ($c->evidencias > 0) + (int) ($c->distractores > 0) + (int) $c->agentready;
        }

        ksort($rows);
        self::$competencies = $rows;
        return $rows;
    }

    /**
     * Recursos habilitados de todos los agentes, en una sola consulta.
     *
     * @return array agentid => [codigo => prioridad], solo codigos que existen en el catalogo
     */
    public static function agent_resources(): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('local_saberpro_rag_agent_recurso', null, 'agentid, id') as $row) {
            if (recursos::exists($row->recurso)) {
                $out[(int) $row->agentid][$row->recurso] = (int) $row->prioridad;
            }
        }
        return $out;
    }

    /**
     * Resumen en una linea de la estructura de examen de un agente.
     *
     * @param \stdClass $agent Fila del agente (pctgrupos, mingrupo, maxgrupo).
     * @return string
     */
    public static function structure_summary(\stdClass $agent): string {
        if ((int) $agent->pctgrupos <= 0) {
            return get_string('structure_individual', 'local_saberpro_rag');
        }
        return get_string('structure_groups', 'local_saberpro_rag', (object) [
            'pct' => (int) $agent->pctgrupos,
            'min' => (int) $agent->mingrupo,
            'max' => (int) $agent->maxgrupo,
        ]);
    }

    /**
     * Recursos de un agente que aplican a un nivel de examen (columna niveles: ambos | el nivel), para la vista
     * previa y las pruebas.
     *
     * @param int $agentid
     * @param string $nivel niveles::TYT | niveles::PRO
     * @return array codigo => prioridad
     */
    public static function agent_resources_for_level(int $agentid, string $nivel): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('local_saberpro_rag_agent_recurso', ['agentid' => $agentid], 'id') as $row) {
            if (recursos::exists($row->recurso) && in_array((string) ($row->niveles ?: 'ambos'), ['ambos', $nivel], true)) {
                $out[$row->recurso] = (int) $row->prioridad;
            }
        }
        return $out;
    }

    /**
     * Contexto de la vista previa del esqueleto de un agente (sin llamar a la IA): como quedaria un examen de
     * $total preguntas de un nivel con la configuracion GUARDADA del agente.
     *
     * @param \stdClass $agent
     * @param array $recursos codigo => prioridad (ya filtrados por nivel: ver agent_resources_for_level())
     * @param int $total
     * @param int $seed Semilla del esqueleto (la misma semilla da el mismo ejemplo).
     * @param string $nivel Nivel del examen.
     * @param array|null $perfil Perfil del agente para el nivel (mix1, mix2, mix3) o null.
     * @return array Contexto de la plantilla blueprint_preview.
     */
    public static function blueprint_preview(\stdClass $agent, array $recursos, int $total, int $seed,
            string $nivel = niveles::PRO, ?array $perfil = null): array {
        $mix = niveles::mix($nivel, $perfil ? [(int) $perfil['mix1'], (int) $perfil['mix2'], (int) $perfil['mix3']] : null);
        $bloques = exam_blueprint::esqueleto($agent, $recursos, $total, $seed, false, $mix);
        $summary = exam_blueprint::summary($bloques);

        $chips = [];
        foreach ($bloques as $b) {
            $familia = recursos::familia_of($b['recurso']);
            $chips[] = [
                'orden' => $b['orden'],
                'count' => $b['cantidad'],
                'isgroup' => $b['tipo'] === exam_blueprint::TIPO_GRUPO,
                'label' => recursos::label($b['recurso']),
                'familia' => $familia,
                'title' => get_string($b['tipo'] === exam_blueprint::TIPO_GRUPO ? 'preview_group_title' : 'preview_single_title',
                    'local_saberpro_rag', (object) ['count' => $b['cantidad'], 'label' => recursos::label($b['recurso'])]),
            ];
        }

        $porrecurso = [];
        foreach ($summary['porrecurso'] as $codigo => $n) {
            $porrecurso[] = [
                'label' => recursos::label($codigo),
                'count' => $n,
                'familia' => recursos::familia_of($codigo),
            ];
        }

        return [
            'title' => get_string('preview_title_level', 'local_saberpro_rag',
                (object) ['level' => niveles::label($nivel), 'count' => $total]),
            'blocks' => $chips,
            'stats' => [
                ['value' => count($bloques), 'label' => get_string('preview_blocks', 'local_saberpro_rag')],
                ['value' => $summary['grupos'], 'label' => get_string('preview_groups', 'local_saberpro_rag')],
                ['value' => $summary['preguntasengrupos'], 'label' => get_string('preview_groupquestions', 'local_saberpro_rag')],
                ['value' => $summary['individuales'], 'label' => get_string('preview_singles', 'local_saberpro_rag')],
                ['value' => $summary['pordificultad'][1], 'label' => get_string('preview_dif1', 'local_saberpro_rag')],
                ['value' => $summary['pordificultad'][2], 'label' => get_string('preview_dif2', 'local_saberpro_rag')],
                ['value' => $summary['pordificultad'][3], 'label' => get_string('preview_dif3', 'local_saberpro_rag')],
            ],
            'resources' => $porrecurso,
            'seed' => $seed,
        ];
    }
    /**
     * Competencias "oficiales" = las que tienen al menos una afirmacion en el
     * marco. Es la unica fuente valida para los selects de agentes,
     * documentos y distractores (ver comentario en asset_form.php).
     *
     * @return array competencytag => etiqueta legible
     */
    public static function marco_competency_options(): array {
        $options = [];
        foreach (self::competencies() as $c) {
            if ($c->afirmaciones > 0) {
                $options[$c->tag] = self::label($c->tag);
            }
        }
        return $options;
    }

    /**
     * "razonamiento-cuantitativo" -> "Razonamiento cuantitativo". Solo para
     * mostrar: el valor guardado sigue siendo siempre el tag en minuscula.
     *
     * @param string $tag
     * @return string
     */
    public static function label(string $tag): string {
        $text = trim(str_replace(['-', '_'], ' ', $tag));
        if ($text === '') {
            return $tag;
        }
        return \core_text::strtoupper(\core_text::substr($text, 0, 1)) . \core_text::substr($text, 1);
    }

    /**
     * Normaliza lo que alguien escribe como competencia nueva al formato de
     * tag que usan todas las tablas y Supabase: minuscula, sin tildes,
     * espacios convertidos en guion. "Lectura Critica" (con o sin tilde)
     * -> "lectura-critica".
     * La comparacion en Supabase es sensible a mayusculas (ver
     * upload_asset.php), por eso nunca se guarda tal cual.
     *
     * @param string $value
     * @return string Cadena vacia si no queda nada utilizable.
     */
    public static function normalize_tag(string $value): string {
        $value = \core_text::strtolower(\core_text::specialtoascii(trim($value)));
        $value = preg_replace('/\s+/', '-', $value);
        $value = preg_replace('/[^a-z0-9_-]/', '', $value);
        return trim(preg_replace('/-+/', '-', $value), '-');
    }

    /**
     * Estado de las credenciales externas (solo si estan o no, nunca su valor).
     *
     * @return \stdClass
     */
    public static function connections(): \stdClass {
        return (object) [
            'gemini' => secrets::get_gemini_api_key() !== '',
            'geminisecondary' => secrets::get_gemini_api_key_secondary() !== '',
            'supabase' => secrets::get_supabase_url() !== '' && secrets::get_supabase_service_key() !== '',
        ];
    }

    /**
     * Tipos de distractor activos que no aplican a ninguna competencia: el
     * orquestador nunca se los ofrece a Gemini (ver
     * rag_orchestrator::get_active_distractor_tipos()).
     *
     * @return int
     */
    public static function orphan_distractor_count(): int {
        global $DB;
        return (int) $DB->count_records_sql(
            "SELECT COUNT(dt.id)
               FROM {local_saberpro_rag_distractor_tipo} dt
              WHERE dt.isactive = 1
                AND NOT EXISTS (SELECT 1 FROM {local_saberpro_rag_distractor_competencia} dc
                                 WHERE dc.distractortipoid = dt.id)"
        );
    }

    /**
     * Afirmaciones sin ninguna evidencia (no bloquean la generacion si la
     * competencia tiene otras, pero nunca se van a evaluar).
     *
     * @return int
     */
    public static function empty_afirmacion_count(): int {
        global $DB;
        return (int) $DB->count_records_sql(
            "SELECT COUNT(af.id)
               FROM {local_saberpro_rag_marco_afirmacion} af
              WHERE NOT EXISTS (SELECT 1 FROM {local_saberpro_rag_marco_evidencia} ev
                                 WHERE ev.afirmacionid = af.id)"
        );
    }
}
