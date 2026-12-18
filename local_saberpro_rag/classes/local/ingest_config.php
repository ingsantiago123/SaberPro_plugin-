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
 * Ajustes numericos del motor de ingesta (se editan en la tarjeta "Motor de ingesta" de la pestana Documentos) y los
 * contadores de ritmo/pausa que comparte con las tareas. Mismo patron que bank_service::gen_setting: el valor guardado
 * manda y, si no hay ninguno, el defecto de DEFAULTS.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ingest_config {

    /** @var string Componente de config_plugins. */
    const PLUGIN = 'local_saberpro_rag';

    /**
     * @var int[] Defecto de cada ajuste:
     *  - ingest_enabled: interruptor general (0 = pausa de toda la ingesta).
     *  - ingest_unit_seconds: segundos que dura como mucho una unidad de trabajo (un lote); la cadena encola la siguiente.
     *  - ingest_unit_chunks: fragmentos que se vectorizan en una unidad (un solo batchEmbedContents).
     *  - ingest_embedpm: fragmentos por minuto que se vectorizan (limite de Gemini: 100 peticiones y 30.000 tokens por
     *    minuto en el plan gratuito; subirlo con un plan de pago).
     *  - ingest_embedcap: tope diario de embeddings POR LLAVE (0 = sin tope); deja margen al RAG en vivo, que consulta
     *    la misma cuota.
     *  - ingest_aicap: tope diario de llamadas de lectura con IA POR LLAVE (0 = sin tope).
     *  - ingest_chunkwords / ingest_chunkwords_q: palabras objetivo por fragmento en material de marco / en cuadernillos.
     *  - ingest_maxattempts: fallos seguidos antes de pasar a error (sin reintento automatico).
     *  - ingest_maxmb: tamano de PDF que se lee con PHP; uno mas grande va a la lectura con IA.
     *  - ingest_aipages: paginas por ventana de lectura con IA (cada llamada vuelve a leer el documento completo).
     */
    const DEFAULTS = [
        'ingest_enabled' => 1,
        'ingest_unit_seconds' => 30,
        'ingest_unit_chunks' => 50,
        'ingest_embedpm' => 60,
        'ingest_embedcap' => 800,
        'ingest_aicap' => 120,
        'ingest_chunkwords' => 220,
        'ingest_chunkwords_q' => 350,
        'ingest_maxattempts' => 3,
        'ingest_maxmb' => 30,
        'ingest_aipages' => 8,
    ];

    /** @var int[][] Rango permitido [minimo, maximo] de cada ajuste al guardarlo. */
    const LIMITS = [
        'ingest_enabled' => [0, 1],
        'ingest_unit_seconds' => [5, 100],
        'ingest_unit_chunks' => [5, 100],
        'ingest_embedpm' => [5, 3000],
        'ingest_embedcap' => [0, 100000],
        'ingest_aicap' => [0, 5000],
        'ingest_chunkwords' => [80, 400],
        'ingest_chunkwords_q' => [120, 600],
        'ingest_maxattempts' => [1, 10],
        'ingest_maxmb' => [1, 200],
        'ingest_aipages' => [2, 20],
    ];

    /**
     * @param string $name Uno de DEFAULTS.
     * @return int
     */
    public static function get(string $name): int {
        $value = get_config(self::PLUGIN, $name);
        return $value === false || $value === '' ? (int) self::DEFAULTS[$name] : (int) $value;
    }

    /**
     * Guarda varios ajustes acotados a su rango; lo que no sea un ajuste conocido se ignora.
     *
     * @param array $values nombre => valor
     * @return void
     */
    public static function save(array $values): void {
        foreach ($values as $name => $value) {
            if (!isset(self::LIMITS[$name])) {
                continue;
            }
            [$min, $max] = self::LIMITS[$name];
            set_config($name, max($min, min($max, (int) $value)), self::PLUGIN);
        }
    }

    /**
     * Segundos que puede durar una unidad en este proceso: el ajuste, o bastante menos si el servidor corta los
     * scripts a los N segundos (cron por web con max_execution_time bajo).
     *
     * @return int
     */
    public static function unit_seconds(): int {
        $seconds = self::get('ingest_unit_seconds');
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0) {
            $seconds = min($seconds, max(5, (int) floor($limit * 0.4)));
        }
        return $seconds;
    }

    /**
     * @return int Hasta cuando esta en pausa TODA la ingesta (caida de Gemini o de Supabase, llaves sin configurar); 0 = no.
     */
    public static function global_pause_until(): int {
        return (int) get_config(self::PLUGIN, 'ingest_pauseuntil');
    }

    /**
     * @param int $until Timestamp, o 0 para quitar la pausa.
     * @return void
     */
    public static function set_global_pause(int $until): void {
        set_config('ingest_pauseuntil', $until, self::PLUGIN);
    }

    /**
     * Cuantos fragmentos se pueden vectorizar todavia en la ventana de 60 segundos en curso (ritmo por minuto).
     *
     * @param int $now
     * @return array [int $disponibles, int $abre] fragmentos que caben ahora y, si no cabe ninguno, cuando abre la ventana.
     */
    public static function embed_room(int $now): array {
        $start = (int) get_config(self::PLUGIN, 'ingest_win_start');
        $count = (int) get_config(self::PLUGIN, 'ingest_win_count');
        if ($start <= 0 || $now - $start >= MINSECS) {
            $start = $now;
            $count = 0;
            set_config('ingest_win_start', $start, self::PLUGIN);
            set_config('ingest_win_count', 0, self::PLUGIN);
        }
        $room = max(0, self::get('ingest_embedpm') - $count);
        return [$room, $start + MINSECS];
    }

    /**
     * Anota fragmentos vectorizados en la ventana de ritmo en curso.
     *
     * @param int $n
     * @return void
     */
    public static function embed_used(int $n): void {
        set_config('ingest_win_count', (int) get_config(self::PLUGIN, 'ingest_win_count') + $n, self::PLUGIN);
    }
}
