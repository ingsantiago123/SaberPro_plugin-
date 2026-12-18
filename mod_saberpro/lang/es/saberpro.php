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
 * Cadenas de idioma en espanol.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['modulename'] = 'Simulacro SaberPro';
$string['modulenameplural'] = 'Simulacros SaberPro';
$string['pluginname'] = 'Simulacro SaberPro';
$string['pluginadministration'] = 'Administracion del Simulacro SaberPro';
$string['modulename_help'] = 'Un Simulacro SaberPro reune toda la preparacion de un curso en una sola actividad: diagnostico con todas las competencias y tiempo por modulo, cortos y gimnasio con preguntas del banco, reto personalizado con IA y simulacro final. El tablero se muestra en la pagina del curso y el panel de resultados reune todo por competencia. Es diagnostico y practica: no produce una calificacion formal.';

$string['saberpro:addinstance'] = 'Agregar un nuevo Simulacro SaberPro';
$string['saberpro:view'] = 'Ver un Simulacro SaberPro';
$string['saberpro:attempt'] = 'Responder un Simulacro SaberPro';

$string['saberproname'] = 'Nombre de la actividad';
$string['saberprosettings'] = 'Configuracion del simulacro';
$string['questionsperattempt'] = 'Preguntas por intento';
$string['questionsperattempt_help'] = 'Cuantas preguntas tiene cada intento. El examen se organiza en bloques (grupos de preguntas que comparten un texto, tabla o grafico, y preguntas individuales) segun la estructura y los recursos que defina el agente de la competencia. Con un numero alto la generacion tarda mas y gasta mas de la cuota diaria de la IA.';
$string['nocompetenciesavailable'] = 'Todavia no hay ninguna competencia con un agente activo y con recursos habilitados. Pide a un administrador que lo configure en Motor RAG SaberPro - Agentes antes de agregar esta actividad.';

// Examen por bloques: pantalla de espera y encabezado de cada bloque.
$string['buildingdesigntitle'] = 'Estamos disenando tu simulacro';
$string['buildingdesignmessage'] = 'Primero se define la estructura del examen: que textos, tablas y graficos lleva y de que tratan. Despues se genera cada bloque de preguntas.';
$string['buildingdesignstep'] = 'Disenando la estructura...';
$string['buildinggeneratestep'] = 'Generando los bloques de preguntas';
$string['blockgroup_text'] = 'Responde las preguntas {$a->first} a {$a->last} de acuerdo con el siguiente texto';
$string['blockgroup_table'] = 'Responde las preguntas {$a->first} a {$a->last} de acuerdo con la siguiente tabla';
$string['blockgroup_chart'] = 'Responde las preguntas {$a->first} a {$a->last} de acuerdo con el siguiente grafico';
$string['blockgroup_other'] = 'Responde las preguntas {$a->first} a {$a->last} de acuerdo con la siguiente informacion';
$string['readother'] = 'Analiza la siguiente informacion';
$string['stimulusregion'] = 'Material para responder';
$string['navblock'] = 'Preguntas {$a->first} a {$a->last}';
$string['codelanguage'] = 'Lenguaje: {$a}';
$string['viewdatatable'] = 'Ver los datos en una tabla';
$string['valuecolumn'] = 'Valor';
$string['seestimulus_text'] = 'Ver el texto';
$string['seestimulus_table'] = 'Ver la tabla';
$string['seestimulus_chart'] = 'Ver el grafico';
$string['seestimulus_other'] = 'Ver la informacion';
$string['backtoquestion'] = 'Volver a la pregunta';
$string['scrollhinttable'] = 'Desliza la tabla hacia los lados para verla completa';
$string['scrollhintcode'] = 'Desliza el codigo hacia los lados para verlo completo';
$string['privacy:metadata:saberpro_attempt_block'] = 'Un bloque de un intento: el estimulo (texto, tabla, grafico...) que comparten una o varias preguntas.';
$string['privacy:metadata:saberpro_attempt_block:recurso'] = 'El tipo de estimulo del bloque.';
$string['privacy:metadata:saberpro_attempt_block:plan'] = 'El diseno del bloque: tema y evidencia de cada pregunta.';
$string['privacy:metadata:saberpro_attempt_block:estimulo'] = 'El estimulo generado del bloque.';

$string['viewintrotext'] = 'Esta actividad genera un simulacro de practica para la competencia: {$a}.';
$string['startattempt'] = 'Iniciar simulacro';
$string['noattemptcapability'] = 'No tienes permiso para responder esta actividad.';

$string['buildingmessage'] = 'Cada pregunta se genera en este momento, solo para ti. Suele tomar menos de un minuto.';
$string['buildingprogress'] = 'Preguntas generadas: {$a}';
$string['buildingtitle'] = 'Estamos construyendo tu simulacro';
$string['buildingprogresslabel'] = 'Preguntas listas';
$string['buildinglongwaittitle'] = 'Esto esta tardando mas de lo normal';
$string['buildinglongwait'] = 'Puede pasar cuando hay mucha demanda en el servicio de IA. Puedes cerrar esta pagina con tranquilidad: te enviaremos una notificacion de Moodle apenas tu simulacro este listo.';
$string['backtocourse'] = 'Volver al curso';
$string['backtoactivity'] = 'Volver a la actividad';
$string['attempterrorhelp'] = 'Fue un problema temporal del servicio que genera las preguntas, no algo que hayas hecho. Puedes intentarlo de nuevo en unos minutos.';
$string['technicaldetail'] = 'Detalle tecnico';
$string['attempterror'] = 'No se pudo construir tu prueba de practica esta vez.';
$string['retryattempt'] = 'Intentar de nuevo';
$string['submitanswer'] = 'Enviar respuesta';
$string['correct'] = 'Correcto';
$string['incorrect'] = 'Incorrecto';
$string['yourchoicewas'] = 'Tu respuesta:';
$string['correctwas'] = 'la respuesta correcta era';
$string['attemptcompletedmessage'] = 'Ya respondiste todas las preguntas de este intento.';
$string['readfirst'] = 'Lee el siguiente texto antes de responder';
$string['yourscore'] = 'Tu resultado: {$a}';
$string['reviewweakareas'] = 'Tu desempeño por evidencia en este intento (esto es diagnostico, no una calificacion)';

