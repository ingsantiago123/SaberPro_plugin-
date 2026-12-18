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
 * Valores iniciales de la separacion TyT / Pro: perfil de cada agente por
 * nivel, enfoque de cada afirmacion por nivel, pesos de las afirmaciones y los
 * tipos de distractor que faltaban. Salen de las tablas de parametrizacion de
 * dificultad-saberpro-tyt.md (Lectura Critica, Razonamiento Cuantitativo y
 * Competencias Ciudadanas) y de su seccion de variables proxy de dificultad.
 * Diseno de software no es un modulo del ICFES: sus textos son un borrador por
 * analogia para que se editen desde el panel.
 *
 * apply() es idempotente y NUNCA pisa lo que ya existe: crea solo lo que falta
 * (un perfil sin fila, un enfoque vacio, un tipo de distractor inexistente), asi
 * se puede volver a correr sin perder las ediciones hechas desde el panel.
 *
 * Todo el texto va en espanol neutro sin tildes (convencion del proyecto): es
 * lo que lee el modelo y lo que se ve en el panel.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class niveles_seed {

    /** @var string[] Recursos que solo tienen sentido en Saber Pro (graficos de varias series o de lectura exigente). */
    const RECURSOS_SOLO_PRO = ['dispersion', 'burbujas', 'area_polar', 'radar', 'combinado_barras_lineas'];

    /**
     * Crea lo que falta. Devuelve un resumen de lo creado para mostrarlo en el CLI.
     *
     * @return array ['perfiles' => int, 'enfoques' => int, 'pesos' => int, 'tipos' => int]
     */
    public static function apply(): array {
        global $DB;

        $hecho = ['perfiles' => 0, 'enfoques' => 0, 'pesos' => 0, 'tipos' => 0];
        $now = time();

        // --- Perfiles por agente y nivel ---
        foreach (self::perfiles() as $competencytag => $niveles) {
            $agent = $DB->get_record('local_saberpro_rag_agent', ['competencytag' => $competencytag]);
            if (!$agent) {
                continue;
            }
            foreach ($niveles as $nivel => $perfil) {
                if ($DB->record_exists('local_saberpro_rag_agent_nivel', ['agentid' => $agent->id, 'nivel' => $nivel])) {
                    continue;
                }
                $DB->insert_record('local_saberpro_rag_agent_nivel', (object) ([
                    'agentid' => $agent->id,
                    'nivel' => $nivel,
                    'usermodified' => 0,
                    'timemodified' => $now,
                ] + $perfil));
                $hecho['perfiles']++;
            }
        }

        // --- Enfoque de cada afirmacion por nivel ---
        foreach (self::enfoques() as $competencytag => $afirmaciones) {
            foreach ($afirmaciones as $nombre => $enfoque) {
                $af = $DB->get_record('local_saberpro_rag_marco_afirmacion',
                    ['competencytag' => $competencytag, 'afirmacion' => $nombre]);
                if (!$af) {
                    continue;
                }
                $cambios = ['id' => $af->id];
                if (trim((string) $af->enfoquetyt) === '') {
                    $cambios['enfoquetyt'] = $enfoque['tyt'];
                }
                if (trim((string) $af->enfoquepro) === '') {
                    $cambios['enfoquepro'] = $enfoque['pro'];
                }
                if (count($cambios) > 1) {
                    $cambios['timemodified'] = $now;
                    $DB->update_record('local_saberpro_rag_marco_afirmacion', (object) $cambios);
                    $hecho['enfoques']++;
                }
            }
        }

        // --- Pesos: solo si ninguna afirmacion de la competencia tiene peso todavia ---
        foreach (self::pesos() as $competencytag => $pesos) {
            $conpeso = $DB->count_records_select('local_saberpro_rag_marco_afirmacion',
                'competencytag = ? AND peso > 0', [$competencytag]);
            if ($conpeso > 0) {
                continue;
            }
            foreach ($pesos as $nombre => $peso) {
                $af = $DB->get_record('local_saberpro_rag_marco_afirmacion',
                    ['competencytag' => $competencytag, 'afirmacion' => $nombre]);
                if ($af) {
                    $DB->set_field('local_saberpro_rag_marco_afirmacion', 'peso', $peso, ['id' => $af->id]);
                    $hecho['pesos']++;
                }
            }
        }

        // --- Tipos de distractor que faltaban (estrategias del documento) ---
        foreach (self::tipos_distractor() as $codigo => $tipo) {
            $id = $DB->get_field('local_saberpro_rag_distractor_tipo', 'id', ['codigo' => $codigo]);
            if (!$id) {
                $id = $DB->insert_record('local_saberpro_rag_distractor_tipo', (object) [
                    'codigo' => $codigo,
                    'nombre' => $tipo['nombre'],
                    'descripcion' => $tipo['descripcion'],
                    'isactive' => 1,
                ]);
                $hecho['tipos']++;
                // Solo un tipo recien creado se asigna a competencias: si ya existia, el alcance lo decidio el panel.
                foreach ($tipo['competencias'] as $competencytag) {
                    if (!$DB->record_exists('local_saberpro_rag_distractor_competencia',
                            ['distractortipoid' => $id, 'competencytag' => $competencytag])) {
                        $DB->insert_record('local_saberpro_rag_distractor_competencia',
                            (object) ['distractortipoid' => $id, 'competencytag' => $competencytag]);
                    }
                }
            }
        }

        return $hecho;
    }

    /**
     * Pesos de las afirmaciones por competencia (porcentaje). Competencias Ciudadanas: Conocimiento 30,
     * Multiperspectivismo 30, Pensamiento Sistemico 20, Argumentacion 20 (documento). En las demas el documento
     * no da pesos y se reparte parejo.
     *
     * @return array competencytag => [afirmacion => peso]
     */
    public static function pesos(): array {
        return [
            'competencias-ciudadanas' => [
                'Conocimientos Constitucionales' => 30,
                'Multiperspectivismo' => 30,
                'Pensamiento Sistemico' => 20,
                'Argumentacion' => 20,
            ],
        ];
    }

    /**
     * @return array codigo => [nombre, descripcion, competencias]
     */
    public static function tipos_distractor(): array {
        return [
            'hecho_verdadero_irrelevante' => [
                'nombre' => 'Hecho verdadero pero irrelevante',
                'descripcion' => 'El estudiante elige una afirmacion que es textualmente verdadera segun el estimulo pero '
                    . 'que no responde lo que pregunta el enunciado: empareja palabras clave en lugar de comprender.',
                'competencias' => ['lectura-critica', 'competencias-ciudadanas'],
            ],
            'hecho_opuesto' => [
                'nombre' => 'Hecho opuesto',
                'descripcion' => 'El estudiante elige una opcion que expresa lo contrario de la conclusion correcta: '
                    . 'entendio las variables involucradas pero invirtio la direccion de la relacion.',
                'competencias' => ['lectura-critica', 'competencias-ciudadanas'],
            ],
            'combinacion_erronea_hechos' => [
                'nombre' => 'Combinacion erronea de hechos',
                'descripcion' => 'El estudiante elige una opcion que une dos datos verdaderos del estimulo con un conector '
                    . 'causal, temporal o condicional que el estimulo no sustenta.',
                'competencias' => ['lectura-critica', 'competencias-ciudadanas'],
            ],
        ];
    }

    /**
     * Enfoque de cada afirmacion en cada nivel (columnas enfoquetyt y enfoquepro de marco_afirmacion).
     *
     * @return array competencytag => [afirmacion => ['tyt' => texto, 'pro' => texto]]
     */
    public static function enfoques(): array {
        return [
            'lectura-critica' => [
                'Identificar y entender contenidos locales' => [
                    'tyt' => 'Vocabulario cotidiano o funcional, conectores basicos y datos explicitos en fragmentos '
                        . 'breves; sinonimos y antonimos en contexto.',
                    'pro' => 'Significado de terminos especializados o figurados segun el contexto, funcion de '
                        . 'conectores en periodos largos y distincion fina entre lo explicito y lo inferido. No '
                        . 'preguntes datos triviales.',
                ],
                'Comprender la articulacion de las partes de un texto' => [
                    'tyt' => 'Idea principal, proposito comunicativo y relacion directa entre dos partes del texto '
                        . '(contraste, causa, ejemplo).',
                    'pro' => 'Integrar elementos locales para inferir la macroestructura: tesis, estructura '
                        . 'argumentativa, funcion de cada parte y coherencia global en textos densos.',
                ],
                'Reflexionar criticamente a partir de un texto' => [
                    'tyt' => 'Distinguir hecho de opinion, reconocer las voces del texto y valorar si una conclusion '
                        . 'simple se sigue de lo que dice el texto.',
                    'pro' => 'Supuestos implicitos, validez logica de las premisas, sesgos y estrategias retoricas; '
                        . 'formular hipotesis razonadas ante datos fragmentarios.',
                ],
            ],
            'razonamiento-cuantitativo' => [
                'Interpretacion y Representacion' => [
                    'tyt' => 'Extraer informacion explicita de tablas y graficos de barras, torta o lineas con pocos '
                        . 'datos y como maximo dos variables; pasar un dato del texto a una tabla sencilla.',
                    'pro' => 'Integrar datos de varios registros (graficos complejos, dispersion, texto continuo con '
                        . 'cifras) en contextos financieros o cientificos; traducir entre representaciones y '
                        . 'reconocer escalas o unidades mixtas.',
                ],
                'Formulacion y Ejecucion' => [
                    'tyt' => 'Problemas lineales de una o dos operaciones directas (porcentajes basicos, proporciones, '
                        . 'promedios simples) cuya pertinencia es evidente en el material.',
                    'pro' => 'Problemas abstractos de varios pasos, con transformaciones de unidades y formulacion de '
                        . 'la estrategia a partir de datos que no se declaran de forma explicita.',
                ],
                'Argumentacion' => [
                    'tyt' => 'Afirmar si un calculo sencillo mostrado en el caso es correcto o incorrecto y establecer '
                        . 'relaciones de orden o similitud basicas.',
                    'pro' => 'Comparar varios procedimientos de solucion, evaluar la confiabilidad de una fuente de '
                        . 'datos y justificar o refutar la validez metodologica de un modelo.',
                ],
            ],
            'competencias-ciudadanas' => [
                'Conocimientos Constitucionales' => [
                    'tyt' => 'Identificar un derecho o deber fundamental y la funcion de una entidad o rama del Estado '
                        . 'aplicados a una situacion cotidiana o laboral.',
                    'pro' => 'Aplicar principios constitucionales y competencias institucionales a casos complejos '
                        . 'con varios actores y normas en tension.',
                ],
                'Multiperspectivismo' => [
                    'tyt' => 'Conflictos interpersonales o institucionales de escala local: identificar roles, '
                        . 'intereses directos y necesidades de los actores enfrentados (por ejemplo derechos '
                        . 'laborales frente a directrices administrativas).',
                    'pro' => 'Tensiones sociopoliticas a macroescala: desentranar posturas subyacentes, agendas no '
                        . 'declaradas y falacias discursivas de actores gubernamentales, empresariales y de '
                        . 'comunidades vulnerables.',
                ],
                'Pensamiento Sistemico' => [
                    'tyt' => 'Variables bidimensionales: prever las consecuencias inmediatas de una solucion propuesta '
                        . 'frente a una problematica acotada.',
                    'pro' => 'Redes causales multidimensionales: como una decision economica o politica genera efectos '
                        . 'en cascada y simultaneos en lo ambiental, cultural, social y legal a largo plazo.',
                ],
                'Argumentacion' => [
                    'tyt' => 'Juzgar si un argumento sencillo de un discurso publico es valido o tiene una falacia '
                        . 'evidente.',
                    'pro' => 'Evaluar la validez y la solidez de discursos publicos complejos, detectar sesgos, '
                        . 'prejuicios y falacias encubiertas y reconocer los supuestos de un argumento.',
                ],
            ],
            'diseno-de-software' => [
                'bugs' => [
                    'tyt' => 'Detectar un error evidente en un fragmento corto de codigo o una contradiccion simple con '
                        . 'el requerimiento.',
                    'pro' => 'Diagnosticar errores logicos sutiles, contradicciones entre el diseno y el comportamiento '
                        . 'esperado o soluciones que rompen requerimientos no funcionales.',
                ],
            ],
        ];
    }

    /**
     * Perfil de cada agente por nivel (tabla local_saberpro_rag_agent_nivel).
     *
     * @return array competencytag => [nivel => campos]
     */
    public static function perfiles(): array {
        return [
            'lectura-critica' => [
                'tyt' => [
                    'contexto' => 'Estimulos de baja a media extension y vocabulario cotidiano o funcional: fragmentos '
                        . 'narrativos, noticias, textos expositivos de divulgacion, dialogos y textos discontinuos '
                        . 'simples (tablas, avisos, manuales). Temas del entorno laboral, comunitario y cotidiano. '
                        . 'Oraciones cortas o medianas y sintaxis directa.',
                    'demanda' => 'Predomina comprender y aplicar: identificar informacion explicita, el significado de '
                        . 'palabras y conectores en contexto, el proposito comunicativo, las voces del texto y '
                        . 'relaciones inferenciales directas de contraste, causa o ejemplificacion. El techo es '
                        . 'analizar una relacion entre partes: no pidas evaluar la solidez de argumentos filosoficos ni '
                        . 'deducir presupuestos ideologicos.',
                    'dif1' => 'Basica: lo que se pide esta en una parte concreta y clara del texto o requiere una '
                        . 'inferencia de un solo paso; vocabulario cotidiano; los distractores reflejan lectura literal '
                        . 'o coincidencia de palabras.',
                    'dif2' => 'Media: hay que relacionar dos partes del texto o reconocer el proposito del autor; algun '
                        . 'termino solo se entiende por el contexto; al menos un distractor es verdadero segun el texto '
                        . 'pero no responde la pregunta.',
                    'dif3' => 'Alta para TyT: inferir una relacion no explicita (contraste, causa, presupuesto simple) '
                        . 'integrando dos o tres fragmentos; el texto incluye un dato verdadero pero irrelevante que '
                        . 'invita a responder mal; los tres distractores son plausibles y obligan a releer.',
                    'evitar' => 'No preguntes informacion trivial copiada casi literal en todas las preguntas del bloque; '
                        . 'no uses vocabulario especializado ni referencias academicas o literarias que exijan '
                        . 'conocimiento previo.',
                    'minpalabras' => 90,
                    'maxpalabras' => 180,
                    'mix1' => 40, 'mix2' => 45, 'mix3' => 15,
                ],
                'pro' => [
                    'contexto' => 'Estimulos densos: columnas de opinion profundas, ensayos cientificos o filosoficos, '
                        . 'textos argumentativos y literarios con lenguaje especializado o figurado y textos '
                        . 'discontinuos complejos. Sintaxis subordinada, vocabulario de menor frecuencia e informacion '
                        . 'vital presentada de forma no lineal.',
                    'demanda' => 'Predomina analizar y evaluar: integrar elementos locales para inferir la macroestructura, '
                        . 'deducir supuestos y presupuestos, detectar falacias y sesgos, valorar la solidez de un '
                        . 'argumento, reconocer estrategias retoricas y la funcion poetica. Se asumen dominados los '
                        . 'niveles basicos: casi nunca preguntes por informacion explicita trivial.',
                    'dif1' => 'Basica para Pro: comprender la idea global o la funcion de un parrafo en un texto denso; '
                        . 'una sola operacion de lectura sin ruido; los distractores sobregeneralizan o leen de forma '
                        . 'literal.',
                    'dif2' => 'Media: inferir la intencion, un supuesto implicito o la relacion entre varias partes en un '
                        . 'texto denso; al menos un distractor combina de forma erronea dos ideas verdaderas del texto.',
                    'dif3' => 'Alta: evaluar la validez logica de un argumento, reconocer un sesgo o una estrategia '
                        . 'retorica, o formular una hipotesis a partir de datos fragmentarios; el texto incluye datos '
                        . 'verdaderos pero irrelevantes y referencias ambiguas deliberadas; los tres distractores son '
                        . 'plausibles y solo se descartan con una lectura inferencial completa.',
                    'evitar' => 'No hagas preguntas de recuperacion literal de un dato; no pidas opiniones personales del '
                        . 'estudiante: se evalua siempre lo que el texto permite concluir.',
                    'minpalabras' => 180,
                    'maxpalabras' => 340,
                    'mix1' => 15, 'mix2' => 45, 'mix3' => 40,
                ],
            ],
            'competencias-ciudadanas' => [
                'tyt' => [
                    'contexto' => 'Casos de escala local e institucional: un conflicto interpersonal, una situacion de '
                        . 'trabajo o de convivencia, una decision administrativa de una entidad cercana. Pocos actores '
                        . '(dos o tres) con roles e intereses claros. Lenguaje cotidiano y normas expresadas de forma '
                        . 'directa.',
                    'demanda' => 'Conocer y aplicar: identificar un derecho o un deber, la funcion de una entidad, los '
                        . 'intereses de cada actor y prever las consecuencias inmediatas de una solucion. Pensamiento '
                        . 'sistemico de dos variables. El techo es analizar la validez de un argumento simple.',
                    'dif1' => 'Basica: identificar un derecho, una funcion institucional o el interes de un actor explicito '
                        . 'en el caso; una sola idea; los distractores confunden entidades o ven un solo punto de vista.',
                    'dif2' => 'Media: distinguir los intereses de dos actores enfrentados o prever la consecuencia directa '
                        . 'de una decision; hay datos del caso que no son relevantes; un distractor es cierto en el caso '
                        . 'pero no responde.',
                    'dif3' => 'Alta para TyT: evaluar si un argumento o una solucion sostiene la conclusion, o relacionar '
                        . 'dos dimensiones (por ejemplo economica y social) de un problema acotado; los distractores '
                        . 'cambian de actor o invierten la relacion causa-efecto.',
                    'evitar' => 'Nunca pidas la opinion, la postura ni lo que haria el estudiante: se evalua lo que el '
                        . 'caso, la norma o el argumento permiten concluir. Sin partidos politicos, personas reales ni '
                        . 'posturas religiosas.',
                    'minpalabras' => 90,
                    'maxpalabras' => 180,
                    'mix1' => 40, 'mix2' => 45, 'mix3' => 15,
                ],
                'pro' => [
                    'contexto' => 'Tensiones sociopoliticas a macroescala: decisiones de gobierno, multinacionales, '
                        . 'comunidades vulnerables, discursos publicos y fragmentos normativos ficticios. Varios actores '
                        . 'con agendas no declaradas; documentos juridicos, editoriales y datos de contexto.',
                    'demanda' => 'Analizar y evaluar: desentranar posturas subyacentes y falacias discursivas, contrastar '
                        . 'las perspectivas de varios actores, reconocer redes causales multidimensionales (ambiental, '
                        . 'cultural, social, economica, legal) y efectos en cascada a largo plazo, y juzgar la validez '
                        . 'de discursos publicos y de normas aplicadas a casos.',
                    'dif1' => 'Basica para Pro: aplicar una norma o un principio constitucional a un caso con varios '
                        . 'actores; identificar la posicion de un actor; una sola dimension.',
                    'dif2' => 'Media: contrastar las perspectivas de dos o tres actores y reconocer que interes contradice '
                        . 'a cual, o relacionar dos dimensiones de una problematica; un distractor combina de forma '
                        . 'erronea hechos verdaderos del caso.',
                    'dif3' => 'Alta: evaluar un discurso publico (falacia, sesgo, sustento) o reconstruir una cadena causal '
                        . 'de tres o mas dimensiones con efectos a largo plazo; el caso trae datos irrelevantes y '
                        . 'posturas implicitas; los distractores asignan una consecuencia a la dimension equivocada.',
                    'evitar' => 'Nunca pidas la opinion, la postura ni lo que haria el estudiante: se evalua lo que el '
                        . 'caso, la norma o el argumento permiten concluir. Sin partidos politicos, personas reales, '
                        . 'posturas religiosas ni numeros de articulos o leyes reales de los que no estes seguro.',
                    'minpalabras' => 160,
                    'maxpalabras' => 320,
                    'mix1' => 15, 'mix2' => 45, 'mix3' => 40,
                ],
            ],
            'razonamiento-cuantitativo' => [
                'tyt' => [
                    'contexto' => 'Situaciones cotidianas y laborales sencillas: precios, descuentos, pagos, inventarios, '
                        . 'turnos, mediciones de un oficio. Tablas y graficos de barras, torta o lineas con pocos datos '
                        . '(como maximo dos variables y de tres a cinco categorias). Los datos estan explicitos y el '
                        . 'procedimiento pertinente es evidente.',
                    'demanda' => 'Interpretar (extraer informacion explicita de tablas y graficos simples), formular y '
                        . 'ejecutar una o dos operaciones directas (porcentaje basico, proporcion, promedio simple, '
                        . 'conteo) y validar un calculo sencillo. Cifras redondas y faciles de operar.',
                    'dif1' => 'Basica: una lectura directa de una tabla o grafico, o una sola operacion; sin transformar '
                        . 'unidades; datos redondos.',
                    'dif2' => 'Media: dos operaciones encadenadas (por ejemplo un descuento y luego una suma) o comparar '
                        . 'dos categorias; puede haber un dato que no se necesita; un distractor resulta de aplicar el '
                        . 'procedimiento correcto sobre el dato equivocado.',
                    'dif3' => 'Alta para TyT: dos o tres pasos con una conversion de unidades o una proporcion; decidir '
                        . 'cual de dos procedimientos es correcto; un dato irrelevante en la tabla; los distractores '
                        . 'salen de invertir la operacion o de confundir unidades.',
                    'evitar' => 'No uses algebra avanzada, logaritmos ni estadistica inferencial; no pidas formulas que el '
                        . 'estudiante deba memorizar; no pongas mas de dos variables por grafico.',
                    'minpalabras' => 60,
                    'maxpalabras' => 130,
                    'mix1' => 40, 'mix2' => 45, 'mix3' => 15,
                ],
                'pro' => [
                    'contexto' => 'Contextos financieros, cientificos, sociales y profesionales con multiples registros: '
                        . 'graficos complejos (dispersion, combinados, acumulados), tablas extensas y texto continuo con '
                        . 'datos. Informacion que no se declara de forma explicita y debe inferirse o formularse; cifras '
                        . 'realistas (decimales, porcentajes compuestos, unidades mixtas).',
                    'demanda' => 'Alta carga cognitiva: integrar datos de varias fuentes, formular estrategias de varios '
                        . 'pasos con transformaciones de unidades, comparar procedimientos alternativos, evaluar la '
                        . 'confiabilidad de una fuente de datos o la validez metodologica de un modelo y argumentar '
                        . 'sobre la plausibilidad de un resultado.',
                    'dif1' => 'Basica para Pro: interpretar un grafico o una tabla de varias series y hacer un calculo de '
                        . 'dos pasos; cifras no redondas.',
                    'dif2' => 'Media: tres pasos con conversion de unidades o porcentajes sucesivos; integrar dos '
                        . 'representaciones (tabla y grafico); un dato irrelevante.',
                    'dif3' => 'Alta: formular la estrategia con datos no declarados, cuatro o mas pasos, o comparar dos '
                        . 'procedimientos de solucion y decidir cual es valido; ruido cognitivo (datos verificables pero '
                        . 'irrelevantes) e informacion en dos formatos; los distractores son el resultado exacto de '
                        . 'algoritmos viciados (descontar antes de promediar, sumar porcentajes en vez de aplicarlos de '
                        . 'forma sucesiva).',
                    'evitar' => 'No resuelvas el problema dentro del enunciado; no dejes que el calculo dependa de '
                        . 'conocimiento externo; las cifras deben permitir verificar cada opcion.',
                    'minpalabras' => 100,
                    'maxpalabras' => 220,
                    'mix1' => 15, 'mix2' => 45, 'mix3' => 40,
                ],
            ],
            'diseno-de-software' => [
                'tyt' => [
                    'contexto' => 'Escenarios de soporte y desarrollo de aplicaciones cotidianas: formularios, consultas '
                        . 'simples, pequenas APIs, fallas comunes y su correccion. Codigo corto (hasta unas 15 lineas) y '
                        . 'requerimientos claros.',
                    'demanda' => 'Comprender y aplicar: reconocer un patron o principio de diseno sencillo, corregir una '
                        . 'falla evidente o elegir la estructura adecuada para un requerimiento claro. El techo es '
                        . 'analizar una relacion entre dos componentes.',
                    'dif1' => 'Basica: un requerimiento y una decision directa; terminologia basica.',
                    'dif2' => 'Media: dos requerimientos que hay que conciliar o un fragmento de codigo con una falla no '
                        . 'inmediata; un distractor aplica un patron valido en un contexto donde no corresponde.',
                    'dif3' => 'Alta para TyT: un requerimiento no funcional (rendimiento, seguridad) que cambia la '
                        . 'decision; los distractores son anti-patrones frecuentes.',
                    'evitar' => 'No exijas memorizar sintaxis de un framework ni comandos de consola.',
                    'minpalabras' => 70,
                    'maxpalabras' => 150,
                    'mix1' => 40, 'mix2' => 45, 'mix3' => 15,
                ],
                'pro' => [
                    'contexto' => 'Escenarios de arquitectura y diseno: compromisos (trade-offs) de rendimiento, '
                        . 'escalabilidad, acoplamiento, consistencia y tolerancia a fallos en sistemas distribuidos, con '
                        . 'requerimientos funcionales y no funcionales en tension.',
                    'demanda' => 'Analizar y evaluar: justificar una decision de arquitectura frente a alternativas, '
                        . 'reconocer anti-patrones y puntos unicos de falla, y juzgar las implicaciones de una decision '
                        . 'sobre costo, mantenibilidad y escalabilidad.',
                    'dif1' => 'Basica para Pro: aplicar un principio (por ejemplo SOLID) a un caso con una sola restriccion.',
                    'dif2' => 'Media: conciliar dos restricciones en tension; un distractor optimiza prematuramente.',
                    'dif3' => 'Alta: tres o mas restricciones en tension con metricas concretas; los distractores son '
                        . 'soluciones validas en otro contexto que violan una restriccion no evidente.',
                    'evitar' => 'No asumas herramientas o librerias propietarias que el escenario no menciona.',
                    'minpalabras' => 120,
                    'maxpalabras' => 260,
                    'mix1' => 15, 'mix2' => 45, 'mix3' => 40,
                ],
            ],
        ];
    }
}
