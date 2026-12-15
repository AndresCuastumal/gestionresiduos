<?php
require_once __DIR__ . '/../../vendor/autoload.php';
require_once '../../includes/conexion.php';
require_once '../../procesos/admin/revisiones_controller.php';
require_once '../../procesos/admin/reporte_mensual_controller.php';

// Verificar sesión y permisos de admin
session_start();
if (!isset($_SESSION['usuario_id']) || $_SESSION['usuario_rol'] !== 'admin') {
    header("Location: ../login/login.php");
    exit();
}

if (!isset($_GET['generador_id']) || !isset($_GET['anio'])) {
    header("Location: ../admin/listado_revisiones_view.php");
    exit();
}

$generador_id = $_GET['generador_id'];
$anio = $_GET['anio'];

$revisionController = new RevisionesController($conn);
$mensualController = new ReporteMensualController($conn);

// Obtener datos
$revision = $revisionController->obtenerRevision($generador_id, $anio);
$generador = $mensualController->obtenerDatosGenerador($generador_id);
$reportes_existentes = $mensualController->obtenerReportesExistentes($generador_id, $anio);

// Verificar si la revisión está finalizada o si el estado general es rechazado/aprobado
$estadoGeneral = $revision['estado_general'] ?? '';
$estaFinalizado = $revisionController->estaFinalizado($generador_id, $anio);
$estadoMensual = $revision['formulario_mensual'] ?? '';
$estadosRestrictivos = ['rechazado', 'aprobado'];

// Determinar si el formulario debe estar bloqueado
$formularioBloqueado = $estaFinalizado || in_array($estadoMensual, $estadosRestrictivos);
$mensajeBloqueo = '';

// ✅ NUEVA LÓGICA: Bloquear si está pendiente y la fecha límite pasó (20 de febrero)
if ($estadoMensual === 'pendiente') {
    $fechaLimite = $_SESSION['activacion']; // 20 de febrero del año actual
    $fechaActual = date('Y-m-d');
    
    // Si la fecha actual es mayor a la fecha límite (20 de febrero)
    if ($fechaActual > $fechaLimite) {
        $formularioBloqueado = true;
        
        // Opcional: Agregar mensaje informativo
        $mensajeBloqueo = "Este formulario está bloqueado porque la fecha de máxima de revisión (20 de febrero) ha pasado.";
    }
}

// ✅ NUEVO: Obtener información de intentos
$infoIntentos = $revisionController->obtenerInfoIntentos($generador_id, $anio);
$permiteCorreccion = $revisionController->puedeReenviarCorreccion($generador_id, $anio);

//procesar formulario de revisión
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Si el formulario está bloqueado, no permitir edición
    if ($formularioBloqueado) {
        $_SESSION['warning'] = "Esta revisión no puede ser modificada porque ya ha sido finalizada o tiene un estado definitivo.";
        header("Location: listado_revisiones_view.php");
        exit();
    }
    
    $estado = $_POST['estado'];
    $observaciones = $_POST['observaciones'] ?? '';
    
    // ✅ NUEVO: Validación adicional - Si intenta rechazar y ya no tiene intentos
    if ($estado === 'rechazado' && !$permiteCorreccion) {
        $_SESSION['error'] = "El generador ya ha agotado su única oportunidad de corrección. No puede rechazar este formulario nuevamente.";
        header("Location: revisar_formulario_mensual.php?generador_id=$generador_id&anio=$anio");
        exit();
    }
    
    $data = [
        'formulario_mensual' => $estado,
        'observaciones_mensual' => $observaciones,
        'revisado_por' => $_SESSION['usuario_id'],
        'estado_general' => 'pendiente', // Se calculará automáticamente
        'generador_id' => $generador_id,
        'anio' => $anio
    ];
    
    try {
    if ($revisionController->actualizarRevision($data)) {
        $_SESSION['success'] = "Revisión del reporte mensual actualizada correctamente";
        
        // ✅ NUEVO: Registrar la observación en el histórico
        if ($estado === 'rechazado' || !empty($observaciones)) {
            $stmt_rev = $conn->prepare("SELECT id FROM revisiones_anuales WHERE generador_id = ? AND anio = ?");
            $stmt_rev->execute([$generador_id, $anio]);
            $revision_anual_id = (int)$stmt_rev->fetchColumn();

            if ($revision_anual_id > 0) {
                $revisionController->registrarObservacion(
                    $revision_anual_id,
                    $generador_id,
                    $anio,
                    'mensual',   // ✅ CORREGIDO: era 'accidentes'
                    $observaciones,
                    $estado === 'rechazado' ? 'rechazado' : 'correccion',
                    $_SESSION['usuario_id'],
                    $_SESSION['usuario_nombre'] ?? null
                );
            }
        }
        // ✅ FIN NUEVO
        
        $siguiente_formulario = $revisionController->determinarSiguienteFormulario($generador_id, $anio);
        
        if ($revisionController->verificarFormulariosCompletos($generador_id, $anio)) {
            $_SESSION['info'] = "¡Todos los formularios han sido aprobados!";
        }
        
        header("Location: $siguiente_formulario");
        exit();
    } else {
        $_SESSION['error'] = "Error al actualizar la revisión";
    }
    } catch (Exception $e) {
        $_SESSION['error'] = $e->getMessage();
    }
}

