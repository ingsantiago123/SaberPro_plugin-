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
 * Graficos de la interfaz del estudiante, sobre el Chart.js que ya trae
 * Moodle (core/chartjs, 4.4.2). Un solo lugar para el estilo: barras finas con
 * el extremo de datos redondeado y la base recta, lineas de 2px, marcadores de
 * 8px con anillo blanco, cuadricula de linea fina, un espacio de 2px del color
 * de la superficie entre rellenos que se tocan (barras apiladas, porciones) y
 * etiquetas de valor solo donde ayudan a leer. Una sola serie = un solo color
 * (el azul de marca); varias series o categorias = la paleta categorica de 8
 * hues en orden FIJO, nunca ciclada ni un color generado.
 *
 * Paleta: la de referencia de la habilidad dataviz, validada con
 * validate_palette.js contra la superficie blanca de las tarjetas (modo claro):
 * hues en banda de luminosidad y croma, separacion CVD entre vecinos >= 9.1 y
 * vision normal >= 19.6; los tres primeros tambien pasan la prueba entre TODOS
 * los pares (por eso dispersion/burbujas se limitan a 2 series). Tres colores
 * (agua, amarillo, magenta) quedan bajo 3:1 sobre blanco: el aviso de
 * contraste OBLIGA a un canal de relevo, y aqui son dos: la leyenda con los
 * valores escritos (torta, dona, area polar) y la tabla de datos plegable que
 * acompana a todo grafico (stimulus_datatable).
 *
 * Un dato incoherente (una serie mas corta que las etiquetas, un valor
 * negativo en una torta) NO se dibuja a medias: cada configuracion lanza y
 * simulator_ui.js aplica el plan B (omitir el bloque).
 *
 * @module     mod_saberpro/charts
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {

    var BRAND = '#2b8bfa';
    var BRAND_HOVER = '#1f6fd6';
    var BRAND_WASH = 'rgba(43, 139, 250, 0.10)';
    var PALETTE = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#4a3aa7', '#e34948'];
    var SURFACE = '#ffffff';
    var INK = '#0b1633';
    var INK_2 = '#46506a';
    var MUTED = '#6f7890';
    var GRID = '#e9edf4';
    var AXIS = '#cdd6e6';

    /** Recursos que se dibujan en un canvas con Chart.js (el resto son plantillas HTML/SVG). */
    var CHART_RESOURCES = [
        'barras_verticales', 'barras_horizontales', 'barras_apiladas', 'histograma', 'lineas', 'area', 'torta',
        'dona', 'area_polar', 'radar', 'dispersion', 'burbujas', 'combinado_barras_lineas'
    ];

    /**
     * @return {String}
     */
    function fontFamily() {
        var body = document.body ? window.getComputedStyle(document.body).fontFamily : '';
        return body || 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';
    }

    /**
     * @param {String} text
     * @param {Number} max
     * @return {String}
     */
    function truncate(text, max) {
        return text.length > max ? text.slice(0, max - 1).trim() + '…' : text;
    }

    /**
     * Rotulo de categoria partido en lineas de hasta max caracteres (a lo sumo 3; lo que sobra se corta con puntos
     * suspensivos). Chart.js dibuja un arreglo como varias lineas: en un celular un rotulo largo ("Programa de
     * alimentacion escolar rural") ya no se come el ancho del grafico. El texto completo sigue en la tabla de datos.
     *
     * @param {String} text
     * @param {Number} max
     * @return {String|Array}
     */
    function wrapLabel(text, max) {
        text = String(text);
        if (text.length <= max) {
            return text;
        }
        var lines = [];
        var line = '';
        text.split(/\s+/).forEach(function(word) {
            if (line && (line + ' ' + word).length > max) {
                lines.push(line);
                line = word;
            } else {
                line = line ? line + ' ' + word : word;
            }
        });
        if (line) {
            lines.push(line);
        }
        if (lines.length > 3) {
            lines = lines.slice(0, 3);
            lines[2] = lines[2] + '…';
        }
        return lines.map(function(l) {
            return truncate(l, max + 3);
        });
    }

    /**
     * Leyenda de series con los nombres largos recortados segun el ancho del grafico: un nombre mas ancho que el
     * canvas quedaba cortado en los dos extremos. El nombre completo sigue en el tooltip y en la tabla de datos.
     *
     * @param {Object} chart
     * @return {Array}
     */
    function seriesLegend(chart) {
        var items = chart.constructor.defaults.plugins.legend.labels.generateLabels(chart);
        var max = chart.width < 420 ? 24 : 48;
        items.forEach(function(item) {
            item.text = truncate(String(item.text), max);
        });
        return items;
    }

    /**
     * En barras horizontales de un grafico angosto (celular) el titulo del eje de categorias se oculta: gira a la
     * izquierda de los rotulos y se montaba sobre ellos. El encabezado del bloque y la tabla de datos ya lo dicen.
     */
    var narrowCategoryTitle = {
        id: 'spNarrowCategoryTitle',
        beforeLayout: function(chart) {
            var y = chart.options.scales && chart.options.scales.y;
            if (y && y.title) {
                y.title.display = chart.width >= 420 && !!y.title.text;
            }
        }
    };

    /**
     * Callback de ticks del eje de categorias: parte los rotulos largos segun el ancho real del grafico.
     *
     * @param {Boolean} horizontal Barras horizontales (rotulos a la izquierda, con mas espacio a lo ancho).
     * @return {Function}
     */
    function categoryTicks(horizontal) {
        return function(value) {
            var label = this.getLabelForValue(value);
            var width = this.chart.width || 600;
            if (horizontal) {
                // A la izquierda de las barras: en un celular el rotulo tiene poco mas de un tercio del ancho.
                return wrapLabel(label, width < 360 ? 12 : (width < 480 ? 16 : 26));
            }
            return wrapLabel(label, width < 480 ? 11 : 18);
        };
    }

    /**
     * @param {Number} index
     * @return {String} Color de la paleta categorica (orden fijo, sin ciclar).
     */
    function slot(index) {
        if (index >= PALETTE.length) {
            throw new Error('saberpro: mas categorias que colores validados en la paleta.');
        }
        return PALETTE[index];
    }

    /**
     * @param {String} hex #rrggbb
     * @param {Number} alpha
     * @return {String}
     */
    function withAlpha(hex, alpha) {
        var n = parseInt(hex.slice(1), 16);
        return 'rgba(' + ((n >> 16) & 255) + ', ' + ((n >> 8) & 255) + ', ' + (n & 255) + ', ' + alpha + ')';
    }

    /**
     * @param {String} unit
     * @return {String} Sufijo para un valor: "%" pegado, cualquier otra unidad separada por un espacio.
     */
    function unitSuffix(unit) {
        if (!unit) {
            return '';
        }
        // "porcentaje", "por ciento" y "%" son la misma unidad: se escribe siempre "%" pegado al valor.
        if (/^(%|porcentaje|porcentual|por ciento|porciento)$/i.test(unit.trim())) {
            return '%';
        }
        return ' ' + unit;
    }

    /**
     * Sufijo para las etiquetas de valor dibujadas junto a cada marca: solo "%" o una unidad corta (kg, L, dB, m);
     * una unidad larga ("pacientes") haria que las etiquetas de barras vecinas se pisen. La unidad completa queda
     * en el titulo del eje, en el tooltip y en la tabla de datos.
     *
     * @param {String} unit
     * @return {String}
     */
    function labelSuffix(unit) {
        var suffix = unitSuffix(unit);
        return suffix.trim().length <= 3 ? suffix : '';
    }

    /**
     * Plugin en linea: escribe el valor al final de cada barra/punto de la
     * primera serie. Solo se usa cuando hay pocas marcas (etiquetas
     * selectivas, nunca un numero en cada punto de un grafico denso).
     *
     * @param {String} suffix
     * @param {String} mode 'bar-h' | 'bar-v' | 'last-point'
     * @return {Object}
     */
    function valueLabels(suffix, mode) {
        return {
            id: 'spValueLabels',
            afterDatasetsDraw: function(chart) {
                var meta = chart.getDatasetMeta(0);
                var data = chart.data.datasets[0].data;
                var ctx = chart.ctx;
                ctx.save();
                ctx.fillStyle = INK;
                ctx.font = '600 12px ' + fontFamily();
                meta.data.forEach(function(el, i) {
                    if (mode === 'last-point' && i !== data.length - 1) {
                        return;
                    }
                    var text = data[i] + suffix;
                    if (mode === 'bar-h') {
                        ctx.textAlign = 'left';
                        ctx.textBaseline = 'middle';
                        ctx.fillText(text, el.x + 8, el.y);
                    } else if (mode === 'bar-v') {
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'bottom';
                        ctx.fillText(text, el.x, el.y - 6);
                    } else {
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'bottom';
                        ctx.fillText(text, el.x, el.y - 10);
                    }
                });
                ctx.restore();
            }
        };
    }

    /**
     * @return {Object}
     */
    function baseTooltip() {
        return {
            backgroundColor: INK,
            titleColor: '#fff',
            bodyColor: '#fff',
            padding: 10,
            cornerRadius: 8,
            displayColors: true,
            boxPadding: 4,
            titleFont: {family: fontFamily(), weight: '600'},
            bodyFont: {family: fontFamily()}
        };
    }

    /**
     * @param {String} text
     * @return {Object} Titulo de eje: solo si hay texto.
     */
    function axisTitle(text) {
        return {
            display: !!text,
            text: text || '',
            color: INK_2,
            font: {family: fontFamily(), size: 12, weight: '600'}
        };
    }

    /**
     * Valida un grafico de contrato 'grafico': todas las series del largo de las etiquetas y con valores finitos.
     *
     * @param {Object} g estimulo.grafico
     * @param {Boolean} nonNegative
     */
    function validateGrafico(g, nonNegative) {
        if (!g || !g.etiquetas || g.etiquetas.length === 0 || !g.series || g.series.length === 0) {
            throw new Error('saberpro: el grafico no trae etiquetas o series.');
        }
        g.series.forEach(function(serie) {
            if (serie.datos.length !== g.etiquetas.length) {
                throw new Error('saberpro: la serie "' + serie.nombre + '" no coincide con las etiquetas del grafico.');
            }
            serie.datos.forEach(function(v) {
                if (typeof v !== 'number' || !isFinite(v) || (nonNegative && v < 0)) {
                    throw new Error('saberpro: valor no valido en la serie "' + serie.nombre + '".');
                }
            });
        });
    }

    /**
     * Que texto describe las categorias y cual la magnitud. El contrato dice eje_x = que representan las etiquetas y
     * eje_y = que se mide, pero en las barras horizontales el modelo suele pensar en el dibujo (eje_x = el eje de
     * abajo, que ahi es el de los valores): se vio en todos los intentos reales, y los titulos de los ejes salian
     * cruzados ("Productos agropecuarios (millones USD)" bajo los numeros). En barras horizontales se toma como
     * magnitud el texto que mas se parece a una: el que nombra la unidad o una palabra de medida.
     *
     * @param {Object} g
     * @param {Boolean} horizontal
     * @return {Object} {category, value}
     */
    function axisTexts(g, horizontal) {
        var ejex = g.eje_x || '';
        var ejey = g.eje_y || '';
        if (!horizontal) {
            return {category: ejex, value: ejey};
        }
        var unitWords = (g.unidad || '').toLowerCase().split(/[^a-z0-9\u00c0-\u017f%]+/).filter(function(w) {
            return w.length >= 2;
        });
        var measure = new RegExp('\\b(millones|miles|cantidad|n[u\u00fa]mero|total|tiempo|porcentaje|valor|ingresos?|costos?|'
            + 'precios?|puntaje|promedio|tasa|consumo|horas|minutos|d[i\u00ed]as|kilos?|toneladas|pesos|d[o\u00f3]lares|litros|metros)',
            'i');
        var score = function(text) {
            var t = text.toLowerCase();
            var s = measure.test(t) ? 1 : 0;
            unitWords.forEach(function(w) {
                if (t.indexOf(w) !== -1) {
                    s += 2;
                }
            });
            return s;
        };
        return score(ejex) > score(ejey) ? {category: ejey, value: ejex} : {category: ejex, value: ejey};
    }

    /**
     * Opciones comunes de escala para graficos con dos ejes. category = eje de las etiquetas; value = eje numerico.
     *
     * @param {Object} g
     * @param {Object} opts {horizontal, stacked, unit}
     * @return {Object} scales
     */
    function cartesianScales(g, opts) {
        var font = fontFamily();
        var titles = axisTexts(g, !!opts.horizontal);
        var categoryTitle = axisTitle(titles.category);
        var repeats = g.unidad && titles.value.toLowerCase().indexOf(g.unidad.toLowerCase()) !== -1;
        var valueTitle = axisTitle(titles.value + (titles.value && g.unidad && !repeats ? ' (' + g.unidad + ')' : ''));
        var category = {
            stacked: !!opts.stacked,
            grid: {display: !!opts.horizontal, color: GRID},
            border: {color: AXIS},
            ticks: {color: INK_2, font: function(ctx) {
                return {family: font, size: ctx.chart.width < 360 ? 11 : 12};
            }, callback: categoryTicks(!!opts.horizontal)},
            title: categoryTitle
        };
        var value = {
            stacked: !!opts.stacked,
            beginAtZero: true,
            grid: {color: GRID},
            border: {display: false},
            ticks: {color: MUTED, font: {family: font}},
            title: valueTitle
        };
        return opts.horizontal ? {x: value, y: category} : {x: category, y: value};
    }

    /**
     * @param {Object} g
     * @param {Object} extra
     * @return {Object} Opciones base (tooltip con unidad, leyenda solo si hay varias series).
     */
    function baseOptions(g, extra) {
        var suffix = unitSuffix(g.unidad);
        var font = fontFamily();
        var options = {
            responsive: true,
            maintainAspectRatio: false,
            layout: {padding: {top: 22, right: 8}},
            plugins: {
                legend: {
                    display: g.series.length > 1,
                    position: 'bottom',
                    labels: {usePointStyle: true, boxWidth: 8, color: INK_2, font: {family: font}, generateLabels: seriesLegend}
                },
                tooltip: Object.assign(baseTooltip(), {
                    callbacks: {
                        label: function(ctx) {
                            // En barras horizontales el valor va en el eje x; en el resto, en el y.
                            var value = ctx.chart.options.indexAxis === 'y' ? ctx.parsed.x : ctx.parsed.y;
                            return ctx.dataset.label + ': ' + value + suffix;
                        }
                    }
                })
            }
        };
        return Object.assign(options, extra || {});
    }

    /**
     * Barras verticales, horizontales, apiladas e histograma.
     *
     * @param {Object} g
     * @param {Object} opts {horizontal, stacked, histogram}
     * @return {Object}
     */
    function barConfig(g, opts) {
        validateGrafico(g, false);
        var single = g.series.length === 1;

        var datasets = g.series.map(function(serie, index) {
            var color = single && !opts.stacked ? BRAND : slot(index);
            return {
                label: serie.nombre,
                data: serie.datos,
                backgroundColor: color,
                hoverBackgroundColor: single && !opts.stacked ? BRAND_HOVER : color,
                // 2px del color de la superficie entre segmentos apilados y entre barras de un histograma.
                borderColor: SURFACE,
                borderWidth: opts.stacked || opts.histogram ? 2 : 0,
                borderRadius: opts.stacked || opts.histogram ? 0 : 4,
                borderSkipped: 'start',
                maxBarThickness: opts.histogram ? undefined : 28,
                categoryPercentage: opts.histogram ? 1 : 0.7,
                barPercentage: opts.histogram ? 1 : (single ? 0.9 : 0.85)
            };
        });

        var plugins = [];
        if (single && !opts.stacked && g.etiquetas.length <= 8) {
            plugins.push(valueLabels(labelSuffix(g.unidad), opts.horizontal ? 'bar-h' : 'bar-v'));
        }
        if (opts.horizontal) {
            plugins.push(narrowCategoryTitle);
        }

        return {
            type: 'bar',
            data: {labels: g.etiquetas, datasets: datasets},
            plugins: plugins,
            options: baseOptions(g, {
                indexAxis: opts.horizontal ? 'y' : 'x',
                layout: {padding: opts.horizontal ? {top: 8, right: 44} : {top: 22, right: 8}},
                scales: cartesianScales(g, opts)
            })
        };
    }

    /**
     * Lineas y area (lineas con relleno). Una sola serie = azul de marca con su relleno suave.
     *
     * @param {Object} g
     * @param {Boolean} area
     * @return {Object}
     */
    function lineConfig(g, area) {
        validateGrafico(g, false);
        var single = g.series.length === 1;

        var datasets = g.series.map(function(serie, index) {
            var color = single ? BRAND : slot(index);
            return {
                label: serie.nombre,
                data: serie.datos,
                borderColor: color,
                backgroundColor: single ? BRAND_WASH : (area ? withAlpha(color, 0.16) : color),
                fill: area || single ? 'origin' : false,
                borderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6,
                pointHitRadius: 12,
                pointBackgroundColor: color,
                pointBorderColor: SURFACE,
                pointBorderWidth: 2,
                cubicInterpolationMode: 'monotone'
            };
        });

        var plugins = [];
        if (single && g.etiquetas.length <= 8) {
            plugins.push(valueLabels(labelSuffix(g.unidad), 'last-point'));
        }

        return {
            type: 'line',
            data: {labels: g.etiquetas, datasets: datasets},
            plugins: plugins,
            options: baseOptions(g, {scales: cartesianScales(g, {})})
        };
    }

    /**
     * Leyenda que escribe el valor (y la proporcion) de cada categoria: es el relevo de contraste de las
     * porciones de colores claros y deja leer el dato sin pasar el cursor.
     *
     * @param {Boolean} showShare Agregar el porcentaje del total.
     * @param {String} suffix
     * @return {Function} generateLabels
     */
    function valueLegend(showShare, suffix) {
        return function(chart) {
            var dataset = chart.data.datasets[0];
            var total = dataset.data.reduce(function(a, b) {
                return a + b;
            }, 0);
            return chart.data.labels.map(function(label, i) {
                var text = truncate(label, chart.width < 420 ? 18 : 28) + ': ' + dataset.data[i] + suffix;
                // Si los valores ya son porcentajes, repetir la proporcion sobra ("35% (35%)").
                if (showShare && suffix !== '%' && total > 0) {
                    text += ' (' + Math.round(1000 * dataset.data[i] / total) / 10 + '%)';
                }
                return {
                    text: text,
                    fillStyle: dataset.backgroundColor[i],
                    strokeStyle: SURFACE,
                    lineWidth: 1,
                    fontColor: INK_2,
                    hidden: !chart.getDataVisibility(i),
                    index: i
                };
            });
        };
    }

    /**
     * Torta y dona: partes de un todo, una sola serie.
     *
     * @param {Object} g
     * @param {Boolean} doughnut
     * @return {Object}
     */
    function pieConfig(g, doughnut) {
        validateGrafico(g, true);
        var serie = g.series[0];
        if (serie.datos.reduce(function(a, b) {
            return a + b;
        }, 0) <= 0) {
            throw new Error('saberpro: los valores de la torta no suman mas de cero.');
        }
        var suffix = unitSuffix(g.unidad);

        return {
            type: doughnut ? 'doughnut' : 'pie',
            data: {
                labels: g.etiquetas,
                datasets: [{
                    label: serie.nombre,
                    data: serie.datos,
                    backgroundColor: g.etiquetas.map(function(_, i) {
                        return slot(i);
                    }),
                    borderColor: SURFACE,
                    borderWidth: 2,
                    hoverOffset: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: doughnut ? '58%' : 0,
                layout: {padding: 8},
                plugins: {
                    legend: {
                        display: true,
                        position: 'bottom',
                        labels: {usePointStyle: true, boxWidth: 8, color: INK_2, font: {family: fontFamily()},
                            generateLabels: valueLegend(true, suffix)}
                    },
                    tooltip: Object.assign(baseTooltip(), {
                        callbacks: {
                            label: function(ctx) {
                                return ctx.label + ': ' + ctx.parsed + suffix;
                            }
                        }
                    })
                }
            }
        };
    }

    /**
     * Area polar: magnitudes por categoria donde importa el radio de cada sector.
     *
     * @param {Object} g
     * @return {Object}
     */
    function polarConfig(g) {
        validateGrafico(g, true);
        var serie = g.series[0];
        var suffix = unitSuffix(g.unidad);
        var font = fontFamily();

        return {
            type: 'polarArea',
            data: {
                labels: g.etiquetas,
                datasets: [{
                    label: serie.nombre,
                    data: serie.datos,
                    backgroundColor: g.etiquetas.map(function(_, i) {
                        return slot(i);
                    }),
                    borderColor: SURFACE,
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {padding: 8},
                scales: {
                    r: {
                        beginAtZero: true,
                        grid: {color: GRID},
                        ticks: {color: MUTED, backdropColor: 'rgba(255, 255, 255, 0.8)', font: {family: font}}
                    }
                },
                plugins: {
                    legend: {
                        display: true,
                        position: 'bottom',
                        labels: {usePointStyle: true, boxWidth: 8, color: INK_2, font: {family: font},
                            generateLabels: valueLegend(false, suffix)}
                    },
                    tooltip: Object.assign(baseTooltip(), {
                        callbacks: {
                            label: function(ctx) {
                                return ctx.label + ': ' + ctx.parsed.r + suffix;
                            }
                        }
                    })
                }
            }
        };
    }

    /**
     * Radar: perfil de uno o varios elementos en varias dimensiones con la misma escala.
     *
     * @param {Object} g
     * @return {Object}
     */
    function radarConfig(g) {
        validateGrafico(g, false);
        var single = g.series.length === 1;
        var font = fontFamily();
        var suffix = unitSuffix(g.unidad);

        var datasets = g.series.map(function(serie, index) {
            var color = single ? BRAND : slot(index);
            return {
                label: serie.nombre,
                data: serie.datos,
                borderColor: color,
                backgroundColor: withAlpha(color, 0.14),
                borderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6,
                pointBackgroundColor: color,
                pointBorderColor: SURFACE,
                pointBorderWidth: 2
            };
        });

        return {
            type: 'radar',
            data: {labels: g.etiquetas, datasets: datasets},
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {padding: 8},
                scales: {
                    r: {
                        beginAtZero: true,
                        grid: {color: GRID},
                        angleLines: {color: GRID},
                        pointLabels: {color: INK_2, font: {family: font, size: 12}, callback: function(label) {
                            return wrapLabel(label, 14);
                        }},
                        ticks: {color: MUTED, backdropColor: 'rgba(255, 255, 255, 0.8)', font: {family: font}}
                    }
                },
                plugins: {
                    legend: {
                        display: g.series.length > 1,
                        position: 'bottom',
                        labels: {usePointStyle: true, boxWidth: 8, color: INK_2, font: {family: font}, generateLabels: seriesLegend}
                    },
                    tooltip: Object.assign(baseTooltip(), {
                        callbacks: {
                            label: function(ctx) {
                                return ctx.dataset.label + ': ' + ctx.parsed.r + suffix;
                            }
                        }
                    })
                }
            }
        };
    }

    /**
     * Grafico combinado: barras (una magnitud) y lineas (una referencia en la misma unidad) sobre un solo eje.
     *
     * @param {Object} g
     * @return {Object}
     */
    function comboConfig(g) {
        validateGrafico(g, false);
        var hasBars = false;
        var hasLine = false;
        var suffix = unitSuffix(g.unidad);

        var datasets = g.series.map(function(serie, index) {
            var color = slot(index);
            if (serie.tipo === 'linea') {
                hasLine = true;
                return {
                    type: 'line',
                    label: serie.nombre,
                    data: serie.datos,
                    order: 0,
                    borderColor: color,
                    backgroundColor: color,
                    borderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointHitRadius: 12,
                    pointBackgroundColor: color,
                    pointBorderColor: SURFACE,
                    pointBorderWidth: 2,
                    cubicInterpolationMode: 'monotone'
                };
            }
            hasBars = true;
            return {
                type: 'bar',
                label: serie.nombre,
                data: serie.datos,
                order: 1,
                backgroundColor: color,
                borderColor: SURFACE,
                borderWidth: 0,
                borderRadius: 4,
                borderSkipped: 'start',
                maxBarThickness: 28,
                categoryPercentage: 0.7,
                barPercentage: 0.85
            };
        });
        if (!hasBars || !hasLine) {
            throw new Error('saberpro: el grafico combinado necesita barras y lineas.');
        }

        var options = baseOptions(g, {scales: cartesianScales(g, {})});
        options.plugins.legend.display = true;
        options.plugins.tooltip.callbacks.label = function(ctx) {
            return ctx.dataset.label + ': ' + ctx.parsed.y + suffix;
        };

        return {type: 'bar', data: {labels: g.etiquetas, datasets: datasets}, options: options};
    }

    /**
     * Dispersion y burbujas (contrato 'puntos'). El tamano de una burbuja se lleva a un radio de 6 a 24 px.
     *
     * @param {Object} p estimulo.puntos
     * @param {Boolean} bubbles
     * @return {Object}
     */
    function scatterConfig(p, bubbles) {
        if (!p || !p.series || p.series.length === 0) {
            throw new Error('saberpro: el grafico no trae series de puntos.');
        }
        if (p.series.length > 3) {
            // Solo los tres primeros colores estan validados entre TODOS los pares (cualquier par de marcas
            // puede quedar pegado en un grafico de puntos).
            throw new Error('saberpro: demasiadas series para un grafico de puntos.');
        }
        var font = fontFamily();
        var single = p.series.length === 1;

        var rmin = Infinity;
        var rmax = -Infinity;
        p.series.forEach(function(serie) {
            if (!serie.puntos || serie.puntos.length === 0) {
                throw new Error('saberpro: una serie de puntos esta vacia.');
            }
            serie.puntos.forEach(function(pt) {
                if (!isFinite(pt.x) || !isFinite(pt.y) || (bubbles && !(pt.r > 0))) {
                    throw new Error('saberpro: coordenada o tamano no valido.');
                }
                if (bubbles) {
                    rmin = Math.min(rmin, pt.r);
                    rmax = Math.max(rmax, pt.r);
                }
            });
        });
        var scaleR = function(r) {
            return rmax > rmin ? 6 + 18 * (r - rmin) / (rmax - rmin) : 12;
        };

        var datasets = p.series.map(function(serie, index) {
            var color = single ? BRAND : slot(index);
            return {
                label: serie.nombre,
                data: serie.puntos.map(function(pt) {
                    var point = {x: pt.x, y: pt.y};
                    if (bubbles) {
                        point.r = scaleR(pt.r);
                        point.size = pt.r;
                    }
                    return point;
                }),
                backgroundColor: bubbles ? withAlpha(color, 0.5) : color,
                borderColor: bubbles ? color : SURFACE,
                borderWidth: bubbles ? 1.5 : 2,
                pointRadius: 5,
                pointHoverRadius: 7,
                pointHitRadius: 12
            };
        });

        var axis = function(title) {
            return {
                type: 'linear',
                grid: {color: GRID},
                border: {color: AXIS},
                ticks: {color: MUTED, font: {family: font}},
                title: axisTitle(title)
            };
        };

        return {
            type: bubbles ? 'bubble' : 'scatter',
            data: {datasets: datasets},
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {padding: {top: 12, right: 12}},
                scales: {x: axis(p.eje_x), y: axis(p.eje_y)},
                plugins: {
                    legend: {
                        display: p.series.length > 1,
                        position: 'bottom',
                        labels: {usePointStyle: true, boxWidth: 8, color: INK_2, font: {family: font}, generateLabels: seriesLegend}
                    },
                    tooltip: Object.assign(baseTooltip(), {
                        callbacks: {
                            label: function(ctx) {
                                var text = ctx.dataset.label + ': (' + ctx.parsed.x + ', ' + ctx.parsed.y + ')';
                                return bubbles && ctx.raw && ctx.raw.size !== undefined ? text + ' · r = ' + ctx.raw.size : text;
                            }
                        }
                    })
                }
            }
        };
    }

    /**
     * Configuracion de Chart.js para el estimulo de un bloque, segun su recurso. Lanza si el recurso no se
     * dibuja con Chart.js o si los datos no son coherentes - simulator_ui.js lo captura y aplica el plan B
     * (omitir el bloque), en vez de dejar un grafico roto en pantalla.
     *
     * @param {String} recurso Codigo del recurso del bloque.
     * @param {Object} estimulo Estimulo del bloque tal como lo devuelve get_attempt_status.
     * @return {Object}
     */
    function stimulusConfig(recurso, estimulo) {
        switch (recurso) {
            case 'barras_verticales':
                return barConfig(estimulo.grafico, {});
            case 'barras_horizontales':
                return barConfig(estimulo.grafico, {horizontal: true});
            case 'barras_apiladas':
                return barConfig(estimulo.grafico, {stacked: true});
            case 'histograma':
                return barConfig(estimulo.grafico, {histogram: true});
            case 'lineas':
                return lineConfig(estimulo.grafico, false);
            case 'area':
                return lineConfig(estimulo.grafico, true);
            case 'torta':
                return pieConfig(estimulo.grafico, false);
            case 'dona':
                return pieConfig(estimulo.grafico, true);
            case 'area_polar':
                return polarConfig(estimulo.grafico);
            case 'radar':
                return radarConfig(estimulo.grafico);
            case 'combinado_barras_lineas':
                return comboConfig(estimulo.grafico);
            case 'dispersion':
                return scatterConfig(estimulo.puntos, false);
            case 'burbujas':
                return scatterConfig(estimulo.puntos, true);
            default:
                throw new Error('saberpro: el recurso "' + recurso + '" no se dibuja con Chart.js.');
        }
    }

    /**
     * @param {String} recurso
     * @return {Boolean} True si el recurso se dibuja en un canvas con Chart.js.
     */
    function isChartResource(recurso) {
        return CHART_RESOURCES.indexOf(recurso) !== -1;
    }

    /**
     * @param {String} recurso
     * @param {Object} estimulo
     * @return {Boolean} True si el estimulo trae datos suficientes para intentar dibujarlo.
     */
    function hasChartData(recurso, estimulo) {
        if (recurso === 'dispersion' || recurso === 'burbujas') {
            return !!estimulo.puntos && estimulo.puntos.series.length > 0;
        }
        return !!estimulo.grafico && estimulo.grafico.etiquetas.length > 0 && estimulo.grafico.series.length > 0;
    }

    /**
     * Alto del contenedor del canvas segun el tipo de grafico.
     *
     * @param {String} recurso
     * @param {Object} estimulo
     * @return {Number} px
     */
    function chartHeight(recurso, estimulo) {
        if (recurso === 'barras_horizontales' && estimulo.grafico) {
            return Math.max(240, estimulo.grafico.etiquetas.length * 46 + 100);
        }
        if (['torta', 'dona', 'area_polar', 'radar'].indexOf(recurso) !== -1) {
            return 340;
        }
        return 300;
    }

    /**
     * @param {Number} value
     * @return {String} Numero sin ceros de sobra ni notacion cientifica.
     */
    function fmt(value) {
        return String(Math.round(value * 1e6) / 1e6);
    }

    /**
     * Los datos del grafico como tabla (relevo del contraste y vista alternativa): una fila por etiqueta y una
     * columna por serie; en dispersion/burbujas, una fila por punto.
     *
     * @param {String} recurso
     * @param {Object} estimulo
     * @param {Object} strings {value: 'Valor'}
     * @return {Object|null} {corner, columns[], rows[{label, cells[]}]}
     */
    function dataTable(recurso, estimulo, strings) {
        if (recurso === 'dispersion' || recurso === 'burbujas') {
            var p = estimulo.puntos;
            var columns = [p.eje_x || 'x', p.eje_y || 'y'];
            if (recurso === 'burbujas') {
                columns.push('r');
            }
            var prows = [];
            p.series.forEach(function(serie) {
                serie.puntos.forEach(function(pt) {
                    var cells = [fmt(pt.x), fmt(pt.y)];
                    if (recurso === 'burbujas') {
                        cells.push(fmt(pt.r));
                    }
                    prows.push({label: serie.nombre, cells: cells});
                });
            });
            return {corner: '', columns: columns, rows: prows};
        }

        var g = estimulo.grafico;
        if (!g || !g.etiquetas) {
            return null;
        }
        var suffix = unitSuffix(g.unidad);
        var single = g.series.length === 1;
        return {
            corner: axisTexts(g, recurso === 'barras_horizontales').category,
            columns: g.series.map(function(serie) {
                return serie.nombre || (single ? strings.value : '') || '';
            }),
            rows: g.etiquetas.map(function(label, i) {
                return {
                    label: label,
                    cells: g.series.map(function(serie) {
                        return fmt(serie.datos[i]) + suffix;
                    })
                };
            })
        };
    }

    /**
     * Barras horizontales del resumen final: porcentaje de aciertos por
     * evidencia en ESTE intento, de mas debil a mas fuerte.
     *
     * @param {Object} Chart Constructor de core/chartjs.
     * @param {HTMLCanvasElement} canvas
     * @param {Array} evidences [{label, percentage, fraction}]
     * @return {Object} instancia de Chart
     */
    function performanceBars(Chart, canvas, evidences) {
        var font = fontFamily();
        return new Chart(canvas, {
            type: 'bar',
            data: {
                labels: evidences.map(function(e) {
                    return e.label;
                }),
                datasets: [{
                    data: evidences.map(function(e) {
                        return e.percentage;
                    }),
                    backgroundColor: BRAND,
                    hoverBackgroundColor: BRAND_HOVER,
                    borderRadius: 4,
                    borderSkipped: 'start',
                    maxBarThickness: 24,
                    categoryPercentage: 0.75,
                    barPercentage: 0.9
                }]
            },
            plugins: [valueLabels('%', 'bar-h')],
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                layout: {padding: {right: 44}},
                plugins: {
                    legend: {display: false},
                    tooltip: Object.assign(baseTooltip(), {
                        displayColors: false,
                        callbacks: {
                            title: function(items) {
                                return evidences[items[0].dataIndex].label;
                            },
                            label: function(ctx) {
                                var e = evidences[ctx.dataIndex];
                                return e.percentage + '%  (' + e.fraction + ')';
                            }
                        }
                    })
                },
                scales: {
                    x: {
                        min: 0,
                        max: 100,
                        grid: {color: GRID},
                        border: {display: false},
                        ticks: {
                            stepSize: 25,
                            maxRotation: 0,
                            autoSkip: true,
                            color: MUTED,
                            font: {family: font},
                            callback: function(v) {
                                return v + '%';
                            }
                        }
                    },
                    y: {
                        grid: {display: false},
                        border: {color: AXIS},
                        // Rotulos de evidencia largos partidos en lineas segun el ancho (en celular se cortaban por la
                        // izquierda); el texto completo esta en el tooltip y en la lista de abajo.
                        ticks: {color: INK_2, font: function(ctx) {
                            return {family: font, size: ctx.chart.width < 360 ? 11 : 12};
                        }, callback: categoryTicks(true)}
                    }
                }
            }
        });
    }

    /**
     * Linea del progreso del estudiante (portada): resultado de cada
     * simulacro completado, en orden cronologico.
     *
     * @param {Object} Chart
     * @param {HTMLCanvasElement} canvas
     * @param {Array} points [{date, pct, fraction}]
     * @return {Object}
     */
    function progressLine(Chart, canvas, points) {
        var font = fontFamily();
        return new Chart(canvas, {
            type: 'line',
            data: {
                labels: points.map(function(p) {
                    return p.date;
                }),
                datasets: [{
                    data: points.map(function(p) {
                        return p.pct;
                    }),
                    borderColor: BRAND,
                    backgroundColor: BRAND_WASH,
                    fill: 'origin',
                    borderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointHitRadius: 14,
                    pointBackgroundColor: BRAND,
                    pointBorderColor: SURFACE,
                    pointBorderWidth: 2,
                    cubicInterpolationMode: 'monotone'
                }]
            },
            plugins: [valueLabels('%', 'last-point')],
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {padding: {top: 24, right: 16, left: 4}},
                plugins: {
                    legend: {display: false},
                    tooltip: Object.assign(baseTooltip(), {
                        displayColors: false,
                        callbacks: {
                            label: function(ctx) {
                                var p = points[ctx.dataIndex];
                                return p.pct + '%  (' + p.fraction + ')';
                            }
                        }
                    })
                },
                scales: {
                    x: {
                        grid: {display: false},
                        border: {color: AXIS},
                        ticks: {color: INK_2, font: {family: font}}
                    },
                    y: {
                        min: 0,
                        max: 100,
                        grid: {color: GRID},
                        border: {display: false},
                        ticks: {
                            stepSize: 25,
                            color: MUTED,
                            font: {family: font},
                            callback: function(v) {
                                return v + '%';
                            }
                        }
                    }
                }
            }
        });
    }

    return {
        PALETTE: PALETTE,
        stimulusConfig: stimulusConfig,
        isChartResource: isChartResource,
        hasChartData: hasChartData,
        chartHeight: chartHeight,
        dataTable: dataTable,
        performanceBars: performanceBars,
        progressLine: progressLine,

        /**
         * Punto de entrada desde view.php (js_call_amd): los datos viajan en
         * el atributo data-points del canvas, no como argumento, para no
         * inflar la llamada.
         *
         * @param {String} selector
         */
        initProgressChart: function(selector) {
            var canvas = document.querySelector(selector);
            if (!canvas) {
                return;
            }
            var points = [];
            try {
                points = JSON.parse(canvas.getAttribute('data-points') || '[]');
            } catch (e) {
                return;
            }
            if (points.length < 2) {
                return;
            }
            require(['core/chartjs'], function(Chart) {
                progressLine(Chart, canvas, points);
            });
        }
    };
});
