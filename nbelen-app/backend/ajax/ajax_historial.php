<?php
/**
 * AJAX Historial de Pagos
 * Devuelve el timeline de cuotas de un alumno en formato HTML
 *
 * Seguridad:
 * - Verifica sesión activa
 * - Valida token CSRF (POST)
 * - Valida que el legajo pertenezca a la familia del usuario
 * - Usa configuración centralizada de BD
 * - Escapa todas las salidas
 */

// Iniciar sesión y verificar autenticación
require_once __DIR__ . '/../../config/session.php';
secure_session_start();
if (!isset($_SESSION['dni_alumno']) || !isset($_SESSION['nro_familia'])) {
    http_response_code(403);
    exit("Acceso denegado");
}

$csrf_token = $_POST['csrf_token'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)$csrf_token)) {
    http_response_code(403);
    exit("Acceso denegado");
}

// Verificar que se envió el legajo
if (!isset($_POST['legajo']) || empty($_POST['legajo'])) {
    http_response_code(400);
    exit("Parámetro legajo faltante");
}

// ============================================
//  CONEXIÓN SEGURA A LA BASE DE DATOS
// ============================================
define('_ACCESS', true);
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/cuota-vigente.php';
require_once __DIR__ . '/../lib/ingresantes_externos_2027.php';

try {
    $conn = app_mysqli();
    if ($conn->connect_error) {
        throw new Exception("Error de conexión a la base de datos");
    }
} catch (Exception $e) {
    error_log("Error en ajax_historial.php: " . $e->getMessage());
    http_response_code(500);
    exit("Error interno del servidor");
}

$nro_legajo = $_POST['legajo'];
$nro_familia = $_SESSION['nro_familia'];

