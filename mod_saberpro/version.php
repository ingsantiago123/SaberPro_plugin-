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
 * Version details.
 *
 * MVP2 (aprobado): actividad de curso que un profesor agrega para que el
 * estudiante resuelva un simulacro generado en vivo por el motor RAG de
 * local_saberpro_rag. Sin nota formal (decision confirmada del proyecto).
 * Fase de calidad: cada item queda ligado a una evidencia del marco MBE y al
 * tipo de error del distractor elegido; saberpro_skill_profile rastrea el
 * dominio del estudiante por evidencia y alimenta la personalizacion real
 * (el orquestador prioriza las evidencias donde el estudiante ha fallado
 * antes). Se agrega report.php (nueva capacidad mod/saberpro:viewreports):
 * el docente ya podia ver los datos guardarse, pero no habia ninguna
 * pantalla para consultarlos.
 * Estimulos visuales opcionales: el profesor puede activar, por actividad,
 * que las preguntas con estimulo incluyan tablas o graficos (ademas de
 * texto narrativo) - se renderizan con Chart.js (ya incluido en Moodle como
 * core/chartjs). "Plan B": si el navegador no logra dibujar un grafico, esa
 * pregunta se oculta y se marca skipped para no bloquear el intento.
 * Generacion por lotes + cola resiliente + notificaciones (en curso): la
 * tarea generate_questions ya no pide todas las preguntas en una sola
 * llamada grande - las pide de a BATCH_SIZE (5) y persiste cada lote antes
 * del siguiente, asi un fallo a mitad de camino no pierde lo ya generado.
 * Un fallo transitorio (cuota agotada o error de red) ya no deja el intento
 * en error de inmediato: se difiere una tarea nueva (patron identico al de
 * local_saberpro_rag\task\ingest_document) y se notifica al estudiante via
 * mensajeria de Moodle (db/messages.php, nuevo) cuando por fin queda listo
 * o cuando se agotan los reintentos - ya no tiene que quedarse mirando la
 * pantalla de espera. Se agrega deteccion de preguntas duplicadas entre
 * lotes (mismo enunciado generado dos veces en un mismo intento).
 * BUG REAL CORREGIDO (2026-09-23, mismo dia): un caso real mostro que la
 * sobrecarga de Gemini ("high demand") podia sostenerse mas de una hora -
 * con MAX_DEFER_ATTEMPTS=5 x 120s (10 minutos de paciencia total) el
 * intento se rendia mucho antes de que la sobrecarga bajara, y para el
 * estudiante eso se veia identico a "se cierra y nunca se vuelve a activar"
 * aunque el mecanismo de diferimiento en si funcionaba bien. Subido a 30
 * intentos x 180s (varias horas de paciencia). De paso, gemini_client.php/
 * supabase_client.php bajaron sus reintentos INTERNOS de 3 a 2 - una sola
 * ejecucion de tarea ya no bloquea el cron de Moodle (lock global) por
 * varios minutos seguidos.
 * report.php ya no mezcla todo en una sola tabla (una fila por estudiante x
 * evidencia, inmanejable con muchos estudiantes): ahora es un resumen de
 * una fila por estudiante (evidencias evaluadas, % acierto general,
 * evidencia mas debil) + "Ver detalles" hacia report_student.php (nuevo)
 * con el desglose completo de ESE estudiante unicamente. Se agrega tambien
 * "Errores mas comunes en el curso" (agregado, sin entrar al detalle de
 * nadie). Ademas, el estudiante ya no queda en la pantalla del examen sin
 * nada al terminar: questions_list.mustache muestra ahora un resumen de
 * ESE intento (puntaje total + desempeno por evidencia, ordenado de mas
 * debil a mas fuerte) en vez de un mensaje generico de "ya respondiste
 * todo".
 * EXAMEN POR BLOQUES (0.5.0, 2026-09-29, plan v2.md): el intento ya no es una
 * lista de preguntas sueltas. La tarea generate_questions trabaja en dos
 * pasos: DISENO (design_attempt reserva todos los bloques con su orden) y
 * GENERACION por paquetes de hasta 5 preguntas SIN partir nunca un bloque
 * (un grupo que comparte texto/tabla/grafico se guarda completo o no se
 * guarda). Nueva tabla saberpro_attempt_block (el estimulo se guarda una
 * sola vez por bloque) y saberpro_attempt_item.blockid; los intentos viejos
 * se muestran como bloques individuales virtuales. La vista del estudiante
 * pinta el estimulo una vez con sus preguntas al lado (fijo al hacer scroll en
 * escritorio), 13 tipos de grafico, tabla, linea de tiempo, codigo, Venn y
 * formulas (MathJax). Se elimina saberpro.permitirestimulosvisuales: que
 * recursos se usan lo decide cada agente.
 * Sin secciones/modo simulacro completo todavia - eso es de fases
 * posteriores. Ver DESARROLLO/PLugin _saberpro_ia/plan_saberpro_rag.md.
 * BUG REAL CORREGIDO (2026-09-24): generate_questions procesaba TODOS los
 * lotes pendientes en un while() dentro de UNA sola ejecucion de la tarea.
 * Con questionsperattempt alto (caso real: 30 = 6 lotes) y cada llamada a
 * Gemini pudiendo tardar hasta ~92s, dos lotes lentos seguidos ya superaban
 * el limite de ejecucion del entorno (confirmado: "Fatal error: Maximum
 * execution time of 120 seconds exceeded" A MITAD de un lote). Un fatal de
 * PHP por timeout no es capturable con try/catch, asi que nuestro propio
 * manejo de diferimiento (defer_remaining, con su mensaje visible y su
 * notificacion) nunca llegaba a correr - el intento quedaba "pending" sin
 * avisar nada, retomado en silencio por el backoff generico de core (que
 * reintenta la MISMA tarea, no la nuestra). Ahora cada ejecucion procesa
 * EXACTAMENTE un lote y se reencola a si misma para el siguiente
 * (queue_next_batch) - ninguna ejecucion depende de mas de una llamada a
 * Gemini. Se agrega ademas core_php_time_limit::raise(300) al inicio de
 * execute() como red de seguridad adicional. Ver avance_saberpro_rag.md.
 * QA DE PANTALLAS (2026-09-29, 0.5.1): nada se sale de la pantalla en 320-1920px (el fieldset de opciones y las
 * formulas de MathJax se desbordaban y en celular la pagina abria alejada); formulas y MathJax solo en competencias
 * con formulas; "Ver el texto" y "Volver a la pregunta" en los grupos; barra del examen no fija en celular; rotulos
 * de graficos partidos en lineas y titulos de ejes de barras horizontales corregidos. Sin cambios de esquema.
 * NIVEL TyT / PRO (2026-09-30, 0.6.0): cada actividad elige el nivel del examen (Saber TyT o Saber Pro) y su
 * exigencia (inicial, estandar, exigente); el intento guarda una copia y cada pregunta su banda de dificultad objetivo
 * (1 basica, 2 media, 3 alta). El reporte docente compara esa banda con el acierto real. Las actividades existentes
 * quedan en Saber Pro / estandar.
 * SIMULACRO CENTRALIZADO (2026-10-01, 0.7.0, plan v3 en DESARROLLO/PLugin _saberpro_ia/v3.md): una actividad por curso
 * con todas las competencias (saberpro_comp) y la ruta del estudiante: diagnostico y simulacros reales por modulos
 * cronometrados, cortos y gimnasio del banco, reto IA con cupo y umbral, simulacro final con preguntas nunca vistas.
 * El tablero se pinta en la pagina del curso (saberpro_cm_info_view). Los intentos del banco guardan bankitemid y una
 * permutacion de opciones (optionmap), no el JSON. Panel de resultados con pestanas (resumen, competencias,
 * estudiantes) sobre tablas resumen (saberpro_user_comp, saberpro_agg) y reporte global de sitio. Las actividades
 * anteriores quedan como "clasicas" (ruta = 0: solo reto IA por competencia, como antes).
 * MODO PREVIEW (2026-10-05, 0.7.1): con el ajuste "Modo preview" de local_saberpro_rag encendido, todas las pantallas de la
 * actividad (tablero, portada del curso, examen, resumen, reportes y vista previa del banco) salen con la raiz saberpro-lite
 * en lugar de saberpro-app (local_saberpro_rag\local\preview) y styles_boost.css pone una interfaz minima con la misma
 * estructura. Apagado no cambia nada: styles.css, plantillas y HTML quedan como estaban. Sin cambios de esquema.
 * ESCENA INCCA (2026-10-13, 0.8.1): el inicio del estudiante anima el emblema de la universidad (vectores del logo,
 * engranajes que giran) como motor del simulador, con la ruta en orbita y el estado real de cada paso; la ruta usa los
 * colores del logo. Barra del examen renovada (anillo, pista por pregunta, pregunta en pantalla) y en el celular un dock
 * abajo con el avance, el reloj y todos los numeros. Sin cambios de esquema.
 * GOBERNANZA (2026-10-14, 0.8.2): las pantallas y los servicios web de la actividad pasan por
 * local_saberpro_rag\local\governance (guard/can) en vez de revisar capacidades sueltas; presentar ya no se concede
 * por ser administrador del sitio (antes attempt.php y los servicios lo permitian). Sin cambios de esquema.
 *
 * RENDIMIENTO Y RED (2026-10-15, 0.8.3, auditoria_rendimiento_2026-10-15): el examen guarda con una cola que reintenta
 * (localStorage, al volver la red, aviso "sin conexion", no cierra el modulo con respuestas sin guardar; gracia del
 * servidor 90 s); en practica submit_answer devuelve la retroalimentacion y ya no se pide el estado completo tras cada
 * respuesta (22 a 12 llamadas por corto); crear un intento inserta por lotes (299 a ~15 consultas); polling con
 * reintentos; JS minificado. Sin cambios de esquema.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'mod_saberpro';
$plugin->version   = 2026101500;
$plugin->requires  = 2024100700; // Moodle 4.5.
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '0.8.3 (Rendimiento y red)';

// mod_saberpro es solo la actividad de curso - el motor de ingesta/agentes
// vive en local_saberpro_rag y se llama solo por clases PHP publicas (nunca
// SQL cruzado). Precedente real de este mismo patron en esta instalacion:
// mod_labexterno depende de local_labcatalog de la misma forma.
$plugin->dependencies = [
    'local_saberpro_rag' => 2026101900, // 0.12.1: plus::shell calm, plus/asset.php.
];
