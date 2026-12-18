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
 * Excepcion especifica para HTTP 429 (cuota agotada) de la API de Gemini.
 *
 * Se distingue del resto de errores de API (5xx transitorios, 4xx de
 * solicitud invalida) porque el manejo correcto es distinto: reintentar de
 * inmediato no sirve de nada si ya se agoto la cuota diaria (RPD) del plan
 * gratuito - solo se resuelve esperando a que la cuota se reinicie.
 * ingest_engine la captura por separado para esperar en vez de marcar el
 * documento como error.
 *
 * Google distingue el limite por MINUTO (se levanta en segundos: el 429 trae
 * "retryDelay") del limite por DIA (se levanta a medianoche del Pacifico): los
 * detalles del error (RetryInfo y QuotaFailure.violations[].quotaId) lo dicen, y
 * gemini_client los lee para que quien capture la excepcion sepa cuanto esperar.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quota_exceeded_exception extends \moodle_exception {

    /** @var string El limite agotado es por minuto. */
    const SCOPE_MINUTE = 'minute';

    /** @var string El limite agotado es por dia. */
    const SCOPE_DAY = 'day';

    /** @var string Google no dijo cual. */
    const SCOPE_UNKNOWN = 'unknown';

    /** @var int|null Segundos de espera que sugiere Google (RetryInfo.retryDelay), o null si no los dio. */
    public ?int $retryafter;

    /** @var string SCOPE_MINUTE | SCOPE_DAY | SCOPE_UNKNOWN */
    public string $scope;

    /**
     * @param string $detail Mensaje de error devuelto por la API de Gemini.
     * @param int|null $retryafter Segundos de espera sugeridos por Google.
     * @param string $scope SCOPE_*
     */
    public function __construct(string $detail, ?int $retryafter = null, string $scope = self::SCOPE_UNKNOWN) {
        $this->retryafter = $retryafter;
        $this->scope = $scope;
        parent::__construct('geminiquotaexceeded', 'local_saberpro_rag', '', $detail);
    }
}
