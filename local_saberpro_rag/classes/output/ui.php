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

namespace local_saberpro_rag\output;

use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\governance_check;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\local\plus;
use local_saberpro_rag\local\preview;
use moodle_url;

/**
 * Piezas comunes del panel de administracion: encabezado con pestañas,
 * botones de accion, pagina de formulario. Cada pantalla arma su propio
 * contexto y lo pinta con una plantilla de templates/, pero el "marco"
 * (encabezado + pestañas + a donde lleva cada una) sale siempre de aqui
 * para que las 5 secciones se sientan como una sola aplicacion.
 *
 * Las pestañas siguen el orden real de configuracion (marco -> distractores
 * -> agente -> documentos) y solo aparecen las que la persona puede abrir:
 * managecontent/manageagents/managemarco pueden estar delegadas a grupos
 * distintos (ver db/access.php).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ui {

    /** @var string[] Icono lucide de cada seccion del panel (diseno INCConnection Plus). */
    const PLUS_ICONS = [
        'dashboard' => 'layout-dashboard',
        'marco' => 'network',
        'distractors' => 'puzzle',
        'agents' => 'bot',
        'documents' => 'files',
        'bank' => 'database',
        'results' => 'chart-column',
        'governance' => 'shield-check',
        'settings' => 'settings',
    ];

    /**
     * Configuracion comun de $PAGE para todas las pantallas del panel.
     *
     * @param moodle_url $url
     * @param string $title Titulo de la seccion (va a la pestaña del navegador).
     */
    public static function setup_page(moodle_url $url, string $title): void {
        global $PAGE;

        $pluginname = get_string('pluginname', 'local_saberpro_rag');
        $PAGE->set_url($url);
        $PAGE->set_title($title === $pluginname ? $pluginname : $title . ' | ' . $pluginname);
        // El tema imprime este heading como h1 encima del contenido: queda el
        // nombre del motor fijo y cada pantalla pone su propio titulo (h2).
        $PAGE->set_heading($pluginname);
        $PAGE->add_body_class('local-saberpro-rag-admin');
        $PAGE->requires->js_call_amd('local_saberpro_rag/admin', 'init');
        // Diseno INCConnection Plus: sin el marco del tema (el panel va dentro del shell, ver render()).
        plus::setup_page($PAGE);
    }

    /**
     * Contexto del encabezado (partial page_header).
     *
     * @param string $active dashboard | marco | distractors | agents | documents
     * @param string $title
     * @param string $subtitle
     * @param array $actions Lista de self::action().
     * @param string $eyebrow Texto pequeño sobre el titulo; por defecto, el paso del flujo.
     * @return array
     */
    public static function header(string $active, string $title, string $subtitle = '', array $actions = [],
            string $eyebrow = ''): array {
        $context = \context_system::instance();
        $competencies = overview::competencies();

        $any = static fn(callable $test): bool => (bool) array_filter($competencies, $test);
        $inmarco = static fn(\stdClass $c): bool => $c->afirmaciones > 0;

        $connections = overview::connections();
        // Punto de aviso en Gobernanza: algun riesgo alto (solo si la persona puede verla; el chequeo lee permisos y codigo).
        $governancealert = governance::can('motor.gobernanza', $context)
            && (bool) array_filter(governance_check::risks(), static fn(array $r): bool => $r['severity'] === 'high');
        $sections = [
            'dashboard' => [
                'url' => new moodle_url('/local/saberpro_rag/index.php'),
                'func' => 'motor.panel',
                'alert' => false,
            ],
            'marco' => [
                'url' => new moodle_url('/local/saberpro_rag/manage_marco.php'),
                'func' => 'motor.marco',
                'alert' => $any(static fn($c) => $inmarco($c) && $c->evidencias === 0),
            ],
            'distractors' => [
                'url' => new moodle_url('/local/saberpro_rag/manage_distractor_tipos.php'),
                'func' => 'motor.distractores',
                'alert' => $any(static fn($c) => $inmarco($c) && $c->distractores === 0)
                    || overview::orphan_distractor_count() > 0,
            ],
            'agents' => [
                'url' => new moodle_url('/local/saberpro_rag/manage_agents.php'),
                'func' => 'motor.agentes',
                'alert' => $any(static fn($c) => $inmarco($c) && !$c->agentready),
            ],
            'documents' => [
                'url' => new moodle_url('/local/saberpro_rag/manage_assets.php'),
                'func' => 'motor.documentos',
                'alert' => $any(static fn($c) => $c->docserror > 0),
            ],
            'bank' => [
                'url' => new moodle_url('/local/saberpro_rag/manage_bank.php'),
                'func' => 'motor.banco',
                'alert' => false,
            ],
            // Reporte global de resultados: vive en mod_saberpro (es quien tiene los intentos).
            'results' => [
                'url' => new moodle_url('/mod/saberpro/global_report.php'),
                'func' => 'sitio.reporte',
                'alert' => false,
            ],
            // Quien puede hacer que, riesgos y registro de auditoria (local\governance).
            'governance' => [
                'url' => new moodle_url('/local/saberpro_rag/governance.php'),
                'func' => 'motor.gobernanza',
                'alert' => $governancealert,
            ],
            'settings' => [
                'url' => new moodle_url('/admin/settings.php', ['section' => 'local_saberpro_rag']),
                'func' => 'motor.ajustes',
                'alert' => !$connections->gemini || !$connections->supabase,
            ],
        ];

        $tabs = [];
        foreach ($sections as $key => $section) {
            // Cada pestana es una funcion de la gobernanza (un permiso de otro plugin que aun no existe no la muestra).
            if (!governance::can($section['func'], $context)) {
                continue;
            }
            $tabs[] = [
                'key' => $key,
                'url' => $section['url']->out(false),
                'label' => get_string('nav_' . $key, 'local_saberpro_rag'),
                'icon' => self::section_icon($key),
                'active' => $key === $active,
                'alert' => $section['alert'],
            ];
        }

        if ($eyebrow === '') {
            $eyebrow = get_string('eyebrow_' . $active, 'local_saberpro_rag');
        }

        return [
            'eyebrow' => $eyebrow,
            'title' => $title,
            'subtitle' => $subtitle,
            'actions' => $actions,
            'hasactions' => !empty($actions),
            'tabs' => $tabs,
            'hastabs' => count($tabs) > 1,
            'isdashboard' => $active === 'dashboard',
        ];
    }

    /**
     * Shell del panel con el diseno INCConnection Plus: las secciones del panel en el menu lateral (con el punto de
     * aviso como insignia) y los enlaces de administracion abajo.
     *
     * @param string $active Seccion activa (dashboard, marco, distractors, agents, documents, bank, results, governance,
     *     settings).
     * @param string $title Titulo de la pantalla (barra superior).
     * @return array
     */
    public static function plus_shell(string $active, string $title = ''): array {
        $icons = [
            'dashboard' => 'layout-dashboard',
            'marco' => 'network',
            'distractors' => 'puzzle',
            'agents' => 'bot',
            'documents' => 'files',
            'bank' => 'database',
            'results' => 'chart-column',
            'governance' => 'shield-check',
            'settings' => 'settings',
        ];
        $engine = [];
        $reports = [];
        $system = [];
        foreach (self::header($active, $title)['tabs'] as $tab) {
            $item = plus::item($tab['label'], $tab['url'], $icons[$tab['key']] ?? 'circle-dot', $tab['key'] === $active,
                $tab['alert'] ? '!' : '');
            if ($tab['key'] === 'results') {
                $reports[] = $item;
            } else if ($tab['key'] === 'settings' || $tab['key'] === 'governance') {
                $system[] = $item;
            } else {
                $engine[] = $item;
            }
        }
        $groups = [
            ['label' => get_string('plus_group_engine', 'local_saberpro_rag'), 'items' => $engine],
            ['label' => get_string('plus_group_reports', 'local_saberpro_rag'), 'items' => $reports],
        ];
        if ($system) {
            $groups[] = ['label' => get_string('plus_group_system', 'local_saberpro_rag'), 'items' => $system];
        }
        $footer = [];
        if (has_capability('moodle/site:config', \context_system::instance())) {
            $footer[] = plus::item(get_string('administrationsite'), new moodle_url('/admin/search.php'), 'shield');
        }
        return plus::shell($groups, [
            'subtitle' => get_string('pluginname', 'local_saberpro_rag'),
            'homeurl' => (new moodle_url('/local/saberpro_rag/index.php'))->out(false),
            'footer' => $footer,
            'title' => $title,
            'cta' => governance::can('motor.documentos', \context_system::instance())
                ? ['label' => get_string('plus_cta_upload', 'local_saberpro_rag'),
                    'href' => (new moodle_url('/local/saberpro_rag/upload_asset.php'))->out(false)] : null,
        ]);
    }

    /**
     * @param string $key Seccion del panel.
     * @return string Nombre del icono (lib.php).
     */
    public static function section_icon(string $key): string {
        return [
            'dashboard' => 'dashboard',
            'marco' => 'marco',
            'distractors' => 'distractor',
            'agents' => 'agent',
            'documents' => 'documents',
            'bank' => 'bank',
            'results' => 'results',
            'governance' => 'governance',
            'settings' => 'settings',
        ][$key] ?? 'info';
    }

    /**
     * Boton de accion del encabezado.
     *
     * @param moodle_url $url
     * @param string $label
     * @param string $icon
     * @param bool $primary Primario (blanco sobre el degradado) o secundario (translucido).
     * @return array
     */
    public static function action(moodle_url $url, string $label, string $icon, bool $primary = true): array {
        return [
            'url' => $url->out(false),
            'label' => $label,
            'icon' => $icon,
            'primary' => $primary,
        ];
    }

    /**
     * Pinta una pantalla completa (encabezado de Moodle + plantilla + pie).
     *
     * @param string $template Nombre dentro de local_saberpro_rag/templates.
     * @param array $context
     */
    public static function render(string $template, array $context): void {
        global $OUTPUT;

        // Diseno INCConnection Plus: plantilla plus_* dentro del shell de la plataforma; las pestanas pasan al menu
        // lateral (la seccion activa sale del encabezado de la pantalla).
        if (plus::enabled()) {
            $active = 'dashboard';
            foreach ($context['header']['tabs'] ?? [] as $tab) {
                if (!empty($tab['active'])) {
                    $active = $tab['key'];
                }
            }
            $context = plus::lucidify($context);
            if (isset($context['header'])) {
                $context['header']['sectionicon'] = self::PLUS_ICONS[$active] ?? 'layout-dashboard';
            }
            plus::render_page($OUTPUT->render_from_template('local_saberpro_rag/plus_' . $template, $context),
                self::plus_shell($active, $context['header']['title'] ?? ''));
            return;
        }

        echo $OUTPUT->header();
        // Con el modo preview encendido la pantalla sale con la raiz del CSS minimo; apagado, el HTML no cambia.
        echo preview::apply($OUTPUT->render_from_template('local_saberpro_rag/' . $template, $context));
        echo $OUTPUT->footer();
    }

    /**
     * Vista enfocada de un formulario: el formulario solo, en una tarjeta,
     * con una columna de ayuda al lado - en vez de tenerlo siempre pegado
     * debajo del listado, donde se confundia "estoy viendo" con "estoy
     * editando".
     *
     * @param string $active Seccion activa en las pestañas.
     * @param string $title Titulo del encabezado (ej. "Editar agente").
     * @param string $subtitle
     * @param moodle_url $backurl
     * @param string $formhtml Salida de moodleform::render().
     * @param array $help Lista de self::help() para la columna lateral.
     * @param string $notice Aviso opcional sobre el formulario (HTML ya limpio).
     * @param string $aside HTML ya renderizado que va en la columna lateral ANTES de la ayuda (ej. la vista previa
     *              del esqueleto de un agente).
     */
    public static function form_page(string $active, string $title, string $subtitle, moodle_url $backurl,
            string $formhtml, array $help, string $notice = '', string $aside = ''): void {
        $header = self::header($active, $title, $subtitle, [
            self::action($backurl, get_string('backtolist', 'local_saberpro_rag'), 'arrowleft', false),
        ]);
        self::render('form_page', [
            'header' => $header,
            'form' => $formhtml,
            'help' => $help,
            'hashelp' => !empty($help) || $aside !== '',
            'aside' => $aside,
            'notice' => $notice,
        ]);
    }

    /**
     * Grupo de ayuda de la columna lateral de form_page. Cada item es
     * [icono, prefijo de cadena]: se leen <prefijo>_title y <prefijo>_text.
     *
     * @param string $titlekey
     * @param array $items
     * @param bool $numbered Pasos numerados (1, 2, 3...) en vez de iconos.
     * @return array
     */
    public static function help(string $titlekey, array $items, bool $numbered = false): array {
        $out = [];
        foreach (array_values($items) as $i => [$icon, $key]) {
            $out[] = [
                'num' => $numbered ? $i + 1 : null,
                'icon' => $icon,
                'title' => get_string($key . '_title', 'local_saberpro_rag'),
                'text' => get_string($key . '_text', 'local_saberpro_rag'),
            ];
        }
        return ['title' => get_string($titlekey, 'local_saberpro_rag'), 'items' => $out];
    }

    /**
     * Contexto del partial help_panel ("Que es / Para que sirve / Como se
     * edita") de un catalogo.
     *
     * @param string $prefix marco | distractor (lee <prefix>explain_que, _paraque, _como y <prefix>helpsummary).
     * @param bool $open
     * @param string $seealso HTML opcional al pie (enlace al catalogo hermano).
     * @return array
     */
    public static function help_panel(string $prefix, bool $open, string $seealso = ''): array {
        $items = [];
        foreach (['que' => 'info', 'paraque' => 'target', 'como' => 'edit'] as $part => $icon) {
            $items[] = [
                'icon' => $icon,
                'label' => get_string('help_' . $part, 'local_saberpro_rag'),
                'text' => get_string($prefix . 'explain_' . $part, 'local_saberpro_rag'),
            ];
        }
        return [
            'summary' => get_string($prefix . 'helpsummary', 'local_saberpro_rag'),
            'open' => $open,
            'items' => $items,
            'seealso' => $seealso,
        ];
    }

    /**
     * Fecha corta legible ("25 de septiembre de 2026").
     *
     * @param int $time
     * @return string
     */
    public static function date(int $time): string {
        return $time ? userdate($time, get_string('strftimedate', 'langconfig')) : '';
    }

    /**
     * Recorta un texto largo para vistas previas, sin cortar palabras a la mitad.
     *
     * @param string $text
     * @param int $length
     * @return string
     */
    public static function excerpt(string $text, int $length = 220): string {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        return shorten_text($text, $length, false, '...');
    }
}