$string['examprogress'] = 'Respondidas {$a->answered} de {$a->total}';
$string['correctsofar'] = 'Aciertos: {$a}';
$string['questionnavigation'] = 'Navegacion entre preguntas';
$string['questionxofy'] = 'Pregunta {$a->number} de {$a->total}';
$string['statuspending'] = 'Sin responder';
$string['statuscorrect'] = 'Correcta';
$string['statusincorrect'] = 'Incorrecta';
$string['readtable'] = 'Analiza la siguiente tabla';
$string['readchart'] = 'Observa el siguiente grafico';
$string['selectoptionhint'] = 'Selecciona una opcion para continuar';
$string['youranswer'] = 'Tu respuesta';
$string['correctanswer'] = 'Respuesta correcta';
$string['whyfeedback'] = 'Por que es asi';
$string['evidenceassessed'] = 'Evidencia evaluada: {$a}';

$string['resulttitle'] = 'Tu resultado';
$string['correctanswersof'] = '{$a->correct} de {$a->total} respuestas correctas';
$string['bandexcellent'] = 'Excelente trabajo';
$string['bandexcellenttext'] = 'Dominas la mayoria de las evidencias evaluadas. Sigue practicando para mantener el nivel.';
$string['bandgood'] = 'Vas por buen camino';
$string['bandgoodtext'] = 'Tienes una base solida. Si refuerzas las evidencias marcadas, notaras la diferencia en el proximo intento.';
$string['bandweak'] = 'Hay temas por reforzar';
$string['bandweaktext'] = 'Revisa la explicacion de cada pregunta y practica las evidencias marcadas. Cada intento te acerca a tu meta.';
$string['kpicorrect'] = 'Correctas';
$string['kpiincorrect'] = 'Incorrectas';
$string['kpievidences'] = 'Evidencias evaluadas';
$string['performancebyevidence'] = 'Desempeño por evidencia';
$string['performancebyevidencehelp'] = 'Porcentaje de aciertos en cada evidencia evaluada en este simulacro.';
$string['chartaria'] = 'Grafico de barras con el porcentaje de aciertos por evidencia en este simulacro';
$string['toreinforce'] = 'Para reforzar';
$string['yourstrengths'] = 'Tus fortalezas';
$string['noweakareas'] = 'Ninguna evidencia quedo por debajo del 50%. ¡Muy bien!';
$string['nostrongareas'] = 'Todavia no hay evidencias dominadas en este intento. ¡Sigue practicando!';
$string['answermap'] = 'Mapa de respuestas';
$string['answermaphelp'] = 'Toca un numero para ir a esa pregunta y revisar su explicacion.';
$string['newattempt'] = 'Hacer otro simulacro';
$string['reviewanswers'] = 'Revisa tus respuestas';

$string['heroeyebrow'] = 'Simulacro Saber Pro';
$string['herotext'] = 'Preguntas generadas para ti con inteligencia artificial, alineadas al modelo de evaluacion por evidencias del ICFES. Practica a tu ritmo y descubre que reforzar.';
$string['factquestions'] = '{$a} preguntas';
$string['factfeedback'] = 'Retroalimentacion inmediata';
$string['factdiagnostic'] = 'Diagnostico, sin nota';
$string['continueattempt'] = 'Continuar simulacro';
$string['attemptinprogress'] = 'Tienes un simulacro en curso';
$string['howitworks'] = 'Como funciona';
$string['howitworkshelp'] = 'Tres pasos para practicar con preguntas nuevas en cada intento.';
$string['step1title'] = 'Genera tu prueba';
$string['step1text'] = 'Creamos preguntas nuevas para ti cada vez que inicias un simulacro.';
$string['step2title'] = 'Responde y aprende';
$string['step2text'] = 'Despues de cada respuesta ves si acertaste y por que.';
$string['step3title'] = 'Mide tu avance';
$string['step3text'] = 'Al terminar ves tu desempeño por evidencia y que te conviene reforzar.';
$string['yourprogress'] = 'Tu progreso';
$string['resultbyattempt'] = 'Resultado por simulacro';
$string['yourprogresshelp'] = 'Porcentaje de aciertos de cada simulacro completado en esta actividad.';
$string['progresschartaria'] = 'Grafico de lineas con el porcentaje de aciertos de cada simulacro completado';
$string['progressneedsmore'] = 'Completa otro simulacro para ver tu evolucion en un grafico.';
$string['lastresult'] = 'Ultimo resultado';
$string['bestresult'] = 'Mejor resultado';
$string['completedattempts'] = 'Simulacros completados';

