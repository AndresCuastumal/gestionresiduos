<?php
require_once __DIR__ . '/../../vendor/autoload.php';

use Mpdf\Mpdf;

class CertificadoPdfController {
    private $conn;
    
    public function __construct($conn) {
        $this->conn = $conn;
    }
    
    /**
     * Genera el PDF del informe de gestión interna de residuos
     * conforme al formato 5.6 de la Resolución 591 de 2024
     */
    public function generarCertificadoAprobacion($generador_id, $anio) {
        error_log("Generando certificado PDF para generador_id: $generador_id, año: $anio");
        
        // Verificar autoload y clase mPDF
        $autoload = __DIR__ . '/../../vendor/autoload.php';
        if (!file_exists($autoload)) {
            error_log("No existe el autoload en: $autoload");
            return [
                'nombre_archivo' => null,
                'ruta_completa'  => null,
                'exito'          => false,
                'error'          => "No se encontró vendor/autoload.php en: $autoload"
            ];
        }
        require_once $autoload;
        
        if (!class_exists('Mpdf\\Mpdf')) {
            error_log("La clase Mpdf\\Mpdf no está disponible.");
            return [
                'nombre_archivo' => null,
                'ruta_completa'  => null,
                'exito'          => false,
                'error'          => "mPDF no está instalado. Ejecuta 'composer require mpdf/mpdf'"
            ];
        }
        
        try {
            // 1. Datos del generador — SELECT defensivo + JOIN con usuarios para email
            //    Columnas opcionales de 'generador' que se incluirán solo si existen.
            $columnas_opcionales = ['ciudad', 'departamento'];
            
            $col_existentes = [];
            $stmt_cols = $this->conn->query("SHOW COLUMNS FROM generador");
            while ($c = $stmt_cols->fetch(PDO::FETCH_ASSOC)) {
                $col_existentes[] = $c['Field'];
            }
            
            // Columnas que siempre se piden (existen en tu esquema)
            $select_cols = [
                'g.id',
                'g.nom_generador',
                'g.nit',
                'g.dir_establecimiento',
                'g.nom_responsable',
                'g.tel_establecimiento',
                'g.cargo_responsable',
            ];
            
            // Agregar columnas opcionales solo si existen
            foreach ($columnas_opcionales as $col) {
                if (in_array($col, $col_existentes, true)) {
                    $select_cols[] = "g.$col";
                }
            }
            
            $select_sql = implode(', ', $select_cols);
            
            $stmt = $this->conn->prepare("
                SELECT 
                    $select_sql,
                    ts.nom_clase AS nom_tipo,
                    usu.email   AS email
                FROM generador g
                LEFT JOIN subcategoria ts       ON g.tipo_sujeto  = ts.id
                LEFT JOIN usuario_generador ug  ON g.id           = ug.generador_id
                LEFT JOIN usuarios usu          ON ug.usuario_id  = usu.id
                WHERE g.id = ?
                LIMIT 1
            ");
            $stmt->execute([$generador_id]);
            $generador = $stmt->fetch(PDO::FETCH_ASSOC);
            
            // 2. Datos mensuales
            $stmt = $this->conn->prepare("
                SELECT id_mes, total_kg
                FROM cantidad_x_mes
                WHERE id_generador = ? AND anio = ?
                ORDER BY id_mes
            ");
            $stmt->execute([$generador_id, $anio]);
            $mensuales = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // 3. Reporte adicional
            $stmt = $this->conn->prepare("
                SELECT * FROM reporte_anual_adicional
                WHERE generador_id = ? AND anio = ?
                LIMIT 1
            ");
            $stmt->execute([$generador_id, $anio]);
            $adicional = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            
            // 4. Contingencias
            $stmt = $this->conn->prepare("
                SELECT * FROM contingencias
                WHERE generador_id = ? AND anio = ?
                LIMIT 1
            ");
            $stmt->execute([$generador_id, $anio]);
            $contingencias = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            // 5. categoría y media_total de la revisión anual
            $stmt = $this->conn->prepare("
                SELECT categoria, media_total
                FROM revisiones_anuales
                WHERE generador_id = ? AND anio = ?
                LIMIT 1
            ");
            $stmt->execute([$generador_id, $anio]);
            $revision_anual = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            // ✅ Inicializar SIEMPRE (evita undefined variable en el HTML)
            $categoria   = $revision_anual['categoria']   ?? 'N/A';
            $media_total = (float)($revision_anual['media_total'] ?? 0);

            if (empty($revision_anual)) {
                error_log("No se encontró revisión anual para generador_id: $generador_id, año: $anio");
            } else {
                error_log("Revisión anual encontrada: " . json_encode($revision_anual));
            }
            

            // 5. Configurar mPDF
            $mpdf = new Mpdf([
                'mode'              => 'utf-8',
                'format'            => 'letter',
                'orientation'       => 'P',
                'margin_top'        => 12,
                'margin_bottom'     => 12,
                'margin_left'       => 10,
                'margin_right'      => 10,
                'default_font_size' => 8,
                'default_font'      => 'helvetica',
                'autoPageBreak'     => true,
            ]);
            
            $mpdf->SetTitle("Certificado de Aprobación - " . $anio);
            $mpdf->SetAuthor("Secretaría Municipal de Salud de Pasto");
            
            $html = $this->generarHtmlInforme($generador, $mensuales, $adicional, $contingencias, $revision_anual, $anio);
            
            $mpdf->WriteHTML($this->cssInforme(), \Mpdf\HTMLParserMode::HEADER_CSS);
            $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
            
            // 6. Guardar
            $directorio = __DIR__ . "/certificados/";
            if (!is_dir($directorio)) {
                if (!mkdir($directorio, 0755, true)) {
                    return [
                        'nombre_archivo' => null,
                        'ruta_completa'  => null,
                        'exito'          => false,
                        'error'          => "No se pudo crear el directorio: $directorio"
                    ];
                }
            }
            if (!is_writable($directorio)) {
                return [
                    'nombre_archivo' => null,
                    'ruta_completa'  => null,
                    'exito'          => false,
                    'error'          => "El directorio no tiene permisos de escritura: $directorio"
                ];
            }
            
            $nombre_archivo = "certificado_aprobacion_{$generador_id}_{$anio}.pdf";
            $ruta_archivo   = $directorio . $nombre_archivo;
            
            if (file_exists($ruta_archivo)) {
                @unlink($ruta_archivo);
            }
            
            $mpdf->Output($ruta_archivo, 'F');
            
            if (!file_exists($ruta_archivo)) {
                return [
                    'nombre_archivo' => null,
                    'ruta_completa'  => null,
                    'exito'          => false,
                    'error'          => "mPDF no generó el archivo en: $ruta_archivo"
                ];
            }
            
            error_log("Certificado PDF generado: $ruta_archivo (" . filesize($ruta_archivo) . " bytes)");
            
            return [
                'nombre_archivo' => $nombre_archivo,
                'ruta_completa'  => $ruta_archivo,
                'exito'          => true
            ];
            
        } catch (Exception $e) {
            error_log("Error generando certificado PDF: " . $e->getMessage());
            error_log("Trace: " . $e->getTraceAsString());
            
            return [
                'nombre_archivo' => null,
                'ruta_completa'  => null,
                'exito'          => false,
                'error'          => $e->getMessage()
            ];
        }
    }
    
    /**
     * Construye el HTML del informe
     */
    private function generarHtmlInforme($g, $mensuales, $adicional, $contingencias, $revision_anual, $anio) {
        $nom_generador = htmlspecialchars($g['nom_generador']       ?? '');
        $nit           = htmlspecialchars($g['nit']                 ?? '');
        $direccion     = htmlspecialchars($g['dir_establecimiento'] ?? '');
        $tipo_sujeto   = htmlspecialchars($g['nom_tipo']            ?? '');
        $responsable   = htmlspecialchars($g['nom_responsable']     ?? '');
        $ciudad        = htmlspecialchars($g['ciudad']              ?? 'Pasto');
        $departamento  = htmlspecialchars($g['departamento']        ?? 'Nariño');
        $telefono      = htmlspecialchars($g['tel_establecimiento']            ?? '');
        $email         = htmlspecialchars($g['email']               ?? '');
        $cargo         = htmlspecialchars($g['cargo_responsable']   ?? '');
        $fecha_hoy     = date('d/m/Y');

        // ✅ Extraer categoría y media_total del año desde $revision_anual
        $categoria_anio = $revision_anual['categoria']   ?? '';
        $media_total    = (float)($revision_anual['media_total'] ?? 0);
        
        // Logo — probar varias rutas candidatas
        $rutas_logo = [
            __DIR__ . '/../../assets/css/logoNuevoSMS2024.png',    // <proyecto>/assets
            $_SERVER['DOCUMENT_ROOT'] . '/gestionResiduos/assets/css/logoNuevoSMS2024.png',
            $_SERVER['DOCUMENT_ROOT'] . '/assets/css/logoNuevoSMS2024.png',
        ];
        
        $logoPath   = null;
        $logoBase64 = '';
        $mime_logo  = 'image/png';
        
        foreach ($rutas_logo as $ruta) {
            if (file_exists($ruta) && is_readable($ruta)) {
                $logoPath = $ruta;
                break;
            }
        }
        
        if ($logoPath !== null) {
            $info = @getimagesize($logoPath);
            if ($info !== false) {
                $mime_logo = $info['mime'];
            }
            $logoBase64 = 'data:' . $mime_logo . ';base64,' . base64_encode(file_get_contents($logoPath));
            error_log("Logo cargado desde: $logoPath (" . strlen($logoBase64) . " bytes b64)");
        } else {
            error_log("⚠️ Logo NO encontrado en ninguna de las rutas probadas: " . implode(' | ', $rutas_logo));
        }
        
                
        // Normalizamos para comparar sin importar tildes/mayúsculas
        $categoria_norm = mb_strtolower(trim($categoria_anio), 'UTF-8');
                // Alias: en BD puede venir "Gran generador" y en el formato "Grande"
        $categoria_norm = str_replace('gran generador', 'grande', $categoria_norm);
        
        // Mapeo: etiqueta visible => palabra clave en categoria_norm
        $tipos = [
            'Micro'    => 'micro',
            'Pequeño'  => 'pequeño',
            'Mediano'  => 'mediano',
            'Grande'   => 'grande',
        ];
        
        $marcas_tipo = '';
        foreach ($tipos as $etiqueta => $clave) {
            $es_categoria_actual = (strpos($categoria_norm, $clave) !== false);
            $marca               = $es_categoria_actual ? 'X' : '&nbsp;';
            $clase_celda         = $es_categoria_actual ? 'chk chk-activa' : 'chk';
            $marcas_tipo .= "<td class='" . $clase_celda . "'>"
                          . "<span class='box'>" . $marca . "</span> " . $etiqueta
                          . "</td>";
        }
        
        // ============ TABLA MENSUAL ============
        $meses = [
            'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
            'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'
        ];
        
        $totales_por_mes = [];
        foreach ($mensuales as $m) {
            $totales_por_mes[(int)$m['id_mes']] = (float)$m['total_kg'];
        }
              
        // ============ CAPACITACIONES ============
        $cap_realizadas  = (int)($adicional['num_capacitaciones_ejecutadas']  ?? 0);
        $cap_programadas = (int)($adicional['num_capacitaciones_programadas'] ?? 0);
        $temas           = htmlspecialchars($adicional['temas_capacitaciones'] ?? '');
        $num_accidentes  = (int)($adicional['num_accidentes'] ?? 0);
        $acciones_acc    = htmlspecialchars($adicional['acciones_preventivas'] ?? '');
        
        if ($temas === '') {
            $temas = '&nbsp;';
        }
        
        // ============ CONTINGENCIAS ============
        $conting_lista = [
            ['Incendios en las áreas de almacenamiento de residuos.',
             $contingencias['incendios_numero']    ?? '',
             $contingencias['incendios_acciones'] ?? '',
             $contingencias['incendios_otra_accion'] ?? ''],
            ['Inundación en las áreas de almacenamiento de residuos. (en los casos que aplique)',
             $contingencias['inundaciones_numero']    ?? '',
             $contingencias['inundaciones_acciones'] ?? ''],
            ['Interrupción del suministro de agua para las actividades de limpieza y desinfección dentro del marco de la gestión interna de residuos.',
             $contingencias['agua_numero']    ?? '',
             $contingencias['agua_acciones'] ?? '',
             $contingencias['agua_otra_accion'] ?? ''],
            ['Interrupción del suministro de energía en las unidades de almacenamiento de residuos y sistemas de refrigeración.',
             $contingencias['energia_numero']    ?? '',
             $contingencias['energia_acciones'] ?? '',
             $contingencias['energia_otra_accion'] ?? ''],
            ['Derrame de residuos con características corrosivas, reactivas, explosivas, tóxicas, inflamables y con riesgo biológico o infeccioso, según lo evidenciado en el diagnóstico.',
             $contingencias['derrames_numero']    ?? '',
             $contingencias['derrames_acciones'] ?? '',
             $contingencias['derrames_otra_accion'] ?? ''],
            ['Interrupción temporal del servicio de recolección.',
             $contingencias['recoleccion_numero']    ?? '',
             $contingencias['recoleccion_acciones'] ?? '',
             $contingencias['recoleccion_otra_accion'] ?? ''],
            ['Alteración de las condiciones operativas que incrementen la generación de residuos.',
             $contingencias['operativas_numero']    ?? '',
             $contingencias['operativas_acciones'] ?? '',
             $contingencias['operativas_otra_accion'] ?? ''],
        ];
        
        $filas_conting = '';
        foreach ($conting_lista as $item) {
            $desc   = htmlspecialchars($item[0]);
            $num    = htmlspecialchars((string)$item[1]);
            $accion = htmlspecialchars((string)$item[2]); 
            $otra_accion = htmlspecialchars((string)$item[3]);
           
            $filas_conting .= "<tr><td class='desc'>" . $desc . "</td>"
                            . "<td class='center'>" . $num . "</td>"
                            . "<td class='center'>" . $accion . ", " . $otra_accion . "</td>";
        }
        
        // ============ AUDITORÍAS ============
        $aud_num    = htmlspecialchars((string)($adicional['num_auditorias_internas']     ?? ''));
        $aud_res    = htmlspecialchars((string)($adicional['archivo_resultados_auditorias_internas'] ?? ''));
        $aud_accion = htmlspecialchars((string)($adicional['archivo_plan_mejoramiento_interno']   ?? ''));

               
        // ============ HTML FINAL ============
        $html  = "<html><body>";
        
        // Encabezado — logo arriba centrado, títulos debajo
        $html .= "<div class='header'>";
        
        // Fila del logo
        $html .= "<div class='header-logo'>";
        if ($logoBase64 !== '') {
            $html .= "<img src='" . $logoBase64 . "' class='logo' style='height:70px;width:auto;'>";
        }
        $html .= "</div>";
        
        // Fila de títulos
        $html .= "<div class='header-text'>"               
               . "<div class='titulo'>Oficina de Salud Ambiental</div>"
               . "<div class='titulo-doc'>INFORME DE GESTIÓN INTERNA DE RESIDUOS</div>"
               . "<div class='ref'>Formato 5.6 — Resolución 591 de 2024</div>"
               . "</div>";
        
        $html .= "</div>";
        
        // Datos del generador
        $html .= "<table class='datos'>";
        $html .= "<tr>"
               . "<td class='k'>1. Nombre del generador de residuos:</td>"
               . "<td class='v'>" . $nom_generador . "</td>"
               . "<td class='k'>6. Correo electrónico:</td>"
               . "<td class='v'>" . $email . "</td>"
               . "</tr>";
        $html .= "<tr>"
               . "<td class='k'>2. Ciudad:</td>"
               . "<td class='v'>" . $ciudad . "</td>"
               . "<td class='k'>7. Responsable del diligenciamiento:</td>"
               . "<td class='v'>" . $responsable . "</td>"
               . "</tr>";
        $html .= "<tr>"
               . "<td class='k'>3. Departamento:</td>"
               . "<td class='v'>" . $departamento . "</td>"
               . "<td class='k'>8. Cargo:</td>"
               . "<td class='v'>" . $cargo . "</td>"
               . "</tr>";
        $html .= "<tr>"
               . "<td class='k'>4. Dirección del establecimiento:</td>"
               . "<td class='v'>" . $direccion . "</td>"
               . "<td class='k'>9. Fecha de diligenciamiento:</td>"
               . "<td class='v'>" . $fecha_hoy . "</td>"
               . "</tr>";
        $html .= "<tr>"
               . "<td class='k'>5. Teléfono del establecimiento:</td>"
               . "<td class='v'>" . $telefono . "</td>"
               . "<td class='k'>NIT / Identificación:</td>"
               . "<td class='v'>" . $nit . "</td>"
               . "</tr>";
        $html .= "</table>";
        
        // Tipo generador
        $html .= "<table class='tipo'><tr>"
               . "<td class='k' style='width:15%;'>10. Tipo generador:</td>"
               . $marcas_tipo
               . "</tr></table>";
        
        // Periodo
        $html .= "<div class='periodo'><strong>Periodo de informe (año):</strong> " . $anio . "</div>";
                // Categoría calculada del año
        $html .= "<div class='periodo'>"
               . "<strong>Categoría del generador para el año " . $anio . ":</strong> "
               . htmlspecialchars($categoria_anio !== '' ? $categoria_anio : 'Sin categoría')
               . " &nbsp;|&nbsp; <strong>Media total:</strong> "
               . number_format($media_total, 2, ',', '.') . " kg"
               . "</div>";
        
        // ============ CANTIDADES MENSUALES (4 columnas × 6 filas) ============
        $html .= "<div class='section-title'>Cantidad de residuos peligrosos generados por mes (kg)</div>";
        $html .= "<table class='mensual'>";
        $html .= "<thead><tr>"
               . "<th colspan='2' style='width:50%;'>Enero — Junio</th>"
               . "<th colspan='2' style='width:50%;'>Julio — Diciembre</th>"
               . "</tr></thead>";
        $html .= "<tbody>";
        
        for ($i = 1; $i <= 6; $i++) {
            $kg_izq = isset($totales_por_mes[$i])     ? $totales_por_mes[$i]     : 0;
            $kg_der = isset($totales_por_mes[$i + 6]) ? $totales_por_mes[$i + 6] : 0;
            
            $mes_izq = $meses[$i - 1];
            $mes_der = $meses[($i + 6) - 1];
            
            $val_izq = number_format($kg_izq, 2, ',', '.');
            $val_der = number_format($kg_der, 2, ',', '.');
            
            $html .= "<tr>"
                   . "<td class='lbl'>" . $mes_izq . "</td>"
                   . "<td class='val'>" . $val_izq . "</td>"
                   . "<td class='lbl'>" . $mes_der . "</td>"
                   . "<td class='val'>" . $val_der . "</td>"
                   . "</tr>";
        }
        
        $html .= "</tbody>";
        $html .= "<tfoot><tr>"
               . "<td colspan='3' class='total-lbl'>MEDIA TOTAL (kg):</td>"
               . "<td class='total-val'>" . number_format($media_total, 2, ',', '.') . "</td>"
               . "</tr></tfoot>";
        $html .= "</table>";
        
        // Capacitaciones y accidentes
        $html .= "<table class='cap'>";
        $html .= "<thead>"
               . "<tr>"
               . "<th colspan='2'>Capacitaciones</th>"
               . "<th colspan='2'>Accidentes laborales asociados al manejo de residuos</th>"
               . "</tr>"
               . "<tr>"
               . "<th>Realizadas</th>"
               . "<th>Programadas</th>"
               . "<th>Número de accidentes</th>"
               . "<th>Acciones preventivas o correctivas</th>"
               . "</tr>"
               . "</thead>";
        $html .= "<tbody>";
        $html .= "<tr>"
               . "<td class='center'>" . $cap_realizadas . "</td>"
               . "<td class='center'>" . $cap_programadas . "</td>"
               . "<td class='center'>" . $num_accidentes . "</td>"
               . "<td class='center'>" . $acciones_acc . "</td>"
               . "</tr>";
        $html .= "<tr><td colspan='4' class='temas'><strong>Temas:</strong> " . $temas . "</td></tr>";
        $html .= "</tbody>";
        $html .= "</table>";
        
        // Contingencias
        $html .= "<div class='section-title'>Contingencias</div>";
        $html .= "<table class='conting'>";
        $html .= "<thead><tr>"
               . "<th style='width:60%;'>Contingencias</th>"
               . "<th style='width:15%;'>Número</th>"
               . "<th style='width:25%;'>Acciones implementadas</th>"
               . "</tr></thead>";
        $html .= "<tbody>" . $filas_conting . "</tbody>";
        $html .= "</table>";
        
        // Auditoría interna
        $html .= "<div class='section-title'>Resultado de la auditoría interna</div>";
        $html .= "<table class='audit'>";
        $html .= "<thead><tr>"
               . "<th style='width:20%;'>Número de auditorías</th>"
               . "<th style='width:40%;'>Resultados obtenidos</th>"
               . "<th style='width:40%;'>Acciones correctivas y de mejoramiento</th>"
               . "</tr></thead>";
        $html .= "<tbody><tr>"
               . "<td class='center'>" . $aud_num . "</td>"
               . "<td class='center'>" . $aud_res . "</td>"
               . "<td class='center'>" . $aud_accion . "</td>"
               . "</tr></tbody>";
        $html .= "</table>";
        
        // Firmas
        $html .= "<table class='firmas'><tr>"
               . "<td class='firma-box'>"
               . "<div class='linea'></div>"
               . "<div class='firma-lbl'>Firma del Responsable</div>"
               . "<div class='firma-nom'>" . $responsable . "</div>"
               . "</td>"
               . "<td class='firma-box'>"
               . "<div class='linea'></div>"
               . "<div class='firma-lbl'>Revisado por</div>"
               . "<div class='firma-nom'>Secretaría Municipal de Salud</div>"
               . "</td>"
               . "</tr></table>";
        
        // Sello
        $html .= "<div class='sello-wrap'><div class='sello'>APROBADO</div></div>";
        
        // Footer
        $html .= "<div class='footer'>"
               . "Secretaría Municipal de Salud de Pasto — Oficina de Salud Ambiental<br>"
               . "CAM ANGANOY - Barrio Los Rosales II, Pasto, Nariño - Tel: (602) 7244326 Ext. 8009"
               . "</div>";
        
        $html .= "</body></html>";
        
        return $html;
    }
    
    /**
     * CSS específico para el informe
     */
    private function cssInforme() {
        return "
        body { font-family: helvetica, arial, sans-serif; font-size: 8pt; color: #222; }
        
        .header { width: 100%; margin-bottom: 8px; }
        .header .logo { height: 55px; float: left; margin-right: 10px; }
        .header-text { text-align: center; }
        .titulo      { font-size: 10pt; font-weight: bold; color: #af4c4c; }
        .subtitulo   { font-size: 8.5pt; color: #555; }
        .titulo-doc  { font-size: 11pt; font-weight: bold; margin-top: 4px; }
        .ref         { font-size: 7.5pt; color: #777; font-style: italic; }
        
        .datos { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .datos td { border: 1px solid #555; padding: 3px 4px; font-size: 8pt; }
        .datos .k { background: #f1f1f1; font-weight: bold; width: 20%; }
        .datos .v { width: 30%; }
        
        .tipo { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .tipo td { border: 1px solid #555; padding: 3px 4px; font-size: 8pt; }
        .tipo .k { background: #f1f1f1; font-weight: bold; }
        .tipo .chk { text-align: center; width: 21%; }
        .tipo .box {
            display: inline-block; width: 12px; height: 12px;
            border: 1px solid #333; text-align: center; line-height: 12px;
            font-weight: bold; font-size: 8pt; margin-right: 3px;
        }
        
        /* ✅ Resaltado de la celda según la categoría calculada */
        .tipo .chk-activa {
            background: #ffe9a8;
            font-weight: bold;
            color: #7a4b00;
        }
        .tipo .chk-activa .box {
            background: #0b8f07;
            color: #ffffff;
            border-color: #0b8f07;
        }
        
        .periodo {
            margin: 6px 0; padding: 3px 6px;
            background: #eef4fb; border-left: 3px solid #4a7aab;
            font-size: 8.5pt;
        }
        
        .section-title {
            background: #af4c4c; color: #fff; font-weight: bold;
            padding: 3px 6px; margin-top: 8px; font-size: 8.5pt;
        }
        
        .mensual { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .mensual th { border: 1px solid #555; background: #e9e9e9; padding: 3px; font-size: 8pt; text-align: center; }
        .mensual td { border: 1px solid #555; padding: 2px 6px; font-size: 8pt; }
        .mensual .lbl { width: 25%; text-align: left; }
        .mensual .val { width: 25%; text-align: right; }
        .total-lbl { background: #f1f1f1; font-weight: bold; text-align: right; padding: 3px 6px; }
        .total-val { background: #f1f1f1; font-weight: bold; text-align: right; padding: 3px 6px; }
        
        .cap { width: 100%; border-collapse: collapse; margin-top: 6px; }
        .cap th { border: 1px solid #555; background: #e9e9e9; padding: 3px; font-size: 7.8pt; }
        .cap td { border: 1px solid #555; padding: 3px; font-size: 8pt; }
        .cap .temas { background: #fafafa; padding: 4px 6px; }
        
        .conting { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .conting th { border: 1px solid #555; background: #e9e9e9; padding: 3px; font-size: 8pt; }
        .conting td { border: 1px solid #555; padding: 3px 5px; font-size: 7.8pt; vertical-align: top; }
        .conting .desc { text-align: left; }
        .conting .center { text-align: center; }
        
        .audit { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .audit th { border: 1px solid #555; background: #e9e9e9; padding: 3px; font-size: 8pt; }
        .audit td { border: 1px solid #555; padding: 5px; font-size: 8pt; }
        .audit .center { text-align: center; }
        
        .center { text-align: center; }
        
        .firmas { width: 100%; margin-top: 22px; border-collapse: collapse; }
        .firmas .firma-box { width: 50%; text-align: center; padding: 0 15px; vertical-align: bottom; }
        .firmas .linea { border-top: 1px solid #333; margin-top: 40px; }
        .firmas .firma-lbl { font-size: 8pt; color: #555; margin-top: 3px; }
        .firmas .firma-nom { font-size: 8.5pt; font-weight: bold; }
        
        .sello-wrap { text-align: center; margin-top: 15px; }
        .sello {
            display: inline-block; border: 2px solid #0b8f07;
            padding: 5px 25px; color: #0b8f07;
            font-weight: bold; font-size: 10pt;
        }
        
        .footer {
            margin-top: 18px; text-align: center;
            font-size: 7pt; color: #666;
            border-top: 1px solid #ccc; padding-top: 4px;
        }
        ";
    }
    
    public function obtenerRutaCertificado($generador_id, $anio) {
        $directorio = __DIR__ . "/certificados/";
        $ruta_pdf   = $directorio . "certificado_aprobacion_{$generador_id}_{$anio}.pdf";
        
        if (file_exists($ruta_pdf)) {
            return $ruta_pdf;
        }
        
        return null;
    }
}