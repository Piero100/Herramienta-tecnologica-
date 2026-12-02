<?php
declare(strict_types=1);

/** Métricas de clasificación: accuracy, P/R/F1 macro y por clase, matriz de confusión y línea base. */
final class Metricas
{
    public static function matrizConfusion(array $real, array $pred, int $k): array
    {
        $m = array_fill(0, $k, array_fill(0, $k, 0));
        foreach ($real as $i => $r) {
            $m[$r][$pred[$i]]++;
        }
        return $m;
    }

    public static function calcular(array $real, array $pred, int $k): array
    {
        $total = count($real);
        if ($total === 0) {
            throw new InvalidArgumentException('No hay registros para evaluar.');
        }
        $m = self::matrizConfusion($real, $pred, $k);
        $aciertos = 0;
        $p = $r = $f = 0.0;
        $porClase = [];
        for ($c = 0; $c < $k; $c++) {
            $tp = $m[$c][$c];
            $aciertos += $tp;
            $fp = array_sum(array_column($m, $c)) - $tp;
            $fn = array_sum($m[$c]) - $tp;
            $pc = ($tp + $fp) > 0 ? $tp / ($tp + $fp) : 0.0;
            $rc = ($tp + $fn) > 0 ? $tp / ($tp + $fn) : 0.0;
            $fc = ($pc + $rc) > 0 ? 2 * $pc * $rc / ($pc + $rc) : 0.0;
            $p += $pc;
            $r += $rc;
            $f += $fc;
            $porClase[$c] = ['precision' => $pc, 'recall' => $rc, 'f1' => $fc, 'soporte' => $tp + $fn];
        }
        return [
            'accuracy'  => $aciertos / $total,
            'precision' => $p / $k,
            'recall'    => $r / $k,
            'f1'        => $f / $k,
            'matriz'    => $m,
            'por_clase' => $porClase,
            'baseline'  => self::lineaBase($real),
        ];
    }

    /** Exactitud de un clasificador "tonto" que siempre predice la clase mayoritaria. */
    public static function lineaBase(array $real): float
    {
        return $real ? max(array_count_values($real)) / count($real) : 0.0;
    }

    /** @return array{media:float, desviacion:float} */
    public static function mediaDesv(array $valores): array
    {
        $n = count($valores);
        if ($n === 0) {
            return ['media' => 0.0, 'desviacion' => 0.0];
        }
        $media = array_sum($valores) / $n;
        $var = array_sum(array_map(fn($v) => ($v - $media) ** 2, $valores)) / $n;
        return ['media' => $media, 'desviacion' => sqrt($var)];
    }
}