$string['viewreport'] = 'Ver reporte de resultados';
$string['reportintro'] = 'Que evidencias domina menos el curso, y el detalle por estudiante - esto es diagnostico, no una calificacion.';
$string['noreportdatayet'] = 'Todavia no hay estudiantes con intentos completados en esta actividad.';
$string['summarybyevidence'] = 'Resumen por evidencia (todo el curso)';
$string['commonerrorsincourse'] = 'Errores mas comunes en el curso';
$string['errorcount'] = 'Veces registrado';
$string['detailbystudent'] = 'Detalle por estudiante';
$string['studentsummaryintro'] = 'Un resumen por estudiante - usa "Ver detalles" para el desglose completo por evidencia de cada uno, sin mezclar todos los registros en una sola tabla.';
$string['evidence'] = 'Evidencia';
$string['studentswhoattempted'] = 'Estudiantes que la han intentado';
$string['successrate'] = '% de acierto';
$string['studentsstruggling'] = 'Estudiantes con dificultad (dominio bajo)';
$string['student'] = 'Estudiante';
$string['attempts'] = 'Intentos (aciertos/total)';
$string['mastery'] = 'Dominio';
$string['lastdiagnostic'] = 'Ultimo diagnostico';
$string['noaccess'] = 'Este intento no te pertenece.';
$string['questionsomittedmessage'] = 'Una o mas preguntas se omitieron automaticamente porque su tabla o grafico no se pudo mostrar. No cuentan en tu resultado.';

$string['evidencesevaluated'] = 'Evidencias evaluadas';
$string['overallaccuracy'] = '% acierto general';
$string['weakestevidence'] = 'Evidencia mas debil';
$string['viewdetails'] = 'Ver detalles';
$string['backtoreport'] = 'Volver al reporte';
$string['reportforstudent'] = 'Reporte de {$a}';
$string['nodataforstudent'] = 'Este estudiante no tiene datos registrados para esta competencia.';
$string['studentattempts'] = 'Intentos en esta actividad';
$string['attemptdate'] = 'Fecha';
$string['scorelabel'] = 'Puntaje';
$string['statuslabel'] = 'Estado';

$string['reporttitle'] = 'Resultados del curso';
$string['factparticipants'] = '{$a} estudiantes participantes';
$string['factcompleted'] = '{$a} simulacros completados';
$string['kpiparticipants'] = 'Estudiantes participantes';
$string['kpicompleted'] = 'Simulacros completados';
$string['kpicourseaccuracy'] = 'Acierto promedio del curso';
$string['kpineedsupport'] = 'Necesitan apoyo';
$string['kpineedsupportsub'] = 'Acierto general menor al 50%';
$string['coursedistribution'] = 'Distribucion del curso';
$string['coursedistributionhelp'] = 'Estudiantes agrupados segun su porcentaje de acierto general.';
$string['bandsupport'] = 'Necesita apoyo';
$string['bandsupportrange'] = 'Menos de 50%';
$string['bandprogress'] = 'En progreso';
$string['bandprogressrange'] = 'Entre 50% y 74%';
$string['bandmastery'] = 'Buen dominio';
$string['bandmasteryrange'] = '75% o mas';
$string['summarybyevidencehelp'] = 'Porcentaje de aciertos del curso en cada evidencia, de la mas debil a la mas fuerte.';
$string['evidencechartaria'] = 'Grafico de barras con el porcentaje de aciertos del curso por evidencia';
$string['commonerrorshelp'] = 'Tipo de error del ultimo fallo registrado en cada evidencia, sumado entre todos los estudiantes. Muestra que conviene trabajar en clase.';
$string['noerrorsyet'] = 'Todavia no hay errores registrados en el curso.';
$string['errorshare'] = '{$a}% de los errores';
$string['searchstudent'] = 'Buscar estudiante por nombre';
$string['filterlabel'] = 'Filtrar por nivel';
$string['filterall'] = 'Todos';
$string['showingstudents'] = 'Mostrando {$a->shown} de {$a->total} estudiantes';
$string['nostudentsmatch'] = 'Ningun estudiante coincide con la busqueda o el filtro.';
$string['studentmeta'] = '{$a->count} simulacros · ultimo {$a->date}';
$string['studentmetanone'] = 'Sin simulacros completados';
$string['level'] = 'Nivel';
$string['studenteyebrow'] = 'Detalle del estudiante';
$string['lastactivity'] = 'Ultima actividad: {$a}';
$string['kpiavgmastery'] = 'Dominio promedio';
$string['studentprogresshelp'] = 'Porcentaje de aciertos en cada simulacro completado en esta actividad.';
$string['studentprogressneedsmore'] = 'Cuando complete dos o mas simulacros, aqui aparecera su tendencia.';
$string['priorities'] = 'Prioridades de refuerzo';
$string['prioritieshelp'] = 'Evidencias con dominio menor al 50%, de la mas debil a la mas fuerte.';
$string['nopriorities'] = 'Ninguna evidencia esta por debajo del 50%.';
$string['masterybyevidence'] = 'Dominio por evidencia';
$string['masterybyevidencehelp'] = 'Dominio acumulado en todos sus simulacros de esta competencia, de la evidencia mas debil a la mas fuerte.';
$string['masterychartaria'] = 'Grafico de barras con el dominio del estudiante por evidencia';
$string['attemptstatus_pending'] = 'Generando';
$string['attemptstatus_ready'] = 'En curso';
$string['attemptstatus_completed'] = 'Completado';
$string['attemptstatus_error'] = 'Con error';

$string['quotadeferredattempt'] = 'Se alcanzo el limite de generacion del momento, se reintentara automaticamente {$a}. No necesitas hacer nada - vuelve mas tarde o espera la notificacion.';
$string['notifready_subject'] = 'Tu simulacro de {$a} ya esta listo';
$string['notifready_body'] = 'Ya se generaron todas las preguntas de tu simulacro de "{$a}". Entra a la actividad cuando quieras para responderlo.';
$string['notiffailed_subject'] = 'No se pudo generar tu simulacro de {$a}';
$string['notiffailed_body'] = 'No se pudo terminar de generar las preguntas de tu simulacro de "{$a}" despues de varios intentos. Entra a la actividad para intentarlo de nuevo.';

