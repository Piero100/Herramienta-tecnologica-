<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

/**
 * Pipeline sobre ARCHIVOS REALES (se ejecuta en segundo plano: procesar_trabajo.php <id>).
 *
 *  1. Lectura   : SHA-256 del archivo completo + extracción de texto
 *  2. Duplicados: exactos (SHA-256 del binario) y casi-duplicados (MinHash/LSH sobre el texto)
 *  3. Compresión: GZIP y LZMA sobre el archivo real; se conserva el menor y se VERIFICA descomprimiendo (SHA-256)
 *  4. Paquete   : ZIP con archivos comprimidos + manifiesto (JSON/CSV) que permite restaurar todo
 *
 * Política: solo los duplicados EXACTOS se eliminan (la operación es 100 % reversible: se referencian al original).
 * Los casi-duplicados NO se borran (se perdería información): se señalan y se cuantifica el ahorro potencial.
 */
final class ProcesadorReal
{
    private array $estado = [];
    private float $ultimo = 0.0;
    private array $eventos = [];
    private array $advertencias = [];
    private array $vivo = ['leidos' => 0, 'exactos' => 0, 'similares' => 0, 'comprimidos' => 0, 'bytes_antes' => 0, 'bytes_despues' => 0];

    private function __construct(private string $id)
    {
    }

