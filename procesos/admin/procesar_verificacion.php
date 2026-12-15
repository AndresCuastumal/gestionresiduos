<?php
session_start();
require_once '../../includes/conexion.php';
//require_once '../../includes/enviar_correo.php';
require_once '../../includes/generar_certificado.php'; // Función para generar PDF

// ✅ NUEVO: Incluir el controlador de revisiones
require_once 'revisiones_controller.php';
$revisionController = new RevisionesController($conn);

// Verificar que el usuario es técnico
if ($_SESSION['rol'] != 'admin') {
    header("Location: ../../vistas/admin/verificacion_reportes_view.php");
    exit();
}

$generador_id = $_POST['generador_id'];
$anio = $_POST['anio'];
$email_usuario = $_POST['email_usuario'];
$nombre_usuario = $_POST['nombre_usuario'];
$nombre_generador = $_POST['nombre_generador'];
$decision_final = $_POST['decision_final'];

try {
    // ✅ NUEVO: Obtener el ID de la revisión anual para el histórico
    $stmt = $conn->prepare("SELECT id FROM revisiones_anuales WHERE generador_id = ? AND anio = ?");
    $stmt->execute([$generador_id, $anio]);
    $revision_anual_id = (int)$stmt->fetchColumn();

    // Actualizar estado de los reportes
    if ($decision_final == 'aprobado') {
        // ... (código existente para aprobar reportes) ...
        $stmt = $conn->prepare("UPDATE reporte_mensual SET estado = 'aprobado' WHERE generador_id = ? AND anio = ?");
        $stmt->execute([$generador_id, $anio]);
        
        $stmt = $conn->prepare("UPDATE reporte_anual_adicional SET estado = 'aprobado' WHERE generador_id = ? AND anio = ?");
        $stmt->execute([$generador_id, $anio]);
        
        $stmt = $conn->prepare("UPDATE contingencias SET estado = 'aprobado' WHERE generador_id = ? AND anio = ?");
        $stmt->execute([$generador_id, $anio]);
        
        // ... (código existente para enviar correo de aprobación) ...
        $certificado_path = generarCertificado($generador_id, $anio, $nombre_usuario, $nombre_generador);
        
        $mail = configurarMailer();
        // ... resto del correo ...

        if ($mail->send()) {
            $_SESSION['mensaje_exito'] = "Reporte aprobado y certificado enviado al usuario.";
        } else {
            $_SESSION['error'] = "Reporte aprobado pero error al enviar el correo: " . $mail->ErrorInfo;
        }
        
    } else {
        // Rechazar reportes
        $razon_rechazo = $_POST['razon_rechazo'];
        
        $stmt = $conn->prepare("UPDATE reporte_mensual SET estado = 'rechazado', observaciones = ? WHERE generador_id = ? AND anio = ?");
        $stmt->execute([$razon_rechazo, $generador_id, $anio]);
        
        $stmt = $conn->prepare("UPDATE reporte_anual_adicional SET estado = 'rechazado', observaciones = ? WHERE generador_id = ? AND anio = ?");
        $stmt->execute([$razon_rechazo, $generador_id, $anio]);
        
        $stmt = $conn->prepare("UPDATE contingencias SET estado = 'rechazado', observaciones = ? WHERE generador_id = ? AND anio = ?");
        $stmt->execute([$razon_rechazo, $generador_id, $anio]);
        
        // ✅ NUEVO: Guardar en el histórico (como es un rechazo general, lo guardamos para los 3 formularios)
        if ($revision_anual_id > 0) {
            $revisor_id = $_SESSION['usuario_id'] ?? null;
            $revisor_nombre = $nombre_usuario ?? $_SESSION['usuario_nombre'] ?? 'Admin';

            // Registrar para Mensual
            $revisionController->registrarObservacion(
                $revision_anual_id, $generador_id, $anio, 'mensual', 
                $razon_rechazo, 'rechazado', $revisor_id, $revisor_nombre
            );
            
            // Registrar para Accidentes
            $revisionController->registrarObservacion(
                $revision_anual_id, $generador_id, $anio, 'accidentes', 
                $razon_rechazo, 'rechazado', $revisor_id, $revisor_nombre
            );
            
            // Registrar para Contingencias
            $revisionController->registrarObservacion(
                $revision_anual_id, $generador_id, $anio, 'contingencias', 
                $razon_rechazo, 'rechazado', $revisor_id, $revisor_nombre
            );
        }
        
        // ... (código existente para enviar correo de rechazo) ...
        $mail = configurarMailer();
        // ... resto del correo ...
        
        if ($mail->send()) {
            $_SESSION['mensaje_exito'] = "Reporte rechazado y notificación enviada al usuario.";
        } else {
            $_SESSION['error'] = "Reporte rechazado pero error al enviar el correo: " . $mail->ErrorInfo;
        }
    }
    
    header("Location: ../vistas/verificacion_reportes_view.php");
    exit();
    
   
} catch (Exception $e) {
    $_SESSION['error'] = "Error al procesar la verificación: " . $e->getMessage();
    header("Location: ../vistas/detalle_verificacion_view.php?generador_id=$generador_id&anio=$anio");
    exit();
}
?>