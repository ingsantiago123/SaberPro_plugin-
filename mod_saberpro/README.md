# `mod_saberpro` — Actividad Simulacro Saber Pro y Saber TyT

Modulo de actividad para **Moodle 4.5+** que ofrece a estudiantes una ruta completa de diagnostico, entrenamiento y simulacro para las pruebas **Saber TyT** y **Saber Pro**, y a docentes y directivos paneles analiticos por competencia, evidencia MBE, tipo de distractor y desempeño global del sitio.

---

## Ficha tecnica

| Campo | Valor |
|---|---|
| **Componente** | `mod_saberpro` |
| **Tipo de plugin** | Modulo de actividad (`mod`) |
| **Ruta en Moodle** | `mod/saberpro` |
| **Version actual** | `0.8.3` |
| **Build (`$plugin->version`)** | `2026101500` |
| **Moodle requerido** | `4.5.0+` (`2024100700`) |
| **Dependencias** | `local_saberpro_rag >= 2026101900` (`0.12.2`) |
| **Madurez** | `MATURITY_ALPHA` |
| **Licencia** | GNU GPL v3 o posterior |

---

## Funcionalidades principales

### 1. Simulacro centralizado por curso (v3) y modo clasico
- **Modo centralizado (`ruta = 1`)**: una sola actividad en el curso agrupa todas las competencias configuradas (`saberpro_comp`), pinta el tablero directo en la vista del curso (`saberpro_cm_info_view`) y guia al estudiante en una ruta progresiva:
  1. **Diagnostico inicial**: examen por modulos cronometrados desde el banco.
  2. **Entrenamiento**: practicas **cortas** y **gimnasio** por competencia tomadas del banco, con retroalimentacion inmediata.
  3. **Reto IA**: prueba generada en vivo por `local_saberpro_rag` (con cupo y umbral) enfocada en las evidencias MBE donde el estudiante presenta mayor debilidad (`saberpro_skill_profile`).
  4. **Simulacro real**: examen por modulos cronometrados con pausa entre secciones.
  5. **Simulacro final**: examen con preguntas reservadas nunca vistas por el estudiante.
- **Modo clasico (`ruta = 0`)**: mantiene compatibilidad con instancias previas centradas en retos IA por competencia.
- **Nivel y exigencia**: cada actividad elige **Saber TyT** o **Saber Pro** y exigencia (`inicial`, `estandar`, `exigente`); cada pregunta registra su banda de dificultad objetivo (`1` basica, `2` media, `3` alta).
- Sin nota formal en libro de calificaciones: orientado a diagnostico formativo y preparacion.

### 2. Examen por bloques y estimulos interactivos
- Presenta bloques con estimulo compartido fijo al lado de sus preguntas en escritorio (con accesos rapidos "Ver el texto" / "Volver a la pregunta" y dock inferior en celular).
- Soporta estimulos de texto, tablas de datos, **13 tipos de grafico** renderizados con `core/chartjs`, lineas de tiempo, bloques de codigo, diagramas de Venn y formulas matematicas con MathJax (solo en competencias con formulas).
- **Plan B de graficos**: si el navegador no logra dibujar un grafico, el frontend llama a `mod_saberpro_skip_item` para omitir ese item sin bloquear el avance del intento.
- Los intentos del banco no duplican el JSON de la pregunta: referencian `bankblockid` / `bankitemid` y almacenan una permutacion propia de letras (`optionmap`), guardando `chosenoption` en letra canonica.

### 3. Rendimiento y resiliencia de red (`0.8.3`)
- **Cola offline de respuestas**: `amd/src/simulator_ui.js` guarda respuestas en una cola respaldada por `localStorage` con reintento automatico al recuperar la red, aviso "sin conexion" y bloqueo de cierre de modulo mientras existan respuestas pendientes de confirmar.
- **Tiempo de gracia en servidor**: 90 segundos adicionales sobre `timedue` para absorber latencias de red al cerrar un modulo.
- **Optimizado para concurrencia**: en practica, `submit_answer` devuelve la retroalimentacion directamente sin recargar el estado completo; la creacion de intentos usa insercion por lotes y el polling incorpora reintentos.

### 4. Generacion asincrona de Retos IA y notificaciones
- La tarea adhoc `task/generate_questions` trabaja en dos pasos: diseña los bloques (`design_attempt`) y genera exactamente **un paquete de hasta 5 preguntas por ejecucion** sin partir nunca un bloque, reencolandose (`queue_next_batch`) hasta terminar (evita `Maximum execution time exceeded` en PHP).
- Ante cuota agotada (`429`) o sobrecarga temporal (`5xx`), difiere la tarea automaticamente (hasta 30 reintentos de 180 s) y notifica al estudiante via mensajeria de Moodle (`attemptready` / `attemptfailed` en `db/messages.php`) cuando el reto esta listo.

### 5. Reportes docentes y reporte global de sitio
- **Tablero docente (`view.php` / `report.php`)**: pestañas de resumen, competencias y estudiantes sobre tablas agregadas (`saberpro_user_comp` y `saberpro_agg`) y cache MUC `teacherhub` (TTL 300 s).
- **Reporte individual (`report_student.php`)**: desglose completo por evidencia MBE, banda de dificultad vs acierto real y tipos de distractor mas frecuentes de un estudiante.
- **Vista previa del banco (`bank_preview.php`)**: inspeccion del banco asignado por competencia.
- **Reporte global de sitio (`global_report.php`)**: consolida todos los cursos con simulacro del campus (cache MUC `globalreport`, TTL 600 s).

### 6. Escena INCCA Plus y Modo preview
- Hereda los ajustes `plusmode` y `previewmode` de `local_saberpro_rag`: con `plusmode` activo renderiza la escena animada del emblema institucional, anillo de dominio, barra del examen y dock movil.

