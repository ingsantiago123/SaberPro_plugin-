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
 * Valida y normaliza lo que la IA devuelve para un bloque: el estimulo segun
 * el contrato de su recurso y cada pregunta. El responseSchema de Gemini
 * garantiza la FORMA del JSON, no que tenga sentido: una serie mas corta que
 * las etiquetas, una torta con un valor negativo o una region de Venn que
 * nombra un conjunto inexistente son JSON valido pero un grafico roto. Un
 * bloque que no pasa esta validacion se reintenta, nunca se entrega roto al
 * estudiante (antes el unico recurso era el "plan B" del navegador, que
 * omitia la pregunta ya generada y pagada).
 *
 * La normalizacion deja el estimulo en el formato que se guarda y que
 * consume mod_saberpro:
 * ['recurso', 'titulo', 'contenido', y SOLO el sub-objeto del contrato del
 * recurso: 'tabla' | 'grafico' | 'puntos' | 'eventos' | 'codigo' | 'venn'].
 *
 * Es tolerante donde el modelo se pasa de largo sin romper nada (mas series o
 * puntos de los pedidos: se recortan) y estricto donde el dato quedaria
 * incoherente (largos distintos, valores no numericos, referencias a
 * conjuntos que no existen).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recurso_validator {

    /** @var string[] Letras de las opciones. */
    const LETRAS = ['A', 'B', 'C', 'D'];

    /** @var float Tope de magnitud de un dato numerico (evita basura tipo 1e308). */
    const MAX_VALOR = 1.0E+12;

    /** @var string Caracteres de control que no son salto de linea, tabulacion ni retorno: nunca son texto legitimo. */
    const CONTROLES = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /** @var int Veces que reparar_codificacion() encontro caracteres de control (se pone en 0 al empezar a validar). */
    private static int $corruptos = 0;

    /**
     * Valida un bloque completo (estimulo + preguntas).
     *
     * @param string $recurso Recurso planeado para el bloque.
     * @param mixed $block Bloque tal como lo devolvio la IA.
     * @param int $cantidad Preguntas planeadas.
     * @param bool $formulas Si el agente tiene habilitadas las formulas: solo entonces se reparan las formulas de
     *               los textos (ver formulas()). En los demas agentes una barra invertida es texto normal.
     * @param int[]|null $palabras [min, max] de palabras pedido al estimulo de texto segun el nivel del examen
     *               (niveles::palabras()); null = los limites generales del catalogo.
     * @param bool $flexible Ultimo intento: un texto mas corto de lo pedido (hasta la mitad del minimo) se acepta en
     *               lugar de hacer fallar el paquete; la extension es parte de la dificultad, no de la correccion.
     * @return array [array|null $normalizado, string[] $errores]. normalizado = ['estimulo' => array|null,
     *               'preguntas' => array] con a lo sumo $cantidad preguntas validas (cada una con '_pos', su
     *               posicion original en la respuesta); null si el bloque no sirve.
     */
    public static function validar_bloque(string $recurso, $block, int $cantidad, bool $formulas = false,
            ?array $palabras = null, bool $flexible = false): array {
        if (!is_array($block)) {
            return [null, ['el bloque no es un objeto']];
        }

        $errores = [];

        $estimulo = null;
        if (recursos::is_stimulus($recurso)) {
            [$estimulo, $errestimulo] = self::validar_estimulo($recurso, $block['estimulo'] ?? null, $formulas, $palabras, $flexible);
            $errores = array_merge($errores, $errestimulo);
        }

        $preguntas = [];
        $rawpreguntas = is_array($block['preguntas'] ?? null) ? array_values($block['preguntas']) : [];
        foreach ($rawpreguntas as $k => $raw) {
            [$q, $errq] = self::validar_pregunta($raw, $formulas);
            if ($q === null) {
                $errores[] = 'pregunta ' . ($k + 1) . ': ' . implode('; ', $errq);
                continue;
            }
            if (count($preguntas) < $cantidad) {
                // Posicion original: es la que se usa para buscar la evidencia que el diseno le asigno a esta
                // pregunta (una pregunta invalida en medio del bloque no debe correr las evidencias de las demas).
                $q['_pos'] = $k;
                $preguntas[] = $q;
            }
        }

        if (empty($preguntas)) {
            $errores[] = 'ninguna pregunta del bloque es valida';
        }

        $bloqueroto = ($estimulo === null && recursos::is_stimulus($recurso)) || empty($preguntas);
        if ($bloqueroto) {
            return [null, $errores];
        }

        // Las preguntas invalidas de un bloque que si sirve no son un error del bloque: el faltante
        // se cubre con un bloque de relleno (ver mod_saberpro\task\generate_questions).
        return [['estimulo' => $estimulo, 'preguntas' => $preguntas], []];
    }

    /**
     * Valida el estimulo de un bloque segun el contrato del recurso.
     *
     * @param string $recurso
     * @param mixed $estimulo
     * @param bool $formulas Ver validar_bloque().
     * @param int[]|null $palabras Ver validar_bloque().
     * @param bool $flexible Ver validar_bloque().
     * @return array [array|null normalizado, string[] errores]
     */
    public static function validar_estimulo(string $recurso, $estimulo, bool $formulas = false,
            ?array $palabras = null, bool $flexible = false): array {
        if (!is_array($estimulo)) {
            return [null, ['falta el estimulo']];
        }
        self::$corruptos = 0;

        $def = recursos::get($recurso);
        $limites = $def['limites'];

        $recursoindicado = (string) ($estimulo['recurso'] ?? '');
        if ($recursoindicado !== '' && $recursoindicado !== $recurso) {
            return [null, ["el estimulo es de tipo '{$recursoindicado}' pero el bloque pedia '{$recurso}'"]];
        }

        $out = [
            'recurso' => $recurso,
            'titulo' => self::texto($estimulo['titulo'] ?? '', 160),
            'contenido' => self::texto_largo($estimulo['contenido'] ?? ''),
        ];

        $errores = [];
        switch ($def['contrato']) {
            case 'texto':
                $contadas = self::contar_palabras($out['contenido']);
                if ($palabras !== null) {
                    // Rango pedido por el nivel del examen: margen de 25 % por debajo (los modelos se quedan cortos:
                    // en pruebas reales entregan cerca del 75-85 % de lo pedido) y de 35 % por encima.
                    $min = (int) floor($palabras[0] * ($flexible ? 0.5 : 0.75));
                    $max = (int) ceil($palabras[1] * 1.35);
                } else {
                    $min = (int) floor(($limites['min_palabras'] ?? 40) * 0.75);
                    $max = (int) ceil(($limites['max_palabras'] ?? 400) * 1.5);
                }
                if ($contadas < $min) {
                    $errores[] = "el texto tiene {$contadas} palabras y debe tener al menos {$min}";
                } else if ($contadas > $max) {
                    $errores[] = "el texto tiene {$contadas} palabras y debe tener como maximo {$max}";
                }
                break;

            case 'tabla':
                [$out['tabla'], $errores] = self::validar_tabla($estimulo['tabla'] ?? null, $limites);
                break;

            case 'grafico':
                [$out['grafico'], $errores] = self::validar_grafico($recurso, $estimulo['grafico'] ?? null, $limites);
                break;

            case 'puntos':
                [$out['puntos'], $errores] = self::validar_puntos($estimulo['puntos'] ?? null, $limites);
                break;

            case 'eventos':
                [$out['eventos'], $errores] = self::validar_eventos($estimulo['eventos'] ?? null, $limites);
                break;

            case 'codigo':
                [$out['codigo'], $errores] = self::validar_codigo($estimulo['codigo'] ?? null, $limites);
                break;

            case 'venn':
                [$out['venn'], $errores] = self::validar_venn($estimulo['venn'] ?? null, $limites);
                break;
        }

        if ($errores) {
            return [null, $errores];
        }

        // Textos que se muestran como HTML (no los rotulos de los graficos, que se dibujan en un canvas): formulas
        // solo si el agente las usa, y rechazo si el modelo dano las letras.
        $danadas = [];
        $html = static function (string $text) use ($formulas, &$danadas): string {
            $danadas = array_merge($danadas, self::palabras_danadas($text));
            return $formulas ? self::formulas($text) : $text;
        };
        $out['titulo'] = $html($out['titulo']);
        $out['contenido'] = $html($out['contenido']);
        if (isset($out['tabla'])) {
            $out['tabla']['columnas'] = array_map($html, $out['tabla']['columnas']);
            $out['tabla']['filas'] = array_map(static fn(array $fila): array => array_map($html, $fila), $out['tabla']['filas']);
        }
        if (isset($out['eventos'])) {
            $out['eventos'] = array_map(static fn(array $e): array => [
                'fecha' => $html($e['fecha']),
                'descripcion' => $html($e['descripcion']),
            ], $out['eventos']);
        }
        if ($danadas || self::$corruptos > 0) {
            return [null, [self::error_danado($danadas, self::$corruptos > 0)]];
        }
        return [$out, []];
    }

    /**
     * Valida una pregunta: enunciado, cuatro opciones distintas, clave valida y retroalimentacion.
     * No toca evidencia_id ni tipo_errores: los valida el orquestador contra los catalogos reales.
     *
     * @param mixed $raw
     * @param bool $formulas Ver validar_bloque().
     * @return array [array|null normalizada, string[] errores]
     */
    public static function validar_pregunta($raw, bool $formulas = false): array {
        if (!is_array($raw)) {
            return [null, ['no es un objeto']];
        }
        self::$corruptos = 0;

        $errores = [];
        $danadas = [];
        $texto = static function ($value) use ($formulas, &$danadas): string {
            $text = self::texto_largo($value);
            $danadas = array_merge($danadas, self::palabras_danadas($text));
            return $formulas ? self::formulas($text) : $text;
        };
        $enunciado = $texto($raw['enunciado'] ?? '');
        if ($enunciado === '') {
            $errores[] = 'enunciado vacio';
        }

        $opciones = [];
        $vistas = [];
        foreach (self::LETRAS as $letra) {
            $opcion = $texto($raw['opciones'][$letra] ?? '');
            if ($opcion === '') {
                $errores[] = "la opcion {$letra} esta vacia";
            }
            $clave = \core_text::strtolower($opcion);
            if ($opcion !== '' && isset($vistas[$clave])) {
                $errores[] = "las opciones {$vistas[$clave]} y {$letra} son iguales";
            }
            $vistas[$clave] = $letra;
            $opciones[$letra] = $opcion;
        }

        $correcta = strtoupper(trim((string) ($raw['respuesta_correcta'] ?? '')));
        if (!in_array($correcta, self::LETRAS, true)) {
            $errores[] = 'respuesta_correcta no es A, B, C o D';
        }

        $retro = $texto($raw['retroalimentacion'] ?? '');
        if ($retro === '') {
            $errores[] = 'retroalimentacion vacia';
        }
        if ($danadas || self::$corruptos > 0) {
            $errores[] = self::error_danado($danadas, self::$corruptos > 0);
        }

        if ($errores) {
            return [null, $errores];
        }

        $tipoerrores = [];
        foreach (self::LETRAS as $letra) {
            $tipoerrores[$letra] = trim((string) ($raw['tipo_errores'][$letra] ?? ''));
        }

        return [[
            'evidencia_id' => (int) ($raw['evidencia_id'] ?? 0),
            'enunciado' => $enunciado,
            'opciones' => $opciones,
            'respuesta_correcta' => $correcta,
            'retroalimentacion' => $retro,
            'tipo_errores' => $tipoerrores,
        ], []];
    }

    // --- Contratos -------------------------------------------------------------

    /**
     * @param mixed $tabla
     * @param array $limites
     * @return array [array|null, string[]]
     */
    private static function validar_tabla($tabla, array $limites): array {
        if (!is_array($tabla)) {
            return [null, ['falta el objeto tabla']];
        }

        $columnas = self::lista_texto($tabla['columnas'] ?? null, 60);
        if (count($columnas) < $limites['min_columnas'] || count($columnas) > $limites['max_columnas']) {
            return [null, ['la tabla necesita entre ' . $limites['min_columnas'] . ' y ' . $limites['max_columnas']
                . ' columnas con encabezado']];
        }

        $filas = [];
        foreach (is_array($tabla['filas'] ?? null) ? $tabla['filas'] : [] as $i => $fila) {
            if (!is_array($fila) || count($fila) !== count($columnas)) {
                $celdas = is_array($fila) ? count($fila) : 0;
                return [null, ['la fila ' . ($i + 1) . " tiene {$celdas} celdas y hay " . count($columnas) . ' columnas']];
            }
            $filas[] = array_map(static fn($celda): string => self::texto($celda, 120), array_values($fila));
        }
        if (count($filas) < $limites['min_filas'] || count($filas) > $limites['max_filas'] + 4) {
            return [null, ['la tabla necesita entre ' . $limites['min_filas'] . ' y ' . $limites['max_filas'] . ' filas']];
        }

        return [['columnas' => $columnas, 'filas' => $filas], []];
    }

    /**
     * @param string $recurso
     * @param mixed $grafico
     * @param array $limites
     * @return array [array|null, string[]]
     */
    private static function validar_grafico(string $recurso, $grafico, array $limites): array {
        if (!is_array($grafico)) {
            return [null, ['falta el objeto grafico']];
        }

        $etiquetas = self::lista_texto($grafico['etiquetas'] ?? null, 60);
        if (count($etiquetas) < $limites['min_etiquetas']) {
            return [null, ['el grafico necesita al menos ' . $limites['min_etiquetas'] . ' etiquetas']];
        }
        // Tolerancia de 2 etiquetas de mas, salvo en torta/dona/area polar: cada categoria lleva un color de la paleta
        // validada (8 en total) y mas categorias que las pedidas volvian ilegible el grafico.
        $tolerancia = empty($limites['no_negativos']) ? 2 : 0;
        if (count($etiquetas) > $limites['max_etiquetas'] + $tolerancia) {
            return [null, ['el grafico tiene demasiadas etiquetas (maximo ' . $limites['max_etiquetas'] . ')']];
        }

        $rawseries = is_array($grafico['series'] ?? null) ? array_values($grafico['series']) : [];
        if (count($rawseries) < $limites['min_series']) {
            return [null, ['el grafico necesita al menos ' . $limites['min_series'] . ' serie(s)']];
        }
        $rawseries = array_slice($rawseries, 0, $limites['max_series']);

        $series = [];
        foreach ($rawseries as $i => $serie) {
            $nombre = is_array($serie) ? self::texto($serie['nombre'] ?? '', 60) : '';
            $datos = is_array($serie) ? self::lista_numeros($serie['datos'] ?? null) : null;
            $nombre = $nombre !== '' ? $nombre : 'Serie ' . ($i + 1);

            if ($datos === null) {
                return [null, ["la serie '{$nombre}' tiene valores que no son numeros"]];
            }
            if (count($datos) !== count($etiquetas)) {
                return [null, ["la serie '{$nombre}' tiene " . count($datos) . ' valores y hay '
                    . count($etiquetas) . ' etiquetas']];
            }
            if (!empty($limites['no_negativos']) && min($datos) < 0) {
                return [null, ["la serie '{$nombre}' tiene valores negativos y este grafico no los admite"]];
            }

            $tipo = is_array($serie) ? strtolower(trim((string) ($serie['tipo'] ?? ''))) : '';
            $series[] = ['nombre' => $nombre, 'datos' => $datos, 'tipo' => in_array($tipo, ['barras', 'linea'], true) ? $tipo : ''];
        }

        if (!empty($limites['no_negativos']) && array_sum(array_map('array_sum', array_column($series, 'datos'))) <= 0) {
            return [null, ['los valores del grafico deben sumar mas de cero']];
        }

        if (!empty($limites['requiere_tipo'])) {
            $sintipo = array_filter($series, static fn(array $s): bool => $s['tipo'] === '');
            if (count($sintipo) === count($series)) {
                // Sin ningun tipo: la primera serie son barras y las demas lineas.
                foreach ($series as $i => $s) {
                    $series[$i]['tipo'] = $i === 0 ? 'barras' : 'linea';
                }
            } else if ($sintipo) {
                return [null, ["cada serie del grafico combinado debe indicar tipo 'barras' o 'linea'"]];
            }
            $tipos = array_unique(array_column($series, 'tipo'));
            if (count($tipos) < 2) {
                return [null, ['el grafico combinado necesita al menos una serie de barras y una de linea']];
            }
        } else {
            foreach ($series as $i => $s) {
                unset($series[$i]['tipo']);
            }
        }

        return [[
            'etiquetas' => $etiquetas,
            'series' => array_values($series),
            'eje_x' => self::texto($grafico['eje_x'] ?? '', 80),
            'eje_y' => self::texto($grafico['eje_y'] ?? '', 80),
            'unidad' => self::texto($grafico['unidad'] ?? '', 40),
        ], []];
    }

    /**
     * @param mixed $puntos
     * @param array $limites
     * @return array [array|null, string[]]
     */
    private static function validar_puntos($puntos, array $limites): array {
        if (!is_array($puntos)) {
            return [null, ['falta el objeto puntos']];
        }

        $rawseries = is_array($puntos['series'] ?? null) ? array_values($puntos['series']) : [];
        if (count($rawseries) < $limites['min_series']) {
            return [null, ['el grafico necesita al menos ' . $limites['min_series'] . ' serie(s) de puntos']];
        }
        $rawseries = array_slice($rawseries, 0, $limites['max_series']);

        $series = [];
        foreach ($rawseries as $i => $serie) {
            $nombre = is_array($serie) ? self::texto($serie['nombre'] ?? '', 60) : '';
            $nombre = $nombre !== '' ? $nombre : 'Serie ' . ($i + 1);
            $rawpuntos = is_array($serie) && is_array($serie['puntos'] ?? null) ? array_values($serie['puntos']) : [];

            if (count($rawpuntos) < $limites['min_puntos']) {
                return [null, ["la serie '{$nombre}' necesita al menos " . $limites['min_puntos'] . ' puntos']];
            }
            $rawpuntos = array_slice($rawpuntos, 0, $limites['max_puntos']);

            $lista = [];
            foreach ($rawpuntos as $p) {
                $x = is_array($p) ? self::numero($p['x'] ?? null) : null;
                $y = is_array($p) ? self::numero($p['y'] ?? null) : null;
                if ($x === null || $y === null) {
                    return [null, ["la serie '{$nombre}' tiene puntos sin coordenadas numericas"]];
                }
                $punto = ['x' => $x, 'y' => $y];
                if (!empty($limites['requiere_r'])) {
                    $r = self::numero($p['r'] ?? null);
                    if ($r === null || $r <= 0) {
                        return [null, ["la serie '{$nombre}' tiene burbujas sin tamano 'r' positivo"]];
                    }
                    $punto['r'] = $r;
                }
                $lista[] = $punto;
            }
            $series[] = ['nombre' => $nombre, 'puntos' => $lista];
        }

        return [[
            'series' => $series,
            'eje_x' => self::texto($puntos['eje_x'] ?? '', 80),
            'eje_y' => self::texto($puntos['eje_y'] ?? '', 80),
        ], []];
    }

    /**
     * @param mixed $eventos
     * @param array $limites
     * @return array [array|null, string[]]
     */
    private static function validar_eventos($eventos, array $limites): array {
        $lista = [];
        foreach (is_array($eventos) ? $eventos : [] as $e) {
            $fecha = is_array($e) ? self::texto($e['fecha'] ?? '', 60) : '';
            $descripcion = is_array($e) ? self::texto($e['descripcion'] ?? '', 300) : '';
            if ($fecha === '' || $descripcion === '') {
                return [null, ['cada evento de la linea de tiempo necesita fecha y descripcion']];
            }
            $lista[] = ['fecha' => $fecha, 'descripcion' => $descripcion];
        }
        if (count($lista) < $limites['min_eventos'] || count($lista) > $limites['max_eventos'] + 4) {
            return [null, ['la linea de tiempo necesita entre ' . $limites['min_eventos'] . ' y '
                . $limites['max_eventos'] . ' eventos']];
        }
        return [$lista, []];
    }

    /**
     * @param mixed $codigo
     * @param array $limites
     * @return array [array|null, string[]]
     */
    private static function validar_codigo($codigo, array $limites): array {
        if (!is_array($codigo)) {
            return [null, ['falta el objeto codigo']];
        }
        $fuente = str_replace(["\r\n", "\r"], "\n", rtrim((string) ($codigo['codigo'] ?? '')));
        $lineas = $fuente === '' ? 0 : substr_count($fuente, "\n") + 1;
        if ($lineas < $limites['min_lineas'] || $lineas > $limites['max_lineas'] + 20) {
            return [null, ["el fragmento de codigo tiene {$lineas} lineas y debe tener entre "
                . $limites['min_lineas'] . ' y ' . $limites['max_lineas']]];
        }
        $lenguaje = self::texto($codigo['lenguaje'] ?? '', 30);
        return [['lenguaje' => $lenguaje !== '' ? $lenguaje : 'texto', 'codigo' => $fuente], []];
    }

    /**
     * @param mixed $venn
     * @param array $limites
     * @return array [array|null, string[]]
     */
    private static function validar_venn($venn, array $limites): array {
        if (!is_array($venn)) {
            return [null, ['falta el objeto venn']];
        }

        $conjuntos = self::lista_texto($venn['conjuntos'] ?? null, 40);
        if (count($conjuntos) !== count(array_unique(array_map([\core_text::class, 'strtolower'], $conjuntos)))) {
            return [null, ['los conjuntos del diagrama de Venn deben tener nombres distintos']];
        }
        if (count($conjuntos) < $limites['min_conjuntos'] || count($conjuntos) > $limites['max_conjuntos']) {
            return [null, ['el diagrama de Venn necesita 2 o 3 conjuntos']];
        }

        $lookup = [];
        foreach ($conjuntos as $nombre) {
            $lookup[\core_text::strtolower($nombre)] = $nombre;
        }

        $regiones = [];
        $vistas = [];
        foreach (is_array($venn['regiones'] ?? null) ? $venn['regiones'] : [] as $region) {
            $miembros = [];
            foreach (is_array($region) && is_array($region['conjuntos'] ?? null) ? $region['conjuntos'] : [] as $nombre) {
                $clave = \core_text::strtolower(self::texto($nombre, 40));
                if (!isset($lookup[$clave])) {
                    return [null, ["una region del diagrama de Venn nombra un conjunto que no existe: '"
                        . self::texto($nombre, 40) . "'"]];
                }
                $miembros[$lookup[$clave]] = true;
            }
            $valor = is_array($region) ? self::texto($region['valor'] ?? '', 40) : '';
            if (empty($miembros) || $valor === '') {
                return [null, ['cada region del diagrama de Venn necesita conjuntos y un valor']];
            }
            // Orden de los conjuntos del diagrama, para que la region se identifique de una sola forma.
            $ordenados = array_values(array_filter($conjuntos, static fn(string $c): bool => isset($miembros[$c])));
            $id = implode('|', $ordenados);
            if (isset($vistas[$id])) {
                continue;
            }
            $vistas[$id] = true;
            $regiones[] = ['conjuntos' => $ordenados, 'valor' => $valor];
        }
        if (count($regiones) < $limites['min_regiones']) {
            return [null, ['el diagrama de Venn necesita al menos ' . $limites['min_regiones'] . ' regiones']];
        }

        return [['conjuntos' => $conjuntos, 'regiones' => $regiones], []];
    }

    // --- Utilidades ------------------------------------------------------------------

    /**
     * Palabras con una letra cambiada por un digito ("promoci3n", "inter3s", "3cu3l" por "cual" con tilde y signo
     * de apertura). Se vio en un intento real: el modelo cambio por un "3" TODAS las letras con tilde y los signos de
     * apertura de algunos enunciados. No se puede reparar con certeza (el digito puede ser cualquier vocal con
     * tilde), asi que la pregunta se rechaza y el bloque se pide de nuevo con la correccion.
     *
     * Cuenta como danada una palabra con un digito entre una letra y una minuscula. Para no rechazar nombres
     * tecnicos legitimos (log4j, utf8mb4, md5sum) el texto se da por danado solo si tiene dos o mas palabras asi, una
     * terminada como "ci3n"/"si3n", o una y ninguna letra con tilde en un texto de 40 o mas caracteres (un texto en
     * espanol de ese largo casi siempre lleva alguna).
     *
     * @param string $text
     * @return string[] Palabras danadas; vacio si el texto esta bien.
     */
    private static function palabras_danadas(string $text): array {
        if (!preg_match('/\p{L}\d\p{Ll}/u', $text)) {
            return [];
        }
        preg_match_all('/(?<![\p{L}\d])[\p{L}\d]*\p{L}\d\p{Ll}[\p{L}\d]*/u', $text, $m);
        $palabras = array_values(array_filter($m[0], static fn(string $w): bool => \core_text::strlen($w) >= 4
            && !preg_match('/^(log4j|utf8mb4|utf8|md5sum|sha\d+sum|web3js)$/i', $w)));
        if (empty($palabras)) {
            return [];
        }
        $acentos = '/[\x{e1}\x{e9}\x{ed}\x{f3}\x{fa}\x{f1}\x{c1}\x{c9}\x{cd}\x{d3}\x{da}\x{d1}\x{bf}\x{a1}]/u';
        $fuerte = (bool) preg_grep('/[cs]i\dn$/i', $palabras);
        if (count($palabras) >= 2 || $fuerte || (!preg_match($acentos, $text) && \core_text::strlen($text) >= 40)) {
            return $palabras;
        }
        return [];
    }

    /**
     * @param string[] $palabras Resultado de palabras_danadas().
     * @param bool $controles Si ademas habia caracteres de control en lugar de letras (ver reparar_codificacion()).
     * @return string Error para la correccion que se le devuelve al modelo.
     */
    private static function error_danado(array $palabras, bool $controles = false): string {
        $detalle = empty($palabras) ? '' : ' (' . implode(', ', array_slice(array_unique($palabras), 0, 6)) . ')';
        return 'texto danado, con letras cambiadas por numeros' . ($controles ? ' o por caracteres de control invisibles' : '')
            . $detalle . ': escribe las palabras completas con sus tildes y signos de apertura, sin secuencias \\u0000';
    }

    /**
     * Texto de una linea, sin etiquetas, recortado.
     *
     * @param mixed $value
     * @param int $max
     * @return string
     */
    private static function texto($value, int $max): string {
        if (is_array($value) || is_object($value)) {
            return '';
        }
        $text = trim(preg_replace('/\s+/u', ' ', self::sin_etiquetas(self::reparar_codificacion((string) $value))));
        return \core_text::substr($text, 0, $max);
    }

    /**
     * Texto de varias lineas (parrafos), sin etiquetas HTML. Conserva los saltos de linea.
     *
     * @param mixed $value
     * @return string
     */
    private static function texto_largo($value): string {
        if (is_array($value) || is_object($value)) {
            return '';
        }
        $text = str_replace(["\r\n", "\r"], "\n", self::sin_etiquetas(self::reparar_codificacion((string) $value)));
        $text = preg_replace("/[ \t]+/u", ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

    /**
     * Limpieza comun de un texto que devuelve la IA: repara la codificacion rota y quita las etiquetas HTML conocidas
     * (ver reparar_codificacion() y sin_etiquetas()). La usan tambien las propuestas de diseno (exam_blueprint).
     *
     * @param string $text
     * @return string
     */
    public static function limpiar(string $text): string {
        return self::sin_etiquetas(self::reparar_codificacion($text));
    }

    /**
     * Repara la codificacion rota que a veces devuelve el modelo: letras acentuadas y signos escritos como entidades
     * HTML ("D&#xed;as"), como bytes codificados con porcentaje ("Vacunaci%f3n" por "Vacunacion" con tilde, "%bf" por
     * el signo de apertura de la interrogacion, "%ef%bf%bd" por un caracter de reemplazo), como secuencias de
     * escape escritas como texto o como macros de LaTeX. Se vio en pruebas reales, en titulos, unidades, ejes y
     * enunciados de un mismo intento, y es un dano del texto, no algo que un reintento arregle siempre.
     *
     * Solo decodifica bytes de 0xA0 a 0xFF (Latin-1) y secuencias UTF-8 validas: un "%" seguido de espacio o de
     * cualquier cosa que no sea un byte alto (el "25%" de un porcentaje) no se toca. El caracter de reemplazo
     * U+FFFD (dato perdido) se elimina.
     *
     * @param string $text
     * @return string
     */
    private static function reparar_codificacion(string $text): string {
        // Caracteres de control (NUL, U+0019...) en lugar de letras: el modelo, en modo JSON, a veces escribe \u0000 donde iba
        // una letra con tilde ("priorizaci\u0000n", "\u0019C\u0000mo"). El caracter original no se puede adivinar, y uno solo
        // de esos caracteres hacia fallar TODO el intento (el servicio web de Moodle rechaza una respuesta con controles:
        // "Invalid external api response"). Aqui se quitan siempre (tambien al mostrar texto ya guardado) y se cuentan para
        // que validar_estimulo() y validar_pregunta() rechacen el texto y se pida de nuevo, en vez de guardar palabras mochas.
        if (preg_match(self::CONTROLES, $text)) {
            self::$corruptos++;
            $text = preg_replace(self::CONTROLES, '', $text);
        }
        if (preg_match('/[\x{80}-\x{9F}]/u', $text)) {
            self::$corruptos++;
            $text = preg_replace('/[\x{80}-\x{9F}]/u', '', $text);
        }
        // Entidades HTML (&#xed;, &#237;, &iacute;, &amp;): el texto se guarda como texto plano y se escapa al
        // mostrarse, asi que una entidad que traiga el modelo saldria literal ("D&#xed;as") en pantalla y en los
        // rotulos de los graficos, que se dibujan en un canvas.
        if (strpos($text, '&') !== false) {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (strpos($text, '%') !== false) {
            $text = preg_replace_callback('/%[c-fC-F][0-9a-fA-F](?:%[89abAB][0-9a-fA-F])+/', static function (array $m): string {
                $decoded = rawurldecode($m[0]);
                return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $m[0];
            }, $text);
            $text = preg_replace_callback('/%([a-fA-F][0-9a-fA-F])/', static function (array $m): string {
                return mb_convert_encoding(chr(hexdec($m[1])), 'UTF-8', 'ISO-8859-1');
            }, $text);
        }
        // Secuencias barra invertida + u + 4 digitos hexadecimales escritas como texto (el modelo escapo dos veces): se
        // vuelven el caracter que representan. El patron se arma con preg_quote() para no contar barras invertidas.
        // Con una o varias barras delante ("\\u00f3" escapado dos veces dejaba "\" + la letra en pantalla).
        $backslash = '\\';
        if (strpos($text, $backslash . 'u') !== false) {
            $text = preg_replace_callback('/' . preg_quote($backslash, '/') . '+u([0-9a-fA-F]{4})/', static function (array $m): string {
                $code = hexdec($m[1]);
                return ($code >= 0xD800 && $code <= 0xDFFF) ? $m[0] : mb_chr($code, 'UTF-8');
            }, $text);
        }
        $text = self::reparar_acentos_latex(str_replace("\u{FFFD}", '', $text));
        // Una barra invertida delante de una letra con tilde o de un signo de apertura (una barra y luego el signo de
        // apertura de interrogacion, que se vio en enunciados reales) no significa nada ni en espanol ni en LaTeX: se
        // quita.
        if (strpos($text, $backslash) !== false) {
            $text = preg_replace('/' . preg_quote($backslash, '/') . '+(?=[^\x00-\x7F])/u', '', $text);
        }
        return $text;
    }

    /**
     * Los acentos escritos como macros de LaTeX en el texto normal (alimentaci\'{o}n, ma\~nana, cu\'al) se vuelven
     * la letra acentuada. El modelo lo hace cuando el agente tiene habilitadas las formulas y confunde "escribir
     * con LaTeX" con "escapar las tildes". Los segmentos de formulas (entre \( \), \[ \] o $$ $$) no se tocan.
     *
     * @param string $text
     * @return string
     */
    private static function reparar_acentos_latex(string $text): string {
        $bs = '\\';
        if (strpos($text, $bs) === false) {
            return $text;
        }

        static $map = null;
        if ($map === null) {
            $map = [
                "'" => ['a' => "\u{e1}", 'e' => "\u{e9}", 'i' => "\u{ed}", 'o' => "\u{f3}", 'u' => "\u{fa}",
                    'A' => "\u{c1}", 'E' => "\u{c9}", 'I' => "\u{cd}", 'O' => "\u{d3}", 'U' => "\u{da}"],
                '`' => ['a' => "\u{e0}", 'e' => "\u{e8}", 'i' => "\u{ec}", 'o' => "\u{f2}", 'u' => "\u{f9}",
                    'A' => "\u{c0}", 'E' => "\u{c8}", 'I' => "\u{cc}", 'O' => "\u{d2}", 'U' => "\u{d9}"],
                '^' => ['a' => "\u{e2}", 'e' => "\u{ea}", 'i' => "\u{ee}", 'o' => "\u{f4}", 'u' => "\u{fb}",
                    'A' => "\u{c2}", 'E' => "\u{ca}", 'I' => "\u{ce}", 'O' => "\u{d4}", 'U' => "\u{db}"],
                '"' => ['a' => "\u{e4}", 'e' => "\u{eb}", 'i' => "\u{ef}", 'o' => "\u{f6}", 'u' => "\u{fc}",
                    'A' => "\u{c4}", 'E' => "\u{cb}", 'I' => "\u{cf}", 'O' => "\u{d6}", 'U' => "\u{dc}"],
                '~' => ['n' => "\u{f1}", 'N' => "\u{d1}", 'a' => "\u{e3}", 'o' => "\u{f5}", 'A' => "\u{c3}", 'O' => "\u{d5}"],
            ];
        }

        // Los elementos de posicion impar son los segmentos de matematica capturados: se dejan tal cual. Los patrones
        // se arman con preg_quote() (delimitador #) para no depender de contar barras invertidas.
        $q = static fn(string $literal): string => preg_quote($literal, '#');
        $math = '(' . $q($bs . '(') . '.*?' . $q($bs . ')') . '|' . $q($bs . '[') . '.*?' . $q($bs . ']') . '|\$\$.*?\$\$)';
        $parts = preg_split('#' . $math . '#s', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $accent = '#' . $q($bs) . '([\'`^"~])\s*(?:\{\s*' . $q($bs) . '?([a-zA-Z])\s*\}|' . $q($bs) . '?([a-zA-Z]))#';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue;
            }
            $parts[$i] = preg_replace_callback(
                $accent,
                static function (array $m) use ($map): string {
                    $letter = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
                    return $map[$m[1]][$letter] ?? $m[0];
                },
                $part
            );
        }
        return implode('', $parts);
    }

    /**
     * Deja las formulas del texto listas para MathJax (delimitadores \( \) y \[ \]). Repara lo que el modelo hace mal
     * con LaTeX y que en pantalla salia como codigo suelto ("(\$120.000 \times 0,15)" en las opciones), como una
     * formula rota o como una formula mas ancha que la pantalla:
     *  - barras invertidas duplicadas (\\times, \\( ...): se dejan sencillas;
     *  - delimitadores mal puestos: una formula dentro de otra (\( \frac{\( a \)}{b} \)) se deja con un solo par y una
     *    fraccion partida por un \) (\frac \){...}{...}, dano que dejo una version anterior de esta misma reparacion en
     *    intentos ya guardados) se vuelve a armar;
     *  - $...$ con comandos de LaTeX adentro: se cambia por \( \) (el "$120.000" de un precio no se toca);
     *  - comandos de LaTeX o potencias ("(1 + 0,02)^12") sin delimitadores: la expresion completa, con sus llaves
     *    anidadas (\frac{\text{A}}{\text{B}}), se envuelve en \( \) (una opcion que es solo la expresion queda entera
     *    dentro de una formula);
     *  - prosa dentro de una formula (\( \text{Asume que el costo...} \)): MathJax no parte una formula en lineas, asi
     *    que una frase ahi adentro se salia de la pantalla. Una formula que es solo texto vuelve a ser texto, y una
     *    frase de tres o mas palabras al nivel superior de una formula con matematica se saca de ella. Nunca se saca
     *    de dentro de llaves (una fraccion con nombres, \frac{\text{A B C}}{\text{D E F}}, es una formula valida);
     *  - dentro de una formula "%" y "$" se escapan (un "%" suelto es un comentario de TeX y borra el resto), la coma
     *    decimal va entre llaves y un exponente de varias cifras entre llaves; fuera de ella "\%" y "\$" vuelven a
     *    ser "%" y "$", y "0{,}4" (la coma decimal de LaTeX, que el modelo copia al texto normal) vuelve a ser "0,4".
     * Idempotente: aplicarla dos veces da lo mismo que una. Solo para competencias con formulas (el llamador lo
     * decide). Se aplica al guardar el texto y al mostrarlo (los intentos ya generados tambien se arreglan).
     *
     * @param string $text
     * @return string
     */
    public static function formulas(string $text): string {
        $bs = '\\';
        if (strpos($text, $bs) === false && strpos($text, '$') === false && strpos($text, '^') === false
                && strpos($text, '{,}') === false) {
            return $text;
        }
        $q = static fn(string $literal): string => preg_quote($literal, '#');

        // 1) Barras duplicadas delante de un comando, un delimitador o un simbolo escapado.
        $double = '#' . $q($bs . $bs) . '(?=[A-Za-z()\[\]%$&_{}\#,;:!|])#';
        for ($i = 0; $i < 3 && preg_match($double, $text); $i++) {
            $text = preg_replace_callback($double, static fn(array $m): string => '\\', $text);
        }

        // 2) Delimitadores mal puestos (antes de separar el texto en formulas y prosa).
        $text = self::limpiar_delimitadores(self::reparar_fracciones_rotas($text));

        $math = '(' . $q($bs . '(') . '.*?' . $q($bs . ')') . '|' . $q($bs . '[') . '.*?' . $q($bs . ']') . '|\$\$.*?\$\$)';
        $split = static fn(string $t): array => preg_split('#' . $math . '#s', $t, -1, PREG_SPLIT_DELIM_CAPTURE);

        // 3) Fuera de las formulas: $...$ con LaTeX, comandos sueltos y potencias sueltas.
        $macros = 'times|cdot|div|pm|mp|leq|geq|le|ge|neq|ne|approx|frac|dfrac|tfrac|sqrt|sum|prod|int|pi|alpha|beta|gamma|delta|'
            . 'theta|lambda|mu|sigma|omega|Delta|Sigma|Omega|infty|rightarrow|leftarrow|to|cdots|ldots|overline|bar|hat|text|'
            . 'mathrm|left|right|log|ln|sin|cos|tan|lim|binom|circ|angle|perp|parallel|subset|cup|cap|in|notin|forall|exists';
        $single = '#(?<![\\\\$])\$([^$\n]{1,200}?)\$(?!\d)#';
        // Una letra suelta cuenta como variable si es consonante, o si es vocal (o "y") pegada a un operador: asi
        // las palabras "a", "o", "y" del espanol no se meten en la formula.
        $ops = '-+*\/=<>^_';
        // \p{L} y no [A-Za-z] al revisar los vecinos: la "n" final de "ecuacion" con tilde no es una variable.
        $letra = '(?<!\p{L})(?:[b-df-hj-np-tv-xzB-DF-HJ-NP-TV-XZ]|[aeiouyAEIOUY](?=\s?[' . $ops . ')\]])'
            . '|(?<=[' . $ops . '(\[])[aeiouyAEIOUY]|(?<=[' . $ops . '(\[] )[aeiouyAEIOUY])(?!\p{L})';
        // Un grupo de llaves puede llevar otros grupos adentro (\frac{\text{A}}{\text{B}}): sin la recursion la
        // expresion se cortaba en la primera llave anidada y quedaba envuelta en pedazos.
        $grupo = '(?(DEFINE)(?<g>\{(?:[^{}]++|(?&g))*+\}))';
        $token = '(?:' . $q($bs) . '[a-zA-Z]+(?:(?&g))*|' . $q($bs) . '[$%&\#_{}]|\d+(?:[.,]\d+)*|' . $letra
            . '|[' . $ops . '()\[\]|!\x{00d7}\x{00f7}\x{00b7}\x{2212}\x{2264}\x{2265}\x{2260}\x{00b1}]|(?&g))';
        $run = '#' . $grupo . $token . '(?:[ ]?' . $token . ')*#u';
        $hasmacro = '#' . $q($bs) . '(?:' . $macros . ')(?![A-Za-z])#';
        $haspower = '#[\w)\]}]\^\s*[\d{(A-Za-z]#';

        $parts = $split($text);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || $part === '') {
                continue;
            }
            $parts[$i] = preg_replace_callback($single, static function (array $m) use ($bs, $hasmacro): string {
                return (preg_match($hasmacro, $m[1]) || preg_match('#[\^_]\{?#', $m[1])) ? $bs . '( ' . trim($m[1]) . ' ' . $bs . ')' : $m[0];
            }, $part);
        }
        $text = implode('', $parts);

        // Comandos de LaTeX sueltos: se envuelve la expresion completa (se vuelve a separar: lo anterior creo formulas).
        $parts = $split($text);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || $part === '') {
                continue;
            }
            if (strpos($part, $bs) !== false || strpos($part, '^') !== false) {
                $part = preg_replace_callback($run, static function (array $m) use ($bs, $hasmacro, $haspower): string {
                    if (!preg_match($hasmacro, $m[0]) && !preg_match($haspower, $m[0])) {
                        return $m[0];
                    }
                    // Las palabras sueltas del espanol (a, e, o, u, y) que quedaron pegadas al borde no son parte de la formula.
                    $expr = $m[0];
                    $lead = '';
                    $tail = '';
                    if (preg_match('#^([aeouyAEOUY]\s+)+#', $expr, $mm)) {
                        $lead = $mm[0];
                        $expr = substr($expr, strlen($lead));
                    }
                    if (preg_match('#(\s+[aeouyAEOUY])+$#', $expr, $mm)) {
                        $tail = $mm[0];
                        $expr = substr($expr, 0, -strlen($tail));
                    }
                    // Una apertura al final o un cierre al inicio es de la frase ("= 60,5 (que representa..."), no de la
                    // expresion.
                    if (preg_match('#[\s(\[]+$#', $expr, $mm)) {
                        $tail = $mm[0] . $tail;
                        $expr = substr($expr, 0, -strlen($mm[0]));
                    }
                    if (preg_match('#^[\s)\]]+#', $expr, $mm)) {
                        $lead .= $mm[0];
                        $expr = substr($expr, strlen($mm[0]));
                    }
                    // Una expresion con parentesis o corchetes sin cerrar quedo cortada (la frase siguio con una
                    // palabra): envolverla dejaria una formula rota, asi que se deja como texto.
                    if ($expr === '' || (!preg_match($hasmacro, $expr) && !preg_match($haspower, $expr))
                            || substr_count($expr, '(') !== substr_count($expr, ')')
                            || substr_count($expr, '[') !== substr_count($expr, ']')) {
                        return $m[0];
                    }
                    return $lead . $bs . '( ' . $expr . ' ' . $bs . ')' . $tail;
                }, $part);
            }
            $parts[$i] = $part;
        }
        $text = implode('', $parts);

        // 4) Prosa dentro de las formulas (despues de envolver: una opcion suelta tambien pasa por aqui).
        if (strpos($text, $bs . 'text') !== false || strpos($text, $bs . 'mbox') !== false || strpos($text, $bs . 'mathrm') !== false) {
            $parts = $split($text);
            foreach ($parts as $i => $part) {
                if ($i % 2 === 1) {
                    $parts[$i] = self::prosa_fuera_de_formula($part);
                }
            }
            $text = implode('', $parts);
        }

        // 5) Dentro de una formula se escapan "%" y "$"; fuera, "\%" y "\$" vuelven a ser texto normal.
        $parts = $split($text);
        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }
            if ($i % 2 === 1) {
                if (strpos($part, $bs . '(') === 0 || strpos($part, $bs . '[') === 0) {
                    $part = preg_replace('#(?<!' . $q($bs) . ')([%$])#', '\\\\$1', $part);
                    // Coma decimal: "0,15" dentro de una formula se dibuja con espacio ("0, 15") si no va entre llaves.
                    $part = preg_replace('#(\d),(?=\d)#', '$1{,}', $part);
                    // Exponente o subindice de varias cifras sin llaves: "^12" se dibujaria como "^1" seguido de "2".
                    $part = preg_replace('#([\^_])(\d{2,})#', '$1{$2}', $part);
                    $part = self::palabras_en_formula($part);
                }
            } else {
                $part = preg_replace('#' . $q($bs) . '([%$])#', '$1', $part);
                $part = preg_replace('#(?<=\d)\{,\}(?=\d)#', ',', $part);
            }
            $parts[$i] = $part;
        }
        return implode('', $parts);
    }

    /**
     * Vuelve a armar una fraccion que una version anterior de formulas() partio con un \) ("\frac \){\( \text{A} \)}
     * {\( \text{B} \)}", que salia en pantalla como "\frac" suelto y llaves): \frac{\text{A}}{\text{B}}. Lo que
     * queda abierto despues lo cierra limpiar_delimitadores().
     *
     * @param string $text
     * @return string
     */
    private static function reparar_fracciones_rotas(string $text): string {
        $bs = '\\';
        if (strpos($text, $bs . ')') === false) {
            return $text;
        }
        $q = static fn(string $literal): string => preg_quote($literal, '#');
        $abre = $q($bs . '(');
        $cierra = $q($bs . ')');
        $arg = '(?:' . $abre . '\s*)?(.+?)\s*' . $cierra . '\s*\}';
        $re = '#(' . $q($bs) . '(?:d|t)?frac)\s*' . $cierra . '\s*\{\s*' . $arg . '\s*\{\s*' . $arg . '#s';
        return preg_replace($re, '$1{$2}{$3}', $text);
    }

    /**
     * Deja cada formula con un solo par de delimitadores bien cerrado: los delimitadores que aparecen dentro de otra
     * formula (el modelo envuelve cada pedazo: \( \frac{\( a \)}{\( b \)} \)) se descartan, un \) o un \] suelto
     * (sin formula abierta) se descarta, las llaves que quedaron sin cerrar dentro de una formula se cierran y una
     * formula que quedo abierta al final del texto se cierra. Un texto bien formado no cambia.
     *
     * @param string $text
     * @return string
     */
    private static function limpiar_delimitadores(string $text): string {
        $bs = '\\';
        if (strpos($text, $bs . '(') === false && strpos($text, $bs . ')') === false
                && strpos($text, $bs . '[') === false && strpos($text, $bs . ']') === false) {
            return $text;
        }
        $out = '';
        $cierre = null;
        $llaves = 0;
        $anidados = 0;
        $largo = strlen($text);
        for ($i = 0; $i < $largo; $i++) {
            $c = $text[$i];
            if ($c !== $bs || $i + 1 >= $largo) {
                if ($cierre !== null) {
                    if ($c === '{') {
                        $llaves++;
                    } else if ($c === '}' && $llaves > 0) {
                        $llaves--;
                    }
                }
                $out .= $c;
                continue;
            }
            // La barra y el caracter que le sigue se consumen juntos: "\{", "\\" y "\$" no cuentan como llaves ni como
            // delimitadores.
            $d = $text[++$i];
            if ($d === '(' || $d === '[') {
                if ($cierre === null) {
                    $cierre = $d === '(' ? ')' : ']';
                    $llaves = 0;
                    $anidados = 0;
                    $out .= $bs . $d;
                } else {
                    $anidados++;
                    // Sin el espacio que le seguia: "{( a )}" queda "{a}".
                    while ($i + 1 < $largo && $text[$i + 1] === ' ') {
                        $i++;
                    }
                }
            } else if ($d === ')' || $d === ']') {
                if ($cierre === null) {
                    continue;
                }
                if ($anidados > 0) {
                    $anidados--;
                    $out = rtrim($out, ' ');
                } else if ($d === $cierre) {
                    if ($llaves > 0) {
                        $out = rtrim($out, ' ') . str_repeat('}', $llaves) . ' ';
                    }
                    $out .= $bs . $d;
                    $cierre = null;
                }
            } else {
                $out .= $bs . $d;
            }
        }
        if ($cierre !== null) {
            $out = $llaves > 0 ? rtrim($out, ' ') . str_repeat('}', $llaves) : $out;
            $out .= ' ' . $bs . $cierre;
        }
        return $out;
    }

    /**
     * Palabras usadas como variables dentro de una formula ("\( (consumo \times tarifa) \)"): MathJax dibuja cada
     * letra como una variable en cursiva y separada ("c o n s u m o"). Cada palabra de tres o mas letras que no es
     * un comando de LaTeX se envuelve en \text{} para que se lea como palabra. Lo que ya esta dentro de un \text{},
     * de un formato (\mathbf{...}) o del nombre de un entorno (\begin{aligned}) no se toca.
     *
     * @param string $formula Formula con sus delimitadores.
     * @return string
     */
    private static function palabras_en_formula(string $formula): string {
        if (!preg_match('/[A-Za-z\x{00c0}-\x{017f}]{3}/u', $formula)) {
            return $formula;
        }
        $bs = '\\';
        $q = static fn(string $literal): string => preg_quote($literal, '#');
        $grupos = '#(' . $q($bs) . '(?:text|mbox|textrm|textbf|textit|mathrm|mathbf|mathit|mathbb|mathcal|boldsymbol|'
            . 'operatorname|begin|end|color|label|tag)\s*\{[^{}]*\})#';
        $palabra = '#(?<![' . $q($bs) . 'A-Za-z\x{00c0}-\x{017f}])[A-Za-z\x{00c0}-\x{017f}]{3,}(?:' . $q($bs)
            . '?_[A-Za-z\x{00c0}-\x{017f}]+)*(?![A-Za-z\x{00c0}-\x{017f}])#u';
        $partes = preg_split($grupos, $formula, -1, PREG_SPLIT_DELIM_CAPTURE);
        $textos = '#^' . $q($bs) . '(?:text|mbox|textrm|textbf|textit)\s*\{#';
        foreach ($partes as $i => $parte) {
            if ($i % 2 === 0 && $parte !== '') {
                $partes[$i] = preg_replace_callback($palabra, static function (array $m) use ($bs): string {
                    // Dentro de \text{} MathJax escribe el guion bajo tal cual: con la barra ("\_") mostraba la barra.
                    return $bs . 'text{' . str_replace($bs . '_', '_', $m[0]) . '}';
                }, $parte);
            } else if ($i % 2 === 1 && preg_match($textos, $parte)) {
                // Lo mismo con el guion bajo que ya venia escapado; y un "%" no puede ir dentro de \text{} (la formula
                // se cortaba o el texto desaparecia): la frase se cierra antes del "%" y se abre despues.
                $parte = str_replace([$bs . '_', $bs . '%'], ['_', '}' . $bs . '%' . $bs . 'text{'], $parte);
                $partes[$i] = str_replace($bs . 'text{}', '', $parte);
            }
        }
        return implode('', $partes);
    }

    /**
     * Saca la prosa de una formula (ver formulas()). Una formula que es solo \text{...} (con puntuacion) vuelve a ser
     * texto normal; en una formula con matematica, cada \text{...} de tres o mas palabras se saca de la formula
     * (se cierra la formula antes de la frase y se abre de nuevo despues). Un \text{} corto ("km", "por mes") se
     * queda: es parte de la expresion. Solo se saca lo que esta al nivel superior: dentro de llaves (una fraccion),
     * de \left ... \right o de \begin ... \end partir la formula la dejaria rota.
     *
     * @param string $segment Formula completa con sus delimitadores (\( \) o \[ \]); $$ $$ se devuelve igual.
     * @return string
     */
    private static function prosa_fuera_de_formula(string $segment): string {
        $bs = '\\';
        $q = static fn(string $literal): string => preg_quote($literal, '#');
        $delims = '#^(' . $q($bs . '(') . '|' . $q($bs . '[') . ')(.*)(' . $q($bs . ')') . '|' . $q($bs . ']') . ')$#s';
        if (!preg_match($delims, $segment, $m)) {
            return $segment;
        }
        [, $open, $inner, $close] = $m;
        $textos = ['text', 'mbox', 'textrm', 'mathrm'];
        if (!preg_match('#' . $q($bs) . '(?:' . implode('|', $textos) . ')\s*\{#', $inner)) {
            return $segment;
        }

        // Se recorre la formula separando matematica ('m') y los \text{...} del nivel superior ('t').
        $piezas = [];
        $buffer = '';
        $llaves = 0;
        $entornos = 0;
        $largo = strlen($inner);
        for ($i = 0; $i < $largo;) {
            $c = $inner[$i];
            if ($c !== $bs) {
                $llaves += $c === '{' ? 1 : ($c === '}' && $llaves > 0 ? -1 : 0);
                $buffer .= $c;
                $i++;
                continue;
            }
            if (!preg_match('#\G' . $q($bs) . '([a-zA-Z]+|.)#s', $inner, $cm, 0, $i)) {
                $buffer .= $c;
                $i++;
                continue;
            }
            $nombre = $cm[1];
            $siguiente = $i + strlen($cm[0]);
            if ($nombre === 'left' || $nombre === 'begin') {
                $entornos++;
            } else if ($nombre === 'right' || $nombre === 'end') {
                $entornos = max(0, $entornos - 1);
            }
            if (in_array($nombre, $textos, true) && preg_match('#\G\s*\{#', $inner, $ab, 0, $siguiente)) {
                $inicio = $siguiente + strlen($ab[0]) - 1;
                $fin = self::cierre_de_llave($inner, $inicio);
                if ($fin !== null) {
                    $completo = substr($inner, $i, $fin - $i + 1);
                    if ($llaves === 0 && $entornos === 0) {
                        $piezas[] = ['m', $buffer, ''];
                        $piezas[] = ['t', substr($inner, $inicio + 1, $fin - $inicio - 1), $completo];
                        $buffer = '';
                    } else {
                        $buffer .= $completo;
                    }
                    $i = $fin + 1;
                    continue;
                }
            }
            $buffer .= $cm[0];
            $i = $siguiente;
        }
        $piezas[] = ['m', $buffer, ''];

        // Solo texto (y espacios de LaTeX o puntuacion): se devuelve el texto.
        $solotexto = true;
        $frases = [];
        foreach ($piezas as $p) {
            if ($p[0] === 't') {
                $frases[] = $p[1];
            } else if (trim(preg_replace('#' . $q($bs) . '[,;:! ]#', ' ', $p[1]), " \t\n.,;:") !== '') {
                $solotexto = false;
            }
        }
        if ($solotexto) {
            return $frases ? trim(preg_replace('/\s+/u', ' ', implode(' ', $frases))) : $segment;
        }

        $formula = static function (string $matematica) use ($open, $close): string {
            return trim($matematica) === '' ? '' : $open . ' ' . trim($matematica) . ' ' . $close . ' ';
        };
        $out = '';
        $matematica = '';
        foreach ($piezas as $p) {
            if ($p[0] === 'm') {
                $matematica .= $p[1];
            } else if (preg_match('/\S+\s+\S+\s+\S+/u', $p[1])) {
                $out .= $formula($matematica) . trim($p[1]) . ' ';
                $matematica = '';
            } else {
                $matematica .= $p[2];
            }
        }
        return trim(preg_replace('/[ \t]{2,}/', ' ', $out . $formula($matematica)));
    }

    /**
     * Posicion de la llave que cierra la que abre en $inicio (con llaves anidadas; "\{" y "\}" no cuentan), o null
     * si no se cierra.
     *
     * @param string $texto
     * @param int $inicio Posicion de una llave de apertura.
     * @return int|null
     */
    private static function cierre_de_llave(string $texto, int $inicio): ?int {
        $nivel = 0;
        for ($i = $inicio, $largo = strlen($texto); $i < $largo; $i++) {
            $c = $texto[$i];
            if ($c === '\\') {
                $i++;
            } else if ($c === '{') {
                $nivel++;
            } else if ($c === '}' && --$nivel === 0) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Quita las etiquetas HTML conocidas (los saltos <br> y los cierres de bloque se vuelven saltos de linea).
     * No usa strip_tags(): esa funcion toma cualquier "<" seguido de una letra o un numero como inicio de una
     * etiqueta y descarta todo hasta el siguiente ">", lo que destruye las desigualdades de un item cuantitativo
     * ("si x<5 entonces..." se quedaba en "si x").
     *
     * @param string $text
     * @return string
     */
    private static function sin_etiquetas(string $text): string {
        $text = preg_replace('~<br\s*/?>|</(?:p|div|li|tr|h[1-6])\s*>~i', "\n", $text);
        return preg_replace(
            '~</?(?:p|div|span|b|i|u|em|strong|sub|sup|ul|ol|li|a|table|thead|tbody|tr|td|th|code|pre|h[1-6])(?:\s[^>]*)?/?>~i',
            '',
            $text
        );
    }

    /**
     * @param mixed $value
     * @param int $max Largo maximo de cada elemento.
     * @return string[] Elementos no vacios, en orden.
     */
    private static function lista_texto($value, int $max): array {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            $text = self::texto($item, $max);
            if ($text !== '') {
                $out[] = $text;
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return float[]|null Null si algun elemento no es un numero finito.
     */
    private static function lista_numeros($value): ?array {
        if (!is_array($value) || empty($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $item) {
            $n = self::numero($item);
            if ($n === null) {
                return null;
            }
            $out[] = $n;
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return float|null
     */
    private static function numero($value): ?float {
        if (is_bool($value) || is_array($value) || $value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (!is_numeric($value)) {
            return null;
        }
        $n = (float) $value;
        if (!is_finite($n) || abs($n) > self::MAX_VALOR) {
            return null;
        }
        return $n;
    }

    /**
     * @param string $text
     * @return int
     */
    private static function contar_palabras(string $text): int {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY));
    }
}
