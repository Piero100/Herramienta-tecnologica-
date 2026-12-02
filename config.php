<?php
declare(strict_types=1);

/** Parámetros centrales del sistema. Cambie aquí, no dentro de las clases. */
return [
    'dataset' => [
        'documentos' => 1000,   // documentos originales simulados
        'exactos'    => 50,     // copias exactas que se inyectan
        'similares'  => 30,     // casi-duplicados que se inyectan
        'semilla'    => 42,
    ],
    'modelo' => [
        'max_palabras'   => 1000,   // vocabulario TF-IDF
        'profundidad'    => 10,
        'semilla'        => 42,
        'prop_prueba'    => 0.2,
        'pliegues_cv'    => 5,
    ],
    'dedup' => [
        'permutaciones' => 128,
        'umbral'        => 0.8,
        'bandas'        => 32,
    ],
    // Modo "Mis archivos" (datos reales subidos por el usuario)
    'real' => [
        'carpeta'         => __DIR__ . '/salida/trabajos',
        'extensiones'     => ['pdf', 'docx', 'xlsx', 'txt', 'csv', 'md'],
        'max_archivos'    => 500,      // por trabajo
        'max_mb_archivo'  => 50,       // tamaño máximo por archivo
        'max_mb_total'    => 300,      // volumen total máximo por trabajo (también limita .zip descomprimidos)
        'max_chars_texto' => 100000,   // texto extraído por documento (para MinHash)
        'dedup_shingle'   => 3,        // casi-duplicados: compara grupos de 3 palabras seguidas (1 = palabras sueltas, más falsos positivos)
        'clasif_min_docs' => 6,        // documentos con texto que necesita cada carpeta (área) para que la IA aprenda de ella
        'clasif_max_docs' => 600,      // tope de documentos para entrenar (tiempo de proceso)
        'horas_retencion' => 24,       // los trabajos antiguos se borran solos
        'php_cli'         => '',       // ruta a php(.exe) de consola si no se detecta sola (ej. C:\\xampp\\php\\php.exe)
    ],
    'memoria' => '512M',
    'cache'   => __DIR__ . '/salida/cache',
];
