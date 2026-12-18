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

use local_saberpro_rag\local\text_util;

defined('MOODLE_INTERNAL') || die();

/**
 * Word (.docx): un zip con word/document.xml. Se recorre con XMLReader (sin cargar el XML entero en memoria): cada parrafo
 * (w:p) queda en su propia linea separada por una linea en blanco, las celdas de tabla y las tabulaciones como espacios, y el
 * texto se corta en tramos virtuales de unas 1500 palabras. Usa solo las extensiones zip y xml que Moodle ya exige.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class docx_source extends page_source {

    /** @var string Espacio de nombres de WordprocessingML. */
    const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** @var string[] */
    private array $pages;

    /**
     * @param string $path
     * @throws \moodle_exception
     */
    public function __construct(string $path) {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \moodle_exception('ingestfileunreadable', 'local_saberpro_rag');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false || $xml === '') {
            throw new \moodle_exception('ingestdocxinvalid', 'local_saberpro_rag');
        }

        $paragraphs = [];
        $reader = new \XMLReader();
        // LIBXML_NONET: nunca se resuelve nada por red; no se expanden entidades externas.
        if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new \moodle_exception('ingestdocxinvalid', 'local_saberpro_rag');
        }
        unset($xml);

        $current = '';
        $inparagraph = false;
        while ($reader->read()) {
            if ($reader->namespaceURI !== self::NS_W) {
                continue;
            }
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'p':
                        $inparagraph = true;
                        $current = '';
                        if ($reader->isEmptyElement) {
                            $inparagraph = false;
                        }
                        break;
                    case 't':
                        if ($inparagraph && !$reader->isEmptyElement) {
                            $current .= $reader->readString();
                        }
                        break;
                    case 'tab':
                    case 'br':
                    case 'cr':
                        $current .= ' ';
                        break;
                }
            } else if ($reader->nodeType === \XMLReader::END_ELEMENT && $reader->localName === 'p' && $inparagraph) {
                $inparagraph = false;
                $line = trim($current);
                if ($line !== '') {
                    $paragraphs[] = $line;
                }
            }
        }
        $reader->close();

        $text = text_util::clean(implode("\n\n", $paragraphs));
        $this->pages = $text === '' ? [] : self::paginate($text);
    }

    /**
     * @return int
     */
    public function page_count(): int {
        return count($this->pages);
    }

    /**
     * @param int $pagenum
     * @return string
     */
    public function read_page(int $pagenum): string {
        return $this->pages[$pagenum - 1] ?? '';
    }
}
