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
 * MVP1+MVP2 (aprobados 2026-09-22): motor de ingesta (Gemini + Supabase) y
 * orquestador RAG que consume mod_saberpro para generar preguntas en vivo.
 * Fase de calidad: marco de referencia MBE (afirmacion -> evidencia ->
 * tarea), taxonomia de distractores con alcance por competencia (relacion
 * muchos-a-muchos, corregida tras confirmar con datos reales que compartirla
 * sin distincion producia distractores incoherentes), formatoitem por
 * agente (autocontenido | con_estimulo, cada uno con su propio contrato
 * JSON), estimulos visuales opcionales (tabla/grafico, Chart.js), y un fix
 * real de red (ConnectException no heredaba de RequestException en la
 * version de Guzzle empaquetada aqui - los timeouts de conexion puros nunca
 * se reintentaban).
 * generate_questions_batch() ahora acepta $excludeenunciados: la generacion
 * en mod_saberpro paso de un solo lote grande a varios lotes pequeños
 * persistidos incrementalmente (ver generate_questions::BATCH_SIZE) - sin
 * decirle al modelo que ya se pidieron otras preguntas en este intento, es
 * facil que un lote repita o case-repita el enunciado de otro.
 * EXAMEN POR BLOQUES (0.5.0, 2026-09-29, plan v2.md): el examen ya no es una
 * lista de preguntas sueltas sino una secuencia de bloques (grupos de
 * preguntas que comparten un estimulo, y preguntas individuales), como los
 * cuadernillos reales del ICFES. Cada agente define su ESTRUCTURA (% de
 * preguntas en grupos, minimo y maximo por estimulo) y su catalogo de
 * RECURSOS habilitados con prioridad (texto, tabla, 13 tipos de grafico,
 * linea de tiempo, codigo, Venn, formulas): agent.formatoitem desaparece y
 * nace local_saberpro_rag_agent_recurso. classes/local/recursos.php es el
 * catalogo, exam_blueprint arma el esqueleto del examen (cuotas por
 * prioridad, tope de diversidad - corrige el sesgo a barras de la version
 * anterior sin depender del prompt), prompt_builder reemplaza el prompt
 * fijo, recurso_validator valida lo que devuelve la IA y rag_orchestrator
 * expone design_attempt() / generate_blocks() en lugar de generate_questions().
 * BUG REAL CORREGIDO (2026-09-23, mismo dia): post_json() reintentaba 3
 * veces en el mismo proceso (hasta 45s cada una) antes de devolver el
 * control - un caso real mostro que eso podia dejar una sola ejecucion de
 * tarea bloqueada 2-4 minutos, y como cron.php de Moodle usa un lock global,
 * eso bloqueaba TODO el cron ese tiempo, retrasando el siguiente reintento
 * diferido de la propia tarea. Se bajo a 2 intentos (1 reintento corto) - la
 * paciencia real ahora vive en el nivel de tarea (mod_saberpro\task\
 * generate_questions::MAX_DEFER_ATTEMPTS, subido de 5 a 30), que no bloquea
 * el proceso mientras espera.
 * Ver DESARROLLO/PLugin _saberpro_ia/plan_saberpro_rag.md para el roadmap
 * completo por fases y avance_saberpro_rag.md para el estado real.
 * AJUSTE REAL (2026-09-24): generate_questions_batch() subio su timeout de
 * 45s a 100s. generateContent es sincrona y sin ID de trabajo consultable
 * despues - un timeout corto no distingue "Gemini fallo" de "Gemini seguia
 * generando una respuesta compleja", y cortar la conexion pierde ese trabajo
 * sin poder recuperarlo (hay que volver a pedirlo entero). Con el fix de "un
 * lote por ejecucion" del lado de mod_saberpro ya hay margen de sobra para
 * esperar mas antes de rendirse.
 * RESPALDO DE LLAVE + MODELO (2026-09-24, pedido explicito del usuario):
 * gemini_client soporta ahora una segunda llave API (proyecto de Google
 * Cloud distinto, ver settings.php) y una lista de modelos de respaldo
 * (FALLBACK_TEXT_MODELS) para chunk_document()/generate_questions_batch() -
 * ante cuota diaria agotada (HTTP 429) en el modelo/llave principal, se
 * prueba el siguiente candidato en vez de rendirse de inmediato. Solo
 * cascada ante 429 (rapido de detectar) - NUNCA ante un timeout de conexion
 * real, porque cambiar de llave/modelo no arregla un problema de red y
 * encadenar varios timeouts largos reproduciria el mismo bug de "Maximum
 * execution time exceeded" recien corregido. embed_text() SOLO rota de
 * llave, nunca de modelo de embedding - mezclar espacios vectoriales
 * distintos en el mismo indice de Supabase corromperia la busqueda semantica
 * de todo lo ya ingerido en silencio. Ver avance_saberpro_rag.md.
 * AMPLIACION REAL (2026-09-24, mismo dia, pedido explicito del usuario): el
 * respaldo de llave/modelo tambien cascadea ahora ante HTTP 5xx real
 * (sobrecarga/"alta demanda"/no disponible - nueva service_unavailable_exception),
 * no solo ante 429. Se distingue de un timeout de conexion porque un 5xx
 * SI es una respuesta de Google (rapida, Google no se queda callado) - a
 * diferencia de un timeout, donde nunca llega respuesta alguna y cascadear
 * si seria caro (ver el bug de "Maximum execution time exceeded" ya
 * corregido). Ese caso (timeout puro) sigue sin cascadear, sin cambios.
 * BUG REAL CORREGIDO (2026-09-24, mismo dia, hallazgo del usuario): sobre
 * 195 preguntas ya generadas en produccion, la opcion B era la correcta un
 * 46% de las veces (deberia ser ~25%) y la D casi no aparecia (4%) - sesgo
 * de posicion conocido de los modelos de lenguaje al generar opcion
 * multiple, no un error de prompt (se confirmo que no hay ningun ejemplo ni
 * instruccion que sugiera B). generate_questions_batch() ahora baraja
 * aleatoriamente en que letra (A/B/C/D) queda cada opcion despues de recibir
 * la respuesta de Gemini, preservando el emparejamiento texto<->tipo de
 * error<->si es la correcta (shuffle_option_positions()) - garantiza una
 * distribucion pareja de verdad sin depender de que el modelo se comporte
 * sin sesgo. Solo aplica a preguntas NUEVAS generadas desde esta version -
 * las 195 ya generadas/respondidas no se tocaron (reescribir la clave de
 * respuesta de intentos historicos ya contestados corromperia si acierto/
 * fallo de estudiantes reales, eso requeriria decision explicita aparte).
 * REDISEÑO DEL PANEL (2026-09-25, pedido explicito del usuario): las 6
 * pantallas de administracion pasan a plantillas Mustache (templates/) con
 * la misma identidad visual de mod_saberpro, pestañas comunes en el orden
 * real de configuracion (marco -> distractores -> agente -> documentos),
 * tablero con "requiere atencion" y estado por competencia (mismas reglas
 * que rag_orchestrator, ver local\overview), formularios en vista enfocada
 * con ayuda lateral, filtros/busqueda (amd/admin.js) y confirmaciones en
 * ventana modal. Sin cambios de esquema ni del motor de ingesta/generacion.
 * QA DE TEXTO (2026-09-29, 0.5.1): las formulas se reparan solo en los agentes que las tienen habilitadas
 * (rag_orchestrator::competency_uses_formulas); formulas() saca la prosa de \text{}, envuelve potencias sueltas y
 * pone en \text{} las palabras usadas como variables; se rechaza el texto con letras cambiadas por numeros
 * ("promoci3n") y la regla de ortografia del prompt ya no muestra las formas rotas. Sin cambios de esquema.
 * AUDITORIA DE LATEX (2026-09-30, 0.5.2): dos reparaciones de 0.5.1 danaban formulas validas. El envoltorio de LaTeX
 * suelto no entendia llaves anidadas (\frac{\text{A}}{\text{B}} quedaba partido en \frac \){...} y MathJax mostraba
 * "\frac" en una caja) y la extraccion de prosa cortaba formulas por dentro de las llaves. Ahora el envoltorio recorre
 * llaves anidadas, la prosa solo se saca del nivel superior, los delimitadores anidados o sueltos se limpian, las
 * fracciones ya guardadas con ese dano se rearman al mostrarlas, la coma decimal "{,}" que el modelo copia al texto
 * normal vuelve a ser "," y dentro de \text{} ya no se escapan "_" ni "%" (MathJax los mostraba con la barra o
 * borraba el texto). El prompt pide la formula completa en un solo \( \) y la coma decimal con llaves solo dentro de
 * ella. Sin cambios de esquema.
 * NIVEL TyT / PRO Y DIFICULTAD (2026-09-30, 0.6.0): el examen conoce su nivel (Saber TyT o Saber Pro) y la dificultad
 * objetivo de cada pregunta. Perfil del agente por nivel (registro, demanda cognitiva, palancas de dificultad, palabras
 * del estimulo, mezcla de dificultad), enfoque y peso por afirmacion, recursos por nivel, tipo de material del RAG
 * (ejemplares de preguntas vs marco conceptual) con recuperacion filtrada por nivel, auditor determinista de items
 * (longitud de opciones, frases de evasion, tipos de error repetidos) y verificacion opcional de claves con IA (ajuste
 * verifyclaves). Ver DESARROLLO/PLugin _saberpro_ia/auditoria_nivel_dificultad.md.
 * BANCO DE PREGUNTAS (2026-10-01, 0.7.0, plan v3 en DESARROLLO/PLugin _saberpro_ia/v3.md): tablas bank_block y
 * bank_item, services\bank_service (insertar sin validar salvo copias exactas, limpieza de citas a letras, indice en
 * cache MUC, retirar), ensamblador puro local\bank_assembler (arma un examen del banco por peso de evidencia, mezcla
 * de dificultad y bloques ya vistos) y pestana Banco en el panel. La generacion de lotes queda fuera a pedido del
 * usuario: el banco se llena con las preguntas ya generadas (tarea import_bank de mod_saberpro) y con lo que produce
 * cada reto IA.
 *
 * GENERACION AUTOMATICA DEL BANCO (2026-10-01, 0.8.0): tarea programada generate_bank_batch (cada 5 minutos, un lote de
 * 10 preguntas) que llena cada seccion (competencia x nivel) hasta su objetivo (250 por defecto, configurable en la pestana
 * Banco). Reutiliza design_attempt y generate_blocks (misma estructura y calidad que un reto con IA) con verificacion de clave
 * obligatoria, filtro de parecido contra el banco (local\similarity), reserva del simulacro final repartida en el tiempo, tope
 * diario de llamadas (local\usage), pausas ante cuota agotada o caida del servicio y candado contra lotes simultaneos. La
 * retroalimentacion ya no cita letras de opciones (regla 13 del prompt y limpieza al terminar el bloque). La pestana
 * Banco avisa cuando el cron de Moodle lleva mas de 15 minutos sin arrancar (la tarea no corre sin cron).
 *
 * MODO PREVIEW (2026-10-05, 0.8.1): ajuste "Modo preview" (previewmode) en Administracion del sitio > Plugins > Plugins
 * locales > Motor RAG SaberPro, pensado para presentar el funcionamiento sin el diseno. Lo leen este plugin y mod_saberpro.
 * Apagado (por defecto) no cambia nada: styles.css, plantillas y HTML quedan como estaban. Encendido, las pantallas salen con
 * otra clase raiz (sprag-lite en lugar de sprag-app; local\preview::apply) y styles_boost.css (acotado a esa clase) pone una
 * interfaz minima con la misma estructura, apoyada en el aspecto basico de Moodle/Snap. Moodle junta el styles.css de todos
 * los plugins en el CSS del tema, por eso no se carga uno u otro segun el ajuste: se cambia la clase raiz. Sin cambios de
 * esquema.
 *
 * INGESTA POR ETAPAS (2026-10-06, 0.9.0): la ingesta de documentos ya no depende de que Gemini lea, trocee y devuelva el
 * documento entero en una sola respuesta (techo de ~20 paginas: 65 mil tokens de salida y 150 s; la Constitucion del 91, de
 * 108 paginas, gasto 12 intentos y una hora de cron sin un solo fragmento). Ahora cada documento pasa por etapas con puntos de
 * control en la base de datos (services\ingest_engine): extract (PHP puro con una libreria de PDF incluida en classes/vendor,
 * que lee tambien PDF protegidos, Word y texto), ocr (solo las paginas sin texto, o los PDF muy grandes, se leen con Gemini por
 * ventanas de paginas a traves de la Files API), chunk (troceo mecanico local\chunker) y embed (batchEmbedContents y un INSERT
 * masivo a Supabase por lote). Una cadena de tareas adhoc (task\ingest_run) hace un lote tras otro sin tiempo muerto y un
 * vigilante programado (task\ingest_watchdog) la revive si muere; los fallos tienen contador propio (sin los 12 reintentos de
 * Moodle), los 429 se leen (por minuto o por dia) y hay topes diarios por llave para embeddings y lectura con IA. El panel de
 * documentos permite pausar, reanudar, reintentar, empezar de cero y ELIMINAR (antes no habia como), con interruptor general.
 * Esquema: columnas de etapa y estado en knowledge_asset, pagefrom/pageto e indice en knowledge_chunk y tabla knowledge_page.
 * IDENTIDAD INCCA (2026-10-13, 0.10.1): menu lateral propio (emblema de la universidad, perfil con anillo de dominio, ruta
 * por pasos, competencias con barra); el menu, el fondo y la barra del examen siguen al encabezado de Snap cuando headroom
 * lo esconde (--spp-top en vivo, --spp-head fijo); selects y filas de formulario sin el resaltado blanco de Snap. Sin
 * cambios de esquema.
 * GOBERNANZA (2026-10-14, 0.11.0): quien puede hacer que se decide por permisos, nunca por nombre de rol. local\governance
 * agrupa las funciones del motor y de la actividad en 9 areas (una capacidad cada una, nueva: managegovernance) y todas las
 * pantallas y servicios pasan por governance::guard(), que registra accesos negados, acciones de gestion y consultas de
 * datos de otras personas en local_saberpro_rag_audit (tabla nueva, retencion auditretention, tarea audit_cleanup).
 * Pestana Gobernanza: mapa de permisos con dar/quitar a roles (nunca gestion a roles de estudiante), riesgos con su
 * correccion, cobertura del codigo y registro. El area de estudiante no se concede por ser administrador del sitio.
 *
 * PAQUETE INICIAL (0.11.1): el zip de instalacion trae la carpeta paquete/ (agentes, marco, ingesta, vectores; sin preguntas ni llaves)
 * y la pantalla instalar_paquete.php la carga (solo administradores del sitio). Sin cambios de esquema.
 *
 * 0.11.2: bank_batch.generated (palabra reservada de MySQL 8, la tabla no se creaba) pasa a generatedcount.
 *
 * 0.12.0 (2026-10-15): carga de preguntas al banco desde CSV (import_bank.php, local\bank_csv): validar, guardar como
 * aprobadas o borrador, sin duplicar; descarga del banco y de la plantilla en el mismo formato. Sin cambios de esquema.
 *
 * 0.12.1 (2026-10-15, auditoria de rendimiento): los recursos del diseno se sirven por plus/asset.php (cache de un ano,
 * gzip y CSS minificado sin depender de Apache); el sprite de iconos sale del HTML (localStorage por version); fondo
 * quieto en el intento (calm). Sin cambios de esquema.
 *
 * 0.12.2 (2026-10-19): el reporte global mostraba un error por las cadenas eyebrow_results y eyebrow_settings que faltaban;
 * el menu lateral ya no lleva el bloque de marca ni el de perfil. Sin cambios de esquema.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_saberpro_rag';
$plugin->version   = 2026101900;
$plugin->requires  = 2024100700; // Moodle 4.5.
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '0.12.2 (Menu sin marca ni perfil; cadenas del reporte global)';