    public static function ejecutar(string $id): void
    {
        $p = new self($id);
        try {
            $p->correr();
        } catch (Throwable $e) {
            error_log('[GYS FORMAL] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $p->estado['fase'] = 'error';
            $p->estado['error'] = 'No se pudo completar el procesamiento. Revise worker.log o el registro de errores del servidor.';
            $p->estado['actualizado'] = time();
            Trabajo::guardarEstado($id, $p->estado);
        }
    }

    // ------------------------------------------------------------------ utilidades

    public static function tam(int|float $b): string
    {
        if ($b >= 1073741824) {
            return number_format($b / 1073741824, 2) . ' GB';
        }
        if ($b >= 1048576) {
            return number_format($b / 1048576, 2) . ' MB';
        }
        if ($b >= 1024) {
            return number_format($b / 1024, 1) . ' KB';
        }
        return (int) $b . ' B';
    }

    private function evento(string $t): void
    {
        $this->eventos[] = $t;
        if (count($this->eventos) > 12) {
            array_shift($this->eventos);
        }
    }

    private function marcar(string $fase, int $actual, int $total, string $mensaje, int $desde, int $hasta, bool $forzar = false): void
    {
        $ahora = microtime(true);
        if (!$forzar && $ahora - $this->ultimo < 0.25) {
            return;
        }
        $this->ultimo = $ahora;
        $frac = $total > 0 ? $actual / $total : 1;
        $this->estado['fase'] = $fase;
        $this->estado['pct'] = (int) round($desde + ($hasta - $desde) * $frac);
        $this->estado['mensaje'] = $mensaje;
        $this->estado['vivo'] = $this->vivo;
        $this->estado['eventos'] = $this->eventos;
        $this->estado['advertencias'] = $this->advertencias;
        $this->estado['actualizado'] = time();
        Trabajo::guardarEstado($this->id, $this->estado);
    }

    /** Nombre único de cada archivo dentro del paquete / restauración (evita que dos "a.txt" se pisen). */
    private static function nombresUnicos(array $indice): array
    {
        $usados = [];
        $res = [];
        foreach ($indice as $f) {
            $nombre = $f['original'];
            if (isset($usados[strtolower($nombre)])) {
                $nombre = $f['n'] . '_' . $nombre;
            }
            $usados[strtolower($nombre)] = true;
            $res[$f['n']] = $nombre;
        }
        return $res;
    }

    // ------------------------------------------------------------------ pipeline

    private function correr(): void
    {
        $cfg = gys_config();
        $real = $cfg['real'];
        $d = Trabajo::dir($this->id);
        ini_set('memory_limit', $cfg['memoria']);
        set_time_limit(0);
        ignore_user_abort(true);
        $t0 = microtime(true);

        $op = Trabajo::leerJson($d . '/opciones.json') ?? [];
        $modo = in_array($op['compresion'] ?? '', ['adaptativa', 'gzip', 'lzma'], true) ? $op['compresion'] : 'adaptativa';
        $volGb = max(1.0, min(1000000.0, (float) ($op['volumen_real_gb'] ?? 500)));
        $costo = max(0.001, min(10.0, (float) ($op['costo_gb'] ?? 0.023)));

        $ix = Trabajo::leerJson($d . '/indice.json') ?? [];
        $indice = $ix['archivos'] ?? [];
        $omitidos = $ix['omitidos'] ?? [];
        if (!$indice) {
            throw new InvalidArgumentException('No hay archivos para procesar.');
        }
        usort($indice, fn($a, $b) => strnatcasecmp($a['original'], $b['original']));   // orden estable: el "original" es el primero
        $unicos = self::nombresUnicos($indice);
        $areas = ClasificadorReal::areas(array_column($indice, 'original', 'n'));
        $total = count($indice);

        $this->estado = array_merge(['id' => $this->id, 'inicio' => time(), 'total' => $total], Trabajo::estado($this->id) ?? []);

        // ================= 1. Lectura y extracción =================
        $info = [];
        $textos = [];
        $sinTexto = 0;
        $hayPdf = false;
        foreach ($indice as $i => $f) {
            $n = $f['n'];
            $ruta = $d . '/' . $f['archivo'];
            $sha = hash_file('sha256', $ruta);
            if ($sha === false) {
                throw new RuntimeException('No se pudo leer ' . $f['archivo']);
            }
            $texto = Extractor::extraer($ruta, $f['ext'], (int) $real['max_chars_texto']);
            file_put_contents($d . '/texto/' . $n . '.txt', $texto);
            $textos[$n] = $texto;
            $chars = mb_strlen($texto);
            $hayPdf = $hayPdf || $f['ext'] === 'pdf';
            if ($chars < 30) {
                $sinTexto++;
            }
            $info[$n] = [
                'n' => $n, 'ruta' => $f['original'], 'area' => $areas[$n], 'ruta_unica' => $unicos[$n], 'formato' => strtoupper($f['ext']),
                'bytes' => $f['bytes'], 'sha256' => $sha, 'caracteres' => $chars,
                'accion' => 'unico', 'copia_de' => null, 'similitud' => null,
                'algoritmo' => null, 'bytes_final' => null, 'verificado' => false,
                'bytes_gzip' => null, 'bytes_lzma' => null, 'en_paquete' => null, 'archivo_interno' => null,
            ];
            $this->vivo['leidos']++;
            $this->evento('Leído ' . $f['original'] . ' · ' . self::tam($f['bytes']) . ($chars >= 30 ? " · $chars caracteres de texto" : ' · sin texto extraíble'));
            $this->marcar('extraccion', $i + 1, $total, 'Leyendo archivos ' . ($i + 1) . '/' . $total, 0, 30);
        }
        if ($hayPdf && !Extractor::pdfDisponible()) {
            $this->advertencias[] = 'No se encontró «pdftotext» (poppler): los PDF solo se comparan por hash exacto, no por similitud de texto.';
        }
        if ($sinTexto > 0) {
            $this->advertencias[] = "$sinTexto archivo(s) sin texto extraíble: solo se detectarán sus duplicados exactos.";
        }
        $this->marcar('extraccion', $total, $total, 'Lectura completada', 0, 30, true);

        // ================= 2. Duplicados =================
        $vistos = [];
        foreach ($indice as $f) {
            $n = $f['n'];
            $sha = $info[$n]['sha256'];
            if (isset($vistos[$sha])) {
                $orig = $vistos[$sha];
                $info[$n]['accion'] = 'duplicado_exacto';
                $info[$n]['copia_de'] = $orig;
                $info[$n]['similitud'] = 1.0;
                $this->vivo['exactos']++;
                $this->evento('Duplicado EXACTO: ' . $f['original'] . ' = ' . $info[$orig]['ruta']);
            } else {
                $vistos[$sha] = $n;
            }
        }
        $this->marcar('duplicados', 0, 1, 'Buscando duplicados exactos (SHA-256)…', 30, 40, true);

        $docs = [];
        foreach ($indice as $f) {
            if ($info[$f['n']]['accion'] === 'unico' && $info[$f['n']]['caracteres'] >= 30) {
                $docs[] = ['id' => $f['n'], 'contenido_texto' => $textos[$f['n']]];
            }
        }
        if ($docs) {
            $dd = $cfg['dedup'];
            $res = (new Deduplicador($dd['permutaciones'], $dd['umbral'], $dd['bandas'], (int) ($real['dedup_shingle'] ?? 3)))->procesar($docs);
            foreach ($res['detalle'] as $x) {
                $n = (int) $x['id'];
                $info[$n]['accion'] = $x['tipo'] === 'exacto' ? 'mismo_texto' : 'casi_duplicado';
                $info[$n]['copia_de'] = (int) $x['copia_de'];
                $info[$n]['similitud'] = (float) $x['similitud'];
                $this->vivo['similares']++;
                $this->evento(($x['tipo'] === 'exacto' ? 'Mismo texto' : 'Casi-duplicado') . ': ' . $info[$n]['ruta'] . ' ≈ ' . $info[(int) $x['copia_de']]['ruta']
                    . ' (' . number_format($x['similitud'] * 100, 1) . ' %)');
            }
        }
        $this->marcar('duplicados', 1, 1, 'Duplicados identificados', 30, 40, true);

        // ================= 2b. Clasificación por área (IA sobre sus propios archivos) =================
        $this->marcar('clasificacion', 0, 1, 'Aprendiendo a reconocer las áreas de sus documentos…', 40, 50, true);
        $clasificacion = ClasificadorReal::analizar($info, $textos);
        if ($clasificacion['disponible']) {
            $this->evento('IA: acierta el área de ' . number_format($clasificacion['metricas']['accuracy'] * 100, 1) . ' % de los documentos de prueba (azar: '
                . number_format($clasificacion['metricas']['baseline'] * 100, 1) . ' %)');
        }
        unset($textos, $docs);
        $this->marcar('clasificacion', 1, 1, 'Áreas analizadas', 40, 50, true);

        // ================= 3. Compresión sobre el archivo real + verificación =================
        $comp = new Compresor();
        $xzOk = $comp->xzDisponible();
        if (!$xzOk) {
            $this->advertencias[] = 'El servidor no tiene el binario «xz»: LZMA se reemplazó por GZIP nivel 9.';
        }
        $porModo = ['adaptativa' => 0, 'gzip' => 0, 'lzma' => 0];
        $algoritmos = [];
        $hechos = 0;
        $noExactos = $total - $this->vivo['exactos'];

        foreach ($indice as $f) {
            $n = $f['n'];
            $orig = $d . '/' . $f['archivo'];
            $bytes = (int) $f['bytes'];
            $r = $info[$n];
            $this->vivo['bytes_antes'] += $bytes;

            if ($r['accion'] === 'duplicado_exacto') {
                @unlink($orig);                    // la copia se sustituye por una referencia al original (reversible)
                $r['algoritmo'] = '(referencia)';
                $r['bytes_final'] = 0;
                $info[$n] = $r;
                continue;
            }

            $gz = $d . '/comprimidos/' . $n . '.gz';
            $xz = $d . '/comprimidos/' . $n . '.xz';
            $szGz = $comp->gzipArchivo($orig, $gz) ? (int) filesize($gz) : PHP_INT_MAX;
            $szXz = ($xzOk && $comp->lzmaArchivo($orig, $xz)) ? (int) filesize($xz) : PHP_INT_MAX;
            $xzValido = $szXz !== PHP_INT_MAX;

            $mejorGz = min($szGz, $bytes);
            $porModo['gzip'] += $mejorGz;
            $porModo['lzma'] += $xzValido ? min($szXz, $bytes) : $mejorGz;
            $porModo['adaptativa'] += min($szGz, $szXz, $bytes);

            if ($modo === 'gzip') {
                [$alg, $sz] = ['GZIP', $szGz];
            } elseif ($modo === 'lzma') {
                [$alg, $sz] = $xzValido ? ['LZMA', $szXz] : ['GZIP*', $szGz];
            } else {
                [$alg, $sz] = ($xzValido && $szXz < $szGz) ? ['LZMA', $szXz] : ['GZIP', $szGz];
            }
            $base = $alg === 'LZMA' ? 'LZMA' : 'GZIP';
            $archivoComp = $base === 'LZMA' ? $xz : $gz;

            $verificado = false;
            if ($sz < $bytes) {   // solo se usa la compresión si realmente reduce el tamaño
                $tmp = $d . '/comprimidos/' . $n . '.chk';
                $verificado = $comp->descomprimirArchivo($archivoComp, $base, $tmp) && hash_file('sha256', $tmp) === $r['sha256'];
                @unlink($tmp);
                if (!$verificado) {
                    $this->advertencias[] = 'No se pudo verificar la compresión de ' . $r['ruta'] . '; se conservó sin comprimir.';
                }
            }
            if (!$verificado) {
                $alg = 'NINGUNO';
                $archivoComp = $d . '/comprimidos/' . $n . '.raw';
                if (!@copy($orig, $archivoComp) || hash_file('sha256', $archivoComp) !== $r['sha256']) {
                    throw new RuntimeException('No se pudo conservar ' . $r['ruta']);
                }
                $sz = $bytes;
                $verificado = true;
            }
            foreach ([$gz, $xz] as $tmpComp) {
                if ($tmpComp !== $archivoComp && is_file($tmpComp)) {
                    @unlink($tmpComp);
                }
            }
            @unlink($orig);

            $suf = $alg === 'LZMA' ? '.xz' : ($alg === 'NINGUNO' ? '.raw' : '.gz');
            $r['algoritmo'] = $alg;
            $r['bytes_final'] = $sz;
            $r['verificado'] = true;
            $r['bytes_gzip'] = $szGz === PHP_INT_MAX ? null : $szGz;
            $r['bytes_lzma'] = $xzValido ? $szXz : null;
            $r['archivo_interno'] = 'comprimidos/' . $n . $suf;
            $r['en_paquete'] = 'archivos/' . $r['ruta_unica'] . ($suf === '.raw' ? '' : $suf);
            $info[$n] = $r;

            $algoritmos[$alg] = ($algoritmos[$alg] ?? 0) + 1;
            $this->vivo['comprimidos']++;
            $this->vivo['bytes_despues'] += $sz;
            $hechos++;
            $this->evento($r['ruta'] . ' → ' . $alg . ' · ' . self::tam($bytes) . ' → ' . self::tam($sz)
                . ($sz < $bytes ? ' (−' . number_format((1 - $sz / $bytes) * 100, 1) . ' %)' : ' (sin ganancia: ya estaba comprimido)') . ' · verificado SHA-256');
            $this->marcar('compresion', $hechos, max(1, $noExactos), "Comprimiendo y verificando $hechos/$noExactos", 50, 92);
        }
        foreach ($info as $n => $r) {   // un duplicado exacto es tan verificable como su original
            if ($r['accion'] === 'duplicado_exacto') {
                $info[$n]['verificado'] = $info[$r['copia_de']]['verificado'];
            }
        }
        $this->marcar('compresion', 1, 1, 'Compresión verificada', 50, 92, true);

        // ================= 4. Resultados, manifiesto y paquete =================
        $this->marcar('empaquetado', 0, 1, 'Generando manifiesto y paquete…', 92, 100, true);
        $registros = array_values($info);
        $inicial = array_sum(array_column($registros, 'bytes'));
        $exactosBytes = 0;
        $potencial = 0;
        $final = 0;
        $contAccion = ['unico' => 0, 'duplicado_exacto' => 0, 'mismo_texto' => 0, 'casi_duplicado' => 0];
        $formatos = [];
        $verificados = 0;
        foreach ($registros as $r) {
            $contAccion[$r['accion']]++;
            $final += (int) $r['bytes_final'];
            if ($r['accion'] === 'duplicado_exacto') {
                $exactosBytes += $r['bytes'];
            } elseif ($r['accion'] !== 'unico') {
                $potencial += (int) $r['bytes_final'];
            }
            $verificados += $r['verificado'] ? 1 : 0;
            $a = $formatos[$r['formato']] ?? ['n' => 0, 'original' => 0, 'final' => 0, 'exactos' => 0, 'comp_original' => 0, 'comp_final' => 0];
            $a['n']++;
            $a['original'] += $r['bytes'];
            $a['final'] += (int) $r['bytes_final'];
            if ($r['accion'] === 'duplicado_exacto') {
                $a['exactos']++;
            } else {
                $a['comp_original'] += $r['bytes'];
                $a['comp_final'] += (int) $r['bytes_final'];
            }
            $formatos[$r['formato']] = $a;
        }
        ksort($formatos);
        foreach ($formatos as $k => $a) {
            $formatos[$k]['reduccion'] = $a['original'] > 0 ? 1 - $a['final'] / $a['original'] : 0.0;
            $formatos[$k]['ratio_compresion'] = $a['comp_original'] > 0 ? 1 - $a['comp_final'] / $a['comp_original'] : 0.0;
        }
        $modos = [];
        foreach ($porModo as $m => $kept) {
            $modos[$m] = ['bytes' => $kept, 'reduccion' => $inicial > 0 ? ($inicial - $kept) / $inicial : 0.0];
        }
        $redTotal = $inicial > 0 ? ($inicial - $final) / $inicial : 0.0;
        $ahorroGb = $volGb * $redTotal;

        $duplicados = [];
        foreach ($registros as $r) {
            if ($r['accion'] !== 'unico') {
                $duplicados[] = [
                    'n' => $r['n'], 'ruta' => $r['ruta'], 'copia_de' => $r['copia_de'], 'ruta_original' => $info[$r['copia_de']]['ruta'],
                    'tipo' => $r['accion'], 'similitud' => $r['similitud'], 'bytes' => $r['bytes'],
                ];
            }
        }

        $resultado = [
            'resumen' => [
                'archivos' => count($registros),
                'acciones' => $contAccion,
                'bytes' => ['inicial' => $inicial, 'tras_dedup' => $inicial - $exactosBytes, 'final' => $final],
                'reduccion' => [
                    'dedup' => $inicial > 0 ? $exactosBytes / $inicial : 0.0,
                    'total' => $redTotal,
                    'si_se_consolidan_similares' => $inicial > 0 ? ($inicial - ($final - $potencial)) / $inicial : 0.0,
                ],
                'potencial_similares_bytes' => $potencial,
                'modo' => $modo,
                'modos' => $modos,
                'formatos' => $formatos,
                'algoritmos' => $algoritmos,
                'verificados' => $verificados,
                'sin_texto' => $sinTexto,
                'xz' => $xzOk,
                'roi' => [
                    'volumen_real_gb' => $volGb, 'costo_gb' => $costo, 'ahorro_gb' => round($ahorroGb, 2),
                    'ahorro_mes' => round($ahorroGb * $costo, 2), 'ahorro_anio' => round($ahorroGb * $costo * 12, 2),
                ],
                'segundos' => round(microtime(true) - $t0, 2),
            ],
            'archivos' => $registros,
            'duplicados' => $duplicados,
            'clasificacion' => $clasificacion,
            'omitidos' => $omitidos,
            'advertencias' => $this->advertencias,
        ];
        Trabajo::guardarJson($d . '/resultado.json', $resultado);
        $this->escribirPaquete($d, $registros, $omitidos, $resultado['resumen']);

        $this->estado['fase'] = 'terminado';
        $this->estado['pct'] = 100;
        $this->estado['mensaje'] = 'Procesamiento completado';
        $this->estado['vivo'] = $this->vivo;
        $this->estado['eventos'] = $this->eventos;
        $this->estado['advertencias'] = $this->advertencias;
        $this->estado['actualizado'] = time();
        Trabajo::guardarEstado($this->id, $this->estado);
    }

    // ------------------------------------------------------------------ paquete y manifiesto

    private const COLUMNAS = ['n', 'ruta_original', 'area', 'formato', 'bytes_original', 'sha256', 'accion', 'copia_de_n', 'similitud',
                              'algoritmo', 'bytes_final', 'verificado_sha256', 'ruta_en_paquete'];

    private static function celda(mixed $v): mixed
    {
        // Evita inyección de fórmulas al abrir el CSV en Excel
        return (is_string($v) && preg_match('/^[=+\-@\t\r]/', $v)) ? "'" . $v : $v;
    }

    private static function csv(array $registros): string
    {
        $h = fopen('php://temp', 'w+');
        fputcsv($h, self::COLUMNAS, ',', '"', '\\');
        foreach ($registros as $r) {
            fputcsv($h, array_map([self::class, 'celda'], [
                $r['n'], $r['ruta'], $r['area'], $r['formato'], $r['bytes'], $r['sha256'], $r['accion'], $r['copia_de'] ?? '',
                $r['similitud'] ?? '', $r['algoritmo'], $r['bytes_final'], $r['verificado'] ? 'si' : 'no', $r['en_paquete'] ?? '',
            ]), ',', '"', '\\');
        }
        rewind($h);
        $s = (string) stream_get_contents($h);
        fclose($h);
        return "\xEF\xBB\xBF" . $s;   // BOM para que Excel lea bien las tildes
    }

    private function escribirPaquete(string $d, array $registros, array $omitidos, array $resumen): void
    {
        $manifiesto = [
            'generado' => date('c'), 'hash' => 'SHA-256', 'resumen' => $resumen,
            'archivos' => array_map(fn($r) => array_diff_key($r, ['archivo_interno' => 1, 'ruta_unica' => 1]), $registros),
            'omitidos' => $omitidos,
        ];
        $json = json_encode($manifiesto, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        $csv = self::csv($registros);
        file_put_contents($d . '/manifiesto.json', $json);
        file_put_contents($d . '/manifiesto.csv', $csv);

        $leeme = "PAQUETE OPTIMIZADO · GYS FORMAL\n\n"
            . "archivos/          documentos únicos comprimidos (.gz = GZIP, .xz = LZMA, sin sufijo = no se pudo reducir)\n"
            . "manifiesto.csv/json  qué se hizo con cada archivo, su SHA-256 original y, si es duplicado exacto, de cuál es copia\n\n"
            . "Los duplicados exactos NO están en el paquete: se restauran copiando el archivo original indicado en el manifiesto.\n"
            . "Para recuperar un archivo: gunzip archivo.gz   (o)   xz -d archivo.xz   y compare su SHA-256 con el manifiesto.\n";

        $zip = new ZipArchive();
        if ($zip->open($d . '/paquete_optimizado.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el paquete.');
        }
        foreach ($registros as $r) {
            if ($r['en_paquete'] !== null) {
                $zip->addFile($d . '/' . $r['archivo_interno'], $r['en_paquete']);
                $zip->setCompressionName($r['en_paquete'], ZipArchive::CM_STORE);   // ya están comprimidos
            }
        }
        $zip->addFromString('manifiesto.json', $json);
        $zip->addFromString('manifiesto.csv', $csv);
        $zip->addFromString('LEEME.txt', $leeme);
        $zip->close();
    }

    /**
     * Reconstruye TODOS los archivos originales (descomprimiendo y copiando los duplicados exactos) y comprueba su SHA-256.
     * Es la prueba de que la optimización no pierde información.
     * @return string ruta de un ZIP temporal (quien lo llama debe borrarlo)
     */
    public static function restaurar(string $id): string
    {
        $d = Trabajo::dir($id);
        $res = Trabajo::leerJson($d . '/resultado.json');
        if (!$res) {
            throw new RuntimeException('El trabajo no tiene resultado.');
        }
        $registros = [];
        foreach ($res['archivos'] as $r) {
            $registros[$r['n']] = $r;
        }
        $comp = new Compresor();
        $zipRuta = (string) tempnam(sys_get_temp_dir(), 'gysr');
        $temporales = [];
        $cache = [];
        $zip = new ZipArchive();
        if ($zip->open($zipRuta, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el ZIP de restauración.');
        }
        try {
            foreach ($registros as $r) {
                $fuente = $r['accion'] === 'duplicado_exacto' ? $registros[$r['copia_de']] : $r;
                $k = $fuente['n'];
                if (!isset($cache[$k])) {
                    $comprimido = $d . '/' . $fuente['archivo_interno'];
                    $tmp = (string) tempnam(sys_get_temp_dir(), 'gysd');
                    $temporales[] = $tmp;
                    $alg = str_ends_with($comprimido, '.xz') ? 'LZMA' : (str_ends_with($comprimido, '.gz') ? 'GZIP' : null);
                    $ok = $alg === null ? @copy($comprimido, $tmp) : $comp->descomprimirArchivo($comprimido, $alg, $tmp);
                    if (!$ok || hash_file('sha256', $tmp) !== $fuente['sha256']) {
                        throw new RuntimeException('La restauración de ' . $fuente['ruta'] . ' no coincide con su SHA-256.');
                    }
                    $cache[$k] = $tmp;
                }
                $zip->addFile($cache[$k], $r['ruta_unica']);
            }
            $zip->close();
        } catch (Throwable $e) {
            @unlink($zipRuta);
            throw $e;
        } finally {
            foreach ($temporales as $t) {
                if (is_file($t)) {
                    @unlink($t);
                }
            }
        }
        return $zipRuta;
    }
}
