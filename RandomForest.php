<?php
declare(strict_types=1);

/** Random Forest: bootstrap + subconjunto aleatorio de características (sqrt) + voto por probabilidad promedio. */
final class RandomForest
{
    /** @var ArbolDecision[] */
    private array $arboles = [];
    private array $importancias = [];
    private int $k = 0;

    public function __construct(private int $nArboles = 100, private int $maxProf = 10, private int $semilla = 42) {}

    public function entrenar(array $X, array $y, int $k): void
    {
        $this->k = $k;
        $n = count($X);
        $nf = count($X[0]);
        $m = max(1, (int) round(sqrt($nf)));
        mt_srand($this->semilla);
        $imp = array_fill(0, $nf, 0.0);

        for ($t = 0; $t < $this->nArboles; $t++) {
            $idx = [];
            for ($i = 0; $i < $n; $i++) {
                $idx[] = mt_rand(0, $n - 1);
            }
            $arbol = new ArbolDecision($k, $nf, $this->maxProf, $m);
            $arbol->entrenar($X, $y, $idx);
            $this->arboles[] = $arbol;
            foreach ($arbol->importancia() as $f => $v) {
                $imp[$f] += $v;
            }
        }
        $total = array_sum($imp);
        $this->importancias = $total > 0 ? array_map(fn($v) => $v / $total, $imp) : $imp;
    }

    public function predecir(array $X): array
    {
        $pred = [];
        foreach ($X as $x) {
            $prob = array_fill(0, $this->k, 0.0);
            foreach ($this->arboles as $a) {
                foreach ($a->probabilidades($x) as $c => $p) {
                    $prob[$c] += $p;
                }
            }
            arsort($prob);
            $pred[] = array_key_first($prob);
        }
        return $pred;
    }

    /** Igual que predecir(), pero devuelve [clase, confianza] (probabilidad promedio de los árboles, 0–1). */
    public function predecirConConfianza(array $X): array
    {
        $salida = [];
        $n = max(1, count($this->arboles));
        foreach ($X as $x) {
            $prob = array_fill(0, $this->k, 0.0);
            foreach ($this->arboles as $a) {
                foreach ($a->probabilidades($x) as $c => $p) {
                    $prob[$c] += $p;
                }
            }
            arsort($prob);
            $c = array_key_first($prob);
            $salida[] = [$c, $prob[$c] / $n];
        }
        return $salida;
    }

    public function importancias(): array
    {
        return $this->importancias;
    }
}
