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
 * Formulario para cargar preguntas al banco desde un CSV (ver local\bank_csv): el archivo, en que estado entran y si
 * solo se valida o se guarda.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bank_csv_form extends \moodleform {

    /**
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('filepicker', 'csvfile', get_string('csv_file', 'local_saberpro_rag'), null,
            ['accepted_types' => ['.csv', '.txt'], 'maxbytes' => 50 * 1024 * 1024]);
        $mform->addRule('csvfile', null, 'required', null, 'client');
        $mform->addHelpButton('csvfile', 'csv_file', 'local_saberpro_rag');

        $mform->addElement('select', 'status', get_string('csv_status', 'local_saberpro_rag'), [
            'aprobado' => get_string('csv_status_aprobado', 'local_saberpro_rag'),
            'borrador' => get_string('csv_status_borrador', 'local_saberpro_rag'),
        ]);

        $mform->addElement('select', 'mode', get_string('csv_mode', 'local_saberpro_rag'), [
            'validate' => get_string('csv_mode_validate', 'local_saberpro_rag'),
            'import' => get_string('csv_mode_import', 'local_saberpro_rag'),
        ]);

        $this->add_action_buttons(true, get_string('csv_submit', 'local_saberpro_rag'));
    }
}
