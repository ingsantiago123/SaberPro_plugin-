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

namespace local_saberpro_rag\form;

use local_saberpro_rag\local\exam_blueprint;
use local_saberpro_rag\local\niveles;
use local_saberpro_rag\local\recursos;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Formulario para crear/editar el agente de una competencia: instrucciones
 * para la IA, estructura del examen (que porcentaje de preguntas va en
 * grupos y de que tamano) y recursos habilitados con prioridad.
 *
 * Los recursos NO son elementos de moodleform: son 23 filas agrupadas por
 * familia con guia de uso, y con elementos registrados quedarian 46 filas
 * de un formulario horizontal. Se pintan como HTML propio dentro del mismo
 * <form> (con sus propios name="recurso_<codigo>" y "prioridad_<codigo>") y
 * se leen del request con selected_recursos(); el sesskey y la validacion
 * del formulario siguen siendo los de moodleform.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class agent_form extends \moodleform {

    /** @var string[] Campos de texto del perfil por nivel (<nivel>_<campo> = columna de local_saberpro_rag_agent_nivel). */
    const PERFIL_TEXTOS = ['contexto', 'demanda', 'dif1', 'dif2', 'dif3', 'evitar'];

    /** @var string[] Campos numericos del perfil por nivel. */
    const PERFIL_NUMEROS = ['minpalabras', 'maxpalabras', 'mix1', 'mix2', 'mix3'];

    /**
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $competencias = $this->_customdata['competencias'] ?? [];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        // Select, no texto libre: un agente sin evidencias del marco para su
        // competencia no puede generar nada (rag_orchestrator lo rechaza), y
        // un typo de mayusculas/minusculas aislaria contenido en Supabase sin
        // avisar - ya paso una vez con datos reales. La competencia se "crea"
        // en Motor RAG SaberPro - Marco de referencia (ahi si es texto
        // libre), no aqui.
        if (empty($competencias)) {
            // El addHelpButton('competencytag', ...) vive dentro del else: en
            // esta rama el elemento se llama 'nocompetencias' y Moodle avisa
            // (debuggingmessage) de botones de ayuda sobre elementos que no
            // existen.
            $mform->addElement(
                'static',
                'nocompetencias',
                get_string('competencytag', 'local_saberpro_rag'),
                get_string(\local_saberpro_rag\local\overview::marco_competency_options()
                    ? 'allcompetencieshaveagent' : 'needmarcofirst', 'local_saberpro_rag')
            );
        } else {
            $mform->addElement('select', 'competencytag', get_string('competencytag', 'local_saberpro_rag'), $competencias);
            $mform->addRule('competencytag', null, 'required', null, 'client');
            $mform->addHelpButton('competencytag', 'competencytag', 'local_saberpro_rag');
        }

        $mform->addElement(
            'textarea',
            'systemprompt',
            get_string('systemprompt', 'local_saberpro_rag'),
            ['rows' => 9, 'cols' => 80]
        );
        $mform->setType('systemprompt', PARAM_TEXT);
        $mform->addRule('systemprompt', null, 'required', null, 'client');
        $mform->addHelpButton('systemprompt', 'systemprompt', 'local_saberpro_rag');

        $mform->addElement(
            'textarea',
            'userprompttemplate',
            get_string('userprompttemplate', 'local_saberpro_rag'),
            ['rows' => 8, 'cols' => 80]
        );
        $mform->setType('userprompttemplate', PARAM_TEXT);
        $mform->addRule('userprompttemplate', null, 'required', null, 'client');
        $mform->addHelpButton('userprompttemplate', 'userprompttemplate', 'local_saberpro_rag');

        // --- Estructura del examen ---
        $mform->addElement('header', 'structurehdr', get_string('structuretitle', 'local_saberpro_rag'));
        $mform->setExpanded('structurehdr', true);

        $mform->addElement('text', 'pctgrupos', get_string('pctgrupos', 'local_saberpro_rag'), ['size' => 4, 'maxlength' => 3]);
        $mform->setType('pctgrupos', PARAM_INT);
        $mform->setDefault('pctgrupos', 50);
        $mform->addRule('pctgrupos', null, 'required', null, 'client');
        $mform->addHelpButton('pctgrupos', 'pctgrupos', 'local_saberpro_rag');

        $sizes = array_combine(range(2, exam_blueprint::MAX_GRUPO), range(2, exam_blueprint::MAX_GRUPO));
        $mform->addElement('select', 'mingrupo', get_string('mingrupo', 'local_saberpro_rag'), $sizes);
        $mform->setDefault('mingrupo', 2);
        $mform->addHelpButton('mingrupo', 'mingrupo', 'local_saberpro_rag');
        $mform->hideIf('mingrupo', 'pctgrupos', 'eq', 0);

        $mform->addElement('select', 'maxgrupo', get_string('maxgrupo', 'local_saberpro_rag'), $sizes);
        $mform->setDefault('maxgrupo', 3);
        $mform->addHelpButton('maxgrupo', 'maxgrupo', 'local_saberpro_rag');
        $mform->hideIf('maxgrupo', 'pctgrupos', 'eq', 0);

        // --- Perfil por nivel de examen ---
        foreach (niveles::codes() as $nivel) {
            $this->perfil_section($mform, $nivel);
        }

        // --- Recursos habilitados ---
        $mform->addElement('header', 'recursoshdr', get_string('recursostitle', 'local_saberpro_rag'));
        $mform->setExpanded('recursoshdr', true);

        // Este static lleva la explicacion y es donde se muestra el error de validacion de los recursos.
        $mform->addElement('static', 'recursoserror', '', get_string('recursosintro', 'local_saberpro_rag'));

        $mform->addElement('html', $this->recursos_html($this->current_recursos(), $this->current_niveles()));

        $mform->addElement('header', 'statushdr', get_string('agentstatus', 'local_saberpro_rag'));
        $mform->setExpanded('statushdr', true);
        $mform->addElement('advcheckbox', 'isactive', get_string('isactive', 'local_saberpro_rag'),
            get_string('isactive_agent_label', 'local_saberpro_rag'));
        $mform->setDefault('isactive', 1);

        $this->add_action_buttons(true, get_string('saveagent', 'local_saberpro_rag'));
    }

    /**
     * Seccion "Perfil Saber TyT" / "Perfil Saber Pro": como cambia este agente entre los dos niveles. Los campos se
     * llaman <nivel>_<campo> (ej. pro_contexto) y son las columnas de local_saberpro_rag_agent_nivel. Todo es
     * opcional: sin perfil el agente genera con las reglas generales.
     *
     * @param \MoodleQuickForm $mform
     * @param string $nivel niveles::TYT | niveles::PRO
     * @return void
     */
    private function perfil_section(\MoodleQuickForm $mform, string $nivel): void {
        $mform->addElement('header', $nivel . 'hdr', get_string('perfil_title', 'local_saberpro_rag', niveles::label($nivel)));
        $mform->setExpanded($nivel . 'hdr', false);
        $mform->addElement('static', $nivel . 'intro', '', get_string('perfil_intro_' . $nivel, 'local_saberpro_rag'));

        $textos = [
            'contexto' => 3, 'demanda' => 3, 'dif1' => 2, 'dif2' => 2, 'dif3' => 3, 'evitar' => 2,
        ];
        foreach ($textos as $campo => $rows) {
            $name = $nivel . '_' . $campo;
            $mform->addElement('textarea', $name, get_string('perfil_' . $campo, 'local_saberpro_rag'),
                ['rows' => $rows, 'cols' => 80]);
            $mform->setType($name, PARAM_TEXT);
            $mform->addHelpButton($name, 'perfil_' . $campo, 'local_saberpro_rag');
        }

        foreach (['minpalabras', 'maxpalabras'] as $campo) {
            $name = $nivel . '_' . $campo;
            $mform->addElement('text', $name, get_string('perfil_' . $campo, 'local_saberpro_rag'),
                ['size' => 5, 'maxlength' => 4]);
            $mform->setType($name, PARAM_INT);
            $mform->setDefault($name, 0);
            $mform->addHelpButton($name, 'perfil_' . $campo, 'local_saberpro_rag');
        }

        foreach (['mix1', 'mix2', 'mix3'] as $campo) {
            $name = $nivel . '_' . $campo;
            $mform->addElement('text', $name, get_string('perfil_' . $campo, 'local_saberpro_rag'),
                ['size' => 4, 'maxlength' => 3]);
            $mform->setType($name, PARAM_INT);
            $mform->setDefault($name, 0);
            $mform->addHelpButton($name, 'perfil_mix', 'local_saberpro_rag');
        }
    }
    /**
     * Recursos que se ven marcados: los del request si el formulario ya se
     * envio (asi un error de validacion no pierde lo que la persona marco) y,
     * si no, los guardados del agente.
     *
     * @return array codigo => prioridad
     */
    private function current_recursos(): array {
        // No se usa is_submitted(): dentro de definition() todavia devuelve false (moodleform procesa el envio
        // despues). El campo oculto 'recursos_enviados' que agrega recursos_html() marca que la lista viene del
        // request - asi un formulario enviado con todos los recursos desmarcados no vuelve a mostrar los guardados.
        if (optional_param('recursos_enviados', 0, PARAM_BOOL)) {
            return self::selected_recursos();
        }
        return $this->_customdata['recursos'] ?? [];
    }

    /**
     * En que niveles aplica cada recurso: los del request si el formulario ya se envio y, si no, los guardados.
     *
     * @return array codigo => ambos | tyt | pro
     */
    private function current_niveles(): array {
        if (optional_param('recursos_enviados', 0, PARAM_BOOL)) {
            return self::selected_niveles();
        }
        return $this->_customdata['niveles'] ?? [];
    }

    /**
     * Recursos marcados en el request: [codigo => prioridad]. Solo codigos del
     * catalogo, prioridad limitada a 1..3.
     *
     * @return array
     */
    public static function selected_recursos(): array {
        $selected = [];
        foreach (recursos::codes() as $codigo) {
            if (optional_param('recurso_' . $codigo, 0, PARAM_BOOL)) {
                $prioridad = optional_param('prioridad_' . $codigo, recursos::PRIORIDAD_MEDIA, PARAM_INT);
                $selected[$codigo] = max(recursos::PRIORIDAD_BAJA, min(recursos::PRIORIDAD_ALTA, $prioridad));
            }
        }
        return $selected;
    }

    /**
     * Nivel de aplicacion de cada recurso en el request: [codigo => ambos|tyt|pro]. Un valor desconocido cuenta
     * como ambos.
     *
     * @return array
     */
    public static function selected_niveles(): array {
        $out = [];
        foreach (recursos::codes() as $codigo) {
            $valor = optional_param('niveles_' . $codigo, 'ambos', PARAM_ALPHA);
            $out[$codigo] = in_array($valor, array_merge(['ambos'], niveles::codes()), true) ? $valor : 'ambos';
        }
        return $out;
    }

    /**
     * HTML de la lista de recursos agrupada por familia: una fila por recurso con su casilla, su prioridad y su
     * guia (cuando si / cuando no), que es lo mismo que recibe la IA.
     *
     * @param array $selected codigo => prioridad de los marcados
     * @param array $nivelesrecurso codigo => ambos | tyt | pro
     * @return string
     */
    private function recursos_html(array $selected, array $nivelesrecurso = []): string {
        $opcionesniveles = ['ambos' => get_string('niveles_ambos', 'local_saberpro_rag')];
        foreach (niveles::codes() as $nivel) {
            $opcionesniveles[$nivel] = get_string('niveles_solo', 'local_saberpro_rag', niveles::label($nivel));
        }
        $prioridades = [
            recursos::PRIORIDAD_ALTA => recursos::prioridad_label(recursos::PRIORIDAD_ALTA),
            recursos::PRIORIDAD_MEDIA => recursos::prioridad_label(recursos::PRIORIDAD_MEDIA),
            recursos::PRIORIDAD_BAJA => recursos::prioridad_label(recursos::PRIORIDAD_BAJA),
        ];

        $html = \html_writer::start_div('spr-recursos', ['data-region' => 'recursos']);
        $html .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'recursos_enviados', 'value' => 1]);
        foreach (recursos::by_familia() as $familia => $codigos) {
            $marked = count(array_intersect($codigos, array_keys($selected)));
            $html .= \html_writer::start_tag('fieldset', ['class' => 'spr-recursos-fam']);
            $html .= \html_writer::tag('legend',
                s(recursos::familia_label($familia))
                . \html_writer::span(get_string('recursosmarked', 'local_saberpro_rag',
                    (object) ['x' => $marked, 'y' => count($codigos)]), 'spr-recursos-count'),
                ['class' => 'spr-recursos-famtitle']);

            foreach ($codigos as $codigo) {
                $def = recursos::get($codigo);
                $on = isset($selected[$codigo]);
                $iscapability = recursos::is_capability($codigo);
                $prioridad = $selected[$codigo] ?? recursos::PRIORIDAD_MEDIA;

                $checkid = 'spr-recurso-' . $codigo;
                $html .= \html_writer::start_div('spr-recurso' . ($on ? ' is-on' : ''), ['data-recurso' => $codigo]);

                $check = \html_writer::empty_tag('input', [
                    'type' => 'checkbox', 'name' => 'recurso_' . $codigo, 'id' => $checkid, 'value' => 1,
                ] + ($on ? ['checked' => 'checked'] : []));
                $html .= \html_writer::tag('label',
                    $check . \html_writer::span(s(recursos::label($codigo)), 'spr-recurso-name'),
                    ['for' => $checkid, 'class' => 'spr-recurso-check']);

                $html .= \html_writer::start_div('spr-recurso-prio');
                if (!$iscapability) {
                    $html .= \html_writer::tag('label', get_string('prioridad', 'local_saberpro_rag'),
                        ['for' => 'spr-prio-' . $codigo, 'class' => 'spr-recurso-prio-label']);
                    $html .= \html_writer::select($prioridades, 'prioridad_' . $codigo, $prioridad, false,
                        ['id' => 'spr-prio-' . $codigo, 'class' => 'custom-select spr-recurso-select']
                        + ($on ? [] : ['disabled' => 'disabled']));
                }
                $html .= \html_writer::tag('label', get_string('aplicaa', 'local_saberpro_rag'),
                    ['for' => 'spr-niv-' . $codigo, 'class' => 'spr-recurso-prio-label']);
                $html .= \html_writer::select($opcionesniveles, 'niveles_' . $codigo, $nivelesrecurso[$codigo] ?? 'ambos', false,
                    ['id' => 'spr-niv-' . $codigo, 'class' => 'custom-select spr-recurso-select']
                    + ($on ? [] : ['disabled' => 'disabled']));
                $html .= \html_writer::end_div();

                $html .= \html_writer::tag('p',
                    \html_writer::tag('strong', get_string('guiasi', 'local_saberpro_rag') . ' ') . s($def['si'])
                    . ' ' . \html_writer::tag('strong', get_string('guiano', 'local_saberpro_rag') . ' ') . s($def['no']),
                    ['class' => 'spr-recurso-guide']);
                $html .= \html_writer::end_div();
            }
            $html .= \html_writer::end_tag('fieldset');
        }
        $html .= \html_writer::end_div();

        return $html;
    }

    /**
     * Un agente por competencia (indice unico en la tabla), estructura coherente y recursos suficientes para
     * armar el examen.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        global $DB;
        $errors = parent::validation($data, $files);

        if (!empty($data['competencytag'])) {
            $existing = $DB->get_field('local_saberpro_rag_agent', 'id', ['competencytag' => $data['competencytag']]);
            if ($existing && (int) $existing !== (int) ($data['id'] ?? 0)) {
                $errors['competencytag'] = get_string('agentexists', 'local_saberpro_rag');
            }
        }

        $pct = (int) ($data['pctgrupos'] ?? 0);
        if ($pct < 0 || $pct > 100) {
            $errors['pctgrupos'] = get_string('pctgrupos_invalid', 'local_saberpro_rag');
        }

        $min = (int) ($data['mingrupo'] ?? 2);
        $max = (int) ($data['maxgrupo'] ?? 3);
        if ($pct > 0) {
            if ($min > $max) {
                $errors['maxgrupo'] = get_string('maxgrupo_invalid', 'local_saberpro_rag');
            } else if ($max > exam_blueprint::MAX_GRUPO) {
                $errors['maxgrupo'] = get_string('maxgrupo_toobig', 'local_saberpro_rag', exam_blueprint::MAX_GRUPO);
            }
        }

        foreach (niveles::codes() as $nivel) {
            $mix = [];
            foreach (['mix1', 'mix2', 'mix3'] as $campo) {
                $mix[$campo] = (int) ($data[$nivel . '_' . $campo] ?? 0);
            }
            if (array_sum($mix) > 0 && (array_sum($mix) !== 100 || min($mix) < 0)) {
                $errors[$nivel . '_mix1'] = get_string('perfil_mix_invalid', 'local_saberpro_rag');
            }

            $min = (int) ($data[$nivel . '_minpalabras'] ?? 0);
            $max = (int) ($data[$nivel . '_maxpalabras'] ?? 0);
            if (($min > 0 || $max > 0) && ($min < 20 || $max < $min || $max > 1500)) {
                $errors[$nivel . '_minpalabras'] = get_string('perfil_palabras_invalid', 'local_saberpro_rag');
            }
        }

        $selected = self::selected_recursos();
        $assignable = array_filter(array_keys($selected), [recursos::class, 'is_assignable']);
        $stimulus = array_filter($assignable, [recursos::class, 'is_stimulus']);
        if (empty($assignable)) {
            $errors['recursoserror'] = get_string('recursos_none', 'local_saberpro_rag');
        } else if ($pct > 0 && empty($stimulus)) {
            // Un grupo comparte un estimulo: sin ningun recurso que aporte material no hay con que armarlo.
            $errors['recursoserror'] = get_string('recursos_needstimulus', 'local_saberpro_rag');
        }

        return $errors;
    }
}
