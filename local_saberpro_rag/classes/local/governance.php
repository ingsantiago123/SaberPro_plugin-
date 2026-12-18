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

defined('MOODLE_INTERNAL') || die();

/**
 * Gobernanza del simulador (este motor + mod_saberpro): quien puede hacer que.
 *
 * Tres piezas, todas aqui:
 * - AREAS: pocas areas de trabajo, cada una es UN permiso de Moodle (capacidad). El codigo nunca pregunta por el nombre
 *   de un rol; a quien se le da cada permiso se decide en Moodle (o en la pantalla de gobernanza), no en el codigo.
 * - FUNCTIONS: cada funcion del sistema (pantalla o servicio) pertenece a un area. Una pantalla nueva solo se registra
 *   aqui y llama a guard(): no hace falta inventar un permiso por funcion.
 * - Registro (tabla local_saberpro_rag_audit): todo acceso negado, toda accion de gestion (envio de formulario o
 *   enlace con sesskey) y toda consulta de datos de otra persona (AUDITREAD) queda con quien, que, cuando y desde donde.
 *
 * Separacion estudiante / gestion en los dos sentidos: las areas de gestion nunca se dan a roles de estudiante o
 * publicos (lo vigila governance_check y la pantalla no lo permite), y el area de estudiante no se concede por ser
 * administrador del sitio (doanything = false): quien administra no presenta simulacros sin que se le de el permiso.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class governance {

    /** @var string Publico del area: estudiantes. */
    const STUDENTS = 'students';

    /** @var string Publico del area: docentes del curso. */
    const TEACHERS = 'teachers';

    /** @var string Publico del area: equipo del motor y direccion. */
    const ENGINE = 'engine';

    /**
     * @var array Areas de gobierno. cap: el permiso de Moodle; audience: a quien esta dirigida; level: donde se revisa
     *     (curso/actividad o sitio); doanything: si el administrador del sitio la tiene por serlo; core: permiso de
     *     Moodle (no se cambia desde la gobernanza).
     */
    const AREAS = [
        'presentar' => ['cap' => 'mod/saberpro:attempt', 'audience' => self::STUDENTS, 'level' => CONTEXT_MODULE,
            'doanything' => false, 'icon' => 'pen-line'],
        'seguimiento' => ['cap' => 'mod/saberpro:viewreports', 'audience' => self::TEACHERS, 'level' => CONTEXT_MODULE,
            'icon' => 'chart-column'],
        'reporteglobal' => ['cap' => 'mod/saberpro:viewglobalreport', 'audience' => self::ENGINE, 'level' => CONTEXT_SYSTEM,
            'icon' => 'earth'],
        'contenido' => ['cap' => 'local/saberpro_rag:managecontent', 'audience' => self::ENGINE, 'level' => CONTEXT_SYSTEM,
            'icon' => 'files'],
        'agentes' => ['cap' => 'local/saberpro_rag:manageagents', 'audience' => self::ENGINE, 'level' => CONTEXT_SYSTEM,
            'icon' => 'bot'],
        'marco' => ['cap' => 'local/saberpro_rag:managemarco', 'audience' => self::ENGINE, 'level' => CONTEXT_SYSTEM,
            'icon' => 'network'],
        'banco' => ['cap' => 'local/saberpro_rag:managebank', 'audience' => self::ENGINE, 'level' => CONTEXT_SYSTEM,
            'icon' => 'database'],
        'gobernanza' => ['cap' => 'local/saberpro_rag:managegovernance', 'audience' => self::ENGINE,
            'level' => CONTEXT_SYSTEM, 'icon' => 'shield-check'],
        'ajustes' => ['cap' => 'moodle/site:config', 'audience' => self::ENGINE, 'level' => CONTEXT_SYSTEM, 'core' => true,
            'icon' => 'settings'],
    ];

    /** @var array Funcion => areas que la abren (basta una). */
    const FUNCTIONS = [
        'simulador.inicio' => ['presentar'],
        'simulador.examen' => ['presentar'],
        'simulador.competencia' => ['presentar'],
        'simulador.servicios' => ['presentar'],
        'curso.tablero' => ['seguimiento'],
        'curso.reporte' => ['seguimiento'],
        'curso.competencia' => ['seguimiento'],
        'curso.estudiante' => ['seguimiento'],
        'sitio.reporte' => ['reporteglobal'],
        'motor.panel' => ['contenido', 'agentes', 'marco', 'banco', 'gobernanza'],
        'motor.documentos' => ['contenido'],
        'motor.agentes' => ['agentes'],
        'motor.marco' => ['marco'],
        'motor.distractores' => ['marco'],
        'motor.banco' => ['banco'],
        'motor.banco_vista' => ['banco'],
        'motor.gobernanza' => ['gobernanza'],
        'motor.ajustes' => ['ajustes'],
        'motor.paquete' => ['ajustes'],
    ];

    /** @var string[] Funciones en las que cada consulta queda registrada (se ven datos de otras personas). */
    const AUDITREAD = ['curso.estudiante', 'sitio.reporte'];

    /** @var string[] Parametros que nunca se guardan en el registro. */
    const SKIPPARAMS = ['sesskey', '_qf__', 'submitbutton', 'cancel'];

    /**
     * @param string $key Clave del area.
     * @return array|null El area, o null si no existe o su permiso no esta instalado (mod_saberpro sin actualizar).
     */
    public static function area(string $key): ?array {
        $area = self::AREAS[$key] ?? null;
        if (!$area || !get_capability_info($area['cap'])) {
            return null;
        }
        return $area + ['key' => $key, 'doanything' => true, 'core' => false];
    }

    /**
     * @param string $function Clave de FUNCTIONS.
     * @return array Areas instaladas que abren la funcion.
     */
    public static function areas_of(string $function): array {
        if (!isset(self::FUNCTIONS[$function])) {
            throw new \coding_exception('Funcion sin registrar en la gobernanza: ' . $function);
        }
        return array_values(array_filter(array_map([self::class, 'area'], self::FUNCTIONS[$function])));
    }

    /**
     * Si el usuario puede usar la funcion (para menus y bifurcaciones; no registra nada).
     *
     * @param string $function
     * @param \context $context Contexto de la actividad o del sitio (las areas de sitio siempre se miran en el sitio).
     * @param int|null $userid
     * @return bool
     */
    public static function can(string $function, \context $context, ?int $userid = null): bool {
        foreach (self::areas_of($function) as $area) {
            $ctx = $area['level'] === CONTEXT_SYSTEM ? \context_system::instance() : $context;
            if (has_capability($area['cap'], $ctx, $userid, $area['doanything'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Guardia de una funcion: deja pasar o corta con el error de permisos de Moodle. Registra los accesos negados, las
     * acciones de gestion y las consultas de datos de otras personas. Llamar despues de require_login().
     *
     * @param string $function
     * @param \context $context
     * @param array $detail Datos extra para el registro (ej. a que estudiante se consulto).
     */
    public static function guard(string $function, \context $context, array $detail = []): void {
        $areas = self::areas_of($function);
        if (!self::can($function, $context)) {
            self::log($function, $context, 'denied', $detail);
            $first = $areas[0] ?? null;
            throw new \required_capability_exception($first && $first['level'] === CONTEXT_SYSTEM
                ? \context_system::instance() : $context, $first['cap'] ?? 'moodle/site:config', 'nopermissions', '');
        }
        $student = $areas && $areas[0]['audience'] === self::STUDENTS;
        if (in_array($function, self::AUDITREAD, true) || (!$student && self::is_action())) {
            self::log($function, $context, 'allowed', $detail);
        }
    }

    /**
     * @return bool Si la peticion cambia algo (formulario enviado o enlace de accion con sesskey).
     */
    public static function is_action(): bool {
        return !empty($_POST) || isset($_GET['sesskey']);
    }

    /**
     * Guarda una fila en el registro. Nunca rompe la pagina: si la tabla aun no existe (sitio sin actualizar) no hace
     * nada.
     *
     * @param string $function
     * @param \context $context
     * @param string $outcome allowed | denied
     * @param array $detail
     */
    public static function log(string $function, \context $context, string $outcome, array $detail = []): void {
        global $DB, $USER, $SCRIPT;
        try {
            $areas = self::FUNCTIONS[$function] ?? [];
            $DB->insert_record('local_saberpro_rag_audit', (object) [
                'userid' => (int) ($USER->id ?? 0),
                'realuserid' => \core\session\manager::is_loggedinas() ? (int) \core\session\manager::get_realuser()->id : 0,
                'func' => \core_text::substr($function, 0, 40),
                'area' => \core_text::substr(implode(',', $areas), 0, 100),
                'outcome' => $outcome === 'denied' ? 'denied' : 'allowed',
                'contextid' => $context->id,
                'script' => \core_text::substr((string) ($SCRIPT ?? ''), 0, 255),
                'detail' => json_encode(['params' => self::request_params()] + $detail, JSON_UNESCAPED_UNICODE),
                'ip' => \core_text::substr((string) getremoteaddr(), 0, 45),
                'timecreated' => time(),
            ]);
        } catch (\dml_exception $e) {
            // Sin tabla (o sin base) no se registra; el permiso ya se reviso igual.
            debugging('Registro de gobernanza no disponible: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Parametros cortos de la peticion (identificadores y acciones): sin sesskey ni textos largos.
     *
     * @return array
     */
    protected static function request_params(): array {
        $out = [];
        foreach ($_GET + $_POST as $key => $value) {
            if (count($out) >= 10) {
                break;
            }
            if (!is_scalar($value) || in_array($key, self::SKIPPARAMS, true) || strpos((string) $key, 'mform_') === 0) {
                continue;
            }
            $value = (string) $value;
            if ($value === '' || \core_text::strlen($value) > 60) {
                continue;
            }
            $out[clean_param((string) $key, PARAM_ALPHANUMEXT)] = clean_param($value, PARAM_TEXT);
        }
        return $out;
    }

    /**
     * Entradas del registro (las mas recientes primero).
     *
     * @param array $filters outcome (allowed|denied), area, userid, since (timestamp).
     * @param int $page
     * @param int $perpage
     * @return array [filas, total]
     */
    public static function entries(array $filters, int $page = 0, int $perpage = 50): array {
        global $DB;
        $where = ['1 = 1'];
        $params = [];
        if (!empty($filters['outcome'])) {
            $where[] = 'a.outcome = :outcome';
            $params['outcome'] = $filters['outcome'];
        }
        if (!empty($filters['area'])) {
            $where[] = $DB->sql_like('a.area', ':area');
            $params['area'] = '%' . $DB->sql_like_escape($filters['area']) . '%';
        }
        if (!empty($filters['userid'])) {
            $where[] = 'a.userid = :userid';
            $params['userid'] = (int) $filters['userid'];
        }
        if (!empty($filters['since'])) {
            $where[] = 'a.timecreated >= :since';
            $params['since'] = (int) $filters['since'];
        }
        $sqlwhere = implode(' AND ', $where);
        $total = $DB->count_records_sql("SELECT COUNT(1) FROM {local_saberpro_rag_audit} a WHERE $sqlwhere", $params);
        $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_records_sql("SELECT a.*, $fields
                                        FROM {local_saberpro_rag_audit} a
                                   LEFT JOIN {user} u ON u.id = a.userid
                                       WHERE $sqlwhere
                                    ORDER BY a.timecreated DESC, a.id DESC", $params, $page * $perpage, $perpage);
        return [array_values($rows), $total];
    }

    /**
     * Borra lo que paso el tiempo de retencion (ajuste auditretention, en dias; 0 = no borrar).
     *
     * @return int Filas borradas.
     */
    public static function purge_old(): int {
        global $DB;
        $days = (int) get_config('local_saberpro_rag', 'auditretention');
        if ($days <= 0) {
            return 0;
        }
        $limit = time() - $days * DAYSECS;
        $count = $DB->count_records_select('local_saberpro_rag_audit', 'timecreated < ?', [$limit]);
        $DB->delete_records_select('local_saberpro_rag_audit', 'timecreated < ?', [$limit]);
        return $count;
    }
}