$string['privacy:metadata:saberpro_attempt'] = 'Un intento de practica hecho por un estudiante.';
$string['privacy:metadata:saberpro_attempt:userid'] = 'El id del usuario que hizo el intento.';
$string['privacy:metadata:saberpro_attempt:status'] = 'El estado del intento (pending, ready, completed, error).';
$string['privacy:metadata:saberpro_attempt:timestarted'] = 'La hora en que empezo el intento.';
$string['privacy:metadata:saberpro_attempt:timefinished'] = 'La hora en que se completo el intento.';
$string['privacy:metadata:saberpro_attempt_item'] = 'Una pregunta respondida dentro de un intento.';
$string['privacy:metadata:saberpro_attempt_item:questionpayload'] = 'La pregunta generada, sus opciones y la retroalimentacion.';
$string['privacy:metadata:saberpro_attempt_item:chosenoption'] = 'La opcion elegida por el estudiante.';
$string['privacy:metadata:saberpro_attempt_item:iscorrect'] = 'Si la opcion elegida era correcta.';
$string['privacy:metadata:saberpro_attempt_item:timeanswered'] = 'La hora en que se respondio la pregunta.';
$string['privacy:metadata:saberpro_rag_engine'] = 'Se envia una etiqueta generica de tema (la competencia del intento) a Google Gemini y Supabase para generar y recuperar material de referencia. No se envian datos personales identificables del estudiante.';
$string['privacy:metadata:saberpro_rag_engine:competencytag'] = 'La etiqueta de competencia usada para pedir la generacion.';

// --- Nivel del examen (Saber TyT / Saber Pro) y dificultad objetivo ---
$string['examlevel'] = 'Nivel del examen';
$string['examlevel_help'] = 'Saber TyT (estudiantes de programas tecnicos y tecnologicos) o Saber Pro (pregrado profesional). El nivel cambia el tipo de material, el registro, los recursos disponibles, la demanda cognitiva y la mezcla de dificultad de las preguntas.';
$string['dificultad'] = 'Exigencia';
$string['dificultad_help'] = 'Mueve la mezcla de dificultad del nivel: Inicial pone mas preguntas basicas, Estandar usa la mezcla del nivel y Exigente pone mas preguntas de dificultad alta. La dificultad siempre es relativa al nivel.';
$string['examlevelbadge'] = '{$a->level} · Exigencia {$a->preset}';
$string['difficultyreport'] = 'Acierto por dificultad objetivo';
$string['difficultyreporthelp'] = 'Compara la dificultad que el sistema le asigno a cada pregunta al disenar el examen con el acierto real de los estudiantes (solo intentos del nivel actual de la actividad).';
$string['difficultycol'] = 'Dificultad objetivo';
$string['difficultyquestions'] = 'Preguntas respondidas';
$string['difficultynote_ok'] = 'El acierto baja al subir la dificultad: las palancas de dificultad del agente estan funcionando.';
$string['difficultynote_check'] = 'El acierto no baja al subir la dificultad. Conviene revisar las palancas de dificultad del agente (Motor RAG SaberPro - Agentes) y la claridad de las claves de las preguntas.';
$string['difficultynote_few'] = 'Aun hay pocas respuestas para comparar (se necesitan al menos 5 por dificultad). La dificultad es un objetivo que fija el sistema al disenar el examen, no una medicion.';
$string['privacy:metadata:saberpro_attempt:examlevel'] = 'El nivel del examen (TyT o Pro) del intento.';
$string['privacy:metadata:saberpro_attempt:dificultad'] = 'La exigencia de la actividad cuando se hizo el intento.';
$string['privacy:metadata:saberpro_attempt_item:dificultad'] = 'La dificultad objetivo (1 a 3) de la pregunta.';
$string['privacy:metadata:saberpro_rag_engine:examlevel'] = 'El nivel del examen (TyT o Pro) usado para pedir la generacion.';

// V3: simulacro centralizado, ruta del estudiante, examen por modulos y banco de preguntas.
$string['saberpro:viewreports'] = 'Ver el panel de resultados del simulacro';
$string['saberpro:viewglobalreport'] = 'Ver el reporte global de simulacros del sitio';
$string['cachedef_teacherhub'] = 'Cifras del tablero docente por simulacro';
$string['cachedef_globalreport'] = 'Filas del reporte global de simulacros';
$string['task_importbank'] = 'Cargar el banco de preguntas con las preguntas ya generadas';
$string['task_closeoverdue'] = 'Cerrar los modulos de examen con el tiempo vencido';
$string['task_refreshaggregates'] = 'Recalcular los agregados del panel de resultados';
$string['banknotready'] = 'Las tablas del banco de preguntas todavia no existen (actualiza local_saberpro_rag).';
$string['defaultname'] = 'Simulacro Saber';
$string['allcompetencies'] = 'Todas las competencias';
$string['alllevels'] = 'Todos los niveles';
$string['competency'] = 'Competencia';
$string['continue'] = 'Continuar';
$string['review'] = 'Revisar';
$string['inprogress'] = 'En curso';
$string['notstarted'] = 'Sin empezar';
$string['notyet'] = 'Sin datos';
$string['practiced'] = 'Practicadas';
$string['activitytype'] = 'Actividad';
$string['recentactivity'] = 'Actividad reciente';