include '../../includes/header.php';
?>
    <!-- Contenedor principal -->
    <div class="container my-4">
        <!-- Breadcrumb -->
        <nav class="mb-3">
            <div class="nav nav-tabs custom-tabs" role="tablist">                
                <a class="nav-link active" href="#">
                    <i class="bi bi-clipboard-data me-1"></i>Reporte Mensual de Residuos
                </a>                
                
                <a class="nav-link" href="revisar_formulario_accidentes.php?generador_id=<?= $generador_id ?>&anio=<?= $anio ?>">
                    <i class="bi bi-clipboard-check me-2"></i>Capacitaciones, accidentes y auditorías
                </a>
                <a class="nav-link" href="revisar_formulario_contingencias.php?generador_id=<?= $generador_id ?>&anio=<?= $anio ?>">
                    <i class="bi bi-exclamation-triangle me-1"></i>Plan de Contingencias
                </a>
            </div>
        </nav>

        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2><i class="bi bi-clipboard-check me-2"></i>Revisión - Reporte Mensual de Residuos</h2>
            <a href="listado_revisiones_view.php?<?= http_build_query([
                'tipo_sujeto' => $_GET['tipo_sujeto'] ?? '',
                'estado_general' => $_GET['estado_general'] ?? '',
                'pagina' => $_GET['pagina'] ?? 1
            ]) ?>" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-2"></i>Volver a la lista
            </a>
        </div>

        <!-- Tarjeta informativa -->
        <div class="card mb-4" style="background-color: #f8f4ceff;">
            <div class="card-body">
                <p class="card-text" style="text-align: justify; text-justify: inter-word;">
                    Revisión del reporte mensual de residuos generados en atención en salud. Verifique la información y determine el estado del formulario.
                </p>
            </div>
        </div>

        <div class="card">
            <div class="card-header bg-light">
                <h5 class="mb-0"><i class="bi bi-info-circle me-2"></i>Información del Reporte</h5>
            </div>
            <div class="card-body">
                <!-- Información del generador -->
                <div class="row mb-4">
                    <div class="col-md-6">
                        <h6 class="text-muted">Información del Generador</h6>
                        <p><strong>Nombre:</strong> <?= htmlspecialchars($generador['nom_generador']) ?></p>
                        <p><strong>NIT:</strong> <?= htmlspecialchars($generador['nit']) ?></p>
                        <p><strong>Dirección:</strong> <?= htmlspecialchars($generador['dir_establecimiento']) ?></p>
                        <p><strong>Responsable:</strong> <?= htmlspecialchars($generador['nom_responsable']) ?></p>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted">Detalles de la Revisión</h6>
                        <p><strong>Año:</strong> <?= $anio ?></p>
                        <p><strong>Fecha límite de revisión:</strong> 20 de febrero de <?= $anio ?></p>
                        <p><strong>Estado del formulario:</strong> 
                            <?php
                            $clase_estado = '';
                            switch ($revision['formulario_mensual']) {
                                case 'aprobado': $clase_estado = 'badge-estado-aprobado'; break;
                                case 'rechazado': $clase_estado = 'badge-estado-rechazado'; break;
                                default: $clase_estado = 'badge-estado-pendiente';
                            }
                            ?>
                            <span class="badge-estado <?= $clase_estado ?>">
                                <?= ucfirst($revision['formulario_mensual']) ?>
                            </span>
                            <?php if ($estadoMensual === 'pendiente' && $formularioBloqueado): ?>
                                <span class="badge bg-warning text-dark ms-2">⏰ VENCIDO</span>
                            <?php endif; ?>
                        </p>
                        <p><strong>Estado general:</strong>
                            <?php
                            $clase_estado_general = '';
                            switch ($estadoGeneral) {
                                case 'aprobado': $clase_estado_general = 'badge-estado-aprobado'; break;
                                case 'rechazado': $clase_estado_general = 'badge-estado-rechazado'; break;
                                default: $clase_estado_general = 'badge-estado-pendiente';
                            }
                            ?>
                            <span class="badge-estado <?= $clase_estado_general ?>">
                                <?= ucfirst($estadoGeneral) ?>
                            </span>
                        </p>
                        
                        <!-- ✅ NUEVO: Información de intentos de corrección -->
                        <p><strong>Intentos de corrección:</strong> 
                            <?= $infoIntentos['intentos_correccion'] ?? 0 ?> de 1 permitidos
                            <?php if (!$permiteCorreccion): ?>
                                <span class="badge bg-danger ms-2">ÚNICA OPORTUNIDAD ALCANZADA</span>
                            <?php endif; ?>
                        </p>
                        <?php if ($infoIntentos['fecha_ultimo_rechazo']): ?>
                            <p><strong>Último rechazo:</strong> <?= date('d/m/Y H:i', strtotime($infoIntentos['fecha_ultimo_rechazo'])) ?></p>
                        <?php endif; ?>
                        
                        <?php if ($revision['fecha_revision']): ?>
                            <p><strong>Última revisión:</strong> <?= date('d/m/Y H:i', strtotime($revision['fecha_revision'])) ?></p>
                            <p><strong>Por:</strong> <?= isset($revision['nombre_revisor']) ? htmlspecialchars($revision['nombre_revisor']) : 'No disponible' ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Datos del reporte mensual en 2 columnas -->
                <!-- Datos del reporte mensual -->
                <h6 class="text-muted mb-3">Cantidad de residuos peligrosos generados en atención en salud y otras actividades por mes (kg)</h6>
                <div class="row g-3">   <!-- ← Cambio: grid de 4 columnas -->
                    <?php
                    $meses = [
                        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
                        5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
                        9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'
                    ];
                    
                    foreach ($meses as $id_mes => $nombre_mes):
                        $valor_actual = '';
                        foreach ($reportes_existentes as $reporte) {
                            if ($reporte['id_mes'] == $id_mes) {
                                $valor_actual = $reporte['total_kg'];
                                break;
                            }
                        }
                    ?>
                    <div class="col-6 col-md-3">   <!-- ← Cambio: 4 por fila en desktop -->
                        <div class="mes-item">
                            <span class="mes-nombre"><?= $nombre_mes ?></span>
                            <input type="number" step="0.01" min="0" 
                                name="meses[<?= $id_mes ?>]" 
                                value="<?= $valor_actual ?>"
                                class="form-control form-control-sm mes-cantidad text-end" readonly>                                        
                                
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Soporte documental -->
                <?php if (!empty($revision['soporte_pdf'])): ?>
                <div class="mt-4">
                    <h6 class="text-muted">Soporte Documental</h6>
                    <a href="../../procesos/generador/soportes_generador/<?= $revision['soporte_pdf'] ?>" 
                       target="_blank" class="btn btn-outline btn-outline-primary">
                        <i class="bi bi-download me-2"></i>Ver PDF de soporte
                    </a>
                </div>
                <?php endif; ?>

                <!-- Formulario de revisión -->
                <form method="POST" class="mt-4">
                    <div class="card">
                        <div class="card-header bg-light">
                            <h6 class="mb-0"><i class="bi bi-clipboard-check me-2"></i>Evaluación del Administrador</h6>
                        </div>
                        <div class="card-body">
                            <?php if ($formularioBloqueado): ?>
                                <!-- Mostrar alerta cuando está bloqueado -->
                                <div class="alert alert-warning">
                                    <i class="bi bi-lock-fill me-2"></i>
                                    <strong>Revisión <?= $estaFinalizado ? 'Finalizada' : 'Bloqueada' ?></strong> - 
                                    <?php if ($estaFinalizado): ?>
                                        Esta revisión ya ha sido completada y no puede ser modificada.
                                    <?php else: ?>
                                        Este formulario ya tiene un estado definitivo (<?= ucfirst($estadoMensual) ?>) y no puede ser modificado.
                                        <?= isset($mensajeBloqueo) ? ucfirst($mensajeBloqueo) : '' ?>
                                        <?php endif; ?>
                                    <?php if ($estaFinalizado && $revision['estado_general'] === 'aprobado'): ?>
                                        El certificado fue enviado al generador.
                                    <?php elseif ($estaFinalizado): ?>
                                        Las observaciones fueron enviadas al generador.
                                    <?php endif; ?>
                                </div>
                                
                                <!-- Campos deshabilitados -->
                                <fieldset disabled>
                                    <div class="mb-3">
                                        <label class="form-label">Estado del formulario:</label>
                                        <select name="estado" class="form-select">
                                            <option value="<?= $revision['formulario_mensual'] ?>" selected>
                                                <?= ucfirst($revision['formulario_mensual']) ?>
                                            </option>
                                        </select>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label">Observaciones:</label>
                                        <textarea name="observaciones" class="form-control" rows="4"><?= htmlspecialchars($revision['observaciones_mensual'] ?? '') ?></textarea>
                                    </div>

                                    <div class="d-flex justify-content-between">
                                        <a href="listado_revisiones_view.php" class="btn btn-outline-secondary">
                                            <i class="bi bi-arrow-left me-2"></i>Volver
                                        </a>
                                        <button type="button" class="btn btn-secondary">
                                            <i class="bi bi-lock me-2"></i>Formulario Bloqueado
                                        </button>
                                    </div>
                                </fieldset>
                                
                            <?php else: ?>
                                <!-- ✅ NUEVO: Mostrar advertencia si no permite más correcciones -->
                            <?php if (!$permiteCorreccion && $estadoGeneral === 'rechazado'): ?>
                                <div class="alert alert-danger">
                                    <i class="bi bi-exclamation-triangle me-2"></i>
                                    <strong>ÚNICA OPORTUNIDAD DE CORRECCIÓN ALCANZADA</strong> - El generador ha agotado su única oportunidad de corrección. 
                                    <strong>No puede rechazar este formulario nuevamente.</strong>
                                </div>
                            <?php endif; ?>
                                
                                <!-- Formulario normal cuando NO está bloqueado -->
                                <div class="mb-3">
                                    <label class="form-label">Estado del formulario:</label>
                                    <select name="estado" class="form-select" required>
                                        <option value="">Seleccione un estado...</option>
                                        <option value="aprobado" <?= $revision['formulario_mensual'] === 'aprobado' ? 'selected' : '' ?>>Aprobado</option>
                                        <option value="rechazado" <?= $revision['formulario_mensual'] === 'rechazado' ? 'selected' : '' ?>>Rechazado</option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Observaciones:</label>
                                    <textarea name="observaciones" class="form-control" rows="4" 
                                            placeholder="Ingrese observaciones sobre la revisión..."><?= htmlspecialchars($revision['observaciones_mensual'] ?? '') ?></textarea>
                                </div>

                                <div class="d-flex justify-content-between">
                                    <a href="listado_revisiones_view.php?<?= http_build_query([
                                        'tipo_sujeto' => $_GET['tipo_sujeto'] ?? '',
                                        'estado_general' => $_GET['estado_general'] ?? '',
                                        'pagina' => $_GET['pagina'] ?? 1
                                    ]) ?>" class="btn btn-outline-secondary">
                                        <i class="bi bi-arrow-left me-2"></i>Volver a la lista
                                    </a>
                                    <button type="submit" class="btn btn-success">
                                        <i class="bi bi-check-circle me-2"></i>Guardar Revisión
                                    </button>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <?php include '../../includes/footer.php'; ?>
    
    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>