// ============================================
//  VERIFICAR QUE EL LEGAJO PERTENECE A LA FAMILIA
// ============================================
$stmt = $conn->prepare("SELECT curso FROM legajos WHERE nro_legajo = ? AND nro_familia = ?
                        UNION
                        SELECT curso FROM legajos_inactivos WHERE nro_legajo = ? AND nro_familia = ?");
$stmt->bind_param("ssss", $nro_legajo, $nro_familia, $nro_legajo, $nro_familia);
$stmt->execute();
$res = $stmt->get_result();
$alumno = $res->fetch_assoc();
$stmt->close();

if (!$alumno) {
    http_response_code(403);
    exit("Alumno no pertenece a esta familia");
}
$cursoAlumno = (string)($alumno['curso'] ?? '');

// ============================================
//  OBTENER CUOTAS DEL ALUMNO
// ============================================
$stmt_cuotas = $conn->prepare("SELECT * FROM cuotas WHERE nro_legajo = ? ORDER BY numero_cuota ASC");
$stmt_cuotas->bind_param("s", $nro_legajo);
$stmt_cuotas->execute();
$result_cuotas = $stmt_cuotas->get_result();
$cuotas = $result_cuotas->fetch_all(MYSQLI_ASSOC);
$stmt_cuotas->close();

// ============================================
//  FUNCIONES AUXILIARES
// ============================================
function esc($str)
{
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

// Mapeo de número de cuota a nombre de mes / concepto
$meses = [
    1  => 'Marzo',
    2  => 'Abril',
    3  => 'Mayo',
    4  => 'Junio',
    5  => 'Julio',
    6  => 'Agosto',
    7  => 'Septiembre',
    8  => 'Octubre',
    9  => 'Noviembre',
    10 => 'Adelanto RV 2027',
    11 => 'Resto RV 2027',
    12 => 'Reserva de Vacante 2027',
    15 => 'Adelanto RV 2027',
    16 => 'Resto RV 2027',
];

// Vencimientos programados ciclo 2026 (RV 10–12 y 15–16: 30/12/2026)
$vencimientos = [
    1  => '30/03/2026',
    2  => '30/04/2026',
    3  => '30/05/2026',
    4  => '30/06/2026',
    5  => '30/07/2026',
    6  => '30/08/2026',
    7  => '30/09/2026',
    8  => '30/10/2026',
    9  => '30/11/2026',
    10 => '30/12/2026',
    11 => '30/12/2026',
    12 => '30/12/2026',
    15 => '30/12/2026',
    16 => '30/12/2026',
];

// ============================================
//  OBTENER CUOTA VIGENTE DESDE CONFIGURACIÓN
// ============================================
$cuotaVigente = (int)getConfig('cuota_vigente', 1);
$mesActual = (int)date('n'); // 1=enero ... 12=diciembre
$anoCiclo = 2026;

// Función para determinar si una cuota es futura
function esCuotaFutura($numCuota, $cuotaVigente, $mesActual, $curso = '')
{
    return cuota_es_futura_para_curso((int)$numCuota, (int)$cuotaVigente, (int)$mesActual, (string)$curso);
}

// ============================================
//  GENERAR HTML DEL HISTORIAL
// ============================================
if (empty($cuotas)): ?>
    <p>No se encontraron cuotas para este alumno.</p>
<?php else: ?>
    <section id="cd-timeline" class="cd-container">
        <?php foreach ($cuotas as $cuota):
            $numCuota = (int)$cuota['numero_cuota'];
            if (curso_es_ingresante_externo_2027($cursoAlumno) && $numCuota !== ingresante_externo_2027_numero_cuota()) {
                continue;
            }
            $mes = cuota_nombre_para_curso($numCuota, $cursoAlumno, $meses[$numCuota] ?? null);
            $ano = $anoCiclo;
            $fechaVenc = $vencimientos[$numCuota] ?? '30/12/2026';

            $pendiente = isset($cuota['diferencia']) ? (float)$cuota['diferencia'] : 0;
            $montoFacturado = isset($cuota['monto_facturado']) ? (float)$cuota['monto_facturado'] : 0;
            $montoIngresado = isset($cuota['monto_ingresado']) ? (float)$cuota['monto_ingresado'] : 0;
            $fechaPago = !empty($cuota['fecha_pago']) ? date('d/m/Y', strtotime($cuota['fecha_pago'])) : '';

            $esFutura = esCuotaFutura($numCuota, $cuotaVigente, $mesActual, $cursoAlumno);

            $iconVenc = '<i class="zmdi zmdi-timer zmdi-hc-fw"></i>';
            $iconAbonado = '<i class="zmdi zmdi-money zmdi-hc-fw"></i>';
            $iconPendiente = '<i class="zmdi zmdi-alert-circle zmdi-hc-fw"></i>';

            // RV (10–12 y 15–16) ya incluyen 2027 en el nombre: no agregar año del ciclo actual.
            $esRv = ($numCuota >= 10 && $numCuota <= 12) || $numCuota === 15 || $numCuota === 16;
            $tituloMes = $esRv ? $mes : "$mes ($ano)";

            // Título de la cuota
            if ($esFutura) {
                $titulo = "Cuota $numCuota - $tituloMes - MONTO SUJETO A AUMENTO";
            } else {
                $titulo = "Cuota $numCuota - $tituloMes - $ " . number_format($montoFacturado, 2, ',', '.');
            }

            // Monto abonado formateado
            $abonadoStr = "$ " . number_format($montoIngresado, 2, ',', '.');

            // Texto del pendiente
            if ($esFutura) {
                $pendienteStr = "MONTO SUJETO A AUMENTO";
            } else {
                $pendienteStr = ($pendiente > 0.01) ? "$ " . number_format($pendiente, 2, ',', '.') : '-';
            }

            // Badge de fecha (color y texto según estado)
            if ($esFutura) {
                // Cuota futura: siempre naranja
                $badgeColor = "#d9a24f";
                if ($fechaPago) {
                    $badgeTexto = "Pago a favor registrado: $fechaPago";
                } else {
                    $badgeTexto = "Pago Pendiente";
                }
            } else {
                // Cuota vigente o pasada
                if ($pendiente <= 0.01) {
                    $badgeColor = "#03bc00"; // verde
                    $badgeTexto = $fechaPago ? "Pago registrado: $fechaPago" : "Pago Pendiente";
                } else {
                    $badgeColor = "#d9534f"; // rojo
                    $badgeTexto = "Pago Pendiente";
                }
            }
            $badgeHtml = "<span class=\"cd-date\" style=\"background-color:$badgeColor;\">" . esc($badgeTexto) . "</span>";
            ?>
        <div class="cd-timeline-block">
            <div class="cd-timeline-img">
                <img src="./assets/img/robot.jfif" alt="user-picture">
            </div>
            <div class="cd-timeline-content">
                <h4 class="text-center text-titles"><?= esc($titulo) ?></h4>
                <p class="text-center">
                    <?= $iconVenc ?> Venc: <?= esc($fechaVenc) ?><br>
                    <?= $iconAbonado ?> Abonado: <?= esc($abonadoStr) ?><br>
                    <?= $iconPendiente ?> Pendiente: <?= esc($pendienteStr) ?>
                </p>
                <?= $badgeHtml ?>
            </div>
        </div>
        <?php endforeach; ?>
    </section>
<?php endif;
$conn->close();
?>
