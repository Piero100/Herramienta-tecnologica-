<?php
declare(strict_types=1);

/**
 * Deduplicación en dos pasos:
 *  A) exacta con SHA-256
 *  B) aproximada con MinHash + LSH por bandas (implementación propia, sin librerías)
 * Registra QUÉ documento es copia de cuál y con qué similitud (auditoría).
 */
final class Deduplicador
{
    private const PRIMO = 2147483647; // 2^31 - 1 (evita desbordar enteros de 64 bits)
    private array $a = [];
    private array $b = [];
    private int $filas;

    public function __construct(
        private int $numPerm = 128,
        private float $umbral = 0.8,
        private int $bandas = 32,
        private int $shingle = 1      // 1 = palabras sueltas (comportamiento original); 3 = grupos de 3 palabras seguidas
    ) {
        if ($numPerm % $bandas !== 0) {
            throw new InvalidArgumentException('permutaciones debe ser múltiplo de bandas.');
        }
        $this->filas = intdiv($numPerm, $bandas);
        mt_srand(1234);
        for ($i = 0; $i < $numPerm; $i++) {
            $this->a[] = mt_rand(1, self::PRIMO - 1);
            $this->b[] = mt_rand(0, self::PRIMO - 1);
        }
    }

    private function tokens(string $texto): array
    {
        $palabras = preg_split('/\s+/u', mb_strtolower($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $k = $this->shingle;
        if ($k <= 1 || count($palabras) < $k) {
            return array_unique($palabras);
        }
        // n-gramas: dos documentos distintos con el mismo vocabulario ya no parecen copias (importa el orden)
        $grupos = [];
        for ($i = 0, $n = count($palabras) - $k + 1; $i < $n; $i++) {
            $grupos[] = implode(' ', array_slice($palabras, $i, $k));
        }
        return array_unique($grupos);
    }

    private function firma(array $tokens): array
    {
        $firma = array_fill(0, $this->numPerm, PHP_INT_MAX);
        foreach ($tokens as $t) {
            $x = crc32($t) & 0x7fffffff;
            for ($j = 0; $j < $this->numPerm; $j++) {
                $h = ($this->a[$j] * $x + $this->b[$j]) % self::PRIMO;
                if ($h < $firma[$j]) {
                    $firma[$j] = $h;
                }
            }
        }
        return $firma;
    }

    private function similitud(array $f1, array $f2): float
    {
        $iguales = 0;
        for ($j = 0; $j < $this->numPerm; $j++) {
            if ($f1[$j] === $f2[$j]) {
                $iguales++;
            }
        }
        return $iguales / $this->numPerm;
    }

    private function claves(array $firma): array
    {
        $claves = [];
        for ($b = 0; $b < $this->bandas; $b++) {
            $claves[] = $b . ':' . implode(',', array_slice($firma, $b * $this->filas, $this->filas));
        }
        return $claves;
    }

    /**
     * Recorre los documentos en orden; conserva el primero de cada grupo y descarta las copias.
     * @return array{mantener:int[], exactos:int, similares:int, detalle:array<int,array>}
     */
    public function procesar(array $docs): array
    {
        $hashes = [];
        $cubetas = [];
        $firmas = [];
        $mantener = [];
        $detalle = [];
        $exactos = 0;
        $similares = 0;

        foreach ($docs as $i => $d) {
            $h = hash('sha256', $d['contenido_texto']);
            if (isset($hashes[$h])) {
                $exactos++;
                $detalle[] = ['id' => $d['id'], 'copia_de' => $docs[$hashes[$h]]['id'], 'tipo' => 'exacto', 'similitud' => 1.0];
                continue;
            }
            $hashes[$h] = $i;

            $tokens = $this->tokens($d['contenido_texto']);
            if (!$tokens) {                      // texto vacío: no se compara por MinHash
                $mantener[] = $i;
                continue;
            }
            $firma = $this->firma($tokens);
            $claves = $this->claves($firma);

            $candidatos = [];
            foreach ($claves as $k) {
                foreach ($cubetas[$k] ?? [] as $c) {
                    $candidatos[$c] = true;
                }
            }
            $mejor = null;
            $mejorSim = 0.0;
            foreach (array_keys($candidatos) as $c) {
                $s = $this->similitud($firma, $firmas[$c]);
                if ($s >= $this->umbral && $s > $mejorSim) {   // se elige el original MÁS parecido
                    $mejor = $c;
                    $mejorSim = $s;
                }
            }
            if ($mejor !== null) {
                $similares++;
                $detalle[] = ['id' => $d['id'], 'copia_de' => $docs[$mejor]['id'], 'tipo' => 'similar', 'similitud' => round($mejorSim, 3)];
                continue;
            }

            $firmas[$i] = $firma;
            foreach ($claves as $k) {
                $cubetas[$k][] = $i;
            }
            $mantener[] = $i;
        }
        return ['mantener' => $mantener, 'exactos' => $exactos, 'similares' => $similares, 'detalle' => $detalle];
    }
}
