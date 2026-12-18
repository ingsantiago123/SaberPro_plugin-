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

/**
 * Carga inicial curada del marco de referencia (afirmaciones, evidencias) y
 * de la taxonomia de distractores.
 *
 * IMPORTANTE - esto no es contenido inventado por IA: las afirmaciones y sus
 * descripciones vienen textualmente de
 * DESARROLLO/PLugin _saberpro_ia/saber_contexto.md (que a su vez cita las
 * guias de orientacion oficiales del ICFES). Las evidencias son una primera
 * operacionalizacion editorial de esas descripciones - un punto de partida
 * razonable, no un artefacto psicometrico definitivo - pensadas para
 * revisarse y ajustarse desde manage_marco.php por alguien con la capacidad
 * local/saberpro_rag:managemarco.
 *
 * Alcance: las 3 competencias genericas de opcion multiple simple -
 * razonamiento-cuantitativo, lectura-critica, competencias-ciudadanas.
 * Comunicacion Escrita e Ingles quedan fuera (pipeline estructuralmente
 * distinto - produccion textual / cloze -, ver "Fase de extension" del
 * plan). Los modulos especificos por NBC tambien quedan fuera, por decision
 * ya documentada en el plan.
 *
 * Es seguro correrlo varias veces: no duplica si la afirmacion, el tipo de
 * distractor, o su relacion con una competencia ya existen.
 *
 * Uso: php local/saberpro_rag/cli/seed_marco.php
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');

global $DB;

// competencytags: en que competencias tiene sentido de verdad cada tipo de
// error - ANTES esta taxonomia era una sola bolsa compartida entre modulos
// sin ninguna distincion, y eso produjo distractores incoherentes en
// preguntas ya generadas (confirmado con datos reales: 9 preguntas de
// razonamiento-cuantitativo quedaron etiquetadas con
// 'lectura_literal_descontextualizada', un error de comprension lectora que
// no tiene sentido en un problema numerico). Los 4 primeros tipos son
// genuinamente genericos (aplican bien en las tres); los 2 ultimos de este
// primer bloque se restringen a donde realmente aplican. Los 7 tipos nuevos
// de abajo son una extension editorial (igual que las evidencias: un punto
// de partida razonable, no un artefacto psicometrico definitivo de
// saber_contexto.md, que solo da los 4 patrones genericos originales) -
// pensados para revisarse desde Motor RAG SaberPro - Taxonomia de
// distractores.
$comptodas = ['razonamiento-cuantitativo', 'lectura-critica', 'competencias-ciudadanas'];

$distractortipos = [
    ['sobregeneralizacion', 'Sobregeneralizacion',
        'El estudiante aplica una regla o patron valido en otro contexto a una situacion donde no corresponde, '
        . 'extendiendo una conclusion mas alla de lo que los datos realmente permiten.',
        $comptodas],
    ['sesgo_confirmacion', 'Sesgo de confirmacion',
        'El estudiante elige la opcion que confirma una intuicion o creencia previa, en vez de evaluar '
        . 'objetivamente la evidencia presentada en el enunciado.',
        $comptodas],
    ['contradiccion_parcial_premisas', 'Contradiccion parcial de las premisas',
        'El estudiante llega a una conclusion que contradice parte de las premisas o datos del enunciado, '
        . 'usualmente por pasar por alto una condicion.',
        $comptodas],
    ['error_conceptual', 'Error conceptual',
        'El estudiante confunde o aplica incorrectamente un concepto fundamental (ej. confundir media con '
        . 'mediana, o correlacion con causalidad).',
        $comptodas],
    ['lectura_literal_descontextualizada', 'Lectura literal descontextualizada',
        'El estudiante interpreta un dato o enunciado de forma literal, sin considerar el contexto que le da su '
        . 'verdadero significado.',
        ['lectura-critica', 'competencias-ciudadanas']],
    ['error_procedimental', 'Error procedimental',
        'El estudiante aplica un procedimiento o algoritmo de forma incorrecta (ej. orden de las operaciones, '
        . 'un calculo mal hecho), aunque haya identificado el metodo correcto.',
        ['razonamiento-cuantitativo']],

    // Especificos de Razonamiento Cuantitativo.
    ['error_lectura_dato_visual', 'Error de lectura de un dato visual',
        'El estudiante lee mal un dato de una tabla o grafico (confunde una fila, columna o categoria con otra, '
        . 'o lee el eje o la escala equivocada), aunque el procedimiento posterior sea correcto.',
        ['razonamiento-cuantitativo', 'lectura-critica']],
    ['confusion_unidad_escala', 'Confusion de unidad o escala',
        'El estudiante confunde la unidad de medida, el orden de magnitud o la escala de un dato (ej. miles con '
        . 'millones, un porcentaje con un valor absoluto, pesos con miles de pesos).',
        ['razonamiento-cuantitativo']],
    ['operacion_inversa', 'Aplicacion de la operacion inversa',
        'El estudiante aplica la operacion matematica opuesta a la que el problema requiere (ej. suma en vez de '
        . 'resta, multiplica en vez de divide), invirtiendo el efecto del calculo correcto.',
        ['razonamiento-cuantitativo']],

    // Especificos de Lectura Critica.
    ['confusion_opinion_hecho', 'Confusion entre opinion y hecho',
        'El estudiante trata una valoracion, opinion o postura del autor como si fuera un hecho objetivo del '
        . 'texto, o al contrario, descarta un hecho explicito por parecer una opinion.',
        ['lectura-critica', 'competencias-ciudadanas']],
    ['atribucion_erronea_voz', 'Atribucion erronea de la voz textual',
        'El estudiante atribuye una idea, postura o afirmacion a la voz equivocada dentro del texto (confunde '
        . 'al autor con un personaje, una fuente citada, o una postura que el texto en realidad refuta).',
        ['lectura-critica']],

    // Especificos de Competencias Ciudadanas.
    ['desconocimiento_normativo', 'Desconocimiento normativo o institucional',
        'El estudiante desconoce o aplica mal una norma, derecho, deber o competencia institucional concreta '
        . '(ej. confunde que rama del poder o entidad tiene una funcion especifica).',
        ['competencias-ciudadanas']],
    ['perspectiva_unica', 'Perspectiva unica',
        'El estudiante analiza el caso desde un solo punto de vista, sin considerar que otros actores legitimos '
        . 'del conflicto tienen intereses o posturas distintas e igualmente validas.',
        ['competencias-ciudadanas']],
];

$countinserted = 0;
$countrelaciones = 0;
foreach ($distractortipos as [$codigo, $nombre, $descripcion, $competenciasaplicables]) {
    $existente = $DB->get_record('local_saberpro_rag_distractor_tipo', ['codigo' => $codigo]);
    if ($existente) {
        $distractortipoid = $existente->id;
    } else {
        $record = new stdClass();
        $record->codigo = $codigo;
        $record->nombre = $nombre;
        $record->descripcion = $descripcion;
        $record->isactive = 1;
        $distractortipoid = $DB->insert_record('local_saberpro_rag_distractor_tipo', $record);
        $countinserted++;
    }

    foreach ($competenciasaplicables as $competencytag) {
        $yaexiste = $DB->record_exists('local_saberpro_rag_distractor_competencia', [
            'distractortipoid' => $distractortipoid,
            'competencytag' => $competencytag,
        ]);
        if ($yaexiste) {
            continue;
        }
        $DB->insert_record('local_saberpro_rag_distractor_competencia', (object) [
            'distractortipoid' => $distractortipoid,
            'competencytag' => $competencytag,
        ]);
        $countrelaciones++;
    }
}
mtrace("distractor_tipo: {$countinserted} nuevo(s) insertado(s), {$countrelaciones} relacion(es) de competencia nueva(s).");

// Afirmaciones y evidencias de las 3 competencias de opcion multiple del
// alcance actual (saber_contexto.md, secciones 3.1-3.3). Comunicacion
// Escrita e Ingles quedan fuera: necesitan un pipeline estructuralmente
// distinto (produccion textual / cloze), ver "Fase de extension" del plan.
$competencias = [
    [
        'competencytag' => 'razonamiento-cuantitativo',
        'afirmaciones' => [
            [
                'afirmacion' => 'Interpretacion y Representacion',
                'descripcion' => 'Exige comprender y transformar la informacion presentada en esquemas, '
                    . 'graficos o formatos cuantitativos.',
                'evidencias' => [
                    'Lee e interpreta datos presentados en tablas, graficas de barras o de lineas en '
                        . 'contextos cotidianos.',
                    'Traduce informacion cuantitativa de un formato (texto, tabla, grafico) a otro '
                        . 'equivalente.',
                    'Identifica la unidad de medida o escala relevante para interpretar correctamente un '
                        . 'dato cuantitativo.',
                ],
            ],
            [
                'afirmacion' => 'Formulacion y Ejecucion',
                'descripcion' => 'Requiere disenar estrategias de solucion y ejecutar algoritmos en '
                    . 'problemas practicos.',
                'evidencias' => [
                    'Selecciona la operacion o el procedimiento matematico adecuado para resolver un '
                        . 'problema con datos porcentuales, de proporcionalidad o de conteo.',
                    'Ejecuta correctamente un calculo de varios pasos (ej. descuentos sucesivos, repartos '
                        . 'proporcionales, promedios ponderados).',
                    'Formula una estrategia de solucion adecuada para un problema de contexto financiero o '
                        . 'social (presupuestos, tasas, escalas).',
                ],
            ],
            [
                'afirmacion' => 'Argumentacion',
                'descripcion' => 'Evalua la habilidad para validar o refutar procedimientos, justificar '
                    . 'soluciones y argumentar sobre la plausibilidad de un resultado cuantitativo.',
                'evidencias' => [
                    'Evalua si un resultado numerico es razonable dado el contexto del problema.',
                    'Identifica el error conceptual detras de un procedimiento incorrecto (ej. sumar '
                        . 'porcentajes en vez de aplicarlos sucesivamente).',
                    'Justifica por que un procedimiento matematico es valido o invalido para resolver un '
                        . 'problema especifico.',
                ],
            ],
        ],
    ],
    [
        'competencytag' => 'lectura-critica',
        'afirmaciones' => [
            [
                'afirmacion' => 'Identificar y entender contenidos locales',
                'descripcion' => 'Comprender el significado explicito de palabras, frases, elementos '
                    . 'gramaticales y conectores en el nivel microtextual.',
                'evidencias' => [
                    'Identifica el significado de una palabra o expresion a partir del contexto en que '
                        . 'aparece.',
                    'Reconoce la funcion de un conector (sin embargo, por lo tanto, ademas) dentro de una '
                        . 'oracion o parrafo.',
                    'Distingue entre informacion explicita en el texto y una interpretacion de esa '
                        . 'informacion.',
                ],
            ],
            [
                'afirmacion' => 'Comprender la articulacion de las partes de un texto',
                'descripcion' => 'Decodificar las relaciones semanticas entre oraciones y parrafos, '
                    . 'identificar la tesis, la estructura argumentativa, la funcion de la sintesis y la '
                    . 'coherencia global.',
                'evidencias' => [
                    'Identifica la idea principal o tesis de un parrafo o texto breve.',
                    'Reconoce la relacion logica entre dos o mas parrafos de un texto (causa-efecto, '
                        . 'comparacion, contraste).',
                    'Identifica la funcion de un fragmento dentro de la estructura global del texto '
                        . '(introduccion, ejemplo, conclusion).',
                ],
            ],
            [
                'afirmacion' => 'Reflexionar criticamente a partir de un texto',
                'descripcion' => 'Distinguir supuestos implicitos, evaluar la validez logica de las '
                    . 'premisas, detectar sesgos, analizar estrategias retoricas y tomar una postura '
                    . 'informada.',
                'evidencias' => [
                    'Distingue un hecho de una opinion dentro de un texto argumentativo.',
                    'Identifica un supuesto que el autor da por cierto sin justificarlo explicitamente.',
                    'Evalua si una conclusion se sostiene logicamente a partir de las premisas presentadas '
                        . 'en el texto.',
                ],
            ],
        ],
    ],
    [
        'competencytag' => 'competencias-ciudadanas',
        'afirmaciones' => [
            [
                'afirmacion' => 'Conocimientos Constitucionales',
                'descripcion' => 'Aborda el dominio de los derechos fundamentales y la estructura del '
                    . 'Estado colombiano.',
                'evidencias' => [
                    'Identifica un derecho fundamental consagrado en la Constitucion Politica de Colombia '
                        . 'aplicable a una situacion concreta.',
                    'Reconoce la funcion o competencia de una rama o entidad del Estado colombiano (ej. '
                        . 'Congreso, Corte Constitucional, Personeria).',
                ],
            ],
            [
                'afirmacion' => 'Multiperspectivismo',
                'descripcion' => 'Evalua la capacidad de analizar un conflicto social distinguiendo las '
                    . 'posturas, necesidades e intereses de los distintos actores involucrados.',
                'evidencias' => [
                    'Distingue los intereses o necesidades de distintos actores involucrados en un '
                        . 'conflicto social descrito en un caso.',
                    'Reconoce que una misma situacion puede interpretarse de forma distinta segun la '
                        . 'posicion del actor que la analiza.',
                ],
            ],
            [
                'afirmacion' => 'Pensamiento Sistemico',
                'descripcion' => 'Indaga por la habilidad para identificar como interactuan las '
                    . 'dimensiones sociales, economicas, ambientales y politicas en una problematica '
                    . 'concreta.',
                'evidencias' => [
                    'Identifica como un cambio en una dimension (economica, social, ambiental) afecta a '
                        . 'otra dimension dentro de una problematica descrita.',
                    'Reconoce relaciones de causa y efecto entre distintos factores de un problema social '
                        . 'o comunitario.',
                ],
            ],
            [
                'afirmacion' => 'Argumentacion',
                'descripcion' => 'Analiza la capacidad de juzgar la validez de discursos publicos e '
                    . 'identificar sesgos o prejuicios.',
                'evidencias' => [
                    'Evalua si un argumento presentado en un discurso publico es valido o contiene una '
                        . 'falacia.',
                    'Identifica un sesgo o prejuicio en un texto de opinion o discurso.',
                ],
            ],
        ],
    ],
];

$totalafirmaciones = 0;
$totalevidencias = 0;

foreach ($competencias as $competencia) {
    $competencytag = $competencia['competencytag'];
    $orden = 0;

    foreach ($competencia['afirmaciones'] as $data) {
        $orden++;

        $existente = $DB->get_record('local_saberpro_rag_marco_afirmacion', [
            'competencytag' => $competencytag,
            'afirmacion' => $data['afirmacion'],
        ]);

        if ($existente) {
            $afirmacionid = $existente->id;
        } else {
            $record = new stdClass();
            $record->competencytag = $competencytag;
            $record->afirmacion = $data['afirmacion'];
            $record->descripcion = $data['descripcion'];
            $record->orden = $orden;
            $record->usermodified = 2;
            $record->timecreated = time();
            $record->timemodified = time();
            $afirmacionid = $DB->insert_record('local_saberpro_rag_marco_afirmacion', $record);
            $totalafirmaciones++;
        }

        foreach ($data['evidencias'] as $evidenciatexto) {
            $yaexiste = $DB->record_exists('local_saberpro_rag_marco_evidencia', [
                'afirmacionid' => $afirmacionid,
                'evidencia' => $evidenciatexto,
            ]);
            if ($yaexiste) {
                continue;
            }
            $record = new stdClass();
            $record->afirmacionid = $afirmacionid;
            $record->evidencia = $evidenciatexto;
            $record->descripcion = null;
            $record->usermodified = 2;
            $record->timecreated = time();
            $record->timemodified = time();
            $DB->insert_record('local_saberpro_rag_marco_evidencia', $record);
            $totalevidencias++;
        }
    }

    mtrace("marco cargado para {$competencytag}.");
}

mtrace("Total: {$totalafirmaciones} afirmacion(es) y {$totalevidencias} evidencia(s) nueva(s) insertada(s).");
mtrace('Listo. Revisa y ajusta el contenido en Motor RAG SaberPro - Marco de referencia si hace falta.');
