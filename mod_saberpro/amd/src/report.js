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

/**
 * Reporte docente (report.php y report_student.php): dibuja los graficos
 * con los datos que viajan en atributos data-* de cada canvas, y filtra la
 * lista de estudiantes por nombre y por nivel sin recargar la pagina. Si un
 * grafico falla se quita su contenedor: la tabla gemela ya muestra los
 * mismos datos.
 *
 * @module     mod_saberpro/report
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/str', 'mod_saberpro/charts'], function(Str, Charts) {

    /**
     * @param {HTMLElement} root
     */
    function initCharts(root) {
        var canvases = root.querySelectorAll('canvas[data-bars]');
        if (canvases.length) {
            require(['core/chartjs'], function(Chart) {
                Array.prototype.forEach.call(canvases, function(canvas) {
                    try {
                        var bars = JSON.parse(canvas.getAttribute('data-bars') || '[]');
                        if (!bars.length) {
                            throw new Error('sin datos');
                        }
                        Charts.performanceBars(Chart, canvas, bars);
                    } catch (e) {
                        var wrap = canvas.closest('.sp-chart-wrap');
                        if (wrap) {
                            wrap.remove();
                        }
                    }
                });
            });
        }
        if (root.querySelector('canvas[data-points]')) {
            Charts.initProgressChart('canvas[data-points]');
        }
    }

    /**
     * @param {HTMLElement} root
     */
    function initStudentFilter(root) {
        var table = root.querySelector('[data-region="students"]');
        if (!table) {
            return;
        }
        var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr[data-band]'));
        var search = root.querySelector('[data-region="student-search"]');
        var chips = root.querySelectorAll('[data-filter]');
        var count = root.querySelector('[data-region="student-count"]');
        var empty = root.querySelector('[data-region="student-empty"]');
        var band = 'all';

        var apply = function() {
            var query = (search.value || '').trim().toLowerCase();
            var shown = 0;
            rows.forEach(function(row) {
                var visible = (band === 'all' || row.getAttribute('data-band') === band) &&
                    (!query || row.getAttribute('data-name').indexOf(query) !== -1);
                row.hidden = !visible;
                if (visible) {
                    shown++;
                }
            });
            empty.hidden = shown > 0;
            Str.get_string('showingstudents', 'mod_saberpro', {shown: shown, total: rows.length}).then(function(text) {
                count.textContent = text;
                return text;
            }).catch(function() {
                count.textContent = shown + ' / ' + rows.length;
            });
        };

        search.addEventListener('input', apply);
        Array.prototype.forEach.call(chips, function(chip) {
            chip.addEventListener('click', function() {
                band = chip.getAttribute('data-filter');
                Array.prototype.forEach.call(chips, function(other) {
                    other.setAttribute('aria-pressed', other === chip ? 'true' : 'false');
                });
                apply();
            });
        });
        apply();
    }

    return {
        /**
         * @param {String} selector Raiz del reporte (.saberpro-app).
         */
        init: function(selector) {
            var root = document.querySelector(selector);
            if (!root) {
                return;
            }
            initCharts(root);
            initStudentFilter(root);
        }
    };
});
