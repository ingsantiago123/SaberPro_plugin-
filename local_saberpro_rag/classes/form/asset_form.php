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
 * Formulario para subir un documento a la base de conocimiento (MVP1: solo
 * archivo, sin soporte de URL todavia).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class asset_form extends \moodleform {

    /**
     * Nivel del examen y tipo de material: deciden que documentos recupera el RAG para un examen TyT o Pro y como
     * se le presentan a la IA (ejemplares de preguntas o base conceptual). Compartido con asset_class_form.
     *
     * @param \MoodleQuickForm $mform
     * @return void
     */
    public static function add_classification(\MoodleQuickForm $mform): void {
        $niveles = ['' => get_string('assetlevel_general', 'local_saberpro_rag')];
        foreach (\local_saberpro_rag\local\niveles::codes() as $nivel) {
            $niveles[$nivel] = \local_saberpro_rag\local\niveles::label($nivel);
        }
        $mform->addElement('select', 'leveltag', get_string('leveltag', 'local_saberpro_rag'), $niveles);
        $mform->setType('leveltag', PARAM_ALPHA);
        $mform->addHelpButton('leveltag', 'leveltag', 'local_saberpro_rag');

        $mform->addElement('select', 'materialkind', get_string('materialkind', 'local_saberpro_rag'), [
            'marco' => get_string('assetkind_marco', 'local_saberpro_rag'),
            'preguntas' => get_string('assetkind_preguntas', 'local_saberpro_rag'),
        ]);
        $mform->setType('materialkind', PARAM_ALPHA);
        $mform->setDefault('materialkind', 'marco');
        $mform->addHelpButton('materialkind', 'materialkind', 'local_saberpro_rag');
    }

    /**
     * Como se lee el documento (auto | php | ia). Compartido con asset_class_form.
     *
     * @param \MoodleQuickForm $mform
     * @return void
     */
    public static function add_extractmode(\MoodleQuickForm $mform): void {
        $mform->addElement('select', 'extractmode', get_string('extractmode', 'local_saberpro_rag'), [
            'auto' => get_string('extractmode_auto', 'local_saberpro_rag'),
            'php' => get_string('extractmode_php', 'local_saberpro_rag'),
            'ia' => get_string('extractmode_ia', 'local_saberpro_rag'),
        ]);
        $mform->setType('extractmode', PARAM_ALPHA);
        $mform->setDefault('extractmode', 'auto');
        $mform->addHelpButton('extractmode', 'extractmode', 'local_saberpro_rag');
    }

    /**
     * @return void
     */
    protected function definition() {
        global $CFG;

        $mform = $this->_form;
        $competencias = $this->_customdata['competencias'] ?? [];

        $mform->addElement('text', 'name', get_string('assetname', 'local_saberpro_rag'), [
            'size' => 60,
            'placeholder' => get_string('assetname_placeholder', 'local_saberpro_rag'),
        ]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        // Select, no texto libre: un typo de mayusculas/minusculas aislaria
        // este documento del resto del material de la misma competencia en
        // Supabase, sin ningun aviso - ya paso una vez con datos reales (ver
        // avance_saberpro_rag.md). La competencia se "crea" en Motor RAG
        // SaberPro - Marco de referencia, no aqui.
        if (empty($competencias)) {
            // El addHelpButton de mas abajo solo aplica cuando el elemento
            // se llama 'competencytag' (rama else) - llamarlo tambien aqui
            // dispara un debuggingmessage porque en esta rama el elemento se
            // llama 'nocompetencias' (mismo bug real corregido en
            // agent_form.php el 2026-09-25).
            $mform->addElement(
                'static',
                'nocompetencias',
                get_string('competencytag', 'local_saberpro_rag'),
                get_string('needmarcofirst', 'local_saberpro_rag')
            );
        } else {
            // Sin preseleccion: si el select arrancara en la primera
            // competencia, un documento subido de afan quedaria etiquetado
            // en la competencia equivocada sin que nadie lo note.
            $mform->addElement('select', 'competencytag', get_string('competencytag', 'local_saberpro_rag'),
                ['' => get_string('choosecompetency', 'local_saberpro_rag')] + $competencias);
            $mform->addRule('competencytag', null, 'required', null, 'client');
            $mform->addHelpButton('competencytag', 'competencytag', 'local_saberpro_rag');
        }

        self::add_classification($mform);
        self::add_extractmode($mform);

        $mform->addElement(
            'filemanager',
            'assetfile',
            get_string('assetfile', 'local_saberpro_rag'),
            null,
            [
                'subdirs' => 0,
                'maxfiles' => 1,
                'accepted_types' => ['.pdf', '.docx', '.txt', '.md'],
            ]
        );
        $mform->addRule('assetfile', null, 'required', null, 'client');
        // El limite real depende del servidor (php.ini y ajuste del sitio) y no se puede subir desde el plugin: se muestra
        // para que nadie descubra un archivo demasiado grande al final de la subida.
        $mform->addElement('static', 'uploadlimit', '',
            get_string('uploadlimit', 'local_saberpro_rag', display_size(get_max_upload_file_size($CFG->maxbytes))));

        $this->add_action_buttons(true, get_string('uploadasset', 'local_saberpro_rag'));
    }
}
