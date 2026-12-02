<?php
declare(strict_types=1);

/**
 * Extracción de texto de archivos reales, en PHP puro.
 *   txt / csv / md : lectura directa (UTF-8 o ISO-8859-1)
 *   docx           : word/document.xml dentro del ZIP
 *   xlsx           : textos compartidos + valores de las hojas
 *   pdf            : binario externo `pdftotext` (poppler); si no existe, el PDF solo se compara por hash exacto
 */
final class Extractor
{
    private const LIMITE_XML = 30_000_000;   // bytes máximos leídos de un XML interno (protege de zip bombs)

    public static function pdfDisponible(): bool
    {
        static $r = null;
        if ($r !== null) {
            return $r;
        }
        if (!function_exists('proc_open')) {
            return $r = false;
        }
        $p = @proc_open(
            ['pdftotext', '-v'],
            [0 => ['file', Compresor::nulo(), 'r'], 1 => ['file', Compresor::nulo(), 'w'], 2 => ['file', Compresor::nulo(), 'w']],
            $pipes
        );
        if (!is_resource($p)) {
            return $r = false;
        }
        $codigo = proc_close($p);
        return $r = ($codigo !== 127 && $codigo !== -1);
    }

    public static function zipDisponible(): bool
    {
        return class_exists('ZipArchive');
    }

    /** Comprueba que el contenido corresponde a la extensión. @return string|null motivo de rechazo, o null si es válido */
    public static function validarFirma(string $ruta, string $ext): ?string
    {
        $f = @fopen($ruta, 'rb');
        if ($f === false) {
            return 'no se pudo leer';
        }
        $ini = (string) fread($f, 4096);
        fclose($f);
        switch ($ext) {
            case 'pdf':
                return str_contains($ini, '%PDF-') ? null : 'no es un PDF válido';
            case 'docx':
            case 'xlsx':
                return str_starts_with($ini, 'PK') ? null : "no es un .$ext válido";
            default:
                return str_contains($ini, "\0") ? 'contenido binario con extensión de texto' : null;
        }
    }

    public static function extraer(string $ruta, string $ext, int $maxChars): string
    {
        try {
            $t = match ($ext) {
                'txt', 'csv', 'md' => self::plano($ruta),
                'docx'             => self::docx($ruta),
                'xlsx'             => self::xlsx($ruta),
                'pdf'              => self::pdf($ruta),
                default            => '',
            };
        } catch (Throwable) {
            $t = '';
        }
        return mb_substr(self::normalizar($t), 0, $maxChars);
    }

    private static function plano(string $ruta): string
    {
        $raw = @file_get_contents($ruta, false, null, 0, 5 * 1024 * 1024);
        if ($raw === false) {
            return '';
        }
        $raw = (string) preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        return mb_check_encoding($raw, 'UTF-8') ? $raw : mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
    }

    private static function docx(string $ruta): string
    {
        if (!self::zipDisponible()) {
            return '';
        }
        $zip = new ZipArchive();
        if ($zip->open($ruta) !== true) {
            return '';
        }
        $xml = $zip->getFromName('word/document.xml', self::LIMITE_XML);
        $zip->close();
        if (!is_string($xml)) {
            return '';
        }
        $xml = (string) preg_replace('~</w:p>|<w:br\s*/?>~i', "\n", $xml);
        $xml = (string) preg_replace('~<w:tab\s*/?>~i', ' ', $xml);
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function xlsx(string $ruta): string
    {
        if (!self::zipDisponible()) {
            return '';
        }
        $zip = new ZipArchive();
        if ($zip->open($ruta) !== true) {
            return '';
        }
        $partes = [];
        $compartidos = $zip->getFromName('xl/sharedStrings.xml', self::LIMITE_XML);
        if (is_string($compartidos) && preg_match_all('~<t(?:\s[^>]*)?>(.*?)</t>~s', $compartidos, $m)) {
            $partes[] = implode("\n", $m[1]);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombre = (string) $zip->getNameIndex($i);
            if (!preg_match('~^xl/worksheets/sheet\d+\.xml$~', $nombre)) {
                continue;
            }
            $hoja = $zip->getFromName($nombre, self::LIMITE_XML);
            if (is_string($hoja) && preg_match_all('~<v>(.*?)</v>~s', $hoja, $v)) {
                $partes[] = implode(' ', $v[1]);
            }
        }
        $zip->close();
        return html_entity_decode(implode("\n", $partes), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function pdf(string $ruta): string
    {
        if (!self::pdfDisponible()) {
            return '';
        }
        $p = @proc_open(
            ['pdftotext', '-q', '-enc', 'UTF-8', '-nopgbrk', $ruta, '-'],
            [0 => ['file', Compresor::nulo(), 'r'], 1 => ['pipe', 'w'], 2 => ['file', Compresor::nulo(), 'w']],
            $pipes
        );
        if (!is_resource($p)) {
            return '';
        }
        $salida = stream_get_contents($pipes[1], 5 * 1024 * 1024);
        fclose($pipes[1]);
        proc_close($p);
        return is_string($salida) ? $salida : '';
    }

    private static function normalizar(string $t): string
    {
        $t = mb_convert_encoding($t, 'UTF-8', 'UTF-8');   // descarta bytes inválidos
        $t = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $t);
        $t = (string) preg_replace('/\s*\n\s*/u', "\n", $t);
        return trim($t);
    }
}
