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
 * Paquete de instalacion: exporta de un sitio y carga en otro todo lo que el motor necesita para funcionar sin repetir
 * el trabajo de configuracion e ingesta, SIN preguntas (banco, intentos, resultados) ni credenciales.
 *
 * Lleva: agentes con sus prompts, recursos y perfiles por nivel; marco de referencia; tipos de distractor; configuracion
 * del banco (metas por seccion, sin lotes ni preguntas); los documentos de la ingesta (archivos, texto de paginas,
 * fragmentos) con sus vectores de Supabase, y los ajustes que no son secretos. Los ids se conservan para que los
 * vectores sigan apuntando a sus fragmentos.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class paquete {

    /** @var string[] Tablas de configuracion, en el orden en que se cargan. */
    const TABLES = [
        'local_saberpro_rag_agent', 'local_saberpro_rag_agent_recurso', 'local_saberpro_rag_agent_nivel',
        'local_saberpro_rag_marco_afirmacion', 'local_saberpro_rag_marco_evidencia',
        'local_saberpro_rag_distractor_tipo', 'local_saberpro_rag_distractor_competencia',
        'local_saberpro_rag_bank_config',
        'local_saberpro_rag_knowledge_asset', 'local_saberpro_rag_knowledge_chunk', 'local_saberpro_rag_knowledge_page',
    ];

    /** @var string[] Ajustes que se llevan (nada de llaves, URL de Supabase, ventanas de cuota ni pausas). */
    const SETTINGS = ['plusmode', 'previewmode', 'verifyclaves', 'auditretention', 'ingest_aicap', 'ingest_aipages',
        'ingest_chunkwords', 'ingest_chunkwords_q', 'ingest_embedcap', 'ingest_embedpm', 'ingest_enabled', 'ingest_maxattempts',
        'ingest_maxmb', 'ingest_unit_chunks', 'ingest_unit_seconds', 'bankgen_enabled', 'bankgen_batchsize', 'bankgen_dailycap',
        'bankgen_reserve', 'bankgen_target'];

    /** @var string Tabla de vectores en Supabase. */
    const VECTORS = 'saberpro_knowledge';

    /**
     * @return string Carpeta del paquete que viaja dentro del plugin.
     */
    public static function bundled_dir(): string {
        global $CFG;
        return $CFG->dirroot . '/local/saberpro_rag/paquete';
    }

    /**
     * @return bool Si el plugin trae un paquete para cargar.
     */
    public static function available(): bool {
        return is_file(self::bundled_dir() . '/ajustes.json');
    }

    /**
     * @return bool Si este sitio ya tiene agentes o documentos (motor no vacio).
     */
    public static function installed(): bool {
        global $DB;
        return $DB->count_records('local_saberpro_rag_agent') + $DB->count_records('local_saberpro_rag_knowledge_asset') > 0;
    }

    /**
     * Exporta el paquete a una carpeta.
     *
     * @param string $dir Carpeta de salida (se crea).
     * @param bool $withvectors Si se bajan tambien los vectores de Supabase.
     * @param callable $say Recibe cada linea de progreso.
     * @return array Cuentas.
     */
    public static function export(string $dir, bool $withvectors, callable $say): array {
        global $DB;
        $counts = [];
        @mkdir($dir . '/tablas', 0777, true);
        @mkdir($dir . '/documentos', 0777, true);

        foreach (self::TABLES as $table) {
            $rows = array_values($DB->get_records($table, null, 'id ASC'));
            if ($table === 'local_saberpro_rag_bank_config') {
                // Metas por seccion si; el estado del ultimo lote no.
                foreach ($rows as $r) {
                    $r->failures = 0;
                    $r->pauseduntil = 0;
                    $r->lasterror = null;
                    $r->lastbatch = 0;
                }
            }
            file_put_contents($dir . '/tablas/' . $table . '.json', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $counts[$table] = count($rows);
            $say("  tabla $table: " . count($rows));
        }

        $settings = [];
        foreach (self::SETTINGS as $name) {
            $value = get_config('local_saberpro_rag', $name);
            if ($value !== false) {
                $settings[$name] = $value;
            }
        }
        file_put_contents($dir . '/ajustes.json', json_encode($settings, JSON_PRETTY_PRINT));

        $fs = get_file_storage();
        $files = 0;
        foreach ($DB->get_records('local_saberpro_rag_knowledge_asset') as $asset) {
            foreach ($fs->get_area_files(\context_system::instance()->id, 'local_saberpro_rag', 'asset', $asset->id, 'id', false) as $file) {
                $target = $dir . '/documentos/' . $asset->id . '__' . clean_param($file->get_filename(), PARAM_FILE);
                $file->copy_content_to($target);
                $files++;
                $say('  documento ' . $asset->id . ': ' . $file->get_filename());
            }
        }
        $counts['documentos'] = $files;

        if ($withvectors) {
            $counts['vectores'] = self::export_vectors($dir . '/vectores.jsonl', $say);
        }
        return $counts;
    }

    /**
     * @param string $path
     * @param callable $say
     * @return int Filas de vectores bajadas.
     */
    protected static function export_vectors(string $path, callable $say): int {
        $out = fopen($path, 'wb');
        $total = 0;
        $offset = 0;
        do {
            $rows = self::supabase('GET', '?select=*&order=moodle_chunk_id.asc&limit=100&offset=' . $offset);
            foreach ($rows as $row) {
                fwrite($out, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n");
                $total++;
            }
            $offset += 100;
        } while (count($rows) === 100);
        fclose($out);
        $say("  vectores: $total");
        return $total;
    }

    /**
     * Carga el paquete en este sitio. Solo sobre un motor vacio (sin documentos ni agentes), salvo $force.
     *
     * @param string $dir Carpeta del paquete.
     * @param array $options force, novectors, onlyvectors.
     * @param callable $say
     * @return array Cuentas.
     */
    public static function import(string $dir, array $options, callable $say): array {
        global $DB;
        $counts = [];
        if (empty($options['onlyvectors'])) {
            $busy = $DB->count_records('local_saberpro_rag_agent') + $DB->count_records('local_saberpro_rag_knowledge_asset');
            if ($busy && empty($options['force'])) {
                throw new \moodle_exception('invalidparameter', 'debug', '', null,
                    'Este sitio ya tiene agentes o documentos. Usa --force para reemplazarlos (borra los actuales).');
            }
            $admin = (int) get_admin()->id;
            $transaction = $DB->start_delegated_transaction();
            if ($busy) {
                foreach (array_reverse(self::TABLES) as $table) {
                    $DB->delete_records($table);
                }
            }
            foreach (self::TABLES as $table) {
                $rows = json_decode((string) file_get_contents($dir . '/tablas/' . $table . '.json'));
                foreach ($rows as $row) {
                    if (!empty($row->usermodified)) {
                        $row->usermodified = $admin;
                    }
                    $DB->import_record($table, $row);
                }
                $counts[$table] = count($rows);
                $say("  tabla $table: " . count($rows));
            }
            $transaction->allow_commit();

            foreach (json_decode((string) file_get_contents($dir . '/ajustes.json'), true) as $name => $value) {
                set_config($name, $value, 'local_saberpro_rag');
            }
            $say('  ajustes: ' . count(json_decode((string) file_get_contents($dir . '/ajustes.json'), true)));

            $fs = get_file_storage();
            $contextid = \context_system::instance()->id;
            $files = 0;
            foreach (glob($dir . '/documentos/*__*') ?: [] as $path) {
                [$assetid, $name] = explode('__', basename($path), 2);
                $fs->delete_area_files($contextid, 'local_saberpro_rag', 'asset', (int) $assetid);
                $fs->create_file_from_pathname([
                    'contextid' => $contextid, 'component' => 'local_saberpro_rag', 'filearea' => 'asset',
                    'itemid' => (int) $assetid, 'filepath' => '/', 'filename' => $name, 'userid' => $admin,
                ], $path);
                $files++;
            }
            $counts['documentos'] = $files;
            $say("  documentos (archivos): $files");
        }

        if (empty($options['novectors']) && is_file($dir . '/vectores.jsonl')) {
            $counts['vectores'] = self::import_vectors($dir . '/vectores.jsonl', $say);
        }
        return $counts;
    }

    /**
     * Sube los vectores a Supabase (idempotente: mismo id = se reemplaza).
     *
     * @param string $path
     * @param callable $say
     * @return int
     */
    protected static function import_vectors(string $path, callable $say): int {
        $in = fopen($path, 'rb');
        $batch = [];
        $total = 0;
        while (($line = fgets($in)) !== false) {
            $row = json_decode($line, true);
            if ($row) {
                $batch[] = $row;
            }
            if (count($batch) >= 40) {
                self::supabase('POST', '?on_conflict=id', $batch, ['Prefer' => 'resolution=merge-duplicates,return=minimal']);
                $total += count($batch);
                $batch = [];
            }
        }
        if ($batch) {
            self::supabase('POST', '?on_conflict=id', $batch, ['Prefer' => 'resolution=merge-duplicates,return=minimal']);
            $total += count($batch);
        }
        fclose($in);
        $say("  vectores subidos a Supabase: $total");
        return $total;
    }

    /**
     * Llamada REST a la tabla de vectores con la llave de este sitio.
     *
     * @param string $method
     * @param string $query
     * @param array|null $body
     * @param array $headers
     * @return array
     */
    protected static function supabase(string $method, string $query, ?array $body = null, array $headers = []): array {
        $base = \local_saberpro_rag\api\secrets::get_supabase_url();
        $key = \local_saberpro_rag\api\secrets::get_supabase_service_key();
        if ($base === '' || $key === '') {
            throw new \moodle_exception('supabasemissingkey', 'local_saberpro_rag');
        }
        $client = new \core\http_client();
        $options = ['headers' => $headers + ['apikey' => $key, 'Authorization' => 'Bearer ' . $key,
            'Content-Type' => 'application/json'], 'http_errors' => false, 'timeout' => 90, 'force_ip_resolve' => 'v4'];
        if ($body !== null) {
            $options['json'] = $body;
        }
        $response = $client->request($method, $base . '/rest/v1/' . self::VECTORS . $query, $options);
        if ($response->getStatusCode() >= 300) {
            throw new \moodle_exception('supabaseapierror', 'local_saberpro_rag', '',
                'HTTP ' . $response->getStatusCode() . ': ' . substr((string) $response->getBody(), 0, 300));
        }
        $decoded = json_decode((string) $response->getBody(), true);
        return is_array($decoded) ? $decoded : [];
    }
}
