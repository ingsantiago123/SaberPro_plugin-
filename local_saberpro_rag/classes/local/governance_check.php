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
 * Verificador de la gobernanza: el mapa de quien tiene cada area, los riesgos de configuracion y la cobertura del
 * codigo (que cada pantalla del simulador pase por governance::guard()).
 *
 * Riesgos que detecta:
 * - Un rol de estudiante o publico (invitado, usuario autenticado, portada) con un permiso de gestion, en el sitio o
 *   en cualquier curso/actividad. Es el error que deja a un estudiante entrar al motor o a los reportes.
 * - Un rol con el area de estudiante y ademas una de gestion: sus intentos se mezclan con los de los estudiantes.
 * - Una pantalla o servicio del simulador que no pasa por la gobernanza (pagina nueva sin registrar).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class governance_check {

    /** @var string[] Arquetipos de rol que cuentan como estudiante o publico. */
    const STUDENT_ARCHETYPES = ['student', 'guest', 'user', 'frontpage'];

    /**
     * @var array Pantallas y servicios => funciones que deben revisar. Un archivo nuevo en las carpetas del simulador que
     *     no este aqui ni en IGNORED sale como riesgo.
     */
    const ENTRYPOINTS = [
        'local/saberpro_rag/index.php' => ['motor.panel'],
        'local/saberpro_rag/manage_assets.php' => ['motor.documentos'],
        'local/saberpro_rag/upload_asset.php' => ['motor.documentos'],
        'local/saberpro_rag/manage_agents.php' => ['motor.agentes'],
        'local/saberpro_rag/manage_marco.php' => ['motor.marco'],
        'local/saberpro_rag/manage_distractor_tipos.php' => ['motor.distractores'],
        'local/saberpro_rag/manage_bank.php' => ['motor.banco'],
        'local/saberpro_rag/import_bank.php' => ['motor.banco'],
        'local/saberpro_rag/governance.php' => ['motor.gobernanza'],
        'local/saberpro_rag/instalar_paquete.php' => ['motor.paquete'],
        'mod/saberpro/view.php' => ['simulador.inicio', 'curso.tablero'],
        'mod/saberpro/attempt.php' => ['simulador.examen'],
        'mod/saberpro/competency.php' => ['simulador.competencia', 'curso.competencia'],
        'mod/saberpro/report.php' => ['curso.reporte'],
        'mod/saberpro/report_student.php' => ['curso.estudiante'],
        'mod/saberpro/global_report.php' => ['sitio.reporte'],
        'mod/saberpro/bank_preview.php' => ['motor.banco_vista'],
        'mod/saberpro/classes/external/*.php' => ['simulador.servicios'],
    ];

    /** @var array Archivos que no son pantallas del simulador (=> por que). */
    const IGNORED = [
        'version.php' => 'plugin', 'lib.php' => 'plugin', 'settings.php' => 'plugin', 'mod_form.php' => 'plugin',
        'mod/saberpro/index.php' => 'courseindex',
    ];

    /**
     * @param \stdClass $role
     * @return bool Si el rol es de estudiante o publico (no debe tener permisos de gestion).
     */
    public static function is_student_role(\stdClass $role): bool {
        global $CFG;
        $public = array_filter([(int) ($CFG->defaultuserroleid ?? 0), (int) ($CFG->guestroleid ?? 0),
            (int) ($CFG->notloggedinroleid ?? 0), (int) ($CFG->defaultfrontpageroleid ?? 0)]);
        return in_array((string) $role->archetype, self::STUDENT_ARCHETYPES, true) || in_array((int) $role->id, $public, true);
    }

    /**
     * @return array Roles del sitio con su nombre y si son de estudiante.
     */
    public static function roles(): array {
        $out = [];
        foreach (role_fix_names(get_all_roles(), \context_system::instance(), ROLENAME_ORIGINAL) as $role) {
            $role->isstudent = self::is_student_role($role);
            $out[(int) $role->id] = $role;
        }
        return $out;
    }

    /**
     * @return \stdClass[] Filas de role_capabilities que PERMITEN alguna area, en cualquier contexto.
     */
    protected static function grants(): array {
        global $DB;
        $caps = array_values(array_unique(array_map(static fn($a) => $a['cap'],
            array_filter(array_map([governance::class, 'area'], array_keys(governance::AREAS))))));
        if (!$caps) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($caps, SQL_PARAMS_NAMED);
        $params['allow'] = CAP_ALLOW;
        return array_values($DB->get_records_sql("SELECT rc.id, rc.roleid, rc.capability, rc.contextid
                                                    FROM {role_capabilities} rc
                                                   WHERE rc.capability $in AND rc.permission = :allow", $params));
    }

    /**
     * Mapa de areas: que permiso es, a quien va, que funciones abre y que roles la tienen (en la definicion del rol).
     *
     * @return array
     */
    public static function matrix(): array {
        $roles = self::roles();
        $sys = \context_system::instance()->id;
        $bycap = [];
        foreach (self::grants() as $g) {
            if ((int) $g->contextid === (int) $sys && isset($roles[(int) $g->roleid])) {
                $bycap[$g->capability][(int) $g->roleid] = $roles[(int) $g->roleid];
            }
        }
        $out = [];
        foreach (array_keys(governance::AREAS) as $key) {
            $area = governance::area($key);
            if (!$area) {
                continue;
            }
            $functions = [];
            foreach (governance::FUNCTIONS as $fn => $areas) {
                if (in_array($key, $areas, true)) {
                    $functions[] = $fn;
                }
            }
            $people = null;
            if ($area['level'] === CONTEXT_SYSTEM && !$area['core']) {
                $people = array_values(get_users_by_capability(\context_system::instance(), $area['cap'],
                    'u.id, ' . implode(', ', array_map(static fn($f) => 'u.' . $f, \core_user\fields::get_name_fields())),
                    'u.lastname, u.firstname', 0, 50));
            }
            $out[] = $area + [
                'functions' => $functions,
                'roles' => array_values($bycap[$area['cap']] ?? []),
                'people' => $people,
            ];
        }
        return $out;
    }

    /**
     * Riesgos de configuracion y de codigo.
     *
     * @return array Lista de ['severity' => high|medium|info, 'kind' => ..., 'area', 'role', 'context', 'fix' => ...]
     */
    public static function risks(): array {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $roles = self::roles();
        $sys = \context_system::instance();
        $risks = [];
        $byrole = [];

        foreach (self::grants() as $g) {
            $role = $roles[(int) $g->roleid] ?? null;
            $areakey = self::area_key($g->capability);
            if (!$role || $areakey === null) {
                continue;
            }
            $area = governance::area($areakey);
            if ((int) $g->contextid === (int) $sys->id) {
                $byrole[(int) $role->id][] = $areakey;
            }
            if ($role->isstudent && $area['audience'] !== governance::STUDENTS) {
                $context = \context::instance_by_id((int) $g->contextid, IGNORE_MISSING);
                $risks[] = [
                    'severity' => 'high', 'kind' => 'studentstaff', 'area' => $areakey, 'roleid' => (int) $role->id,
                    'rolename' => $role->localname, 'contextid' => (int) $g->contextid,
                    'contextname' => $context ? $context->get_context_name(false, true) : '?',
                    'fixable' => !$area['core'],
                ];
            }
        }

        foreach ($byrole as $roleid => $keys) {
            $staff = array_values(array_filter($keys, static fn($k) => governance::area($k)['audience'] !== governance::STUDENTS));
            if (in_array('presentar', $keys, true) && $staff && !$roles[$roleid]->isstudent) {
                $risks[] = [
                    'severity' => 'medium', 'kind' => 'mixed', 'area' => 'presentar', 'roleid' => $roleid,
                    'rolename' => $roles[$roleid]->localname, 'contextid' => (int) $sys->id,
                    'contextname' => $sys->get_context_name(false, true), 'others' => $staff, 'fixable' => true,
                ];
            }
        }

        foreach (self::coverage() as $row) {
            if (!$row['ok']) {
                $risks[] = ['severity' => 'high', 'kind' => $row['registered'] ? 'unguarded' : 'unregistered',
                    'file' => $row['file'], 'fixable' => false];
            }
        }

        $order = ['high' => 0, 'medium' => 1, 'info' => 2];
        usort($risks, static fn($a, $b) => $order[$a['severity']] <=> $order[$b['severity']]);
        return $cache = $risks;
    }

    /**
     * @param string $cap
     * @return string|null Clave del area de ese permiso.
     */
    public static function area_key(string $cap): ?string {
        foreach (governance::AREAS as $key => $area) {
            if ($area['cap'] === $cap) {
                return $key;
            }
        }
        return null;
    }

    /**
     * Cobertura del codigo: cada pantalla y servicio del simulador debe llamar a governance::guard() (o ::can()) con
     * sus funciones; un archivo que no esta registrado tambien cuenta como hueco.
     *
     * @return array Filas file, functions, registered, ok.
     */
    public static function coverage(): array {
        global $CFG;
        $files = [];
        foreach (['local/saberpro_rag/*.php', 'mod/saberpro/*.php', 'mod/saberpro/classes/external/*.php'] as $pattern) {
            foreach (glob($CFG->dirroot . '/' . $pattern) ?: [] as $path) {
                $files[] = substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $CFG->dirroot)) + 1);
            }
        }
        $out = [];
        foreach ($files as $file) {
            if (isset(self::IGNORED[basename($file)]) || isset(self::IGNORED[$file])) {
                continue;
            }
            $functions = self::ENTRYPOINTS[$file]
                ?? (strpos($file, 'mod/saberpro/classes/external/') === 0 ? self::ENTRYPOINTS['mod/saberpro/classes/external/*.php'] : null);
            $source = (string) @file_get_contents($CFG->dirroot . '/' . $file);
            if (strpos($source, "define('CLI_SCRIPT', true)") !== false) {
                continue;
            }
            $ok = $functions !== null;
            foreach ($functions ?? [] as $fn) {
                if (!preg_match("/governance::(guard|can)\\(\\s*'" . preg_quote($fn, '/') . "'/", $source)) {
                    $ok = false;
                }
            }
            $out[] = ['file' => $file, 'functions' => $functions ?? [], 'registered' => $functions !== null, 'ok' => $ok];
        }
        return $out;
    }

    /**
     * @return bool Si el usuario puede cambiar permisos de roles desde la gobernanza (ademas del area gobernanza).
     */
    public static function can_change(): bool {
        return has_capability('moodle/role:manage', \context_system::instance());
    }

    /**
     * Da un area a un rol (en la definicion del rol, nivel sitio). Nunca un area de gestion a un rol de estudiante.
     *
     * @param string $areakey
     * @param int $roleid
     */
    public static function grant(string $areakey, int $roleid): void {
        $area = governance::area($areakey);
        $roles = self::roles();
        if (!$area || $area['core'] || !isset($roles[$roleid])) {
            throw new \moodle_exception('invalidparameter', 'debug');
        }
        if ($roles[$roleid]->isstudent && $area['audience'] !== governance::STUDENTS) {
            throw new \moodle_exception('gov_err_studentstaff', 'local_saberpro_rag');
        }
        // assign_capability() ya dispara el evento capability_assigned y limpia la cache de permisos.
        assign_capability($area['cap'], CAP_ALLOW, $roleid, \context_system::instance()->id, true);
    }

    /**
     * Quita un area a un rol en un contexto (por defecto la definicion del rol).
     *
     * @param string $areakey
     * @param int $roleid
     * @param int|null $contextid
     */
    public static function revoke(string $areakey, int $roleid, ?int $contextid = null): void {
        $area = governance::area($areakey);
        $roles = self::roles();
        if (!$area || $area['core'] || !isset($roles[$roleid])) {
            throw new \moodle_exception('invalidparameter', 'debug');
        }
        $context = $contextid ? \context::instance_by_id($contextid) : \context_system::instance();
        unassign_capability($area['cap'], $roleid, $context->id);
    }
}
