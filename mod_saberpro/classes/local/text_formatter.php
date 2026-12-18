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

namespace mod_saberpro\local;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/filterlib.php');

use local_saberpro_rag\local\recurso_validator;

/**
 * Convierte los textos generados por la IA (enunciados, opciones, estimulos,
 * retroalimentacion) en HTML seguro y, si la competencia usa formulas, con las
 * formulas listas para MathJax.
 *
 * Todo texto de la IA se ESCAPA (nunca se confia en HTML que traiga) y solo
 * despues se le agrega el marcado propio (<p>, <br>).
 *
 * Las formulas se reparan y se marcan SOLO si el agente de la competencia
 * tiene habilitada esa capacidad (rag_orchestrator::competency_uses_formulas()).
 * En las demas competencias una barra invertida, un "\(" o un "$$" son texto
 * normal (una ruta de Windows, una expresion regular en una pregunta de
 * software, un precio) y MathJax no debe tocarlos: el texto se muestra tal
 * cual, escapado.
 *
 * Para las formulas se aplica UNICAMENTE el filtro filter_mathjaxloader del
 * sitio - no format_text(): con FORMAT_PLAIN ese metodo no corre ningun
 * filtro, y con los demas formatos activaria filtros que no interesan y que
 * dañan el texto (activitynames convertiria en enlace cualquier palabra que
 * coincida con el nombre de una actividad, por ejemplo "Lectura critica"). El
 * filtro marca las formulas \( ... \) y \[ ... \] con la clase
 * filter_mathjaxloader_equation, que es lo que MathJax busca cuando el
 * navegador dispara notifyFilterContentUpdated tras pintar las plantillas. Si
 * el administrador desactiva ese filtro en el contexto, las formulas quedan
 * como texto plano.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class text_formatter {

    /** @var string Nombre del filtro de formulas. */
    const MATH_FILTER = 'mathjaxloader';

    /** @var array Cache por peticion: id de contexto => nombres de filtros que NO son de formulas (a saltar). */
    private static array $skip = [];

    /** @var \context Contexto donde se aplican los filtros (el del modulo). */
    private \context $context;

    /** @var bool Si la competencia usa formulas. */
    private bool $formulas;

    /**
     * @param \context $context Contexto del modulo.
     * @param bool $formulas Si el agente de la competencia tiene habilitadas las formulas.
     */
    public function __construct(\context $context, bool $formulas) {
        $this->context = $context;
        $this->formulas = $formulas;
    }

    /**
     * Texto de varios parrafos: parrafos separados por una linea en blanco,
     * saltos de linea simples conservados (dialogos, codigo en texto).
     *
     * @param string $text Texto crudo de la IA.
     * @return string HTML.
     */
    public function block(string $text): string {
        $text = trim($this->prepare($text));
        if ($text === '') {
            return '';
        }

        $html = '';
        foreach (preg_split('/\n{2,}/', str_replace(["\r\n", "\r"], "\n", $text)) as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph !== '') {
                $html .= '<p>' . nl2br(s($paragraph), false) . '</p>';
            }
        }
        return $this->math($html);
    }

    /**
     * Texto corto en una sola linea (opciones, celdas de tabla, encabezados, retroalimentacion).
     *
     * @param string $text
     * @return string HTML sin etiquetas de bloque.
     */
    public function inline(string $text): string {
        $text = trim($this->prepare($text));
        if ($text === '') {
            return '';
        }
        return $this->math(nl2br(s($text), false));
    }

    /**
     * Texto plano ya reparado, SIN escapar: para lo que se dibuja en un canvas (rotulos, ejes, series) o va como
     * atributo. Es la misma limpieza que hace recurso_validator al recibir el texto de la IA (entidades HTML,
     * bytes con porcentaje, secuencias de escape, acentos de LaTeX); se repite aqui como red de seguridad para
     * los intentos generados antes de que existiera esa reparacion. Un canvas no puede pintar LaTeX, asi que una
     * formula que traiga el rotulo se pasa a texto legible ("m^3" como "m" con el tres en superindice).
     *
     * @param string $text
     * @return string
     */
    public static function plain(string $text): string {
        return self::latex_a_texto(recurso_validator::limpiar($text));
    }

    /**
     * Limpieza comun antes de escapar: codificacion rota y, si la competencia las usa, formulas.
     *
     * @param string $text
     * @return string
     */
    private function prepare(string $text): string {
        $text = recurso_validator::limpiar($text);
        return $this->formulas ? recurso_validator::formulas($text) : $text;
    }

    /**
     * Aplica solo el filtro de formulas, si la competencia las usa, el filtro esta activo en el contexto y el texto
     * trae delimitadores.
     *
     * @param string $html HTML ya escapado.
     * @return string
     */
    private function math(string $html): string {
        if (!$this->formulas) {
            return $html;
        }
        // Camino rapido: sin delimitadores de MathJax no hay nada que marcar.
        if (strpos($html, '\\(') === false && strpos($html, '\\[') === false && strpos($html, '$$') === false) {
            return $html;
        }

        $id = $this->context->id;
        if (!isset(self::$skip[$id])) {
            $active = array_keys(filter_get_active_in_context($this->context));
            self::$skip[$id] = in_array(self::MATH_FILTER, $active, true)
                ? array_values(array_diff($active, [self::MATH_FILTER]))
                : null;
        }
        if (self::$skip[$id] === null) {
            return $html;
        }

        return \filter_manager::instance()->filter_text($html, $this->context, [], self::$skip[$id]);
    }

    /**
     * Una formula de LaTeX pasada a texto legible para un canvas: sin delimitadores, con los simbolos comunes como
     * caracteres Unicode y las potencias 2 y 3 como superindices. Un texto sin barras ni "^" se devuelve igual.
     *
     * @param string $text
     * @return string
     */
    private static function latex_a_texto(string $text): string {
        if (strpos($text, '\\') === false && strpos($text, '^') === false) {
            return $text;
        }
        static $simbolos = null;
        if ($simbolos === null) {
            $simbolos = [
                'times' => "\u{00d7}", 'cdot' => "\u{00b7}", 'div' => "\u{00f7}", 'pm' => "\u{00b1}",
                'leq' => "\u{2264}", 'le' => "\u{2264}", 'geq' => "\u{2265}", 'ge' => "\u{2265}",
                'neq' => "\u{2260}", 'ne' => "\u{2260}", 'approx' => "\u{2248}", 'pi' => "\u{03c0}",
                'infty' => "\u{221e}", 'alpha' => "\u{03b1}", 'beta' => "\u{03b2}", 'Delta' => "\u{0394}",
                'rightarrow' => "\u{2192}", 'to' => "\u{2192}", 'circ' => "\u{00b0}",
            ];
        }
        $bs = '\\';
        $q = static fn(string $literal): string => preg_quote($literal, '#');
        // Delimitadores de formula y espacios de LaTeX.
        $text = str_replace([$bs . '(', $bs . ')', $bs . '[', $bs . ']', '$$', $bs . ',', $bs . ' ', '{,}'],
            ['', '', '', '', '', ' ', ' ', ','], $text);
        // \text{...} y \mathrm{...} -> su contenido; \frac{a}{b} -> a/b; \sqrt{x} -> raiz de x.
        $text = preg_replace('#' . $q($bs) . '(?:text|mathrm|mathbf)\s*\{([^{}]*)\}#', '$1', $text);
        $text = preg_replace('#' . $q($bs) . 'd?frac\s*\{([^{}]*)\}\s*\{([^{}]*)\}#', '$1/$2', $text);
        $text = preg_replace('#' . $q($bs) . 'sqrt\s*\{([^{}]*)\}#', "\u{221a}" . '$1', $text);
        $text = preg_replace_callback('#' . $q($bs) . '([A-Za-z]+)(?![A-Za-z])#', static function (array $m) use ($simbolos): string {
            return $simbolos[$m[1]] ?? $m[1];
        }, $text);
        $text = preg_replace('#' . $q($bs) . '([%$&\#_{}])#', '$1', $text);
        // Potencias: ^2 y ^3 como superindice; las demas quedan como ^n.
        $text = preg_replace(['#\^\{?2\}?(?!\d)#', '#\^\{?3\}?(?!\d)#'], ["\u{00b2}", "\u{00b3}"], $text);
        $text = preg_replace('#\^\{([^{}]*)\}#', '^$1', $text);
        return trim(preg_replace('/\s{2,}/u', ' ', str_replace(['{', '}'], '', $text)));
    }
}
