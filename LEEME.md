# GYS FORMAL · Optimizador de archivos con Machine Learning (PHP)

Herramienta web que analiza **los archivos que usted sube** (PDF, DOCX, XLSX, TXT, CSV, MD, carpetas o `.zip`) y le muestra
qué contienen, qué está repetido, a qué área pertenece cada documento y cuánto espacio (y dinero) puede ahorrar.
Metodología CRISP-DM. PHP puro, sin librerías externas y **sin internet** (Chart.js va incluido).

## Cómo usarlo

| Qué | Comando |
|---|---|
| Interfaz web | `cd public && php -d upload_max_filesize=64M -d post_max_size=320M -d max_file_uploads=500 -S localhost:8000` → http://localhost:8000 (o copiar la carpeta a `htdocs` de XAMPP y abrir `/gysformal-ml/public/`) |
| Pruebas del modo web (archivos reales) | `php tests/run_real.php` |
| Banco de pruebas simulado (solo consola) | `php ejecutar_cli.php` · `php tests/run.php` |

Requisitos: PHP 8.1+ con `mbstring` y **zip** (XAMPP: quitar `;` de `extension=zip` en `php.ini`).
Opcionales: `pdftotext` (poppler) para leer el texto de los PDF y `xz` para LZMA; sin ellos el sistema avisa y usa
solo el hash exacto en los PDF y GZIP nivel 9 en lugar de LZMA.
Si en Windows no se detecta el PHP de consola, indique su ruta en `config.php` → `real.php_cli` (ej. `C:\xampp\php\php.exe`).

## Qué cambió en esta versión

**Interfaz**
- Una sola pantalla con tres momentos: **elegir archivos → analizar (progreso en vivo) → resultados**. Se eliminaron las pestañas,
  el panel lateral de parámetros y todo lo que dependía del dataset simulado.
- Lenguaje simple: titular con el espacio que se puede liberar, tres cifras clave y secciones en orden:
  diagnóstico, ahorro, repetidos, organización con IA y lista completa de archivos.
- Los términos técnicos (matriz de confusión, métricas por área, palabras clave, comparación de modos de compresión)
  quedaron en el desplegable **«Detalle técnico (para el informe)»**.
- Arrastrar y soltar (también carpetas), vista móvil y navegación por teclado. Ya no se usa Bootstrap.

**Todo parte de sus archivos**
- **Diagnóstico**: formatos, espacio por carpeta, archivos más pesados, repetidos y archivos sin texto legible, calculados sobre lo subido.
- **IA por áreas**: la carpeta donde guarda cada documento es su área (Finanzas/, Operaciones/…). Con eso se entrena TF-IDF + Random Forest
  (solo con documentos únicos, sin fuga de datos), se mide la exactitud frente a la línea base y se **sugiere un área** para los archivos sueltos.
  Requiere al menos 2 carpetas con 6 documentos con texto cada una (`config.php` → `real.clasif_min_docs`); si no, la interfaz lo explica y no inventa resultados.
- **ROI**: se calcula con el % de reducción real de sus archivos, proyectado al volumen y costo GB-mes que usted indique en «Ajustes».

**Corrección importante: casi-duplicados**
- Antes, MinHash comparaba los documentos como *conjuntos de palabras sueltas*: dos documentos distintos con el mismo vocabulario
  (informes con plantilla) salían como casi-copias. Ahora, en el modo web, se comparan **grupos de 3 palabras seguidas**
  (`config.php` → `real.dedup_shingle`; `1` devuelve el comportamiento anterior). El banco simulado no cambia.

## Cómo funciona por dentro

1. **Lectura**: SHA-256 del archivo completo y extracción de texto (DOCX/XLSX leyendo su XML; PDF con `pdftotext`).
2. **Repetidos**: *exactos* por SHA-256 y *casi-duplicados* por MinHash/LSH sobre el texto.
3. **IA por áreas** (si hay carpetas suficientes).
4. **Compresión real** GZIP/LZMA (se conserva el menor; si no reduce, se deja igual) con verificación: se descomprime y se compara el SHA-256.
5. **Paquete** `.zip` con manifiesto CSV/JSON y botón **«Restaurar originales»**, que reconstruye todo y comprueba byte a byte que no se perdió nada.

**Política de seguridad de datos**: solo los duplicados *exactos* se eliminan (se sustituyen por una referencia al original, 100 % reversible).
Los casi-duplicados **no se borran**: se señalan, se pueden comparar lado a lado y se informa el ahorro *potencial*.

`public/subir.php` guarda los archivos en `salida/trabajos/<id>/` y lanza `procesar_trabajo.php` en segundo plano; el navegador consulta
`public/estado.php` cada ~0,8 s. Los trabajos se borran solos a las 24 h. Límites en `config.php` → `real`: 500 archivos, 50 MB por archivo, 300 MB por trabajo.

## Qué conviene decir en la tesis

- DOCX/XLSX son ZIP internamente y muchos PDF ya vienen comprimidos: GZIP/LZMA casi no los reduce. Con datos reales el ahorro viene sobre todo de la **deduplicación**.
- La IA aprende de la organización por carpetas que ya tiene la empresa: si hay documentos mal ubicados, el modelo reproduce ese error. La exactitud debe interpretarse junto con la línea base y el número de documentos de prueba.
- Con pocos documentos por área, la exactitud tiene mucha variabilidad (un documento de prueba mal clasificado cambia varios puntos).
- Los PDF escaneados (imágenes) no tienen texto: solo se detectan sus duplicados exactos (OCR queda fuera de alcance).
- Extracción de XLSX: se leen textos y valores de celda, no fórmulas ni formato.
- El ROI usa un costo por GB-mes fijo y asume que el resto de los datos se comporta como la muestra subida; no incluye costos de procesamiento ni de migración.
- El Random Forest es una implementación propia en PHP: sirve para cientos de documentos (tope `real.clasif_max_docs` = 600), no para millones.
