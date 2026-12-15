<?php
session_start();
require_once __DIR__ . '/../includes/conexion.php';

// 1. Verificar sesión
if (!isset($_SESSION['usuario_id'], $_SESSION['usuario_rol'])) {
    http_response_code(403);
    exit('Sesión no válida');
}

$generador_id = (int)($_GET['id']   ?? 0);
$anio         = (int)($_GET['anio'] ?? 0);

if ($generador_id <= 0 || $anio <= 0) {
    http_response_code(400);
    exit('Parámetros inválidos');
}

$rol = $_SESSION['usuario_rol'];

// 2. Validar acceso según el rol
if ($rol === 'admin') {
    // Admin: acceso total, sin restricción por generador.
    // (Aquí podrías afinar por permisos extra si en el futuro tienes
    //  "admin de zona" o "admin de municipio".)
    $tiene_acceso = true;
} else {
    // Operador / generador: solo sus establecimientos asignados
    $stmt = $conn->prepare("
        SELECT COUNT(*) FROM usuario_generador
        WHERE usuario_id = ? AND generador_id = ?
    ");
    $stmt->execute([$_SESSION['usuario_id'], $generador_id]);
    $tiene_acceso = ((int)$stmt->fetchColumn()) > 0;
}

if (!$tiene_acceso) {
    error_log("❌ Acceso denegado: usuario {$_SESSION['usuario_id']} rol $rol → generador $generador_id");
    http_response_code(403);
    exit('No autorizado');
}

// 3. Ruta del PDF (fuera del árbol público idealmente)
$ruta = __DIR__ . "/../procesos/admin/certificados/certificado_aprobacion_{$generador_id}_{$anio}.pdf";

if (!file_exists($ruta)) {
    error_log("❌ PDF no encontrado: $ruta");
    http_response_code(404);
    exit('Certificado no encontrado');
}

// 4. Servir el archivo
while (ob_get_level()) ob_end_clean();
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . basename($ruta) . '"');
header('Content-Length: ' . filesize($ruta));
readfile($ruta);
exit;