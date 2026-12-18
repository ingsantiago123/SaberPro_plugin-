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
 * Contador diario de llamadas a la IA (generateContent) por proposito.
 *
 * La cuota de Gemini se reparte entre todo lo que usa la misma llave: los retos personalizados de los estudiantes, la
 * ingesta de documentos y la generacion automatica del banco. Para que el banco no se coma la cuota de los retos, el
 * banco tiene un tope diario propio y para aplicarlo hay que saber cuantas llamadas lleva hoy. gemini_client anota
 * cada llamada aqui (con el proposito que le pone quien llama; por defecto "otros"). Los embeddings se anotan siempre como
 * "embed" (por texto) y la lectura de documentos con IA como "ia": comparten cuota con lo demas, y la ingesta tiene su
 * propio tope por llave para ellos.
 *
 * El dia es el de la cuota de Google: se reinicia a medianoche hora del Pacifico.
 *
 * El conteo es POR LLAVE: cada llave de Gemini (principal y secundaria) es un proyecto de Google con su propia cuota, y
 * el tope diario del banco se aplica a cada una. La llave secundaria se anota en la misma columna con un 2 al final
 * (banco2, embed2, ia2, otros2), sin cambiar el esquema; la principal conserva banco, embed, ia y otros.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class usage {

    /** @var string Generacion automatica del banco. */
    const BANCO = 'banco';

    /** @var string Todo lo demas: retos de los estudiantes. */
    const OTROS = 'otros';

    /** @var string Textos vectorizados (embeddings): los de la ingesta de documentos y las consultas del RAG al generar. Se cuenta por texto. */
    const EMBED = 'embed';

    /** @var string Llamadas de lectura de documentos con IA (paginas sin texto de un PDF escaneado). */
    const IA = 'ia';

    /**
     * @param string $proposito
     * @param int $n Llamadas a sumar.
     * @param int $llave 1 = llave principal, 2 = secundaria.
     * @return void
     */
    public static function add(string $proposito, int $n = 1, int $llave = 1): void {
        global $DB;

        if ($n <= 0) {
            return;
        }
        $dia = self::dia();
        $proposito = self::columna($proposito, $llave);
        $now = time();

        // UPDATE primero (lo normal); si la fila del dia no existe se crea, y si otro proceso la creo en el
        // medio el UPDATE de reintento la encuentra.
        $sql = 'UPDATE {local_saberpro_rag_ia_uso} SET llamadas = llamadas + :n, timemodified = :now
                 WHERE dia = :dia AND proposito = :proposito';
        $params = ['n' => $n, 'now' => $now, 'dia' => $dia, 'proposito' => $proposito];
        $DB->execute($sql, $params);
        if (!$DB->record_exists('local_saberpro_rag_ia_uso', ['dia' => $dia, 'proposito' => $proposito])) {
            try {
                $DB->insert_record('local_saberpro_rag_ia_uso', (object) [
                    'dia' => $dia, 'proposito' => $proposito, 'llamadas' => $n, 'timemodified' => $now,
                ]);
            } catch (\Throwable $e) {
                $DB->execute($sql, $params);
            }
        }
    }

    /**
     * @param string $proposito
     * @param int|null $llave 1 = principal, 2 = secundaria, null = la suma de las dos.
     * @return int Llamadas de hoy (dia de cuota).
     */
    public static function today(string $proposito, ?int $llave = null): int {
        global $DB;
        if ($llave !== null) {
            return (int) $DB->get_field('local_saberpro_rag_ia_uso', 'llamadas',
                ['dia' => self::dia(), 'proposito' => self::columna($proposito, $llave)]);
        }
        return (int) $DB->get_field_sql('SELECT SUM(llamadas) FROM {local_saberpro_rag_ia_uso} WHERE dia = ? AND proposito IN (?, ?)',
            [self::dia(), self::columna($proposito, 1), self::columna($proposito, 2)]);
    }

    /**
     * @param string $proposito banco | embed | ia | otros (cualquier otro valor cuenta como otros).
     * @param int $llave 1 = principal, 2 = secundaria.
     * @return string Valor de la columna proposito.
     */
    private static function columna(string $proposito, int $llave): string {
        $base = in_array($proposito, [self::BANCO, self::EMBED, self::IA], true) ? $proposito : self::OTROS;
        return $base . ($llave === 2 ? '2' : '');
    }

    /**
     * @return string AAAA-MM-DD del dia de cuota actual.
     */
    public static function dia(): string {
        return (new \DateTime('now', new \DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    }

    /**
     * Primer instante en que la cuota diaria ya se reinicio (medianoche del Pacifico mas 5 minutos de margen).
     *
     * @return int
     */
    public static function next_reset(): int {
        try {
            $reset = new \DateTime('tomorrow midnight', new \DateTimeZone('America/Los_Angeles'));
            $reset->modify('+5 minutes');
            return $reset->getTimestamp();
        } catch (\Throwable $e) {
            return time() + 6 * HOURSECS;
        }
    }
}
