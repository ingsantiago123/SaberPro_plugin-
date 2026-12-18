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

use local_saberpro_rag\vendor\Smalot\PdfParser\Config;
use local_saberpro_rag\vendor\Smalot\PdfParser\Parser;

defined('MOODLE_INTERNAL') || die();

/**
 * PDF con capa de texto, leido en PHP puro con la libreria smalot/pdfparser (rama de DenysMedvid con descifrado, v2.13.2)
 * que viaja dentro del plugin en classes/vendor con el namespace prefijado: no necesita Composer, binarios ni ajustes del
 * servidor. Lee tambien PDF protegidos con clave de usuario vacia (RC4 40/128 bits y AES), como la Constitucion del 91.
 *
 * Medido (2026-10-06) sobre los 7 PDF reales: la Constitucion (108 paginas, cifrada) se lee entera en 0,6 s y 8 MB; los
 * cuadernillos (17-20 paginas con hasta 199 imagenes) en 1-2 s. No hace OCR: un PDF escaneado da paginas vacias y lo
 * resuelve la lectura con IA.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pdf_source extends page_source {

    /** @var int Bytes maximos que se admite al descomprimir un solo flujo del PDF (proteccion ante archivos bomba). */
    const DECODE_LIMIT = 64 * 1048576;

    /** @var \local_saberpro_rag\vendor\Smalot\PdfParser\Page[] */
    private array $pages;

    /**
     * @param string $path
     * @throws \moodle_exception Si la libreria no puede leer el archivo (dañado, o protegido con clave).
     */
    public function __construct(string $path) {
        $config = new Config();
        // Las imagenes no se guardan en memoria: aqui solo interesa el texto.
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(self::DECODE_LIMIT);
        try {
            $pdf = (new Parser([], $config))->parseFile($path);
            $this->pages = array_values($pdf->getPages());
        } catch (\Throwable $e) {
            throw new \moodle_exception('ingestpdfunreadable', 'local_saberpro_rag', '', $e->getMessage());
        }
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
        $page = $this->pages[$pagenum - 1] ?? null;
        if ($page === null) {
            return '';
        }
        try {
            return (string) $page->getText();
        } catch (\Throwable $e) {
            // Una pagina que la libreria no logra leer queda vacia: la puerta de calidad decide que hacer con ella.
            debugging('saberpro_rag: no se pudo leer la pagina ' . $pagenum . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
            return '';
        }
    }

    /**
     * @return void
     */
    public function close(): void {
        $this->pages = [];
        gc_collect_cycles();
    }
}
