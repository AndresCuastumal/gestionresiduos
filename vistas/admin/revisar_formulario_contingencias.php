<?php
require_once '../../includes/conexion.php';
require_once '../../procesos/admin/revisiones_controller.php';
require_once '../../procesos/admin/reporte_contingencias_controller.php';
require_once '../../procesos/admin/reporte_mensual_controller.php';

// Función para construir URL con filtros
function construirUrlConFiltros($baseUrl, $paramsAdicionales = []) {
    $filtros = [
        'tipo_sujeto' => $_GET['tipo_sujeto'] ?? '',
        'estado_general' => $_GET['estado_general'] ?? '',
        'pagina' => $_GET['pagina'] ?? 1
    ];
    
    $todosParams = array_merge($filtros, $paramsAdicionales);
    return $baseUrl . '?' . http_build_query($todosParams);
}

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
$contingenciasController = new ReporteContingenciasController($conn);
$mensualController = new ReporteMensualController($conn);

// Obtener datos
$revision = $revisionController->obtenerRevision($generador_id, $anio);
$generador = $mensualController->obtenerDatosGenerador($generador_id);
$datosContingencias = $contingenciasController->obtenerDatosContingencias($generador_id, $anio);
$estadoGeneral = $revision['estado_general'] ?? 'pendiente';

// Verificar si REALMENTE HAY DATOS
$tieneDatos = $contingenciasController->existeRegistro($generador_id, $anio);

// Verificar si la revisión está finalizada
$estaFinalizado = $revisionController->estaFinalizado($generador_id, $anio);
$estadoContingencias = $revision['formulario_contingencias'] ?? '';
$estadosRestrictivos = ['rechazado', 'aprobado'];

// ✅ MODIFICADO: El formulario se bloquea si:
// 1) Está finalizado 
// 2) Este formulario específico ya fue revisado (aprobado/rechazado)
// 3) NO hay datos diligenciados
$formularioBloqueado = $estaFinalizado || 
                      in_array($estadoContingencias, $estadosRestrictivos) ||
                      !$tieneDatos;
$mensajeBloqueo = '';

if ($estadoContingencias === 'pendiente'){
    $fechaLimite = $_SESSION['activacion'];
    $hoy = date('Y-m-d');
    if ($hoy > $fechaLimite) {
        $formularioBloqueado = true;
        $mensajeBloqueo = "El plazo para revisar este formulario ha vencido (20 de febrero de $anio). No es posible realizar modificaciones.";
    }
}

// ✅ NUEVO: Mensaje específico para cuando no hay datos
if (!$tieneDatos) {
    $mensajeBloqueo = "No hay datos diligenciados en el plan de contingencias. No es posible realizar una revisión hasta que el generador complete la información.";
} elseif ($estaFinalizado) {
    $mensajeBloqueo = "Esta revisión ya ha sido completada y no puede ser modificada.";
} elseif (in_array($estadoContingencias, $estadosRestrictivos)) {
    $mensajeBloqueo = "Este formulario ya tiene un estado definitivo (" . ucfirst($estadoContingencias) . ") y no puede ser modificado.";
}

// Obtener información de intentos
$infoIntentos = $revisionController->obtenerInfoIntentos($generador_id, $anio);
$permiteCorreccion = $revisionController->puedeReenviarCorreccion($generador_id, $anio);

// Obtener listas de acciones
$accionesIncendios = $contingenciasController->obtenerAccionesIncendios();
$accionesAgua = $contingenciasController->obtenerAccionesAgua();
$accionesEnergia = $contingenciasController->obtenerAccionesEnergia();
$accionesDerrames = $contingenciasController->obtenerAccionesDerrames();
$accionesRecoleccion = $contingenciasController->obtenerAccionesRecoleccion();
$accionesOperativas = $contingenciasController->obtenerAccionesOperativas();
$tiposDerrames = $contingenciasController->obtenerTiposDerrames();

