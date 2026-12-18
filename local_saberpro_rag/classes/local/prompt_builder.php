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

namespace local_saberpro_rag\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Arma los prompts de las dos llamadas a la IA: el diseno del examen y la
 * generacion de un paquete de bloques.
 *
 * Reemplaza el bloque de reglas fijo que vivia dentro de gemini_client (y que
 * sesgaba el resultado: ofrecia solo tres tipos de estimulo, con barras
 * primero, y un ejemplo de "ventas mensuales"). Ahora el prompt lo compone
 * este objeto con tres capas:
 *  1. Reglas comunes (clave unica, distractores, neutralidad, evidencia).
 *  2. Una seccion por bloque con la guia de SU recurso - solo de los recursos
 *     que el esqueleto asigno a esta llamada, nunca el catalogo completo.
 *  3. Las reglas de formulas SOLO si el agente tiene habilitada esa capacidad.
 *
 * Las instrucciones propias del agente (system prompt y plantilla de tarea)
 * van primero, y las de los bloques mandan sobre ellas en todo lo que sea el
 * tipo de estimulo, su largo o cuantas preguntas comparten texto: los prompts
 * guardados de los agentes se escribieron para el formato anterior ("un texto
 * por pregunta", "nunca tablas ni graficos") y no se sobrescriben.
 *
 * Todo el texto va en espanol sin tildes (convencion del proyecto) y sin
 * ejemplos concretos de contexto: un ejemplo dentro del prompt se convierte
 * en el tema de la mitad de las preguntas.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class prompt_builder {

    /**
     * Prompt de la llamada de generacion de un paquete de bloques.
     *
     * @param string $systemprompt Instrucciones generales del agente.
     * @param string $userprompt Plantilla de tarea del agente.
     * @param array $bloques Lista de bloques de la llamada; cada uno con: indice (1..n dentro de la llamada), recurso,
     *              tipo, cantidad, plan[tema, descripcion_estimulo, preguntas[evidencia_id, intencion]],
     *              contexto (texto RAG ya armado, opcional).
     * @param array $evidencias id => ['texto' => evidencia, 'afirmacion' => nombre, 'enfoque' => como se ve la
     *              afirmacion en el nivel del examen] (las que aparecen en los planes). Tambien se admite id => texto.
     * @param array $distractortipos Lista de ['codigo', 'descripcion'] activa para la competencia.
     * @param bool $formulas Si el agente tiene la capacidad de formulas.
     * @param array $exclusiones ['enunciados' => string[], 'temas' => string[]] ya usados en el intento.
     * @param string[] $correcciones Errores de una validacion anterior de estos mismos bloques (reintento).
     * @param string $nivel Nivel del examen (niveles::TYT | niveles::PRO).
     * @param array|null $perfil Fila del perfil del agente para el nivel (local_saberpro_rag_agent_nivel) o null.
     * @return string
     */
    public static function generacion(string $systemprompt, string $userprompt, array $bloques, array $evidencias,
            array $distractortipos, bool $formulas, array $exclusiones = [], array $correcciones = [],
            string $nivel = niveles::PRO, ?array $perfil = null): string {
        $nivel = niveles::normalize($nivel);

        $partes = [];
        $partes[] = trim($systemprompt);
        $partes[] = trim($userprompt);
        $partes[] = self::perfil_examen($nivel, $perfil);
        $partes[] = self::reglas_comunes($formulas);

        $taxonomia = implode("\n", array_map(
            static fn(array $d): string => "- {$d['codigo']}: {$d['descripcion']}"
                . ($d['codigo'] === item_auditor::TIPO_VISUAL ? ' (usalo SOLO en bloques que llevan tabla o grafico)' : ''),
            $distractortipos
        ));
        $partes[] = "Taxonomia de tipos de error para los distractores:\n{$taxonomia}";

        $exclusion = self::exclusiones($exclusiones);
        if ($exclusion !== '') {
            $partes[] = $exclusion;
        }

        $n = count($bloques);
        $partes[] = "PRECEDENCIA: las indicaciones de cada bloque de abajo (recurso, tema, cantidad de preguntas y largo "
            . "del estimulo) mandan sobre cualquier instruccion anterior que hable del tipo de estimulo, de su "
            . "longitud o de cuantas preguntas comparten un texto.";

        $partes[] = "El examen se organiza en BLOQUES. Un bloque es un grupo de preguntas que comparten UN MISMO estimulo "
            . "(un texto, una tabla, un grafico...) o una pregunta individual. Genera EXACTAMENTE {$n} bloque(s), en el "
            . "mismo orden y con el mismo 'indice' que se indica.";

        foreach ($bloques as $bloque) {
            $partes[] = self::seccion_bloque($bloque, $evidencias, $nivel, $perfil);
        }

        if (!empty($correcciones)) {
            $partes[] = "CORRECCION: en un intento anterior estos bloques salieron con errores. Corrigelos:\n- "
                . implode("\n- ", $correcciones);
        }

        $partes[] = 'Responde solo con el JSON solicitado.';

        return implode("\n\n", array_filter($partes, static fn(string $p): bool => $p !== ''));
    }

    /**
     * Reglas que aplican a todas las preguntas, sin importar el recurso.
     *
     * @param bool $formulas
     * @return string
     */
    private static function reglas_comunes(bool $formulas): string {
        $sentinel = \local_saberpro_rag\api\gemini_client::NO_ERROR_SENTINEL;
        $reglas = "Reglas obligatorias para cada pregunta:\n"
            . "1. Unicidad de la clave: exactamente una opcion es verdaderamente correcta; las otras tres son "
            . "plausibles pero claramente descartables bajo un analisis riguroso. Antes de entregar cada pregunta "
            . "comprueba una por una que ningun distractor pueda defenderse tambien como correcto segun el "
            . "estimulo: si dos opciones se sostienen, cambia el distractor.\n"
            . "2. Los distractores reflejan patrones de error cognitivo reales de estudiantes, no errores "
            . "inverosimiles o absurdos: tipifica cada uno con la taxonomia de arriba. Los tres distractores de una "
            . "pregunta tienen tipos de error DISTINTOS entre si: una pregunta nunca repite el tipo.\n"
            . "3. Neutralidad: enunciados y estimulos se mantienen al margen de sesgos politicos, partidistas, "
            . "religiosos u ofensivos.\n"
            . "4. Cada pregunta evalua la evidencia que se le asigna en su bloque (campo evidencia_id): no la cambies.\n"
            . "5. En tipo_errores asigna a cada opcion incorrecta el codigo de la taxonomia que mejor describe el "
            . "error que representa; a la opcion correcta asignale \"{$sentinel}\".\n"
            . "6. El enunciado contiene SOLO la pregunta: nunca repitas ni resumas el estimulo dentro del enunciado.\n"
            . "7. Las preguntas de un mismo bloque se responden con el mismo estimulo, son independientes entre si "
            . "(ninguna da la respuesta de otra) y cada una explora algo distinto del estimulo.\n"
            . "8. Los datos del estimulo y lo que preguntan las preguntas deben ser coherentes: todo calculo o "
            . "lectura debe poder verificarse con los datos que muestra el estimulo.\n"
            . '9. ' . self::regla_ortografia() . "\n"
            . "10. Opciones equilibradas: las cuatro opciones tienen una longitud, una estructura gramatical y un "
            . "nivel de detalle parecidos (la diferencia de largo entre la mas larga y la mas corta no pasa de la "
            . "mitad). La opcion correcta NO debe ser la mas larga, ni la mas detallada, ni la unica con matices o "
            . "salvedades: redacta los distractores con el mismo cuidado y el mismo detalle que la clave. Cada "
            . "opcion completa el enunciado de forma gramatical (mismo genero, numero y tiempo verbal).\n"
            . "11. Opciones concretas y excluyentes: nunca uses \"todas las anteriores\", \"ninguna de las "
            . "anteriores\", \"A y C\", \"ambas\" ni \"no se puede determinar\"; dos opciones no pueden decir lo "
            . "mismo con otras palabras.\n"
            . "12. Distractores funcionales: cada distractor es la opcion que elegiria un estudiante que comete "
            . "EXACTAMENTE el error de su tipo y suena tan razonable como la clave. Nunca uno absurdo, ajeno al tema "
            . "del estimulo o que lo contradiga de forma evidente. Un distractor puede afirmar algo que el estimulo "
            . "si dice pero que no responde lo que se pregunta (verdadero pero irrelevante).\n"
            . "13. Retroalimentacion sin letras: explica por que la clave es correcta y por que los distractores no lo "
            . "son refiriendote al CONTENIDO de cada opcion (\"la que suma los porcentajes...\"), nunca a su letra ni "
            . "a su posicion (nada de \"la opcion B\", \"la primera\" o \"las opciones A y C\"): las opciones se "
            . "reordenan antes de mostrarse y una letra citada quedaria apuntando a otra opcion.";

        if ($formulas) {
            $reglas .= "\n\nFormulas: puedes escribir expresiones matematicas en LaTeX dentro de los textos, "
                . "enunciados, opciones, retroalimentacion y celdas de tabla. Usa \\( ... \\) para una formula dentro "
                . "de una frase y \\[ ... \\] para una formula en linea aparte. Usa LaTeX solo cuando aporte "
                . "claridad (fracciones, potencias, raices, sumatorias, desigualdades); los numeros simples, los "
                . "porcentajes, las unidades y las palabras con tilde van como texto normal, fuera de los delimitadores. "
                . "No uses los delimitadores \$...\$ ni \$\$...\$\$. Reglas estrictas: (a) toda expresion con LaTeX "
                . "(\\times, \\frac, \\sqrt, \\cdot, ^, _) va COMPLETA dentro de un solo par \\( ... \\), tambien en las "
                . "opciones de respuesta: una opcion que es una operacion se escribe entera, por ejemplo "
                . "\\( \\frac{2.500.000}{5.000} + 800 \\) o \\( 120000 \\times 0{,}85 \\times 1{,}05 \\); nunca dejes "
                . "\\frac, \\times, \\sqrt, ^ o _ sueltos fuera de los delimitadores ni pongas un \\( ... \\) dentro de "
                . "otro; (b) escribe cada barra invertida una sola vez, sin duplicarla; (c) la coma decimal se escribe "
                . "entre llaves (0{,}85) SOLO dentro de \\( ... \\): en el texto normal usa la coma de siempre y sin "
                . "barras (0,85, 15%, \"\$120.000\"); (d) una formula lleva solo matematica y debe ser corta: las frases "
                . "van como texto normal, fuera de \\( \\) y nunca dentro de \\text{...} (una formula no se parte en "
                . "varias lineas y una frase larga dentro de ella se sale de la pantalla del celular); si una opcion es "
                . "una fraccion con nombres, usa nombres de una o dos palabras; una opcion de respuesta que es una "
                . "frase se escribe como texto normal.";
        }

        return $reglas;
    }

    /**
     * Regla de ortografia comun al diseno y a la generacion.
     *
     * Los caracteres con tilde van con escapes \u{...} de PHP: el archivo sigue sin tildes (convencion del proyecto)
     * y el modelo recibe los caracteres reales como ejemplo positivo. A proposito NO se le muestran las formas rotas
     * que se quieren evitar (secuencias escapadas o codificadas): mostrarlas como ejemplo de lo que no debe hacer las
     * inducia, y en un intento real salieron enunciados con cada letra con tilde cambiada por un "3" ("promoci3n",
     * "3cu3l"). Si el modelo igual dana el texto, recurso_validator lo detecta y el bloque se pide de nuevo.
     *
     * @return string
     */
    private static function regla_ortografia(): string {
        $caracteres = "\u{e1} \u{e9} \u{ed} \u{f3} \u{fa} \u{fc} \u{f1} \u{bf} \u{a1}";
        $ejemplo = "\u{bf}Cu\u{e1}l es la funci\u{f3}n que cumple el \u{fa}ltimo p\u{e1}rrafo seg\u{fa}n el texto?";
        return "Redacta en espanol neutro con ortografia correcta: escribe las tildes, la eñe y los signos de apertura "
            . "como caracteres normales del texto ({$caracteres}), igual que en \"{$ejemplo}\". Aplica a todos los "
            . "campos que devuelves (temas, intenciones, estimulos, enunciados, opciones y retroalimentacion), aunque "
            . "estas instrucciones esten escritas sin tildes. Nunca reemplaces una letra por un numero ni por otro "
            . "simbolo.";
    }

    /** @var string[] Palancas de dificultad por banda cuando el perfil del agente no las define. */
    const DIFICULTAD_GENERICA = [
        1 => 'una sola operacion de lectura o de calculo, datos explicitos y sin ruido; los distractores reflejan '
            . 'errores simples.',
        2 => 'dos pasos, o dos partes del material que hay que relacionar; puede haber algun dato que no se necesita; '
            . 'los distractores son plausibles.',
        3 => 'varios pasos o integracion de varias partes del material, datos irrelevantes o informacion que no se '
            . 'declara de forma explicita; los distractores son muy plausibles y solo se descartan con un analisis '
            . 'completo.',
    ];

    /**
     * Encabezado del nivel del examen: poblacion, contexto, demanda cognitiva y como se entiende la dificultad. Es lo
     * que hace que un examen TyT y uno Pro salgan distintos con las mismas reglas.
     *
     * @param string $nivel
     * @param array|null $perfil Fila de local_saberpro_rag_agent_nivel (contexto, demanda, evitar) o null.
     * @return string
     */
    private static function perfil_examen(string $nivel, ?array $perfil): string {
        $lineas = ['NIVEL DEL EXAMEN - ' . niveles::poblacion($nivel)];

        foreach (['contexto' => 'Contexto y registro del nivel', 'demanda' => 'Demanda cognitiva del nivel',
                'evitar' => 'Evita en este nivel'] as $campo => $titulo) {
            $texto = trim((string) ($perfil[$campo] ?? ''));
            if ($texto !== '') {
                $lineas[] = "{$titulo}: {$texto}";
            }
        }

        $lineas[] = 'Cada pregunta trae una DIFICULTAD objetivo (basica, media o alta) y un nivel cognitivo. La '
            . 'dificultad es RELATIVA a este nivel: una pregunta alta de ' . niveles::nombre_prompt(niveles::TYT)
            . ' sigue siendo de ese nivel (material y tareas cercanos al trabajo, sin volverla de '
            . niveles::nombre_prompt(niveles::PRO) . ') y una basica de ' . niveles::nombre_prompt(niveles::PRO) . ' sigue siendo de '
            . 'material denso. Para subir la dificultad aumenta la cantidad de premisas o datos que hay que tener '
            . 'presentes a la vez, agrega datos verdaderos pero irrelevantes, presenta la informacion de forma no '
            . 'lineal y complica la sintaxis; para bajarla, haz lo contrario. Nunca subas la dificultad volviendo '
            . 'ambigua la pregunta ni con opciones absurdas.';

        return implode("\n", $lineas);
    }

    /**
     * Normaliza la informacion de una evidencia (admite el formato viejo id => texto).
     *
     * @param mixed $info
     * @return array ['texto', 'afirmacion', 'enfoque']
     */
    private static function info_evidencia($info): array {
        if (!is_array($info)) {
            return ['texto' => trim((string) $info), 'afirmacion' => '', 'enfoque' => ''];
        }
        return [
            'texto' => trim((string) ($info['texto'] ?? '')),
            'afirmacion' => trim((string) ($info['afirmacion'] ?? '')),
            'enfoque' => trim((string) ($info['enfoque'] ?? '')),
        ];
    }

    /**
     * Seccion de un bloque: que recurso lleva, de que trata y que evalua cada pregunta.
     *
     * @param array $bloque
     * @param array $evidencias id => ['texto', 'afirmacion', 'enfoque'] (o id => texto)
     * @param string $nivel
     * @param array|null $perfil Perfil del agente para el nivel.
     * @return string
     */
    private static function seccion_bloque(array $bloque, array $evidencias, string $nivel = niveles::PRO,
            ?array $perfil = null): string {
        $recurso = $bloque['recurso'];
        $cantidad = (int) $bloque['cantidad'];
        $plan = $bloque['plan'] ?? [];
        $stimulus = recursos::is_stimulus($recurso);

        $tipo = $bloque['tipo'] === exam_blueprint::TIPO_GRUPO
            ? "grupo de {$cantidad} preguntas que comparten el estimulo"
            : 'pregunta individual';

        $lineas = [];
        $lineas[] = "BLOQUE {$bloque['indice']} - {$tipo} - recurso: {$recurso}";

        if ($stimulus) {
            $lineas[] = "El campo estimulo.recurso de este bloque debe ser exactamente \"{$recurso}\". El estimulo se "
                . "entrega UNA sola vez en el bloque; las preguntas no lo repiten.";
        } else {
            $lineas[] = "Este bloque NO lleva estimulo: deja vacio el objeto 'estimulo'. Toda la informacion para "
                . "resolver la pregunta va dentro del enunciado.";
        }

        $tema = trim((string) ($plan['tema'] ?? ''));
        $lineas[] = $tema !== ''
            ? "Tema: {$tema}"
            : 'Tema: elige un tema concreto y especifico, distinto del de los demas bloques.';

        $descripcion = trim((string) ($plan['descripcion_estimulo'] ?? ''));
        if ($descripcion !== '' && $stimulus) {
            $lineas[] = "Que debe mostrar el estimulo: {$descripcion}";
        }

        $palabras = niveles::palabras_pedidas(niveles::palabras($nivel, $perfil, $cantidad));
        $lineas[] = 'Guia del recurso:';
        $lineas[] = '  ' . str_replace("\n", "\n  ", recursos::guia_prompt($recurso, $cantidad, $palabras));

        if (!empty($bloque['contexto'])) {
            $lineas[] = trim($bloque['contexto']);
        }

        // Palancas de dificultad de las bandas que aparecen en este bloque (las de este nivel, no las del otro).
        $preguntas = array_values($plan['preguntas'] ?? []);
        $bandas = [];
        foreach ($preguntas as $pregunta) {
            if (!empty($pregunta['dificultad'])) {
                $bandas[(int) $pregunta['dificultad']] = true;
            }
        }
        ksort($bandas);
        if ($bandas) {
            $lineas[] = 'Guia de dificultad de este nivel:';
            foreach (array_keys($bandas) as $banda) {
                $texto = trim((string) ($perfil['dif' . $banda] ?? ''));
                if ($texto === '') {
                    $texto = self::DIFICULTAD_GENERICA[$banda];
                }
                // Si el texto del perfil ya empieza con el nombre de la banda ("Media: ...") no se repite.
                $lineas[] = '  - ' . (preg_match('/^(basica|media|alta)\b/i', \core_text::specialtoascii($texto))
                    ? $texto : ucfirst(niveles::banda_nombre($banda)) . ': ' . $texto);
            }
        }

        $lineas[] = "Preguntas de este bloque (genera exactamente {$cantidad}):";
        foreach ($preguntas as $k => $pregunta) {
            $id = (int) ($pregunta['evidencia_id'] ?? 0);
            $info = self::info_evidencia($evidencias[$id] ?? '');
            $linea = '  ' . ($k + 1) . ') evidencia_id ' . $id
                . ($info['texto'] !== '' ? " (\"{$info['texto']}\")" : '');
            if ($info['afirmacion'] !== '') {
                $linea .= ". Afirmacion: {$info['afirmacion']}";
                if ($info['enfoque'] !== '') {
                    $linea .= '. En ' . niveles::nombre_prompt($nivel) . ': ' . rtrim($info['enfoque'], '. ');
                }
            }
            if (!empty($pregunta['dificultad'])) {
                $bloom = (string) ($pregunta['bloom'] ?? niveles::bloom($nivel, (int) $pregunta['dificultad']));
                $linea .= '. Dificultad: ' . niveles::banda_nombre((int) $pregunta['dificultad']) . '. Nivel cognitivo: '
                    . $bloom . ' (' . niveles::bloom_descripcion($bloom) . ')';
            }
            $intencion = trim((string) ($pregunta['intencion'] ?? ''));
            if ($intencion !== '') {
                $linea .= ". Intencion: {$intencion}";
            }
            $lineas[] = $linea;
        }

        return implode("\n", $lineas);
    }

    /**
     * @param array $exclusiones ['enunciados' => string[], 'temas' => string[]]
     * @return string
     */
    private static function exclusiones(array $exclusiones): string {
        $enunciados = array_values(array_filter($exclusiones['enunciados'] ?? []));
        $temas = array_values(array_filter($exclusiones['temas'] ?? []));
        if (empty($enunciados) && empty($temas)) {
            return '';
        }

        $texto = 'IMPORTANTE - no repitas: este examen se genera por partes y ya existen preguntas de las anteriores.';
        if ($enunciados) {
            $texto .= "\nNo generes ninguna pregunta igual ni una version apenas reformulada de estas (mismo "
                . "enunciado, o el mismo contexto con las cifras cambiadas):\n- " . implode("\n- ", $enunciados);
        }
        if ($temas) {
            $texto .= "\nTemas de estimulo ya usados (elige temas distintos):\n- " . implode("\n- ", $temas);
        }
        return $texto;
    }

    /**
     * Prompt de la llamada de diseno: la IA propone tema, descripcion del
     * estimulo y evidencia por pregunta para un esqueleto ya decidido.
     *
     * @param string $systemprompt Instrucciones generales del agente (para conservar el dominio).
     * @param string $competencia Nombre legible de la competencia.
     * @param array $esqueleto Bloques: orden, tipo, recurso, cantidad y, si se asigno, dificultades (banda por pregunta).
     * @param array $evidencias Lista de ['id', 'texto', 'prioritaria', 'afirmacion'?, 'peso'?, 'enfoque'?].
     * @param bool $formulas
     * @param string $nivel Nivel del examen (niveles::TYT | niveles::PRO).
     * @param array|null $perfil Perfil del agente para el nivel.
     * @return string
     */
    public static function diseno(string $systemprompt, string $competencia, array $esqueleto, array $evidencias,
            bool $formulas, string $nivel = niveles::PRO, ?array $perfil = null): string {
        $nivel = niveles::normalize($nivel);
        $total = array_sum(array_column($esqueleto, 'cantidad'));
        $n = count($esqueleto);

        $partes = [];
        $partes[] = trim($systemprompt);
        $partes[] = self::perfil_examen($nivel, $perfil);
        $partes[] = "TAREA ACTUAL: disenar la estructura de un examen " . niveles::nombre_prompt($nivel) . " de {$total} "
            . "preguntas de la competencia \"{$competencia}\", organizado en {$n} bloques. Aun NO redactes las "
            . "preguntas: solo define de que trata cada bloque y que evidencia evalua cada pregunta.";

        $lista = [];
        foreach ($esqueleto as $bloque) {
            $descripcion = $bloque['tipo'] === exam_blueprint::TIPO_GRUPO
                ? "grupo de {$bloque['cantidad']} preguntas que comparten el estimulo"
                : 'pregunta individual';
            $linea = "{$bloque['orden']}) {$descripcion} - recurso: {$bloque['recurso']}";
            if (!empty($bloque['dificultades'])) {
                $partes_dif = [];
                foreach (array_values($bloque['dificultades']) as $k => $banda) {
                    $bloom = niveles::bloom($nivel, (int) $banda);
                    $partes_dif[] = 'pregunta ' . ($k + 1) . ': dificultad ' . niveles::banda_nombre((int) $banda)
                        . ' (' . $bloom . ')';
                }
                $linea .= ' - ' . implode('; ', $partes_dif);
            }
            $lista[] = $linea;
        }
        $partes[] = "Bloques del examen (la estructura, el recurso y la dificultad de cada pregunta YA estan decididos, no "
            . "los cambies):\n" . implode("\n", $lista);

        $usados = array_values(array_unique(array_column($esqueleto, 'recurso')));
        $guias = [];
        foreach ($usados as $codigo) {
            $guias[] = "- {$codigo}: " . str_replace("\n", "\n  ", recursos::guia_prompt($codigo));
        }
        $partes[] = "Guia de los recursos asignados:\n" . implode("\n", $guias);

        $hayPesos = (bool) array_filter($evidencias, static fn(array $e): bool => !empty($e['peso']));
        $listaevidencias = implode("\n", array_map(
            static function (array $e) use ($nivel): string {
                $linea = "- id {$e['id']}"
                    . (!empty($e['prioritaria']) ? ' [PRIORITARIA - el estudiante ha fallado aqui antes]' : '')
                    . ": {$e['texto']}";
                if (!empty($e['afirmacion'])) {
                    $linea .= " (afirmacion: {$e['afirmacion']}"
                        . (!empty($e['peso']) ? ", peso {$e['peso']} %" : '') . ')';
                }
                if (!empty($e['enfoque'])) {
                    $linea .= '. En ' . niveles::nombre_prompt($nivel) . ': ' . rtrim($e['enfoque'], '. ');
                }
                return $linea;
            },
            $evidencias
        ));
        $partes[] = "Evidencias disponibles (cada pregunta evalua exactamente una):\n{$listaevidencias}";

        $reglas = "Para cada bloque devuelve:\n"
            . "- indice: el numero del bloque.\n"
            . "- tema: un tema concreto y especifico del estimulo (5 a 14 palabras), pensado para que un estimulo de "
            . "ese recurso tenga sentido. Nada de temas genericos.\n"
            . "- descripcion_estimulo: una o dos frases que describen que debe mostrar el estimulo (que datos, que "
            . "situacion, que idea central), sin escribirlo completo.\n"
            . "- preguntas: una entrada por pregunta del bloque, con evidencia_id (de la lista) e intencion (una "
            . "frase: que debe hacer el estudiante con el estimulo).\n\n"
            . "Reglas del diseno:\n"
            . "1. Cubre primero las evidencias marcadas [PRIORITARIA] y reparte el resto "
            . ($hayPesos
                ? "segun el peso de cada afirmacion (las afirmaciones con mayor peso reciben mas preguntas).\n"
                : "de forma equilibrada entre todas las evidencias.\n")
            . "2. En un mismo bloque procura evidencias distintas y que las preguntas exploren partes distintas del "
            . "estimulo.\n"
            . "3. Los temas deben ser distintos entre si: varia el ambito (salud, ambiente, educacion, economia "
            . "familiar, deporte, tecnologia, comunidad, ciencia, trabajo...) y no repitas un mismo contexto en dos "
            . "bloques.\n"
            . "4. El tema debe ser coherente con el recurso: un dato de un grafico debe poder medirse o contarse, una "
            . "linea de tiempo necesita hechos ordenados, un fragmento de codigo necesita un problema de programacion.\n"
            . "5. El tema y la intencion de cada pregunta deben permitir su dificultad y su nivel cognitivo: para una "
            . "dificultad alta, un tema y una intencion que admitan varios pasos, datos de ruido o un argumento por "
            . "evaluar; para una basica, un tema y una intencion directos. Ajusta el registro y el ambito al nivel "
            . niveles::nombre_prompt($nivel) . ".\n"
            . '6. ' . self::regla_ortografia();

        if ($formulas) {
            $reglas .= "\n7. Este agente puede usar formulas matematicas: cuando el bloque lo pida, deja claro en la "
                . "intencion que se espera un calculo o una relacion algebraica.";
        }
        $partes[] = $reglas;

        $partes[] = "Devuelve exactamente {$n} bloque(s), con indice del 1 al {$n}, y responde solo con el JSON solicitado.";

        return implode("\n\n", array_filter($partes, static fn(string $p): bool => $p !== ''));
    }

    /**
     * Prompt de verificacion de claves: la IA resuelve las preguntas SIN ver la clave declarada. Si su respuesta no
     * coincide, o si dice que hay mas de una opcion defendible, la clave es dudosa (fase 4 del documento: la clave
     * debe ser univoca e incontrovertible).
     *
     * @param array $items Lista de ['id' => int, 'estimulo' => string, 'enunciado' => string, 'opciones' => [A..D]].
     * @return string
     */
    public static function verificacion(array $items): string {
        $partes = [];
        $partes[] = 'Eres un revisor de un examen de seleccion multiple de Estado de Colombia. Resuelve cada pregunta '
            . 'usando SOLO el material que se indica y tu razonamiento; no hay respuestas previas. Para cada pregunta '
            . 'devuelve: id (el numero de la pregunta), opcion (la letra de la UNICA opcion que consideras correcta) '
            . 'y ambigua (true si dos o mas opciones pueden defenderse como correctas segun el material, o si ninguna '
            . 'lo es; false en caso contrario). Si haces calculos, hazlos con cuidado antes de responder.';

        foreach ($items as $item) {
            $lineas = ['PREGUNTA ' . (int) $item['id']];
            $estimulo = trim((string) ($item['estimulo'] ?? ''));
            if ($estimulo !== '') {
                $lineas[] = "Material:\n{$estimulo}";
            }
            $lineas[] = 'Enunciado: ' . trim(strip_tags((string) $item['enunciado']));
            foreach (recurso_validator::LETRAS as $letra) {
                $lineas[] = "{$letra}. " . trim(strip_tags((string) ($item['opciones'][$letra] ?? '')));
            }
            $partes[] = implode("\n", $lineas);
        }

        $partes[] = 'Responde solo con el JSON solicitado, con una entrada por pregunta.';
        return implode("\n\n", $partes);
    }

    /**
     * Representacion en texto plano de un estimulo ya normalizado (recurso_validator), para el prompt de
     * verificacion: un grafico o una tabla se "leen" como lista de datos.
     *
     * @param array|null $estimulo
     * @return string
     */
    public static function estimulo_texto(?array $estimulo): string {
        if (empty($estimulo)) {
            return '';
        }

        $partes = [];
        if (!empty($estimulo['titulo'])) {
            $partes[] = strip_tags((string) $estimulo['titulo']);
        }
        if (!empty($estimulo['contenido'])) {
            $partes[] = trim(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) $estimulo['contenido'])));
        }

        if (!empty($estimulo['tabla'])) {
            $filas = [implode(' | ', array_map('strip_tags', $estimulo['tabla']['columnas']))];
            foreach ($estimulo['tabla']['filas'] as $fila) {
                $filas[] = implode(' | ', array_map('strip_tags', $fila));
            }
            $partes[] = "Tabla:\n" . implode("\n", $filas);
        }

        if (!empty($estimulo['grafico'])) {
            $g = $estimulo['grafico'];
            $cab = 'Grafico (' . ($estimulo['recurso'] ?? '') . ')'
                . (!empty($g['eje_x']) ? ", eje horizontal: {$g['eje_x']}" : '')
                . (!empty($g['eje_y']) ? ", eje vertical: {$g['eje_y']}" : '')
                . (!empty($g['unidad']) ? " ({$g['unidad']})" : '');
            $filas = ['Categorias: ' . implode(', ', $g['etiquetas'])];
            foreach ($g['series'] as $serie) {
                $filas[] = "Serie '{$serie['nombre']}'" . (!empty($serie['tipo']) ? " ({$serie['tipo']})" : '') . ': '
                    . implode(', ', $serie['datos']);
            }
            $partes[] = $cab . "\n" . implode("\n", $filas);
        }

        if (!empty($estimulo['puntos'])) {
            $p = $estimulo['puntos'];
            $filas = ['Grafico de puntos' . (!empty($p['eje_x']) ? ", eje x: {$p['eje_x']}" : '')
                . (!empty($p['eje_y']) ? ", eje y: {$p['eje_y']}" : '')];
            foreach ($p['series'] as $serie) {
                $pts = array_map(static fn(array $pt): string => '(' . $pt['x'] . ', ' . $pt['y']
                    . (isset($pt['r']) ? ', tamano ' . $pt['r'] : '') . ')', $serie['puntos']);
                $filas[] = "Serie '{$serie['nombre']}': " . implode(' ', $pts);
            }
            $partes[] = implode("\n", $filas);
        }

        if (!empty($estimulo['eventos'])) {
            $filas = array_map(static fn(array $e): string => strip_tags($e['fecha']) . ': '
                . strip_tags($e['descripcion']), $estimulo['eventos']);
            $partes[] = "Linea de tiempo:\n" . implode("\n", $filas);
        }

        if (!empty($estimulo['codigo'])) {
            $partes[] = "Codigo ({$estimulo['codigo']['lenguaje']}):\n" . $estimulo['codigo']['codigo'];
        }

        if (!empty($estimulo['venn'])) {
            $v = $estimulo['venn'];
            $filas = ['Diagrama de Venn de: ' . implode(', ', $v['conjuntos'])];
            foreach ($v['regiones'] as $r) {
                $filas[] = implode(' y ', $r['conjuntos']) . ' (solo esa region): ' . $r['valor'];
            }
            $partes[] = implode("\n", $filas);
        }

        return implode("\n\n", array_filter($partes, static fn(string $p): bool => trim($p) !== ''));
    }
}
