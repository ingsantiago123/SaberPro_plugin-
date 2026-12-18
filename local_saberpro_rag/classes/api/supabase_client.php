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

namespace local_saberpro_rag\api;

defined('MOODLE_INTERNAL') || die();

/**
 * Cliente REST (PostgREST) hacia la base de datos vectorial de Supabase -
 * tabla saberpro_knowledge, creada manualmente en la Fase 0 (ver
 * avance_saberpro_rag.md: pgvector habilitado, columna embedding vector(768),
 * indice HNSW por coseno, RLS activo sin politicas).
 *
 * Usa siempre la service_role key: la anon key no puede leer ni escribir
 * esta tabla porque RLS esta activo sin politicas para ella.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class supabase_client {

    /** @var \core\http_client */
    private \core\http_client $client;

    public function __construct() {
        $this->client = new \core\http_client();
    }

    /**
     * Inserta un fragmento con su vector en saberpro_knowledge.
     *
     * @param int $moodleassetid id de local_saberpro_rag_knowledge_asset
     * @param int $moodlechunkid id de local_saberpro_rag_knowledge_chunk
     * @param string $competencia
     * @param string|null $nivel
     * @param string $content
     * @param float[] $embedding
     * @return string id de la fila insertada en Supabase.
     * @throws \moodle_exception
     */
    public function insert_knowledge_chunk(
        int $moodleassetid,
        int $moodlechunkid,
        string $competencia,
        ?string $nivel,
        string $content,
        array $embedding
    ): string {
        $decoded = $this->post(
            $this->rest_url('saberpro_knowledge'),
            ['Prefer' => 'return=representation'],
            [[
                'moodle_asset_id' => $moodleassetid,
                'moodle_chunk_id' => $moodlechunkid,
                'competencia' => $competencia,
                'nivel' => $nivel,
                'content' => $content,
                'embedding' => $embedding,
            ]]
        );

        if (!is_array($decoded) || empty($decoded[0]['id'])) {
            throw new \moodle_exception('supabaseinvalidresponse', 'local_saberpro_rag');
        }

        return (string) $decoded[0]['id'];
    }

    /**
     * Inserta varios fragmentos con su vector en UNA peticion (PostgREST acepta un arreglo de filas): la ingesta por lotes
     * manda hasta 40 por vez en lugar de un INSERT por fragmento.
     *
     * @param array $rows Lista de ['moodle_asset_id', 'moodle_chunk_id', 'competencia', 'nivel', 'content', 'embedding'].
     * @return string[] moodle_chunk_id => id de la fila insertada en Supabase.
     * @throws \moodle_exception
     */
    public function insert_knowledge_chunks(array $rows): array {
        if (empty($rows)) {
            return [];
        }
        $decoded = $this->post(
            $this->rest_url('saberpro_knowledge'),
            ['Prefer' => 'return=representation'],
            array_values($rows),
            60
        );
        if (!is_array($decoded) || count($decoded) !== count($rows)) {
            throw new \moodle_exception('supabaseinvalidresponse', 'local_saberpro_rag');
        }
        $map = [];
        foreach ($decoded as $row) {
            if (empty($row['id']) || !isset($row['moodle_chunk_id'])) {
                throw new \moodle_exception('supabaseinvalidresponse', 'local_saberpro_rag');
            }
            $map[(int) $row['moodle_chunk_id']] = (string) $row['id'];
        }
        return $map;
    }

    /**
     * Borra los vectores de estos fragmentos (por su id de Moodle). Se usa ANTES de insertarlos: asi un lote que se
     * reintenta despues de morir a medias no deja filas duplicadas, sin cambiar el esquema de Supabase.
     *
     * @param int[] $chunkids ids de local_saberpro_rag_knowledge_chunk
     * @return void
     * @throws \moodle_exception
     */
    public function delete_by_chunk_ids(array $chunkids): void {
        $ids = array_values(array_unique(array_map('intval', $chunkids)));
        if (empty($ids)) {
            return;
        }
        $this->delete_where('moodle_chunk_id=in.(' . implode(',', $ids) . ')');
    }

    /**
     * Borra todos los vectores de un documento.
     *
     * @param int $assetid id de local_saberpro_rag_knowledge_asset
     * @return void
     * @throws \moodle_exception
     */
    public function delete_by_asset(int $assetid): void {
        $this->delete_where('moodle_asset_id=eq.' . $assetid);
    }

    /**
     * @param int $assetid
     * @return int Cuantos vectores tiene un documento en Supabase (para comprobar que coincide con los fragmentos de Moodle).
     * @throws \moodle_exception
     */
    public function count_by_asset(int $assetid): int {
        $response = $this->request(
            'GET',
            $this->rest_url('saberpro_knowledge') . '?select=id&moodle_asset_id=eq.' . $assetid,
            ['Prefer' => 'count=exact', 'Range-Unit' => 'items', 'Range' => '0-0']
        );
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new \moodle_exception('supabaseapierror', 'local_saberpro_rag', '', "HTTP {$status}: " . substr((string) $response->getBody(), 0, 200));
        }
        // Content-Range: 0-0/123 (o */0 si no hay filas).
        return preg_match('~/(\d+)$~', $response->getHeaderLine('Content-Range'), $m) ? (int) $m[1] : 0;
    }

    /**
     * @param string $filter Filtro de PostgREST (ej. "moodle_asset_id=eq.7"); sin filtro no se borra nada.
     * @return void
     * @throws \moodle_exception
     */
    private function delete_where(string $filter): void {
        $response = $this->request('DELETE', $this->rest_url('saberpro_knowledge') . '?' . $filter, ['Prefer' => 'return=minimal'], 60);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $decoded = json_decode((string) $response->getBody(), true);
            throw new \moodle_exception('supabaseapierror', 'local_saberpro_rag', '',
                "HTTP {$status}: " . ($decoded['message'] ?? substr((string) $response->getBody(), 0, 200)));
        }
    }

    /**
     * Peticion sin cuerpo (GET, DELETE) con el mismo reintento corto ante fallos de conexion que post().
     *
     * @param string $method
     * @param string $url
     * @param array $extraheaders
     * @param int $timeout
     * @return \Psr\Http\Message\ResponseInterface
     * @throws \moodle_exception
     */
    private function request(string $method, string $url, array $extraheaders = [], int $timeout = 20) {
        $headers = $this->auth_headers($extraheaders);
        $maxattempts = 2;
        $lastexception = null;
        $response = null;
        for ($attempt = 1; $attempt <= $maxattempts; $attempt++) {
            try {
                $response = $this->client->request($method, $url, [
                    'headers' => $headers,
                    'http_errors' => false,
                    'timeout' => $timeout,
                    'force_ip_resolve' => 'v4',
                ]);
                $lastexception = null;
                break;
            } catch (\GuzzleHttp\Exception\TransferException $e) {
                $lastexception = $e;
                if ($attempt < $maxattempts) {
                    sleep(2);
                }
            }
        }
        if ($lastexception !== null) {
            throw new \moodle_exception('supabaseapierror', 'local_saberpro_rag', '',
                "Fallo de conexion tras {$maxattempts} intentos: " . $lastexception->getMessage());
        }
        return $response;
    }

    /**
     * Busca los fragmentos mas relevantes de una competencia por similitud
     * coseno, usando la funcion match_saberpro_knowledge creada en la Fase 0
     * (ver avance_saberpro_rag.md). Devuelve [] si no hay material ingerido
     * todavia para esa competencia - rag_orchestrator debe degradar a
     * generacion zero-shot en ese caso, no fallar.
     *
     * @param string $competencia
     * @param float[] $queryembedding
     * @param int $matchcount
     * @param float $similaritythreshold
     * @return array Lista de ['id','content','similarity',...] segun devuelve la funcion SQL.
     * @throws \moodle_exception
     */
    public function match_knowledge(
        string $competencia,
        array $queryembedding,
        int $matchcount = 5,
        float $similaritythreshold = 0.0
    ): array {
        $decoded = $this->post(
            $this->rpc_url('match_saberpro_knowledge'),
            [],
            [
                'query_embedding' => $queryembedding,
                'match_count' => $matchcount,
                'filter_competencia' => $competencia,
                'similarity_threshold' => $similaritythreshold,
            ]
        );

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * POST autenticado con UN reintento corto ante fallos de conexion
     * transitorios (ver comentario equivalente y mas largo en
     * gemini_client.php::post_json(): se bajo de 3 a 2 intentos para no
     * bloquear el cron de Moodle por minutos en un solo llamado - el
     * diferimiento a nivel de tarea es el que absorbe una sobrecarga
     * sostenida, no este reintento interno).
     *
     * @param string $url
     * @param array $extraheaders
     * @param array $payload
     * @param int $timeout Segundos por intento (un lote de 40 vectores pesa ~600 KB).
     * @return array|null Cuerpo decodificado, o null si la respuesta esta vacia (ej. RPC sin filas).
     * @throws \moodle_exception
     */
    private function post(string $url, array $extraheaders, array $payload, int $timeout = 20): ?array {
        $headers = $this->auth_headers($extraheaders);

        $attempts = 0;
        $maxattempts = 2;
        $lastexception = null;
        $response = null;

        while ($attempts < $maxattempts) {
            $attempts++;
            try {
                $response = $this->client->post($url, [
                    'headers' => $headers,
                    'json' => $payload,
                    'http_errors' => false,
                    'timeout' => $timeout,
                    'force_ip_resolve' => 'v4',
                ]);
                $lastexception = null;
                break;
            } catch (\GuzzleHttp\Exception\TransferException $e) {
                // TransferException, NO RequestException: ver el comentario
                // largo (con la cita del codigo fuente de Guzzle) en
                // gemini_client.php::post_json(). En resumen: en esta version
                // de Guzzle, ConnectException NO hereda de RequestException -
                // son hermanas bajo TransferException. Catchear solo
                // RequestException dejaba escapar sin reintentar justo los
                // timeouts de conexion puros (curl error 28), que son el
                // fallo de red mas comun contra este servidor.
                $lastexception = $e;
                if ($attempts < $maxattempts) {
                    sleep(2);
                }
            }
        }

        if ($lastexception !== null) {
            throw new \moodle_exception(
                'supabaseapierror',
                'local_saberpro_rag',
                '',
                "Fallo de conexion tras {$maxattempts} intentos: " . $lastexception->getMessage()
            );
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $decoded = json_decode($raw, true);

        if ($status < 200 || $status >= 300) {
            $message = $decoded['message'] ?? $raw;
            throw new \moodle_exception('supabaseapierror', 'local_saberpro_rag', '', "HTTP {$status}: {$message}");
        }

        return $decoded;
    }

    /**
     * @param string $table
     * @return string
     * @throws \moodle_exception
     */
    private function rest_url(string $table): string {
        $base = secrets::get_supabase_url();
        if ($base === '') {
            throw new \moodle_exception('supabasemissingurl', 'local_saberpro_rag');
        }
        return $base . '/rest/v1/' . $table;
    }

    /**
     * @param string $function
     * @return string
     * @throws \moodle_exception
     */
    private function rpc_url(string $function): string {
        $base = secrets::get_supabase_url();
        if ($base === '') {
            throw new \moodle_exception('supabasemissingurl', 'local_saberpro_rag');
        }
        return $base . '/rest/v1/rpc/' . $function;
    }

    /**
     * @param array $extra
     * @return array
     * @throws \moodle_exception
     */
    private function auth_headers(array $extra = []): array {
        $key = secrets::get_supabase_service_key();
        if ($key === '') {
            throw new \moodle_exception('supabasemissingkey', 'local_saberpro_rag');
        }
        return array_merge([
            'apikey' => $key,
            'Authorization' => 'Bearer ' . $key,
            'Content-Type' => 'application/json',
        ], $extra);
    }
}
