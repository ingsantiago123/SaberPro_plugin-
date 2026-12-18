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
use local_saberpro_rag\local\ingest_config;

defined('MOODLE_INTERNAL') || die();

/**
 * Acciones del panel sobre los documentos de la base de conocimiento: pausar, reanudar, reintentar, empezar de cero, eliminar y
 * el avance que se muestra en la lista. El trabajo en si (leer, trocear, vectorizar) lo hace ingest_engine; aqui solo se cambia el
 * estado del documento y se avisa al motor (kick). Todo el estado vive en la base de datos: pausar o eliminar es cambiar un campo.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ingestion_service {

    /** @var int Segundos que una accion del panel espera el candado del motor (hay una unidad en curso) antes de rendirse. */
    const ESPERA_CANDADO = 12;

    /**
     * Pausa un documento (en cola o en proceso): el motor lo deja donde esta y no lo toca hasta que se reanude. Una unidad
     * que ya estaba corriendo termina su lote y no escribe mas.
     *
     * @param int $assetid
     * @return bool Si estaba en un estado que se puede pausar.
     */
    public static function pause(int $assetid): bool {
        global $DB;
        $DB->execute("UPDATE {local_saberpro_rag_knowledge_asset}
                         SET status = 'paused', statusdetail = NULL, timemodified = :now
                       WHERE id = :id AND status IN ('pending', 'processing')", ['now' => time(), 'id' => $assetid]);
        return $DB->get_field('local_saberpro_rag_knowledge_asset', 'status', ['id' => $assetid]) === 'paused';
    }

    /**
     * Reanuda un documento pausado o en error donde se quedo (con lo ya leido y vectorizado): no repite nada.
     *
     * @param int $assetid
     * @return bool Si estaba en un estado que se puede reanudar.
     */
    public static function resume(int $assetid): bool {
        global $DB;
        $asset = $DB->get_record('local_saberpro_rag_knowledge_asset', ['id' => $assetid], 'id, status, phase', MUST_EXIST);
        if (!in_array($asset->status, ['paused', 'error'], true)) {
            return false;
        }
        $DB->update_record('local_saberpro_rag_knowledge_asset', (object) [
            'id' => $assetid,
            'status' => $asset->phase ? 'processing' : 'pending',
            'attempts' => 0,
            'pauseduntil' => 0,
            'statusdetail' => null,
            'timemodified' => time(),
        ]);
        ingest_engine::kick();
        return true;
    }

    /**
     * Empieza el documento de cero: borra lo leido, los fragmentos y los vectores de Supabase y lo vuelve a poner en cola. Sirve
     * cuando cambia el modo de lectura o el tamano de los fragmentos.
     *
     * @param int $assetid
     * @return bool false si el motor estaba ocupado con una unidad y no se pudo (se puede intentar de nuevo).
     * @throws \moodle_exception Si Supabase no responde (no se borra nada a medias: el documento queda como estaba).
     */
    public static function reprocess(int $assetid): bool {
        global $DB;
        $asset = $DB->get_record('local_saberpro_rag_knowledge_asset', ['id' => $assetid], '*', MUST_EXIST);
        $lock = self::lock();
        if (!$lock) {
            return false;
        }
        try {
            // Se detiene primero para que ninguna unidad escriba mientras se borra; si algo falla, vuelve a como estaba.
            $DB->set_field('local_saberpro_rag_knowledge_asset', 'status', 'paused', ['id' => $assetid]);
            try {
                ingest_engine::clear_data($asset);
            } catch (\Throwable $e) {
                $DB->set_field('local_saberpro_rag_knowledge_asset', 'status', $asset->status, ['id' => $assetid]);
                throw $e;
            }
            if ($asset->aifileuri !== null && $asset->aifileuri !== '') {
                $packed = gemini_client::unpack_file((string) $asset->aifileuri);
                if ($packed !== null) {
                    (new gemini_client())->delete_file($packed);
                }
            }
            $DB->update_record('local_saberpro_rag_knowledge_asset', (object) [
                'id' => $assetid, 'status' => 'pending', 'phase' => null, 'pagecount' => 0, 'pagesdone' => 0, 'chunkcount' => 0,
                'attempts' => 0, 'pauseduntil' => 0, 'statusdetail' => null, 'aifileuri' => null, 'aifileexpires' => 0,
                'timemodified' => time(),
            ]);
        } finally {
            $lock->release();
        }
        ingest_engine::kick();
        return true;
    }

    /**
     * Elimina un documento: archivo, paginas, fragmentos y vectores de Supabase. Se marca "deleting" y se intenta de inmediato;
     * si el motor esta ocupado o Supabase no responde queda en ese estado y el motor termina la limpieza (un vector huerfano
     * seguiria apareciendo en las busquedas del RAG, asi que no se abandona).
     *
     * @param int $assetid
     * @return bool true si ya se elimino; false si quedo en cola para el motor.
     */
    public static function delete(int $assetid): bool {
        global $DB;
        $asset = $DB->get_record('local_saberpro_rag_knowledge_asset', ['id' => $assetid], '*', IGNORE_MISSING);
        if (!$asset) {
            return true;
        }
        $DB->update_record('local_saberpro_rag_knowledge_asset', (object) [
            'id' => $assetid, 'status' => 'deleting', 'pauseduntil' => 0, 'timemodified' => time(),
        ]);
        $asset->status = 'deleting';

        $lock = self::lock();
        if ($lock) {
            try {
                ingest_engine::purge($asset);
                return true;
            } catch (\Throwable $e) {
                debugging('saberpro_rag: no se pudo eliminar ahora el documento ' . $assetid . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
            } finally {
                $lock->release();
            }
        }
        ingest_engine::kick();
        return false;
    }

    /**
     * Enciende o apaga TODA la ingesta (interruptor general). Al encender se quita cualquier pausa por servicio caido y se
     * arranca la cadena.
     *
     * @param bool $on
     * @return void
     */
    public static function set_enabled(bool $on): void {
        ingest_config::save(['ingest_enabled' => $on ? 1 : 0]);
        if ($on) {
            ingest_config::set_global_pause(0);
            ingest_engine::kick();
        }
    }

    /**
     * @return \core\lock\lock|false El candado del motor (espera hasta ESPERA_CANDADO segundos), o false si hay una unidad en curso.
     */
    private static function lock() {
        return \core\lock\lock_config::get_lock_factory('local_saberpro_rag_ingest')
            ->get_lock('motor', self::ESPERA_CANDADO, 15 * MINSECS);
    }

    /**
     * Avance de cada documento para la lista del panel.
     *
     * @param \stdClass[] $assets Filas de local_saberpro_rag_knowledge_asset (con o sin clave por id).
     * @return array id => ['stage' => string, 'percent' => int, 'done' => int, 'total' => int, 'hasbar' => bool, 'eta' => string]
     */
    public static function progress(array $assets): array {
        global $DB;

        $ids = array_map(static fn(\stdClass $a): int => (int) $a->id, array_values($assets));
        if (empty($ids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $chunks = $DB->get_records_sql(
            "SELECT assetid, COUNT(id) AS total, SUM(CASE WHEN externalvectorid IS NULL THEN 0 ELSE 1 END) AS done
               FROM {local_saberpro_rag_knowledge_chunk}
              WHERE assetid $insql
           GROUP BY assetid", $params);
        $pages = $DB->get_records_sql(
            "SELECT assetid,
                    SUM(CASE WHEN source = 'ia' THEN 1 ELSE 0 END) AS iadone,
                    SUM(CASE WHEN source = 'php' THEN 1 ELSE 0 END) AS phprows,
                    SUM(CASE WHEN source = 'php' AND quality <> 'ok' THEN 1 ELSE 0 END) AS flagged
               FROM {local_saberpro_rag_knowledge_page}
              WHERE assetid $insql
           GROUP BY assetid", $params);
        $perminute = max(1, ingest_config::get('ingest_embedpm'));

        $out = [];
        foreach ($assets as $a) {
            $id = (int) $a->id;
            $c = $chunks[$id] ?? null;
            $p = $pages[$id] ?? null;
            $phase = (string) $a->phase;
            $done = 0;
            $total = 0;
            $stage = '';
            $eta = '';

            if ($a->status === 'processed') {
                $total = $done = $c ? (int) $c->total : (int) $a->chunkcount;
                $stage = get_string('stage_done', 'local_saberpro_rag');
            } else if ($a->status === 'deleting') {
                $stage = get_string('stage_deleting', 'local_saberpro_rag');
            } else if ($phase === 'embed') {
                $total = $c ? (int) $c->total : (int) $a->chunkcount;
                $done = $c ? (int) $c->done : 0;
                $stage = get_string('stage_embed', 'local_saberpro_rag', (object) ['done' => $done, 'total' => $total]);
                if ($total > $done && in_array($a->status, ['pending', 'processing'], true)) {
                    $eta = get_string('stage_eta', 'local_saberpro_rag', max(1, (int) ceil(($total - $done) / $perminute)));
                }
            } else if ($phase === 'chunk') {
                $stage = get_string('stage_chunk', 'local_saberpro_rag');
            } else if ($phase === 'ocr') {
                $sequential = $p === null || (int) $p->phprows === 0;
                $total = $sequential ? (int) $a->pagecount : (int) $p->iadone + (int) $p->flagged;
                $done = $sequential ? (int) $a->pagesdone : (int) $p->iadone;
                $stage = get_string('stage_ocr', 'local_saberpro_rag', (object) ['done' => $done, 'total' => $total ?: '?']);
            } else if ($phase === 'extract') {
                $total = (int) $a->pagecount;
                $done = (int) $a->pagesdone;
                $stage = get_string('stage_extract', 'local_saberpro_rag', (object) ['done' => $done, 'total' => $total ?: '?']);
            } else {
                $stage = get_string('stage_queued', 'local_saberpro_rag');
            }

            $out[$id] = [
                'stage' => $stage,
                'done' => $done,
                'total' => $total,
                'percent' => $total > 0 ? (int) min(100, floor($done * 100 / $total)) : 0,
                'hasbar' => $total > 0 && $a->status !== 'processed',
                'eta' => $eta,
            ];
        }
        return $out;
    }
}
