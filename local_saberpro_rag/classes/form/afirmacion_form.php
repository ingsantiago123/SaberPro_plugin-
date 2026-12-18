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

use local_saberpro_rag\local\overview;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Formulario para crear/editar una afirmacion del marco MBE.
 *
 * Es el unico lugar donde nace una competencia nueva. Por eso la
 * competencia es un autocompletado que ofrece las que ya existen (evita
 * que un typo cree otra competencia distinta sin querer, ya paso con datos
 * reales) pero deja escribir una nueva; lo escrito se normaliza a tag
 * (overview::normalize_tag) antes de guardar.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class afirmacion_form extends \moodleform {

    /**
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $competencias = $this->_customdata['competencias'] ?? [];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('autocomplete', 'competencytag', get_string('competencytag', 'local_saberpro_rag'), $competencias, [
            'tags' => true,
            'placeholder' => get_string('competencytag_placeholder', 'local_saberpro_rag'),
            'noselectionstring' => get_string('competencytag_choose', 'local_saberpro_rag'),
        ]);
        $mform->setType('competencytag', PARAM_TEXT);
        $mform->addHelpButton('competencytag', 'competencytag_marco', 'local_saberpro_rag');

        $mform->addElement('text', 'afirmacion', get_string('afirmacion', 'local_saberpro_rag'), [
            'size' => 60,
            'placeholder' => get_string('afirmacion_placeholder', 'local_saberpro_rag'),
        ]);
        $mform->setType('afirmacion', PARAM_TEXT);
        $mform->addRule('afirmacion', null, 'required', null, 'client');
        $mform->addRule('afirmacion', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $mform->addElement(
            'textarea',
            'descripcion',
            get_string('descripcion', 'local_saberpro_rag'),
            ['rows' => 4, 'cols' => 80]
        );
        $mform->setType('descripcion', PARAM_TEXT);
        $mform->addRule('descripcion', null, 'required', null, 'client');
        $mform->addHelpButton('descripcion', 'afirmaciondescripcion', 'local_saberpro_rag');

        $mform->addElement('text', 'orden', get_string('orden', 'local_saberpro_rag'), ['size' => 3]);
        $mform->setType('orden', PARAM_INT);
        $mform->setDefault('orden', 0);
        $mform->addHelpButton('orden', 'orden', 'local_saberpro_rag');

        $mform->addElement('text', 'peso', get_string('afirmacionpeso', 'local_saberpro_rag'), ['size' => 3, 'maxlength' => 3]);
        $mform->setType('peso', PARAM_INT);
        $mform->setDefault('peso', 0);
        $mform->addHelpButton('peso', 'afirmacionpeso', 'local_saberpro_rag');

        foreach (['tyt', 'pro'] as $nivel) {
            $name = 'enfoque' . $nivel;
            $mform->addElement('textarea', $name, get_string('afirmacionenfoque_' . $nivel, 'local_saberpro_rag'),
                ['rows' => 3, 'cols' => 80]);
            $mform->setType($name, PARAM_TEXT);
            $mform->addHelpButton($name, 'afirmacionenfoque', 'local_saberpro_rag');
        }

        $this->add_action_buttons(true, get_string('saveafirmacion', 'local_saberpro_rag'));
    }

    /**
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (overview::normalize_tag((string) ($data['competencytag'] ?? '')) === '') {
            $errors['competencytag'] = get_string('competencytag_invalid', 'local_saberpro_rag');
        }
        $peso = (int) ($data['peso'] ?? 0);
        if ($peso < 0 || $peso > 100) {
            $errors['peso'] = get_string('afirmacionpeso_invalid', 'local_saberpro_rag');
        }
        return $errors;
    }
}
