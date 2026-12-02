<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

/**
 * Pipeline CRISP-DM reutilizable por el dashboard web, la consola y las pruebas.
 *
 * Orden interno (evita fuga de datos): deduplicar -> dividir -> entrenar/evaluar -> comprimir -> ROI.
 * Se entrena solo con documentos únicos: ni copias exactas ni casi-duplicados pueden aparecer a la vez
 * en entrenamiento y prueba.
 */
final class Pipeline
{
    public static function diagnostico(array $docs): array
    {
        $formatos = [];
        $volCat = [];
        foreach ($docs as $d) {
            $f = strtoupper($d['tipo_archivo']);
            $formatos[$f] = ($formatos[$f] ?? 0) + 1;
            $volCat[$d['categoria_real']] = ($volCat[$d['categoria_real']] ?? 0) + $d['tamano_kb'] / 1024;
        }
        ksort($formatos);
        return [
            'registros'  => count($docs),
            'volumen_mb' => round(array_sum(array_column($docs, 'tamano_kb')) / 1024, 2),
            'formatos'   => $formatos,
            'vol_cat_mb' => array_map(fn($v) => round($v, 2), $volCat),
        ];
    }

    /** Normaliza y limita las opciones recibidas (de la web, la consola o pruebas). */
    public static function opciones(array $in): array
    {
        $comp = $in['compresion'] ?? 'adaptativa';
        $dif = $in['dificultad'] ?? 'basica';
        return [
            'arboles'         => max(10, min(200, (int) ($in['arboles'] ?? 100))),
            'compresion'      => in_array($comp, Compresor::MODOS, true) ? $comp : 'adaptativa',
            'volumen_real_gb' => max(1.0, min(1000000.0, (float) ($in['volumen_real_gb'] ?? 500))),
            'costo_gb'        => max(0.001, min(10.0, (float) ($in['costo_gb'] ?? 0.023))),
            'dificultad'      => in_array($dif, DataGenerator::DIFICULTADES, true) ? $dif : 'basica',
            'cv'              => filter_var($in['cv'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public static function generarDataset(string $dificultad = 'basica'): array
    {
        $c = gys_config()['dataset'];
        return DataGenerator::generar($c['documentos'], $c['exactos'], $c['similares'], $c['semilla'], $dificultad);
    }

    /**
     * División estratificada (cada clase se reparte en la misma proporción).
     * @param int[]  $indices   posiciones de los documentos
     * @param array  $etiquetas posición => clase
     * @return array{0:int[],1:int[]} [entrenamiento, prueba]
     */
    public static function dividir(array $indices, array $etiquetas, float $propPrueba, int $semilla): array
    {
        mt_srand($semilla);
        $porClase = [];
        foreach ($indices as $i) {
            $porClase[$etiquetas[$i]][] = $i;
        }
        ksort($porClase);
        $train = $test = [];
        foreach ($porClase as $lista) {
            shuffle($lista);
            $corte = (int) round(count($lista) * (1 - $propPrueba));
            $train = array_merge($train, array_slice($lista, 0, $corte));
            $test = array_merge($test, array_slice($lista, $corte));
        }
        return [$train, $test];
    }

    /** Pliegues estratificados para validación cruzada. @return int[][] */
    public static function pliegues(array $indices, array $etiquetas, int $k, int $semilla): array
    {
        mt_srand($semilla);
        $porClase = [];
        foreach ($indices as $i) {
            $porClase[$etiquetas[$i]][] = $i;
        }
        ksort($porClase);
        $folds = array_fill(0, $k, []);
        $n = 0;
        foreach ($porClase as $lista) {
            shuffle($lista);
            foreach ($lista as $i) {
                $folds[$n++ % $k][] = $i;
            }
        }
        return $folds;
    }

    /** Entrena TF-IDF + bosque con $train y evalúa en $test. */
    private static function entrenarEvaluar(array $docs, array $train, array $test, array $y, int $k, int $arboles): array
    {
        $m = gys_config()['modelo'];
        $texto = fn($i) => $docs[$i]['contenido_texto'];
        $tfidf = new TfIdf($m['max_palabras']);
        $tfidf->ajustar(array_map($texto, $train));
        $bosque = new RandomForest($arboles, $m['profundidad'], $m['semilla']);
        $bosque->entrenar($tfidf->transformar(array_map($texto, $train)), array_map(fn($i) => $y[$i], $train), $k);
        $metricas = Metricas::calcular(
            array_map(fn($i) => $y[$i], $test),
            $bosque->predecir($tfidf->transformar(array_map($texto, $test))),
            $k
        );
        return [$bosque, $tfidf, $metricas];
    }

    /**
     * @param array{arboles:int, compresion:string, volumen_real_gb:float, costo_gb:float, cv?:bool} $op
     */
    public static function ejecutar(array $docs, array $op): array
    {
        $cfg = gys_config();
        $t0 = microtime(true);
        ini_set('memory_limit', $cfg['memoria']);
        $op = self::opciones($op);
        if (!$docs) {
            throw new InvalidArgumentException('El dataset está vacío.');
        }

        $categorias = DataGenerator::CATEGORIAS;
        $k = count($categorias);
        $idxCat = array_flip($categorias);
        $y = array_map(fn($d) => $idxCat[$d['categoria_real']], $docs);
        $volumenInicialKb = array_sum(array_column($docs, 'tamano_kb'));

        // --- Deduplicación (primero, para que el modelo solo vea documentos únicos) ---
        $t = microtime(true);
        $dd = $cfg['dedup'];
        $dedup = (new Deduplicador($dd['permutaciones'], $dd['umbral'], $dd['bandas']))->procesar($docs);
        $mantener = $dedup['mantener'];
        $segDedup = microtime(true) - $t;

        // --- Clasificación ---
        $t = microtime(true);
        [$train, $test] = self::dividir($mantener, $y, $cfg['modelo']['prop_prueba'], $cfg['modelo']['semilla']);
        [$bosque, $tfidf, $m] = self::entrenarEvaluar($docs, $train, $test, $y, $k, $op['arboles']);

        $cv = null;
        if ($op['cv']) {
            $folds = self::pliegues($mantener, $y, $cfg['modelo']['pliegues_cv'], $cfg['modelo']['semilla']);
            $accs = [];
            $f1s = [];
            foreach ($folds as $f => $prueba) {
                $entrena = array_merge(...array_values(array_diff_key($folds, [$f => 1])));
                $r = self::entrenarEvaluar($docs, $entrena, $prueba, $y, $k, $op['arboles'])[2];
                $accs[] = $r['accuracy'];
                $f1s[] = $r['f1'];
            }
            $cv = ['pliegues' => count($folds), 'accuracy' => Metricas::mediaDesv($accs), 'f1' => Metricas::mediaDesv($f1s)];
        }

        $predic = $bosque->predecir($tfidf->transformar(array_map(fn($i) => $docs[$i]['contenido_texto'], $mantener)));
        $pred = array_combine($mantener, $predic);

        $imp = $bosque->importancias();
        $nombres = $tfidf->nombres();
        arsort($imp);
        $top = [];
        foreach (array_slice($imp, 0, 10, true) as $f => $v) {
            $top[] = ['palabra' => $nombres[$f], 'importancia' => round($v, 5)];
        }
        $porClase = [];
        foreach ($m['por_clase'] as $c => $v) {
            $porClase[] = ['categoria' => $categorias[$c]] + $v;
        }
        $segModelo = microtime(true) - $t;

        // --- Compresión (se mide GZIP y LZMA una vez por documento y se comparan todos los modos) ---
        $t = microtime(true);
        $compresor = new Compresor();
        $volDedupKb = 0;
        $porModo = array_fill_keys(Compresor::MODOS, 0.0);
        $uso = [];
        $filas = [];
        foreach ($mantener as $i) {
            $d = $docs[$i];
            $bytes = strlen($d['contenido_texto']);
            $medida = $compresor->medir($d['contenido_texto']);
            foreach (Compresor::MODOS as $modo) {
                [$c] = $compresor->elegir($medida, $modo, $d['tipo_archivo']);
                $porModo[$modo] += $d['tamano_kb'] * ($bytes > 0 ? min(1.0, $c / $bytes) : 1.0);
            }
            [$c, $algUsado] = $compresor->elegir($medida, $op['compresion'], $d['tipo_archivo']);
            $finalKb = $d['tamano_kb'] * ($bytes > 0 ? min(1.0, $c / $bytes) : 1.0);   // nunca "infla" el archivo
            $volDedupKb += $d['tamano_kb'];
            $uso[$algUsado] = ($uso[$algUsado] ?? 0) + 1;
            $filas[] = [
                'id'        => $d['id'],
                'real'      => $d['categoria_real'],
                'ia'        => $categorias[$pred[$i]],
                'formato'   => strtoupper($d['tipo_archivo']),
                'tam_mb'    => round($d['tamano_kb'] / 1024, 2),
                'opt_mb'    => round($finalKb / 1024, 2),
                'algoritmo' => $algUsado,
            ];
        }
        $volFinalKb = $porModo[$op['compresion']];
        $modos = [];
        foreach ($porModo as $modo => $v) {
            $modos[$modo] = ['volumen_mb' => round($v / 1024, 2), 'reduccion' => ($volumenInicialKb - $v) / $volumenInicialKb];
        }
        $segComp = microtime(true) - $t;

        // --- Impacto y ROI ---
        $redDedup = ($volumenInicialKb - $volDedupKb) / $volumenInicialKb;
        $redTotal = ($volumenInicialKb - $volFinalKb) / $volumenInicialKb;
        $ahorroGb = $op['volumen_real_gb'] * $redTotal;

        return [
            'metricas' => [
                'accuracy' => $m['accuracy'], 'precision' => $m['precision'], 'recall' => $m['recall'], 'f1' => $m['f1'],
                'baseline' => $m['baseline'], 'n_train' => count($train), 'n_test' => count($test),
                'por_clase' => $porClase, 'cv' => $cv,
            ],
            'categorias' => $categorias,
            'matriz'     => $m['matriz'],
            'top'        => $top,
            'dedup'      => ['exactos' => $dedup['exactos'], 'similares' => $dedup['similares'],
                             'iniciales' => count($docs), 'finales' => count($mantener), 'detalle' => $dedup['detalle']],
            'volumen_mb' => [
                'inicial' => round($volumenInicialKb / 1024, 2),
                'dedup'   => round($volDedupKb / 1024, 2),
                'final'   => round($volFinalKb / 1024, 2),
            ],
            'reduccion'  => ['dedup' => $redDedup, 'total' => $redTotal],
            'modos'      => $modos,
            'opciones'   => $op,
            'algoritmos' => $uso,
            'xz'         => $compresor->xzDisponible(),
            'roi'        => [
                'volumen_real_gb' => $op['volumen_real_gb'],
                'costo_gb'        => $op['costo_gb'],
                'ahorro_gb'       => round($ahorroGb, 2),
                'ahorro_mes'      => round($ahorroGb * $op['costo_gb'], 2),
                'ahorro_anio'     => round($ahorroGb * $op['costo_gb'] * 12, 2),
            ],
            'filas'      => $filas,
            'tiempos'    => ['dedup' => round($segDedup, 2), 'modelo' => round($segModelo, 2), 'compresion' => round($segComp, 2)],
            'segundos'   => round(microtime(true) - $t0, 2),
        ];
    }
}