---

## Permisos (Capabilities)

Definidos en `db/access.php` y evaluados mediante `local_saberpro_rag\local\governance`:

| Capability | Contexto | Archetypes por defecto | Alcance |
|---|---|---|---|
| `mod/saberpro:addinstance` | `CONTEXT_COURSE` | `editingteacher`, `manager` | Agregar una instancia de Simulacro SaberPro en un curso. |
| `mod/saberpro:view` | `CONTEXT_MODULE` | `student`, `teacher`, `editingteacher`, `manager` | Ver la actividad. |
| `mod/saberpro:attempt` | `CONTEXT_MODULE` | `student` (`doanything = false` en gobernanza) | Presentar diagnosticos, practicas, retos IA y simulacros. |
| `mod/saberpro:viewreports` | `CONTEXT_MODULE` | `teacher`, `editingteacher`, `manager` | Ver tablero docente, reporte del curso y detalle por estudiante. |
| `mod/saberpro:viewglobalreport` | `CONTEXT_SYSTEM` | `manager` | Acceder al reporte global de sitio (`global_report.php`). |

---

## Servicios Web / AJAX (`db/services.php`)

Todas las funciones requieren `mod/saberpro:attempt`, pasan por `governance::guard()` y estan expuestas con `ajax => true`:

| Funcion | Tipo | Descripcion |
|---|---|---|
| `mod_saberpro_request_attempt` | `write` | Crea o retoma un intento (`diagnostico`, `real`, `final`, `corto`, `gimnasio` o `reto`). |
| `mod_saberpro_get_attempt_status` | `read` | Devuelve estado del intento, modulos, bloques visibles y resultados ya revelados. |
| `mod_saberpro_submit_answer` | `write` | Registra la respuesta del estudiante (y devuelve retroalimentacion directa en modo practica). |
| `mod_saberpro_skip_item` | `write` | Plan B de estimulos visuales: omite un item si el navegador no logro renderizar su grafico/tabla. |
| `mod_saberpro_start_section` | `write` | Abre el siguiente modulo de un examen cronometrado e inicia su reloj. |
| `mod_saberpro_finish_section` | `write` | Cierra y califica el modulo abierto de un examen por modulos. |

---

## Esquema de base de datos (`db/install.xml`)

El plugin crea **9 tablas** prefijadas con `mdl_saberpro*`:

| Tabla | Proposito |
|---|---|
| `saberpro` | Instancia de la actividad en un curso (nivel TyT/Pro, exigencia, modo ruta v3 o clasico). |
| `saberpro_comp` | Competencias habilitadas en la instancia con tiempos y cantidades para simulacro real y cortos. |
| `saberpro_attempt` | Intento del estudiante (`diagnostico`, `real`, `final`, `corto`, `gimnasio`, `reto`) con estado, nivel y exigencia. |
| `saberpro_attempt_section` | Modulo cronometrado de un intento por secciones (`timestarted`, `timedue`, `timefinished`). |
| `saberpro_attempt_block` | Bloque de estimulo dentro de un intento (referencia `bankblockid` o guarda estimulo propio en Reto IA). |
| `saberpro_attempt_item` | Pregunta dentro del intento (`bankitemid`, `optionmap`, `chosenoption` canonica, `iscorrect`, `dificultad`). |
| `saberpro_skill_profile` | Perfil global de dominio del estudiante por evidencia MBE (alimenta la personalizacion de Retos IA). |
| `saberpro_user_comp` | Resumen precalculado por instancia, estudiante y competencia (alimenta tablero y tabla de estudiantes). |
| `saberpro_agg` | Agregados estadisticos por instancia (evidencia, afirmacion, distractor, banda e item) para reportes docentes. |

---

## Tareas, notificaciones y caches

- **Tareas programadas (`db/tasks.php`)**:
  - `close_overdue_sections` (`*/5 * * * *`): cierra y califica modulos vencidos.
  - `refresh_aggregates` (`*/30 * * * *`): recalcula `saberpro_agg`.
- **Tareas adhoc (`classes/task/`)**:
  - `generate_questions`: generacion incremental por lotes de Retos IA.
  - `import_bank`: migracion de preguntas historicas al banco de `local_saberpro_rag`.
- **Notificaciones (`db/messages.php`)**: `attemptready` y `attemptfailed` (popup y correo habilitados por defecto).
- **Caches MUC (`db/caches.php`)**: `teacherhub` (TTL 300 s) y `globalreport` (TTL 600 s).
- **Ajustes propios (`settings.php`)**: registra el enlace al Reporte Global y el interruptor opcional `mod_saberpro/devmode` (los ajustes del motor viven en `local_saberpro_rag`).

---

## Instalacion

1. Instalar primero `local_saberpro_rag` (`>= 2026101900`).
2. Copiar esta carpeta como `mod/saberpro` dentro de la raiz de Moodle.
3. Ejecutar:

```bash
php admin/cli/upgrade.php --non-interactive
php admin/cli/purge_caches.php
```

---

## Privacidad (GDPR)

Implementa `\core_privacy\local\metadata\provider`, `\core_privacy\local\request\plugin\provider` y `\core_privacy\local\request\core_userlist_provider` en `classes/privacy/provider.php`:
- Exporta y elimina todos los datos del estudiante en `saberpro_attempt`, `saberpro_attempt_block`, `saberpro_attempt_item`, `saberpro_attempt_section`, `saberpro_user_comp` y `saberpro_skill_profile` dentro de `CONTEXT_MODULE`.
- Declara el enlace de transferencia de metadatos (`competencytag`, `examlevel`) hacia el motor externo `saberpro_rag_engine`.

## Licencia

GNU GPL v3 o posterior. Copyright (c) 2026 Universidad INCCA de Colombia.
