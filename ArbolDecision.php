<?php
declare(strict_types=1);

/** Árbol de decisión (criterio Gini) usado por el bosque. */
final class ArbolDecision
{
    private array $nodos = [];
    private array $importancia;
    private int $nTotal = 0;

    public function __construct(
        private int $k,
        private int $nFeatures,
        private int $maxProf,
        private int $featsPorSplit
    ) {
        $this->featsPorSplit = max(1, min($featsPorSplit, $nFeatures)); // evita bucle infinito
        $this->importancia = array_fill(0, $nFeatures, 0.0);
    }

    public function entrenar(array $X, array $y, array $idx): void
    {
        $this->nTotal = count($idx);
        $this->construir($X, $y, $idx, 0);
    }


    private function construir(array $X, array $y, array $idx, int $prof): int
    {
        $n = count($idx);
        $cuentas = array_fill(0, $this->k, 0);
        foreach ($idx as $i) {
            $cuentas[$y[$i]]++;
        }
        $suma2 = 0;
        foreach ($cuentas as $c) {
            $suma2 += $c * $c;
        }
        $gini = 1.0 - $suma2 / ($n * $n);

        if ($gini <= 0.0 || $prof >= $this->maxProf || $n < 2) {
            return $this->hoja($cuentas, $n);
        }

        $mejorGini = $gini;
        $mejorF = -1;
        $mejorT = 0.0;
        $feats = [];
        while (count($feats) < $this->featsPorSplit) {
            $feats[mt_rand(0, $this->nFeatures - 1)] = true;
        }

        foreach (array_keys($feats) as $f) {
            $vals = [];
            foreach ($idx as $j => $i) {
                $vals[$j] = $X[$i][$f];
            }
            asort($vals);
            $orden = array_keys($vals);
            $vv = array_values($vals);
            if ($vv[0] == $vv[$n - 1]) {
                continue;
            }
            $izq = array_fill(0, $this->k, 0);
            $der = $cuentas;
            $s2L = 0;
            $s2R = $suma2;
            for ($p = 0; $p < $n - 1; $p++) {
                $c = $y[$idx[$orden[$p]]];
                $s2L += 2 * $izq[$c] + 1;
                $s2R -= 2 * $der[$c] - 1;
                $izq[$c]++;
                $der[$c]--;
                if ($vv[$p] < $vv[$p + 1]) {
                    $nl = $p + 1;
                    $nr = $n - $nl;
                    $g = ($n - $s2L / $nl - $s2R / $nr) / $n;
                    if ($g < $mejorGini - 1e-12) {
                        $mejorGini = $g;
                        $mejorF = $f;
                        $mejorT = ($vv[$p] + $vv[$p + 1]) / 2;
                    }
                }
            }
        }

        if ($mejorF < 0) {
            return $this->hoja($cuentas, $n);
        }

        $this->importancia[$mejorF] += ($n / $this->nTotal) * ($gini - $mejorGini);

        $li = [];
        $ri = [];
        foreach ($idx as $i) {
            if ($X[$i][$mejorF] <= $mejorT) {
                $li[] = $i;
            } else {
                $ri[] = $i;
            }
        }
        $id = count($this->nodos);
        $this->nodos[$id] = ['f' => $mejorF, 't' => $mejorT, 'l' => 0, 'r' => 0];
        $this->nodos[$id]['l'] = $this->construir($X, $y, $li, $prof + 1);
        $this->nodos[$id]['r'] = $this->construir($X, $y, $ri, $prof + 1);
        return $id;
    }

    private function hoja(array $cuentas, int $n): int
    {
        $id = count($this->nodos);
        $this->nodos[$id] = ['p' => array_map(fn($c) => $c / $n, $cuentas)];
        return $id;
    }

    public function probabilidades(array $x): array
    {
        $id = 0;
        while (isset($this->nodos[$id]['f'])) {
            $nodo = $this->nodos[$id];
            $id = $x[$nodo['f']] <= $nodo['t'] ? $nodo['l'] : $nodo['r'];
        }
        return $this->nodos[$id]['p'];
    }

    public function importancia(): array
    {
        return $this->importancia;
    }
}
