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
 * Interaccion del panel de administracion del motor RAG: filtros por
 * botones/select y busqueda en vivo sobre listados (documentos, marco,
 * distractores), y resaltado de la seccion a la que se vuelve despues de
 * guardar (#comp-<competencia>).
 *
 * Las confirmaciones de borrado las atiende core/utility (enlaces con
 * data-confirmation="modal"): basta con cargarlo. La pantalla de documentos se
 * recarga sola mientras hay documentos en proceso (ver setupAutoRefresh).
 *
 * Todo es mejora progresiva: sin JS se ve el listado completo y los
 * enlaces navegan directo.
 *
 * Marcado que espera, dentro de un contenedor [data-spr-filter-root]:
 * - button[data-spr-filter="<campo>"][data-value]: un grupo por campo; el
 *   que tenga .is-active al cargar es el filtro inicial ("" = todos).
 * - select[data-spr-filter="<campo>"]: igual, con su value.
 * - input[data-spr-search]: busqueda sobre data-search de cada elemento.
 * - [data-spr-item] con data-filter-<campo> y data-search.
 * - [data-spr-empty]: se muestra cuando ningun elemento coincide.
 *
 * @module     local_saberpro_rag/admin
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/utility'], function() {

    /**
     * Minuscula y sin tildes, para que "critica" encuentre "Critica" (con o sin tilde).
     *
     * @param {String} text
     * @return {String}
     */
    var normalize = function(text) {
        return String(text || '').toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').trim();
    };

    /**
     * @param {HTMLElement} root
     */
    var setupRoot = function(root) {
        var state = {};
        var search = root.querySelector('[data-spr-search]');
        var items = Array.prototype.slice.call(root.querySelectorAll('[data-spr-item]'));
        var empty = root.querySelector('[data-spr-empty]');

        var apply = function() {
            var query = search ? normalize(search.value) : '';
            var visible = 0;
            items.forEach(function(item) {
                var show = Object.keys(state).every(function(key) {
                    return state[key] === '' || item.getAttribute('data-filter-' + key) === state[key];
                });
                if (show && query !== '') {
                    show = normalize(item.getAttribute('data-search')).indexOf(query) !== -1;
                }
                item.hidden = !show;
                visible += show ? 1 : 0;
            });
            if (empty) {
                empty.hidden = visible !== 0;
            }
        };

        root.querySelectorAll('button[data-spr-filter]').forEach(function(button) {
            var key = button.getAttribute('data-spr-filter');
            if (!(key in state)) {
                state[key] = '';
            }
            if (button.classList.contains('is-active')) {
                state[key] = button.getAttribute('data-value');
            }
            button.addEventListener('click', function() {
                state[key] = button.getAttribute('data-value');
                root.querySelectorAll('button[data-spr-filter="' + key + '"]').forEach(function(other) {
                    var on = other === button;
                    other.classList.toggle('is-active', on);
                    other.setAttribute('aria-pressed', on ? 'true' : 'false');
                });
                apply();
            });
        });

        root.querySelectorAll('select[data-spr-filter]').forEach(function(select) {
            var key = select.getAttribute('data-spr-filter');
            state[key] = select.value;
            select.addEventListener('change', function() {
                state[key] = select.value;
                apply();
            });
        });

        if (search) {
            search.addEventListener('input', apply);
            // Escape limpia la busqueda sin tener que borrar a mano.
            search.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && search.value !== '') {
                    search.value = '';
                    apply();
                }
            });
        }

        apply();
    };

    /**
     * Resalta un momento la seccion del ancla (ej. despues de guardar una
     * evidencia se vuelve a #comp-lectura-critica).
     */
    var highlightAnchor = function() {
        if (!window.location.hash || window.location.hash.length < 2) {
            return;
        }
        var target = document.getElementById(decodeURIComponent(window.location.hash.substring(1)));
        if (!target || !target.closest('.sprag-app, .sprag-lite, .sprag-plus')) {
            return;
        }
        target.classList.add('is-highlight');
        window.setTimeout(function() {
            target.classList.remove('is-highlight');
        }, 2200);
    };

    /**
     * Lista de recursos del formulario del agente: marcar un recurso activa su
     * prioridad y actualiza el contador de su familia. Sin JS todo sigue
     * funcionando (la prioridad de un recurso sin marcar se ignora en el
     * servidor).
     *
     * @param {HTMLElement} root Contenedor [data-region="recursos"].
     */
    var setupRecursos = function(root) {
        root.querySelectorAll('.spr-recurso').forEach(function(row) {
            var check = row.querySelector('input[type="checkbox"]');
            var selects = row.querySelectorAll('select');
            if (!check) {
                return;
            }
            check.addEventListener('change', function() {
                row.classList.toggle('is-on', check.checked);
                selects.forEach(function(select) {
                    select.disabled = !check.checked;
                });
                var family = row.closest('.spr-recursos-fam');
                var counter = family ? family.querySelector('.spr-recursos-count') : null;
                if (counter) {
                    var marked = family.querySelectorAll('.spr-recurso input[type="checkbox"]:checked').length;
                    counter.textContent = counter.textContent.replace(/^\d+/, String(marked));
                }
            });
        });
    };

    /**
     * Recarga la pagina cada pocos segundos mientras hay documentos en proceso (la ingesta corre en segundo plano y el estado
     * vive en la base de datos). No recarga si hay un dialogo abierto, un campo con el foco, texto escrito en la busqueda o la
     * pestana esta oculta, y conserva el filtro por estado activo.
     *
     * @param {HTMLElement} marker Elemento con data-spr-autorefresh="<segundos>".
     */
    var setupAutoRefresh = function(marker) {
        var seconds = Math.max(3, parseInt(marker.getAttribute('data-spr-autorefresh'), 10) || 10);
        var tick = function() {
            var search = document.querySelector('[data-spr-search]');
            var active = document.activeElement;
            var busy = document.hidden
                || document.querySelector('.modal.show')
                || (search && search.value !== '')
                || (active && /^(INPUT|SELECT|TEXTAREA)$/.test(active.tagName));
            if (busy) {
                window.setTimeout(tick, seconds * 1000);
                return;
            }
            var url = new URL(window.location.href);
            var current = document.querySelector('button[data-spr-filter="status"].is-active');
            var value = current ? current.getAttribute('data-value') : '';
            if (value) {
                url.searchParams.set('status', value);
            } else {
                url.searchParams.delete('status');
            }
            ['action', 'id', 'sesskey'].forEach(function(name) {
                url.searchParams.delete(name);
            });
            window.location.replace(url.toString());
        };
        window.setTimeout(tick, seconds * 1000);
    };

    return {
        init: function() {
            // .sprag-lite: la raiz en modo preview (ver classes/local/preview.php).
            document.querySelectorAll('.sprag-app [data-spr-filter-root], .sprag-lite [data-spr-filter-root], .sprag-plus [data-spr-filter-root]').forEach(setupRoot);
            document.querySelectorAll('.sprag-app [data-region="recursos"], .sprag-lite [data-region="recursos"], .sprag-plus [data-region="recursos"]')
                .forEach(setupRecursos);
            var refresh = document.querySelector('.sprag-app[data-spr-autorefresh], .sprag-lite[data-spr-autorefresh], .sprag-plus[data-spr-autorefresh]');
            if (refresh) {
                setupAutoRefresh(refresh);
            }
            highlightAnchor();
        }
    };
});
