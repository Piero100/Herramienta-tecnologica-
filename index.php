<?php
declare(strict_types=1);
$v = static fn(string $f): string => $f . '?v=' . (int) @filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>GYS Formal · Optimizador de archivos</title>
<link rel="stylesheet" href="<?= $v('assets/app.css') ?>">
</head>
<body>

<header class="cabecera">
  <div class="contenedor fila">
    <span class="marca">GYS Formal</span>
    <span class="sub">Optimizador de archivos</span>
  </div>
</header>

<main class="contenedor">

  <!-- 1 · Subir -->
  <section id="paso-subir" class="bloque">
    <h1>Descubra cuánto espacio puede liberar</h1>
    <p class="lead">Suba sus documentos y le mostramos qué hay en ellos, qué está repetido y cuánto puede ahorrar.
      Sus archivos originales no se tocan.</p>

    <div id="zona" class="zona" tabindex="-1">
      <svg class="zona-ico" viewBox="0 0 24 24" width="36" height="36" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5"/><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>
      <p class="zona-t">Arrastre aquí sus archivos o una carpeta</p>
      <p class="zona-s">PDF, Word, Excel, TXT, CSV, MD o ZIP</p>
      <div class="botones">
        <label class="btn btn-sec" for="inArchivos">Elegir archivos</label>
        <label class="btn btn-sec" for="inCarpeta">Elegir carpeta</label>
      </div>
      <input type="file" id="inArchivos" class="oculto" multiple accept=".pdf,.docx,.xlsx,.txt,.csv,.md,.zip">
      <input type="file" id="inCarpeta" class="oculto" webkitdirectory multiple>
    </div>

    <div id="seleccion" class="seleccion oculto" aria-live="polite">
      <div class="sel-cab">
        <div>
          <p class="sel-t" id="selTitulo"></p>
          <p class="sel-s" id="selDetalle"></p>
        </div>
        <button type="button" class="enlace" id="btnQuitar">Quitar todo</button>
      </div>
      <ul class="chips" id="selFormatos"></ul>
      <p class="aviso-suave" id="selAreas"></p>

      <details class="ajustes">
        <summary>Ajustes (opcional)</summary>
        <div class="ajustes-grid">
          <label>Cómo reducir el tamaño
            <select id="compresion">
              <option value="adaptativa" selected>Automático (recomendado)</option>
              <option value="gzip">Más rápido</option>
              <option value="lzma">Máxima reducción</option>
            </select>
          </label>
          <label>Espacio total que usa su empresa (GB)
            <input type="number" id="volReal" value="500" min="1" step="10">
          </label>
          <label>Costo por GB al mes en la nube (USD)
            <input type="number" id="costoGb" value="0.023" min="0.001" max="10" step="0.001">
          </label>
        </div>
        <p class="nota">Estos dos últimos datos solo sirven para estimar su ahorro en dinero.</p>
      </details>

      <button type="button" class="btn btn-pri" id="btnAnalizar">Analizar mis archivos</button>
    </div>

    <div id="msgSubir" aria-live="polite"></div>
  </section>

  <!-- 2 · Progreso -->
  <section id="paso-progreso" class="bloque oculto" aria-live="polite">
    <h2>Analizando sus archivos</h2>
    <div class="barra"><div class="barra-in" id="barra" style="width:0%"></div></div>
    <p class="progreso-msg" id="progMsg">Preparando…</p>
    <ol class="pasos" id="pasos">
      <li data-f="extraccion">Leer sus archivos</li>
      <li data-f="duplicados">Buscar archivos repetidos</li>
      <li data-f="clasificacion">Reconocer áreas con IA</li>
      <li data-f="compresion">Reducir el tamaño</li>
      <li data-f="empaquetado">Verificar y empaquetar</li>
    </ol>
    <div id="progAdv"></div>
    <details class="vivo">
      <summary>Ver lo que hace el sistema</summary>
      <ul id="progEventos" class="eventos"></ul>
    </details>
  </section>

  <!-- 3 · Resultados -->
  <section id="paso-resultado" class="oculto">

    <div class="bloque titular">
      <h2 id="rTitular"></h2>
      <p class="lead" id="rSub"></p>
      <div class="cifras">
        <div><span class="cifra" id="cArchivos"></span><span class="cifra-t">archivos analizados</span><span class="cifra-s" id="cArchivosS"></span></div>
        <div><span class="cifra" id="cRepetidos"></span><span class="cifra-t">repetidos exactos</span><span class="cifra-s" id="cRepetidosS"></span></div>
        <div><span class="cifra" id="cAhorro"></span><span class="cifra-t">de ahorro al año (USD)</span><span class="cifra-s" id="cAhorroS"></span></div>
      </div>
      <div class="botones" id="rDescargas"></div>
    </div>

    <div id="rAvisos"></div>

    <div class="bloque">
      <h3>Diagnóstico de sus archivos</h3>
      <ul class="hallazgos" id="rHallazgos"></ul>
      <div class="graficos">
        <figure><figcaption>Espacio por formato</figcaption><div class="caja"><canvas id="gFormato" aria-label="Espacio por formato"></canvas></div></figure>
        <figure id="figAreas"><figcaption id="gAreasT">Espacio por carpeta</figcaption><div class="caja"><canvas id="gAreas" aria-label="Espacio por carpeta"></canvas></div></figure>
      </div>
      <h4>Los archivos más pesados</h4>
      <ol class="top" id="rPesados"></ol>
    </div>

    <div class="bloque">
      <h3>Cuánto se puede ahorrar</h3>
      <div class="comp" id="rBarras"></div>
      <p class="nota" id="rNotaAhorro"></p>
    </div>

    <div class="bloque">
      <h3>Archivos repetidos</h3>
      <p class="nota">Los <b>exactos</b> se reemplazan por una referencia al original y se pueden restaurar. Los <b>parecidos</b> no se borran: usted decide qué hacer con ellos.</p>
      <div class="tabla-scroll" id="rDupWrap"><table class="tabla"><thead><tr><th>Archivo</th><th>Es copia de</th><th>Tipo</th><th class="num">Similitud</th><th class="num">Tamaño</th><th></th></tr></thead><tbody id="rDup"></tbody></table></div>
    </div>

    <div class="bloque" id="bloqueIA">
      <h3>Organización con inteligencia artificial</h3>
      <div id="rIA"></div>
    </div>

    <div class="bloque">
      <details class="plegable" id="detArchivos">
        <summary>Ver todos los archivos <span id="detArchivosN"></span></summary>
        <input type="search" id="buscar" class="buscar" placeholder="Buscar por nombre o carpeta" aria-label="Buscar archivo">
        <div class="tabla-scroll alta"><table class="tabla"><thead><tr><th>Archivo</th><th>Formato</th><th class="num">Original</th><th class="num">Final</th><th class="num">Reducción</th><th>Estado</th></tr></thead><tbody id="rArchivos"></tbody></table></div>
        <p class="nota" id="rOmitidos"></p>
      </details>

      <details class="plegable">
        <summary>Detalle técnico (para el informe)</summary>
        <h4>Por formato</h4>
        <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Formato</th><th class="num">Archivos</th><th class="num">Original</th><th class="num">Final</th><th class="num">Reducción total</th><th class="num">Solo compresión</th></tr></thead><tbody id="tFormatos"></tbody></table></div>
        <h4>Modos de compresión comparados</h4>
        <div class="tabla-scroll"><table class="tabla"><thead><tr><th>Modo</th><th class="num">Tamaño final</th><th class="num">Reducción</th></tr></thead><tbody id="tModos"></tbody></table></div>
        <div id="tIA"></div>
        <p class="nota" id="tNotas"></p>
      </details>
    </div>

    <div class="bloque fin">
      <button type="button" class="btn btn-sec" id="btnNuevo">Analizar otros archivos</button>
    </div>
  </section>

</main>

<footer class="pie contenedor">Tesista: Piero Benavides · UTP · Herramienta tecnológica de gestión con Machine Learning. Los archivos subidos se borran solos del servidor a las 24 horas.</footer>

<dialog id="dlgComparar" class="dialogo" aria-labelledby="cmpTitulo">
  <div class="dlg-cab"><h4 id="cmpTitulo">Comparación de documentos</h4><button type="button" class="enlace" id="cmpCerrar">Cerrar</button></div>
  <p class="nota" id="cmpResumen"></p>
  <div class="cmp">
    <div><p class="cmp-n" id="cmpNomA"></p><div class="cmp-texto" id="cmpA"></div></div>
    <div><p class="cmp-n" id="cmpNomB"></p><div class="cmp-texto" id="cmpB"></div></div>
  </div>
</dialog>

<script src="assets/vendor/chart.umd.min.js"></script>
<script src="<?= $v('assets/app.js') ?>"></script>
</body>
</html>
