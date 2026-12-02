<?php
declare(strict_types=1);

/** TF-IDF con normalización L2 (equivalente a TfidfVectorizer(max_features=1000) de scikit-learn). */
final class TfIdf
{
    private array $vocab = [];   // token => índice
    private array $nombres = []; // índice => token
    private array $idf = [];

    public function __construct(private int $maxFeatures = 1000) {}

    public static function tokenizar(string $texto): array
    {
        $t = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($texto), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter($t, fn($w) => mb_strlen($w) >= 2 && preg_match('/\p{L}/u', $w)));
    }

    public function ajustar(array $textos): void
    {
        $tf = [];
        $df = [];
        foreach ($textos as $texto) {
            $tokens = self::tokenizar($texto);
            foreach ($tokens as $w) {
                $tf[$w] = ($tf[$w] ?? 0) + 1;
            }
            foreach (array_keys(array_flip($tokens)) as $w) {
                $df[$w] = ($df[$w] ?? 0) + 1;
            }
        }
        arsort($tf);
        $top = array_slice(array_keys($tf), 0, $this->maxFeatures);
        sort($top);
        $n = count($textos);
        foreach ($top as $i => $w) {
            $this->vocab[$w] = $i;
            $this->nombres[$i] = $w;
            $this->idf[$i] = log((1 + $n) / (1 + $df[$w])) + 1.0;
        }
    }

    /** @return float[][] matriz densa documentos x características */
    public function transformar(array $textos): array
    {
        $nf = count($this->vocab);
        $matriz = [];
        foreach ($textos as $texto) {
            $fila = array_fill(0, $nf, 0.0);
            foreach (self::tokenizar($texto) as $w) {
                if (isset($this->vocab[$w])) {
                    $fila[$this->vocab[$w]] += 1.0;
                }
            }
            $norma = 0.0;
            foreach ($fila as $i => $v) {
                if ($v > 0) {
                    $fila[$i] = $v * $this->idf[$i];
                    $norma += $fila[$i] ** 2;
                }
            }
            if ($norma > 0) {
                $norma = sqrt($norma);
                foreach ($fila as $i => $v) {
                    if ($v > 0) {
                        $fila[$i] = $v / $norma;
                    }
                }
            }
            $matriz[] = $fila;
        }
        return $matriz;
    }

    public function nombres(): array
    {
        return $this->nombres;
    }
}
