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

use moodle_page;
use moodle_url;

/**
 * Diseno INCConnection Plus: las pantallas del simulador y del motor como una seccion mas de plus.incconnection.edu.co.
 *
 * Con el ajuste local_saberpro_rag/plusmode encendido cada pantalla conserva el encabezado y el pie del tema (Snap con
 * la marca de INCCA) y, entre los dos y a todo el ancho, se pinta dentro del shell del sistema de diseno: menu lateral
 * con el perfil, fondo con constelacion y esferas de luz, y plantillas propias (plus_*.mustache) con las clases inc-*.
 * Los archivos del sistema (CSS, JS, iconos lucide, fuente Scandia, logo) viven en plus/ y solo se cargan en las
 * paginas que lo usan (ganchos de salida de este archivo). Apagado, nada de esto se ejecuta: las pantallas salen
 * igual que siempre.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plus {

    /** @var bool Si la pagina actual usa el diseno (lo marca setup_page o la portada de un curso con simulacro). */
    protected static $active = false;

    /** @var bool Si la pagina es del shell completo (no la isla en la pagina de un curso). */
    protected static $takeover = false;

    /**
     * @var string Mide el encabezado fijo del tema y deja en el body dos medidas: --spp-head, su alto normal (la franja
     * de migas lo usa para no quedar debajo), y --spp-top, lo que se ve de el en este momento (Snap lo esconde al bajar
     * con headroom y lo vuelve a mostrar al subir): el menu lateral, el fondo y la barra del examen se pegan ahi y no
     * dejan un hueco cuando el encabezado se va. Corre al empezar el shell (sin salto al pintar); FOLLOWSCRIPT la repite.
     */
    const TOPSCRIPT = '(window.sppTop=function(){var v=0,h=0,b=document.body;'
        . 'document.querySelectorAll("#mr-nav,.navbar.fixed-top,#snap-header").forEach(function(n){'
        . 'var s=getComputedStyle(n);if(s.position!=="fixed"&&s.position!=="sticky"){return;}'
        . 'var r=n.getBoundingClientRect(),nat=s.position==="fixed"?n.offsetTop+n.offsetHeight:r.bottom;'
        . 'if(nat>h){h=nat;}var vis=Math.max(0,Math.min(r.bottom,nat));if(vis>v){v=vis;}});'
        . 'if(!h){return;}var t=Math.round(v)+"px",hh=Math.round(h)+"px";'
        . 'if(b.style.getPropertyValue("--spp-top")!==t){b.style.setProperty("--spp-top",t);}'
        . 'if(b.style.getPropertyValue("--spp-head")!==hh){b.style.setProperty("--spp-head",hh);}})();';

    /**
     * @var string Repite TOPSCRIPT al cambiar el tamano, al hacer scroll y, cuadro a cuadro, mientras dura la animacion
     * con la que Snap esconde o muestra el encabezado (cambio de clase headroom--pinned/unpinned en #mr-nav).
     */
    const FOLLOWSCRIPT = '(function(){var raf=0,until=0;function loop(){window.sppTop();'
        . 'if(Date.now()<until){raf=requestAnimationFrame(loop);}else{raf=0;}}'
        . 'function follow(ms){until=Math.max(until,Date.now()+(ms||0));if(!raf){raf=requestAnimationFrame(loop);}}'
        . '["resize","load","scroll"].forEach(function(e){window.addEventListener(e,function(){follow(0);},{passive:true});});'
        . 'var nav=document.getElementById("mr-nav");if(nav){nav.addEventListener("animationend",function(){follow(60);});'
        . 'if(window.MutationObserver){new MutationObserver(function(){follow(700);}).observe(nav,'
        . '{attributes:true,attributeFilter:["class","style"]});}}})();';

    /**
     * @return bool Si el diseno INCConnection Plus esta encendido en el sitio.
     */
    public static function enabled(): bool {
        return !empty(get_config('local_saberpro_rag', 'plusmode'));
    }

    /**
     * Prepara la pagina para el shell (antes de $OUTPUT->header()). La pagina conserva el encabezado y el pie del tema
     * (Snap con la marca de INCCA, la administracion y las notificaciones); el shell ocupa todo el ancho entre los dos.
     *
     * @param moodle_page $page
     * @return bool Si quedo con el diseno (false con el ajuste apagado).
     */
    public static function setup_page(moodle_page $page): bool {
        if (!self::enabled()) {
            return false;
        }
        self::$active = true;
        self::$takeover = true;
        $page->add_body_class('spp-body');
        return true;
    }

    /**
     * Marca la pagina para cargar los archivos del sistema sin cambiar su disposicion (tablero en la pagina del curso).
     */
    public static function mark_active(): void {
        if (self::enabled()) {
            self::$active = true;
        }
    }

    /**
     * @return bool Si la pagina actual usa el diseno.
     */
    public static function active(): bool {
        return self::$active;
    }

    /**
     * Nombre de la plantilla segun el diseno: plus_<nombre> con el ajuste encendido.
     *
     * @param string $component mod_saberpro | local_saberpro_rag
     * @param string $name
     * @return string
     */
    public static function template(string $component, string $name): string {
        return $component . '/' . (self::enabled() ? 'plus_' : '') . $name;
    }

    /**
     * Version de los archivos (para que el navegador no use una copia vieja tras actualizar el plugin).
     *
     * @return string
     */
    protected static function rev(): string {
        $version = get_config('local_saberpro_rag', 'version');
        return $version ? (string) $version : '1';
    }

    /**
     * @param string $path Ruta dentro de plus/.
     * @return string URL absoluta del archivo con su version, servida por plus/asset.php (cache de un ano y gzip aunque
     *     el Apache no tenga mod_expires ni mod_deflate). Con slasharguments apagado se usa ?f=.
     */
    public static function asset(string $path): string {
        global $CFG;
        $rel = self::rev() . '/' . ltrim($path, '/');
        if (empty($CFG->slasharguments)) {
            return (new moodle_url('/local/saberpro_rag/plus/asset.php', ['f' => $rel]))->out(false);
        }
        return $CFG->wwwroot . '/local/saberpro_rag/plus/asset.php/' . $rel;
    }

    /**
     * Gancho: hojas de estilo en el <head>. Tambien activa el diseno en la pagina de un curso con simulacro (el
     * tablero de la portada se pinta despues del encabezado, cuando ya no se pueden agregar hojas).
     *
     * @param \core\hook\output\before_standard_head_html_generation $hook
     */
    public static function head(\core\hook\output\before_standard_head_html_generation $hook): void {
        global $PAGE;
        if (!self::enabled() || during_initial_install()) {
            return;
        }
        if (!self::$active && strpos((string) $PAGE->pagetype, 'course-view-') === 0 && !empty($PAGE->course->id)
                && $PAGE->course->id != SITEID) {
            try {
                self::$active = !empty(get_fast_modinfo($PAGE->course)->get_instances_of('saberpro'));
            } catch (\Throwable $e) {
                self::$active = false;
            }
        }
        if (!self::$active) {
            return;
        }
        // Por page_requirements_manager (y no como HTML del gancho): asi quedan DESPUES de las hojas del tema y, a igual
        // especificidad, gana el sistema de diseno.
        $PAGE->requires->css(new moodle_url(self::asset('css/incplus-ds.min.css')));
        $PAGE->requires->css(new moodle_url(self::asset('css/saberpro-plus.css')));
    }

    /**
     * Gancho: sprite de iconos (una sola vez, al principio del <body>).
     *
     * @param \core\hook\output\before_standard_top_of_body_html_generation $hook
     */
    public static function top_of_body(\core\hook\output\before_standard_top_of_body_html_generation $hook): void {
        if (!self::$active) {
            return;
        }
        // El sprite (87 KB) ya no va dentro del HTML de cada pagina: se guarda en localStorage por version y se inserta
        // de inmediato; la primera vez se baja (con cache de un ano) y los <use href="#inc-i-..."> se resuelven al llegar.
        $hook->add_html('<script>(function(){var v=' . json_encode(self::rev()) . ',u=' . json_encode(self::asset('icons/sprite.svg'))
            . ',k="saberpro-sprite",put=function(t){var d=document.createElement("div");d.hidden=true;'
            . 'd.setAttribute("aria-hidden","true");d.innerHTML=t;document.body.insertBefore(d,document.body.firstChild);};'
            . 'try{var c=localStorage.getItem(k);if(c&&c.indexOf(v+"|")===0){put(c.slice(v.length+1));return;}}catch(e){}'
            . 'fetch(u,{credentials:"omit"}).then(function(r){return r.ok?r.text():"";}).then(function(t){if(!t)return;put(t);'
            . 'try{localStorage.setItem(k,v+"|"+t);}catch(e){}});})();</script>' . "\n");
    }

    /**
     * Gancho: comportamiento del sistema (menu lateral, modales, constelacion), al final de la pagina.
     *
     * @param \core\hook\output\before_footer_html_generation $hook
     */
    public static function footer(\core\hook\output\before_footer_html_generation $hook): void {
        if (!self::$active) {
            return;
        }
        if (self::$takeover) {
            // El menu lateral y el fondo quedan fijos justo debajo del encabezado fijo del tema (su alto cambia con el
            // ancho de la pantalla): --spp-top en el shell.
            $hook->add_html('<script>' . self::TOPSCRIPT . self::FOLLOWSCRIPT . '</script>' . "\n");
        }
        $hook->add_html('<script src="' . s(self::asset('js/inc-constellation.js')) . '"></script>' . "\n"
            . '<script src="' . s(self::asset('js/inc-ui.js')) . '"></script>' . "\n");
    }

    /**
     * Pinta una pantalla completa dentro del shell: encabezado de Moodle (disposicion embedded), menu lateral, barra
     * superior, avisos pendientes de Moodle, el contenido y el fondo animado.
     *
     * @param string $content HTML del contenido (ya renderizado).
     * @param array $shell Contexto de shell() (menu y barra).
     */
    public static function render_page(string $content, array $shell): void {
        global $OUTPUT;
        $shell['content'] = $content;
        $shell['topscript'] = self::TOPSCRIPT;
        $shell['notices'] = self::notifications();
        $shell['hasnotices'] = !empty($shell['notices']);
        echo $OUTPUT->header();
        echo $OUTPUT->render_from_template('local_saberpro_rag/plus_shell', $shell);
        echo $OUTPUT->footer();
    }

    /**
     * Avisos de Moodle que quedaron en la sesion (el "guardado" de un formulario, un error): la disposicion embedded
     * no los imprime, asi que salen dentro del shell con el estilo del sistema.
     *
     * @return array
     */
    protected static function notifications(): array {
        $out = [];
        foreach (\core\notification::fetch() as $n) {
            $type = $n->get_message_type();
            $tone = [
                'success' => 'success',
                'error' => 'error',
                'warning' => 'warning',
            ][$type] ?? 'info';
            $out[] = [
                'tone' => $tone,
                'icon' => ['success' => 'circle-check', 'error' => 'circle-x', 'warning' => 'triangle-alert'][$tone] ?? 'info',
                'message' => $n->get_message(),
            ];
        }
        return $out;
    }

    /**
     * Contexto base del shell. Cada plugin agrega sus grupos de menu.
     *
     * @param array $groups Grupos del menu lateral: [['label' => ..., 'items' => [nav_item...]]].
     * @param array $options subtitle (perfil), homeurl, collapsed, footer (items del pie del menu), brandtitle (nombre
     *     junto al emblema), pct + pctlabel (dominio del estudiante). Un grupo con 'isroute' se pinta como ruta por pasos.
     * @return array
     */
    public static function shell(array $groups, array $options = []): array {
        global $USER, $PAGE;

        $name = trim(fullname($USER));
        $initials = \core_text::strtoupper(\core_text::substr((string) $USER->firstname, 0, 1)
            . \core_text::substr((string) $USER->lastname, 0, 1));
        $picture = '';
        if (!empty($USER->picture)) {
            $up = new \user_picture($USER);
            $up->size = 100;
            $picture = $up->get_url($PAGE)->out(false);
        }

        // Mis cursos, notificaciones, mensajes y cerrar sesion ya estan en el encabezado del tema: el pie del menu solo
        // lleva lo propio del simulador (ajustes de la actividad, motor, administracion).
        $footer = $options['footer'] ?? [];

        return [
            'homeurl' => $options['homeurl'] ?? (new moodle_url('/my/courses.php'))->out(false),
            'user' => [
                'name' => $name,
                'initials' => $initials !== '' ? $initials : '?',
                'picture' => $picture,
                'haspicture' => $picture !== '',
                'subtitle' => $options['subtitle'] ?? '',
                // Anillo alrededor de la foto y barra bajo el perfil (dominio general del estudiante).
                'haspct' => isset($options['pct']),
                'pct' => isset($options['pct']) ? (int) $options['pct'] : 0,
                'pctlabel' => $options['pctlabel'] ?? '',
            ],
            'brand' => [
                'emblem' => self::asset('img/incca-emblem.svg'),
                'title' => $options['brandtitle'] ?? get_string('plus_brand', 'local_saberpro_rag'),
                'sub' => get_string('plus_brand_sub', 'local_saberpro_rag'),
            ],
            'groups' => array_values(array_filter($groups, static fn(array $g): bool => !empty($g['items']))),
            'footeritems' => $footer,
            'hasfooteritems' => !empty($footer),
            'collapsed' => !empty($options['collapsed']),
            // Fondo quieto (sin constelacion ni particulas): en el intento, para no gastar bateria ni CPU durante horas.
            'calm' => !empty($options['calm']),
        ];
    }

    /** @var string[] Iconos del panel (lib.php, FontAwesome) => icono lucide del sistema de diseno. */
    const LUCIDE = [
        'dashboard' => 'layout-dashboard', 'documents' => 'file-text', 'filepdf' => 'file-text', 'upload' => 'cloud-upload',
        'agent' => 'bot', 'marco' => 'network', 'distractor' => 'tag', 'settings' => 'settings', 'plug' => 'plug',
        'key' => 'key-round', 'database' => 'database', 'layers' => 'layers', 'pending' => 'hourglass', 'ok' => 'circle-check',
        'missing' => 'circle-x', 'info' => 'info', 'warning' => 'triangle-alert', 'edit' => 'pencil', 'delete' => 'trash-2',
        'reprocess' => 'refresh-cw', 'pause' => 'pause', 'play' => 'play', 'add' => 'plus', 'search' => 'search',
        'arrowright' => 'arrow-right', 'arrowleft' => 'arrow-left', 'sparkles' => 'sparkles', 'lightbulb' => 'lightbulb',
        'stimulus' => 'book-open', 'selfcontained' => 'puzzle', 'target' => 'target', 'check' => 'check', 'clock' => 'clock',
        'bank' => 'library', 'results' => 'chart-column', 'eye' => 'eye', 'restore' => 'rotate-ccw',
    ];

    /**
     * @param string $name Icono del panel (lib.php).
     * @return string Icono lucide equivalente.
     */
    public static function lucide(string $name): string {
        return self::LUCIDE[$name] ?? (strpos($name, 'file') === 0 || strpos($name, 'doc') === 0 ? 'file-text' : 'circle-dot');
    }

    /**
     * Agrega a un contexto de plantilla, en cualquier nivel, el icono lucide de cada clave "icon" o "typeicon"
     * ("licon", "ltypeicon"), para que las plantillas plus_* usen el sprite del sistema de diseno.
     *
     * @param array $context
     * @return array
     */
    public static function lucidify(array $context): array {
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $context[$key] = self::lucidify($value);
            } else if (is_string($key) && substr($key, -4) === 'icon' && is_string($value)) {
                $context['l' . $key] = self::lucide($value);
            }
        }
        return $context;
    }

    /**
     * Item del menu lateral.
     *
     * @param string $label
     * @param moodle_url|string $url
     * @param string $icon Icono lucide (sin prefijo).
     * @param bool $active
     * @param string $badge Texto pequeno a la derecha (estado, cantidad).
     * @param bool $locked Atenuado (paso bloqueado de la ruta).
     * @param array $extra Campos extra: accent (color), step + state (done|current|open|locked: nodo de la ruta),
     *     meter (0-100: barra fina bajo el nombre).
     * @return array
     */
    public static function item(string $label, $url, string $icon, bool $active = false, string $badge = '',
            bool $locked = false, array $extra = []): array {
        $item = [
            'label' => $label,
            'href' => $url instanceof moodle_url ? $url->out(false) : (string) $url,
            'icon' => $icon,
            'active' => $active,
            'badge' => $badge,
            'hasbadge' => $badge !== '',
            'locked' => $locked,
            'accent' => $extra['accent'] ?? '',
            'isstep' => !empty($extra['step']),
            'state' => $extra['state'] ?? '',
            'hasmeter' => isset($extra['meter']),
            'meter' => isset($extra['meter']) ? max(0, min(100, (int) $extra['meter'])) : 0,
        ];
        if ($item['isstep']) {
            $item['nodeicon'] = $item['state'] === 'done' ? 'check' : ($item['state'] === 'locked' ? 'lock' : $icon);
        }
        return $item;
    }
}
