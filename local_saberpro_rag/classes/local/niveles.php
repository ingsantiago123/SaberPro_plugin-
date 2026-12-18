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
 * Niveles de examen (Saber TyT y Saber Pro) y bandas de dificultad.
 *
 * Es el lugar donde vive lo que NO cambia entre agentes: que niveles existen,
 * cuanto mide la escala de dificultad, que nivel cognitivo (taxonomia de Bloom
 * revisada) le toca a cada banda segun el nivel y como se ajusta la mezcla de
 * dificultad con el "preset" de la actividad. Lo que SI cambia por agente
 * (registro, contexto, palancas de dificultad, palabras del estimulo) vive en
 * la tabla local_saberpro_rag_agent_nivel y es editable desde el panel.
 *
 * Criterio de diseno (dificultad-saberpro-tyt.md): la dificultad es RELATIVA
 * al nivel. Una pregunta "alta" de TyT sigue siendo de registro laboral y de
 * tareas lineales, y una "basica" de Pro sigue siendo de texto denso; el nivel
 * fija el techo cognitivo, el registro y el material, y la banda gradua dentro
 * de ese marco. Como no hay datos empiricos previos para estimar el parametro b
 * de la TRI, la banda se traduce en variables proxy (carga de informacion,
 * ruido irrelevante, complejidad sintactica, pasos de calculo) que se escriben
 * en el perfil del agente.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class niveles {

    /** @var string Saber TyT: estudiantes de programas tecnicos y tecnologicos. */
    const TYT = 'tyt';
    /** @var string Saber Pro: estudiantes de pregrado profesional. */
    const PRO = 'pro';

    /** @var string Preset de la actividad: mas preguntas faciles que la mezcla del nivel. */
    const PRESET_INICIAL = 'inicial';
    /** @var string Preset de la actividad: la mezcla del nivel tal cual. */
    const PRESET_ESTANDAR = 'estandar';
    /** @var string Preset de la actividad: mas preguntas dificiles que la mezcla del nivel. */
    const PRESET_EXIGENTE = 'exigente';

    /** @var int Dificultad basica. */
    const BANDA_BASICA = 1;
    /** @var int Dificultad media. */
    const BANDA_MEDIA = 2;
    /** @var int Dificultad alta. */
    const BANDA_ALTA = 3;

    /** @var int Puntos porcentuales que mueve un preset de alta a basica (o al reves). */
    const PRESET_DESPLAZAMIENTO = 15;

    /** @var int Piso de cualquier banda tras aplicar un preset (un examen siempre tiene algo de cada banda). */
    const MIN_BANDA_PCT = 5;

    /**
     * @return string[] Codigos de nivel, del menos al mas exigente.
     */
    public static function codes(): array {
        return [self::TYT, self::PRO];
    }

    /**
     * @param string $nivel
     * @return bool
     */
    public static function exists(string $nivel): bool {
        return in_array($nivel, self::codes(), true);
    }

    /**
     * Un nivel desconocido o vacio cae en Pro: es el valor de las actividades
     * anteriores a esta version.
     *
     * @param string|null $nivel
     * @return string
     */
    public static function normalize(?string $nivel): string {
        $nivel = strtolower(trim((string) $nivel));
        return self::exists($nivel) ? $nivel : self::PRO;
    }

    /**
     * @param string $nivel
     * @return string Nombre legible (cadena de idioma).
     */
    public static function label(string $nivel): string {
        return get_string('nivel_' . self::normalize($nivel), 'local_saberpro_rag');
    }

    /**
     * Nombre del nivel tal como va al prompt (siempre en espanol, sin depender del idioma de la interfaz).
     *
     * @param string $nivel
     * @return string
     */
    public static function nombre_prompt(string $nivel): string {
        return self::normalize($nivel) === self::TYT ? 'Saber TyT' : 'Saber Pro';
    }

    /**
     * Nombre de una banda tal como va al prompt (siempre en espanol).
     *
     * @param int $banda
     * @return string basica | media | alta
     */
    public static function banda_nombre(int $banda): string {
        return [self::BANDA_BASICA => 'basica', self::BANDA_MEDIA => 'media', self::BANDA_ALTA => 'alta'][
            max(self::BANDA_BASICA, min(self::BANDA_ALTA, $banda))];
    }

    /**
     * Descripcion de la poblacion que presenta el examen. Va al prompt, asi que
     * se escribe aqui (espanol neutro sin tildes) y no en una cadena de idioma.
     *
     * @param string $nivel
     * @return string
     */
    public static function poblacion(string $nivel): string {
        if (self::normalize($nivel) === self::TYT) {
            return 'Saber TyT: lo presentan estudiantes de programas tecnicos y tecnologicos (con al menos el 75 % de '
                . 'los creditos aprobados). Mide las mismas competencias genericas que Saber Pro pero con situaciones '
                . 'mas cercanas al trabajo y a la vida cotidiana, material mas corto y tareas mas directas.';
        }
        return 'Saber Pro: lo presentan estudiantes de pregrado universitario profesional (con al menos el 75 % de los '
            . 'creditos aprobados). Exige material mas denso y academico, varios pasos de razonamiento y juicio critico '
            . 'sobre argumentos, datos y modelos.';
    }

    /**
     * @return string[] Presets de exigencia de la actividad.
     */
    public static function presets(): array {
        return [self::PRESET_INICIAL, self::PRESET_ESTANDAR, self::PRESET_EXIGENTE];
    }

    /**
     * @param string|null $preset
     * @return string Un preset valido (estandar si no se reconoce).
     */
    public static function normalize_preset(?string $preset): string {
        $preset = strtolower(trim((string) $preset));
        return in_array($preset, self::presets(), true) ? $preset : self::PRESET_ESTANDAR;
    }

    /**
     * @param string $preset
     * @return string Nombre legible (cadena de idioma).
     */
    public static function preset_label(string $preset): string {
        return get_string('preset_' . self::normalize_preset($preset), 'local_saberpro_rag');
    }

    /**
     * @return int[] Las bandas de dificultad, de la menor a la mayor.
     */
    public static function bandas(): array {
        return [self::BANDA_BASICA, self::BANDA_MEDIA, self::BANDA_ALTA];
    }

    /**
     * @param int $banda
     * @return string Basica | Media | Alta (cadena de idioma).
     */
    public static function banda_label(int $banda): string {
        $banda = max(self::BANDA_BASICA, min(self::BANDA_ALTA, $banda));
        return get_string('dificultad_banda' . $banda, 'local_saberpro_rag');
    }

    /**
     * Mezcla de dificultad por defecto de un nivel, en porcentaje [basica, media, alta].
     * TyT concentra las preguntas en las bandas bajas e intermedias; Pro desplaza el centro de gravedad
     * hacia las altas (documento, seccion "Marcos taxonomicos como reguladores de la demanda cognitiva").
     *
     * @param string $nivel
     * @return int[]
     */
    public static function mix_defecto(string $nivel): array {
        return self::normalize($nivel) === self::TYT ? [40, 45, 15] : [15, 45, 40];
    }

    /**
     * Mezcla efectiva: la del perfil si esta completa (suma 100), si no la del nivel; despues el preset.
     *
     * @param string $nivel
     * @param int[]|null $delperfil [basica, media, alta] guardada en el perfil del agente, o null/ceros.
     * @param string $preset
     * @return int[] [basica, media, alta] que suma 100.
     */
    public static function mix(string $nivel, ?array $delperfil, string $preset = self::PRESET_ESTANDAR): array {
        $base = self::mix_defecto($nivel);
        if ($delperfil !== null && count($delperfil) === 3 && array_sum($delperfil) === 100 && min($delperfil) >= 0) {
            $base = array_map('intval', array_values($delperfil));
        }
        return self::ajustar_mix($base, $preset);
    }

    /**
     * Aplica el preset de la actividad: inicial pasa PRESET_DESPLAZAMIENTO puntos de alta a basica, exigente al
     * reves. Ninguna banda baja de MIN_BANDA_PCT ni la suma deja de ser 100.
     *
     * @param int[] $mix [basica, media, alta]
     * @param string $preset
     * @return int[]
     */
    public static function ajustar_mix(array $mix, string $preset): array {
        [$b, $m, $a] = array_values($mix);
        $preset = self::normalize_preset($preset);

        if ($preset === self::PRESET_INICIAL) {
            $mover = max(0, min(self::PRESET_DESPLAZAMIENTO, $a - self::MIN_BANDA_PCT));
            $a -= $mover;
            $b += $mover;
        } else if ($preset === self::PRESET_EXIGENTE) {
            $mover = max(0, min(self::PRESET_DESPLAZAMIENTO, $b - self::MIN_BANDA_PCT));
            $b -= $mover;
            $a += $mover;
        }
        return [$b, $m, $a];
    }

    /**
     * Nivel cognitivo (taxonomia de Bloom revisada) que se apunta para una banda en un nivel. El nivel fija el
     * techo: TyT llega hasta analizar y Pro hasta evaluar.
     *
     * @param string $nivel
     * @param int $banda
     * @return string comprender | aplicar | analizar | evaluar
     */
    public static function bloom(string $nivel, int $banda): string {
        $mapa = [
            self::TYT => [1 => 'comprender', 2 => 'aplicar', 3 => 'analizar'],
            self::PRO => [1 => 'aplicar', 2 => 'analizar', 3 => 'evaluar'],
        ];
        $banda = max(self::BANDA_BASICA, min(self::BANDA_ALTA, $banda));
        return $mapa[self::normalize($nivel)][$banda];
    }

    /**
     * Que significa cada nivel cognitivo, para el prompt.
     *
     * @param string $bloom
     * @return string
     */
    public static function bloom_descripcion(string $bloom): string {
        $d = [
            'comprender' => 'interpretar o reconocer lo que el material dice, incluidas relaciones explicitas',
            'aplicar' => 'usar una regla, un concepto o un procedimiento en la situacion concreta del material',
            'analizar' => 'descomponer el material, relacionar sus partes, distinguir lo relevante de lo irrelevante e inferir',
            'evaluar' => 'juzgar con criterios la validez, la solidez o la pertinencia de un argumento, un dato o un procedimiento',
        ];
        return $d[$bloom] ?? '';
    }

    /**
     * Rango de palabras por defecto de un estimulo de texto de UNA pregunta, cuando el perfil no lo define.
     *
     * @param string $nivel
     * @return int[] [min, max]
     */
    public static function palabras_defecto(string $nivel): array {
        return self::normalize($nivel) === self::TYT ? [90, 180] : [180, 340];
    }

    /**
     * Palabras que se suman al rango por cada pregunta adicional que comparte el estimulo.
     *
     * @param string $nivel
     * @return int
     */
    public static function palabras_extra(string $nivel): int {
        return self::normalize($nivel) === self::TYT ? 25 : 30;
    }

    /**
     * Rango de palabras que se le PIDE al modelo: el objetivo con un 20 % mas en el minimo. En pruebas reales el
     * modelo entrega cerca del 75-85 % de lo que se le pide, asi que pedir el objetivo exacto dejaba los textos de
     * Saber Pro por debajo de su rango; el validador sigue midiendo contra el objetivo (con su margen).
     *
     * @param int[] $palabras [min, max] objetivo (ver palabras())
     * @return int[] [min, max] pedido
     */
    public static function palabras_pedidas(array $palabras): array {
        $min = (int) round($palabras[0] * 1.2);
        return [$min, max((int) $palabras[1], $min + 40)];
    }

    /**
     * Rango de palabras de un estimulo de texto para un bloque.
     *
     * @param string $nivel
     * @param array|null $perfil Fila del perfil del agente (minpalabras, maxpalabras) o null.
     * @param int $cantidad Preguntas del bloque.
     * @return int[] [min, max]
     */
    public static function palabras(string $nivel, ?array $perfil, int $cantidad): array {
        [$min, $max] = self::palabras_defecto($nivel);
        $pmin = (int) ($perfil['minpalabras'] ?? 0);
        $pmax = (int) ($perfil['maxpalabras'] ?? 0);
        if ($pmin > 0 && $pmax >= $pmin) {
            [$min, $max] = [$pmin, $pmax];
        }
        $extra = self::palabras_extra($nivel) * max(0, $cantidad - 1);
        return [$min + $extra, $max + $extra];
    }
}
