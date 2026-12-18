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
 * Troceador mecanico de documentos: convierte el texto de las paginas en fragmentos de un tamano parejo para vectorizar.
 * Funcion pura (sin base de datos ni red), repetible y gratis: reemplaza al troceo por IA, que reescribia el documento
 * entero (tope de 65 mil tokens de salida y de tiempo) y devolvia fragmentos de 9 a 551 palabras.
 *
 * Reglas:
 * - Limpia cada pagina (text_util::clean) y quita encabezados y pies que se repiten de pagina en pagina.
 * - Rehace los parrafos (el PDF corta las lineas a ancho fijo) y reconoce la estructura: ARTICULO / CAPITULO / TITULO /
 *   SECCION / PARAGRAFO, "RESPONDA LAS PREGUNTAS", "Pregunta n" y, en cuadernillos de preguntas, los items numerados.
 *   Una pagina que termina a mitad de una oracion se une con la siguiente.
 * - Empaqueta bloques hasta el tamano objetivo sin partir oraciones; la estructura abre fragmento nuevo cuando el actual
 *   ya tiene lo suficiente (asi un articulo corto no queda solo y uno largo no se mezcla con otro).
 * - Un bloque mayor al maximo se corta por oraciones y, si una oracion sola lo excede, por palabras.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class chunker {

    /** @var string Teoria, guia o marco de referencia. */
    const KIND_MARCO = 'marco';

    /** @var string Cuadernillo con preguntas reales (cada pregunta con sus opciones es una unidad). */
    const KIND_PREGUNTAS = 'preguntas';

    /** @var string Encabezados y articulos de textos normativos. */
    const RE_ESTRUCTURA = '/^(?:art[ií]culo|art\.)\s+(?:\d+|transitorio|[uú]nico)\b'
        . '|^(?:cap[ií]tulo|t[ií]tulo|secci[oó]n|libro|parte)\s+(?:[ivxlcdm]+\b|\d+|[uú]nic[oa]\b|primer[oa]\b|segund[oa]\b'
        . '|tercer[oa]\b|cuart[oa]\b|quint[oa]\b)|^par[aá]grafo\b/iu';

    /** @var string Encabezado de division (va siempre pegado al texto que le sigue). */
    const RE_ENCABEZADO = '/^(?:cap[ií]tulo|t[ií]tulo|secci[oó]n|libro|parte)\s/iu';

    /** @var string Inicio de pregunta o de grupo de preguntas. */
    const RE_PREGUNTA = '/^(?:respond[ae]\s+(?:la|las)\s+pregunta|pregunta\s+\d|preguntas\s+\d)/iu';

    /** @var string Item numerado de un cuadernillo ("12. Un sismologo afirma..."). */
    const RE_ITEM = '/^\d{1,3}\.\s+\S/u';

    /** @var string Una linea que termina asi cierra una oracion. */
    const RE_FIN = '/[\.\?\!:;»”"\)]$/u';

    /** @var string Encabezado de la tabla de claves de respuesta de un cuadernillo: siempre abre fragmento nuevo, para que no se mezcle con las ultimas preguntas. */
    const RE_CLAVES = '/^(?:posici[oó]n|informaci[oó]n de cada pregunta|claves? de respuestas?|respuestas? correctas?)$/iu';

    /**
     * @param array $pages Lista de ['page' => int, 'text' => string] en orden.
     * @param array $opts kind (KIND_*), target (palabras objetivo), max (palabras maximas), min (palabras por debajo de
     *              las que un ultimo fragmento se une al anterior).
     * @return array Lista de ['text' => string, 'words' => int, 'pagefrom' => int, 'pageto' => int].
     */
    public static function split(array $pages, array $opts = []): array {
        $kind = ($opts['kind'] ?? self::KIND_MARCO) === self::KIND_PREGUNTAS ? self::KIND_PREGUNTAS : self::KIND_MARCO;
        $target = max(60, (int) ($opts['target'] ?? 220));
        $max = max($target + 20, (int) ($opts['max'] ?? (int) round($target * 1.4)));
        $min = max(0, (int) ($opts['min'] ?? 40));

        $clean = [];
        foreach ($pages as $p) {
            $text = text_util::clean((string) ($p['text'] ?? ''));
            if ($text !== '') {
                $clean[] = ['page' => (int) $p['page'], 'text' => $text];
            }
        }
        $clean = self::strip_running_lines($clean);

        $blocks = [];
        foreach ($clean as $p) {
            $first = true;
            foreach (self::blocks_of_page($p['text'], $kind) as $b) {
                $b['pagefrom'] = $p['page'];
                $b['pageto'] = $p['page'];
                $b['first'] = $first;
                $first = false;
                $blocks[] = $b;
            }
        }
        return self::pack(self::join_across_pages($blocks), $kind, $target, $max, $min);
    }

    /**
     * Quita las lineas que se repiten en los bordes de muchas paginas (encabezado, pie, numero de pagina). Una linea es
     * "la misma" aunque cambie el numero ("5 Modulo de razonamiento" y "9 Modulo de razonamiento"). Con menos de 4
     * paginas solo se quitan los numeros de pagina sueltos.
     *
     * @param array $pages Lista de ['page', 'text'] ya limpias.
     * @return array La misma lista sin esas lineas (las paginas que quedan vacias se descartan).
     */
    private static function strip_running_lines(array $pages): array {
        $n = count($pages);
        $threshold = max(3, (int) ceil($n * 0.3));
        $edges = [];
        $counts = [];
        foreach ($pages as $i => $p) {
            $lines = explode("\n", $p['text']);
            $filled = array_keys(array_filter($lines, static fn(string $l): bool => trim($l) !== ''));
            $at = array_unique(array_merge(array_slice($filled, 0, 4), array_slice($filled, -3)));
            $seen = [];
            foreach ($at as $li) {
                $key = self::line_key($lines[$li]);
                if ($key === '' || mb_strlen($key) > 120) {
                    continue;
                }
                $edges[$i][$li] = $key;
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
        }

        $out = [];
        foreach ($pages as $i => $p) {
            $lines = explode("\n", $p['text']);
            foreach ($edges[$i] ?? [] as $li => $key) {
                $onlynumber = (bool) preg_match('/^\s*(?:p[aá]gina\s+)?\d{1,4}(?:\s+de\s+\d{1,4})?\s*$/iu', $lines[$li]);
                if ($onlynumber || ($n >= 4 && $counts[$key] >= $threshold)) {
                    unset($lines[$li]);
                }
            }
            $text = trim(implode("\n", $lines));
            if ($text !== '') {
                $out[] = ['page' => $p['page'], 'text' => $text];
            }
        }
        return $out;
    }

    /**
     * @param string $line
     * @return string Clave para comparar lineas entre paginas (sin numeros, en minuscula); vacia si no hay letras ni numeros.
     */
    private static function line_key(string $line): string {
        $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', preg_replace('/\d+/u', '#', $line) ?? $line) ?? $line));
        return preg_match('/[\p{L}#]/u', $key) ? $key : '';
    }

    /**
     * Divide una pagina en bloques (parrafos). El PDF parte las lineas a ancho fijo: un parrafo termina en una linea corta
     * que cierra una oracion, o antes de un marcador de estructura, o en una linea en blanco.
     *
     * @param string $text Pagina limpia.
     * @param string $kind
     * @return array Lista de ['text' => string, 'marker' => bool, 'heading' => bool].
     */
    private static function blocks_of_page(string $text, string $kind): array {
        $lines = explode("\n", $text);
        $lens = [];
        foreach ($lines as $l) {
            if (trim($l) !== '') {
                $lens[] = mb_strlen(trim($l));
            }
        }
        if (empty($lens)) {
            return [];
        }
        sort($lens);
        $width = max(30, $lens[(int) floor(0.8 * (count($lens) - 1))]);

        $blocks = [];
        $cur = '';
        $curmarker = 0;
        $flush = static function () use (&$blocks, &$cur, &$curmarker): void {
            $t = trim($cur);
            if ($t !== '') {
                $blocks[] = [
                    'text' => $t,
                    'marker' => $curmarker > 0,
                    'hard' => $curmarker === 2,
                    'heading' => $curmarker === 1 && (bool) preg_match(self::RE_ENCABEZADO, $t) && text_util::words($t) <= 40,
                ];
            }
            $cur = '';
            $curmarker = 0;
        };

        $prev = '';
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '') {
                $flush();
                $prev = '';
                continue;
            }
            $type = self::marker_type($t, $kind);
            if ($type > 0) {
                $flush();
                $cur = $t;
                $curmarker = $type;
            } else if ($cur === '') {
                $cur = $t;
            } else if (preg_match(self::RE_FIN, $prev) && mb_strlen($prev) < 0.7 * $width) {
                $flush();
                $cur = $t;
            } else {
                $cur .= ' ' . $t;
            }
            $prev = $t;
        }
        $flush();
        return $blocks;
    }

    /**
     * @param string $line Linea ya recortada.
     * @param string $kind
     * @return int 0 = no es marcador; 1 = abre una unidad de estructura (articulo, capitulo, pregunta, item numerado) y
     *             abre fragmento nuevo cuando el actual ya tiene lo suficiente; 2 = abre SIEMPRE fragmento nuevo (tabla de claves).
     */
    private static function marker_type(string $line, string $kind): int {
        if (preg_match(self::RE_CLAVES, $line)) {
            return 2;
        }
        if (preg_match(self::RE_ESTRUCTURA, $line) || preg_match(self::RE_PREGUNTA, $line)) {
            return 1;
        }
        return $kind === self::KIND_PREGUNTAS && preg_match(self::RE_ITEM, $line) ? 1 : 0;
    }

    /**
     * Une el ultimo bloque de una pagina con el primero de la siguiente cuando la oracion sigue (la pagina no termino en
     * punto y la siguiente no abre con un marcador).
     *
     * @param array $blocks
     * @return array
     */
    private static function join_across_pages(array $blocks): array {
        $out = [];
        foreach ($blocks as $b) {
            $last = count($out) - 1;
            if ($last >= 0 && $b['first'] && !$b['marker'] && !$out[$last]['heading'] && !$out[$last]['hard']
                    && $out[$last]['pageto'] + 1 === $b['pagefrom'] && !preg_match(self::RE_FIN, $out[$last]['text'])) {
                $out[$last]['text'] .= ' ' . $b['text'];
                $out[$last]['pageto'] = $b['pageto'];
                continue;
            }
            $out[] = $b;
        }
        return $out;
    }

    /**
     * Empaqueta los bloques en fragmentos.
     *
     * @param array $blocks
     * @param string $kind
     * @param int $target Palabras objetivo.
     * @param int $max Palabras maximas.
     * @param int $min Un ultimo fragmento con menos palabras se une al anterior si cabe.
     * @return array
     */
    private static function pack(array $blocks, string $kind, int $target, int $max, int $min): array {
        $soft = (int) round($target * ($kind === self::KIND_PREGUNTAS ? 0.5 : 0.65));
        $chunks = [];
        $cur = [];
        $words = 0;
        $from = 0;
        $to = 0;
        $emit = static function () use (&$chunks, &$cur, &$words, &$from, &$to): void {
            if (!empty($cur)) {
                $text = implode("\n", $cur);
                $chunks[] = ['text' => $text, 'words' => text_util::words($text), 'pagefrom' => $from, 'pageto' => $to];
            }
            $cur = [];
            $words = 0;
            $from = 0;
            $to = 0;
        };

        foreach ($blocks as $block) {
            foreach (self::pieces($block, $target, $max) as $piece) {
                $w = text_util::words($piece['text']);
                if ($piece['hard'] || ($piece['marker'] && $words >= $soft)) {
                    $emit();
                }
                if ($words > 0 && $words + $w > $max) {
                    $emit();
                } else if ($words >= $soft && $words + $w > $target) {
                    $emit();
                }
                if (empty($cur)) {
                    $from = $piece['pagefrom'];
                }
                $cur[] = $piece['text'];
                $words += $w;
                $to = $piece['pageto'];
            }
        }
        $emit();

        $n = count($chunks);
        if ($n >= 2 && $chunks[$n - 1]['words'] < $min && $chunks[$n - 2]['words'] + $chunks[$n - 1]['words'] <= (int) round($max * 1.2)) {
            $chunks[$n - 2]['text'] .= "\n" . $chunks[$n - 1]['text'];
            $chunks[$n - 2]['words'] += $chunks[$n - 1]['words'];
            $chunks[$n - 2]['pageto'] = $chunks[$n - 1]['pageto'];
            array_pop($chunks);
        }

        // Un fragmento identico a otro (encabezados que se colaron, paginas repetidas) no se vuelve a guardar.
        $seen = [];
        $unique = [];
        foreach ($chunks as $c) {
            $hash = md5(mb_strtolower(preg_replace('/\s+/u', ' ', $c['text']) ?? $c['text']));
            if (!isset($seen[$hash])) {
                $seen[$hash] = true;
                $unique[] = $c;
            }
        }
        return $unique;
    }

    /**
     * Un bloque mayor al maximo se corta por oraciones (hasta el objetivo cada pieza) y, si una oracion sola lo excede, por
     * palabras. La primera pieza conserva la marca de estructura del bloque.
     *
     * @param array $block
     * @param int $target
     * @param int $max
     * @return array Lista de bloques (el mismo si no hacia falta cortarlo).
     */
    private static function pieces(array $block, int $target, int $max): array {
        if (text_util::words($block['text']) <= $max) {
            return [$block];
        }
        $sentences = preg_split('/(?<=[\.\?\!;:])\s+(?=[\p{Lu}\d¿¡«"“(])/u', $block['text']) ?: [$block['text']];
        $out = [];
        $first = true;
        $push = static function (string $t) use (&$out, &$first, $block): void {
            $out[] = [
                'text' => $t,
                'marker' => $first ? $block['marker'] : false,
                'hard' => $first ? $block['hard'] : false,
                'heading' => false,
                'pagefrom' => $block['pagefrom'],
                'pageto' => $block['pageto'],
            ];
            $first = false;
        };

        $buf = '';
        $bufwords = 0;
        foreach ($sentences as $s) {
            $sw = text_util::words($s);
            if ($sw > $max) {
                if ($bufwords > 0) {
                    $push($buf);
                    $buf = '';
                    $bufwords = 0;
                }
                $words = preg_split('/\s+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach (array_chunk($words, $target) as $part) {
                    $push(implode(' ', $part));
                }
                continue;
            }
            if ($bufwords > 0 && $bufwords + $sw > $target) {
                $push($buf);
                $buf = '';
                $bufwords = 0;
            }
            $buf = $buf === '' ? $s : $buf . ' ' . $s;
            $bufwords += $sw;
        }
        if ($bufwords > 0) {
            $push($buf);
        }
        return $out;
    }
}
