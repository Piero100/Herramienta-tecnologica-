<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

/**
 * Clasificación por ÁREA sobre los archivos reales del usuario.
 *
 * La etiqueta de cada documento es la carpeta (área) en la que el usuario lo subió: Finanzas/, Operaciones/, etc.
 * Con eso se entrena TF-IDF + Random Forest solo con documentos ÚNICOS (sin copias en entrenamiento y prueba),
 * se mide la exactitud contra la línea base y se sugiere un área para los archivos sueltos (sin carpeta).
 */
final class ClasificadorReal
{
    public const SIN_AREA = '(sin carpeta)';

    /**
     * Área de cada archivo a partir de su ruta. Si todos comparten la misma carpeta raíz (p. ej. se subió
     * «MisDocumentos/»), esa carpeta se ignora y el área es la siguiente.
     * @param array<int,string> $rutas n => ruta relativa
     * @return array<int,string> n => área
     */
    public static function areas(array $rutas): array
    {
        $partes = array_map(fn($r) => explode('/', str_replace('\\', '/', $r)), $rutas);
        $quitar = 0;
        while (true) {
            $primeras = [];
            foreach ($partes as $p) {
                if (count($p) - $quitar < 2) {      // un archivo sin más carpetas debajo: no se puede seguir quitando
                    break 2;
                }
                $primeras[$p[$quitar]] = true;
            }
            if (count($primeras) !== 1) {
                break;
            }
            $quitar++;
        }
        $res = [];
        foreach ($partes as $n => $p) {
            $res[$n] = count($p) - $quitar >= 2 ? $p[$quitar] : self::SIN_AREA;
        }
        return $res;
    }

    /**
     * @param array<int,array{ruta:string,area:string,accion:string,caracteres:int}> $info
     * @param array<int,string> $textos n => texto extraído
     */
    public static function analizar(array $info, array $textos): array
    {
        $cfg = gys_config();
        $minDocs = (int) ($cfg['real']['clasif_min_docs'] ?? 6);
        $maxDocs = (int) ($cfg['real']['clasif_max_docs'] ?? 600);
        $m = $cfg['modelo'];

        $porArea = [];
        $sueltos = [];
        foreach ($info as $n => $r) {
            if ($r['accion'] !== 'unico' || $r['caracteres'] < 30 || !isset($textos[$n])) {
                continue;
            }
            if ($r['area'] === self::SIN_AREA) {
                $sueltos[] = $n;
            } else {
                $porArea[$r['area']][] = $n;
            }
        }
        $areas = array_keys(array_filter($porArea, fn($l) => count($l) >= $minDocs));
        sort($areas);
        if (count($areas) < 2) {
            return [
                'disponible' => false,
                'motivo' => "Para que la IA aprenda a reconocer áreas, suba sus archivos organizados en carpetas "
                    . "(por ejemplo Finanzas/, Operaciones/…), con al menos $minDocs documentos con texto en cada una.",
            ];
        }

        $idx = array_flip($areas);
        $docs = [];
        $y = [];
        foreach ($areas as $a) {
            $lista = $porArea[$a];
            sort($lista);
            foreach ($lista as $n) {
                $docs[] = $n;
            }
        }
        $excluidas = array_values(array_diff(array_keys($porArea), $areas));
        if (count($docs) > $maxDocs) {      // límite de tiempo: muestra reproducible
            mt_srand((int) $m['semilla']);
            shuffle($docs);
            $docs = array_slice($docs, 0, $maxDocs);
            sort($docs);
        }
        foreach ($docs as $pos => $n) {
            $y[$pos] = $idx[$info[$n]['area']];
        }
        $k = count($areas);
        $texto = fn(int $pos): string => $textos[$docs[$pos]];
        $posiciones = array_keys($docs);

        [$train, $test] = Pipeline::dividir($posiciones, $y, (float) $m['prop_prueba'], (int) $m['semilla']);
        if (!$test || !$train) {
            return ['disponible' => false, 'motivo' => 'Hay pocos documentos por área para separar entrenamiento y prueba.'];
        }
        $tfidf = new TfIdf((int) $m['max_palabras']);
        $tfidf->ajustar(array_map($texto, $train));
        $bosque = new RandomForest(100, (int) $m['profundidad'], (int) $m['semilla']);
        $bosque->entrenar($tfidf->transformar(array_map($texto, $train)), array_map(fn($i) => $y[$i], $train), $k);
        $met = Metricas::calcular(
            array_map(fn($i) => $y[$i], $test),
            $bosque->predecir($tfidf->transformar(array_map($texto, $test))),
            $k
        );

        $imp = $bosque->importancias();
        $nombres = $tfidf->nombres();
        arsort($imp);
        $top = [];
        foreach (array_slice($imp, 0, 10, true) as $f => $v) {
            $top[] = ['palabra' => $nombres[$f], 'importancia' => round($v, 5)];
        }
        $porClase = [];
        foreach ($met['por_clase'] as $c => $v) {
            $porClase[] = ['area' => $areas[$c]] + $v;
        }

        // Sugerencia de área para archivos sueltos: modelo final con TODOS los documentos etiquetados
        $sugerencias = [];
        if ($sueltos) {
            $tf2 = new TfIdf((int) $m['max_palabras']);
            $tf2->ajustar(array_map($texto, $posiciones));
            $rf2 = new RandomForest(100, (int) $m['profundidad'], (int) $m['semilla']);
            $rf2->entrenar($tf2->transformar(array_map($texto, $posiciones)), $y, $k);
            $pred = $rf2->predecirConConfianza($tf2->transformar(array_map(fn($n) => $textos[$n], $sueltos)));
            foreach ($sueltos as $i => $n) {
                [$c, $conf] = $pred[$i];
                $sugerencias[] = ['n' => $n, 'ruta' => $info[$n]['ruta'], 'area' => $areas[$c], 'confianza' => round($conf, 3)];
            }
        }

        return [
            'disponible' => true,
            'areas' => $areas,
            'excluidas' => $excluidas,
            'documentos' => count($docs),
            'metricas' => [
                'accuracy' => $met['accuracy'], 'precision' => $met['precision'], 'recall' => $met['recall'], 'f1' => $met['f1'],
                'baseline' => $met['baseline'], 'n_train' => count($train), 'n_test' => count($test), 'por_clase' => $porClase,
            ],
            'matriz' => $met['matriz'],
            'top' => $top,
            'sugerencias' => $sugerencias,
        ];
    }
}