// Modos.
$string['mode_diagnostico'] = 'Diagnostico';
$string['mode_real'] = 'Simulacro real';
$string['mode_final'] = 'Simulacro final';
$string['mode_corto'] = 'Corto';
$string['mode_gimnasio'] = 'Gimnasio';
$string['mode_reto'] = 'Reto IA';
$string['continuecorto'] = 'Continuar corto';
$string['continuegym'] = 'Continuar gimnasio';
$string['continuereto'] = 'Continuar reto';

// Tablero del estudiante.
$string['hubgreeting'] = 'Hola, {$a}. Este es tu simulacro: todas tus competencias, tu avance y tu siguiente paso en un solo lugar.';
$string['nextstep'] = 'Tu siguiente paso';
$string['overallmastery'] = 'Dominio general';
$string['factcompetencies'] = '{$a} competencias';
$string['factpractice'] = '{$a} preguntas practicadas';
$string['yourroute'] = 'Tu ruta';
$string['yourcompetencies'] = 'Tus competencias';
$string['toreinforcex'] = 'Para reforzar: {$a}';
$string['viewcompetency'] = 'Ver detalle';
$string['realtitle'] = 'Simulacro real completo';
$string['realtext'] = 'Presenta otra vez todas las competencias con tiempo, como el dia del examen. Te quedan {$a}.';
$string['step_diag'] = 'Diagnostico';
$string['step_train'] = 'Entrenamiento';
$string['step_reto'] = 'Reto IA personalizado';
$string['step_final'] = 'Simulacro final';
$string['step_diag_text'] = 'Un examen real con las {$a} competencias, con tiempo por modulo. Mide tu punto de partida.';
$string['step_train_text'] = 'Cortos y gimnasio por competencia: el gimnasio te da mas de lo que fallas. Llevas {$a} preguntas.';
$string['step_reto_open'] = 'Disponible en: {$a}. Un examen creado por IA para lo que mas te cuesta.';
$string['step_reto_wait'] = 'Se abre en una competencia cuando practicas {$a->practice} preguntas y tu dominio sigue por debajo de {$a->umbral}%.';
$string['step_final_text'] = 'Un examen real con preguntas que nunca has visto. Un solo intento.';
$string['step_final_done'] = 'Completado. Revisa tu resultado y compara con tu diagnostico.';
$string['stepstate_done'] = 'Completado';
$string['stepstate_active'] = 'En curso';
$string['stepstate_open'] = 'Disponible';
$string['stepstate_progress'] = 'En progreso';
$string['stepstate_locked'] = 'Bloqueado';
$string['stepstate_off'] = 'No disponible';
$string['stepaction_start'] = 'Empezar';
$string['stepaction_continue'] = 'Continuar';
$string['next_continue'] = 'Continua tu {$a}';
$string['next_diag'] = 'Presenta tu diagnostico';
$string['next_final'] = 'Presenta tu simulacro final';
$string['next_reto'] = 'Haz tu reto IA de {$a}';
$string['next_gym'] = 'Entrena en el gimnasio de {$a}';

// Reglas de la ruta.
$string['reason_needdiag'] = 'Primero presenta el diagnostico.';
$string['reason_diagdone'] = 'Ya presentaste el diagnostico.';
$string['reason_retodisabled'] = 'El reto IA no esta activo en este simulacro.';
$string['reason_noretos'] = 'Ya usaste tus retos IA de esta competencia.';
$string['reason_needpractice'] = 'Practica {$a} preguntas mas en esta competencia para abrirlo.';
$string['reason_masteryhigh'] = 'Tu dominio ya supera el {$a}%: mejor presenta el simulacro final.';
$string['reason_finalpractice'] = 'Practica {$a->left} preguntas mas en {$a->comp}.';
$string['reason_finalreto'] = 'Haz tu reto IA de {$a} (o sube tu dominio por encima del umbral).';
$string['reason_finaldone'] = 'Ya presentaste el simulacro final.';
$string['reason_norealleft'] = 'Ya usaste los simulacros reales disponibles.';
$string['invalidmode'] = 'Modo de simulacro no valido.';
$string['invalidcompetency'] = 'La competencia no esta configurada en este simulacro.';
$string['examinprogress'] = 'Tienes un examen en curso: terminalo antes de empezar otro.';
$string['devmode'] = 'Modo desarrollo';
$string['devmode_desc'] = 'Para pruebas: la ruta no bloquea ningun modo (diagnostico repetible, examenes reales sin limite, final y reto IA siempre abiertos) y los examenes pueden repetir preguntas ya vistas. Apagarlo antes de usar con estudiantes.';
$string['devmode_banner'] = 'Modo desarrollo activo: todos los modos estan abiertos. Se apaga en Administracion del sitio > Plugins > Actividades > Simulacro.';
$string['modenotavailable'] = 'Todavia no puedes hacer esto: {$a}';
$string['bankempty'] = 'El banco todavia no tiene preguntas para esta competencia y nivel. Avisa a tu docente.';
$string['attemptnotopen'] = 'Este intento ya no admite respuestas.';
$string['sectionclosed'] = 'El tiempo de este modulo ya termino: la respuesta no se guardo.';

