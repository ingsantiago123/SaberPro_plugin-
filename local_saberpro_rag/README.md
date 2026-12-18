# `local_saberpro_rag` — Motor RAG, Banco y Gobernanza Saber Pro / Saber TyT

Plugin local para **Moodle 4.5+** que implementa el motor completo de inteligencia artificial, ingesta de documentos por etapas, marco de referencia MBE del ICFES, taxonomia de distractores, banco de preguntas, gobernanza de permisos con auditoria y sistema visual **INCConnection Plus** consumido por `mod_saberpro`.

---

## Ficha tecnica

| Campo | Valor |
|---|---|
| **Componente** | `local_saberpro_rag` |
| **Tipo de plugin** | Local (`local`) |
| **Ruta en Moodle** | `local/saberpro_rag` |
| **Version actual** | `0.12.2` |
| **Build (`$plugin->version`)** | `2026101900` |
| **Moodle requerido** | `4.5.0+` (`2024100700`) |
| **Madurez** | `MATURITY_ALPHA` |
| **Plugin consumidor** | `mod_saberpro` (`>= 0.8.3`) |
| **Libreria embebida** | `smalot/pdfparser 2.13.2` (con descifrado de PDF protegidos, `LGPL-3.0-or-later`) |
| **Licencia** | GNU GPL v3 o posterior |

---

## Modulos funcionales principales

### 1. Ingesta de documentos por etapas (`services/ingest_engine.php`)
- Procesa documentos PDF (incluidos PDF protegidos con clave de usuario vacia), DOCX y TXT sin depender de binarios externos gracias a `classes/vendor/Smalot` (`PdfParser 2.13.2`).
- Cada documento avanza por 4 etapas con puntos de control en BD (`local_saberpro_rag_knowledge_page`):
  1. **`extract`**: extraccion de texto pagina por pagina en PHP puro con medicion de calidad (`local/page_quality.php`).
  2. **`ocr`**: unicamente las paginas sin texto extraible (escaneadas) o PDF muy grandes pasan a Gemini por ventanas via Files API.
  3. **`chunk`**: troceo mecanico (`local/chunker.php`, ~200 palabras por fragmento) diferenciando material de `marco` y `preguntas`.
  4. **`embed`**: embeddings por lotes (`batchEmbedContents` con `gemini-embedding-001` a 768 dims) e insercion masiva en Supabase (`saberpro_knowledge`, lotes de hasta 40 filas, borrando previamente por `moodle_chunk_id` para evitar duplicados en reintentos).
- Se ejecuta con cadena de tareas adhoc (`task/ingest_run`) supervisada por la tarea programada cada minuto `task/ingest_watchdog`. Permite pausar, reanudar, reintentar, reiniciar y eliminar documentos desde `manage_assets.php`.

### 2. Marco de referencia MBE y taxonomia de distractores
- **Marco MBE** (`manage_marco.php`, `cli/seed_marco.php`): catalogo curado de afirmaciones y evidencias por competencia (con pesos y enfoque diferenciado por nivel TyT/Pro). Cada pregunta generada queda anclada a una `evidenciaid` real.
- **Taxonomia de distractores** (`manage_distractor_tipos.php`): catalogo cerrado de tipos de error cognitivo con relacion muchos-a-muchos por competencia (`local_saberpro_rag_distractor_competencia`) enviado como `enum` en el `responseSchema` de Gemini.

### 3. Agentes por competencia, niveles TyT/Pro y examen por bloques
- **Agentes** (`manage_agents.php`): definen `systemprompt`, plantilla de usuario, estructura de bloques (% de preguntas en grupo, minimo/maximo por estimulo), catalogo de recursos habilitados con prioridad (`local_saberpro_rag_agent_recurso`: texto, tabla, 13 tipos de grafico, linea de tiempo, codigo, Venn, formulas) y perfiles diferenciados por nivel **Saber TyT** y **Saber Pro** (`local_saberpro_rag_agent_nivel`).
- **Orquestacion** (`services/rag_orchestrator.php`, `local/exam_blueprint.php`, `local/prompt_builder.php`, `local/recurso_validator.php`, `local/item_auditor.php`):
  - Recupera contexto RAG desde Supabase (`match_saberpro_knowledge`) filtrado por nivel y tipo de material (ejemplares vs marco), degradando limpiamente a *zero-shot* si no hay material ingerido.
  - Diseña el esqueleto del examen con cuotas por prioridad y diversidad de recursos.
  - Aplica auditoria determinista (longitudes, frases de evasion, tipos de error repetidos, reparacion segura de LaTeX), barajado aleatorio de opciones (`shuffle_option_positions()`) para eliminar sesgo de letra B, limpieza de citas a letras en la retroalimentacion y verificacion opcional de claves con IA (`verifyclaves`).

