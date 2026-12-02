<?php
declare(strict_types=1);
/**
 * GYS FORMAL - Herramienta de gestión con Machine Learning (consola).
 * Metodología CRISP-DM (Fases F2, F3 y F4). Usa el mismo Pipeline que el dashboard.
 *
 * Uso: php ejecutar_cli.php --ayuda
 */
require __DIR__ . '/src/Pipeline.php';

if (PHP_SAPI !== 'cli') {
    exit('Ejecute este script desde la consola.');
}

function linea(string $c = '='): void { echo str_repeat($c, 80) . "\n"; }
function pad(string $t, int $n): string { return $t . str_repeat(' ', max(0, $n - mb_strlen($t))); }
function pct(float $v): string { return number_format($v * 100, 2) . '%'; }

$a = getopt('', ['arboles::', 'compresion::', 'dificultad::', 'cv', 'volumen-gb::', 'costo-gb::', 'ayuda']);
if (isset($a['ayuda'])) {
    exit(<<<TXT
Uso: php ejecutar_cli.php [opciones]
  --arboles=100              árboles del Random Forest (10-200)
  --compresion=MODO          adaptativa (defecto) | inteligente | gzip | lzma
  --dificultad=NIVEL         basica (defecto) | realista
  --cv                       agrega validación cruzada de 5 pliegues
  --volumen-gb=500           volumen real de la empresa para el ROI
  --costo-gb=0.023           costo por GB-mes en la nube (USD)

TXT);
}
$op = Pipeline::opciones([
    'arboles' => $a['arboles'] ?? 100, 'compresion' => $a['compresion'] ?? 'adaptativa',
    'dificultad' => $a['dificultad'] ?? 'basica', 'cv' => isset($a['cv']),
    'volumen_real_gb' => $a['volumen-gb'] ?? 500, 'costo_gb' => $a['costo-gb'] ?? 0.023,
]);

linea();
echo "   GYS FORMAL - HERRAMIENTA DE GESTIÓN CON MACHINE LEARNING (PHP)\n";
echo "   Metodología: CRISP-DM (Fases F2, F3 y F4) · dataset: {$op['dificultad']} · compresión: {$op['compresion']}\n";
linea();

$docs = Pipeline::generarDataset($op['dificultad']);
$d = Pipeline::diagnostico($docs);
echo "\n>>> [OE2] INGESTA Y PREPROCESAMIENTO\n";
echo "-> Registros iniciales: {$d['registros']}\n-> Volumen inicial: " . number_format($d['volumen_mb'], 2) . " MB\n";

$r = Pipeline::ejecutar($docs, $op);
$m = $r['metricas'];

echo "\n>>> [OE3] MÓDULO 1: CLASIFICACIÓN AUTOMÁTICA (Random Forest, {$op['arboles']} árboles)\n";
echo "-> Entrenamiento / prueba (solo documentos únicos): {$m['n_train']} / {$m['n_test']}\n";
echo "-> Exactitud: " . pct($m['accuracy']) . "   (línea base «clase mayoritaria»: " . pct($m['baseline']) . ")\n";
echo "-> Precisión: " . pct($m['precision']) . " · Recall: " . pct($m['recall']) . " · F1: " . pct($m['f1']) . "\n";
if ($m['cv']) {
    echo "-> Validación cruzada ({$m['cv']['pliegues']} pliegues): exactitud " . pct($m['cv']['accuracy']['media']) .
         " ± " . pct($m['cv']['accuracy']['desviacion']) . "\n";
}

echo "\n>>> [OE3] MÓDULO 2: DEDUPLICACIÓN (SHA-256 + MinHash)\n";
$elim = $r['dedup']['exactos'] + $r['dedup']['similares'];
echo "-> Exactos: {$r['dedup']['exactos']} · Similares: {$r['dedup']['similares']} · Total: $elim (" . pct($elim / $r['dedup']['iniciales']) . ")\n";

