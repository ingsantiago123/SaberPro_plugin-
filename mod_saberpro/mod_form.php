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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

use local_saberpro_rag\services\rag_orchestrator;

/**
 * Configuracion del simulacro (v3): UNA actividad por curso cubre todas las competencias. Se configura una vez:
 *  - Examen: nivel (Saber TyT / Saber Pro) y exigencia.
 *  - Competencias: una fila por competencia disponible en el motor (incluir, preguntas del examen real, minutos del
 *    modulo, preguntas de un corto, orden), con lo que hay en el banco para el nivel elegido.
 *  - Ruta del estudiante: examenes reales adicionales, gimnasio, reto IA (cupo, tamano, umbral, practica minima),
 *    simulacro final y si el tablero se muestra en la pagina del curso.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_saberpro_mod_form extends moodleform_mod {

    /** @var string[] Competencias que muestra el formulario (indice => tag). */
    private $comptags = [];

    /**
     * @return void
     */
    public function definition() {
        global $DB;

        $mform = $this->_form;

        $mform->addElement('text', 'name', get_string('saberproname', 'mod_saberpro'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->setDefault('name', get_string('defaultname', 'mod_saberpro'));

        $this->standard_intro_elements();

        // --- Examen ---
        $mform->addElement('header', 'examheader', get_string('form_exam', 'mod_saberpro'));
        $mform->setExpanded('examheader');

        $mform->addElement('select', 'examlevel', get_string('examlevel', 'mod_saberpro'), rag_orchestrator::get_nivel_options());
        $mform->setDefault('examlevel', 'tyt');
        $mform->addHelpButton('examlevel', 'examlevel', 'mod_saberpro');

        $mform->addElement('select', 'dificultad', get_string('dificultad', 'mod_saberpro'),
            rag_orchestrator::get_exigencia_options());
        $mform->setDefault('dificultad', 'estandar');
        $mform->addHelpButton('dificultad', 'dificultad', 'mod_saberpro');

        // --- Competencias ---
        $mform->addElement('header', 'compheader', get_string('form_comps', 'mod_saberpro'));
        $mform->setExpanded('compheader');
        $mform->addElement('static', 'compintro', '', get_string('form_comps_help', 'mod_saberpro'));

        $tags = rag_orchestrator::get_available_competencies();
        if (!empty($this->_instance)) {
            // Una competencia ya configurada sigue apareciendo aunque su agente este pausado.
            $tags = array_values(array_unique(array_merge(
                $DB->get_fieldset_select('saberpro_comp', 'competencytag', 'saberproid = ?', [$this->_instance]),
                $tags
            )));
        }
        $this->comptags = $tags;
        $capacity = rag_orchestrator::bank_capacity();

        if (empty($tags)) {
            $mform->addElement('static', 'nocompetencies', '', get_string('nocompetenciesavailable', 'mod_saberpro'));
        }
        foreach ($tags as $i => $tag) {
            $bank = [];
            foreach (['tyt', 'pro'] as $nivel) {
                $c = $capacity[$tag][$nivel] ?? ['general' => 0, 'final' => 0];
                $bank[] = rag_orchestrator::nivel_label($nivel) . ': ' . ($c['general'] + $c['final']);
            }
            $mform->addElement('hidden', "comp_tag[$i]", $tag);
            $mform->setType("comp_tag[$i]", PARAM_ALPHANUMEXT);

            $group = [];
            $group[] = $mform->createElement('advcheckbox', "comp_enabled[$i]", '', get_string('form_include', 'mod_saberpro'));
            $group[] = $mform->createElement('static', "comp_lfull[$i]", '', get_string('form_full', 'mod_saberpro'));
            $group[] = $mform->createElement('text', "comp_full[$i]", '', ['size' => 3]);
            $group[] = $mform->createElement('static', "comp_lmin[$i]", '', get_string('form_minutes', 'mod_saberpro'));
            $group[] = $mform->createElement('text', "comp_minutes[$i]", '', ['size' => 3]);
            $group[] = $mform->createElement('static', "comp_lshort[$i]", '', get_string('form_short', 'mod_saberpro'));
            $group[] = $mform->createElement('text', "comp_short[$i]", '', ['size' => 3]);
            $group[] = $mform->createElement('static', "comp_lorder[$i]", '', get_string('form_order', 'mod_saberpro'));
            $group[] = $mform->createElement('text', "comp_order[$i]", '', ['size' => 2]);
            $group[] = $mform->createElement('static', "comp_bank[$i]", '',
                html_writer::span(get_string('form_bank', 'mod_saberpro', implode(' · ', $bank)), 'text-muted small'));
            $mform->addGroup($group, "comp_group[$i]", rag_orchestrator::competency_label($tag), ' ', false);

            $mform->setType("comp_full[$i]", PARAM_INT);
            $mform->setType("comp_minutes[$i]", PARAM_INT);
            $mform->setType("comp_short[$i]", PARAM_INT);
            $mform->setType("comp_order[$i]", PARAM_INT);
            $mform->setDefault("comp_enabled[$i]", 1);
            $mform->setDefault("comp_full[$i]", 35);
            $mform->setDefault("comp_minutes[$i]", 60);
            $mform->setDefault("comp_short[$i]", 10);
            $mform->setDefault("comp_order[$i]", $i + 1);
        }

        // --- Ruta del estudiante ---
        $mform->addElement('header', 'routeheader', get_string('form_route', 'mod_saberpro'));
        $mform->setExpanded('routeheader');

        $mform->addElement('advcheckbox', 'ruta', get_string('form_ruta', 'mod_saberpro'), get_string('form_ruta_label', 'mod_saberpro'));
        $mform->setDefault('ruta', 1);
        $mform->addHelpButton('ruta', 'form_ruta', 'mod_saberpro');

        $number = function (string $name, int $default, int $min, int $max, bool $help = true) use ($mform): void {
            $mform->addElement('text', $name, get_string('form_' . $name, 'mod_saberpro'), ['size' => 4]);
            $mform->setType($name, PARAM_INT);
            $mform->setDefault($name, $default);
            $mform->addRule($name, null, 'numeric', null, 'client');
            if ($help) {
                $mform->addHelpButton($name, 'form_' . $name, 'mod_saberpro');
            }
            $mform->hideIf($name, 'ruta', 'notchecked');
        };

        $number('realextra', 1, 0, 20);
        $number('gymsize', 10, 3, 50);
        $number('iaattempts', 1, 0, 20);
        $number('iasize', 15, 5, 50);
        $number('iaumbral', 70, 0, 100);
        $number('iaminpractica', 20, 0, 500);

        $mform->addElement('advcheckbox', 'finalenabled', get_string('form_finalenabled', 'mod_saberpro'),
            get_string('form_finalenabled_label', 'mod_saberpro'));
        $mform->setDefault('finalenabled', 1);
        $mform->hideIf('finalenabled', 'ruta', 'notchecked');
        $number('finalminpractica', 20, 0, 500);
        $mform->hideIf('finalminpractica', 'finalenabled', 'notchecked');

        $mform->addElement('advcheckbox', 'portada', get_string('form_portada', 'mod_saberpro'),
            get_string('form_portada_label', 'mod_saberpro'));
        $mform->setDefault('portada', 1);
        $mform->addHelpButton('portada', 'form_portada', 'mod_saberpro');

        // Reto IA de actividades anteriores a la v3 (sin ruta): preguntas por intento.
        $mform->addElement('hidden', 'questionsperattempt', 5);
        $mform->setType('questionsperattempt', PARAM_INT);

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Carga la configuracion por competencia guardada.
     *
     * @param array $defaultvalues
     * @return void
     */
    public function data_preprocessing(&$defaultvalues) {
        global $DB;

        if (empty($this->_instance)) {
            return;
        }
        $comps = [];
        foreach ($DB->get_records('saberpro_comp', ['saberproid' => $this->_instance]) as $row) {
            $comps[$row->competencytag] = $row;
        }
        foreach ($this->comptags as $i => $tag) {
            $row = $comps[$tag] ?? null;
            $defaultvalues["comp_enabled[$i]"] = $row ? (int) $row->enabled : 0;
            if ($row) {
                $defaultvalues["comp_full[$i]"] = (int) $row->questionsfull;
                $defaultvalues["comp_minutes[$i]"] = (int) $row->minutes;
                $defaultvalues["comp_short[$i]"] = (int) $row->questionsshort;
                $defaultvalues["comp_order[$i]"] = (int) $row->sortorder;
            }
        }
    }

    /**
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        global $DB;

        $errors = parent::validation($data, $files);

        $enabled = array_filter($data['comp_enabled'] ?? []);
        if (empty($enabled) && !empty($this->comptags)) {
            $errors['comp_group[0]'] = get_string('form_err_nocomp', 'mod_saberpro');
        }
        foreach (array_keys($this->comptags) as $i) {
            if (empty($data['comp_enabled'][$i])) {
                continue;
            }
            $full = (int) ($data['comp_full'][$i] ?? 0);
            $short = (int) ($data['comp_short'][$i] ?? 0);
            $minutes = (int) ($data['comp_minutes'][$i] ?? 0);
            if ($full < 1 || $full > 200 || $short < 1 || $short > 100 || $minutes < 0 || $minutes > 600) {
                $errors["comp_group[$i]"] = get_string('form_err_range', 'mod_saberpro');
            }
        }
        $ranges = ['realextra' => [0, 20], 'gymsize' => [3, 50], 'iaattempts' => [0, 20], 'iasize' => [5, 50],
            'iaumbral' => [0, 100], 'iaminpractica' => [0, 500], 'finalminpractica' => [0, 500]];
        foreach ($ranges as $field => [$min, $max]) {
            if (isset($data[$field]) && ((int) $data[$field] < $min || (int) $data[$field] > $max)) {
                $errors[$field] = get_string('form_err_between', 'mod_saberpro', (object) ['min' => $min, 'max' => $max]);
            }
        }

        // Una sola actividad por curso: todo se centraliza en ella.
        if (empty($data['instance']) && $DB->record_exists('saberpro', ['course' => $data['course']])) {
            $errors['name'] = get_string('form_err_onepercourse', 'mod_saberpro');
        }
        return $errors;
    }
}