### 4. Banco de preguntas (generacion automatica y carga CSV)
- **Gestion y ensamblado** (`manage_bank.php`, `services/bank_service.php`, `local/bank_assembler.php`): almacena bloques aprobados (`bank_block` / `bank_item`) inmutables (se retiran con `status = 'retirado'`, nunca se borran si ya fueron servidos). El ensamblador arma examenes priorizando peso de evidencia, mezcla de dificultad y bloques no vistos por el estudiante, apoyado en la cache MUC `bankindex`.
- **Generacion automatica** (`services/bank_generator.php`, tarea `generate_bank_batch` cada 5 min): llena cada seccion (`competencia x nivel`) hasta su meta (250 por defecto), con filtro de similitud (`local/similarity.php`), reserva para simulacro final, tope diario por llave (`local/usage.php`) y candado de concurrencia.
- **Importacion y exportacion CSV** (`import_bank.php`, `local/bank_csv.php`): valida filas, permite importar como `aprobado` o `borrador`, evita duplicados mediante `contenthash` y descarga el banco o la plantilla en el mismo formato.

### 5. Gobernanza de 9 permisos y auditoria (`governance.php`)
- `classes/local/governance.php` y `governance_check.php` centralizan la autorizacion de `local_saberpro_rag` y `mod_saberpro` en 9 areas (ver README principal).
- Registra en `local_saberpro_rag_audit` accesos denegados, acciones de gestion y lecturas de datos de otros usuarios; la tarea `audit_cleanup` limpia registros antiguos segun `auditretention` (default 365 dias).

### 6. Paquete de instalacion/migracion (`instalar_paquete.php` y `cli/paquete.php`)
- Exporta e importa entre entornos toda la configuracion operativa (agentes, perfiles, marco MBE, distractores, metas del banco, documentos en File API, paginas, fragmentos y vectores de Supabase) **sin preguntas de banco, intentos ni credenciales**.

### 7. Sistema visual INCConnection Plus y Modo preview
- Hooks en `db/hooks.php` (`before_standard_head_html_generation`, `before_standard_top_of_body_html_generation`, `before_footer_html_generation`) operan unicamente en las pantallas del simulador cuando `plusmode` esta activo, sirviendo assets minificados con cache larga y gzip via `plus/asset.php`.
- `previewmode` cambia la raiz a `sprag-lite` / `saberpro-lite` (`styles_boost.css`) para demostraciones sin el tema visual personalizado.

---

## Permisos (Capabilities)

Definidos en `db/access.php` (todos en `CONTEXT_SYSTEM` y **sin archetypes por defecto**, delegables desde `governance.php` o `Definir roles`):

| Capability | Tipo | Riesgo | Alcance |
|---|---|---|---|
| `local/saberpro_rag:managecontent` | `write` | `RISK_DATALOSS` | Subir, pausar, reintentar y eliminar documentos de la base de conocimiento RAG. |
| `local/saberpro_rag:manageagents` | `write` | `RISK_CONFIG` | Configurar agentes por competencia, prompts, recursos habilitados y perfiles TyT/Pro. |
| `local/saberpro_rag:managemarco` | `write` | `RISK_CONFIG` | Administrar afirmaciones, evidencias del marco MBE y taxonomia de distractores. |
| `local/saberpro_rag:managebank` | `write` | `RISK_CONFIG` | Consultar, retirar, restaurar, importar/exportar CSV y configurar metas del banco. |
| `local/saberpro_rag:managegovernance` | `write` | `RISK_CONFIG \| RISK_PERSONAL` | Ver mapa de permisos, corregir riesgos y consultar el registro de auditoria. |

---

## Ajustes de sitio (`settings.php`)

Disponibles en `Administracion del sitio > Extensiones > Plugins locales > Configuracion del motor RAG SaberPro`:

- `previewmode` (checkbox, default `0`): interfaz minimalista para demostraciones.
- `plusmode` (checkbox, default `0`): activa el diseño INCConnection Plus (prioridad sobre `previewmode`).
- `geminiapikey` (cifrado): llave API primaria de Google AI Studio.
- `geminiapikeysecondary` (cifrado): llave API secundaria de respaldo (proyecto Google Cloud distinto).
- `supabaseurl` (URL): URL base del proyecto de Supabase.
- `supabaseservicekey` (cifrado): llave `service_role` de Supabase.
- `verifyclaves` (`off` / `pro` / `all`, default `pro`): verificacion adicional de clave correcta con IA.
- Ajustes avanzados de ingesta: `ingest_unit_seconds`, `ingest_maxattempts`, `ingest_maxmb`, `ingest_aipages`.
- `auditretention` (entero, default `365`): dias de retencion en `local_saberpro_rag_audit`.

