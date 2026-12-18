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

namespace mod_saberpro\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use context_module;
use local_saberpro_rag\local\recursos;
use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\grader;
use mod_saberpro\local\item_view;
use mod_saberpro\local\legacy_stimulus;
use mod_saberpro\local\simulacro;
use mod_saberpro\local\text_formatter;

/**
 * Estado de un intento (lo consulta simulator_ui.js). Nunca revela la respuesta correcta ni la retroalimentacion de
 * una pregunta antes de tiempo:
 *  - Practica: se revela al responder.
 *  - Examen por modulos: solo cuando el modulo se cerro. Mientras esta abierto, solo vuelve la opcion marcada (para
 *    restaurarla) y solo se envian los bloques de modulos ya iniciados (no se puede leer el siguiente modulo antes de
 *    que corra su reloj).
 *
 * El examen se devuelve por BLOQUES (estimulo una sola vez + sus preguntas). Las preguntas del banco se resuelven con
 * item_view (contenido del banco + permutacion de opciones del intento); todas las letras que salen de aqui son las
 * que ve el estudiante. Los textos salen como HTML escapado y con las formulas marcadas para MathJax (text_formatter,
 * uno por competencia: solo las que usan formulas las marcan).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_attempt_status extends external_api {

    /**
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'id del intento'),
        ]);
    }

    /**
     * @param int $attemptid
     * @return array
     */
    public static function execute(int $attemptid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid]);

        $attempt = $DB->get_record('saberpro_attempt', ['id' => $params['attemptid']], '*', MUST_EXIST);
        $saberpro = $DB->get_record('saberpro', ['id' => $attempt->saberproid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('saberpro', $saberpro->id, $saberpro->course, false, MUST_EXIST);

        $context = context_module::instance($cm->id);
        self::validate_context($context);
        \local_saberpro_rag\local\governance::guard('simulador.servicios', $context);

        if ((int) $attempt->userid !== (int) $USER->id) {
            throw new \moodle_exception('noaccess', 'mod_saberpro');
        }

        $isexam = simulacro::is_exam((string) $attempt->mode);
        $now = time();
        $sections = $isexam ? $DB->get_records('saberpro_attempt_section', ['attemptid' => $attempt->id], 'sortorder') : [];

        $blocks = [];
        if (in_array($attempt->status, ['ready', 'completed'], true)) {
            $blocks = self::build_blocks($attempt, $sections, $context);
        }

        $phase = 'done';
        if ($attempt->status === 'pending') {
            $phase = $DB->record_exists('saberpro_attempt_block', ['attemptid' => $attempt->id]) ? 'generate' : 'design';
        }

        $sectionsout = [];
        $activesectionid = 0;
        foreach ($sections as $section) {
            if ($section->status === grader::SECTION_ACTIVA) {
                $activesectionid = (int) $section->id;
            }
            $sectionsout[] = [
                'id' => (int) $section->id,
                'competencytag' => (string) $section->competencytag,
                'label' => simulacro::label((string) $section->competencytag),
                'sortorder' => (int) $section->sortorder,
                'status' => (string) $section->status,
                'questioncount' => (int) $section->questioncount,
                'timelimit' => (int) $section->timelimit,
                'timedue' => (int) $section->timedue,
                'remaining' => $section->timedue ? max(0, (int) $section->timedue - $now) : 0,
            ];
        }

        return [
            'status' => $attempt->status,
            'phase' => $phase,
            'mode' => (string) $attempt->mode,
            'modelabel' => simulacro::mode_label((string) $attempt->mode),
            'competencylabel' => $attempt->competencytag ? simulacro::label((string) $attempt->competencytag) : '',
            'isexam' => $isexam,
            'errormessage' => (string) ($attempt->errormessage ?? ''),
            'questionsgenerated' => (int) $attempt->questionsgenerated,
            'questionstotal' => (int) ($attempt->questionstotal ?: $saberpro->questionsperattempt),
            'elapsedsecs' => $now - (int) $attempt->timestarted,
            'servertime' => $now,
            'activesectionid' => $activesectionid,
            'sections' => $sectionsout,
            'blocks' => $blocks,
        ];
    }

    /**
     * Arma los bloques visibles del intento en el orden del examen.
     *
     * @param \stdClass $attempt
     * @param \stdClass[] $sections Modulos (vacio en practica).
     * @param \context $context
     * @return array
     */
    private static function build_blocks(\stdClass $attempt, array $sections, \context $context): array {
        global $DB;

        $records = $DB->get_records('saberpro_attempt_item', ['attemptid' => $attempt->id], 'sortorder');
        $blockrecords = $DB->get_records('saberpro_attempt_block', ['attemptid' => $attempt->id]);
        $isexam = !empty($sections);
        $completed = $attempt->status === 'completed';

        // En un examen en curso solo se ven los modulos ya iniciados; las preguntas de un modulo cerrado ya no se
        // muestran mientras sigue el examen (se revisan al final).
        if ($isexam && !$completed) {
            $visible = [];
            foreach ($sections as $section) {
                if ($section->status === grader::SECTION_ACTIVA) {
                    $visible[(int) $section->id] = true;
                }
            }
            $records = array_filter($records, static function (\stdClass $r) use ($blockrecords, $visible): bool {
                $block = $blockrecords[(int) $r->blockid] ?? null;
                return $block && isset($visible[(int) $block->sectionid]);
            });
        }
        if (empty($records)) {
            return [];
        }

        $view = new item_view($records, $blockrecords);
        $closed = [];
        foreach ($sections as $section) {
            $closed[(int) $section->id] = $section->status === grader::SECTION_CERRADA;
        }

        $evidenciaids = array_values(array_unique(array_filter(array_map(
            static fn(\stdClass $r): int => (int) $r->evidenciaid,
            $records
        ))));
        $evidencialabels = rag_orchestrator::get_evidencias_labels($evidenciaids);

        // Las preguntas de un bloque son contiguas en sortorder; sin bloque (intentos viejos) cada una es su bloque.
        $groups = [];
        $lastblockid = null;
        foreach ($records as $record) {
            $blockid = (int) $record->blockid;
            if ($blockid === 0 || $blockid !== $lastblockid) {
                $groups[] = ['blockid' => $blockid, 'records' => []];
            }
            $groups[count($groups) - 1]['records'][] = $record;
            $lastblockid = $blockid;
        }

        $codigos = [];
        foreach ($groups as $g) {
            $codigos[] = $g['blockid'] ? ($blockrecords[$g['blockid']]->recurso ?? '')
                : legacy_stimulus::recurso($view->payload($g['records'][0]));
        }
        $info = rag_orchestrator::get_recurso_info(array_filter($codigos));

        $formatters = [];
        $formatter = static function (string $tag) use (&$formatters, $context): text_formatter {
            if (!isset($formatters[$tag])) {
                $formatters[$tag] = new text_formatter($context, $tag !== '' && rag_orchestrator::competency_uses_formulas($tag));
            }
            return $formatters[$tag];
        };

        $number = 0;
        $currentsection = null;
        $blocks = [];
        foreach ($groups as $order => $g) {
            $block = $g['blockid'] ? ($blockrecords[$g['blockid']] ?? null) : null;
            $tag = (string) ($g['records'][0]->competencytag ?? $attempt->competencytag ?? '');
            $fmt = $formatter($tag);
            $sectionid = $block ? (int) $block->sectionid : 0;

            // La numeracion vuelve a empezar en cada modulo (como en el cuadernillo de cada sesion).
            if ($isexam && $sectionid !== $currentsection) {
                $currentsection = $sectionid;
                $number = 0;
            }

            if ($block) {
                $recurso = (string) $block->recurso;
                $estimulo = $view->estimulo($block);
                $tipo = (string) $block->tipo;
            } else {
                $payload = $view->payload($g['records'][0]);
                $recurso = legacy_stimulus::recurso($payload);
                $estimulo = legacy_stimulus::estimulo($payload, $recurso);
                $tipo = 'individual';
            }
            $familia = $info[$recurso]['familia'] ?? recursos::FAMILIA_SIN_ESTIMULO;
            $reviewable = !$isexam || $completed || !empty($closed[$sectionid]);

            $items = [];
            $visiblecount = 0;
            $first = 0;
            $last = 0;
            foreach ($g['records'] as $record) {
                $skipped = (bool) $record->skipped;
                $itemnumber = 0;
                if (!$skipped) {
                    $itemnumber = ++$number;
                    $visiblecount++;
                    $first = $first ?: $itemnumber;
                    $last = $itemnumber;
                }
                $items[] = self::build_item($record, $itemnumber, $evidencialabels, $fmt, $view, $reviewable, $isexam);
            }

            $blocks[] = [
                'id' => (int) ($block->id ?? 0),
                'orden' => $order + 1,
                'sectionid' => $sectionid,
                'competencytag' => $tag,
                'tipo' => $tipo,
                'recurso' => $recurso,
                'recursolabel' => $info[$recurso]['label'] ?? '',
                'familia' => $familia,
                'firstnumber' => $first,
                'lastnumber' => $last,
                'visiblecount' => $visiblecount,
                'estimulo' => self::build_estimulo($estimulo, $recurso, $fmt),
                'items' => $items,
            ];
        }

        return $blocks;
    }

    /**
     * @param \stdClass $record Fila de saberpro_attempt_item.
     * @param int $number Numero visible de la pregunta (0 si fue omitida).
     * @param array $evidencialabels
     * @param text_formatter $fmt
     * @param item_view $view
     * @param bool $reviewable Si ya se puede mostrar el resultado (practica, o modulo cerrado).
     * @param bool $isexam
     * @return array
     */
    private static function build_item(\stdClass $record, int $number, array $evidencialabels, text_formatter $fmt,
            item_view $view, bool $reviewable, bool $isexam): array {
        $payload = $view->payload($record);
        $map = $record->optionmap ?? null;
        $opciones = item_view::display_options($record, $payload);
        $chosen = (string) ($record->chosenoption ?? '');
        $hasanswer = $chosen !== '';
        $answered = !empty($record->timeanswered);
        // En practica la pregunta queda resuelta al responder; en un examen, cuando se cierra su modulo.
        $revealed = $answered && ($isexam ? $reviewable : true);
        $tag = (string) ($record->competencytag ?? '');

        return [
            'id' => (int) $record->id,
            'sortorder' => (int) $record->sortorder,
            'number' => $number,
            'skipped' => (bool) $record->skipped,
            'competencytag' => $tag,
            'competencylabel' => $tag !== '' ? simulacro::label($tag) : '',
            'evidenciaid' => (int) $record->evidenciaid,
            'evidencialabel' => $evidencialabels[(int) $record->evidenciaid]['evidencia'] ?? '',
            'enunciado' => $fmt->inline((string) ($payload['enunciado'] ?? '')),
            'opciones' => [
                'A' => $fmt->inline($opciones['A']),
                'B' => $fmt->inline($opciones['B']),
                'C' => $fmt->inline($opciones['C']),
                'D' => $fmt->inline($opciones['D']),
            ],
            'answered' => $revealed,
            'saved' => $hasanswer,
            'unanswered' => $revealed && !$hasanswer,
            'chosenoption' => $hasanswer ? item_view::to_display($map, $chosen) : '',
            'iscorrect' => $revealed ? (bool) $record->iscorrect : false,
            'retroalimentacion' => $revealed ? $fmt->block((string) ($payload['retroalimentacion'] ?? '')) : '',
            'respuestacorrecta' => $revealed ? item_view::to_display($map, (string) ($payload['respuesta_correcta'] ?? '')) : '',
        ];
    }

    /**
     * Estimulo de un bloque con TODOS los contratos presentes (vacios los que no aplican), y los textos ya
     * formateados. Nunca lanza: un dato mal formado se convierte en una lista vacia, y es el navegador
     * (simulator_ui.js + charts.js) quien decide omitir el bloque si lo que llego no alcanza para dibujar algo
     * coherente.
     *
     * @param array|null $estimulo Estimulo normalizado del bloque, o null si no lleva.
     * @param string $recurso
     * @param text_formatter $fmt
     * @return array
     */
    private static function build_estimulo(?array $estimulo, string $recurso, text_formatter $fmt): array {
        $e = $estimulo ?? [];
        $tabla = is_array($e['tabla'] ?? null) ? $e['tabla'] : [];
        $grafico = is_array($e['grafico'] ?? null) ? $e['grafico'] : [];
        $puntos = is_array($e['puntos'] ?? null) ? $e['puntos'] : [];
        $codigo = is_array($e['codigo'] ?? null) ? $e['codigo'] : [];
        $venn = is_array($e['venn'] ?? null) ? $e['venn'] : [];

        $tiene = $estimulo !== null && recursos::exists($recurso) && recursos::is_stimulus($recurso);

        return [
            'tiene' => $tiene,
            'recurso' => $recurso,
            'titulo' => $fmt->inline((string) ($e['titulo'] ?? '')),
            'contenido' => $fmt->block((string) ($e['contenido'] ?? '')),
            'tabla' => [
                'columnas' => array_map(
                    static fn($c): string => $fmt->inline((string) $c),
                    self::list($tabla['columnas'] ?? null)
                ),
                'filas' => array_map(
                    static fn($fila): array => ['celdas' => array_map(
                        static fn($c): string => $fmt->inline((string) $c),
                        self::list($fila)
                    )],
                    self::list($tabla['filas'] ?? null)
                ),
            ],
            'grafico' => [
                'etiquetas' => array_map(static fn($v): string => text_formatter::plain((string) $v), self::list($grafico['etiquetas'] ?? null)),
                'series' => array_map(static fn($serie): array => [
                    'nombre' => text_formatter::plain((string) ($serie['nombre'] ?? '')),
                    'datos' => array_map('floatval', self::list($serie['datos'] ?? null)),
                    'tipo' => (string) ($serie['tipo'] ?? ''),
                ], self::list($grafico['series'] ?? null)),
                'eje_x' => text_formatter::plain((string) ($grafico['eje_x'] ?? '')),
                'eje_y' => text_formatter::plain((string) ($grafico['eje_y'] ?? '')),
                'unidad' => text_formatter::plain((string) ($grafico['unidad'] ?? '')),
            ],
            'puntos' => [
                'series' => array_map(static fn($serie): array => [
                    'nombre' => text_formatter::plain((string) ($serie['nombre'] ?? '')),
                    'puntos' => array_map(static fn($p): array => [
                        'x' => (float) ($p['x'] ?? 0),
                        'y' => (float) ($p['y'] ?? 0),
                        'r' => (float) ($p['r'] ?? 0),
                    ], self::list($serie['puntos'] ?? null)),
                ], self::list($puntos['series'] ?? null)),
                'eje_x' => text_formatter::plain((string) ($puntos['eje_x'] ?? '')),
                'eje_y' => text_formatter::plain((string) ($puntos['eje_y'] ?? '')),
            ],
            'eventos' => array_map(static fn($ev): array => [
                'fecha' => $fmt->inline((string) ($ev['fecha'] ?? '')),
                'descripcion' => $fmt->inline((string) ($ev['descripcion'] ?? '')),
            ], self::list($e['eventos'] ?? null)),
            'codigo' => [
                'lenguaje' => text_formatter::plain((string) ($codigo['lenguaje'] ?? '')),
                // El codigo NO pasa por formato: va como texto plano y la plantilla lo escapa dentro de <pre><code>.
                'codigo' => (string) ($codigo['codigo'] ?? ''),
            ],
            'venn' => [
                'conjuntos' => array_map(static fn($v): string => text_formatter::plain((string) $v), self::list($venn['conjuntos'] ?? null)),
                'regiones' => array_map(static fn($r): array => [
                    'conjuntos' => array_map(static fn($v): string => text_formatter::plain((string) $v), self::list($r['conjuntos'] ?? null)),
                    'valor' => text_formatter::plain((string) ($r['valor'] ?? '')),
                ], self::list($venn['regiones'] ?? null)),
            ],
        ];
    }

    /**
     * Normaliza cualquier valor a una lista. Nunca lanza.
     *
     * @param mixed $value
     * @return array
     */
    private static function list($value): array {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $texto = static fn(string $desc): external_value => new external_value(PARAM_RAW, $desc, VALUE_DEFAULT, '');

        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'pending | ready | completed | error'),
            'phase' => new external_value(PARAM_ALPHA, 'design | generate | done: en que va la construccion mientras status=pending'),
            'mode' => new external_value(PARAM_ALPHA, 'diagnostico | real | final | corto | gimnasio | reto'),
            'modelabel' => $texto('nombre legible del modo'),
            'competencylabel' => $texto('competencia de una practica (vacio en un examen por modulos)'),
            'isexam' => new external_value(PARAM_BOOL, 'examen por modulos: sin retroalimentacion hasta cerrar cada modulo'),
            'errormessage' => new external_value(PARAM_TEXT, 'Detalle si status=error, o del ultimo diferimiento si status=pending', VALUE_DEFAULT, ''),
            'questionsgenerated' => new external_value(PARAM_INT, 'preguntas ya generadas y guardadas'),
            'questionstotal' => new external_value(PARAM_INT, 'preguntas del intento'),
            'elapsedsecs' => new external_value(PARAM_INT, 'segundos desde que se pidio el intento (calculado en el servidor)'),
            'servertime' => new external_value(PARAM_INT, 'hora del servidor, para que el reloj del navegador corrija su desfase'),
            'activesectionid' => new external_value(PARAM_INT, 'modulo abierto (0 si ninguno)'),
            'sections' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'id del modulo'),
                'competencytag' => new external_value(PARAM_ALPHANUMEXT, 'competencia'),
                'label' => $texto('nombre de la competencia'),
                'sortorder' => new external_value(PARAM_INT, 'orden'),
                'status' => new external_value(PARAM_ALPHA, 'pendiente | activa | cerrada'),
                'questioncount' => new external_value(PARAM_INT, 'preguntas del modulo'),
                'timelimit' => new external_value(PARAM_INT, 'segundos (0 = sin limite)'),
                'timedue' => new external_value(PARAM_INT, 'hora limite (0 si no aplica)'),
                'remaining' => new external_value(PARAM_INT, 'segundos que quedan'),
            ]), 'modulos del examen (vacio en practica)', VALUE_DEFAULT, []),
            'blocks' => new external_multiple_structure(
                new external_single_structure([
                    'id' => new external_value(PARAM_INT, 'id del bloque; 0 en un bloque virtual (intento anterior a los bloques)'),
                    'orden' => new external_value(PARAM_INT, 'posicion del bloque en el examen'),
                    'sectionid' => new external_value(PARAM_INT, 'modulo del bloque (0 en practica)'),
                    'competencytag' => new external_value(PARAM_ALPHANUMEXT, 'competencia del bloque', VALUE_DEFAULT, ''),
                    'tipo' => new external_value(PARAM_ALPHA, 'grupo | individual'),
                    'recurso' => new external_value(PARAM_ALPHANUMEXT, 'codigo del recurso del estimulo'),
                    'recursolabel' => $texto('nombre legible del recurso'),
                    'familia' => new external_value(PARAM_ALPHANUMEXT, 'sin_estimulo | texto | tabla | grafico | otros'),
                    'firstnumber' => new external_value(PARAM_INT, 'numero de la primera pregunta visible del bloque; 0 si no hay'),
                    'lastnumber' => new external_value(PARAM_INT, 'numero de la ultima pregunta visible del bloque; 0 si no hay'),
                    'visiblecount' => new external_value(PARAM_INT, 'preguntas del bloque que no fueron omitidas'),
                    'estimulo' => new external_single_structure([
                        'tiene' => new external_value(PARAM_BOOL, 'si el bloque trae un estimulo que mostrar una sola vez'),
                        'recurso' => new external_value(PARAM_ALPHANUMEXT, 'codigo del recurso'),
                        'titulo' => $texto('titulo del estimulo (HTML)'),
                        'contenido' => $texto('texto del estimulo, o la frase que presenta la tabla/grafico (HTML)'),
                        'tabla' => new external_single_structure([
                            'columnas' => new external_multiple_structure(new external_value(PARAM_RAW, 'encabezado (HTML)')),
                            'filas' => new external_multiple_structure(new external_single_structure([
                                'celdas' => new external_multiple_structure(new external_value(PARAM_RAW, 'celda (HTML)')),
                            ])),
                        ]),
                        'grafico' => new external_single_structure([
                            'etiquetas' => new external_multiple_structure(new external_value(PARAM_RAW, 'etiqueta')),
                            'series' => new external_multiple_structure(new external_single_structure([
                                'nombre' => new external_value(PARAM_RAW, 'nombre de la serie'),
                                'datos' => new external_multiple_structure(new external_value(PARAM_FLOAT, 'valor')),
                                'tipo' => new external_value(PARAM_ALPHA, 'barras | linea (solo en el combinado), o vacio', VALUE_DEFAULT, ''),
                            ])),
                            'eje_x' => new external_value(PARAM_RAW, 'titulo del eje horizontal', VALUE_DEFAULT, ''),
                            'eje_y' => new external_value(PARAM_RAW, 'titulo del eje vertical', VALUE_DEFAULT, ''),
                            'unidad' => new external_value(PARAM_RAW, 'unidad del eje vertical', VALUE_DEFAULT, ''),
                        ]),
                        'puntos' => new external_single_structure([
                            'series' => new external_multiple_structure(new external_single_structure([
                                'nombre' => new external_value(PARAM_RAW, 'nombre de la serie'),
                                'puntos' => new external_multiple_structure(new external_single_structure([
                                    'x' => new external_value(PARAM_FLOAT, 'x'),
                                    'y' => new external_value(PARAM_FLOAT, 'y'),
                                    'r' => new external_value(PARAM_FLOAT, 'tamano de la burbuja (0 si no aplica)'),
                                ])),
                            ])),
                            'eje_x' => new external_value(PARAM_RAW, 'titulo del eje horizontal', VALUE_DEFAULT, ''),
                            'eje_y' => new external_value(PARAM_RAW, 'titulo del eje vertical', VALUE_DEFAULT, ''),
                        ]),
                        'eventos' => new external_multiple_structure(new external_single_structure([
                            'fecha' => new external_value(PARAM_RAW, 'fecha o etapa (HTML)'),
                            'descripcion' => new external_value(PARAM_RAW, 'descripcion del evento (HTML)'),
                        ])),
                        'codigo' => new external_single_structure([
                            'lenguaje' => new external_value(PARAM_RAW, 'lenguaje', VALUE_DEFAULT, ''),
                            'codigo' => new external_value(PARAM_RAW, 'codigo fuente en texto plano', VALUE_DEFAULT, ''),
                        ]),
                        'venn' => new external_single_structure([
                            'conjuntos' => new external_multiple_structure(new external_value(PARAM_RAW, 'nombre del conjunto')),
                            'regiones' => new external_multiple_structure(new external_single_structure([
                                'conjuntos' => new external_multiple_structure(new external_value(PARAM_RAW, 'conjunto al que pertenece la region')),
                                'valor' => new external_value(PARAM_RAW, 'valor de la region'),
                            ])),
                        ]),
                    ]),
                    'items' => new external_multiple_structure(new external_single_structure([
                        'id' => new external_value(PARAM_INT, 'item id'),
                        'sortorder' => new external_value(PARAM_INT, 'orden'),
                        'number' => new external_value(PARAM_INT, 'numero visible de la pregunta (0 si fue omitida)'),
                        'skipped' => new external_value(PARAM_BOOL, 'si se omitio (plan B: el estimulo del bloque no se pudo dibujar)'),
                        'competencytag' => new external_value(PARAM_ALPHANUMEXT, 'competencia', VALUE_DEFAULT, ''),
                        'competencylabel' => $texto('nombre de la competencia'),
                        'evidenciaid' => new external_value(PARAM_INT, 'id de la evidencia del marco que ancla esta pregunta'),
                        'evidencialabel' => $texto('nombre legible de la evidencia'),
                        'enunciado' => new external_value(PARAM_RAW, 'la pregunta, sin el estimulo (HTML)'),
                        'opciones' => new external_single_structure([
                            'A' => new external_value(PARAM_RAW, 'opcion A (HTML)'),
                            'B' => new external_value(PARAM_RAW, 'opcion B (HTML)'),
                            'C' => new external_value(PARAM_RAW, 'opcion C (HTML)'),
                            'D' => new external_value(PARAM_RAW, 'opcion D (HTML)'),
                        ]),
                        'answered' => new external_value(PARAM_BOOL, 'si ya esta resuelta (practica: respondida; examen: modulo cerrado)'),
                        'saved' => new external_value(PARAM_BOOL, 'si tiene una opcion marcada (examen en curso)', VALUE_DEFAULT, false),
                        'unanswered' => new external_value(PARAM_BOOL, 'resuelta sin respuesta (se acabo el tiempo del modulo)', VALUE_DEFAULT, false),
                        'chosenoption' => new external_value(PARAM_ALPHA, 'opcion elegida (letra que ve el estudiante), vacio si no hay', VALUE_DEFAULT, ''),
                        'iscorrect' => new external_value(PARAM_BOOL, 'si acerto (solo valido si answered=true)'),
                        'retroalimentacion' => new external_value(PARAM_RAW, 'explicacion (HTML), vacio hasta resolver', VALUE_DEFAULT, ''),
                        'respuestacorrecta' => new external_value(PARAM_ALPHA, 'opcion correcta (letra que ve el estudiante), vacio hasta resolver', VALUE_DEFAULT, ''),
                    ])),
                ]),
                'bloques visibles del examen con sus preguntas (vacio mientras status=pending)'
            ),
        ]);
    }
}
