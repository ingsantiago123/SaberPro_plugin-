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

namespace local_saberpro_rag\services;

use local_saberpro_rag\api\gemini_client;
use local_saberpro_rag\api\ingest_cap_exception;
use local_saberpro_rag\api\quota_exceeded_exception;
use local_saberpro_rag\api\service_unavailable_exception;
use local_saberpro_rag\api\supabase_client;
use local_saberpro_rag\local\chunker;
use local_saberpro_rag\local\extractor\page_source;
use local_saberpro_rag\local\ingest_config;
use local_saberpro_rag\local\page_quality;
use local_saberpro_rag\local\text_util;
use local_saberpro_rag\local\usage;

defined('MOODLE_INTERNAL') || die();

/**
 * Motor de ingesta por etapas. Reemplaza al procesamiento de un documento en una sola tarea (una llamada a Gemini que lo leia,
 * troceaba y devolvia entero, y despues un embedding y un INSERT por fragmento): un documento grande excedia el limite de
 * salida y de tiempo, no dejaba puntos de control y Moodle lo reintentaba 12 veces con espera creciente.
 *
 * El documento pasa por etapas y cada unidad de trabajo (run_unit) avanza UNA y guarda su punto de control en la base de datos:
 *
 *   extract  leer las paginas con PHP (local\extractor) y guardarlas en knowledge_page con su calidad
 *   ocr      leer con IA, por ventanas de paginas, las que PHP no pudo leer (PDF escaneado) o todo el PDF si es muy grande
 *   chunk    trocear de forma mecanica (local\chunker): filas de knowledge_chunk con externalvectorid NULL (= sin vector)
 *   embed    vectorizar por lotes (batchEmbedContents) y guardar en Supabase en bloque; al terminar, status = processed
 *
 * Quien llama a run_unit() es la cadena de tareas adhoc task\ingest_run: cada unidad devuelve cuando debe correr la siguiente
 * (ya, a una hora, o nunca) y task\ingest_watchdog revive la cadena si murio. Todo el estado vive en la base de datos, asi que
 * pausar, reanudar o eliminar un documento es cambiar un campo (ver ingestion_service) y nada depende de filas de task_adhoc.
 *
 * Reglas de seguridad:
 * - El contador attempts se suma ANTES de los pasos que pueden matar el proceso (leer un PDF, llamar a la IA, un lote): si
 *   PHP muere por memoria o tiempo, el documento no puede quedar en un bucle; al llegar a ingest_maxattempts pasa a error.
 * - Un 429 por minuto o por dia, un tope diario propio o una caida del servicio son ESPERAS, no fallos: no gastan intentos.
 * - Un lote que se reintenta no duplica nada: se borran de Supabase los vectores de esos fragmentos antes de insertarlos.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ingest_engine {

    /** @var int Segundos de pausa de TODA la ingesta ante una caida de Gemini, de Supabase o de la red. */
    const PAUSA_SERVICIO = 10 * MINSECS;

    /** @var int Segundos de pausa de toda la ingesta cuando falta configurar llaves o la URL de Supabase. */
    const PAUSA_CONFIG = 30 * MINSECS;

    /** @var int Espera base tras un fallo (se multiplica por el numero de fallos seguidos). */
    const ESPERA_FALLO = 5 * MINSECS;

    /** @var int Espera minima ante un 429 por minuto. */
    const ESPERA_MINUTO = 20;

    /** @var int Maximo de paginas de un documento. */
    const MAX_PAGINAS = 3000;

    /** @var int Maximo de fragmentos de un documento. */
    const MAX_FRAGMENTOS = 6000;

    /** @var int Fragmentos por peticion de insercion a Supabase (un lote de 50 pesa unos 700 KB). */
    const SUPABASE_LOTE = 40;

    /** @var int MB maximos de un PDF para la lectura con IA (limite de Gemini: 50 MB o 1000 paginas). */
    const IA_MAX_MB = 50;

    /** @var int Segundos sin arrancar el cron a partir de los que el panel avisa que no esta corriendo. */
    const CRON_DETENIDO = 15 * MINSECS;

    /** @var string[] Codigos de error que no se arreglan reintentando: el documento pasa a error de inmediato. */
    const ERRORES_DEFINITIVOS = ['ingestnotext', 'ingesttoomanypages', 'ingesttoomanychunks', 'ingestpdfunreadable',
        'ingestunsupportedtype', 'ingestdocxinvalid', 'ingestfileunreadable', 'assetfilenotfound', 'ingestaitoobig'];

    /** @var string[] Codigos de error de configuracion: pausan toda la ingesta hasta que alguien configure. */
    const ERRORES_CONFIG = ['geminimissingkey', 'supabasemissingurl', 'supabasemissingkey'];

    /**
     * @var callable[]|object[] Sustitutos de la red para las pruebas, sin gastar cuota ni tocar Supabase: 'embed'
     * (callable de textos a vectores), 'supabase' (objeto con insert_knowledge_chunks, delete_by_chunk_ids y delete_by_asset),
     * 'upload' (callable que devuelve como upload_file) y 'transcribe' (callable de (archivo, desde, hasta) a como
     * transcribe_pages). Vacio en produccion.
     */
    public static array $pruebas = [];

    // ------------------------------------------------------------------
    // Cadena de tareas
    // ------------------------------------------------------------------

    /**
     * Una unidad de trabajo: elige un documento y avanza UNA etapa o lote. Nunca lanza.
     *
     * @param int|null $onlyassetid Limita a un documento (CLI y pruebas).
     * @param bool $force Ignora el interruptor general y la pausa global (corridas a mano por CLI y pruebas): sigue
     *                    respetando el candado, los topes y el ritmo por minuto.
     * @return int|null Cuando debe correr la siguiente unidad: 0 = ahora (queda trabajo), un timestamp futuro = a esa hora
     *                  (espera por ritmo, cuota o pausa), null = no hace falta otra (no hay trabajo o la ingesta esta apagada).
     */
    public static function run_unit(?int $onlyassetid = null, bool $force = false): ?int {
        if (!$force) {
            if (!ingest_config::get('ingest_enabled')) {
                return null;
            }
            $pause = ingest_config::global_pause_until();
            if ($pause > time()) {
                return $pause;
            }
        }
        // La vida maxima del candado cubre una unidad de sobra: si el proceso muere a la fuerza, el candado vence solo.
        $lock = \core\lock\lock_config::get_lock_factory('local_saberpro_rag_ingest')->get_lock('motor', 0, 15 * MINSECS);
        if (!$lock) {
            mtrace('saberpro_rag ingesta: hay otra unidad en curso, se omite esta.');
            return null;
        }
        try {
            return self::run_locked($onlyassetid);
        } catch (\Throwable $e) {
            mtrace('saberpro_rag ingesta: error inesperado: ' . get_class($e) . ': ' . $e->getMessage());
            return time() + MINSECS;
        } finally {
            $lock->release();
        }
    }

    /**
     * Cuerpo de run_unit() con el candado ya tomado.
     *
     * @param int|null $onlyassetid
     * @return int|null
     */
    private static function run_locked(?int $onlyassetid): ?int {
        global $DB;

        $now = time();
        $asset = self::pick_asset($now, $onlyassetid);
        if ($asset === null) {
            $next = (int) $DB->get_field_sql(
                "SELECT MIN(pauseduntil) FROM {local_saberpro_rag_knowledge_asset}
                  WHERE status IN ('pending', 'processing', 'deleting') AND pauseduntil > ?",
                [$now]
            );
            return $next > 0 ? $next : null;
        }

        $label = "documento {$asset->id} ({$asset->name})";
        if ($asset->status !== 'deleting' && (int) $asset->attempts >= ingest_config::get('ingest_maxattempts')) {
            // Murio en el medio mas veces de las permitidas (memoria, tiempo maximo): no se vuelve a intentar solo.
            self::to_error($asset, get_string('ingestcrashed', 'local_saberpro_rag'));
            mtrace("saberpro_rag ingesta: {$label} pasa a error (el proceso se cerro de forma inesperada).");
            return 0;
        }

        $DB->set_field('local_saberpro_rag_knowledge_asset', 'lastrun', $now, ['id' => $asset->id]);
        try {
            if ($asset->status === 'deleting') {
                mtrace("saberpro_rag ingesta: {$label}: eliminando.");
                self::attempt($asset);
                self::purge($asset);
                return 0;
            }
            if ($asset->status === 'pending'
                    && !self::transition($asset, ['pending'], 'processing', ['phase' => 'extract', 'attempts' => 0,
                        'statusdetail' => null, 'pauseduntil' => 0])) {
                return 0; // Lo pausaron o eliminaron justo ahora.
            }
            return self::step($asset, $label);

        } catch (quota_exceeded_exception $e) {
            return self::on_quota($asset, $e, $label);
        } catch (ingest_cap_exception $e) {
            $until = usage::next_reset();
            self::restore_attempt($asset);
            self::wait_asset($asset, $until, get_string($e->a === 'ia' ? 'ingestcap_ia' : 'ingestcap_embed',
                'local_saberpro_rag', userdate($until)));
            mtrace("saberpro_rag ingesta: {$label}: tope diario alcanzado ({$e->a}), sigue " . userdate($until) . '.');
            return self::next_wake($now);
        } catch (service_unavailable_exception $e) {
            self::restore_attempt($asset);
            $until = time() + self::PAUSA_SERVICIO;
            ingest_config::set_global_pause($until);
            mtrace("saberpro_rag ingesta: Gemini no esta disponible, toda la ingesta espera hasta " . userdate($until) . '.');
            return $until;
        } catch (\Throwable $e) {
            return self::on_failure($asset, $e, $label);
        }
    }

    /**
     * Programa un trabajador adhoc para la siguiente unidad (una sola fila viva de la clase).
     *
     * @param int $runat 0 = ahora; un timestamp futuro = a esa hora.
     * @param int|null $excludeid Fila de task_adhoc que NO cuenta como "ya hay uno" (la del trabajador que esta terminando).
     * @param bool $advance Si ya hay un trabajador dormido hasta mas tarde y hay que correr ya, se le adelanta la hora. Las acciones
     *                      del panel (llego trabajo nuevo) lo piden; el vigilante no: un trabajador dormido por el ritmo o por la
     *                      cuota ya sabe a que hora despertar y despertarlo cada minuto seria ruido.
     * @return void
     */
    public static function queue_worker(int $runat = 0, ?int $excludeid = null, bool $advance = true): void {
        global $DB;

        $now = time();
        foreach (self::worker_rows() as $row) {
            if ($excludeid !== null && (int) $row->id === $excludeid) {
                continue;
            }
            $running = !empty($row->timestarted);
            if ($running && (int) $row->timestarted > $now - 15 * MINSECS) {
                return; // Hay un trabajador corriendo: el se ocupa de encolar el siguiente.
            }
            if (!$running) {
                if ($advance && $runat <= $now && (int) $row->nextruntime > $now) {
                    $DB->set_field('task_adhoc', 'nextruntime', $now - 1, ['id' => $row->id]);
                }
                return;
            }
            // Corriendo desde hace mas de 15 minutos: murio sin avisar; se ignora y se encola otro.
        }
        $task = new \local_saberpro_rag\task\ingest_run();
        if ($runat > $now) {
            $task->set_next_run_time($runat);
        }
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Se asegura de que la cadena corra cuando hay trabajo: lo llaman las acciones del panel (subir, reanudar, reintentar) y
     * el vigilante de cada minuto.
     *
     * @param bool $advance Si hay un trabajador dormido, adelantarlo para que corra ya (las acciones del panel); el vigilante
     *                      pasa false: solo le interesa que exista uno.
     * @return void
     */
    public static function kick(bool $advance = true): void {
        if (ingest_config::get('ingest_enabled') && self::has_work()) {
            self::queue_worker(0, null, $advance);
        }
    }

    /**
     * @return bool Si hay documentos esperando turno, en proceso o por eliminar.
     */
    public static function has_work(): bool {
        global $DB;
        return $DB->record_exists_select('local_saberpro_rag_knowledge_asset',
            "status IN ('pending', 'processing', 'deleting')");
    }

    /**
     * @return \stdClass[] Filas vivas de task_adhoc del trabajador (sin agotar sus intentos).
     */
    private static function worker_rows(): array {
        global $DB;
        $rows = $DB->get_records('task_adhoc', ['component' => 'local_saberpro_rag'], 'id ASC',
            'id, classname, attemptsavailable, timestarted, nextruntime');
        return array_filter($rows, static function (\stdClass $r): bool {
            return substr(ltrim((string) $r->classname, '\\'), -10) === 'ingest_run'
                && ($r->attemptsavailable === null || (int) $r->attemptsavailable > 0);
        });
    }

    // ------------------------------------------------------------------
    // Eleccion y etapas
    // ------------------------------------------------------------------

    /**
     * Elige el documento al que le toca: primero los que se estan eliminando, despues por turnos (el que lleva mas tiempo sin
     * trabajo) para que un libro enorme no deje sin servicio a uno chico. Ignora los que esperan.
     *
     * @param int $now
     * @param int|null $onlyassetid
     * @return \stdClass|null
     */
    private static function pick_asset(int $now, ?int $onlyassetid): ?\stdClass {
        global $DB;
        $params = ['now' => $now];
        $extra = '';
        if ($onlyassetid !== null) {
            $extra = ' AND id = :only';
            $params['only'] = $onlyassetid;
        }
        $rows = $DB->get_records_sql(
            "SELECT *
               FROM {local_saberpro_rag_knowledge_asset}
              WHERE status IN ('pending', 'processing', 'deleting') AND pauseduntil <= :now $extra
           ORDER BY CASE WHEN status = 'deleting' THEN 0 ELSE 1 END, lastrun ASC, id ASC",
            $params, 0, 1);
        return $rows ? reset($rows) : null;
    }

    /**
     * Avanza una etapa del documento.
     *
     * @param \stdClass $asset
     * @param string $label
     * @return int|null Ver run_unit().
     */
    private static function step(\stdClass $asset, string $label): ?int {
        switch ((string) $asset->phase) {
            case 'ocr':
                return self::step_ocr($asset, $label);
            case 'chunk':
                return self::step_chunk($asset, $label);
            case 'embed':
                return self::step_embed($asset, $label);
            default:
                return self::step_extract($asset, $label);
        }
    }

    /**
     * Etapa extract: lee con PHP las paginas que faltan y las guarda con su calidad. Cuando termina decide la siguiente
     * etapa: ocr (el documento es un escaneado o la mayoria de sus paginas salieron vacias o ilegibles) o chunk.
     *
     * @param \stdClass $asset
     * @param string $label
     * @return int|null
     */
    private static function step_extract(\stdClass $asset, string $label): ?int {
        global $DB;

        $file = self::stored_file($asset);
        $kind = page_source::kind_for($file->get_filename(), (string) $file->get_mimetype());
        if ($kind === '') {
            throw new \moodle_exception('ingestunsupportedtype', 'local_saberpro_rag');
        }
        if (self::reads_with_ai($asset, $kind, $file)) {
            // PDF escaneado o demasiado grande para PHP: toda la lectura va por IA.
            self::progress($asset, ['phase' => 'ocr']);
            return 0;
        }

        self::attempt($asset);
        $deadline = microtime(true) + ingest_config::unit_seconds();
        $tmp = self::temp_copy($file);
        $source = null;
        try {
            $source = page_source::open($tmp, $kind);
            $count = $source->page_count();
            if ($count < 1) {
                throw new \moodle_exception('ingestnotext', 'local_saberpro_rag');
            }
            if ($count > self::MAX_PAGINAS) {
                throw new \moodle_exception('ingesttoomanypages', 'local_saberpro_rag', '', $count);
            }
            self::progress($asset, ['pagecount' => $count]);

            // Si una unidad anterior murio entre guardar las paginas y anotar el avance, esas filas sobran.
            $DB->delete_records_select('local_saberpro_rag_knowledge_page', 'assetid = ? AND pagenum > ?',
                [$asset->id, (int) $asset->pagesdone]);

            $batch = [];
            $last = (int) $asset->pagesdone;
            for ($n = $last + 1; $n <= $count; $n++) {
                $text = text_util::clean($source->read_page($n));
                $batch[] = (object) [
                    'assetid' => $asset->id, 'pagenum' => $n, 'source' => 'php', 'quality' => page_quality::assess($text),
                    'wordcount' => text_util::words($text), 'content' => $text, 'timecreated' => time(),
                ];
                $last = $n;
                if (count($batch) >= 25 || microtime(true) > $deadline) {
                    $DB->insert_records('local_saberpro_rag_knowledge_page', $batch);
                    self::progress($asset, ['pagesdone' => $last]);
                    $batch = [];
                    if (microtime(true) > $deadline) {
                        break;
                    }
                }
            }
            if (!empty($batch)) {
                $DB->insert_records('local_saberpro_rag_knowledge_page', $batch);
                self::progress($asset, ['pagesdone' => $last]);
            }
        } finally {
            if ($source !== null) {
                $source->close();
            }
            @unlink($tmp);
        }

        self::ok($asset);
        if ((int) $asset->pagesdone < (int) $asset->pagecount) {
            mtrace("saberpro_rag ingesta: {$label}: leyendo paginas {$asset->pagesdone}/{$asset->pagecount}.");
            return 0;
        }

        // Todas las paginas leidas: decidir la siguiente etapa.
        $qualities = [];
        foreach ($DB->get_records('local_saberpro_rag_knowledge_page', ['assetid' => $asset->id], 'pagenum ASC',
                'pagenum, quality') as $p) {
            $qualities[(int) $p->pagenum] = $p->quality;
        }
        $words = (int) $DB->get_field_sql('SELECT SUM(wordcount) FROM {local_saberpro_rag_knowledge_page}
                                            WHERE assetid = ? AND quality <> ?', [$asset->id, page_quality::ILEGIBLE]);
        $needsai = $asset->extractmode === 'auto' && $kind === page_source::KIND_PDF && page_quality::needs_ai($qualities);
        if ($needsai && !empty(gemini_client::key_slots()) && self::ai_possible($file)) {
            mtrace("saberpro_rag ingesta: {$label}: muchas paginas sin texto legible, se leen con IA.");
            self::progress($asset, ['phase' => 'ocr']);
            return 0;
        }
        if ($words < 50) {
            throw new \moodle_exception('ingestnotext', 'local_saberpro_rag');
        }
        mtrace("saberpro_rag ingesta: {$label}: {$asset->pagecount} paginas leidas ({$words} palabras).");
        self::progress($asset, ['phase' => 'chunk']);
        return 0;
    }

    /**
     * Etapa ocr: lee con IA, por ventanas de paginas, lo que PHP no pudo leer. Si el PDF es muy grande o se pidio leerlo con IA,
     * recorre el documento entero en orden; si no, solo las paginas marcadas vacias o ilegibles. El PDF se sube una vez a la
     * Files API y cada ventana lo reutiliza. Una ventana por unidad.
     *
     * @param \stdClass $asset
     * @param string $label
     * @return int|null
     */
    private static function step_ocr(\stdClass $asset, string $label): ?int {
        global $DB;

        $file = self::stored_file($asset);
        $kind = page_source::kind_for($file->get_filename(), (string) $file->get_mimetype());
        if ($kind !== page_source::KIND_PDF) {
            self::progress($asset, ['phase' => 'chunk']);
            return 0;
        }
        if (!self::ai_possible($file)) {
            throw new \moodle_exception('ingestaitoobig', 'local_saberpro_rag', '', self::IA_MAX_MB);
        }
        $sequential = self::reads_with_ai($asset, $kind, $file);
        $cap = ingest_config::get('ingest_aicap');
        $gemini = new gemini_client();

        // Ventana: sequential recorre el documento en orden; si no, desde la primera pagina marcada. Cada fallo seguido de esta
        // etapa la achica a la mitad (una ventana demasiado grande es la causa habitual de una respuesta incompleta).
        $failures = (int) $asset->attempts;
        $window = max(1, intdiv(ingest_config::get('ingest_aipages'), 1 << min($failures, 4)));
        if ($sequential) {
            $from = (int) $asset->pagesdone + 1;
        } else {
            $from = (int) $DB->get_field_sql(
                "SELECT MIN(pagenum) FROM {local_saberpro_rag_knowledge_page}
                  WHERE assetid = ? AND source = 'php' AND quality <> ?", [$asset->id, page_quality::OK]);
            if ($from < 1) {
                return self::finish_ocr($asset, $gemini, $label);
            }
        }
        $to = $from + $window - 1;
        if ((int) $asset->pagecount > 0) {
            $to = min($to, (int) $asset->pagecount);
        }
        if ($sequential && (int) $asset->pagecount > 0 && $from > (int) $asset->pagecount) {
            return self::finish_ocr($asset, $gemini, $label);
        }

        // El archivo de la Files API se reutiliza mientras no venza; si no hay uno vigente se sube AHORA y en esta misma unidad se
        // lee la primera ventana. Un solo intento escrito cubre las dos cosas, y un archivo recien subido que Gemini no deja
        // leer es un fallo normal (cuenta y termina en error): solo uno guardado de una unidad anterior se vuelve a subir.
        $packed = $asset->aifileuri !== null && $asset->aifileuri !== '' ? gemini_client::unpack_file((string) $asset->aifileuri) : null;
        if ($packed !== null && (int) $asset->aifileexpires < time() + 10 * MINSECS) {
            $packed = null;
        }
        $fresh = false;
        self::attempt($asset);
        $previous = gemini_client::set_purpose(usage::IA);
        try {
            if ($packed === null) {
                $tmp = self::temp_copy($file);
                try {
                    $packed = isset(self::$pruebas['upload'])
                        ? (self::$pruebas['upload'])($tmp)
                        : $gemini->upload_file($tmp, 'application/pdf', 'saberpro-asset-' . $asset->id, $cap);
                } finally {
                    @unlink($tmp);
                }
                $fresh = true;
                self::progress($asset, ['aifileuri' => gemini_client::pack_file($packed), 'aifileexpires' => (int) $packed['expires']]);
                mtrace("saberpro_rag ingesta: {$label}: PDF subido a la Files API de Gemini.");
            } else if (!gemini_client::key_has_room((int) $packed['slot'], $cap, usage::IA)) {
                throw new ingest_cap_exception('ia');
            }
            $result = isset(self::$pruebas['transcribe'])
                ? (self::$pruebas['transcribe'])($packed, $from, $to)
                : $gemini->transcribe_pages($packed, $from, $to);
        } catch (\moodle_exception $e) {
            if (!$fresh && $e->errorcode === 'geminiapierror' && preg_match('/HTTP (403|404).*\bfiles?\b/is', (string) $e->a)) {
                // El archivo guardado ya no existe en Gemini (vencio o lo borraron): se descarta y la siguiente unidad lo sube de
                // nuevo. El intento queda sumado.
                self::progress($asset, ['aifileuri' => null, 'aifileexpires' => 0]);
                return 0;
            }
            throw $e;
        } finally {
            gemini_client::set_purpose($previous);
        }

        if ((int) $asset->pagecount === 0 && (int) $result['total'] > 0) {
            if ((int) $result['total'] > self::MAX_PAGINAS) {
                throw new \moodle_exception('ingesttoomanypages', 'local_saberpro_rag', '', (int) $result['total']);
            }
            self::progress($asset, ['pagecount' => (int) $result['total']]);
            $to = min($to, (int) $asset->pagecount);
        }
        $asked = $to - $from + 1;
        if (count($result['pages']) * 2 < $asked) {
            throw new \moodle_exception('ingestaiincomplete', 'local_saberpro_rag', '', "{$from}-{$to}");
        }

        $rows = [];
        foreach ($result['pages'] as $n => $raw) {
            $text = text_util::clean((string) $raw);
            $rows[(int) $n] = ['content' => $text, 'quality' => page_quality::assess($text), 'wordcount' => text_util::words($text)];
        }
        if ($sequential) {
            $DB->delete_records_select('local_saberpro_rag_knowledge_page', 'assetid = ? AND pagenum >= ? AND pagenum <= ?',
                [$asset->id, $from, $to]);
            $batch = [];
            for ($n = $from; $n <= $to; $n++) {
                $r = $rows[$n] ?? ['content' => '', 'quality' => page_quality::VACIA, 'wordcount' => 0];
                $batch[] = (object) ['assetid' => $asset->id, 'pagenum' => $n, 'source' => 'ia', 'quality' => $r['quality'],
                    'wordcount' => $r['wordcount'], 'content' => $r['content'], 'timecreated' => time()];
            }
            $DB->insert_records('local_saberpro_rag_knowledge_page', $batch);
            self::progress($asset, ['pagesdone' => $to]);
        } else {
            foreach ($rows as $n => $r) {
                $DB->execute("UPDATE {local_saberpro_rag_knowledge_page}
                                 SET content = :content, quality = :quality, wordcount = :wc, source = 'ia'
                               WHERE assetid = :assetid AND pagenum = :pagenum AND source = 'php' AND quality <> :ok",
                    ['content' => $r['content'], 'quality' => $r['quality'], 'wc' => $r['wordcount'],
                        'assetid' => $asset->id, 'pagenum' => $n, 'ok' => page_quality::OK]);
            }
            // Las pedidas que el modelo no devolvio no se vuelven a pedir: quedan como pagina de IA sin texto.
            $DB->execute("UPDATE {local_saberpro_rag_knowledge_page} SET source = 'ia', quality = :vacia
                           WHERE assetid = :assetid AND pagenum >= :from AND pagenum <= :to AND source = 'php' AND quality <> :ok",
                ['vacia' => page_quality::VACIA, 'assetid' => $asset->id, 'from' => $from, 'to' => $to, 'ok' => page_quality::OK]);
        }
        self::ok($asset);
        mtrace("saberpro_rag ingesta: {$label}: paginas {$from}-{$to} leidas con IA.");

        if ($sequential && (int) $asset->pagecount > 0 && (int) $asset->pagesdone >= (int) $asset->pagecount) {
            return self::finish_ocr($asset, $gemini, $label);
        }
        return 0;
    }

    /**
     * Cierra la etapa ocr: borra el archivo de Gemini y sigue con el troceo (o falla si no quedo texto).
     *
     * @param \stdClass $asset
     * @param gemini_client $gemini
     * @param string $label
     * @return int|null
     */
    private static function finish_ocr(\stdClass $asset, gemini_client $gemini, string $label): ?int {
        global $DB;
        $packed = $asset->aifileuri ? gemini_client::unpack_file((string) $asset->aifileuri) : null;
        if ($packed !== null && !isset(self::$pruebas['upload'])) {
            $gemini->delete_file($packed);
        }
        self::progress($asset, ['aifileuri' => null, 'aifileexpires' => 0]);
        $words = (int) $DB->get_field_sql('SELECT SUM(wordcount) FROM {local_saberpro_rag_knowledge_page}
                                            WHERE assetid = ? AND quality <> ?', [$asset->id, page_quality::ILEGIBLE]);
        if ($words < 50) {
            throw new \moodle_exception('ingestnotext', 'local_saberpro_rag');
        }
        mtrace("saberpro_rag ingesta: {$label}: lectura con IA terminada ({$words} palabras).");
        self::progress($asset, ['phase' => 'chunk', 'pagesdone' => max((int) $asset->pagesdone, (int) $asset->pagecount)]);
        return 0;
    }

    /**
     * Etapa chunk: trocea las paginas con local\chunker y guarda los fragmentos sin vector.
     *
     * @param \stdClass $asset
     * @param string $label
     * @return int|null
     */
    private static function step_chunk(\stdClass $asset, string $label): ?int {
        global $DB;

        self::attempt($asset);
        $kind = $asset->materialkind === 'preguntas' ? chunker::KIND_PREGUNTAS : chunker::KIND_MARCO;
        $target = ingest_config::get($kind === chunker::KIND_PREGUNTAS ? 'ingest_chunkwords_q' : 'ingest_chunkwords');

        $pages = [];
        $recordset = $DB->get_recordset_select('local_saberpro_rag_knowledge_page', 'assetid = ? AND quality <> ?',
            [$asset->id, page_quality::ILEGIBLE], 'pagenum ASC', 'pagenum, content');
        foreach ($recordset as $p) {
            $pages[] = ['page' => (int) $p->pagenum, 'text' => (string) $p->content];
        }
        $recordset->close();

        $chunks = array_values(array_filter(chunker::split($pages, ['kind' => $kind, 'target' => $target]),
            static fn(array $c): bool => !rag_orchestrator::es_ruido($c['text'])));
        if (empty($chunks)) {
            throw new \moodle_exception('ingestnotext', 'local_saberpro_rag');
        }
        if (count($chunks) > self::MAX_FRAGMENTOS) {
            throw new \moodle_exception('ingesttoomanychunks', 'local_saberpro_rag', '', count($chunks));
        }

        // Si una unidad anterior dejo fragmentos a medias (o con vectores), se parte de cero: el troceo es repetible.
        if ($DB->record_exists('local_saberpro_rag_knowledge_chunk', ['assetid' => $asset->id])) {
            self::supabase()->delete_by_asset((int) $asset->id);
        }
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('local_saberpro_rag_knowledge_chunk', ['assetid' => $asset->id]);
        $now = time();
        $rows = [];
        foreach ($chunks as $i => $c) {
            $rows[] = (object) [
                'assetid' => $asset->id, 'externalvectorid' => null, 'chunkindex' => $i, 'chunktextpreview' => $c['text'],
                'wordcount' => $c['words'], 'timecreated' => $now, 'pagefrom' => $c['pagefrom'], 'pageto' => $c['pageto'],
            ];
            if (count($rows) >= 200) {
                $DB->insert_records('local_saberpro_rag_knowledge_chunk', $rows);
                $rows = [];
            }
        }
        if (!empty($rows)) {
            $DB->insert_records('local_saberpro_rag_knowledge_chunk', $rows);
        }
        self::progress($asset, ['chunkcount' => count($chunks), 'phase' => 'embed']);
        $transaction->allow_commit();
        self::ok($asset);
        mtrace("saberpro_rag ingesta: {$label}: " . count($chunks) . " fragmentos listos para vectorizar.");
        return 0;
    }

    /**
     * Etapa embed: vectoriza un lote de fragmentos pendientes (batchEmbedContents) y los guarda en Supabase en bloque. Respeta
     * el ritmo por minuto (ingest_embedpm): si no cabe ni uno en la ventana en curso, devuelve cuando abre la siguiente.
     *
     * @param \stdClass $asset
     * @param string $label
     * @return int|null
     */
    private static function step_embed(\stdClass $asset, string $label): ?int {
        global $DB;

        $now = time();
        [$room, $opens] = ingest_config::embed_room($now);
        if ($room <= 0) {
            // El ritmo por minuto ya se uso: este documento espera a que abra la ventana (sin mensaje: es lo normal) y la
            // cadena sigue con otro documento si lo hay, o duerme hasta entonces.
            self::wait_asset($asset, $opens, null);
            return self::next_wake($now);
        }
        $take = min(ingest_config::get('ingest_unit_chunks'), $room);
        $rows = $DB->get_records_select('local_saberpro_rag_knowledge_chunk', 'assetid = ? AND externalvectorid IS NULL',
            [$asset->id], 'chunkindex ASC', 'id, chunkindex, chunktextpreview', 0, $take);
        if (empty($rows)) {
            return self::finish($asset, $label);
        }

        self::attempt($asset);
        $rows = array_values($rows);
        $texts = array_map(static fn(\stdClass $r): string => (string) $r->chunktextpreview, $rows);
        $vectors = isset(self::$pruebas['embed'])
            ? (self::$pruebas['embed'])($texts)
            : (new gemini_client())->embed_texts($texts, ingest_config::get('ingest_embedcap'));

        // Pausar o eliminar mientras se vectorizaba: no se escribe nada (el lote se rehace al reanudar).
        if ($DB->get_field('local_saberpro_rag_knowledge_asset', 'status', ['id' => $asset->id]) !== 'processing') {
            self::restore_attempt($asset);
            return 0;
        }

        $supabase = self::supabase();
        $supabase->delete_by_chunk_ids(array_map(static fn(\stdClass $r): int => (int) $r->id, $rows));
        foreach (array_chunk(array_keys($rows), self::SUPABASE_LOTE) as $slice) {
            $payload = [];
            foreach ($slice as $i) {
                $payload[] = [
                    'moodle_asset_id' => (int) $asset->id,
                    'moodle_chunk_id' => (int) $rows[$i]->id,
                    'competencia' => (string) $asset->competencytag,
                    'nivel' => $asset->leveltag !== null && $asset->leveltag !== '' ? (string) $asset->leveltag : null,
                    'content' => (string) $rows[$i]->chunktextpreview,
                    'embedding' => $vectors[$i],
                ];
            }
            foreach ($supabase->insert_knowledge_chunks($payload) as $chunkid => $externalid) {
                $DB->set_field('local_saberpro_rag_knowledge_chunk', 'externalvectorid', $externalid, ['id' => $chunkid]);
            }
        }
        ingest_config::embed_used(count($rows));
        self::ok($asset);

        $left = $DB->count_records_select('local_saberpro_rag_knowledge_chunk', 'assetid = ? AND externalvectorid IS NULL',
            [$asset->id]);
        mtrace("saberpro_rag ingesta: {$label}: vectorizados " . count($rows) . ", faltan {$left}.");
        return $left > 0 ? 0 : self::finish($asset, $label);
    }

    /**
     * Todos los fragmentos ya tienen vector: el documento queda procesado.
     *
     * @param \stdClass $asset
     * @param string $label
     * @return int|null
     */
    private static function finish(\stdClass $asset, string $label): ?int {
        global $DB;
        $total = $DB->count_records('local_saberpro_rag_knowledge_chunk', ['assetid' => $asset->id]);
        // Aviso informativo: paginas que no se pudieron leer y por eso no estan en la base de conocimiento.
        $unread = (int) $DB->count_records_select('local_saberpro_rag_knowledge_page', 'assetid = ? AND quality <> ?',
            [$asset->id, page_quality::OK]);
        // Una portada o una hoja de figuras sin texto es normal: el aviso solo sale si falta una parte apreciable.
        $note = $unread >= 3 && (int) $asset->pagecount > 0 && $unread / (int) $asset->pagecount >= 0.1
            ? get_string('ingestunreadnote', 'local_saberpro_rag', (object) ['n' => $unread, 'total' => (int) $asset->pagecount])
            : null;
        self::transition($asset, ['processing'], 'processed', ['phase' => null, 'chunkcount' => $total, 'attempts' => 0,
            'pauseduntil' => 0, 'statusdetail' => $note]);
        mtrace("saberpro_rag ingesta: {$label}: procesado ({$total} fragmentos).");
        return 0;
    }

    // ------------------------------------------------------------------
    // Eliminar y empezar de cero
    // ------------------------------------------------------------------

    /**
     * Borra un documento por completo: vectores de Supabase, fragmentos, paginas, archivo de Gemini y archivo de Moodle. Si
     * Supabase no responde se lanza la excepcion y el documento sigue en "deleting": se reintenta con espera (un vector
     * huerfano seguiria apareciendo en las busquedas del RAG, asi que no se abandona).
     *
     * @param \stdClass $asset
     * @return void
     */
    public static function purge(\stdClass $asset): void {
        global $DB;
        self::clear_data($asset);
        if ($asset->aifileuri !== null && $asset->aifileuri !== '' && !isset(self::$pruebas['upload'])) {
            $packed = gemini_client::unpack_file((string) $asset->aifileuri);
            if ($packed !== null) {
                (new gemini_client())->delete_file($packed);
            }
        }
        get_file_storage()->delete_area_files(\context_system::instance()->id, 'local_saberpro_rag', 'asset', $asset->id);
        $DB->delete_records('local_saberpro_rag_knowledge_asset', ['id' => $asset->id]);
    }

    /**
     * Borra lo que la ingesta produjo de un documento (vectores, fragmentos y paginas) sin tocar el documento: sirve para
     * eliminarlo y para empezar de cero. Hay que tener el candado del motor.
     *
     * @param \stdClass $asset
     * @return void
     */
    public static function clear_data(\stdClass $asset): void {
        global $DB;
        // Con fragmentos guardados puede haber vectores en Supabase (incluso sin id anotado, si una unidad murio en el medio).
        if ($DB->record_exists('local_saberpro_rag_knowledge_chunk', ['assetid' => $asset->id])) {
            self::supabase()->delete_by_asset((int) $asset->id);
        }
        $DB->delete_records('local_saberpro_rag_knowledge_chunk', ['assetid' => $asset->id]);
        $DB->delete_records('local_saberpro_rag_knowledge_page', ['assetid' => $asset->id]);
    }

    // ------------------------------------------------------------------
    // Errores y esperas
    // ------------------------------------------------------------------

    /**
     * 429 de Google: por minuto = esperar lo que diga el error (sin contar fallo); por dia = esperar al reinicio de la cuota.
     *
     * @param \stdClass $asset
     * @param quota_exceeded_exception $e
     * @param string $label
     * @return int|null
     */
    private static function on_quota(\stdClass $asset, quota_exceeded_exception $e, string $label): ?int {
        if ($e->scope === quota_exceeded_exception::SCOPE_UNKNOWN && $e->retryafter === null) {
            // Google no dijo cual limite fue: se trata como un fallo con espera creciente, no como cuota diaria.
            return self::on_failure($asset, $e, $label);
        }
        self::restore_attempt($asset);
        if ($e->scope === quota_exceeded_exception::SCOPE_DAY) {
            $until = usage::next_reset();
            self::wait_asset($asset, $until, get_string('quotadeferred', 'local_saberpro_rag', userdate($until)));
            mtrace("saberpro_rag ingesta: {$label}: cuota diaria de Gemini agotada, sigue " . userdate($until) . '.');
        } else {
            $until = time() + max(self::ESPERA_MINUTO, (int) $e->retryafter + 3);
            self::wait_asset($asset, $until, get_string('quotaminute', 'local_saberpro_rag', userdate($until, '%H:%M:%S')));
            mtrace("saberpro_rag ingesta: {$label}: limite por minuto de Gemini, sigue " . userdate($until) . '.');
        }
        return self::next_wake(time());
    }

    /**
     * Fallo de una etapa: los errores definitivos (archivo sin texto, tipo no soportado) pasan a error de inmediato; los de
     * configuracion pausan toda la ingesta; el resto espera cada vez mas y, al llegar a ingest_maxattempts, pasa a error SIN
     * reintento automatico.
     *
     * @param \stdClass $asset
     * @param \Throwable $e
     * @param string $label
     * @return int|null
     */
    private static function on_failure(\stdClass $asset, \Throwable $e, string $label): ?int {
        $code = $e instanceof \moodle_exception ? $e->errorcode : '';
        $message = self::short($e->getMessage());

        if (in_array($code, self::ERRORES_DEFINITIVOS, true)) {
            self::to_error($asset, $message);
            mtrace("saberpro_rag ingesta: {$label}: error definitivo: {$message}");
            return 0;
        }
        if (in_array($code, self::ERRORES_CONFIG, true)) {
            self::restore_attempt($asset);
            $until = time() + self::PAUSA_CONFIG;
            ingest_config::set_global_pause($until);
            self::wait_asset($asset, $until, $message);
            mtrace("saberpro_rag ingesta: falta configurar ({$message}); toda la ingesta espera hasta " . userdate($until) . '.');
            return $until;
        }

        $attempts = (int) $asset->attempts;
        if ($asset->status === 'deleting') {
            // Un documento por eliminar no se abandona: se reintenta con espera creciente (hasta una hora).
            $until = time() + min(HOURSECS, self::ESPERA_FALLO * max(1, $attempts));
            self::wait_asset($asset, $until, $message);
            mtrace("saberpro_rag ingesta: {$label}: no se pudo eliminar ({$message}); reintento " . userdate($until) . '.');
            return self::next_wake(time());
        }
        $max = ingest_config::get('ingest_maxattempts');
        if ($attempts >= $max) {
            self::to_error($asset, $message);
            mtrace("saberpro_rag ingesta: {$label}: error tras {$attempts} intentos: {$message}");
            return 0;
        }
        $until = time() + self::ESPERA_FALLO * max(1, $attempts);
        self::wait_asset($asset, $until, get_string('ingestretrying', 'local_saberpro_rag',
            (object) ['n' => $attempts, 'max' => $max, 'error' => $message, 'time' => userdate($until, '%H:%M')]));
        mtrace("saberpro_rag ingesta: {$label}: fallo {$attempts}/{$max}: {$message}");
        return self::next_wake(time());
    }

    /**
     * @param int $now
     * @return int|null Cuando debe despertar la cadena: ya, si hay un documento listo; si no, el momento en que termina la
     *                  espera mas cercana (o null si no queda nada).
     */
    private static function next_wake(int $now): ?int {
        global $DB;
        if ($DB->record_exists_select('local_saberpro_rag_knowledge_asset',
                "status IN ('pending', 'processing', 'deleting') AND pauseduntil <= ?", [$now])) {
            return 0;
        }
        $next = (int) $DB->get_field_sql("SELECT MIN(pauseduntil) FROM {local_saberpro_rag_knowledge_asset}
                                           WHERE status IN ('pending', 'processing', 'deleting') AND pauseduntil > ?", [$now]);
        return $next > 0 ? $next : null;
    }

    // ------------------------------------------------------------------
    // Estado del documento
    // ------------------------------------------------------------------

    /**
     * Suma un intento ANTES de un paso que puede matar el proceso.
     *
     * @param \stdClass $asset
     * @return void
     */
    private static function attempt(\stdClass $asset): void {
        global $DB;
        $asset->attempts = (int) $asset->attempts + 1;
        $DB->set_field('local_saberpro_rag_knowledge_asset', 'attempts', $asset->attempts, ['id' => $asset->id]);
    }

    /**
     * Devuelve el intento que se sumo antes de un paso que no fue un fallo (espera por cuota o por servicio).
     *
     * @param \stdClass $asset
     * @return void
     */
    private static function restore_attempt(\stdClass $asset): void {
        global $DB;
        $asset->attempts = max(0, (int) $asset->attempts - 1);
        $DB->set_field('local_saberpro_rag_knowledge_asset', 'attempts', $asset->attempts, ['id' => $asset->id]);
    }

    /**
     * El paso termino bien: se borran los intentos, la espera y los mensajes transitorios.
     *
     * @param \stdClass $asset
     * @return void
     */
    private static function ok(\stdClass $asset): void {
        self::progress($asset, ['attempts' => 0, 'pauseduntil' => 0, 'statusdetail' => null]);
    }

    /**
     * Actualiza campos de avance del documento (etapa, paginas, fragmentos, archivo de IA) sin tocar su estado: una pausa o
     * un borrado pedidos desde el panel mientras la unidad corria no se pisan.
     *
     * @param \stdClass $asset Se actualiza tambien en memoria.
     * @param array $fields
     * @return void
     */
    private static function progress(\stdClass $asset, array $fields): void {
        global $DB;
        $record = (object) $fields;
        $record->id = $asset->id;
        $record->timemodified = time();
        $DB->update_record('local_saberpro_rag_knowledge_asset', $record);
        foreach ($fields as $k => $v) {
            $asset->$k = $v;
        }
    }

    /**
     * Cambia el estado del documento solo si sigue en uno de los estados esperados (el panel pudo cambiarlo mientras tanto).
     *
     * @param \stdClass $asset
     * @param string[] $from
     * @param string $to
     * @param array $fields Otros campos a cambiar a la vez.
     * @return bool Si el cambio se hizo.
     */
    private static function transition(\stdClass $asset, array $from, string $to, array $fields = []): bool {
        global $DB;
        $fields['status'] = $to;
        $fields['timemodified'] = time();
        $sets = [];
        $params = [];
        foreach ($fields as $k => $v) {
            $sets[] = "$k = :s_$k";
            $params["s_$k"] = $v;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($from, SQL_PARAMS_NAMED, 'from');
        $params['id'] = $asset->id;
        $DB->execute('UPDATE {local_saberpro_rag_knowledge_asset} SET ' . implode(', ', $sets)
            . " WHERE id = :id AND status $insql", $params + $inparams);
        $now = $DB->get_field('local_saberpro_rag_knowledge_asset', 'status', ['id' => $asset->id]);
        foreach ($fields as $k => $v) {
            $asset->$k = $v;
        }
        $asset->status = (string) $now;
        return $now === $to;
    }

    /**
     * Deja el documento esperando hasta una hora (cuota, espera entre fallos) con el motivo a la vista. No toca su estado: un
     * documento pausado a mano mientras tanto sigue pausado.
     *
     * @param \stdClass $asset
     * @param int $until
     * @param string|null $detail Motivo visible en el panel (null = sin mensaje, p. ej. la espera por el ritmo por minuto).
     * @return void
     */
    private static function wait_asset(\stdClass $asset, int $until, ?string $detail): void {
        global $DB;
        $record = (object) ['id' => $asset->id, 'pauseduntil' => $until, 'timemodified' => time()];
        if ($detail !== null) {
            $record->statusdetail = $detail;
            $asset->statusdetail = $detail;
        }
        $DB->update_record('local_saberpro_rag_knowledge_asset', $record);
        $asset->pauseduntil = $until;
    }

    /**
     * Fallo definitivo: el documento queda en error con el motivo, sin reintentos automaticos.
     *
     * @param \stdClass $asset
     * @param string $message
     * @return void
     */
    private static function to_error(\stdClass $asset, string $message): void {
        self::transition($asset, ['pending', 'processing'], 'error', ['statusdetail' => $message, 'pauseduntil' => 0]);
    }

    // ------------------------------------------------------------------
    // Archivos, llaves y red
    // ------------------------------------------------------------------

    /**
     * @param \stdClass $asset
     * @return \stored_file
     * @throws \moodle_exception
     */
    private static function stored_file(\stdClass $asset): \stored_file {
        $files = get_file_storage()->get_area_files(\context_system::instance()->id, 'local_saberpro_rag', 'asset',
            $asset->id, 'filename', false);
        $file = reset($files);
        if (!$file) {
            throw new \moodle_exception('assetfilenotfound', 'local_saberpro_rag');
        }
        return $file;
    }

    /**
     * Copia el archivo a una ruta temporal (las librerias de lectura trabajan sobre un archivo local). Quien la pide la borra.
     *
     * @param \stored_file $file
     * @return string
     * @throws \moodle_exception
     */
    private static function temp_copy(\stored_file $file): string {
        $tmp = $file->copy_content_to_temp('local_saberpro_rag', 'ingest_');
        if ($tmp === false) {
            throw new \moodle_exception('ingestfileunreadable', 'local_saberpro_rag');
        }
        return $tmp;
    }

    /**
     * @param \stdClass $asset
     * @param string $kind
     * @param \stored_file $file
     * @return bool Si el documento se lee entero con IA: se pidio asi (modo ia) o es un PDF demasiado grande para PHP (modo auto).
     */
    private static function reads_with_ai(\stdClass $asset, string $kind, \stored_file $file): bool {
        if ($kind !== page_source::KIND_PDF) {
            return false;
        }
        if ($asset->extractmode === 'ia') {
            return true;
        }
        return $asset->extractmode === 'auto' && $file->get_filesize() > ingest_config::get('ingest_maxmb') * 1048576;
    }

    /**
     * @param \stored_file $file
     * @return bool Si el PDF cabe en el limite de Gemini para leerlo con IA.
     */
    private static function ai_possible(\stored_file $file): bool {
        return $file->get_filesize() <= self::IA_MAX_MB * 1048576;
    }

    /**
     * @return supabase_client|object El cliente de Supabase (o el sustituto de las pruebas).
     */
    private static function supabase() {
        return self::$pruebas['supabase'] ?? new supabase_client();
    }

    /**
     * @param string $text
     * @param int $length
     * @return string
     */
    private static function short(string $text, int $length = 300): string {
        // Todo mensaje que se guarda o se muestra pasa por aqui: sin llaves de API (ver gemini_client::redact).
        $text = trim(preg_replace('/\s+/', ' ', gemini_client::redact($text)) ?? $text);
        return \core_text::strlen($text) > $length ? \core_text::substr($text, 0, $length - 3) . '...' : $text;
    }

    // ------------------------------------------------------------------
    // Estado para el panel
    // ------------------------------------------------------------------

    /**
     * Estado de la ingesta para la tarjeta del panel de documentos.
     *
     * @return array enabled, pauseuntil, cronlast, cronstopped, embed (por llave: hoy y tope), ai (idem), pending (documentos con
     *               trabajo), chunksleft (fragmentos por vectorizar), eta (segundos estimados de vectorizacion, 0 si no hay).
     */
    public static function overview(): array {
        global $DB;

        $embedcap = ingest_config::get('ingest_embedcap');
        $aicap = ingest_config::get('ingest_aicap');
        $slots = gemini_client::key_slots();
        $embed = [];
        $ai = [];
        foreach ($slots as $slot) {
            $embed[$slot] = usage::today(usage::EMBED, $slot);
            $ai[$slot] = usage::today(usage::IA, $slot);
        }
        $chunksleft = (int) $DB->get_field_sql(
            "SELECT COUNT(c.id)
               FROM {local_saberpro_rag_knowledge_chunk} c
               JOIN {local_saberpro_rag_knowledge_asset} a ON a.id = c.assetid
              WHERE c.externalvectorid IS NULL AND a.status IN ('pending', 'processing')");
        $cronlast = (int) get_config('tool_task', 'lastcronstart');
        $pending = (int) $DB->count_records_select('local_saberpro_rag_knowledge_asset',
            "status IN ('pending', 'processing', 'deleting')");
        $perminute = max(1, ingest_config::get('ingest_embedpm'));

        return [
            'enabled' => (bool) ingest_config::get('ingest_enabled'),
            'pauseuntil' => ingest_config::global_pause_until(),
            'cronlast' => $cronlast,
            'cronstopped' => $pending > 0 && ($cronlast === 0 || time() - $cronlast > self::CRON_DETENIDO),
            'slots' => $slots,
            'embed' => $embed,
            'embedcap' => $embedcap,
            'ai' => $ai,
            'aicap' => $aicap,
            'pending' => $pending,
            'chunksleft' => $chunksleft,
            'eta' => $chunksleft > 0 ? (int) ceil($chunksleft / $perminute) * MINSECS : 0,
        ];
    }
}