---

## Esquema de base de datos (`db/install.xml`)

El plugin crea **16 tablas** prefijadas con `mdl_local_saberpro_rag_*`:

| Tabla | Proposito |
|---|---|
| `local_saberpro_rag_knowledge_asset` | Metadatos, etapa y estado de cada documento subido (el archivo vive en Moodle File API `filearea = 'asset'`). |
| `local_saberpro_rag_knowledge_chunk` | Fragmentos semanticos extraidos, paginas de origen, vista previa y enlace `externalvectorid` hacia Supabase. |
| `local_saberpro_rag_knowledge_page` | Texto extraido por pagina (punto de control de la ingesta por etapas). |
| `local_saberpro_rag_agent` | Agente por competencia (`systemprompt`, `userprompttemplate` y estructura de bloques). |
| `local_saberpro_rag_agent_recurso` | Recursos/estimulos habilitados por agente y su prioridad en `exam_blueprint`. |
| `local_saberpro_rag_agent_nivel` | Perfil diferenciado de cada agente para `tyt` y `pro`. |
| `local_saberpro_rag_marco_afirmacion` | Afirmaciones del marco MBE por competencia (con pesos y enfoques por nivel). |
| `local_saberpro_rag_marco_evidencia` | Evidencias observables hijas de cada afirmacion. |
| `local_saberpro_rag_distractor_tipo` | Catalogo cerrado de tipos de error cognitivo. |
| `local_saberpro_rag_distractor_competencia` | Relacion muchos-a-muchos entre tipos de distractor y competencias. |
| `local_saberpro_rag_bank_block` | Bloques de preguntas del banco (estimulo compartido o pregunta individual, estado `aprobado`/`borrador`/`retirado`). |
| `local_saberpro_rag_bank_item` | Preguntas canonicas del banco hijas de `bank_block` (con `contenthash` para deduplicacion). |
| `local_saberpro_rag_bank_config` | Meta de preguntas, porcentaje de reserva final y estado de generacion por seccion (`competencia x nivel`). |
| `local_saberpro_rag_bank_batch` | Historial de lotes ejecutados por `generate_bank_batch` (`generatedcount` compatible con MySQL 8). |
| `local_saberpro_rag_ia_uso` | Contador diario de llamadas `generateContent` por proposito y llave (dia de cuota en hora del Pacifico). |
| `local_saberpro_rag_audit` | Registro de gobernanza (accesos negados, gestion y consultas de datos de terceros). |

---

## Tareas, cache y herramientas CLI

### Tareas programadas (`db/tasks.php`) y cache (`db/caches.php`)
- `generate_bank_batch` (`*/5 * * * *`), `ingest_watchdog` (`* * * * *`), `audit_cleanup` (`17 3 * * *`).
- Cache MUC `bankindex` (`MODE_APPLICATION`, aceleracion estatica): indice liviano de bloques aprobados por competencia y nivel.

### Scripts CLI (`cli/`)

```bash
# 1. Sembrar marco MBE y distractores iniciales (idempotente)
php local/saberpro_rag/cli/seed_marco.php

# 2. Completar perfiles y enfoques Saber TyT / Saber Pro (idempotente)
php local/saberpro_rag/cli/seed_niveles.php

# 3. Probar lectura y troceo de un PDF/DOCX/TXT sin BD ni cuota de IA
php local/saberpro_rag/cli/ingest_probe.php --file=/ruta/cuadernillo.pdf --kind=preguntas --dump=5

# 4. Consultar estado o correr unidades de ingesta manualmente
php local/saberpro_rag/cli/ingest_run.php --status
php local/saberpro_rag/cli/ingest_run.php --asset=7 --units=20

# 5. Listar estado del banco o generar un lote manual
php local/saberpro_rag/cli/generate_bank_batch.php --list
php local/saberpro_rag/cli/generate_bank_batch.php --competency=lectura-critica --level=pro --count=10

# 6. Exportar o importar paquete de migracion entre ambientes
php local/saberpro_rag/cli/paquete.php --export --dir=/ruta/paquete
php local/saberpro_rag/cli/paquete.php --import --dir=/ruta/paquete
```

---

## Privacidad (GDPR)

Implementa `\core_privacy\local\metadata\provider`, `\core_privacy\local\request\plugin\provider` y `\core_privacy\local\request\core_userlist_provider` en `classes/privacy/provider.php`: exporta y elimina los registros de `local_saberpro_rag_audit` asociados al usuario (`userid` o `realuserid`) en `CONTEXT_SYSTEM`.

## Licencia

GNU GPL v3 o posterior (`classes/vendor/Smalot` bajo LGPL-3.0-or-later). Copyright (c) 2026 Universidad INCCA de Colombia.
