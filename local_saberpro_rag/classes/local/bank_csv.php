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

use local_saberpro_rag\services\bank_service;

defined('MOODLE_INTERNAL') || die();

/**
 * Banco de preguntas en CSV: exportar y cargar con el mismo formato.
 *
 * Una fila por pregunta. Las preguntas que comparten texto, tabla o grafico van en el mismo bloque (misma columna
 * bloque); los datos del bloque (competencia, nivel, recurso, tema, estimulo) se leen de su primera fila. El estimulo se
 * escribe como titulo + texto, o como JSON (estimulo_json) cuando trae tabla, grafico o codigo. Se abre en Excel
 * (UTF-8 con BOM, separador punto y coma) y al cargar se aceptan coma o punto y coma.
 *
 * La carga pasa por bank_service::add_blocks (cada bloque entra completo o no entra; un bloque identico al que ya existe
 * no se duplica) con origen "importado".
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bank_csv {

    /** @var string[] Columnas, en orden. */
    const COLUMNS = ['bloque', 'competencia', 'nivel', 'recurso', 'pool', 'tema', 'estimulo_titulo', 'estimulo_texto',
        'estimulo_json', 'evidencia_id', 'evidencia', 'dificultad', 'enunciado', 'opcion_a', 'opcion_b', 'opcion_c', 'opcion_d',
        'respuesta_correcta', 'retroalimentacion', 'error_a', 'error_b', 'error_c', 'error_d'];

    /** @var string[] Columnas sin las cuales una fila no sirve. */
    const REQUIRED = ['bloque', 'competencia', 'nivel', 'enunciado', 'opcion_a', 'opcion_b', 'opcion_c', 'opcion_d',
        'respuesta_correcta'];

    /** @var string[] Letras de las opciones. */
    const LETTERS = ['A', 'B', 'C', 'D'];

    /**
     * Escribe en $path el CSV de los bloques aprobados que cumplan los filtros.
     *
     * @param string $path
     * @param array $filters tags (string[]: competencias; vacio = todas), nivel (pro|tyt|''), status (por defecto aprobado).
     * @return array [bloques, preguntas]
     */
    public static function export(string $path, array $filters): array {
        global $DB;
        $where = ['b.status = :status'];
        $params = ['status' => $filters['status'] ?? bank_service::STATUS_APROBADO];
        if (!empty($filters['nivel'])) {
            $where[] = 'b.nivel = :nivel';
            $params['nivel'] = $filters['nivel'];
        }
        if (!empty($filters['tags'])) {
            [$in, $inparams] = $DB->get_in_or_equal($filters['tags'], SQL_PARAMS_NAMED, 'tag');
            $where[] = "b.competencytag $in";
            $params += $inparams;
        }
        $evidencias = $DB->get_records_menu('local_saberpro_rag_marco_evidencia', null, '', 'id, evidencia');

        $out = fopen($path, 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::COLUMNS, ';');
        $blocks = 0;
        $questions = 0;
        $rs = $DB->get_recordset_sql("SELECT i.*, b.competencytag, b.nivel, b.recurso, b.pool, b.tema, b.estimulo
                                        FROM {local_saberpro_rag_bank_item} i
                                        JOIN {local_saberpro_rag_bank_block} b ON b.id = i.blockid
                                       WHERE " . implode(' AND ', $where) . "
                                    ORDER BY b.competencytag, b.id, i.posicion", $params);
        $last = null;
        foreach ($rs as $row) {
            $first = $last !== $row->blockid;
            if ($first) {
                $blocks++;
                $last = $row->blockid;
            }
            $questions++;
            $p = json_decode((string) $row->payload, true) ?: [];
            $estimulo = $first && $row->estimulo ? (json_decode($row->estimulo, true) ?: []) : [];
            // Texto simple (titulo + contenido) en columnas legibles; si trae mas (tabla, grafico, codigo) va en JSON.
            $simple = $estimulo && !array_diff(array_keys($estimulo), ['recurso', 'titulo', 'contenido']);
            $evid = (int) ($row->evidenciaid ?? 0);
            $line = [
                'B' . $row->blockid,
                $first ? $row->competencytag : '',
                $first ? $row->nivel : '',
                $first ? $row->recurso : '',
                $first ? $row->pool : '',
                $first ? (string) $row->tema : '',
                $simple ? (string) ($estimulo['titulo'] ?? '') : '',
                $simple ? (string) ($estimulo['contenido'] ?? '') : '',
                $estimulo && !$simple ? json_encode($estimulo, JSON_UNESCAPED_UNICODE) : '',
                $evid ?: '',
                $evid ? (string) ($evidencias[$evid] ?? '') : '',
                $row->dificultad ?? '',
                (string) ($p['enunciado'] ?? ''),
            ];
            foreach (self::LETTERS as $l) {
                $line[] = (string) ($p['opciones'][$l] ?? '');
            }
            $line[] = (string) ($p['respuesta_correcta'] ?? '');
            $line[] = (string) ($p['retroalimentacion'] ?? '');
            foreach (self::LETTERS as $l) {
                $line[] = (string) ($p['tipo_errores'][$l] ?? '');
            }
            fputcsv($out, $line, ';');
        }
        $rs->close();
        fclose($out);
        return [$blocks, $questions];
    }

    /**
     * Lee y valida un CSV; si $save, guarda los bloques validos en el banco.
     *
     * @param string $path
     * @param bool $save false = solo validar.
     * @param string $status aprobado (se sirve de una vez) | borrador (queda para revisar).
     * @return array ['blocks' => int validos, 'questions' => int, 'added' => int, 'duplicates' => int,
     *               'errors' => string[] (con numero de fila), 'warnings' => string[], 'bysection' => [tag|nivel => n]]
     */
    public static function import(string $path, bool $save, string $status = bank_service::STATUS_APROBADO): array {
        global $DB;
        $report = ['blocks' => 0, 'questions' => 0, 'added' => 0, 'duplicates' => 0, 'errors' => [], 'warnings' => [],
            'bysection' => []];
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (trim($content) === '') {
            $report['errors'][] = get_string('csv_err_empty', 'local_saberpro_rag');
            return $report;
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            // Excel en Windows a veces guarda en ANSI.
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $firstline = strtok($content, "\n");
        $delimiter = substr_count($firstline, ';') >= substr_count($firstline, ',') ? ';' : ',';

        $handle = fopen('php://temp', 'w+b');
        fwrite($handle, $content);
        rewind($handle);
        $header = array_map(static fn($h) => \core_text::strtolower(trim((string) $h)), fgetcsv($handle, 0, $delimiter) ?: []);
        $missing = array_diff(self::REQUIRED, $header);
        if ($missing) {
            $report['errors'][] = get_string('csv_err_columns', 'local_saberpro_rag', implode(', ', $missing));
            fclose($handle);
            return $report;
        }

        $evidencias = $DB->get_records('local_saberpro_rag_marco_evidencia', null, '', 'id, evidencia');
        $bytext = [];
        foreach ($evidencias as $e) {
            $bytext[\core_text::strtolower(trim($e->evidencia))] = (int) $e->id;
        }
        $agents = $DB->get_records_menu('local_saberpro_rag_agent', null, '', 'competencytag, id');

        $blocks = [];
        $rownum = 1;
        while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
            $rownum++;
            if (count(array_filter($cells, static fn($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $row = [];
            foreach ($header as $i => $name) {
                $row[$name] = trim((string) ($cells[$i] ?? ''));
            }
            $err = static function(string $key, $a = null) use (&$report, $rownum): void {
                $report['errors'][] = get_string('csv_row', 'local_saberpro_rag', $rownum) . ' ' .
                    get_string($key, 'local_saberpro_rag', $a);
            };
            $ref = $row['bloque'];
            if ($ref === '') {
                $err('csv_err_block');
                continue;
            }
            if (!isset($blocks[$ref])) {
                $tag = clean_param(\core_text::strtolower($row['competencia']), PARAM_ALPHANUMEXT);
                $nivel = \core_text::strtolower($row['nivel']);
                if ($tag === '') {
                    $err('csv_err_tag');
                    $blocks[$ref] = false;
                    continue;
                }
                if (!in_array($nivel, ['pro', 'tyt'], true)) {
                    $err('csv_err_level', $row['nivel']);
                    $blocks[$ref] = false;
                    continue;
                }
                if (!isset($agents[$tag])) {
                    $report['warnings'][] = get_string('csv_row', 'local_saberpro_rag', $rownum) . ' ' .
                        get_string('csv_warn_noagent', 'local_saberpro_rag', $tag);
                }
                $estimulo = null;
                if (($row['estimulo_json'] ?? '') !== '') {
                    $estimulo = json_decode($row['estimulo_json'], true);
                    if (!is_array($estimulo)) {
                        $err('csv_err_json');
                        $blocks[$ref] = false;
                        continue;
                    }
                } else if (($row['estimulo_texto'] ?? '') !== '') {
                    $estimulo = ['recurso' => $row['recurso'] ?: 'expositivo', 'titulo' => $row['estimulo_titulo'] ?? '',
                        'contenido' => $row['estimulo_texto']];
                }
                $blocks[$ref] = [
                    'competencytag' => $tag,
                    'nivel' => $nivel,
                    'tipo' => 'individual',
                    'recurso' => ($row['recurso'] ?? '') !== '' ? $row['recurso'] : ($estimulo['recurso'] ?? 'enunciado_autocontenido'),
                    'tema' => $row['tema'] ?? '',
                    'estimulo' => $estimulo,
                    'pool' => ($row['pool'] ?? '') === bank_service::POOL_FINAL ? bank_service::POOL_FINAL
                        : bank_service::POOL_GENERAL,
                    'status' => $status,
                    'sourceref' => 'csv:' . \core_text::substr($ref, 0, 90),
                    'items' => [],
                    'row' => $rownum,
                ];
            } else if ($blocks[$ref] === false) {
                continue;
            }

            $correct = \core_text::strtoupper($row['respuesta_correcta']);
            $options = [];
            foreach (self::LETTERS as $l) {
                $options[$l] = $row['opcion_' . \core_text::strtolower($l)] ?? '';
            }
            if ($row['enunciado'] === '' || in_array('', $options, true)) {
                $err('csv_err_question');
                $blocks[$ref] = false;
                continue;
            }
            if (!in_array($correct, self::LETTERS, true)) {
                $err('csv_err_answer', $row['respuesta_correcta']);
                $blocks[$ref] = false;
                continue;
            }
            $evid = (int) ($row['evidencia_id'] ?? 0);
            if ($evid && !isset($evidencias[$evid])) {
                $evid = 0;
            }
            if (!$evid && ($row['evidencia'] ?? '') !== '') {
                $evid = $bytext[\core_text::strtolower($row['evidencia'])] ?? 0;
            }
            if (!$evid && (($row['evidencia_id'] ?? '') !== '' || ($row['evidencia'] ?? '') !== '')) {
                $report['warnings'][] = get_string('csv_row', 'local_saberpro_rag', $rownum) . ' ' .
                    get_string('csv_warn_evidence', 'local_saberpro_rag');
            }
            $dificultad = (int) ($row['dificultad'] ?? 0);
            $errors = [];
            foreach (self::LETTERS as $l) {
                $errors[$l] = $l === $correct ? 'ninguno' : (($row['error_' . \core_text::strtolower($l)] ?? '') ?: 'no_especificado');
            }
            $blocks[$ref]['items'][] = [
                'evidenciaid' => $evid ?: null,
                'dificultad' => $dificultad >= 1 && $dificultad <= 3 ? $dificultad : null,
                'payload' => [
                    'enunciado' => $row['enunciado'],
                    'opciones' => $options,
                    'respuesta_correcta' => $correct,
                    'retroalimentacion' => $row['retroalimentacion'] ?? '',
                    'tipo_errores' => $errors,
                    'evidenciaid' => $evid ?: null,
                    'dificultad' => $dificultad >= 1 && $dificultad <= 3 ? $dificultad : null,
                ],
            ];
        }
        fclose($handle);

        $valid = array_filter($blocks);
        foreach ($valid as $b) {
            $report['blocks']++;
            $report['questions'] += count($b['items']);
            $key = $b['competencytag'] . ' · ' . ($b['nivel'] === 'tyt' ? 'TyT' : 'Pro');
            $report['bysection'][$key] = ($report['bysection'][$key] ?? 0) + count($b['items']);
        }
        if ($save && $valid) {
            foreach (array_chunk($valid, 50, true) as $chunk) {
                foreach (bank_service::add_blocks($chunk, bank_service::ORIGEN_IMPORTADO) as $result) {
                    if ($result === null) {
                        continue;
                    }
                    $report[$result['duplicate'] ? 'duplicates' : 'added']++;
                }
            }
        }
        return $report;
    }
}