// Procesar acciones JSON
$accionesIncendiosData = $contingenciasController->obtenerAccionesJSON($datosContingencias['incendios_acciones'] ?? '');
$accionesAguaData = $contingenciasController->obtenerAccionesJSON($datosContingencias['agua_acciones'] ?? '');
$accionesEnergiaData = $contingenciasController->obtenerAccionesJSON($datosContingencias['energia_acciones'] ?? '');
$accionesDerramesData = $contingenciasController->obtenerAccionesJSON($datosContingencias['derrames_acciones'] ?? '');
$accionesRecoleccionData = $contingenciasController->obtenerAccionesJSON($datosContingencias['recoleccion_acciones'] ?? '');
$accionesOperativasData = $contingenciasController->obtenerAccionesJSON($datosContingencias['operativas_acciones'] ?? '');

// Procesar formulario de revisión
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verificación completa de bloqueo
    if ($formularioBloqueado) {
        $_SESSION['warning'] = $mensajeBloqueo;
        header("Location: revisar_formulario_contingencias.php?generador_id=$generador_id&anio=$anio");
        exit();
    }
    
    $estado = $_POST['estado'];
    $observaciones = $_POST['observaciones'] ?? '';
    
    // Validación adicional - Si intenta rechazar y ya no tiene intentos
    if ($estado === 'rechazado' && !$permiteCorreccion) {
        $_SESSION['error'] = "El generador ya ha agotado su única oportunidad de corrección. No puede rechazar este formulario nuevamente.";
        header("Location: revisar_formulario_contingencias.php?generador_id=$generador_id&anio=$anio");
        exit();
    }
    
    $data = [
        'formulario_contingencias' => $estado,
        'observaciones_contingencias' => $observaciones,
        'revisado_por' => $_SESSION['usuario_id'],
        'estado_general' => 'pendiente',
        'generador_id' => $generador_id,
        'anio' => $anio
    ];
    
    try {
    if ($revisionController->actualizarRevisionContingencias($data)) {   // ✅ CORREGIDO
        $_SESSION['success'] = "Revisión del plan de contingencias actualizada correctamente";
        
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
                    'contingencias',   // ✅ CORRECTO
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

<div class="container my-4">
    <!-- Breadcrumb -->
    <nav class="mb-3">
        <div class="nav nav-tabs custom-tabs" role="tablist">                
            <a class="nav-link" href="revisar_formulario_mensual.php?generador_id=<?= $generador_id ?>&anio=<?= $anio ?>">
                <i class="bi bi-clipboard-data me-1"></i>Reporte Mensual de Residuos
            </a>                
            <a class="nav-link" href="revisar_formulario_accidentes.php?generador_id=<?= $generador_id ?>&anio=<?= $anio ?>">
                <i class="bi bi-clipboard-check me-2"></i>Capacitaciones, accidentes y auditorías
            </a>
            <a class="nav-link active" href="#">
                <i class="bi bi-exclamation-triangle me-1"></i>Plan de Contingencias
            </a>
        </div>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2><i class="bi bi-shield-exclamation me-2"></i>Revisión - Plan de Contingencias</h2>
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
                Revisión del plan de contingencias y manejo de emergencias relacionadas con residuos peligrosos. 
                Verifique la información y determine el estado del formulario.
                <?php if (!$tieneDatos): ?>
                    <strong class="text-danger">⚠️ Este generador aún no ha diligenciado este formulario.</strong>
                <?php endif; ?>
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
                    <p><strong>Responsable:</strong> <?= htmlspecialchars($generador['nom_responsable']) ?></p>
                </div>
                <div class="col-md-6">
                    <h6 class="text-muted">Detalles de la Revisión</h6>
                    <p><strong>Año:</strong> <?= $anio ?></p>
                    <p><strong>Fecha límite de revisión:</strong> 20 de febrero de <?= $anio ?></p>
                    <p><strong>Estado  del formulario:</strong> 
                        <?php
                        $clase_estado = '';
                        switch ($revision['formulario_contingencias'] ?? 'sin_datos') {
                            case 'aprobado': $clase_estado = 'badge-estado-aprobado'; break;
                            case 'rechazado': $clase_estado = 'badge-estado-rechazado'; break;
                            case 'pendiente': $clase_estado = 'badge-estado-pendiente'; break;
                            case 'sin_datos': $clase_estado = 'badge-estado-sin-datos'; break;
                            default: $clase_estado = 'badge-estado-pendiente';
                        }
                        ?>
                        <span class="badge-estado <?= $clase_estado ?>">
                            <?= ucfirst($revision['formulario_contingencias'] ?? 'sin_datos') ?>
                        </span>
                        <?php if($estadoContingencias === 'pendiente' && $formularioBloqueado): ?>
                            <span class="badge bg-warning ms-2">⏰ VENCIDO</span>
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

            <?php if ($tieneDatos): ?>
                <!-- Información general -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-calendar me-2"></i>Información General</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Fecha de reporte:</strong> <?= date('d/m/Y', strtotime($datosContingencias['fecha_reporte'])) ?></p>
                        </div>
                        <div class="col-md-6">
                            <p><strong>Persona que reporta:</strong> <?= htmlspecialchars($datosContingencias['nombre_persona_reporta'] ?? 'No especificado') ?></p>
                        </div>
                    </div>
                </div>

                <!-- Incendios -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-fire me-2"></i>Incendios</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Número de incidentes:</strong> <?= $datosContingencias['incendios_numero'] ?></p>
                        </div>
                        <div class="col-md-6">
                            <?php if (!empty($accionesIncendiosData)): ?>
                            <p><strong>Acciones tomadas:</strong></p>
                            <ul class="mb-0">
                                <?php foreach ($accionesIncendiosData as $accionKey): ?>
                                    <?php if (isset($accionesIncendios[$accionKey])): ?>
                                    <li><?= $accionesIncendios[$accionKey] ?></li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                            <?php if (!empty($datosContingencias['incendios_otra_accion'])): ?>
                            <p class="mt-2"><strong>Otra acción:</strong> <?= htmlspecialchars($datosContingencias['incendios_otra_accion']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Inundaciones -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-droplet me-2"></i>Inundaciones</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Número de incidentes:</strong> <?= $datosContingencias['inundaciones_numero'] ?></p>
                        </div>
                        <div class="col-md-6">
                            <?php if (!empty($datosContingencias['inundaciones_acciones'])): ?>
                            <p><strong>Acciones tomadas:</strong> <?= htmlspecialchars($datosContingencias['inundaciones_acciones']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Agua -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-droplet-fill me-2"></i>Falta de Agua</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Número de incidentes:</strong> <?= $datosContingencias['agua_numero'] ?></p>
                        </div>
                        <div class="col-md-6">
                            <?php if (!empty($accionesAguaData)): ?>
                            <p><strong>Acciones tomadas:</strong></p>
                            <ul class="mb-0">
                                <?php foreach ($accionesAguaData as $accionKey): ?>
                                    <?php if (isset($accionesAgua[$accionKey])): ?>
                                    <li><?= $accionesAgua[$accionKey] ?></li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                            <?php if (!empty($datosContingencias['agua_otra_accion'])): ?>
                            <p class="mt-2"><strong>Otra acción:</strong> <?= htmlspecialchars($datosContingencias['agua_otra_accion']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Energía -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-lightning-charge me-2"></i>Falta de Energía</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Número de incidentes:</strong> <?= $datosContingencias['energia_numero'] ?></p>
                        </div>
                        <div class="col-md-6">
                            <?php if (!empty($accionesEnergiaData)): ?>
                            <p><strong>Acciones tomadas:</strong></p>
                            <ul class="mb-0">
                                <?php foreach ($accionesEnergiaData as $accionKey): ?>
                                    <?php if (isset($accionesEnergia[$accionKey])): ?>
                                    <li><?= $accionesEnergia[$accionKey] ?></li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                            <?php if (!empty($datosContingencias['energia_otra_accion'])): ?>
                            <p class="mt-2"><strong>Otra acción:</strong> <?= htmlspecialchars($datosContingencias['energia_otra_accion']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Derrames -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-exclamation-triangle me-2"></i>Derrames</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Número de incidentes:</strong> <?= $datosContingencias['derrames_numero'] ?></p>
                        </div>
                        <?php if (!empty($datosContingencias['derrames_tipo'])): ?>
                        <div class="col-md-6">
                            <p><strong>Tipo de derrame:</strong> 
                                <?= isset($tiposDerrames[$datosContingencias['derrames_tipo']]) ? $tiposDerrames[$datosContingencias['derrames_tipo']] : $datosContingencias['derrames_tipo'] ?>
                            </p>
                        </div>
                        <?php endif; ?>
                        <div class="col-md-12 mt-2">
                            <?php if (!empty($accionesDerramesData)): ?>
                            <p><strong>Acciones tomadas:</strong></p>
                            <ul class="mb-0">
                                <?php foreach ($accionesDerramesData as $accionKey): ?>
                                    <?php if (isset($accionesDerrames[$accionKey])): ?>
                                    <li><?= $accionesDerrames[$accionKey] ?></li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                            <?php if (!empty($datosContingencias['derrames_otra_accion'])): ?>
                            <p class="mt-2"><strong>Otra acción:</strong> <?= htmlspecialchars($datosContingencias['derrames_otra_accion']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Recolección -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-trash me-2"></i>Fallas en Recolección</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Número de incidentes:</strong> <?= $datosContingencias['recoleccion_numero'] ?></p>
                        </div>
                        <div class="col-md-6">
                            <?php if (!empty($accionesRecoleccionData)): ?>
                            <p><strong>Acciones tomadas:</strong></p>
                            <ul class="mb-0">
                                <?php foreach ($accionesRecoleccionData as $accionKey): ?>
                                    <?php if (isset($accionesRecoleccion[$accionKey])): ?>
                                    <li><?= $accionesRecoleccion[$accionKey] ?></li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                            <?php if (!empty($datosContingencias['recoleccion_otra_accion'])): ?>
                            <p class="mt-2"><strong>Otra acción:</strong> <?= htmlspecialchars($datosContingencias['recoleccion_otra_accion']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Operativas -->
                <div class="info-card mb-4">
                    <h6><i class="bi bi-gear me-2"></i>Fallas Operativas</h6>
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Número de incidentes:</strong> <?= $datosContingencias['operativas_numero'] ?></p>
                        </div>
                        <div class="col-md-6">
                            <?php if (!empty($accionesOperativasData)): ?>
                            <p><strong>Acciones tomadas:</strong></p>
                            <ul class="mb-0">
                                <?php foreach ($accionesOperativasData as $accionKey): ?>
                                    <?php if (isset($accionesOperativas[$accionKey])): ?>
                                    <li><?= $accionesOperativas[$accionKey] ?></li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                            <?php if (!empty($datosContingencias['operativas_otra_accion'])): ?>
                            <p class="mt-2"><strong>Otra acción:</strong> <?= htmlspecialchars($datosContingencias['operativas_otra_accion']) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

            <?php else: ?>
                <div class="alert alert-warning">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <strong>No hay datos diligenciados</strong><br>
                    El generador aún no ha completado el plan de contingencias para el año <?= $anio ?>.
                    No es posible realizar una revisión hasta que el generador diligencie la información.
                </div>
            <?php endif; ?>

            <!-- Formulario de revisión -->
            <form method="POST" class="mt-4">
                <input type="hidden" name="generador_id" value="<?= $generador_id ?>">
                <input type="hidden" name="anio" value="<?= $anio ?>">
                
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
                                <?= $mensajeBloqueo ?>
                                <?php if (!$tieneDatos): ?>
                                    <br><br>
                                    <i class="bi bi-info-circle me-1"></i>
                                    <small>El formulario estará disponible para revisión una vez el generador diligencie la información requerida.</small>
                                <?php endif; ?>
                                <?php if ($estaFinalizado && $revision['estado_general'] === 'aprobado'): ?>
                                    <br><br>
                                    El certificado fue enviado al generador.
                                <?php elseif ($estaFinalizado && $revision['estado_general'] === 'rechazado'): ?>
                                    <br><br>
                                    Las observaciones fueron enviadas al generador.
                                <?php endif; ?>
                            </div>
                            
                            <!-- Campos deshabilitados -->
                            <fieldset disabled>
                                <div class="mb-3">
                                    <label class="form-label">Estado del formulario:</label>
                                    <select name="estado" class="form-select">
                                        <option value="<?= $revision['formulario_contingencias'] ?? 'sin_datos' ?>" selected>
                                            <?= ucfirst($revision['formulario_contingencias'] ?? 'Sin datos') ?>
                                        </option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Observaciones:</label>
                                    <textarea name="observaciones" class="form-control" rows="4" 
                                              placeholder="No disponible mientras el formulario esté bloqueado"><?= htmlspecialchars($revision['observaciones_contingencias'] ?? '') ?></textarea>
                                </div>

                                <div class="d-flex justify-content-between">
                                    <div>
                                        <a href="revisar_formulario_accidentes.php?generador_id=<?= $generador_id ?>&anio=<?= $anio ?>" 
                                           class="btn btn-outline-primary me-2">
                                            <i class="bi bi-skip-backward me-2"></i>Volver a Accidentes
                                        </a>
                                        <a href="listado_revisiones_view.php?<?= http_build_query([
                                            'tipo_sujeto' => $_GET['tipo_sujeto'] ?? '',
                                            'estado_general' => $_GET['estado_general'] ?? '',
                                            'pagina' => $_GET['pagina'] ?? 1
                                        ]) ?>" class="btn btn-outline-secondary">
                                            <i class="bi bi-arrow-left me-2"></i>Volver a la lista
                                        </a>
                                    </div>
                                    <button type="button" class="btn btn-secondary">
                                        <i class="bi bi-lock me-2"></i>
                                        <?= !$tieneDatos ? 'Formulario sin datos' : 'Formulario Bloqueado' ?>
                                    </button>
                                </div>
                            </fieldset>

                        <?php else: ?>
                            <!-- Mostrar advertencia si no permite más correcciones -->
                            <?php if (!$permiteCorreccion && $estadoGeneral === 'rechazado'): ?>
                                <div class="alert alert-danger">
                                    <i class="bi bi-exclamation-triangle me-2"></i>
                                    <strong>ÚNICA OPORTUNIDAD DE CORRECCIÓN ALCANZADA</strong> - El generador ha agotado su única oportunidad de corrección. 
                                    <strong>No puede rechazar este formulario nuevamente.</strong>
                                </div>
                            <?php endif; ?>
                            
                            <!-- Formulario normal cuando hay datos y NO está bloqueado -->
                            <div class="mb-3">
                                <label class="form-label">Estado del formulario:</label>
                                <select name="estado" class="form-select" required>
                                    <option value="">Seleccione un estado...</option>
                                    <option value="aprobado" <?= $revision['formulario_contingencias'] === 'aprobado' ? 'selected' : '' ?>>Aprobado</option>
                                    <option value="rechazado" <?= $revision['formulario_contingencias'] === 'rechazado' ? 'selected' : '' ?>>Rechazado</option>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Observaciones:</label>
                                <textarea name="observaciones" class="form-control" rows="4" 
                                        placeholder="Ingrese observaciones sobre la revisión..."><?= htmlspecialchars($revision['observaciones_contingencias'] ?? '') ?></textarea>
                            </div>

                            <div class="d-flex justify-content-between">
                                <div>
                                    <a href="revisar_formulario_accidentes.php?generador_id=<?= $generador_id ?>&anio=<?= $anio ?>" 
                                       class="btn btn-outline-primary me-2">
                                        <i class="bi bi-skip-backward me-2"></i>Volver a Accidentes
                                    </a>
                                    <a href="listado_revisiones_view.php?<?= http_build_query([
                                        'tipo_sujeto' => $_GET['tipo_sujeto'] ?? '',
                                        'estado_general' => $_GET['estado_general'] ?? '',
                                        'pagina' => $_GET['pagina'] ?? 1
                                    ]) ?>" class="btn btn-outline-secondary">
                                        <i class="bi bi-arrow-left me-2"></i>Volver a la lista
                                    </a>
                                </div>
                                
                                <button type="submit" class="btn btn-success">
                                    <i class="bi bi-check-circle me-2"></i>Guardar y Finalizar
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>