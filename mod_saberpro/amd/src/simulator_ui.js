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
 * Controla el ciclo completo del intento: pedir/retomar, hacer polling cada
 * 3s mientras se disena y se genera, y renderizar/responder las preguntas
 * cuando estan listas. Sin build de grunt configurado en este entorno todavia -
 * amd/build/simulator_ui.min.js es una copia funcional de este mismo archivo
 * (ver avance_saberpro_rag.md).
 *
 * EXAMEN POR BLOQUES: get_attempt_status devuelve bloques - un estimulo
 * (texto, tabla, grafico, linea de tiempo, codigo, Venn...) con las
 * preguntas que lo comparten. Este modulo arma el modelo de vista de cada
 * bloque (encabezado "responde las preguntas 3 a 6...", estimulo una sola vez,
 * chips de navegacion agrupados) y las plantillas lo pintan.
 *
 * "Plan B" de los estimulos visuales: la tabla, la linea de tiempo, el codigo
 * y el texto son HTML puro (no pueden "fallar"), pero los graficos dependen de
 * Chart.js (core/chartjs) dibujando en un <canvas> DESPUES de insertar la
 * plantilla, y el Venn de que sus regiones sean coherentes. Si algo de eso
 * falla (datos incoherentes que la IA alucino a pesar de la validacion del
 * servidor, el modulo AMD no carga...), se oculta el BLOQUE ENTERO y se avisa
 * al servidor (mod_saberpro_skip_item), que omite todas sus preguntas sin
 * responder - el estimulo se comparte, asi que ninguna se puede contestar.
 *
 * Formulas: los textos llegan ya como HTML con las formulas marcadas
 * (text_formatter). Templates.replaceNodeContents() avisa a los filtros
 * (core_filters/events, notifyFilterContentUpdated) sobre el contenido nuevo
 * y el filtro de MathJax del sitio (que attempt.php dejo cargado) las dibuja.
 *
 * @module     mod_saberpro/simulator_ui
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['jquery', 'core/ajax', 'core/templates', 'core/notification', 'mod_saberpro/charts'],
function($, Ajax, Templates, Notification, Charts) {

    var POLL_INTERVAL_MS = 3000;
    var OPTION_KEYS = ['A', 'B', 'C', 'D'];

    /** @var {Array} Acentos de las competencias en el diseno INCConnection Plus (mod_saberpro\local\plusnav::ACCENTS). */
    var ACCENTS = ['#65CBE3', '#FF00FF', '#F9A032', '#2B7FFF', '#34D399', '#A855F7'];

    /**
     * Icono lucide de una competencia a partir de su nombre (mismo criterio que plusnav::comp_icon).
     *
     * @param {String} label
     * @return {String}
     */
    function competencyIcon(label) {
        var text = (label || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        var map = [['lectura', 'book-open'], ['razonamiento', 'calculator'], ['cuantitativ', 'calculator'],
            ['ciudadan', 'landmark'], ['comunicacion', 'pen-tool'], ['escrit', 'pen-tool'], ['ingles', 'languages'],
            ['english', 'languages'], ['software', 'code'], ['program', 'code'], ['gestion', 'briefcase'],
            ['salud', 'heart-handshake'], ['ingenier', 'cpu']];
        for (var i = 0; i < map.length; i++) {
            if (text.indexOf(map[i][0]) !== -1) {
                return map[i][1];
            }
        }
        return 'target';
    }

    /**
     * A partir de este tiempo de espera (calculado en el servidor, ver
     * elapsedsecs en get_attempt_status.php) se le avisa al estudiante que
     * puede cerrar la pestana - la generacion es por paquetes de bloques y
     * resiliente (reintentos diferidos, notificacion de Moodle al terminar).
     */
    var LONG_WAIT_MS = 25000;

    /** @var {Object} Chart del resumen final, para destruirlo antes de volver a pintar. */
    var summaryChart = null;

    /** @var {Array} Charts de los estimulos del ultimo render, para destruirlos antes de volver a pintar. */
    var stimulusCharts = [];

    /**
     * Disposicion del diagrama de Venn (viewBox, circulos, nombres de conjunto y centro de cada region). La
     * region se identifica por los indices de sus conjuntos, en el orden del diagrama ("0,2" = A y C sin B).
     */
    var VENN_LAYOUTS = {
        2: {
            width: 320,
            height: 212,
            circles: [{cx: 118, cy: 112, r: 74}, {cx: 202, cy: 112, r: 74}],
            names: [{x: 90, y: 28}, {x: 230, y: 28}],
            regions: {'0': {x: 84, y: 116}, '1': {x: 236, y: 116}, '0,1': {x: 160, y: 116}}
        },
        3: {
            width: 320,
            height: 262,
            circles: [{cx: 124, cy: 96, r: 66}, {cx: 196, cy: 96, r: 66}, {cx: 160, cy: 158, r: 66}],
            names: [{x: 78, y: 26}, {x: 242, y: 26}, {x: 160, y: 254}],
            regions: {
                '0': {x: 96, y: 80}, '1': {x: 224, y: 80}, '2': {x: 160, y: 200},
                '0,1': {x: 160, y: 62}, '0,2': {x: 128, y: 136}, '1,2': {x: 192, y: 136},
                '0,1,2': {x: 160, y: 114}
            }
        }
    };

    /**
     * @param {jQuery} container
     * @param {String} templateName
     * @param {Object} context
     * @return {Promise}
     */
    function render(container, templateName, context) {
        // Diseno INCConnection Plus (attempt.php marca el contenedor con data-plus): plantillas plus_*.
        if (container.attr('data-plus') === '1') {
            templateName = templateName.replace('mod_saberpro/', 'mod_saberpro/plus_');
        }
        return Templates.render(templateName, context).then(function(html, js) {
            Templates.replaceNodeContents(container, html, js);
            return null;
        }).catch(Notification.exception);
    }

    /**
     * Enlaces y textos que attempt.php deja en el contenedor (data-*), para que las plantillas tengan "volver" y
     * "hacer otro simulacro" sin armar URLs en JS, y para las pocas cadenas que se necesitan al armar tablas.
     *
     * @param {jQuery} container
     * @return {Object}
     */
    function urls(container) {
        return {
            view: container.attr('data-viewurl') || '',
            attempt: container.attr('data-attempturl') || '',
            course: container.attr('data-courseurl') || '',
            total: parseInt(container.attr('data-total'), 10) || 0,
            strings: {value: container.attr('data-strvalue') || ''}
        };
    }

    /**
     * @param {Number} cmid
     * @param {String} mode Modo de la ruta (vacio = reto de una actividad clasica).
     * @param {String} comp Competencia (practicas).
     * @return {Promise}
     */
    function callRequestAttempt(cmid, mode, comp) {
        return Ajax.call([{
            methodname: 'mod_saberpro_request_attempt',
            args: {cmid: cmid, mode: mode || '', competencytag: comp || ''}
        }])[0];
    }

    /**
     * @param {Number} attemptid
     * @return {Promise}
     */
    function callStartSection(attemptid) {
        return Ajax.call([{
            methodname: 'mod_saberpro_start_section',
            args: {attemptid: attemptid}
        }])[0];
    }

    /**
     * @param {Number} attemptid
     * @param {Number} sectionid
     * @return {Promise}
     */
    function callFinishSection(attemptid, sectionid) {
        return Ajax.call([{
            methodname: 'mod_saberpro_finish_section',
            args: {attemptid: attemptid, sectionid: sectionid}
        }])[0];
    }

    /** @var {Object} Modo y competencia con que se abrio la pantalla (para reintentar). */
    var requested = {mode: '', comp: ''};

    /** @var {Number} Desfase (segundos) entre el reloj del servidor y el del navegador. */
    var clockOffset = 0;

    /** @var {Number|null} Intervalo del cronometro del modulo. */
    var timerHandle = null;

    /**
     * @return {Number} Hora del servidor estimada, en segundos.
     */
    function serverNow() {
        return Math.floor(Date.now() / 1000) + clockOffset;
    }

    /**
     * @param {Number} servertime Hora del servidor que llego en una respuesta.
     */
    function syncClock(servertime) {
        if (servertime) {
            clockOffset = servertime - Math.floor(Date.now() / 1000);
        }
    }

    /**
     * @param {Number} secs
     * @return {String} mm:ss o h:mm:ss
     */
    function formatClock(secs) {
        secs = Math.max(0, Math.floor(secs));
        var h = Math.floor(secs / 3600);
        var m = Math.floor((secs % 3600) / 60);
        var s = secs % 60;
        var pad = function(n) {
            return (n < 10 ? '0' : '') + n;
        };
        return (h > 0 ? h + ':' + pad(m) : pad(m)) + ':' + pad(s);
    }

    /**
     * Cronometro del modulo abierto: se calcula siempre contra la hora limite del servidor (nunca restando segundos:
     * una pestana en segundo plano frena los temporizadores). En cero cierra el modulo y vuelve a pedir el estado.
     *
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     * @param {Object} section Modulo activo.
     */
    function startTimer(container, cmid, attemptid, section) {
        stopTimer();
        if (!section || !section.timedue) {
            return;
        }
        var closing = false;
        var tick = function() {
            var left = section.timedue - serverNow();
            var el = container.find('[data-region="timer"]');
            el.text(formatClock(left));
            el.closest('.sp-timer').toggleClass('is-low', left <= 300).toggleClass('is-critical', left <= 60);
            if (left <= 0 && !closing) {
                closing = true;
                stopTimer();
                finishSection(container, cmid, attemptid, section.id);
            }
        };
        tick();
        timerHandle = window.setInterval(tick, 1000);
    }

    /**
     * Detiene el cronometro.
     */
    function stopTimer() {
        if (timerHandle) {
            window.clearInterval(timerHandle);
            timerHandle = null;
        }
    }

    /**
     * Cierra el modulo (boton o tiempo) y vuelve a pedir el estado: pausa entre modulos o revision final.
     *
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     * @param {Number} sectionid
     */
    function finishSection(container, cmid, attemptid, sectionid) {
        stopTimer();
        flushSaves(20000).then(function() {
            return callFinishSection(attemptid, sectionid);
        }).then(function() {
            saves = {};
            persistSaves();
            window.scrollTo(0, 0);
            poll(container, cmid, attemptid);
            return null;
        }).catch(function(error) {
            if (error && error.pendingsaves) {
                // Sin conexion: no se cierra el modulo con respuestas que no han llegado al servidor. Se avisa y se
                // vuelve a intentar solo (el servidor da 90 s de gracia despues de la hora limite).
                container.find('[data-action="finish-section"]').prop('disabled', false);
                Notification.alert('', (container.attr('data-strpendingfinish') || '').replace('{n}', error.pendingsaves));
                window.setTimeout(function() {
                    finishSection(container, cmid, attemptid, sectionid);
                }, 10000);
                return;
            }
            Notification.exception(error);
        });
    }

    /**
     * @var {Object} Guardados del examen: itemid => {pending (letra por enviar o null), busy (bool), tries, timer}.
     * Una respuesta que no se pudo enviar (sin red, tiempo de espera) NO se pierde: queda en la cola, en localStorage
     * (sobrevive a recargar la pagina) y se reintenta con espera creciente y al volver la conexion. Mientras haya
     * pendientes, la pregunta se marca "sin guardar" y se muestra el aviso de conexion.
     */
    var saves = {};

    /** @var {Number} Intento del examen abierto (para la copia en localStorage). */
    var saveAttemptId = 0;

    /** @var {jQuery|null} Contenedor del examen abierto. */
    var saveContainer = null;

    /** @var {Number} Milisegundos de espera de cada guardado antes de darlo por fallido. */
    var SAVE_TIMEOUT_MS = 15000;

    /**
     * @param {Promise} promise
     * @param {Number} ms
     * @return {Promise} La misma promesa, o un rechazo {timeout: true} si tarda mas de ms.
     */
    function withTimeout(promise, ms) {
        return new Promise(function(resolve, reject) {
            var timer = window.setTimeout(function() {
                reject({timeout: true, message: 'timeout'});
            }, ms);
            $.when(promise).then(function(value) {
                window.clearTimeout(timer);
                resolve(value);
                return null;
            }, function(error) {
                window.clearTimeout(timer);
                reject(error);
            });
        });
    }

    /**
     * @param {Object} error Rechazo de core/ajax o de withTimeout.
     * @return {Boolean} Si fue la red (se reintenta) y no una respuesta del servidor (modulo cerrado, sin permiso...).
     */
    function isNetworkError(error) {
        return !error || !!error.timeout || !error.errorcode;
    }

    /**
     * @return {String} Clave de la copia local de los pendientes de este intento.
     */
    function storeKey() {
        return 'saberpro-pendientes-' + saveAttemptId;
    }

    /**
     * Guarda en localStorage las respuestas que aun no llegan al servidor (si el navegador lo permite).
     */
    function persistSaves() {
        if (!saveAttemptId) {
            return;
        }
        var out = {};
        Object.keys(saves).forEach(function(id) {
            var st = saves[id];
            if (st.pending !== null || st.inflight) {
                out[id] = st.pending !== null ? st.pending : st.inflight;
            }
        });
        try {
            if (Object.keys(out).length) {
                window.localStorage.setItem(storeKey(), JSON.stringify(out));
            } else {
                window.localStorage.removeItem(storeKey());
            }
        } catch (e) {
            // Modo privado o almacenamiento lleno: la cola en memoria sigue funcionando.
        }
    }

    /**
     * @return {Number} Respuestas del examen que todavia no estan guardadas en el servidor.
     */
    function pendingSaves() {
        return Object.keys(saves).filter(function(id) {
            return saves[id].pending !== null || saves[id].busy;
        }).length;
    }

    /**
     * Aviso fijo de conexion y marca "sin guardar" en cada pregunta pendiente.
     *
     * @param {jQuery} container
     */
    function paintSaveState(container) {
        var offline = false;
        Object.keys(saves).forEach(function(id) {
            var st = saves[id];
            var unsaved = st.pending !== null || (st.busy && st.tries > 0);
            container.find('#saberpro-q-' + id).toggleClass('is-unsaved', unsaved)
                .attr('data-unsaved', container.attr('data-strunsaved') || '');
            container.find('.sp-chip-nav[href="#saberpro-q-' + id + '"]').toggleClass('is-unsaved', unsaved);
            offline = offline || st.tries > 0;
        });
        var banner = $('#saberpro-netbanner');
        if (offline && !banner.length) {
            banner = $('<div id="saberpro-netbanner" class="spp-netbanner sp-netbanner" role="status" aria-live="polite"></div>')
                .text(container.attr('data-stroffline') || '');
            $('body').append(banner);
        }
        banner.prop('hidden', !offline);
    }

    /**
     * Envia la ultima eleccion pendiente de una pregunta; si falla por la red, la deja en la cola y reintenta.
     *
     * @param {jQuery} container
     * @param {Number} itemid
     */
    function pumpSave(container, itemid) {
        var st = saves[itemid];
        if (!st || st.busy || st.pending === null) {
            return;
        }
        window.clearTimeout(st.timer);
        var value = st.pending;
        st.pending = null;
        st.busy = true;
        st.inflight = value;
        withTimeout(callSubmitAnswer(itemid, value), SAVE_TIMEOUT_MS).then(function(result) {
            syncClock(result.servertime);
            st.busy = false;
            st.inflight = null;
            st.tries = 0;
            container.find('.sp-chip-nav[href="#saberpro-q-' + itemid + '"]').addClass('is-answered');
            container.find('[data-seg="' + itemid + '"]').addClass('is-answered');
            container.find('#saberpro-q-' + itemid).addClass('is-saved');
            updateAnsweredCount(container);
            persistSaves();
            paintSaveState(container);
            if (st.pending !== null) {
                pumpSave(container, itemid);
            }
            return null;
        }).catch(function(error) {
            st.busy = false;
            st.inflight = null;
            if (!isNetworkError(error)) {
                // El servidor la rechazo (modulo cerrado, tiempo vencido): no tiene sentido reintentar.
                st.pending = null;
                st.tries = 0;
                persistSaves();
                paintSaveState(container);
                Notification.exception(error);
                return;
            }
            if (st.pending === null) {
                st.pending = value;
            }
            st.tries++;
            persistSaves();
            paintSaveState(container);
            st.timer = window.setTimeout(function() {
                pumpSave(container, itemid);
            }, Math.min(30000, 1000 * Math.pow(2, st.tries - 1)));
        });
    }

    /**
     * Examen: guarda (o cambia) la opcion marcada. Siempre se envia la ultima eleccion de cada pregunta.
     *
     * @param {jQuery} container
     * @param {Number} itemid
     * @param {String} value Letra que ve el estudiante.
     */
    function saveExamAnswer(container, itemid, value) {
        var st = saves[itemid] || (saves[itemid] = {pending: null, busy: false, inflight: null, tries: 0, timer: null});
        st.pending = value;
        persistSaves();
        pumpSave(container, itemid);
    }

    /**
     * Reintenta ya todos los pendientes (al volver la conexion).
     */
    function retryAllSaves() {
        if (!saveContainer) {
            return;
        }
        Object.keys(saves).forEach(function(id) {
            var st = saves[id];
            if (st.pending !== null && !st.busy) {
                st.tries = Math.max(0, st.tries - 1);
                pumpSave(saveContainer, parseInt(id, 10));
            }
        });
    }

    /**
     * Abre la cola de un examen: recupera de localStorage lo que no alcanzo a enviarse (recarga, cierre del navegador)
     * y lo reenvia. Solo para respuestas de preguntas que siguen en pantalla (modulo abierto).
     *
     * @param {jQuery} container
     * @param {Number} attemptid
     */
    function openSaveQueue(container, attemptid) {
        saveContainer = container;
        if (saveAttemptId !== attemptid) {
            saves = {};
            saveAttemptId = attemptid;
        }
        var stored = {};
        try {
            stored = JSON.parse(window.localStorage.getItem(storeKey()) || '{}') || {};
        } catch (e) {
            stored = {};
        }
        Object.keys(stored).forEach(function(id) {
            var input = container.find('input[name="option-' + id + '"][value="' + stored[id] + '"]');
            if (input.length && !saves[id]) {
                input.prop('checked', true);
                saveExamAnswer(container, parseInt(id, 10), stored[id]);
            }
        });
        paintSaveState(container);
    }

    /**
     * @param {Number} maxms Cuanto esperar como maximo.
     * @return {Promise} Se resuelve cuando no queda ningun guardado pendiente; se rechaza si pasado maxms siguen
     *     quedando (sin conexion).
     */
    function flushSaves(maxms) {
        return new Promise(function(resolve, reject) {
            var start = Date.now();
            retryAllSaves();
            var check = function() {
                if (pendingSaves() === 0) {
                    resolve();
                } else if (Date.now() - start > (maxms || 20000)) {
                    reject({pendingsaves: pendingSaves()});
                } else {
                    window.setTimeout(check, 300);
                }
            };
            check();
        });
    }

    /**
     * Examen: cuenta en pantalla las preguntas con opcion marcada.
     *
     * @param {jQuery} container
     */
    function updateAnsweredCount(container) {
        var total = container.find('.saberpro-question').length;
        var answered = container.find('.saberpro-question.is-saved').length;
        var pct = total ? Math.round(100 * answered / total) : 0;
        container.find('[data-region="answered"]').text(answered);
        container.find('[data-region="answered-fill"]').css('width', pct + '%');
        // Diseno Plus: anillo del porcentaje (arriba y en el dock del celular).
        container.find('[data-region="answered-pct"]').text(pct + '%');
        container.find('[data-region="answered-ring"]').each(function() {
            this.style.setProperty('--p', pct);
        });
    }

    /** @var {Boolean} Si ya se escucha el scroll para marcar la pregunta en pantalla. */
    var hereBound = false;

    /** @var {jQuery|null} Contenedor del intento que vigila trackHere. */
    var hereContainer = null;

    /**
     * Diseno Plus: marca la pregunta que el estudiante tiene en pantalla (la ultima cuyo borde superior ya paso bajo la
     * barra fija): su numero en dorado en la barra, en la pista y en el dock del celular, y "Pregunta N" en el texto.
     *
     * @param {jQuery} container
     */
    function trackHere(container) {
        hereContainer = container;
        if (!container.find('[data-region="current"]').length) {
            return;
        }
        var pending = false;
        var update = function() {
            pending = false;
            var root = hereContainer;
            var cards = root ? root.find('.saberpro-question') : $();
            if (!cards.length) {
                return;
            }
            var head = root.find('.spp-examhead').get(0);
            var top = 0;
            if (head && window.getComputedStyle(head).position === 'sticky') {
                top = head.getBoundingClientRect().bottom;
            } else {
                top = parseInt(window.getComputedStyle(document.body).getPropertyValue('--spp-top'), 10) || 0;
            }
            var limit = top + Math.min(160, window.innerHeight * 0.25);
            var here = cards.get(0);
            cards.each(function() {
                if (this.getBoundingClientRect().top <= limit) {
                    here = this;
                }
            });
            var itemid = here.getAttribute('data-itemid');
            var chips = root.find('.sp-chip-nav');
            chips.removeClass('is-here');
            var mine = chips.filter('[href="#saberpro-q-' + itemid + '"]').addClass('is-here');
            root.find('.spp-seg').removeClass('is-here');
            root.find('[data-seg="' + itemid + '"]').addClass('is-here');
            root.find('[data-region="current"]').text(mine.first().text() || '1');
        };
        update();
        if (!hereBound) {
            hereBound = true;
            var schedule = function() {
                if (!pending) {
                    pending = true;
                    window.requestAnimationFrame(update);
                }
            };
            window.addEventListener('scroll', schedule, {passive: true});
            window.addEventListener('resize', schedule);
        }
    }

    /**
     * @param {Number} attemptid
     * @return {Promise}
     */
    function callGetStatus(attemptid) {
        return Ajax.call([{
            methodname: 'mod_saberpro_get_attempt_status',
            args: {attemptid: attemptid}
        }])[0];
    }

    /**
     * @param {Number} itemid
     * @param {String} chosenoption
     * @return {Promise}
     */
    function callSubmitAnswer(itemid, chosenoption) {
        return Ajax.call([{
            methodname: 'mod_saberpro_submit_answer',
            args: {itemid: itemid, chosenoption: chosenoption}
        }])[0];
    }

    /**
     * @param {Number} itemid
     * @return {Promise}
     */
    function callSkipItem(itemid) {
        return Ajax.call([{
            methodname: 'mod_saberpro_skip_item',
            args: {itemid: itemid}
        }])[0];
    }

    /**
     * El encabezado del tema (Snap/Boost) queda fijo arriba: la barra de
     * progreso del examen debe pegarse justo debajo, no detras, y el
     * estimulo fijo de cada bloque debe quedar debajo de esa barra.
     *
     * @param {jQuery} container
     */
    function updateStickyOffset(container) {
        var bottom = 0;
        $('#mr-nav, .navbar.fixed-top, #snap-header, .inc-header').each(function() {
            var style = window.getComputedStyle(this);
            if (style.position === 'fixed' || style.position === 'sticky') {
                var rect = this.getBoundingClientRect();
                if (rect.top <= 0 && rect.bottom > bottom) {
                    bottom = rect.bottom;
                }
            }
        });
        container.css('--sp-sticky-top', Math.round(bottom + 12) + 'px');

        // Solo cuenta si de verdad queda fija (en celular no lo esta, ver styles.css).
        var header = container.find('.sp-examheader').get(0);
        var sticky = header && window.getComputedStyle(header).position === 'sticky';
        container.css('--sp-examheader-h', (sticky ? Math.round(header.getBoundingClientRect().height) : 0) + 'px');
    }

    /**
     * @param {String} html
     * @return {String} El texto plano de un HTML (para etiquetas aria).
     */
    function plainText(html) {
        var div = document.createElement('div');
        div.innerHTML = html || '';
        return (div.textContent || '').replace(/\s+/g, ' ').trim();
    }

    /**
     * @param {String} text Nombre de un conjunto del diagrama de Venn.
     * @param {Number} max Largo maximo de cada linea.
     * @return {Array} Una o dos lineas (la segunda se corta con puntos suspensivos si no alcanza).
     */
    function splitName(text, max) {
        if (text.length <= max) {
            return [text];
        }
        var words = text.split(/\s+/);
        var first = '';
        while (words.length && (first + ' ' + words[0]).trim().length <= max) {
            first = (first + ' ' + words.shift()).trim();
        }
        if (first === '') {
            first = words.shift();
        }
        var second = words.join(' ');
        if (second.length > max) {
            second = second.slice(0, max - 1).trim() + '…';
        }
        return second ? [first, second] : [first];
    }

    /**
     * Modelo del diagrama de Venn: circulos, nombres de conjunto y valor de cada region con su posicion. Lanza
     * si la disposicion no soporta el diagrama (mas de 3 conjuntos, region que nombra un conjunto inexistente).
     *
     * @param {Object} venn estimulo.venn
     * @return {Object} {svg, table}
     */
    function vennModel(venn, strings) {
        var layout = VENN_LAYOUTS[venn.conjuntos.length];
        if (!layout || venn.regiones.length === 0) {
            throw new Error('saberpro: diagrama de Venn no soportado.');
        }

        var index = new Map();
        venn.conjuntos.forEach(function(name, i) {
            index.set(name, i);
        });

        var labels = [];
        var rows = [];
        venn.regiones.forEach(function(region) {
            var members = region.conjuntos.map(function(name) {
                if (!index.has(name)) {
                    throw new Error('saberpro: region de Venn con un conjunto desconocido.');
                }
                return index.get(name);
            }).sort();
            var position = layout.regions[members.join(',')];
            if (!position) {
                throw new Error('saberpro: region de Venn sin posicion.');
            }
            labels.push({x: position.x, y: position.y, text: region.valor});
            rows.push({
                label: members.map(function(i) {
                    return venn.conjuntos[i];
                }).join(' ∩ '),
                cells: [region.valor]
            });
        });

        return {
            svg: {
                width: layout.width,
                height: layout.height,
                circles: layout.circles.map(function(c, i) {
                    return {cx: c.cx, cy: c.cy, r: c.r, color: Charts.PALETTE[i]};
                }),
                names: venn.conjuntos.map(function(name, i) {
                    var pos = layout.names[i];
                    // Un nombre largo va en dos lineas: los de arriba crecen hacia arriba y el de abajo hacia abajo,
                    // para no pisar los circulos ni el nombre vecino.
                    var lines = splitName(plainText(name), 20);
                    var first = lines.length === 1 ? pos.y : (pos.y > layout.height / 2 ? pos.y - 6 : pos.y - 13);
                    return {
                        x: pos.x,
                        lines: lines.map(function(text, k) {
                            return {x: pos.x, y: first + 13 * k, text: text};
                        })
                    };
                }),
                labels: labels
            },
            table: {corner: '', columns: [strings.value], rows: rows}
        };
    }

    /**
     * Prepara el estimulo de un bloque para la plantilla: agrega las banderas de familia y lo que necesita cada
     * una (id del canvas, alto, tabla de datos, modelo del Venn). Devuelve null si el estimulo no trae datos
     * suficientes para mostrarse: es un bloque roto y va al plan B.
     *
     * @param {Object} block Bloque de get_attempt_status.
     * @param {Number} key Identificador estable para el id del canvas.
     * @param {Object} strings
     * @return {Object|null}
     */
    function stimulusContext(block, key, strings) {
        var e = block.estimulo;
        var recurso = block.recurso;
        var aria = plainText((e.titulo ? e.titulo + '. ' : '') + e.contenido) || block.recursolabel;

        e.istext = block.familia === 'texto' && plainText(e.contenido) !== '';
        e.istable = recurso === 'tabla' && e.tabla.columnas.length > 0 && e.tabla.filas.length > 0;
        e.ischart = Charts.isChartResource(recurso) && Charts.hasChartData(recurso, e);
        e.istimeline = recurso === 'linea_de_tiempo' && e.eventos.length > 0;
        e.iscode = recurso === 'fragmento_codigo' && e.codigo.codigo !== '';
        e.isvenn = false;
        e.chartaria = aria;

        if (e.ischart) {
            e.chartid = 'saberpro-chart-' + key;
            e.chartheight = Charts.chartHeight(recurso, e);
            e.charttable = Charts.dataTable(recurso, e, strings);
        }

        if (recurso === 'diagrama_venn') {
            try {
                var model = vennModel(e.venn, strings);
                e.isvenn = true;
                e.vennsvg = model.svg;
                e.charttable = model.table;
            } catch (error) {
                return null;
            }
        }

        var drawable = e.istext || e.istable || e.ischart || e.istimeline || e.iscode || e.isvenn;
        return drawable ? e : null;
    }

    /**
     * Modelo de vista de un bloque. Devuelve null si el bloque tiene estimulo pero no se puede mostrar (plan B).
     *
     * @param {Object} block Bloque de get_attempt_status.
     * @param {Array} items Preguntas visibles (sin las omitidas), ya preparadas.
     * @param {Object} strings
     * @return {Object|null}
     */
    function blockContext(block, items, strings) {
        var kind = {texto: 'text', tabla: 'table', grafico: 'chart', otros: 'other'}[block.familia] || 'none';
        var estimulo = null;

        if (block.estimulo.tiene) {
            estimulo = stimulusContext(block, block.id || ('v' + items[0].id), strings);
            if (estimulo === null) {
                return null;
            }
        }

        // En un grupo, cada pregunta lleva "Ver el texto" (pantallas de una columna: el estimulo queda arriba).
        if (estimulo !== null && items.length > 1) {
            items.forEach(function(item) {
                item.stimulusref = 'saberpro-b-' + block.orden;
                item.seetext = kind === 'text';
                item.seetable = kind === 'table';
                item.seechart = kind === 'chart';
                item.seeother = kind !== 'text' && kind !== 'table' && kind !== 'chart';
            });
        }

        return {
            id: block.id,
            orden: block.orden,
            recurso: block.recurso,
            first: block.firstnumber,
            last: block.lastnumber,
            isgroup: items.length > 1,
            hasstimulus: estimulo !== null,
            kind: kind,
            kindtext: kind === 'text',
            kindtable: kind === 'table',
            kindchart: kind === 'chart',
            kindother: kind === 'other',
            firstitemid: items[0].id,
            estimulo: estimulo,
            items: items
        };
    }

    /**
     * Prepara la respuesta de get_attempt_status para las plantillas: numera las preguntas visibles (el numero lo
     * calcula el servidor), oculta las omitidas, marca la primera pendiente, convierte el objeto opciones
     * {A,B,C,D} en listas (Mustache no itera sobre propiedades de un objeto), arma las opciones en modo revision
     * de las ya respondidas, y agrupa por bloque tanto las tarjetas como los chips de navegacion. Los bloques
     * cuyo estimulo no se puede mostrar quedan aparte en 'broken' para el plan B.
     *
     * @param {Object} status
     * @param {Object} links Resultado de urls().
     * @return {Object}
     */
    function buildQuestionsContext(status, links) {
        var anyskipped = false;
        var visibleItems = [];
        // Examen con un modulo abierto: sin resultados, la respuesta se puede cambiar y se guarda sola.
        var examopen = !!status.isexam && status.status === 'ready';
        status.blocks.forEach(function(block) {
            block.items.forEach(function(item) {
                if (item.skipped) {
                    anyskipped = true;
                } else {
                    visibleItems.push(item);
                }
            });
        });

        var total = visibleItems.length;
        var answeredcount = visibleItems.filter(function(item) {
            return examopen ? item.saved : item.answered;
        }).length;
        var correctcount = visibleItems.filter(function(item) {
            return item.answered && item.iscorrect;
        }).length;
        var firstpending = visibleItems.filter(function(item) {
            return examopen ? !item.saved : !item.answered;
        })[0];

        var blocks = [];
        var broken = [];
        var navgroups = [];
        var navitems = [];

        status.blocks.forEach(function(block) {
            var items = block.items.filter(function(item) {
                return !item.skipped;
            });
            if (items.length === 0) {
                return;
            }

            items.forEach(function(item) {
                item.total = total;
                item.iscurrent = !!firstpending && item.id === firstpending.id;
                item.examopen = examopen;

                item.opciones_list = OPTION_KEYS.map(function(key) {
                    return {
                        key: key,
                        value: item.opciones[key],
                        radioname: 'option-' + item.id,
                        radioid: 'option-' + item.id + '-' + key,
                        ischecked: examopen && key === item.chosenoption
                    };
                });

                if (item.answered) {
                    item.reviewoptions = OPTION_KEYS.map(function(key) {
                        var iscorrectanswer = key === item.respuestacorrecta;
                        var ischosen = key === item.chosenoption;
                        return {
                            key: key,
                            value: item.opciones[key],
                            iscorrectanswer: iscorrectanswer,
                            iswronganswer: ischosen && !iscorrectanswer,
                            ischosen: ischosen,
                            ismuted: !iscorrectanswer && !ischosen
                        };
                    });
                }
            });

            var context = blockContext(block, items, links.strings);
            if (context === null) {
                broken.push(block);
                return;
            }
            blocks.push(context);

            var chips = items.map(function(item) {
                return {
                    id: item.id,
                    number: item.number,
                    isanswered: examopen && item.saved,
                    iscorrect: item.answered && item.iscorrect,
                    isincorrect: item.answered && !item.iscorrect
                };
            });
            navgroups.push({isgroup: items.length > 1, first: block.firstnumber, last: block.lastnumber, chips: chips});
            navitems = navitems.concat(chips);
        });

        var completed = status.status === 'completed';
        var section = null;
        (status.sections || []).forEach(function(s) {
            if (s.id === status.activesectionid) {
                section = s;
            }
        });

        return {
            blocks: blocks,
            broken: broken,
            navgroups: navgroups,
            navitems: navitems,
            total: total,
            answeredcount: answeredcount,
            correctcount: correctcount,
            progresspct: total > 0 ? Math.round(100 * answeredcount / total) : 0,
            allanswered: completed,
            anyskipped: anyskipped,
            isexam: !!status.isexam,
            examopen: examopen,
            practiceopen: !examopen && !completed,
            section: section,
            hastimer: !!(section && section.timedue),
            timertext: section && section.timedue ? formatClock(section.remaining) : '',
            modelabel: status.modelabel,
            competencylabel: status.competencylabel,
            summary: completed ? buildAttemptSummary(visibleItems) : null,
            // Diagnostico, real y final no se repiten desde aqui: la ruta los ofrece en el tablero.
            newattempturl: status.isexam ? '' : links.attempt,
            viewurl: links.view
        };
    }

    /**
     * Resumen final que se muestra al terminar el intento - cuantas acerto
     * en total y el desglose por evidencia DE ESTE intento especifico (no el
     * saberpro_skill_profile acumulado de todos los intentos, que es lo que
     * ve el docente en report.php - aqui interesa solo "como me fue hoy").
     *
     * @param {Array} items Items ya filtrados (sin skipped), todos respondidos.
     * @return {Object}
     */
    function buildAttemptSummary(items) {
        var total = items.length;
        var correct = items.filter(function(item) {
            return item.iscorrect;
        }).length;
        var percentage = total > 0 ? Math.round(100 * correct / total) : 0;

        var byEvidenceOrder = [];
        var byEvidence = {};
        items.forEach(function(item) {
            var key = item.evidenciaid;
            if (!byEvidence[key]) {
                byEvidence[key] = {
                    label: item.evidencialabel || ('#' + item.evidenciaid),
                    correct: 0,
                    total: 0
                };
                byEvidenceOrder.push(key);
            }
            byEvidence[key].total++;
            if (item.iscorrect) {
                byEvidence[key].correct++;
            }
        });

        var evidences = byEvidenceOrder.map(function(key) {
            var e = byEvidence[key];
            return {
                label: e.label,
                fraction: e.correct + '/' + e.total,
                percentage: Math.round(100 * e.correct / e.total)
            };
        }).sort(function(a, b) {
            return b.percentage - a.percentage;
        });

        var weak = evidences.filter(function(e) {
            return e.percentage < 50;
        }).reverse();
        var strong = evidences.filter(function(e) {
            return e.percentage >= 50;
        });

        // Por competencia (examenes con varias competencias).
        var byComp = {};
        var compOrder = [];
        items.forEach(function(item) {
            var key = item.competencylabel || '';
            if (!byComp[key]) {
                byComp[key] = {label: key, correct: 0, total: 0, unanswered: 0};
                compOrder.push(key);
            }
            byComp[key].total++;
            if (item.iscorrect) {
                byComp[key].correct++;
            }
            if (item.unanswered) {
                byComp[key].unanswered++;
            }
        });
        var competencies = compOrder.map(function(key) {
            var c = byComp[key];
            var pct = Math.round(100 * c.correct / c.total);
            return {
                label: c.label,
                percentage: pct,
                fraction: c.correct + '/' + c.total,
                unanswered: c.unanswered,
                hasunanswered: c.unanswered > 0,
                band: pct < 50 ? 'support' : (pct < 75 ? 'progress' : 'mastery')
            };
        });

        return {
            competencies: competencies,
            hascompetencies: competencies.length > 1,
            percentage: percentage,
            correct: correct,
            incorrect: total - correct,
            total: total,
            evidencecount: evidences.length,
            isexcellent: percentage >= 80,
            isgood: percentage >= 50 && percentage < 80,
            isweak: percentage < 50,
            evidences: evidences,
            weak: weak,
            strong: strong,
            hasweak: weak.length > 0,
            hasstrong: strong.length > 0,
            chartheight: Math.max(140, evidences.length * 52 + 40)
        };
    }

    /**
     * "Plan B": oculta de inmediato el bloque cuyo estimulo no se pudo dibujar y avisa al servidor
     * (mod_saberpro_skip_item, con cualquier pregunta del bloque) para que omita TODAS sus preguntas sin
     * responder - sin esto el intento nunca llegaria a 'completed' (submit_answer.php cuenta items con
     * timeanswered NULL). Al terminar, vuelve a pedir el estado y re-renderiza.
     *
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     * @param {Number} itemid Id de cualquier pregunta del bloque.
     */
    function skipBrokenBlock(container, cmid, attemptid, itemid) {
        container.find('.sp-block[data-firstitem="' + itemid + '"]').remove();

        callSkipItem(itemid).then(function() {
            return callGetStatus(attemptid);
        }).then(function(status) {
            return renderQuestions(container, cmid, attemptid, status);
        }).catch(Notification.exception);
    }

    /**
     * Destruye los graficos del render anterior (el DOM que los tenia ya no existe).
     */
    function destroyCharts() {
        stimulusCharts.forEach(function(chart) {
            try {
                chart.destroy();
            } catch (e) {
                // Un canvas que ya no esta en el DOM no debe impedir volver a pintar.
            }
        });
        stimulusCharts = [];
    }

    /**
     * Dibuja el grafico de cada bloque con estimulo ischart, DESPUES de que su <canvas> ya existe en el DOM. Cualquier
     * fallo - el modulo core/chartjs no carga, Chart.js lanza al construir, o los datos no pasan la validacion de
     * Charts.stimulusConfig() - dispara el plan B (skipBrokenBlock) en vez de dejar un error visible al
     * estudiante. Se dibujan todos en una sola pasada y, si alguno falla, se omite el primero: al volver a
     * renderizar se detecta el siguiente, asi nunca hay varios re-renders compitiendo.
     *
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     * @param {Array} blocks
     */
    function renderCharts(container, cmid, attemptid, blocks) {
        var chartBlocks = blocks.filter(function(block) {
            return block.estimulo && block.estimulo.ischart;
        });
        if (chartBlocks.length === 0) {
            return;
        }

        try {
            require(['core/chartjs'], function(Chart) {
                var failed = null;
                chartBlocks.forEach(function(block) {
                    var canvas = container.find('#' + block.estimulo.chartid).get(0);
                    if (!canvas) {
                        return;
                    }
                    try {
                        stimulusCharts.push(new Chart(canvas, Charts.stimulusConfig(block.recurso, block.estimulo)));
                    } catch (renderError) {
                        failed = failed || block;
                    }
                });
                if (failed) {
                    skipBrokenBlock(container, cmid, attemptid, failed.firstitemid);
                }
            }, function() {
                // No se pudo cargar el modulo core/chartjs.
                skipBrokenBlock(container, cmid, attemptid, chartBlocks[0].firstitemid);
            });
        } catch (requireError) {
            skipBrokenBlock(container, cmid, attemptid, chartBlocks[0].firstitemid);
        }
    }

    /**
     * Grafico del resumen final. Es una mejora visual sobre las listas "para
     * reforzar"/"fortalezas" (que ya contienen los mismos datos), asi que si
     * Chart.js falla simplemente no se dibuja - no hay plan B que aplicar.
     *
     * @param {jQuery} container
     * @param {Object} summary
     */
    function renderSummaryChart(container, summary) {
        var canvas = container.find('#saberpro-summary-chart');
        if (canvas.length === 0 || summary.evidences.length === 0) {
            return;
        }
        require(['core/chartjs'], function(Chart) {
            try {
                if (summaryChart) {
                    summaryChart.destroy();
                }
                summaryChart = Charts.performanceBars(Chart, canvas.get(0), summary.evidences);
            } catch (e) {
                canvas.closest('.sp-chart-wrap').remove();
            }
        });
    }

    /**
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     */
    function bindAnswerButtons(container, cmid, attemptid) {
        container.off('change', '.sp-option-input');
        container.on('change', '.sp-option-input', function() {
            var itemid = this.name.replace('option-', '');
            if ($(this).closest('.saberpro-question').attr('data-exam') === '1') {
                // Examen: se guarda solo, sin calificar.
                saveExamAnswer(container, parseInt(itemid, 10), this.value);
                return;
            }
            container.find('[data-action="submit-answer"][data-itemid="' + itemid + '"]').prop('disabled', false);
            container.find('[data-region="hint-' + itemid + '"]').css('visibility', 'hidden');
        });

        container.off('click', '[data-action="finish-section"]');
        container.on('click', '[data-action="finish-section"]', function() {
            var button = $(this);
            var pending = container.find('.saberpro-question').length - container.find('.saberpro-question.is-saved').length;
            var message = pending > 0 ? button.attr('data-confirm-pending').replace('{n}', pending) : button.attr('data-confirm');
            if (!window.confirm(message)) {
                return;
            }
            button.prop('disabled', true);
            finishSection(container, cmid, attemptid, parseInt(button.attr('data-sectionid'), 10));
        });

        // Dock del celular: al elegir un numero se cierra la hoja y se va a esa pregunta.
        container.off('click', '.spp-dock .sp-chip-nav');
        container.on('click', '.spp-dock .sp-chip-nav', function() {
            $(this).closest('details').prop('open', false);
        });

        container.off('click', '[data-action="submit-answer"]');
        container.on('click', '[data-action="submit-answer"]', function() {
            var button = $(this);
            var itemid = parseInt(button.attr('data-itemid'), 10);
            var selected = container.find('input[name="option-' + itemid + '"]:checked');

            if (selected.length === 0) {
                return;
            }

            button.prop('disabled', true);

            // La respuesta trae el resultado y la retroalimentacion: se repinta desde lo que ya esta en memoria. El
            // estado completo solo se pide al terminar (para el resumen). Un fallo de red se reintenta (es idempotente:
            // cuenta la primera respuesta).
            retrying(function() {
                return callSubmitAnswer(itemid, selected.val());
            }, 3).then(function(result) {
                syncClock(result.servertime);
                if (result.attemptcompleted || !lastStatus || !patchPracticeItem(lastStatus, itemid, result)) {
                    return callGetStatus(attemptid);
                }
                return lastStatus;
            }).then(function(status) {
                return renderQuestions(container, cmid, attemptid, status).then(function() {
                    focusNext(container);
                    return null;
                });
            }).catch(function(error) {
                button.prop('disabled', false);
                Notification.exception(error);
            });
        });
    }

    /**
     * Tras responder: lleva al estudiante a la siguiente pregunta pendiente,
     * o al resumen si ya termino.
     *
     * @param {jQuery} container
     */
    function focusNext(container) {
        var target = container.find('.sp-summary').get(0) || container.find('.sp-qcard.is-current').get(0);
        if (target && target.scrollIntoView) {
            target.scrollIntoView({behavior: scrollBehavior(), block: 'start'});
        }
    }

    /**
     * @return {String} 'smooth', salvo que el estudiante pidio menos movimiento en su sistema.
     */
    function scrollBehavior() {
        return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
    }

    /** @var {IntersectionObserver|null} Vigila la pregunta a la que devuelve el boton flotante. */
    var backObserver = null;

    /**
     * Grupos en pantallas de una columna (celular, tablet vertical): el estimulo queda arriba de todas las preguntas
     * del bloque y, para releerlo desde la cuarta pregunta, habia que subir varias tarjetas y luego buscar otra vez
     * la pregunta. "Ver el texto" lleva al estimulo y deja un boton flotante "Volver a la pregunta N"; el boton se
     * oculta al volver (con el boton o haciendo scroll hasta la pregunta).
     *
     * @param {jQuery} container
     */
    function bindStimulusJumps(container) {
        if (backObserver) {
            backObserver.disconnect();
            backObserver = null;
        }

        container.off('click', '[data-action="see-stimulus"]');
        container.on('click', '[data-action="see-stimulus"]', function() {
            var target = document.getElementById(this.getAttribute('data-target'));
            var card = document.getElementById('saberpro-q-' + this.getAttribute('data-itemid'));
            var back = container.find('[data-action="back-to-question"]');
            if (!target || !card) {
                return;
            }
            back.attr('data-itemid', this.getAttribute('data-itemid'));
            back.find('[data-region="backnumber"]').text(this.getAttribute('data-number'));
            back.prop('hidden', false);
            target.scrollIntoView({behavior: scrollBehavior(), block: 'start'});

            // El boton se oculta cuando la pregunta vuelve a verse despues de haber salido de la pantalla.
            if (backObserver) {
                backObserver.disconnect();
            }
            if ('IntersectionObserver' in window) {
                var left = false;
                backObserver = new IntersectionObserver(function(entries) {
                    entries.forEach(function(entry) {
                        if (!entry.isIntersecting) {
                            left = true;
                        } else if (left) {
                            back.prop('hidden', true);
                            backObserver.disconnect();
                        }
                    });
                }, {threshold: 0.3});
                backObserver.observe(card);
            }
        });

        container.off('click', '[data-action="back-to-question"]');
        container.on('click', '[data-action="back-to-question"]', function() {
            var back = $(this);
            var card = document.getElementById('saberpro-q-' + back.attr('data-itemid'));
            back.prop('hidden', true);
            if (backObserver) {
                backObserver.disconnect();
                backObserver = null;
            }
            if (card) {
                card.scrollIntoView({behavior: scrollBehavior(), block: 'start'});
                var focusable = card.querySelector('.sp-option-input, [data-action="submit-answer"]');
                if (focusable) {
                    focusable.focus({preventScroll: true});
                }
            }
        });
    }

    /**
     * Marca las tablas y el codigo que de verdad no caben en su columna (is-scrollable): la plantilla muestra
     * debajo el aviso "desliza para ver". Se recalcula al abrir la tabla de datos de un grafico, al terminar
     * MathJax (una formula en una celda cambia el ancho) y al cambiar el tamano de la ventana.
     *
     * @param {jQuery} container
     */
    function markScrollables(container) {
        container.find('.sp-data-table, .sp-code pre').each(function() {
            this.classList.toggle('is-scrollable', this.clientWidth > 0 && this.scrollWidth > this.clientWidth + 2);
        });
    }

    /** @var {Boolean} Si ya se engancharon los eventos de ventana de markScrollables(). */
    var scrollablesBound = false;

    /**
     * MathJax no parte una formula en varias lineas. Una formula apenas mas ancha que su columna (tipico en las
     * opciones en un celular) se achica hasta caber, hasta un 72% del tamano; si aun asi no cabe, se desplaza en
     * horizontal dentro de su renglon y lleva una sombra en el borde (sp-math-scroll) para que se note que sigue:
     * antes la parte que no cabia (un exponente, el ultimo termino) quedaba oculta sin ninguna pista.
     *
     * @param {jQuery} container
     */
    function fitFormulas(container) {
        container.find('.MathJax_Display, .MathJax:not(.MathJax_Display .MathJax)').each(function() {
            this.style.fontSize = '';
            this.classList.remove('sp-math-scroll');
            var available = this.clientWidth;
            var needed = this.scrollWidth;
            if (available > 0 && needed > available + 1) {
                this.style.fontSize = Math.round(Math.max(available / needed, 0.72) * 100) + '%';
                this.classList.toggle('sp-math-scroll', this.scrollWidth > this.clientWidth + 1);
            }
        });
    }

    /**
     * @param {jQuery} container
     */
    function bindScrollables(container) {
        markScrollables(container);
        fitFormulas(container);
        if (scrollablesBound) {
            return;
        }
        scrollablesBound = true;

        // Cada vez que MathJax termina de dibujar (la primera vez puede ser despues de este render: se carga desde
        // la red) se ajustan las formulas y se recalculan las tablas.
        var hookMathJax = function() {
            var mj = window.MathJax;
            if (!mj || !mj.Hub || !mj.Hub.Register || !mj.Hub.Register.MessageHook) {
                return false;
            }
            mj.Hub.Register.MessageHook('End Process', function() {
                fitFormulas(container);
                markScrollables(container);
            });
            return true;
        };
        if (!hookMathJax()) {
            var tries = 0;
            var poll = setInterval(function() {
                if (hookMathJax() || ++tries > 40) {
                    clearInterval(poll);
                }
            }, 250);
        }
        var timer = null;
        $(window).on('resize', function() {
            clearTimeout(timer);
            timer = setTimeout(function() {
                fitFormulas(container);
                markScrollables(container);
            }, 200);
        });
        // El evento toggle de <details> no burbujea: se escucha en la fase de captura.
        container.get(0).addEventListener('toggle', function() {
            markScrollables(container);
        }, true);
    }

    /**
     * Punto unico de render de la lista de bloques: arma el contexto,
     * pinta el template, reengancha los botones de respuesta, restaura las
     * opciones que el estudiante ya habia marcado en otras preguntas sin
     * enviar, dibuja los graficos pendientes y, si algun bloque no se puede
     * mostrar, aplica el plan B. Se usa desde el poll inicial, desde
     * "responder" y desde el plan B (skipBrokenBlock).
     *
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     * @param {Object} status
     * @return {Promise}
     */
    /** @var {Object|null} Ultimo estado del intento que se pinto (practica: se actualiza sin volver a pedirlo). */
    var lastStatus = null;

    /**
     * Practica: pasa el resultado de submit_answer a la pregunta del estado en memoria.
     *
     * @param {Object} status
     * @param {Number} itemid
     * @param {Object} result
     * @return {Boolean} Si encontro la pregunta.
     */
    function patchPracticeItem(status, itemid, result) {
        var found = false;
        (status.blocks || []).forEach(function(block) {
            block.items.forEach(function(item) {
                if (item.id === itemid) {
                    item.answered = true;
                    item.saved = true;
                    item.unanswered = false;
                    item.iscorrect = !!result.iscorrect;
                    item.chosenoption = result.chosenoption;
                    item.respuestacorrecta = result.correctoption;
                    item.retroalimentacion = result.retroalimentacion;
                    found = true;
                }
            });
        });
        return found;
    }

    /**
     * @param {Function} fn Devuelve la promesa de una llamada.
     * @param {Number} times Reintentos ante fallos de red (no ante errores del servidor).
     * @return {Promise}
     */
    function retrying(fn, times) {
        return withTimeout(fn(), SAVE_TIMEOUT_MS).catch(function(error) {
            if (times > 0 && isNetworkError(error)) {
                return new Promise(function(resolve) {
                    window.setTimeout(resolve, 1500);
                }).then(function() {
                    return retrying(fn, times - 1);
                });
            }
            throw error;
        });
    }

    function renderQuestions(container, cmid, attemptid, status) {
        lastStatus = status;
        var selections = {};
        container.find('.sp-option-input:checked').each(function() {
            selections[this.name] = this.value;
        });

        destroyCharts();
        stopTimer();
        var context = buildQuestionsContext(status, urls(container));
        return render(container, 'mod_saberpro/questions_list', context).then(function() {
            bindAnswerButtons(container, cmid, attemptid);
            if (!context.examopen) {
                // Practica: se restauran las opciones marcadas sin enviar (en el examen ya vienen del servidor).
                Object.keys(selections).forEach(function(name) {
                    var input = container.find('input[name="' + name + '"][value="' + selections[name] + '"]');
                    if (input.length) {
                        input.prop('checked', true).trigger('change');
                    }
                });
            } else {
                startTimer(container, cmid, attemptid, context.section);
                openSaveQueue(container, attemptid);
            }
            updateStickyOffset(container);
            trackHere(container);
            bindStimulusJumps(container);
            bindScrollables(container);
            renderCharts(container, cmid, attemptid, context.blocks);
            if (context.summary) {
                renderSummaryChart(container, context.summary);
            }
            if (context.broken.length > 0) {
                // Un bloque con estimulo que no se puede mostrar: se omite (uno por vez; el re-render detecta el siguiente).
                skipBrokenBlock(container, cmid, attemptid, context.broken[0].items[0].id);
            }
            return null;
        });
    }

    /**
     * @param {Object|null} status Respuesta de get_attempt_status (null antes de tenerla).
     * @param {Object} links Resultado de urls().
     * @return {Object} Contexto para mod_saberpro/building_state.
     */
    function buildBuildingStateContext(status, links) {
        var generated = status ? status.questionsgenerated : 0;
        var total = status ? status.questionstotal : links.total;
        return {
            // Sin estado todavia (recien pedido el intento) se muestra la fase de diseno: es por donde empieza.
            isdesign: !status || status.phase === 'design',
            generated: generated,
            total: total,
            progresspct: total > 0 ? Math.round(100 * generated / total) : 0,
            showprogress: generated > 0,
            longwait: !!status && (status.elapsedsecs * 1000) >= LONG_WAIT_MS,
            courseurl: links.course
        };
    }

    /**
     * Pinta la pantalla de espera la primera vez (y cada vez que cambia de fase: diseno -> generacion) y, en los
     * polls siguientes, solo actualiza la barra y los textos en su lugar - asi el loader y la vista previa no se
     * reinician cada 3 segundos.
     *
     * @param {jQuery} container
     * @param {Object|null} status
     * @return {Promise}
     */
    function showBuilding(container, status) {
        var ctx = buildBuildingStateContext(status, urls(container));
        var existing = container.find('.saberpro-building');
        var phase = ctx.isdesign ? 'design' : 'generate';
        if (existing.length === 0 || existing.attr('data-phase') !== phase) {
            return render(container, 'mod_saberpro/building_state', ctx);
        }
        existing.find('[data-region="progress-text"]').text(ctx.isdesign ? '' : ctx.generated + ' / ' + ctx.total);
        var meter = existing.find('[data-region="progress-meter"]');
        meter.attr('aria-valuenow', ctx.generated).attr('aria-valuemax', ctx.total);
        if (ctx.showprogress) {
            meter.removeClass('sp-meter-indeterminate');
            existing.find('[data-region="progress-fill"]').css('width', ctx.progresspct + '%');
        }
        existing.find('[data-region="longwait"]').prop('hidden', !ctx.longwait);
        return $.Deferred().resolve().promise();
    }

    /**
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     */
    function poll(container, cmid, attemptid, failures) {
        retrying(function() {
            return callGetStatus(attemptid);
        }, 2).then(function(status) {
            syncClock(status.servertime);
            if (status.status === 'pending') {
                showBuilding(container, status);
                window.setTimeout(function() {
                    poll(container, cmid, attemptid);
                }, POLL_INTERVAL_MS);
                return null;
            }

            if (status.status === 'error') {
                render(container, 'mod_saberpro/error_state', {message: status.errormessage, viewurl: urls(container).view});
                container.off('click', '[data-action="retry"]');
                container.on('click', '[data-action="retry"]', function() {
                    startAttempt(container, cmid, requested.mode || status.mode, requested.comp);
                });
                return null;
            }

            // Examen por modulos sin modulo abierto: pausa entre modulos (o portada del examen).
            if (status.isexam && status.status === 'ready' && !status.activesectionid) {
                return renderPause(container, cmid, attemptid, status);
            }

            // Ready o completed: mostrar preguntas.
            return renderQuestions(container, cmid, attemptid, status);

        }).catch(function(error) {
            // Sin red: se sigue intentando con espera creciente (un estudiante con datos moviles no debe quedar en una
            // pantalla muerta). Un error del servidor si se muestra.
            if (isNetworkError(error) && (failures || 0) < 8) {
                window.setTimeout(function() {
                    poll(container, cmid, attemptid, (failures || 0) + 1);
                }, Math.min(30000, 2000 * Math.pow(2, failures || 0)));
                return;
            }
            Notification.exception(error);
        });
    }

    /**
     * Pausa entre modulos: que modulos ya se cerraron, cual sigue (preguntas y tiempo) y el boton para empezarlo. El
     * reloj del modulo empieza solo al pulsarlo.
     *
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {Number} attemptid
     * @param {Object} status
     * @return {Promise}
     */
    function renderPause(container, cmid, attemptid, status) {
        stopTimer();
        destroyCharts();
        var next = null;
        var done = 0;
        var modules = (status.sections || []).map(function(s, i) {
            var isdone = s.status === 'cerrada';
            if (isdone) {
                done++;
            }
            if (!isdone && !next) {
                next = s;
            }
            return {
                num: i + 1,
                label: s.label,
                questions: s.questioncount,
                minutes: Math.round(s.timelimit / 60),
                haslimit: s.timelimit > 0,
                isdone: isdone,
                isnext: false
            };
        });
        modules.forEach(function(m, i) {
            m.isnext = !!next && status.sections[i].id === next.id;
            // Identidad de cada modulo en el diseno INCConnection Plus (mismo criterio que mod_saberpro\local\plusnav).
            m.icon = competencyIcon(m.label);
            m.accent = ACCENTS[i % ACCENTS.length];
        });
        var context = {
            modelabel: status.modelabel,
            modules: modules,
            started: done > 0,
            done: done,
            total: modules.length,
            next: next ? {
                label: next.label,
                questions: next.questioncount,
                minutes: Math.round(next.timelimit / 60),
                haslimit: next.timelimit > 0
            } : null,
            viewurl: urls(container).view
        };
        return render(container, 'mod_saberpro/exam_pause', context).then(function() {
            container.off('click', '[data-action="start-section"]');
            container.on('click', '[data-action="start-section"]', function() {
                $(this).prop('disabled', true);
                callStartSection(attemptid).then(function() {
                    window.scrollTo(0, 0);
                    poll(container, cmid, attemptid);
                    return null;
                }).catch(Notification.exception);
            });
            return null;
        });
    }

    /**
     * @param {jQuery} container
     * @param {Number} cmid
     * @param {String} mode
     * @param {String} comp
     */
    function startAttempt(container, cmid, mode, comp) {
        container.empty();
        showBuilding(container, null);

        callRequestAttempt(cmid, mode, comp).then(function(result) {
            poll(container, cmid, result.attemptid);
            return null;
        }).catch(function(error) {
            render(container, 'mod_saberpro/error_state', {message: error.message || '', viewurl: urls(container).view});
        });
    }

    return {
        /**
         * @param {Number} cmid
         * @param {String} mode Modo de la ruta (vacio en una actividad clasica).
         * @param {String} comp Competencia (practicas).
         * @param {Number} attemptid Intento a abrir (continuar o revisar); 0 = pedir uno.
         */
        init: function(cmid, mode, comp, attemptid) {
            var container = $('#saberpro-attempt-container');
            window.addEventListener('online', retryAllSaves);
            requested = {mode: mode || '', comp: comp || ''};
            updateStickyOffset(container);
            $(window).on('resize', function() {
                updateStickyOffset(container);
            });
            if (attemptid) {
                showBuilding(container, null);
                poll(container, cmid, attemptid);
            } else {
                startAttempt(container, cmid, mode || '', comp || '');
            }
        }
    };
});
