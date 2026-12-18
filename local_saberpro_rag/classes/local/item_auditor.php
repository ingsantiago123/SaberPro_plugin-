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
 * Auditoria estructural de una pregunta ya validada (fase 5 de
 * dificultad-saberpro-tyt.md), sin llamar a la IA.
 *
 * recurso_validator comprueba que la pregunta este bien FORMADA (cuatro
 * opciones distintas, una clave valida); este auditor comprueba que este bien
 * CONSTRUIDA segun las reglas de opcion multiple que el documento fija:
 *  - ninguna opcion de evasion ("todas las anteriores", "A y C", "no se puede
 *    determinar");
 *  - cada distractor tipificado con un error real de la taxonomia y, cuando
 *    hay varios tipos disponibles, no los tres iguales;
 *  - la clave no se delata por ser mas larga que las demas.
 *
 * Tres clases de resultado:
 *  - duro: la pregunta no sirve tal cual; el orquestador pide el bloque otra
 *    vez y, si en el ultimo intento sigue igual, descarta la pregunta.
 *  - corregido: lo que se puede arreglar sin IA (la clave nunca es un error:
 *    se fija a "ninguno").
 *  - blando: se guarda en la pregunta (payload.qa) para el reporte de calidad
 *    y NO reintenta, salvo la pista de longitud severa, que el orquestador
 *    cuenta por paquete (solo reintenta si el prompt fallo de forma general).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class item_auditor {

    /** @var string Tipo de error que solo tiene sentido si el bloque trae una tabla o un grafico. */
    const TIPO_VISUAL = 'error_lectura_dato_visual';

    /** @var float La clave es la opcion mas larga y supera a la media de las otras por este factor: pista leve. */
    const RATIO_PISTA = 1.25;

    /** @var float Igual, pero tan marcada que delata la clave a simple vista. */
    const RATIO_SEVERA = 1.5;

    /** @var float Similitud de palabras (Jaccard) desde la que dos opciones se consideran casi iguales. */
    const SIMILITUD_OPCIONES = 0.8;

    /** @var string[] Expresiones (sobre texto en minusculas y sin tildes) de las opciones de evasion. */
    const EVASION = [
        '/\b(todas|todos|ninguna|ninguno)\s+(de\s+)?(las|los)\s+(anteriores|opciones|respuestas|alternativas)\b/',
        '/\b(todas|todos|ninguna|ninguno)\s+(es|son)\s+(correcta|correcto|correctas|correctos|verdadera|verdaderas|falsa|falsas|incorrecta|incorrectas)\b/',
        '/^\s*(ambas|ambos)\b/',
        '/\b(las\s+)?(opciones|respuestas|alternativas|afirmaciones)\s+\(?[a-d]\)?\s*(y|e|,)\s*\(?[a-d]\)?\b/',
        '/^\s*\(?[a-d]\)?\s*(y|e)\s*\(?[a-d]\)?\s*(son|solamente|unicamente|solo)?\s*\.?\s*$/',
        '/\bno\s+se\s+puede\s+(determinar|saber|concluir)\b/',
        '/\binformacion\s+insuficiente\b/',
        '/\bno\s+hay\s+(suficiente\s+)?informacion\b/',
    ];

    /**
     * Audita una pregunta.
     *
     * @param array $q Pregunta validada: opciones (A-D), respuesta_correcta, tipo_errores (A-D).
     * @param string[] $distractorcodigos Codigos de la taxonomia activa para la competencia.
     * @param bool $hayvisual Si el bloque de la pregunta lleva una tabla o un grafico.
     * @return array ['pregunta' => array corregida, 'hard' => string[] errores duros, 'soft' => string[] avisos
     *               (codigos), 'severa' => bool si la pista de longitud es severa]
     */
    public static function auditar_pregunta(array $q, array $distractorcodigos, bool $hayvisual): array {
        $hard = [];
        $soft = [];
        $severa = false;

        $correcta = (string) ($q['respuesta_correcta'] ?? '');
        $sentinel = \local_saberpro_rag\api\gemini_client::NO_ERROR_SENTINEL;

        // --- Opciones de evasion ---
        foreach (recurso_validator::LETRAS as $letra) {
            $texto = self::normalizar((string) ($q['opciones'][$letra] ?? ''));
            foreach (self::EVASION as $patron) {
                if (preg_match($patron, $texto)) {
                    $hard[] = "la opcion {$letra} es una opcion de evasion ('todas/ninguna de las anteriores', 'A y C', "
                        . "'no se puede determinar'...): cada opcion debe ser una respuesta concreta";
                    break;
                }
            }
        }

        // --- Tipificacion de los distractores ---
        if (($q['tipo_errores'][$correcta] ?? $sentinel) !== $sentinel) {
            $q['tipo_errores'][$correcta] = $sentinel; // La clave no es un error: se corrige sin reintentar.
            $soft[] = 'clave_tipificada';
        }
        $tipos = [];
        foreach (recurso_validator::LETRAS as $letra) {
            if ($letra === $correcta) {
                continue;
            }
            $tipo = (string) ($q['tipo_errores'][$letra] ?? '');
            if ($tipo === '' || $tipo === $sentinel) {
                $hard[] = "la opcion {$letra} es un distractor y debe llevar un tipo de error de la taxonomia";
            } else if (!in_array($tipo, $distractorcodigos, true)) {
                $hard[] = "el tipo de error '{$tipo}' de la opcion {$letra} no existe en la taxonomia";
            } else {
                $tipos[$letra] = $tipo;
            }
        }
        if (count($tipos) === 3 && count($distractorcodigos) >= 3) {
            $distintos = count(array_unique($tipos));
            if ($distintos === 1) {
                $hard[] = 'los tres distractores tienen el mismo tipo de error (' . reset($tipos) . '): cada uno debe '
                    . 'representar un error distinto';
            } else if ($distintos === 2) {
                $soft[] = 'tipos_repetidos';
            }
        }
        if (!$hayvisual && in_array(self::TIPO_VISUAL, $tipos, true)) {
            $soft[] = 'tipo_visual_sin_dato';
        }

        // --- Pista de longitud: la clave no debe ser la opcion mas larga por mucho ---
        $largos = [];
        foreach (recurso_validator::LETRAS as $letra) {
            $largos[$letra] = \core_text::strlen(trim(strip_tags((string) ($q['opciones'][$letra] ?? ''))));
        }
        if (isset($largos[$correcta])) {
            $otras = $largos;
            unset($otras[$correcta]);
            $media = array_sum($otras) / max(1, count($otras));
            if ($media >= 15 && $largos[$correcta] > max($otras)) {
                $ratio = $largos[$correcta] / $media;
                if ($ratio >= self::RATIO_SEVERA) {
                    $severa = true;
                }
                if ($ratio >= self::RATIO_PISTA) {
                    $soft[] = 'pista_longitud';
                }
            }
        }

        // --- Opciones casi iguales (no son excluyentes entre si) ---
        $palabras = [];
        foreach (recurso_validator::LETRAS as $letra) {
            $palabras[$letra] = self::palabras((string) ($q['opciones'][$letra] ?? ''));
        }
        $letras = recurso_validator::LETRAS;
        for ($i = 0; $i < 4; $i++) {
            for ($j = $i + 1; $j < 4; $j++) {
                $a = $palabras[$letras[$i]];
                $b = $palabras[$letras[$j]];
                if (count($a) < 5 || count($b) < 5) {
                    continue;
                }
                $union = count(array_unique(array_merge($a, $b)));
                if ($union > 0 && count(array_intersect($a, $b)) / $union >= self::SIMILITUD_OPCIONES) {
                    $soft[] = 'opciones_casi_iguales';
                    break 2;
                }
            }
        }

        return [
            'pregunta' => $q,
            'hard' => $hard,
            'soft' => array_values(array_unique($soft)),
            'severa' => $severa,
        ];
    }

    /**
     * @param string $texto
     * @return string Minusculas, sin etiquetas ni tildes, con espacios colapsados.
     */
    private static function normalizar(string $texto): string {
        $texto = \core_text::strtolower(strip_tags($texto));
        $texto = \core_text::specialtoascii($texto);
        return trim(preg_replace('/\s+/u', ' ', $texto));
    }

    /**
     * @param string $texto
     * @return string[] Palabras distintas de mas de tres letras.
     */
    private static function palabras(string $texto): array {
        $partes = preg_split('/[^\p{L}\p{N}]+/u', self::normalizar($texto), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_unique(array_filter($partes, static fn(string $p): bool => \core_text::strlen($p) > 3)));
    }
}
