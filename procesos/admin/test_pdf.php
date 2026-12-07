<?php
// ⚠️ Solo para desarrollo. Bórralo o protégelo antes de producción.
error_reporting(E_ALL);
ini_set('display_errors', 1);

session_start();

require_once __DIR__ . '/../../includes/conexion.php';
require_once __DIR__ . '/certificado_pdf_controller.php';

// Parámetros por URL (cámbialos o usa ?id=2004&anio=2025)
$generador_id = isset($_GET['id'])   ? (int)$_GET['id']   : 2004;
$anio         = isset($_GET['anio']) ? (int)$_GET['anio'] : 2025;

// Bypass de permisos: simula sesión de admin
$_SESSION['usuario_rol'] = 'admin';
$_SESSION['usuario_id']  = 1;

try {
    $ctrl      = new CertificadoPdfController($conn);
    $resultado = $ctrl->generarCertificadoAprobacion($generador_id, $anio);

    // ✅ Verificación defensiva (por si el controlador está desactualizado)
    if (!is_array($resultado) || !array_key_exists('exito', $resultado)) {
        echo "<h3>⚠️ El controlador NO devolvió la clave 'exito'</h3>";
        echo "<p>Estás usando una versión antigua de <code>certificado_pdf_controller.php</code>. Actualízalo.</p>";
        echo "<pre>" . htmlspecialchars(print_r($resultado, true)) . "</pre>";
        exit;
    }

    if (!$resultado['exito']) {
        $msg_error = $resultado['error'] ?? '(sin mensaje)';
        echo "<pre style='color:red'>ERROR: " . htmlspecialchars($msg_error) . "</pre>";
        exit;
    }

    $ruta = $resultado['ruta_completa'] ?? '';

    if (!file_exists($ruta)) {
        echo "No se generó el archivo en: " . htmlspecialchars($ruta);
        exit;
    }

    // 1. Limpiar cualquier salida previa (warnings, espacios, ecos)
    while (ob_get_level()) {
        ob_end_clean();
    }

    // 2. Verificar que el archivo existe y tiene contenido
    if (!file_exists($ruta) || filesize($ruta) === 0) {
        die('El archivo PDF no existe o está vacío.');
    }

    // 3. Enviar headers estándar (no inventes Content-Type raros)
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($ruta) . '"');
    header('Content-Length: ' . filesize($ruta));

    // 4. Leer el archivo
    readfile($ruta);

    // 5. TERMINAR la ejecución. No dejes que se ejecute nada más después.
    exit;

} catch (Throwable $e) {
    echo "<pre style='color:red'>EXCEPTION: " . htmlspecialchars($e->getMessage()) . "</pre>";
    echo "<pre>" . htmlspecialchars($e->getTraceAsString()) . "</pre>";
}