// Tablero del docente y portada.
$string['teacherhub'] = 'Panel del docente';
$string['teacherhubintro'] = 'Resumen del curso por competencia. Abre el panel de resultados para ver lo que mas fallan, por afirmacion y evidencia, y el detalle de cada estudiante.';
$string['openresults'] = 'Panel de resultados';
$string['configure'] = 'Configurar';
$string['kpidiagdone'] = 'Diagnosticos';
$string['kpifinaldone'] = 'Finales';
$string['bycompetency'] = 'Por competencia';
$string['bycompetencyhelp'] = 'Promedios por competencia. La ganancia compara el final con el diagnostico de los mismos estudiantes.';
$string['avgdiag'] = 'Diagnostico';
$string['avgfinal'] = 'Final';
$string['avgmastery'] = 'Dominio';
$string['gain'] = 'Ganancia';
$string['banklow'] = 'El banco tiene {$a->banked} preguntas: la ruta pide {$a->needed} unicas por estudiante.';
$string['portadahint'] = 'Para que el tablero ocupe la portada del curso, el simulacro debe estar en la seccion General.';
$string['useasportada'] = 'Usar como portada';
$string['portadamoved'] = 'El simulacro quedo como portada del curso.';
$string['portadaeditnote'] = 'Tablero del simulacro: se muestra a pantalla completa cuando sales del modo edicion.';

// Formulario.
$string['form_exam'] = 'Examen';
$string['form_comps'] = 'Competencias';
$string['form_comps_help'] = 'Marca las competencias del simulacro. Para cada una: preguntas del examen real (diagnostico, reales y final), minutos de su modulo (0 = sin limite), preguntas de un corto y orden. Al lado, cuantas preguntas tiene el banco por nivel.';
$string['form_include'] = 'Incluir';
$string['form_full'] = 'Preguntas';
$string['form_minutes'] = 'Minutos';
$string['form_short'] = 'Corto';
$string['form_order'] = 'Orden';
$string['form_bank'] = 'Banco: {$a}';
$string['form_route'] = 'Ruta del estudiante';
$string['form_ruta'] = 'Ruta completa';
$string['form_ruta_label'] = 'Diagnostico, entrenamiento, reto IA y simulacro final';
$string['form_ruta_help'] = 'Activada, el estudiante sigue la ruta: diagnostico obligatorio, cortos y gimnasio del banco, reto IA con cupo y simulacro final. Desactivada (actividades anteriores), solo hay reto IA por competencia, sin limites.';
$string['form_realextra'] = 'Simulacros reales adicionales';
$string['form_realextra_help'] = 'Examenes completos con tiempo que el estudiante puede presentar despues del diagnostico (ademas del final).';
$string['form_gymsize'] = 'Preguntas por sesion de gimnasio';
$string['form_gymsize_help'] = 'El gimnasio arma practicas cortas del banco cargadas a las evidencias que el estudiante mas falla, sin descuidar las demas.';
$string['form_iaattempts'] = 'Retos IA por competencia';
$string['form_iaattempts_help'] = 'Cuantos examenes personalizados generados por IA puede pedir cada estudiante en cada competencia (0 = sin reto). Cada reto gasta cuota de IA.';
$string['form_iasize'] = 'Preguntas por reto IA';
$string['form_iasize_help'] = 'Tamano del examen personalizado.';
$string['form_iaumbral'] = 'Umbral de dominio (%)';
$string['form_iaumbral_help'] = 'El reto IA de una competencia se abre solo si el dominio del estudiante esta por debajo de este porcentaje. Por encima, se le sugiere el simulacro final.';
$string['form_iaminpractica'] = 'Practica minima antes del reto';
$string['form_iaminpractica_help'] = 'Preguntas de practica (cortos y gimnasio) que el estudiante debe responder en la competencia antes de abrir su reto IA.';
$string['form_finalenabled'] = 'Simulacro final';
$string['form_finalenabled_label'] = 'Ofrecer el simulacro final (preguntas nunca vistas, un intento)';
$string['form_finalminpractica'] = 'Practica minima antes del final';
$string['form_finalminpractica_help'] = 'Preguntas de practica que el estudiante debe responder en CADA competencia antes de abrir el simulacro final. Ademas, en cada competencia debe haber usado su reto IA o superar el umbral.';
$string['form_portada'] = 'Portada del curso';
$string['form_portada_label'] = 'Mostrar el tablero en la pagina del curso';
$string['form_portada_help'] = 'El tablero se pinta como contenido de la actividad en la pagina del curso. En un curso de Secciones personalizadas ocupa todo el ancho; deja el simulacro en la seccion General.';
$string['form_err_nocomp'] = 'Incluye al menos una competencia.';
$string['form_err_range'] = 'Revisa los numeros: preguntas entre 1 y 200, corto entre 1 y 100, minutos entre 0 y 600.';
$string['form_err_between'] = 'Debe estar entre {$a->min} y {$a->max}.';
$string['form_err_onepercourse'] = 'Este curso ya tiene un simulacro: todo se configura en ese (uno por curso).';

// Pantalla del intento: examen por modulos.
$string['examanswered'] = 'Respondidas';
$string['examautosave'] = 'Se guarda sola';
$string['statusunanswered'] = 'Sin responder';
$string['finishsection'] = 'Terminar modulo';
$string['finishsectionconfirm'] = 'Vas a terminar este modulo. Despues no podras cambiar tus respuestas. Continuar?';
$string['finishsectionpending'] = 'Te quedan {n} preguntas sin responder y cuentan como incorrectas. Terminar el modulo de todas formas?';
$string['resultbycompetency'] = 'Resultado por competencia';
$string['unansweredcount'] = '{$a} sin responder';
$string['pausetitle_start'] = 'Antes de empezar';
$string['pausetitle_next'] = 'Llevas {$a->done} de {$a->total} modulos';
$string['pausetext'] = 'Este examen tiene un modulo por competencia. Cada modulo tiene su propio tiempo y puedes descansar entre modulos.';
$string['modulequestions'] = '{$a} preguntas';
$string['moduleminutes'] = '{$a} minutos';
$string['moduledone'] = 'Terminado';
$string['nextmodule'] = 'Siguiente: {$a}';
$string['moduletimerhelp'] = 'El reloj empieza cuando pulsas Iniciar y no se detiene si cierras la pagina.';
$string['modulenofeedback'] = 'Veras los resultados al terminar el examen.';
$string['startmodule'] = 'Iniciar modulo';
$string['pauselater'] = 'Continuar despues';

