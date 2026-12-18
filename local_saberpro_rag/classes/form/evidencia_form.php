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
 * Formulario para crear/editar una evidencia bajo una afirmacion. Las
 * afirmaciones se ofrecen agrupadas por competencia (selectgroups) en vez
 * de una sola lista plana "competencia - afirmacion".
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class evidencia_form extends \moodleform {

    /**
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $afirmaciones = $this->_customdata['afirmaciones'] ?? [];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('selectgroups', 'afirmacionid', get_string('afirmacion', 'local_saberpro_rag'), $afirmaciones);
        $mform->addRule('afirmacionid', null, 'required', null, 'client');
        $mform->addHelpButton('afirmacionid', 'evidenciaafirmacion', 'local_saberpro_rag');

        $mform->addElement('textarea', 'evidencia', get_string('evidencia', 'local_saberpro_rag'), [
            'rows' => 2,
            'cols' => 80,
            'placeholder' => get_string('evidencia_placeholder', 'local_saberpro_rag'),
        ]);
        $mform->setType('evidencia', PARAM_TEXT);
        $mform->addRule('evidencia', null, 'required', null, 'client');
        $mform->addRule('evidencia', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->addHelpButton('evidencia', 'evidencia', 'local_saberpro_rag');

        $mform->addElement(
            'textarea',
            'descripcion',
            get_string('descripcionopcional', 'local_saberpro_rag'),
            ['rows' => 3, 'cols' => 80]
        );
        $mform->setType('descripcion', PARAM_TEXT);

        $this->add_action_buttons(true, get_string('saveevidencia', 'local_saberpro_rag'));
    }
}
