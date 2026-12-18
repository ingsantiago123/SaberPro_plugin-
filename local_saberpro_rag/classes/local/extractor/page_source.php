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

namespace local_saberpro_rag\local\extractor;

defined('MOODLE_INTERNAL') || die();

/**
 * Un documento abierto que entrega su texto pagina por pagina, sin IA ni red: PDF con texto (libreria PHP incluida en el
 * plugin), Word (.docx) y texto plano (.txt, .md). En txt y docx una "pagina" es un tramo virtual de unas 1500 palabras.
 *
 * El motor abre la fuente en cada unidad de trabajo, lee las paginas que faltan hasta agotar su tiempo y las guarda en
 * knowledge_page; el texto que devuelve es crudo (la limpieza y la puerta de calidad las hace el motor).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class page_source {

    /** @var string Tipos de archivo que sabe leer. */
    const KIND_PDF = 'pdf';
    const KIND_DOCX = 'docx';
    const KIND_TEXT = 'texto';

    /** @var int Palabras de un tramo virtual (txt y docx). */
    const WORDS_PER_PAGE = 1500;

    /**
     * @return int Paginas del documento.
     */
    abstract public function page_count(): int;

    /**
     * @param int $pagenum Desde 1.
     * @return string Texto crudo de la pagina ('' si no tiene).
     */
    abstract public function read_page(int $pagenum): string;

    /**
     * Libera lo que tenga abierto.
     *
     * @return void
     */
    public function close(): void {
    }

    /**
     * @param string $filename Nombre del archivo subido.
     * @param string $mimetype
     * @return string KIND_* o '' si no es un tipo que se sepa leer.
     */
    public static function kind_for(string $filename, string $mimetype = ''): string {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext === 'pdf' || $mimetype === 'application/pdf') {
            return self::KIND_PDF;
        }
        if ($ext === 'docx') {
            return self::KIND_DOCX;
        }
        if (in_array($ext, ['txt', 'md', 'text'], true) || strpos($mimetype, 'text/') === 0) {
            return self::KIND_TEXT;
        }
        return '';
    }

    /**
     * @param string $path Ruta de un archivo local (copia temporal del archivo de Moodle).
     * @param string $kind KIND_*
     * @return page_source
     * @throws \moodle_exception Si el archivo no se puede abrir.
     */
    public static function open(string $path, string $kind): page_source {
        switch ($kind) {
            case self::KIND_PDF:
                return new pdf_source($path);
            case self::KIND_DOCX:
                return new docx_source($path);
            case self::KIND_TEXT:
                return new text_source($path);
        }
        throw new \moodle_exception('ingestunsupportedtype', 'local_saberpro_rag');
    }

    /**
     * Corta un texto largo en tramos de unas WORDS_PER_PAGE palabras sin partir parrafos (y, si un parrafo solo ya es
     * mayor, por palabras).
     *
     * @param string $text Texto con parrafos separados por saltos de linea.
     * @return string[] Lista de tramos (el primero es la pagina 1).
     */
    protected static function paginate(string $text): array {
        $pages = [];
        $buf = [];
        $count = 0;
        foreach (preg_split('/\n/u', $text) ?: [] as $line) {
            $w = \local_saberpro_rag\local\text_util::words($line);
            if ($w > self::WORDS_PER_PAGE) {
                // Una linea enorme (texto sin saltos de linea): se corta por palabras.
                if ($count > 0) {
                    $pages[] = implode("\n", $buf);
                    $buf = [];
                    $count = 0;
                }
                $words = preg_split('/\s+/u', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach (array_chunk($words, self::WORDS_PER_PAGE) as $part) {
                    $pages[] = implode(' ', $part);
                }
                continue;
            }
            if ($count > 0 && $count + $w > self::WORDS_PER_PAGE) {
                $pages[] = implode("\n", $buf);
                $buf = [];
                $count = 0;
            }
            $buf[] = $line;
            $count += $w;
        }
        if ($count > 0 || !empty($buf)) {
            $pages[] = implode("\n", $buf);
        }
        return $pages;
    }
}
