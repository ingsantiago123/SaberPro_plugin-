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
 * Fase de diseno del examen: decide la ESTRUCTURA antes de generar una sola
 * pregunta. Es la parte determinista del diseno hibrido (el servidor arma el
 * esqueleto, la IA solo propone temas y evidencias - ver
 * gemini_client::design_blocks() y merge_design()).
 *
 * El esqueleto es una lista de bloques: cada bloque es un GRUPO de preguntas
 * que comparten un mismo estimulo ("responde las preguntas 3 a 6 de acuerdo
 * con el siguiente texto") o una pregunta INDIVIDUAL (con su propio estimulo o
 * autocontenida). Que recurso lleva cada bloque lo decide este codigo con
 * cuotas ponderadas por la prioridad configurada en el agente - no el prompt.
 * Esto es lo que corrige el sesgo a graficos de barras de la version anterior
 * (48 barras contra 3 lineas en datos reales): el modelo ya no elige el tipo
 * de estimulo, se lo dicta el esqueleto.
 *
 * Aleatoriedad: los tamanos de grupo y el orden de los bloques son aleatorios
 * (para que dos intentos no tengan la misma forma) pero controlados por una
 * semilla opcional, asi se puede reproducir un esqueleto en pruebas. El
 * generador es propio (xorshift32) para no tocar el estado global de mt_rand.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exam_blueprint {

    /** @var string Bloque de varias preguntas que comparten estimulo. */
    const TIPO_GRUPO = 'grupo';
    /** @var string Bloque de una sola pregunta. */
    const TIPO_INDIVIDUAL = 'individual';

    /** @var int Tope duro de preguntas por grupo (una llamada a la IA lleva a lo sumo 5). */
    const MAX_GRUPO = 5;

    /** @var int Estado del generador pseudoaleatorio. */
    private int $state;

    /**
     * @param int $seed Semilla (1 a 4294967295).
     */
    private function __construct(int $seed) {
        // Semillas chicas (1, 2, 3...) dan las primeras salidas de xorshift casi en cero: se mezcla con crc32
        // y se descartan unas cuantas para que dos semillas seguidas no produzcan esqueletos casi iguales.
        $this->state = (crc32((string) $seed) & 0xFFFFFFFF) ?: 2463534242;
        for ($i = 0; $i < 12; $i++) {
            $this->next();
        }
    }

    /**
     * Arma el esqueleto de un examen.
     *
     * @param \stdClass $agent Fila del agente: pctgrupos, mingrupo, maxgrupo.
     * @param array $recursos codigo => prioridad (1 baja, 2 media, 3 alta) de los recursos habilitados.
     *              Las capacidades (formulas) se ignoran: no ocupan bloques.
     * @param int $total Preguntas del examen.
     * @param int|null $seed Semilla para reproducir el esqueleto (null = aleatoria).
     * @param bool $onlyindividual Fuerza bloques individuales (bloques de relleno).
     * @param int[]|null $mix Mezcla de dificultad [basica, media, alta] en porcentaje (ver niveles::mix()). Si se
     *              indica, cada bloque trae ademas 'dificultades': la banda (1 a 3) de cada una de sus preguntas.
     * @return array Lista de ['orden' => int, 'tipo' => grupo|individual, 'recurso' => string, 'cantidad' => int,
     *               'dificultades' => int[] (solo con $mix)].
     * @throws \moodle_exception Si no hay ningun recurso asignable.
     */
    public static function esqueleto(\stdClass $agent, array $recursos, int $total, ?int $seed = null,
            bool $onlyindividual = false, ?array $mix = null): array {
        return (new self($seed ?? random_int(1, 2147483647)))->build($agent, $recursos, $total, $onlyindividual, $mix);
    }

    /**
     * @param \stdClass $agent
     * @param array $recursos
     * @param int $total
     * @param bool $onlyindividual
     * @param int[]|null $mix
     * @return array
     */
    private function build(\stdClass $agent, array $recursos, int $total, bool $onlyindividual, ?array $mix): array {
        // Solo recursos que existen y se asignan a bloques, con peso valido.
        $weights = [];
        foreach ($recursos as $codigo => $prioridad) {
            if (recursos::exists($codigo) && recursos::is_assignable($codigo)) {
                $weights[$codigo] = max(1, min(3, (int) $prioridad));
            }
        }
        if (empty($weights)) {
            throw new \moodle_exception('noresourcesforagent', 'local_saberpro_rag');
        }
        if ($total <= 0) {
            return [];
        }

        $hasstimulus = (bool) array_filter(array_keys($weights), [recursos::class, 'is_stimulus']);

        // --- Estructura: cuantas preguntas van en grupos y de que tamano ---
        $pct = max(0, min(100, (int) $agent->pctgrupos));
        $min = max(2, min(self::MAX_GRUPO, (int) $agent->mingrupo));
        $max = max($min, min(self::MAX_GRUPO, (int) $agent->maxgrupo));

        $groupsizes = [];
        if (!$onlyindividual && $pct > 0 && $hasstimulus) {
            $groupsizes = $this->group_sizes((int) round($total * $pct / 100), $min, $max);
        }
        $individuals = $total - array_sum($groupsizes);

        // Bloques vacios (sin recurso todavia) con grupos e individuales intercalados.
        $blocks = $this->interleave($groupsizes, $individuals);
        $count = count($blocks);

        // --- Recursos: cuotas por prioridad con topes ---
        $counts = $this->allocate_resources($weights, $count, $individuals);
        // Varios intentos de asignacion: se queda con el que deja menos recursos repetidos seguidos.
        $best = null;
        $bestdups = PHP_INT_MAX;
        for ($try = 0; $try < 8; $try++) {
            $candidate = $this->break_adjacent_duplicates($this->assign_resources($blocks, $counts));
            $dups = $this->adjacent_duplicates($candidate);
            if ($dups < $bestdups) {
                $best = $candidate;
                $bestdups = $dups;
            }
            if ($dups === 0) {
                break;
            }
        }
        $blocks = $best;

        foreach ($blocks as $i => &$block) {
            $block = ['orden' => $i + 1] + $block;
        }
        unset($block);

        if ($mix !== null) {
            $blocks = $this->assign_difficulty($blocks, $total, array_values($mix));
        }

        return $blocks;
    }

    /**
     * Asigna a cada pregunta su banda de dificultad objetivo (1 basica, 2 media, 3 alta) segun la mezcla, con el
     * mismo criterio de cuotas que los recursos: las cuentas por banda salen de la mezcla por mayor residuo y se
     * reparten al azar (con la semilla del esqueleto) entre las preguntas del examen. Dentro de un grupo que
     * comparte estimulo las preguntas quedan de la mas facil a la mas dificil, como en un cuadernillo.
     *
     * @param array $blocks Bloques ya con recurso y orden.
     * @param int $total Preguntas del examen.
     * @param int[] $mix [basica, media, alta] en porcentaje.
     * @return array Los mismos bloques con 'dificultades'.
     */
    private function assign_difficulty(array $blocks, int $total, array $mix): array {
        $counts = $this->quotas($mix, $total);
        $bands = [];
        foreach ($counts as $i => $n) {
            for ($k = 0; $k < $n; $k++) {
                $bands[] = $i + 1;
            }
        }
        $bands = $this->shuffle($bands);

        $pos = 0;
        foreach ($blocks as $i => $block) {
            $take = array_slice($bands, $pos, (int) $block['cantidad']);
            $pos += (int) $block['cantidad'];
            sort($take);
            $blocks[$i]['dificultades'] = array_values($take);
        }
        return $blocks;
    }

    /**
     * Reparte $total entre varias partes en proporcion a sus porcentajes (metodo del mayor residuo, empates al
     * azar).
     *
     * @param int[] $pcts Porcentajes (o pesos) por parte, con indices 0..n-1.
     * @param int $total
     * @return int[] Cantidad por parte; suma $total.
     */
    private function quotas(array $pcts, int $total): array {
        $sum = array_sum($pcts) ?: 1;
        $floors = [];
        $fractions = [];
        foreach ($pcts as $i => $p) {
            $exact = $total * $p / $sum;
            $floors[$i] = (int) floor($exact);
            $fractions[$i] = $exact - $floors[$i];
        }

        $order = array_keys($pcts);
        $tiebreak = [];
        foreach ($order as $i) {
            $tiebreak[$i] = $this->next();
        }
        usort($order, static function (int $a, int $b) use ($fractions, $tiebreak): int {
            return [$fractions[$b], $tiebreak[$b]] <=> [$fractions[$a], $tiebreak[$a]];
        });

        $rest = $total - array_sum($floors);
        for ($k = 0; $k < $rest; $k++) {
            $floors[$order[$k % count($order)]]++;
        }
        return $floors;
    }

    /**
     * Reparte las preguntas que van en grupo en tamanos dentro de [min, max].
     * Si el total en grupos no se puede partir asi (por ejemplo 7 preguntas con
     * grupos exactos de 3), se baja hasta el mayor valor posible y el resto pasa
     * a individuales.
     *
     * @param int $questions Preguntas objetivo en grupos.
     * @param int $min
     * @param int $max
     * @return int[] Tamanos de los grupos (suman a lo sumo $questions).
     */
    private function group_sizes(int $questions, int $min, int $max): array {
        $g = $questions;
        $kmin = 0;
        $kmax = 0;
        while ($g >= $min) {
            $kmin = (int) ceil($g / $max);
            $kmax = intdiv($g, $min);
            if ($kmin <= $kmax) {
                break;
            }
            $g--;
        }
        if ($g < $min) {
            return [];
        }

        $k = $this->randint($kmin, $kmax);
        $sizes = array_fill(0, $k, $min);
        $rest = $g - $k * $min;
        while ($rest > 0) {
            $i = $this->randint(0, $k - 1);
            if ($sizes[$i] < $max) {
                $sizes[$i]++;
                $rest--;
            }
        }
        return $sizes;
    }

    /**
     * Coloca los grupos y las preguntas individuales alternados: los
     * individuales se reparten lo mas parejo posible en los huecos entre
     * grupos.
     *
     * @param int[] $groupsizes
     * @param int $individuals
     * @return array Lista de ['tipo' => ..., 'cantidad' => int].
     */
    private function interleave(array $groupsizes, int $individuals): array {
        $groupsizes = $this->shuffle($groupsizes);
        $ng = count($groupsizes);
        $gaps = $ng + 1;

        $gapcounts = array_fill(0, $gaps, intdiv($individuals, $gaps));
        $extra = $individuals % $gaps;
        if ($extra > 0) {
            $order = $this->shuffle(range(0, $gaps - 1));
            for ($i = 0; $i < $extra; $i++) {
                $gapcounts[$order[$i]]++;
            }
        }

        $blocks = [];
        for ($i = 0; $i < $gaps; $i++) {
            for ($j = 0; $j < $gapcounts[$i]; $j++) {
                $blocks[] = ['tipo' => self::TIPO_INDIVIDUAL, 'cantidad' => 1];
            }
            if ($i < $ng) {
                $blocks[] = ['tipo' => self::TIPO_GRUPO, 'cantidad' => $groupsizes[$i]];
            }
        }
        return $blocks;
    }

    /**
     * Cuantos bloques recibe cada recurso: cuotas proporcionales a la
     * prioridad (3/2/1) con el metodo del mayor residuo, con dos topes:
     *  - el enunciado autocontenido solo puede ir en bloques individuales;
     *  - diversidad: ningun recurso de la familia grafico puede quedarse con
     *    mas de la mitad de los bloques visuales (tabla, graficos y otros
     *    materiales) cuando hay otros recursos visuales habilitados.
     *
     * @param array $weights codigo => peso
     * @param int $slots Total de bloques.
     * @param int $individuals Bloques individuales (tope del autocontenido).
     * @return array codigo => cantidad de bloques
     */
    private function allocate_resources(array $weights, int $slots, int $individuals): array {
        $caps = [];
        if (isset($weights[recursos::AUTOCONTENIDO])) {
            $caps[recursos::AUTOCONTENIDO] = $individuals;
        }
        $counts = $this->allocate($weights, $slots, $caps);

        $visuals = array_filter(array_keys($weights), static function (string $c): bool {
            return in_array(recursos::familia_of($c), [
                recursos::FAMILIA_TABLA, recursos::FAMILIA_GRAFICO, recursos::FAMILIA_OTROS,
            ], true);
        });
        $charts = array_filter($visuals, static fn(string $c): bool => recursos::familia_of($c) === recursos::FAMILIA_GRAFICO);
        $nv = count($visuals);

        // El tope depende de cuantos bloques visuales quedan, y estos cambian
        // al mover el exceso: se recalcula hasta estabilizar.
        for ($iter = 0; $iter < 6 && $nv >= 2 && $charts; $iter++) {
            $visualblocks = 0;
            foreach ($visuals as $c) {
                $visualblocks += $counts[$c];
            }
            if ($visualblocks < 2) {
                break;
            }
            // Nunca menos de 1, y nunca tan bajo que no quepan los bloques con los recursos disponibles.
            $cap = max(1, intdiv($visualblocks, 2), (int) ceil($visualblocks / $nv));

            $violated = false;
            foreach ($charts as $c) {
                $caps[$c] = $cap;
                $violated = $violated || $counts[$c] > $cap;
            }
            if (!$violated) {
                break;
            }
            $counts = $this->allocate($weights, $slots, $caps);
        }

        // Red de seguridad: si los topes dejaron bloques sin recurso, van al de mayor peso que aporte estimulo.
        $missing = $slots - array_sum($counts);
        if ($missing > 0) {
            $best = null;
            foreach ($weights as $codigo => $weight) {
                if (recursos::is_stimulus($codigo) && ($best === null || $weight > $weights[$best])) {
                    $best = $codigo;
                }
            }
            $best = $best ?? array_key_first($weights);
            $counts[$best] += $missing;
        }

        return $counts;
    }

    /**
     * Metodo del mayor residuo con topes: reparte $slots entre los recursos en
     * proporcion a su peso; si un recurso llega a su tope, el sobrante se
     * reparte entre los demas. Los empates se rompen al azar.
     *
     * @param array $weights codigo => peso
     * @param int $slots
     * @param array $caps codigo => maximo de bloques (los que no aparecen no tienen tope)
     * @return array codigo => cantidad
     */
    private function allocate(array $weights, int $slots, array $caps): array {
        $counts = array_fill_keys(array_keys($weights), 0);
        $active = array_keys($weights);
        $remaining = $slots;

        // Por referencia: $counts cambia dentro del ciclo y el tope se mide contra lo ya asignado.
        $room = function (string $c) use (&$counts, $caps): int {
            return ($caps[$c] ?? PHP_INT_MAX) - $counts[$c];
        };

        for ($guard = 0; $guard < 30 && $remaining > 0 && $active; $guard++) {
            $sumw = 0;
            foreach ($active as $c) {
                $sumw += $weights[$c];
            }

            // Todas las cuotas salen de la MISMA cantidad pendiente; restar mientras se recorre sesgaria al
            // ultimo recurso de la lista.
            $pending = $remaining;
            $fraction = [];
            foreach ($active as $c) {
                $quota = $pending * $weights[$c] / $sumw;
                $floor = (int) floor($quota);
                $take = min($floor, $room($c));
                $counts[$c] += $take;
                $remaining -= $take;
                $fraction[$c] = $quota - $floor;
            }

            // Una unidad mas a los mayores residuos (empates al azar) mientras quede tope.
            $order = $active;
            $tiebreak = [];
            foreach ($order as $c) {
                $tiebreak[$c] = $this->next();
            }
            usort($order, static function (string $a, string $b) use ($fraction, $tiebreak): int {
                return [$fraction[$b], $tiebreak[$b]] <=> [$fraction[$a], $tiebreak[$a]];
            });
            foreach ($order as $c) {
                if ($remaining <= 0) {
                    break;
                }
                if ($room($c) > 0) {
                    $counts[$c]++;
                    $remaining--;
                }
            }

            $active = array_values(array_filter($active, static fn(string $c): bool => $room($c) > 0));
        }

        return $counts;
    }

    /**
     * Pone un recurso en cada bloque. Los grupos solo reciben recursos de
     * estimulo; el autocontenido va siempre a un individual (el tope de
     * allocate_resources() garantiza que alcanzan).
     *
     * @param array $blocks Bloques sin recurso.
     * @param array $counts codigo => cantidad
     * @return array
     */
    private function assign_resources(array $blocks, array $counts): array {
        $stimulus = [];
        $auto = 0;
        foreach ($counts as $codigo => $n) {
            if ($codigo === recursos::AUTOCONTENIDO) {
                $auto = $n;
                continue;
            }
            for ($i = 0; $i < $n; $i++) {
                $stimulus[] = $codigo;
            }
        }
        $stimulus = $this->shuffle($stimulus);

        $groupindexes = [];
        foreach ($blocks as $i => $block) {
            if ($block['tipo'] === self::TIPO_GRUPO) {
                $groupindexes[] = $i;
            }
        }

        // Primero los grupos, con recursos de estimulo. Si por algun tope no alcanzaron, se completan
        // con el recurso de estimulo que mas se repite (nunca un grupo sin recurso ni con autocontenido).
        $filler = null;
        foreach ($counts as $codigo => $n) {
            if ($codigo !== recursos::AUTOCONTENIDO && ($filler === null || $n > $counts[$filler])) {
                $filler = $codigo;
            }
        }
        foreach ($groupindexes as $i) {
            $blocks[$i]['recurso'] = $stimulus ? array_shift($stimulus) : $filler;
        }
        // Los individuales reciben lo que sobra (estimulo + autocontenido), mezclado.
        $rest = $stimulus;
        for ($i = 0; $i < $auto; $i++) {
            $rest[] = recursos::AUTOCONTENIDO;
        }
        $rest = $this->shuffle($rest);
        foreach ($blocks as $i => $block) {
            if ($block['tipo'] === self::TIPO_INDIVIDUAL) {
                $blocks[$i]['recurso'] = $rest ? array_shift($rest) : $filler;
            }
        }

        return $blocks;
    }

    /**
     * Intercambia recursos entre bloques para que no haya dos seguidos con el
     * mismo recurso, sin romper la regla de que un grupo no lleva autocontenido.
     * Solo acepta un intercambio si reduce el numero de repetidos adyacentes,
     * asi que siempre termina; si es imposible (un solo recurso), lo deja.
     *
     * @param array $blocks
     * @return array
     */
    private function break_adjacent_duplicates(array $blocks): array {
        $n = count($blocks);
        for ($pass = 0; $pass < 4 * $n; $pass++) {
            $current = $this->adjacent_duplicates($blocks);
            if ($current === 0) {
                break;
            }
            $improved = false;
            for ($i = 1; $i < $n && !$improved; $i++) {
                if ($blocks[$i]['recurso'] !== $blocks[$i - 1]['recurso']) {
                    continue;
                }
                foreach ($this->shuffle(range(0, $n - 1)) as $j) {
                    if ($j === $i || $blocks[$j]['recurso'] === $blocks[$i]['recurso']) {
                        continue;
                    }
                    $candidate = $blocks;
                    $candidate[$i]['recurso'] = $blocks[$j]['recurso'];
                    $candidate[$j]['recurso'] = $blocks[$i]['recurso'];
                    if (!$this->valid_assignment($candidate)) {
                        continue;
                    }
                    if ($this->adjacent_duplicates($candidate) < $current) {
                        $blocks = $candidate;
                        $improved = true;
                        break;
                    }
                }
            }
            if (!$improved) {
                break;
            }
        }
        return $blocks;
    }

    /**
     * @param array $blocks
     * @return int Cuantos pares de bloques seguidos comparten recurso.
     */
    private function adjacent_duplicates(array $blocks): int {
        $dups = 0;
        for ($i = 1, $n = count($blocks); $i < $n; $i++) {
            if ($blocks[$i]['recurso'] === $blocks[$i - 1]['recurso']) {
                $dups++;
            }
        }
        return $dups;
    }

    /**
     * @param array $blocks
     * @return bool False si algun grupo quedo con el enunciado autocontenido.
     */
    private function valid_assignment(array $blocks): bool {
        foreach ($blocks as $block) {
            if ($block['tipo'] === self::TIPO_GRUPO && $block['recurso'] === recursos::AUTOCONTENIDO) {
                return false;
            }
        }
        return true;
    }

    /**
     * Peso de cada evidencia en el examen a partir del peso de su afirmacion (porcentaje del modelo basado en
     * evidencias: por ejemplo competencias ciudadanas 30/30/20/20). El peso de una afirmacion se reparte a partes
     * iguales entre sus evidencias. Si ninguna afirmacion tiene peso, todas las evidencias pesan lo mismo (el reparto
     * parejo de antes); una afirmacion sin peso entre otras con peso cuenta como la de menor peso.
     *
     * @param \stdClass[] $evidencias Filas con id, afirmacionid y peso (de la afirmacion).
     * @return array evidencia id => peso (float > 0)
     */
    public static function pesos_evidencias(array $evidencias): array {
        $porafirmacion = [];
        $pesos = [];
        foreach ($evidencias as $e) {
            $porafirmacion[(int) $e->afirmacionid] = ($porafirmacion[(int) $e->afirmacionid] ?? 0) + 1;
            $pesos[(int) $e->afirmacionid] = (int) ($e->peso ?? 0);
        }
        $positivos = array_filter($pesos, static fn(int $p): bool => $p > 0);

        $out = [];
        foreach ($evidencias as $e) {
            if (empty($positivos)) {
                $out[(int) $e->id] = 1.0;
                continue;
            }
            $peso = $pesos[(int) $e->afirmacionid] > 0 ? $pesos[(int) $e->afirmacionid] : min($positivos);
            $out[(int) $e->id] = $peso / max(1, $porafirmacion[(int) $e->afirmacionid]);
        }
        return $out;
    }

    /**
     * Evidencias de plan de respaldo: reparto ponderado por el peso de cada evidencia (las debiles del estudiante
     * pesan el doble), en el orden de un "round robin" suave que las mezcla de forma pareja en lugar de agruparlas.
     * Es lo que se usa cuando la IA no responde o responde mal, y para los bloques de relleno.
     *
     * @param array $bloques Esqueleto (orden, cantidad...).
     * @param int[] $evidenciaids Todas las evidencias de la competencia.
     * @param int[] $preferredids Evidencias debiles del estudiante, de la mas debil a la mas fuerte.
     * @param array|null $weights evidencia id => peso (ver pesos_evidencias()); null = todas iguales.
     * @return array Un plan por bloque, en el mismo orden: tema, descripcion_estimulo, preguntas[evidencia_id, intencion].
     */
    public static function fallback_plans(array $bloques, array $evidenciaids, array $preferredids = [],
            ?array $weights = null): array {
        $evidenciaids = array_values(array_unique(array_map('intval', $evidenciaids)));
        $preferred = array_values(array_intersect(array_map('intval', $preferredids), $evidenciaids));
        $others = array_values(array_diff($evidenciaids, $preferred));
        // Orden de desempate: las debiles primero.
        $cycle = array_merge($preferred, $others);

        $w = [];
        foreach ($cycle as $id) {
            $w[$id] = (float) ($weights[$id] ?? 1) * (in_array($id, $preferred, true) ? 2 : 1);
        }
        $sum = array_sum($w);
        $current = array_fill_keys($cycle, 0.0);

        $plans = [];
        foreach ($bloques as $bloque) {
            $preguntas = [];
            for ($i = 0; $i < (int) $bloque['cantidad']; $i++) {
                $pick = 0;
                if ($cycle) {
                    // Round robin suave: todas suman su peso; se elige la mayor y se le resta el total.
                    $best = null;
                    foreach ($cycle as $id) {
                        $current[$id] += $w[$id];
                        if ($best === null || $current[$id] > $current[$best] + 1e-9) {
                            $best = $id;
                        }
                    }
                    $current[$best] -= $sum;
                    $pick = $best;
                }
                $preguntas[] = ['evidencia_id' => $pick, 'intencion' => ''];
            }
            $plans[] = ['tema' => '', 'descripcion_estimulo' => '', 'preguntas' => $preguntas];
        }
        return $plans;
    }

    /**
     * Mezcla la propuesta de la IA con el plan de respaldo, validando todo:
     * un bloque que la IA omitio, una cantidad de preguntas que no cuadra o
     * una evidencia que no existe se reemplazan por el respaldo - el
     * esqueleto siempre queda valido.
     *
     * @param array $bloques Esqueleto.
     * @param int[] $evidenciaids Evidencias reales de la competencia.
     * @param int[] $preferredids Evidencias debiles del estudiante.
     * @param array|null $design Respuesta decodificada de la IA: ['bloques' => [[indice, tema, ...]]], o null.
     * @param array|null $weights evidencia id => peso (ver pesos_evidencias()); null = todas iguales.
     * @return array Un plan por bloque, en el mismo orden que $bloques.
     */
    public static function merge_design(array $bloques, array $evidenciaids, array $preferredids, ?array $design,
            ?array $weights = null): array {
        $plans = self::fallback_plans($bloques, $evidenciaids, $preferredids, $weights);
        if (empty($design['bloques']) || !is_array($design['bloques'])) {
            return $plans;
        }
        $mergedfromai = false;

        $byindex = [];
        foreach ($design['bloques'] as $candidate) {
            if (is_array($candidate) && isset($candidate['indice'])) {
                $byindex[(int) $candidate['indice']] = $candidate;
            }
        }
        $valid = array_flip(array_map('intval', $evidenciaids));

        foreach ($bloques as $position => $bloque) {
            $proposal = $byindex[(int) $bloque['orden']] ?? null;
            if (!$proposal) {
                continue;
            }

            $mergedfromai = true;
            $tema = self::clean_text($proposal['tema'] ?? '', 160);
            $descripcion = self::clean_text($proposal['descripcion_estimulo'] ?? '', 400);
            $plans[$position]['tema'] = $tema;
            $plans[$position]['descripcion_estimulo'] = $descripcion;

            $preguntas = is_array($proposal['preguntas'] ?? null) ? array_values($proposal['preguntas']) : [];
            foreach ($plans[$position]['preguntas'] as $k => $fallbackquestion) {
                $q = $preguntas[$k] ?? null;
                if (!is_array($q)) {
                    continue;
                }
                $evidenciaid = (int) ($q['evidencia_id'] ?? 0);
                if (isset($valid[$evidenciaid])) {
                    $plans[$position]['preguntas'][$k]['evidencia_id'] = $evidenciaid;
                }
                $plans[$position]['preguntas'][$k]['intencion'] = self::clean_text($q['intencion'] ?? '', 300);
            }
        }

        return $mergedfromai ? self::rebalance_evidences($plans, $evidenciaids, $preferredids, $weights) : $plans;
    }

    /**
     * Evita que la IA concentre las preguntas en pocas evidencias (en una prueba real repartio 7 preguntas a una
     * evidencia y 2 a otras): cada evidencia tiene un tope de preguntas segun el reparto esperado (su peso; las
     * debiles del estudiante pesan el doble), y lo que lo excede se re-ancla a la evidencia con mas faltante,
     * preferentemente una que no este ya en el mismo bloque. La intencion de una pregunta re-anclada se borra:
     * describia otra evidencia. El tema y el estimulo del bloque no cambian.
     *
     * @param array $plans Un plan por bloque.
     * @param int[] $evidenciaids
     * @param int[] $preferredids Evidencias debiles del estudiante.
     * @param array|null $baseweights evidencia id => peso (ver pesos_evidencias()); null = todas iguales.
     * @return array
     */
    private static function rebalance_evidences(array $plans, array $evidenciaids, array $preferredids,
            ?array $baseweights = null): array {
        $evidenciaids = array_values(array_unique(array_map('intval', $evidenciaids)));
        $n = count($evidenciaids);
        $total = 0;
        foreach ($plans as $plan) {
            $total += count($plan['preguntas']);
        }
        if ($n < 2 || $total === 0) {
            return $plans;
        }

        $preferred = array_flip(array_map('intval', $preferredids));
        $weights = [];
        foreach ($evidenciaids as $id) {
            $weights[$id] = (float) ($baseweights[$id] ?? 1) * (isset($preferred[$id]) ? 2 : 1);
        }
        $sumweights = array_sum($weights);
        $share = [];
        $cap = [];
        foreach ($weights as $id => $w) {
            $share[$id] = $total * $w / $sumweights;
            $cap[$id] = (int) ceil($share[$id]) + 1;
        }

        $counts = array_fill_keys($evidenciaids, 0);
        foreach ($plans as $plan) {
            foreach ($plan['preguntas'] as $q) {
                $counts[(int) $q['evidencia_id']] = ($counts[(int) $q['evidencia_id']] ?? 0) + 1;
            }
        }

        foreach ($plans as $p => $plan) {
            foreach ($plan['preguntas'] as $k => $q) {
                $id = (int) $q['evidencia_id'];
                if (($counts[$id] ?? 0) <= $cap[$id]) {
                    continue;
                }

                // Evidencia con mas faltante frente a su reparto esperado; se prefiere una que este fuera de este bloque.
                $inblock = array_column($plan['preguntas'], 'evidencia_id');
                $best = null;
                $bestgap = -INF;
                foreach ($evidenciaids as $candidate) {
                    $gap = $share[$candidate] - $counts[$candidate] - (in_array($candidate, $inblock, true) ? 0.75 : 0);
                    if ($candidate !== $id && $gap > $bestgap) {
                        $best = $candidate;
                        $bestgap = $gap;
                    }
                }
                if ($best === null || $counts[$best] >= $cap[$best]) {
                    continue;
                }

                $counts[$id]--;
                $counts[$best]++;
                $plans[$p]['preguntas'][$k]['evidencia_id'] = $best;
                $plans[$p]['preguntas'][$k]['intencion'] = '';
                $plan['preguntas'][$k]['evidencia_id'] = $best;
            }
        }

        return $plans;
    }

    /**
     * Resumen del esqueleto para mostrarlo (vista previa del agente, pruebas).
     *
     * @param array $bloques
     * @return array grupos, individuales, preguntasengrupos, preguntas, porrecurso[codigo => bloques] y, si el
     *               esqueleto trae dificultades, pordificultad[banda => preguntas]
     */
    public static function summary(array $bloques): array {
        $out = ['grupos' => 0, 'individuales' => 0, 'preguntasengrupos' => 0, 'preguntas' => 0, 'porrecurso' => [],
            'pordificultad' => [1 => 0, 2 => 0, 3 => 0]];
        foreach ($bloques as $b) {
            foreach ($b['dificultades'] ?? [] as $banda) {
                $out['pordificultad'][(int) $banda]++;
            }
            if ($b['tipo'] === self::TIPO_GRUPO) {
                $out['grupos']++;
                $out['preguntasengrupos'] += (int) $b['cantidad'];
            } else {
                $out['individuales']++;
            }
            $out['preguntas'] += (int) $b['cantidad'];
            $out['porrecurso'][$b['recurso']] = ($out['porrecurso'][$b['recurso']] ?? 0) + 1;
        }
        arsort($out['porrecurso']);
        return $out;
    }

    /**
     * @param mixed $value
     * @param int $maxlength
     * @return string Texto de una linea, sin etiquetas, recortado.
     */
    private static function clean_text($value, int $maxlength): string {
        $text = trim(preg_replace('/\s+/u', ' ', recurso_validator::limpiar((string) $value)));
        return \core_text::substr($text, 0, $maxlength);
    }

    // --- Generador pseudoaleatorio (xorshift32) ---------------------------------

    /**
     * @return float En [0, 1).
     */
    private function next(): float {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->state = $x & 0xFFFFFFFF;
        return $this->state / 4294967296;
    }

    /**
     * @param int $min
     * @param int $max
     * @return int Entero en [min, max].
     */
    private function randint(int $min, int $max): int {
        return $min + (int) floor($this->next() * ($max - $min + 1));
    }

    /**
     * Fisher-Yates con el generador propio.
     *
     * @param array $list
     * @return array Lista reindexada.
     */
    private function shuffle(array $list): array {
        $list = array_values($list);
        for ($i = count($list) - 1; $i > 0; $i--) {
            $j = $this->randint(0, $i);
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
        }
        return $list;
    }
}
