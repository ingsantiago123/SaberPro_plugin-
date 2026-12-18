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

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Formulario para crear/editar un tipo de distractor (taxonomia cerrada de
 * errores cognitivos). Antes de este formulario solo se podian
 * activar/desactivar desde manage_marco.php - no habia forma de crear uno
 * nuevo ni editar su descripcion desde la interfaz.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class distractor_tipo_form extends \moodleform {

    /**
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        // El codigo es lo que Gemini debe devolver literal y lo que queda
        // guardado en saberpro_attempt_item/saberpro_skill_profile - una vez
        // usado, cambiarlo desconecta el historial ya guardado de su nombre
        // legible, por eso al editar solo se muestra.
        // BUG REAL CORREGIDO (2026-09-25): antes era un campo congelado
        // (freeze) con regla 'required'; el navegador no envia campos
        // deshabilitados y la validacion del servidor rechazaba SIEMPRE la
        // edicion de un tipo existente ("Debe suministrar un valor aqui").
        // Ahora es texto estatico y manage_distractor_tipos.php conserva el
        // codigo guardado.
        if (!empty($this->_customdata['editing'])) {
            $mform->addElement('static', 'codigodisplay', get_string('codigo', 'local_saberpro_rag'),
                \html_writer::tag('code', s($this->_customdata['codigo'] ?? ''), ['class' => 'spr-code']));
            $mform->addHelpButton('codigodisplay', 'codigodistractor', 'local_saberpro_rag');
        } else {
            $mform->addElement('text', 'codigo', get_string('codigo', 'local_saberpro_rag'), [
                'placeholder' => get_string('codigo_placeholder', 'local_saberpro_rag'),
            ]);
            $mform->setType('codigo', PARAM_ALPHANUMEXT);
            $mform->addRule('codigo', null, 'required', null, 'client');
            $mform->addRule('codigo', get_string('maximumchars', '', 60), 'maxlength', 60, 'client');
            $mform->addHelpButton('codigo', 'codigodistractor', 'local_saberpro_rag');
        }

        $mform->addElement('text', 'nombre', get_string('nombre', 'local_saberpro_rag'), ['size' => 60]);
        $mform->setType('nombre', PARAM_TEXT);
        $mform->addRule('nombre', null, 'required', null, 'client');

        $mform->addElement(
            'textarea',
            'descripcion',
            get_string('descripcion', 'local_saberpro_rag'),
            ['rows' => 3, 'cols' => 80]
        );
        $mform->setType('descripcion', PARAM_TEXT);
        $mform->addRule('descripcion', null, 'required', null, 'client');
        $mform->addHelpButton('descripcion', 'descripciondistractor', 'local_saberpro_rag');

        // Muchos-a-muchos, no una sola competencia: algunos tipos aplican en
        // varios modulos a la vez (ej. error_conceptual), otros solo en uno
        // (ej. error_procedimental solo en razonamiento-cuantitativo). Sin
        // esto, generate_questions_batch() le ofrecia al modelo TODA la
        // taxonomia sin distincion - confirmado con datos reales que asi
        // producia distractores incoherentes con el tipo de pregunta.
        $competencias = $this->_customdata['competencias'] ?? [];
        if (empty($competencias)) {
            $mform->addElement(
                'static',
                'nocompetencias',
                get_string('applicablecompetencies', 'local_saberpro_rag'),
                get_string('needmarcofirst', 'local_saberpro_rag')
            );
        } else {
            // 'autocomplete' (chips), no 'select multiple': un select nativo
            // multiple se ve identico a un desplegable normal de una sola
            // opcion - hay que saber de antemano que Ctrl+clic selecciona
            // varias, nada en la interfaz lo sugiere. autocomplete muestra
            // cada competencia elegida como una etiqueta removible, que deja
            // claro de un vistazo que se pueden elegir varias.
            $mform->addElement(
                'autocomplete',
                'competencias',
                get_string('applicablecompetencies', 'local_saberpro_rag'),
                $competencias,
                ['multiple' => true]
            );
            $mform->addRule('competencias', null, 'required', null, 'client');
            $mform->addHelpButton('competencias', 'applicablecompetencies', 'local_saberpro_rag');
        }

        $mform->addElement('advcheckbox', 'isactive', get_string('isactive', 'local_saberpro_rag'),
            get_string('isactive_distractor_label', 'local_saberpro_rag'));
        $mform->setDefault('isactive', 1);

        $this->add_action_buttons(true, get_string('savedistractortipo', 'local_saberpro_rag'));
    }

    /**
     * El codigo tiene indice unico: un duplicado terminaba en error de base
     * de datos en vez de un mensaje en el formulario.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        global $DB;
        $errors = parent::validation($data, $files);

        if (empty($this->_customdata['editing']) && !empty($data['codigo'])
                && $DB->record_exists('local_saberpro_rag_distractor_tipo', ['codigo' => strtolower(trim($data['codigo']))])) {
            $errors['codigo'] = get_string('codigoexists', 'local_saberpro_rag');
        }

        return $errors;
    }
}