echo "\n>>> [OE3] MÓDULO 3: COMPRESIÓN ({$op['compresion']})\n";
foreach ($r['algoritmos'] as $alg => $cant) {
    echo "-> $alg aplicado a $cant archivos\n";
}
if (!$r['xz']) {
    echo "   (*) El binario 'xz' no está disponible: LZMA se reemplazó por GZIP nivel 9.\n";
}
echo "-> Comparativa de modos (reducción total):\n";
foreach ($r['modos'] as $modo => $v) {
    echo "   " . pad($modo, 12) . pad(pct($v['reduccion']), 10) . number_format($v['volumen_mb'], 2) . " MB" . ($modo === $op['compresion'] ? '   <- usado' : '') . "\n";
}

linea();
echo ">>> [OE4] EVALUACIÓN TÉCNICA Y ROI\n";
linea();
echo "-> Volumen inicial:        " . number_format($r['volumen_mb']['inicial'], 2) . " MB\n";
echo "-> Tras deduplicar:        " . number_format($r['volumen_mb']['dedup'], 2) . " MB (-" . pct($r['reduccion']['dedup']) . ")\n";
echo "-> Final (dedup + comp.):  " . number_format($r['volumen_mb']['final'], 2) . " MB\n";
echo "-> REDUCCIÓN TOTAL:        " . pct($r['reduccion']['total']) . "\n";
echo "-> ROI sobre {$r['roi']['volumen_real_gb']} GB: ahorro " . number_format($r['roi']['ahorro_gb'], 2) . " GB ≈ USD " .
     number_format($r['roi']['ahorro_mes'], 2) . "/mes · USD " . number_format($r['roi']['ahorro_anio'], 2) . "/año\n";
linea();

echo "\n>>> TOP 10 PALABRAS CLAVE (XAI)\n";
foreach ($r['top'] as $t) {
    echo "   " . pad($t['palabra'], 16) . number_format($t['importancia'], 4) . "\n";
}
echo "\n>>> MÉTRICAS POR CATEGORÍA\n   " . pad('', 13) . pad('precisión', 11) . pad('recall', 11) . pad('F1', 11) . "soporte\n";
foreach ($m['por_clase'] as $c) {
    echo "   " . pad($c['categoria'], 13) . pad(pct($c['precision']), 11) . pad(pct($c['recall']), 11) . pad(pct($c['f1']), 11) . $c['soporte'] . "\n";
}
echo "\n>>> MATRIZ DE CONFUSIÓN (filas = real, columnas = predicho)\n   " . pad('', 12);
foreach ($r['categorias'] as $c) { echo pad($c, 13); }
echo "\n";
foreach ($r['matriz'] as $f => $fila) {
    echo "   " . pad($r['categorias'][$f], 12);
    foreach ($fila as $v) { echo pad((string) $v, 13); }
    echo "\n";
}

// Exportaciones: JSON completo + CSV de documentos optimizados
$dir = __DIR__ . '/salida';
if (!is_dir($dir)) { mkdir($dir, 0775, true); }
file_put_contents("$dir/resultados.json", json_encode(['generado' => date('c')] + $r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
$fh = fopen("$dir/documentos_optimizados.csv", 'w');
fwrite($fh, "\xEF\xBB\xBF");
fputcsv($fh, ['id', 'categoria_real', 'prediccion_ia', 'formato', 'tamano_mb', 'optimizado_mb', 'algoritmo'], ',', '"', '');
foreach ($r['filas'] as $f) { fputcsv($fh, array_values($f), ',', '"', ''); }
fclose($fh);
fputcsv($fh2 = fopen("$dir/duplicados_detectados.csv", 'w'), ['id', 'copia_de', 'tipo', 'similitud'], ',', '"', '');
foreach ($r['dedup']['detalle'] as $x) { fputcsv($fh2, array_values($x), ',', '"', ''); }
fclose($fh2);

echo "\n-> Exportado: salida/resultados.json, salida/documentos_optimizados.csv, salida/duplicados_detectados.csv\n";
echo "-> Tiempo: {$r['segundos']} s (dedup {$r['tiempos']['dedup']} · modelo {$r['tiempos']['modelo']} · compresión {$r['tiempos']['compresion']})\n";
echo "[FIN DE LA EJECUCIÓN]\n";
