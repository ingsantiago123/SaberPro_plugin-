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
 * Texto plano (.txt, .md): se lee entero y se corta en tramos virtuales de unas 1500 palabras. Acepta UTF-8, UTF-16 con
 * marca de orden de bytes y, lo que no sea UTF-8 valido, Windows-1252 (text_util::repair_utf8).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class text_source extends page_source {

    /** @var string[] */
    private array $pages;

    /**
     * @param string $path
     * @throws \moodle_exception
     */
    public function __construct(string $path) {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \moodle_exception('ingestfileunreadable', 'local_saberpro_rag');
        }
        if (strncmp($raw, "\xFF\xFE", 2) === 0 || strncmp($raw, "\xFE\xFF", 2) === 0) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-16');
        } else if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        $text = text_util::clean($raw);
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
