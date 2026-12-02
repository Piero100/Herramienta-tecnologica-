<?php
declare(strict_types=1);

/**
 * Genera el dataset simulado de GYS FORMAL (equivalente al bloque de datos de prototipo_ml.py).
 * Incluye duplicados exactos y casi-duplicados para poder probar SHA-256 y MinHash.
 */
final class DataGenerator
{
    public const CATEGORIAS = ['Finanzas', 'Logística', 'RRHH', 'Operaciones'];
    private const TIPOS = ['pdf', 'docx', 'xlsx', 'txt'];

    private const CLAVES = [
        'Finanzas'    => ['factura', 'contabilidad', 'ventas', 'boleta', 'igv', 'pago', 'cobranza', 'asiento', 'balance', 'tributo',
                          'comprobante', 'cuenta', 'banco', 'ingreso', 'egreso', 'presupuesto', 'sunat', 'cliente', 'saldo', 'crédito'],
        'Logística'   => ['guía', 'remisión', 'despacho', 'transporte', 'almacén', 'inventario', 'pedido', 'entrega', 'ruta', 'carga',
                          'proveedor', 'stock', 'envío', 'flete', 'plásticos', 'recepción', 'distribución', 'camión', 'embalaje', 'kardex'],
        'RRHH'        => ['contrato', 'personal', 'planilla', 'sueldos', 'trabajador', 'vacaciones', 'boleta', 'cts', 'gratificación', 'asistencia',
                          'capacitación', 'selección', 'cese', 'beneficios', 'reglamento', 'evaluación', 'permiso', 'esSalud', 'puesto', 'contratación'],
        'Operaciones' => ['reporte', 'producción', 'máquina', 'operaciones', 'mantenimiento', 'turno', 'calidad', 'lote', 'maquinaria', 'insumos',
                          'proceso', 'planta', 'línea', 'rendimiento', 'parada', 'calibración', 'molde', 'extrusión', 'operario', 'orden'],
    ];

    public const DIFICULTADES = ['basica', 'realista'];

    /**
     * @param string $dificultad 'basica' = dataset original (muy separable);
     *                           'realista' = menos palabras propias y varias de otras áreas (vocabulario compartido).
     */
    public static function generar(int $n = 1000, int $exactos = 50, int $similares = 30, int $semilla = 42, string $dificultad = 'basica'): array
    {
        mt_srand($semilla);
        $filler = self::crearFiller(400);

        $docs = [];
        for ($i = 1; $i <= $n; $i++) {
            $cat = self::CATEGORIAS[$i % 4];
            $docs[] = [
                'id'              => $i,
                'contenido_texto' => "Documento $i de GYS FORMAL. " . self::cuerpo($cat, $filler, $dificultad === 'realista'),
                'tipo_archivo'    => self::TIPOS[mt_rand(0, 3)],
                'categoria_real'  => $cat,
                'tamano_kb'       => mt_rand(50, 4999),
            ];
        }

        // Duplicados exactos: copia fiel de los primeros registros (igual que el prototipo en Python)
        $exactos = min($exactos, $n);
        for ($k = 0; $k < $exactos; $k++) {
            $docs[] = $docs[$k];
        }

        // Casi-duplicados: mismo contenido, solo cambia el número de documento
        $similares = min($similares, $n);
        $base = min(100, $n - $similares);   // con n=1000 sigue siendo 100 (resultados idénticos a la versión anterior)
        for ($k = 0; $k < $similares; $k++) {
            $o = $docs[$base + $k];
            $nuevoId = 5000 + $k;
            $o['contenido_texto'] = str_replace("Documento {$o['id']} de", "Documento $nuevoId de", $o['contenido_texto']);
            $o['id'] = $nuevoId;
            $docs[] = $o;
        }
        return $docs;
    }

    private static function cuerpo(string $cat, array $filler, bool $realista = false): string
    {
        $claves = self::CLAVES[$cat];
        $p = [];
        for ($j = $realista ? mt_rand(4, 7) : mt_rand(10, 16); $j > 0; $j--) {
            $p[] = $claves[mt_rand(0, count($claves) - 1)];
        }
        if ($realista) {
            // Mezcla de áreas: 4 a 8 términos tomados de cualquier categoría (incluida la propia)
            for ($j = mt_rand(4, 8); $j > 0; $j--) {
                $otra = self::CLAVES[self::CATEGORIAS[mt_rand(0, 3)]];
                $p[] = $otra[mt_rand(0, count($otra) - 1)];
            }
        } elseif (mt_rand(1, 100) <= 30) { // ruido: una palabra de otra categoría
            $otra = self::CLAVES[self::CATEGORIAS[mt_rand(0, 3)]];
            $p[] = $otra[mt_rand(0, count($otra) - 1)];
        }
        for ($j = mt_rand(30, 50); $j > 0; $j--) {
            $p[] = $filler[mt_rand(0, count($filler) - 1)];
        }
        shuffle($p);
        return implode(' ', $p) . '.';
    }

    private static function crearFiller(int $n): array
    {
        $c = ['b', 'c', 'd', 'f', 'g', 'l', 'm', 'n', 'p', 'r', 's', 't', 'v', 'z'];
        $v = ['a', 'e', 'i', 'o', 'u'];
        $set = [];
        while (count($set) < $n) {
            $w = $c[mt_rand(0, 13)] . $v[mt_rand(0, 4)] . $c[mt_rand(0, 13)] . $v[mt_rand(0, 4)];
            if (mt_rand(0, 1)) {
                $w .= $c[mt_rand(0, 13)];
            }
            $set[$w] = true;
        }
        return array_keys($set);
    }
}