// Detalle de competencia.
$string['backtohub'] = 'Volver al tablero';
$string['masterybyafirmacion'] = 'Tu dominio por afirmacion';
$string['masterybyafirmacionhelp'] = 'Cada afirmacion del marco del ICFES se mide con varias evidencias. Las barras muestran tu dominio actual en cada una.';
$string['evidenceattempts'] = '{$a->correct} de {$a->attempts}';
$string['yourcommonerrors'] = 'Los errores que mas cometes';
$string['yourcommonerrorshelp'] = 'Que tipo de razonamiento equivocado hay detras de las opciones que eliges cuando fallas.';
$string['noerrorsyetstudent'] = 'Todavia no hay errores registrados en esta competencia.';
$string['nohistoryyet'] = 'Todavia no has presentado nada en esta competencia.';

// Panel de resultados.
$string['reporthubintro'] = 'Todo el simulacro en un solo lugar: por competencia, por afirmacion y evidencia, por tipo de error y por estudiante.';
$string['tab_resumen'] = 'Resumen';
$string['tab_competencias'] = 'Competencias';
$string['tab_estudiantes'] = 'Estudiantes';
$string['scope'] = 'Alcance';
$string['scope_todos'] = 'Todo';
$string['scope_diagnostico'] = 'Solo diagnostico';
$string['scope_final'] = 'Solo final';
$string['datacomputed'] = 'Datos al {$a}';
$string['datanotcomputed'] = 'Datos todavia sin calcular';
$string['refreshnow'] = 'Actualizar ahora';
$string['aggrefreshed'] = 'Datos actualizados.';
$string['heatmap'] = 'Mapa por afirmacion';
$string['heatmaphelp'] = 'Acierto del curso en cada afirmacion de cada competencia: rojo es donde mas fallan.';
$string['nomarco'] = 'Sin afirmaciones en el marco.';
$string['byafirmacion'] = 'Acierto por afirmacion';
$string['evidencemostfailed'] = 'De la evidencia mas fallada a la mas dominada.';
$string['commonerrorshelpv3'] = 'Cuantas veces eligieron un distractor de cada tipo de error (todas las respuestas, no solo la ultima).';
$string['hardestquestions'] = 'Preguntas con menos acierto';
$string['hardestquestionshelp'] = 'Preguntas del banco con al menos 3 respuestas, de la mas fallada a la menos fallada.';
$string['viewquestion'] = 'Ver pregunta';
$string['studentstablehelp'] = 'Un estudiante por fila: diagnostico y dominio por competencia. Ordena por cualquier columna y descarga la tabla.';

// Reporte global.
$string['globalreport'] = 'Reporte global de simulacros';
$string['globalreporteyebrow'] = 'Todos los cursos';
$string['globalreportintro'] = 'Diagnostico frente a final por competencia en cada curso de simulacro, y el resumen por nivel.';
$string['bylevel'] = 'Por nivel';
$string['bycourse'] = 'Por curso';
$string['nstudents'] = '{$a} estudiantes';
$string['diagtofinalhelp'] = 'Cada celda: promedio del diagnostico y del final, ponderado por estudiantes.';
$string['nocoursesyet'] = 'Todavia no hay cursos de simulacro con resultados.';
$string['classicactivity'] = 'actividad clasica';
$string['bankstatus'] = 'Banco de preguntas';
$string['openbank'] = 'Abrir el banco';
$string['bankpreview'] = 'Bloque del banco #{$a}';
$string['backtobank'] = 'Volver al banco';

