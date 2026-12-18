# Sistema de Simulacros Saber Pro y Saber TyT con IA y RAG para Moodle 4.5+

Ecosistema completo de **2 plugins de Moodle** y **esquema vectorial de Supabase** desarrollado por la Universidad INCCA de Colombia para diagnosticar, entrenar y evaluar a estudiantes en las pruebas **Saber TyT** y **Saber Pro**, combinando un banco curado de preguntas por bloques, generacion asistida por **Google Gemini** con **RAG (Supabase + pgvector)**, marco de referencia MBE del ICFES y gobernanza centralizada de permisos con auditoria.

---

## Tabla de contenidos

1. [Que necesita el sistema para funcionar](#que-necesita-el-sistema-para-funcionar)
2. [Arquitectura general](#arquitectura-general)
3. [Estructura de este repositorio](#estructura-de-este-repositorio)
4. [Requisitos del sistema](#requisitos-del-sistema)
5. [Guia de instalacion paso a paso](#guia-de-instalacion-paso-a-paso)
6. [Configuracion inicial y carga de datos](#configuracion-inicial-y-carga-de-datos)
7. [Gobernanza de permisos (9 areas)](#gobernanza-de-permisos-9-areas)
8. [Operacion diaria, banco y tareas de cron](#operacion-diaria-banco-y-tareas-de-cron)
9. [Seguridad, resiliencia y privacidad (GDPR)](#seguridad-resiliencia-y-privacidad-gdpr)
10. [Documentacion detallada por componente](#documentacion-detallada-por-componente)
11. [Licencia](#licencia)

---

## Que necesita el sistema para funcionar

El ecosistema completo se apoya en **4 piezas**:

### 1. Plugins de Moodle (incluidos en este repositorio)

| Carpeta en este repo | Componente Moodle | Ruta destino en Moodle | Version | Build | Funcion principal |
|---|---|---|---:|---:|---|
| [`local_saberpro_rag/`](./local_saberpro_rag/) | `local_saberpro_rag` | `local/saberpro_rag` | `0.12.2` | `2026101900` | Motor RAG, ingesta por etapas (PDF/DOCX/TXT + OCR), marco MBE, taxonomia de distractores, agentes por competencia y nivel (TyT/Pro), banco de preguntas (generacion automatica y CSV), gobernanza de 9 areas, paquete de migracion y sistema visual INCConnection Plus / Modo preview. |
| [`mod_saberpro/`](./mod_saberpro/) | `mod_saberpro` | `mod/saberpro` | `0.8.3` | `2026101500` | Actividad de curso de simulacro centralizado (v3) y clasico: ruta del estudiante (diagnostico, cortos, gimnasio, reto IA, simulacro real y simulacro final), examen por bloques con estimulos ricos (tablas, 13 graficos, codigo, Venn, MathJax), guardado resiliente offline, tablero docente y reporte global de sitio. |

### 2. Servicios externos requeridos

| Servicio | Para que se usa | Configuracion |
|---|---|---|
| **Supabase (PostgreSQL + `pgvector`)** | Base de datos vectorial para almacenar fragmentos ingeridos (`saberpro_knowledge`, vectores de 768 dimensiones) y ejecutar busqueda por similitud coseno (`match_saberpro_knowledge`). | Script listo en [`supabase/schema.sql`](./supabase/schema.sql) y guia en [`supabase/README.md`](./supabase/README.md). |
| **Google AI Studio (Gemini API)** | Embeddings (`gemini-embedding-001` a 768 dims), OCR de paginas sin texto y generacion/verificacion estructurada de bloques de preguntas (`gemini-3.5-flash-lite`, con respaldo automatico a `gemini-3.1-flash-lite` y `gemini-2.5-flash-lite`). | Llave primaria (`geminiapikey`) y opcionalmente secundaria (`geminiapikeysecondary`) cifradas en ajustes de `local_saberpro_rag`. |

### 3. Cron de Moodle (obligatorio)
El cron del servidor debe ejecutarse **cada 1 minuto** (`admin/cli/cron.php`): sostiene la ingesta por etapas (`ingest_watchdog` + tareas adhoc `ingest_run`), la generacion automatica del banco (`generate_bank_batch`), la construccion asincrona de retos IA (`generate_questions`), el cierre de modulos cronometrados vencidos (`close_overdue_sections`) y el recalculo de agregados docentes (`refresh_aggregates`).

---

## Arquitectura general

```mermaid
flowchart TD
    ADMIN["Equipo academico / Admin"] --> PANEL["local_saberpro_rag (Panel de control + Gobernanza)"]
    PANEL -->|Sube PDF/DOCX/TXT| ING["Ingesta por etapas: extract PHP -> OCR -> chunk -> embed"]
    ING -->|Vectores 768 dims| SUPA[("Supabase pgvector (saberpro_knowledge)")]
    PANEL -->|Marco MBE + Distractores + Agentes TyT/Pro| DB1[("BD Moodle: 16 tablas local_saberpro_rag_*")]
    PANEL -->|Carga CSV o tarea cada 5 min| BANK["Banco de preguntas aprobado (bank_block / bank_item)"]

    CRON["Cron Moodle (cada 1 min)"] --> ING
    CRON --> BANKGEN["generate_bank_batch (lotes de 10)"]
    BANKGEN -->|RAG match_saberpro_knowledge| SUPA
    BANKGEN -->|JSON Schema + verificacion de claves| GEM["Google Gemini API (llave 1 / llave 2 + fallback)"]
    BANKGEN --> BANK

    EST["Estudiante"] --> MOD["mod_saberpro (Ruta de simulacro v3)"]
    MOD -->|Diagnostico / Cortos / Gimnasio / Real / Final| BANK
    MOD -->|Reto IA personalizado por evidencias debiles| ORCH["rag_orchestrator -> Gemini + Supabase"]
    MOD -->|Guarda intentos, bloques, perfil MBE y resumenes| DB2[("BD Moodle: 9 tablas saberpro_*")]
    MOD -->|AJAX con cola offline + localStorage| WS["6 Web Services mod_saberpro_*"]
    DOC["Docente / Directivo"] --> REP["Tablero docente, reporte por estudiante y reporte global"]
    DB2 --> REP
```

### Separacion limpia entre ambos plugins
- `mod_saberpro` **nunca ejecuta SQL directo** sobre tablas de `local_saberpro_rag`; toda comunicacion ocurre mediante clases PHP publicas (`rag_orchestrator`, `bank_service`, `bank_assembler`, `governance`, `preview`, `plus`).
- `local_saberpro_rag` incluye embebida la libreria `smalot/pdfparser 2.13.2` (con soporte de descifrado de PDF protegidos, namespace prefijado en `classes/vendor/Smalot`), por lo que **no requiere binarios externos** (`pdftotext`, `tesseract`, Python ni servicios adicionales) en el servidor de Moodle.

---

## Estructura de este repositorio

```text
SaberPro_plugin-/
├── README.md                    # Esta guia general del ecosistema
├── .gitignore
├── local_saberpro_rag/          # Plugin local/saberpro_rag (0.12.2)
│   ├── README.md                # Documentacion tecnica de local_saberpro_rag
│   ├── version.php
│   ├── thirdpartylibs.xml
│   ├── amd/                     # JS AMD fuente y minificado
│   ├── classes/                 # APIs, servicios, formularios, vendor PdfParser
│   ├── cli/                     # 6 scripts de administracion y semillas
│   ├── db/                      # access, caches, hooks, install.xml, tasks, upgrade
│   ├── lang/                    # es / en
│   ├── plus/                    # Sistema visual INCConnection Plus (asset.php)
│   └── templates/               # Plantillas Mustache (estandar y Plus)
├── mod_saberpro/                # Plugin mod/saberpro (0.8.3)
│   ├── README.md                # Documentacion tecnica de mod_saberpro
│   ├── version.php
│   ├── amd/                     # JS AMD fuente y minificado (cola resiliente)
│   ├── classes/                 # external WS, local, output, privacy, table, task
│   ├── db/                      # access, caches, install.xml, messages, services, tasks
│   ├── lang/                    # es / en
│   ├── pix/                     # icon.svg
│   └── templates/               # Plantillas Mustache (estandar y Plus)
└── supabase/                    # Infraestructura externa (pgvector + Gemini)
    ├── README.md                # Guia paso a paso para Supabase y Google AI Studio
    └── schema.sql               # DDL completo: extension vector, tabla, indices, RLS y RPC
```

---

## Requisitos del sistema

- **Moodle**: `4.5.0` o superior (`requires = 2024100700`).
- **PHP**: `8.1`, `8.2` o `8.3` con extensiones estandar de Moodle (`curl`, `mbstring`, `zip`, `xml`, `json`, `openssl`).
- **Base de datos Moodle**: MySQL `8.0+` o MariaDB `10.6+` (compatible con palabras reservadas de MySQL 8 desde `0.11.2`).
- **Salida HTTPS del servidor Moodle**:
  - `https://generativelanguage.googleapis.com` (Google Gemini API y Files API).
  - `https://<tu-proyecto>.supabase.co` (Supabase PostgREST y RPC).
- **Cron del sistema**: configurado cada 1 minuto.
- **MathJax y Chart.js**: utiliza los filtros/modulos ya integrados en Moodle 4.5 (`core/chartjs` y `filter_mathjaxloader` activo para competencias con formulas).

---

## Guia de instalacion paso a paso

> **Orden estricto de instalacion**: `mod_saberpro` depende de `local_saberpro_rag >= 2026101900`. Instala siempre **`local_saberpro_rag` primero** (o copia ambas carpetas antes de ejecutar `upgrade.php`).

### Paso 1: Preparar Supabase y Google AI Studio
1. Crea un proyecto en Supabase y ejecuta el script [`supabase/schema.sql`](./supabase/schema.sql) en el **SQL Editor**.
2. Toma nota de la **Project URL** y la **`service_role` key** (nunca la `anon` key).
3. Genera una llave API en Google AI Studio (opcionalmente una segunda llave en otro proyecto de Google Cloud como respaldo ante cuota diaria HTTP 429).
4. Consulta todos los detalles en [`supabase/README.md`](./supabase/README.md).

### Paso 2: Instalar los plugins en Moodle

#### Opcion A: Copia directa en servidor (recomendada)

```bash
# Desde la raiz de Moodle
cp -r /ruta/SaberPro_plugin-/local_saberpro_rag  local/saberpro_rag
cp -r /ruta/SaberPro_plugin-/mod_saberpro        mod/saberpro

php admin/cli/upgrade.php --non-interactive
php admin/cli/purge_caches.php
```

#### Opcion B: Instalacion por ZIP desde la interfaz web de Moodle
Si instalas en `Administracion del sitio > Extensiones > Instalar extensiones`:
1. Arma `local_saberpro_rag.zip` con carpeta raiz interna `saberpro_rag/` (tipo **Plugin local**). Instalalo primero y completa la actualizacion de BD.
2. Arma `mod_saberpro.zip` con carpeta raiz interna `saberpro/` (tipo **Modulo de actividad**). Instalalo despues y completa la actualizacion de BD.
3. En entornos con `opcache.validate_timestamps = Off`, reinicia PHP-FPM tras subir archivos nuevos.

---

## Configuracion inicial y carga de datos

1. **Configurar credenciales y aspecto** en `Administracion del sitio > Extensiones > Plugins locales > Configuracion del motor RAG SaberPro`:
   - `geminiapikey`: llave primaria de Google AI Studio (se guarda cifrada).
   - `geminiapikeysecondary`: llave secundaria opcional de respaldo.
   - `supabaseurl`: `https://<tu-proyecto>.supabase.co`.
   - `supabaseservicekey`: llave `service_role` de Supabase (se guarda cifrada).
   - `verifyclaves`: verificacion de claves con IA (`pro` por defecto, `all` o `off`).
   - `plusmode`: activa el sistema visual **INCConnection Plus** (tiene prioridad sobre `previewmode`).
   - `previewmode`: interfaz minimalista para demostraciones funcionales.
2. **Cargar marco de referencia MBE, distractores y perfiles TyT/Pro**:
   - **Por CLI** (en instalacion nueva):
     ```bash
     php local/saberpro_rag/cli/seed_marco.php
     php local/saberpro_rag/cli/seed_niveles.php
     ```
   - **O mediante Paquete inicial** (si migras agentes, marco, documentos y vectores desde otro ambiente Moodle):
     ```bash
     # Exportar en origen (sin preguntas ni llaves)
     php local/saberpro_rag/cli/paquete.php --export --dir=/ruta/paquete

     # Importar en destino (o via interfaz web local/saberpro_rag/instalar_paquete.php)
     php local/saberpro_rag/cli/paquete.php --import --dir=/ruta/paquete
     ```
3. **Cargar o generar el banco de preguntas**:
   - **Carga masiva CSV** desde `local/saberpro_rag/import_bank.php` (valida filas, detecta duplicados por `contenthash`, permite guardar como `aprobado` o `borrador`, y descarga plantilla/banco en el mismo formato).
   - **Generacion automatica**: activar en la pestaña **Banco** de `local/saberpro_rag/index.php` (la tarea `generate_bank_batch` genera lotes de 10 preguntas cada 5 minutos hasta alcanzar la meta por competencia y nivel).
4. **Habilitar MathJax** en `Administracion del sitio > Extensiones > Filtros > Gestionar filtros` si usas competencias con formulas (por ejemplo, Razonamiento Cuantitativo).
5. **Crear una actividad en un curso**: activar edicion, agregar **Simulacro SaberPro**, elegir nivel (**Saber TyT** o **Saber Pro**), exigencia y competencias activas.

---

## Gobernanza de permisos (9 areas)

Desde `local_saberpro_rag 0.11.0` y `mod_saberpro 0.8.2`, todas las pantallas y servicios web pasan por `local_saberpro_rag\local\governance::guard()`, agrupando el sistema en **9 areas de permiso** (nunca por nombre de rol):

| Area | Capacidad Moodle | Publico | Contexto |
|---|---|---|---|
| `presentar` | `mod/saberpro:attempt` (`doanything = false`) | Estudiantes | Modulo |
| `seguimiento` | `mod/saberpro:viewreports` | Docentes | Modulo |
| `reporteglobal` | `mod/saberpro:viewglobalreport` | Direccion / Motor | Sistema |
| `contenido` | `local/saberpro_rag:managecontent` | Equipo del motor | Sistema |
| `agentes` | `local/saberpro_rag:manageagents` | Equipo del motor | Sistema |
| `marco` | `local/saberpro_rag:managemarco` | Equipo del motor | Sistema |
| `banco` | `local/saberpro_rag:managebank` | Equipo del motor | Sistema |
| `gobernanza` | `local/saberpro_rag:managegovernance` | Equipo del motor | Sistema |
| `ajustes` | `moodle/site:config` (core) | Administrador del sitio | Sistema |

Reglas de separacion integradas:
- Ninguna capacidad de gestion de `local_saberpro_rag` tiene archetypes por defecto ni se permite asignar a roles de estudiante/invitado.
- `presentar` tiene `doanything = false`: ser administrador del sitio no otorga permiso automatico para presentar simulacros como estudiante.
- Todo acceso denegado, accion de gestion y consulta de datos de terceros queda registrado en `local_saberpro_rag_audit`.

---

## Operacion diaria, banco y tareas de cron

| Plugin | Tarea | Tipo | Frecuencia | Proposito |
|---|---|---|---|---|
| `local_saberpro_rag` | `ingest_watchdog` | Programada | Cada 1 min | Reanima la cadena de ingesta por etapas (`ingest_run`) si un worker se detuvo. |
| `local_saberpro_rag` | `ingest_run` | Adhoc | Encadenada | Procesa documentos etapa por etapa (`extract` -> `ocr` -> `chunk` -> `embed`). |
| `local_saberpro_rag` | `generate_bank_batch` | Programada | Cada 5 min | Genera un lote de preguntas aprobadas hasta cubrir la meta de cada seccion (competencia x nivel). |
| `local_saberpro_rag` | `audit_cleanup` | Programada | Diario 03:17 | Purga entradas antiguas de `local_saberpro_rag_audit` segun `auditretention`. |
| `mod_saberpro` | `close_overdue_sections` | Programada | Cada 5 min | Cierra y califica modulos cronometrados cuyo tiempo limite (mas 90 s de gracia) vencio. |
| `mod_saberpro` | `refresh_aggregates` | Programada | Cada 30 min | Recalcula `saberpro_agg` para mantener rapidos los paneles docentes y el reporte global. |
| `mod_saberpro` | `generate_questions` | Adhoc | Por lote | Construye intentos de **Reto IA** en paquetes de hasta 5 preguntas sin partir bloques. |
| `mod_saberpro` | `import_bank` | Adhoc | Bajo demanda | Migra preguntas historicas de intentos previos al banco central. |

---

## Seguridad, resiliencia y privacidad (GDPR)

- **Secretos cifrados**: las llaves de Gemini y la `service_role` key de Supabase se cifran en base de datos (`admin_setting_encryptedpassword` + `classes/api/secrets.php`) y nunca se exponen al navegador.
- **RLS estricto en Supabase**: `saberpro_knowledge` tiene Row Level Security activo sin politicas publicas; la `anon` key no puede leer ni escribir nada.
- **Failover inteligente de IA**: ante cuota diaria (`HTTP 429`) o sobrecarga (`HTTP 5xx`), `gemini_client` rota entre llave primaria/secundaria y modelos de texto de respaldo; nunca mezcla modelos de embedding (evita corromper el espacio vectorial) ni encadena timeouts de red.
- **Resiliencia en el examen**: las respuestas del estudiante se encolan en `localStorage` con reintento automatico si cae la conexion, impidiendo cerrar un modulo con respuestas sin confirmar; los graficos que fallen al renderizar usan Plan B (`skip_item`) sin bloquear el intento.
- **Privacidad (GDPR)**:
  - `local_saberpro_rag` exporta y elimina trazas de auditoria (`local_saberpro_rag_audit`) en `CONTEXT_SYSTEM`.
  - `mod_saberpro` exporta y elimina intentos, bloques, respuestas, secciones, resumenes por competencia y perfil MBE en `CONTEXT_MODULE`, y declara la integracion externa con el motor RAG.

---

## Documentacion detallada por componente

- **[`local_saberpro_rag/README.md`](./local_saberpro_rag/README.md)** — Motor RAG (`0.12.2`), ingesta por etapas, marco MBE, distractores, banco, gobernanza, 16 tablas XMLDB, hooks, ajustes y 6 scripts CLI.
- **[`mod_saberpro/README.md`](./mod_saberpro/README.md)** — Actividad de simulacro (`0.8.3`), ruta v3, examen por bloques, 9 tablas XMLDB, 6 servicios Web AJAX, notificaciones, reportes y caches MUC.
- **[`supabase/README.md`](./supabase/README.md)** — Configuracion paso a paso de Supabase (`pgvector`), script [`schema.sql`](./supabase/schema.sql) y configuracion de Google AI Studio (Gemini).

---

## Licencia

Todos los plugins de este repositorio se distribuyen bajo licencia **GNU GPL v3 o posterior** (`http://www.gnu.org/copyleft/gpl.html`).  
La libreria embebida `smalot/pdfparser 2.13.2` se distribuye bajo **LGPL-3.0-or-later** (ver `local_saberpro_rag/thirdpartylibs.xml`).  
Copyright (c) 2026 Universidad INCCA de Colombia.
