Libreria incluida en el plugin: smalot/pdfparser (lector de PDF en PHP puro)
=====================================================================

Origen:     https://github.com/DenysMedvid/pdfparser (rama de smalot/pdfparser con soporte de PDF protegidos)
Version:    v2.13.2 (commit 021a1f4aad57a815f221a88f01e1d3d5aa89fc6e)
Licencia:   LGPL-3.0-or-later (ver LICENSE.txt en esta carpeta). El plugin es GPL v3 o posterior: son compatibles.
Uso:        local_saberpro_rag\local\extractor\pdf_source (la ingesta de documentos PDF).

Cambios respecto al original: UNO solo, mecanico. El namespace Smalot\PdfParser pasa a
local_saberpro_rag\vendor\Smalot\PdfParser en todos los archivos (namespace, use y los dos nombres de clase que se arman
como cadena en Encoding.php y PDFObject.php). Asi Moodle la carga sola desde classes/ (sin Composer ni autoloader propio) y no
choca con otra copia de la libreria que pueda traer otro plugin. No se toco ninguna logica.

Para actualizarla: bajar el release nuevo, copiar src/Smalot/PdfParser a esta carpeta, repetir el cambio de namespace
(sustituir "Smalot\PdfParser" por "local_saberpro_rag\vendor\Smalot\PdfParser", tambien en su forma con doble barra), comprobar
con cli/ingest_probe.php los PDF de prueba (uno cifrado, uno de PDF 1.6 con flujos de objetos) y purgar caches.
No necesita ninguna extension fuera de las que Moodle ya exige (iconv, zlib, mbstring, openssl).