// Privacidad (v3).
$string['privacy:metadata:saberpro_attempt_section'] = 'Los modulos de un examen por modulos y su tiempo.';
$string['privacy:metadata:saberpro_attempt_section:timestarted'] = 'Cuando el estudiante empezo el modulo.';
$string['privacy:metadata:saberpro_attempt_section:timefinished'] = 'Cuando se cerro el modulo.';
$string['privacy:metadata:saberpro_user_comp'] = 'Resumen del estudiante por competencia en el simulacro.';
$string['privacy:metadata:saberpro_user_comp:userid'] = 'El estudiante.';
$string['privacy:metadata:saberpro_user_comp:diagpct'] = 'Acierto del diagnostico.';
$string['privacy:metadata:saberpro_user_comp:finalpct'] = 'Acierto del simulacro final.';
$string['privacy:metadata:saberpro_user_comp:mastery'] = 'Dominio actual de la competencia.';
$string['privacy:metadata:saberpro_user_comp:lastactivity'] = 'Ultima actividad en el simulacro.';
$string['privacy:metadata:saberpro_skill_profile'] = 'Dominio del estudiante por evidencia del marco (compartido entre simulacros).';
$string['privacy:metadata:saberpro_skill_profile:userid'] = 'El estudiante.';
$string['privacy:metadata:saberpro_skill_profile:competencytag'] = 'La competencia de la evidencia.';
$string['privacy:metadata:saberpro_skill_profile:masterylevel'] = 'El dominio estimado (0 a 1).';
$string['privacy:metadata:saberpro_skill_profile:lastdiagnostico'] = 'El tipo del ultimo error cometido en la evidencia.';
$string['plus_nav_home'] = 'Inicio';
$string['plus_nav_dashboard'] = 'Tablero';
$string['plus_nav_report'] = 'Resultados del curso';
$string['plus_nav_students'] = 'Estudiantes';
$string['plus_nav_bank'] = 'Banco de preguntas';
$string['plus_nav_global'] = 'Reporte global';
$string['plus_nav_settings'] = 'Ajustes de la actividad';
$string['plus_nav_engine'] = 'Motor RAG';
$string['plus_group_simulator'] = 'Simulador';
$string['plus_group_teacher'] = 'Docente';
$string['plus_group_competencies'] = 'Competencias';
$string['plus_teacherrole'] = 'Docente';
$string['plus_badge_done'] = 'Hecho';
$string['plus_pill_mastery'] = '{$a}% dominio';
$string['plus_cta_next'] = 'Siguiente paso';
$string['plus_cta_course'] = 'Mi simulador';
$string['plus_hello'] = 'Hola,';
$string['plus_hello_sub'] = 'Continua tu preparacion para el {$a}';
$string['plus_exam'] = 'Examen';
$string['plus_hero_a'] = 'Prepara tu';
$string['plus_hero_b'] = 'con inteligencia artificial';
$string['plus_hero_text_a'] = 'Diagnostica, entrena y supera la prueba con';
$string['plus_hero_text_b'] = 'simulacros como el real';
$string['plus_hero_text_c'] = 'retos creados por IA';
$string['plus_hero_text_d'] = 'y';
$string['plus_hero_text_e'] = 'resultados por competencia';
$string['plus_next_text'] = 'Te lo recomendamos segun tu ruta y tus resultados.';
$string['plus_go'] = 'Empezar';
$string['plus_route_sub'] = 'Cuatro etapas, como la plataforma: cada una abre la siguiente.';
$string['plus_state'] = 'Estado';
$string['plus_status'] = 'Etapa';
$string['plus_alldone'] = 'Completa';
$string['plus_yourprogress'] = 'Tu progreso';
$string['plus_progress_title'] = 'Vas en {$a}% de dominio';
$string['plus_progress_weak'] = 'Refuerza {$a}';
$string['plus_progress_keep'] = 'Sigue asi: practica todas tus competencias';
$string['plus_progress_none'] = 'Presenta tu diagnostico';
$string['plus_progress_none_line'] = 'Tu dominio aparece al terminarlo';
$string['plus_keeppracticing'] = 'Sigue practicando';
$string['plus_continue_sub'] = 'Tu ruta hacia el {$a}';
$string['plus_viewcompetencies'] = 'Ver competencias';
$string['plus_routeprogress'] = 'Avance de la ruta';
$string['plus_comp_sub'] = 'Practica corta, gimnasio y reto IA para cada competencia.';
$string['plus_nomastery'] = 'Sin dominio todavia';
$string['plus_band_support'] = 'Necesita apoyo';
$string['plus_band_progress'] = 'En progreso';
$string['plus_band_mastery'] = 'Dominada';
$string['plus_band_none'] = 'Sin datos';
$string['plus_academicprogress'] = 'Tu progreso academico';
$string['plus_journey_a'] = 'Tu camino al';
$string['plus_journey_lead'] = 'El simulador de la universidad para llegar al examen de Estado con un plan claro, practica guiada y resultados que puedes revisar.';
$string['plus_feat1_t'] = 'Simulacros como el real';
$string['plus_feat1_x'] = 'Diagnostico y simulacro final con tiempo por modulo, cuadernillo por competencia y preguntas de seleccion multiple.';
$string['plus_feat2_t'] = 'Entrenamiento con IA';
$string['plus_feat2_x'] = 'Cortos, gimnasio y retos creados por inteligencia artificial para lo que mas te cuesta.';
$string['plus_feat3_t'] = 'Resultados por competencia';
$string['plus_feat3_x'] = 'Tu dominio por competencia y por evidencia, para saber exactamente que reforzar.';
$string['plus_teacher_title'] = 'Resultados del curso';
$string['plus_openfull'] = 'Abrir el simulador';
$string['plus_autosave'] = 'Tus respuestas se guardan solas';
$string['plus_nextmodule'] = 'Siguiente modulo';
$string['plus_aiworking'] = 'La IA esta trabajando';
$string['plus_train_tag'] = 'Entrenamiento con IA';
$string['plus_train_title'] = 'Practica esta competencia';
$string['plus_train_line'] = 'Cortos, gimnasio con lo que mas fallas y reto creado por IA';
$string['plus_brand_level'] = 'Simulador {$a}';
$string['plus_scene_reto'] = 'Reto IA';
$string['plus_scene_ai'] = 'Motor IA INCCA';
$string['plus_scene_ai_sub'] = 'Preguntas a tu medida';
$string['plus_scene_route'] = 'Tu ruta: {$a}%';
$string['plus_dock_question'] = 'Pregunta';
$string['plus_dock_of'] = 'de {$a}';
$string['plus_dock_answered'] = 'respondidas';
$string['plus_dock_legend_done'] = 'Respondida';
$string['plus_dock_here'] = 'Estas aqui';
$string['plus_dock_open'] = 'Ver todas las preguntas';
$string['net_offline'] = 'Sin conexion: tus respuestas quedan guardadas en este dispositivo y se envian solas cuando vuelva la red. No cierres esta pagina.';
$string['net_unsaved'] = 'Sin guardar: se enviara al volver la conexion';
$string['net_pendingfinish'] = 'Hay {n} respuestas que todavia no llegan al servidor por falta de conexion. El modulo se cerrara solo en cuanto se guarden.';
