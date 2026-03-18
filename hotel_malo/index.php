<?php
// ================================================================
// SISTEMA 3 — RESERVAS DE HOTEL (VERSIÓN SPAGHETTI)
// TODO en un solo archivo: backend API + frontend HTML + JS + CSS
// MALAS PRÁCTICAS intencionales:
//  · Variables globales dispersas
//  · Función monstruo de +200 líneas que mezcla TODO
//  · SQL sin prepared statements (inyección posible)
//  · Código duplicado 10+ veces
//  · if-else anidados 5 niveles
//  · Lógica de negocio duplicada en JS y PHP
//  · Patrones de diseño implementados suciamente
// ================================================================

// ================================================================
// VARIABLES GLOBALES (MAL: cambiar una rompe todo el sistema)
// ================================================================
$DB_HOST = "localhost";
$DB_USER = "root";
$DB_PASS = "";
$DB_NAME = "hotel_reservas";
$db      = null;
$instancia_db = null;

$PRECIO_ALTA  = 1.5;         // duplicado en JS
$PRECIO_BAJA  = 1.0;         // duplicado en JS
$MESES_ALTA   = [6,7,8,12,1]; // duplicado en JS
$P_DESAYUNO   = 15.00;       // duplicado en JS y en 6 funciones PHP
$P_SPA        = 30.00;
$P_PARKING    = 10.00;
$OBSERVADORES = [];
$FACTORY_TIPOS = ['simple'=>80,'doble'=>120,'suite'=>250];

// ================================================================
// Si es petición AJAX, responder JSON y terminar
// ================================================================
$es_ajax = isset($_REQUEST['accion']);
if ($es_ajax) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
}

// ================================================================
// PATRÓN SINGLETON sucio — variable global, sin clase
// ================================================================
function getDB() {
    global $db,$DB_HOST,$DB_USER,$DB_PASS,$DB_NAME,$instancia_db;
    if ($instancia_db != null) return $instancia_db;
    $db = new mysqli($DB_HOST,$DB_USER,$DB_PASS,$DB_NAME);
    if ($db->connect_error) {
        if ($GLOBALS['es_ajax']) {
            echo json_encode(['success'=>false,'errores'=>['Error DB: '.$db->connect_error]]);
            exit;
        }
        die('<h2 style="color:red;font-family:sans-serif;padding:20px">❌ Error de conexión MySQL: '.$db->connect_error.'<br><small>Asegúrate de importar database.sql y que XAMPP esté activo.</small></h2>');
    }
    $db->set_charset("utf8mb4");
    $instancia_db = $db;
    return $instancia_db;
}

// ================================================================
// PATRÓN OBSERVER sucio — array global de callbacks sin interfaz
// ================================================================
function registrarObservador($evento,$fn) { global $OBSERVADORES; $OBSERVADORES[$evento][] = $fn; }
function notificar($evento,$datos) {
    global $OBSERVADORES;
    if (!isset($OBSERVADORES[$evento])) return;
    foreach ($OBSERVADORES[$evento] as $fn) { try { $fn($datos); } catch(Exception $e) {} }
}

registrarObservador('confirmacion', function($d) {
    $db  = getDB();
    $rid = (int)$d['reserva_id'];
    $msg = $db->real_escape_string("Reserva #$rid confirmada para ".$d['email']);
    $db->query("INSERT INTO notificaciones(reserva_id,tipo,mensaje,enviado) VALUES($rid,'confirmacion','$msg',0)");
    @mail($d['email'],"Reserva #$rid Confirmada",$msg);
});
registrarObservador('cancelacion', function($d) {
    $db  = getDB();
    $rid = (int)$d['reserva_id'];
    $msg = $db->real_escape_string("Reserva #$rid CANCELADA para ".$d['email']);
    $db->query("INSERT INTO notificaciones(reserva_id,tipo,mensaje,enviado) VALUES($rid,'cancelacion','$msg',0)");
    @mail($d['email'],"Reserva #$rid Cancelada",$msg);
});

// ================================================================
// PATRÓN FACTORY sucio — switch gigante sin clases
// ================================================================
function crearHabitacion($tipo,$numero,$desc='') {
    $db = getDB(); global $FACTORY_TIPOS;
    if (empty($tipo)||empty($numero)) return ['error'=>'Datos invalidos']; // copia validación 1
    switch($tipo) {
        case 'simple': $precio=$FACTORY_TIPOS['simple']; $cap=1; $d=$desc?:'Habitacion simple'; break;
        case 'doble':  $precio=$FACTORY_TIPOS['doble'];  $cap=2; $d=$desc?:'Habitacion doble';  break;
        case 'suite':  $precio=$FACTORY_TIPOS['suite'];  $cap=4; $d=$desc?:'Suite de lujo';      break;
        default: $precio=100; $cap=1; $d='Generica';
    }
    $db->query("INSERT INTO habitaciones(numero,tipo,precio_base,descripcion,disponible,capacidad) VALUES('$numero','$tipo',$precio,'$d',1,$cap)");
    return ['id'=>$db->insert_id,'tipo'=>$tipo,'precio'=>$precio];
}

// ================================================================
// PATRÓN ADAPTER sucio — función suelta sin interfaz
// ================================================================
function adaptarABooking($datos) {
    return ['booking_id'=>'BK-'.$datos['reserva_id'],'room'=>strtoupper($datos['hab_tipo']),'check_in'=>$datos['f_entrada'],'check_out'=>$datos['f_salida'],'total'=>$datos['precio'],'status'=>'CONFIRMED'];
}

// ================================================================
// FUNCIÓN MONSTRUO — procesarReserva mezcla ABSOLUTAMENTE TODO:
// validación + Strategy + Decorator + DB + Observer + Adapter + email
// ================================================================
function procesarReserva($hab_id,$nombre,$email,$telefono,$f_entrada,$f_salida,$desayuno,$spa,$parking) {
    global $PRECIO_ALTA,$PRECIO_BAJA,$MESES_ALTA,$P_DESAYUNO,$P_SPA,$P_PARKING;
    $db = getDB();
    $errores = [];

    // --- Validaciones (copia 2 de 10 en el sistema) ---
    if (empty(trim($nombre)))     $errores[] = 'El nombre es obligatorio';
    if (empty($email) || !filter_var($email,FILTER_VALIDATE_EMAIL)) $errores[] = 'Email invalido';
    if (empty($f_entrada)||empty($f_salida)) $errores[] = 'Las fechas son obligatorias';
    else {
        $ts_e = strtotime($f_entrada); $ts_s = strtotime($f_salida);
        if (!$ts_e||!$ts_s)        $errores[] = 'Formato de fecha invalido';
        elseif ($ts_s <= $ts_e)    $errores[] = 'La salida debe ser posterior a la entrada';
        elseif ($ts_e < strtotime('today')) $errores[] = 'No se puede reservar en el pasado';
    }
    if (empty($hab_id)||!is_numeric($hab_id)) $errores[] = 'Habitacion invalida';
    if (!empty($errores)) return ['success'=>false,'errores'=>$errores];

    $hab_id  = (int)$hab_id;
    $res_hab = $db->query("SELECT * FROM habitaciones WHERE id=$hab_id AND disponible=1");
    if (!$res_hab||$res_hab->num_rows==0) return ['success'=>false,'errores'=>['Habitacion no disponible o no existe']];
    $hab = $res_hab->fetch_assoc();

    $ts_e   = strtotime($f_entrada);
    $ts_s   = strtotime($f_salida);
    $noches = (int)(($ts_s-$ts_e)/86400);
    if ($noches<=0) return ['success'=>false,'errores'=>['Minimo 1 noche']];

    // --- PATRÓN STRATEGY sucio: if-else 5 niveles anidados ---
    $mes = (int)date('n',$ts_e); $temporada='baja'; $mult=$PRECIO_BAJA;
    if (in_array($mes,$MESES_ALTA)) {                          // nivel 1
        $temporada='alta'; $mult=$PRECIO_ALTA;
        if ($hab['tipo']=='suite') {                           // nivel 2
            if ($noches>=7) {                                  // nivel 3
                $mult=$PRECIO_ALTA*1.1;
                if ($noches>=14) {                             // nivel 4
                    $mult=$PRECIO_ALTA*1.05;
                    if ($mes==12||$mes==1) { $mult=$PRECIO_ALTA*1.2; } // nivel 5
                }
            } else { $mult=$PRECIO_ALTA*1.15; }
        } elseif ($hab['tipo']=='doble') {
            if ($noches>=7) { $mult=$PRECIO_ALTA*1.05; if ($noches>=14) $mult=$PRECIO_ALTA; }
        } else {
            if ($noches>=7) $mult=$PRECIO_ALTA*0.98;
        }
    } else {
        if ($hab['tipo']=='suite')     { $mult=($noches>=7)?0.95:1.0; }
        elseif ($hab['tipo']=='doble') { $mult=($noches>=3)?0.98:1.0; }
        else { $mult=1.0; }
    }

    $precio = round((float)$hab['precio_base']*$noches*$mult,2);

    // --- PATRÓN DECORATOR sucio: sumas directas en lugar de clases ---
    $svc=[];
    if ($desayuno=='1') { $precio+=$P_DESAYUNO*$noches; $svc[]='desayuno'; }
    if ($spa=='1')      { $precio+=$P_SPA*$noches;      $svc[]='spa'; }
    if ($parking=='1')  { $precio+=$P_PARKING*$noches;  $svc[]='parking'; }
    $precio   = round($precio,2);
    $svc_json = json_encode($svc);

    // Buscar o crear usuario (MAL: sin prepared statement)
    $em=$db->real_escape_string($email); $nm=$db->real_escape_string($nombre); $tl=$db->real_escape_string($telefono);
    $ru=$db->query("SELECT id FROM usuarios WHERE email='$em'");
    if ($ru&&$ru->num_rows>0) { $uid=(int)$ru->fetch_assoc()['id']; }
    else { $db->query("INSERT INTO usuarios(nombre,email,telefono) VALUES('$nm','$em','$tl')"); $uid=(int)$db->insert_id; }
    if (!$uid) return ['success'=>false,'errores'=>['Error al crear usuario: '.$db->error]];

    // Verificar disponibilidad (copia 3 — duplicada)
    $fe=$db->real_escape_string($f_entrada); $fs=$db->real_escape_string($f_salida);
    $rc=$db->query("SELECT id FROM reservas WHERE habitacion_id=$hab_id AND estado='activa' AND NOT(fecha_salida<='$fe' OR fecha_entrada>='$fs')");
    if ($rc&&$rc->num_rows>0) return ['success'=>false,'errores'=>['Habitacion ya reservada en esas fechas']];

    // Insertar reserva
    $ok=$db->query("INSERT INTO reservas(habitacion_id,usuario_id,fecha_entrada,fecha_salida,precio_total,estado,servicios_extra,temporada,noches) VALUES($hab_id,$uid,'$fe','$fs',$precio,'activa','$svc_json','$temporada',$noches)");
    if (!$ok||!$db->insert_id) return ['success'=>false,'errores'=>['Error al guardar reserva: '.$db->error]];
    $rid=(int)$db->insert_id;

    // MAL: email enviado aquí Y en el Observer (doble envío)
    @mail($email,"Reserva #$rid Confirmada","Hola $nombre, reserva confirmada. Total: \$$precio");
    notificar('confirmacion',['reserva_id'=>$rid,'email'=>$email,'nombre'=>$nombre]);

    // Adapter Booking — resultado ignorado
    $bk=adaptarABooking(['reserva_id'=>$rid,'hab_tipo'=>$hab['tipo'],'f_entrada'=>$f_entrada,'f_salida'=>$f_salida,'precio'=>$precio,'nombre'=>$nombre,'temporada'=>$temporada]);
    error_log("Booking simulado: ".json_encode($bk));

    return ['success'=>true,'reserva_id'=>$rid,'precio'=>$precio,'noches'=>$noches,'temporada'=>$temporada,'servicios'=>$svc];
}

// MAL: cancelarReserva duplica validaciones (copias 4 y 5)
function cancelarReserva($rid,$email) {
    $db=getDB();
    if (empty($rid)||!is_numeric($rid)) return ['success'=>false,'mensaje'=>'ID invalido']; // copia 4
    if (empty($email)||!filter_var($email,FILTER_VALIDATE_EMAIL)) return ['success'=>false,'mensaje'=>'Email invalido']; // copia 5
    $rid=(int)$rid; $em=$db->real_escape_string($email);
    $res=$db->query("SELECT r.*,u.email,u.nombre FROM reservas r JOIN usuarios u ON r.usuario_id=u.id WHERE r.id=$rid AND u.email='$em' AND r.estado='activa'");
    if (!$res||$res->num_rows==0) return ['success'=>false,'mensaje'=>'Reserva no encontrada o no pertenece a ese email'];
    $r=$res->fetch_assoc();
    $db->query("UPDATE reservas SET estado='cancelada' WHERE id=$rid");
    notificar('cancelacion',['reserva_id'=>$rid,'email'=>$r['email'],'nombre'=>$r['nombre']]);
    return ['success'=>true,'mensaje'=>"Reserva #$rid cancelada correctamente"];
}

// MAL: listarHabitaciones duplica validación de fechas (copia 6)
function listarHabitaciones($fe='',$fs='') {
    $db=getDB();
    if (!empty($fe)&&!empty($fs)) {
        $ts_e=strtotime($fe); $ts_s=strtotime($fs);
        if (!$ts_e||!$ts_s||$ts_s<=$ts_e) return []; // copia 6
        $fe2=$db->real_escape_string($fe); $fs2=$db->real_escape_string($fs);
        $sql="SELECT * FROM habitaciones WHERE disponible=1 AND id NOT IN(SELECT habitacion_id FROM reservas WHERE estado='activa' AND NOT(fecha_salida<='$fe2' OR fecha_entrada>='$fs2')) ORDER BY tipo,precio_base";
    } else {
        $sql="SELECT * FROM habitaciones WHERE disponible=1 ORDER BY tipo,precio_base";
    }
    $res=$db->query($sql); if(!$res) return [];
    $habs=[];
    while($row=$res->fetch_assoc()) $habs[]=$row;
    return $habs;
}

// MAL: reservasPorEmail duplica validación (copia 7)
function reservasPorEmail($email) {
    $db=getDB();
    if (empty($email)||!filter_var($email,FILTER_VALIDATE_EMAIL)) return []; // copia 7
    $em=$db->real_escape_string($email);
    $res=$db->query("SELECT r.*,h.numero,h.tipo,h.descripcion,u.nombre,u.email FROM reservas r JOIN habitaciones h ON r.habitacion_id=h.id JOIN usuarios u ON r.usuario_id=u.id WHERE u.email='$em' ORDER BY r.created_at DESC");
    if(!$res) return []; $rows=[];
    while($row=$res->fetch_assoc()) $rows[]=$row;
    return $rows;
}

// MAL: calcularPrecio duplica TODA la lógica Strategy+Decorator (copia 8)
function calcularPrecio($hab_id,$fe,$fs,$des,$spa,$par) {
    global $PRECIO_ALTA,$PRECIO_BAJA,$MESES_ALTA,$P_DESAYUNO,$P_SPA,$P_PARKING;
    $db=getDB();
    if (empty($hab_id)||!is_numeric($hab_id)||empty($fe)||empty($fs)) return ['error'=>'Faltan parametros']; // copia 8
    $ts_e=strtotime($fe); $ts_s=strtotime($fs);
    if (!$ts_e||!$ts_s||$ts_s<=$ts_e) return ['error'=>'Fechas invalidas'];
    $hab_id=(int)$hab_id;
    $r=$db->query("SELECT * FROM habitaciones WHERE id=$hab_id");
    if (!$r||$r->num_rows==0) return ['error'=>'Habitacion no encontrada'];
    $hab=$r->fetch_assoc();
    $noches=(int)(($ts_s-$ts_e)/86400);
    $mes=(int)date('n',$ts_e);
    // Strategy duplicada — copia exacta del bloque de procesarReserva
    $temporada='baja'; $mult=$PRECIO_BAJA;
    if (in_array($mes,$MESES_ALTA)) {
        $temporada='alta'; $mult=$PRECIO_ALTA;
        if ($hab['tipo']=='suite')     $mult=$PRECIO_ALTA*1.15;
        elseif ($hab['tipo']=='doble') $mult=$PRECIO_ALTA*1.05;
    }
    $precio=round((float)$hab['precio_base']*$noches*$mult,2);
    // Decorator duplicado — copia exacta
    if ($des=='1') $precio+=$P_DESAYUNO*$noches;
    if ($spa=='1') $precio+=$P_SPA*$noches;
    if ($par=='1') $precio+=$P_PARKING*$noches;
    return ['precio_total'=>round($precio,2),'noches'=>$noches,'temporada'=>$temporada,'precio_base'=>(float)$hab['precio_base'],'multiplicador'=>round($mult,4)];
}

// MAL: verificarDisponibilidad repite la misma query (copia 9)
function verificarDisponibilidad($hab_id,$fe,$fs) {
    $db=getDB();
    if (empty($fe)||empty($fs)||!is_numeric($hab_id)) return false; // copia 9
    $ts_e=strtotime($fe); $ts_s=strtotime($fs);
    if (!$ts_e||!$ts_s||$ts_s<=$ts_e) return false;
    $hab_id=(int)$hab_id; $fe2=$db->real_escape_string($fe); $fs2=$db->real_escape_string($fs);
    $res=$db->query("SELECT id FROM reservas WHERE habitacion_id=$hab_id AND estado='activa' AND NOT(fecha_salida<='$fe2' OR fecha_entrada>='$fs2')");
    return $res&&$res->num_rows==0;
}

// MAL: calcularPrecioConServicios es otra copia idéntica (copia 10)
function calcularPrecioConServicios($precio_base,$noches,$temporada,$tipo,$svc) {
    global $PRECIO_ALTA,$PRECIO_BAJA,$P_DESAYUNO,$P_SPA,$P_PARKING;
    $mult=($temporada=='alta')?$PRECIO_ALTA:$PRECIO_BAJA; // copia 10
    if ($temporada=='alta'&&$tipo=='suite') $mult=$PRECIO_ALTA*1.15;
    $total=$precio_base*$noches*$mult;
    if (in_array('desayuno',$svc)) $total+=$P_DESAYUNO*$noches;
    if (in_array('spa',$svc))      $total+=$P_SPA*$noches;
    if (in_array('parking',$svc))  $total+=$P_PARKING*$noches;
    return round($total,2);
}

// ================================================================
// ROUTER — if-else planos sin clase ni controlador
// ================================================================
if ($es_ajax) {
    $accion = $_REQUEST['accion'] ?? '';

    if ($accion=='listar_habitaciones') {
        getDB(); // fuerza conexión
        $fe = trim($_GET['f_entrada']??''); $fs = trim($_GET['f_salida']??'');
        $habs = listarHabitaciones($fe,$fs);
        // Calcula precio estimado inline (duplicación de lógica)
        if (!empty($fe)&&!empty($fs)&&count($habs)>0) {
            $ts_e=strtotime($fe); $ts_s=strtotime($fs);
            $noches=(int)(($ts_s-$ts_e)/86400); $mes=(int)date('n',$ts_e);
            foreach($habs as &$h) {
                $mult=$PRECIO_BAJA; $temp='baja';
                if (in_array($mes,$MESES_ALTA)) { $mult=$PRECIO_ALTA; $temp='alta'; if($h['tipo']=='suite') $mult*=1.15; if($h['tipo']=='doble') $mult*=1.05; }
                $h['precio_estimado']=round((float)$h['precio_base']*$noches*$mult,2);
                $h['noches']=$noches; $h['temporada']=$temp;
            } unset($h);
        }
        echo json_encode(['success'=>true,'habitaciones'=>$habs]); exit;

    } elseif ($accion=='hacer_reserva') {
        if ($_SERVER['REQUEST_METHOD']!='POST') { echo json_encode(['success'=>false,'errores'=>['Solo POST']]); exit; }
        $r=procesarReserva(
            $_POST['habitacion_id']??'', $_POST['nombre']??'',
            $_POST['email']??'',         $_POST['telefono']??'',
            $_POST['f_entrada']??'',     $_POST['f_salida']??'',
            $_POST['desayuno']??'0',     $_POST['spa']??'0', $_POST['parking']??'0'
        );
        echo json_encode($r); exit;

    } elseif ($accion=='cancelar_reserva') {
        if ($_SERVER['REQUEST_METHOD']!='POST') { echo json_encode(['success'=>false,'mensaje'=>'Solo POST']); exit; }
        echo json_encode(cancelarReserva($_POST['reserva_id']??'',$_POST['email_usuario']??'')); exit;

    } elseif ($accion=='mis_reservas') {
        getDB();
        $email=trim($_GET['email']??'');
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) { echo json_encode(['success'=>false,'error'=>'Email invalido']); exit; }
        echo json_encode(['success'=>true,'reservas'=>reservasPorEmail($email)]); exit;

    } elseif ($accion=='calcular_precio') {
        getDB();
        echo json_encode(calcularPrecio(
            $_GET['habitacion_id']??'', $_GET['f_entrada']??'', $_GET['f_salida']??'',
            $_GET['desayuno']??'0',     $_GET['spa']??'0',      $_GET['parking']??'0'
        )); exit;

    } else {
        echo json_encode(['success'=>false,'error'=>'Accion desconocida: '.$accion]); exit;
    }
}

// ================================================================
// Si no es AJAX, forzar conexión para detectar errores antes de
// mostrar el HTML
// ================================================================
getDB();
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sistema 3 — Reservas de Hotel</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',sans-serif;background:linear-gradient(135deg,#1a1a2e,#16213e,#0f3460);min-height:100vh;color:#eee}
header{background:rgba(0,0,0,.45);backdrop-filter:blur(10px);padding:16px 32px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid rgba(255,255,255,.1);position:sticky;top:0;z-index:100}
header h1{font-size:1.5rem;color:#f0c040;letter-spacing:1px}
header span{font-size:.8rem;color:#aaa}
nav{display:flex;gap:8px;flex-wrap:wrap;justify-content:center;padding:16px}
.nbtn{padding:10px 20px;border:1px solid rgba(255,255,255,.2);background:rgba(255,255,255,.05);color:#ddd;border-radius:25px;cursor:pointer;font-size:.9rem;transition:all .2s}
.nbtn:hover,.nbtn.activo{background:#f0c040;color:#1a1a2e;border-color:#f0c040;font-weight:700}
.wrap{max-width:1100px;margin:0 auto;padding:0 16px 60px}
#alerta-global{margin:16px 0}
.alerta{padding:14px 20px;border-radius:8px;font-weight:500;margin-bottom:8px}
.alerta-err{background:rgba(231,76,60,.2);border:1px solid #e74c3c;color:#ff8f7e}
.alerta-ok{background:rgba(39,174,96,.2);border:1px solid #27ae60;color:#6ee89a}
.ok-grande{background:rgba(39,174,96,.12);border:2px solid #27ae60;padding:24px;border-radius:12px}
.ok-grande h3{color:#6ee89a;margin-bottom:12px;font-size:1.3rem}
.ok-grande p{margin:6px 0;color:#ccc}
.caja{background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1);border-radius:12px;padding:24px;margin-bottom:24px}
.caja h2{color:#f0c040;margin-bottom:16px}
.caja-roja h2{color:#e74c3c}
.fila{display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end}
.fg{display:flex;flex-direction:column;gap:6px;flex:1;min-width:180px}
.fg label,.fb label{font-size:.85rem;color:#aaa}
.fb{margin-bottom:16px}
.fb label{display:block;margin-bottom:6px}
input{background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.2);border-radius:8px;padding:10px 14px;color:#eee;font-size:.95rem;width:100%;outline:none}
input:focus{border-color:#f0c040}
.btn{background:#f0c040;color:#1a1a2e;border:none;border-radius:8px;padding:11px 24px;font-weight:700;cursor:pointer;font-size:.95rem;transition:all .2s;white-space:nowrap}
.btn:hover{background:#d4a820;transform:translateY(-1px)}
.btn:disabled{opacity:.5;cursor:not-allowed;transform:none}
.btn-gris{background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.2);color:#ddd;border-radius:8px;padding:10px 20px;cursor:pointer;font-size:.9rem;transition:background .2s}
.btn-gris:hover{background:rgba(255,255,255,.2)}
.btn-rojo{background:#e74c3c;color:#fff;border:none;border-radius:8px;padding:12px 24px;font-weight:700;cursor:pointer;font-size:.95rem;width:100%;transition:background .2s}
.btn-rojo:hover{background:#c0392b}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:20px}
.card{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.12);border-radius:12px;padding:20px;transition:all .2s}
.card:hover{border-color:rgba(240,192,64,.4);transform:translateY(-3px);box-shadow:0 8px 32px rgba(0,0,0,.3)}
.chead{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.chead h3{flex:1;font-size:1.1rem;color:#f0c040}
.tag{padding:3px 10px;border-radius:20px;font-size:.7rem;font-weight:700}
.ts{background:rgba(52,152,219,.3);color:#74b9ff;border:1px solid #3498db}
.td{background:rgba(155,89,182,.3);color:#c39bd3;border:1px solid #9b59b6}
.tsu{background:rgba(241,196,15,.3);color:#f9ca24;border:1px solid #f1c40f}
.cdesc{font-size:.85rem;color:#aaa;margin:6px 0;line-height:1.5}
.ccap{font-size:.8rem;color:#888}
.cprecios{margin:10px 0}
.pb{display:block;font-size:.85rem;color:#aaa}
.ptotal{display:block;font-size:1rem;color:#eee;margin-top:4px}
.ptotal strong{color:#f0c040;font-size:1.2rem}
.balta{display:inline-block;background:rgba(231,76,60,.18);color:#ff8f7e;border:1px solid #e74c3c;border-radius:20px;padding:2px 10px;font-size:.72rem;margin-top:4px}
.bbaja{display:inline-block;background:rgba(52,152,219,.18);color:#74b9ff;border:1px solid #3498db;border-radius:20px;padding:2px 10px;font-size:.72rem;margin-top:4px}
.btn-res{width:100%;margin-top:12px;background:linear-gradient(135deg,#f0c040,#d4a820);border:none;border-radius:8px;padding:12px;font-weight:700;color:#1a1a2e;cursor:pointer;font-size:.95rem;transition:all .2s}
.btn-res:hover{transform:translateY(-2px);box-shadow:0 4px 16px rgba(240,192,64,.3)}
#hab-info{background:rgba(240,192,64,.1);border:1px solid rgba(240,192,64,.3);border-radius:8px;padding:12px 16px;margin-bottom:18px;color:#f0c040;font-size:.95rem}
.svcgrid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:10px 0}
.svc{background:rgba(255,255,255,.04);border:2px solid rgba(255,255,255,.1);border-radius:8px;padding:14px;text-align:center;cursor:pointer;transition:all .2s;user-select:none}
.svc:hover{border-color:rgba(240,192,64,.4)}
.svc.on{border-color:#f0c040;background:rgba(240,192,64,.1)}
.svc span{display:block}
.si{font-size:1.6rem;margin-bottom:4px}
.sn{font-size:.8rem;font-weight:700;color:#ddd}
.sp{font-size:.74rem;color:#aaa;margin-top:2px}
#precio-box{background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.1);border-radius:8px;padding:16px;margin:12px 0;text-align:center;min-height:62px;display:flex;align-items:center;justify-content:center}
.pnum{display:block;font-size:2.2rem;font-weight:800;color:#f0c040;margin-bottom:4px}
.pdet{font-size:.85rem;color:#aaa}
.cres{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.12);border-radius:12px;padding:20px;margin-bottom:16px}
.rhead{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}
.est{padding:4px 12px;border-radius:20px;font-size:.75rem;font-weight:700;color:#fff}
.cres p{font-size:.9rem;color:#bbb;margin:4px 0}
.pres{color:#f0c040!important;font-weight:700}
.bcan{margin-top:10px;padding:8px 18px;background:rgba(231,76,60,.2);border:1px solid #e74c3c;color:#ff8f7e;border-radius:6px;cursor:pointer;font-size:.85rem}
.bcan:hover{background:rgba(231,76,60,.4)}
.vacio{text-align:center;color:#777;padding:40px}
footer{text-align:center;padding:20px;color:#555;font-size:.8rem;border-top:1px solid rgba(255,255,255,.05);margin-top:40px}
@media(max-width:600px){.fila,.svcgrid{flex-direction:column;grid-template-columns:1fr}.grid{grid-template-columns:1fr}}
</style>
</head>
<body>

<header>
    <h1>🏨 Hotel Sistema 3</h1>
    <span>Versión Spaghetti — XAMPP / MySQL</span>
</header>

<nav>
    <button class="nbtn activo" id="nav-buscar"   onclick="irA('buscar')">🔍 Buscar Habitaciones</button>
    <button class="nbtn"        id="nav-reservas"  onclick="irA('mis-reservas')">📋 Mis Reservas</button>
    <button class="nbtn"        id="nav-cancelar"  onclick="irA('cancelar')">❌ Cancelar Reserva</button>
</nav>

<div class="wrap">
    <div id="alerta-global"></div>

    <!-- BUSCAR -->
    <div id="sec-buscar">
        <div class="caja">
            <h2>🔍 Buscar Habitaciones Disponibles</h2>
            <div class="fila">
                <div class="fg"><label>📅 Fecha de Entrada</label><input type="date" id="fe"></div>
                <div class="fg"><label>📅 Fecha de Salida</label><input type="date" id="fs"></div>
                <button class="btn" id="btn-buscar" onclick="buscar()">Buscar Disponibilidad</button>
            </div>
        </div>
        <div class="grid" id="lista-habs"><p class="vacio">Ingrese fechas y haga clic en Buscar.</p></div>
    </div>

    <!-- FORMULARIO RESERVA -->
    <div id="sec-reservar" style="display:none">
        <div class="caja" style="max-width:640px;margin:0 auto 24px">
            <h2>📝 Completar Reserva</h2>
            <div id="hab-info">Seleccione una habitación primero.</div>
            <input type="hidden" id="hab-id">
            <div class="fb"><label>👤 Nombre completo *</label><input type="text" id="inp-nombre" placeholder="Juan Pérez"></div>
            <div class="fb"><label>📧 Email *</label><input type="email" id="inp-email" placeholder="juan@ejemplo.com"></div>
            <div class="fb"><label>📱 Teléfono</label><input type="tel" id="inp-tel" placeholder="555-1234"></div>
            <p style="color:#aaa;font-size:.85rem;margin-bottom:6px">✨ Servicios adicionales:</p>
            <div class="svcgrid">
                <div class="svc" id="svc-desayuno" onclick="toggleSvc('desayuno')"><span class="si">🍳</span><span class="sn">Desayuno</span><span class="sp">+$15/noche</span></div>
                <div class="svc" id="svc-spa"      onclick="toggleSvc('spa')">     <span class="si">💆</span><span class="sn">Spa</span>     <span class="sp">+$30/noche</span></div>
                <div class="svc" id="svc-parking"  onclick="toggleSvc('parking')"> <span class="si">🅿️</span><span class="sn">Parking</span> <span class="sp">+$10/noche</span></div>
            </div>
            <div id="precio-box"><span style="color:#888">Calculando precio...</span></div>
            <div style="display:flex;gap:12px;margin-top:8px">
                <button class="btn" id="btn-confirmar" onclick="confirmar()" style="flex:1">✅ Confirmar Reserva</button>
                <button class="btn-gris" onclick="irA('buscar')">← Volver</button>
            </div>
        </div>
    </div>

    <!-- MIS RESERVAS -->
    <div id="sec-mis-reservas" style="display:none">
        <div class="caja">
            <h2>📋 Mis Reservas</h2>
            <div class="fila">
                <div class="fg"><label>📧 Tu email</label><input type="email" id="inp-email-res" placeholder="juan@ejemplo.com"></div>
                <button class="btn" onclick="cargarReservas()">Ver Mis Reservas</button>
            </div>
        </div>
        <div id="lista-reservas"></div>
    </div>

    <!-- CANCELAR -->
    <div id="sec-cancelar" style="display:none">
        <div class="caja caja-roja" style="max-width:500px;margin:0 auto">
            <h2>❌ Cancelar Reserva</h2>
            <div class="fb"><label>🔢 Número de Reserva *</label><input type="number" id="inp-rid" placeholder="Ej: 3" min="1"></div>
            <div class="fb" style="margin-bottom:20px"><label>📧 Tu Email *</label><input type="email" id="inp-email-can" placeholder="juan@ejemplo.com"></div>
            <button class="btn-rojo" onclick="cancelarPorForm()">❌ Cancelar Esta Reserva</button>
        </div>
    </div>
</div>

<footer>SISTEMA 3: RESERVAS DE HOTEL — Versión Spaghetti — XAMPP + MySQL + PHP</footer>

<script>
// MAL: variables globales sueltas sin encapsulación
var API       = 'index.php'; // apunta al mismo archivo
var habSel    = null;
var emailG    = '';
var svcOn     = {desayuno:false,spa:false,parking:false};
// MAL: constantes duplicadas del PHP
var MESES_A   = [6,7,8,12,1];
var P_DES=15, P_SPA=30, P_PAR=10;

// ===== INIT =====
(function(){
    var hoy=new Date(), man=new Date();
    man.setDate(hoy.getDate()+1);
    function iso(d){return d.toISOString().split('T')[0];}
    document.getElementById('fe').min=iso(hoy);
    document.getElementById('fe').value=iso(hoy);
    document.getElementById('fs').min=iso(man);
    document.getElementById('fs').value=iso(man);
    document.getElementById('fe').onchange=function(){ajustarMinFs();if(habSel)calcPrecio();};
    document.getElementById('fs').onchange=function(){if(habSel)calcPrecio();};
    cargarHabsInicial();
})();

function ajustarMinFs(){
    var fe=document.getElementById('fe').value;
    if(!fe) return;
    var d=new Date(fe); d.setDate(d.getDate()+1);
    document.getElementById('fs').min=d.toISOString().split('T')[0];
    if(document.getElementById('fs').value<=fe){
        document.getElementById('fs').value=d.toISOString().split('T')[0];
    }
}

// ===== NAVEGACIÓN =====
function irA(sec){
    ['buscar','reservar','mis-reservas','cancelar'].forEach(function(s){
        document.getElementById('sec-'+s).style.display=(s===sec)?'block':'none';
    });
    document.querySelectorAll('.nbtn').forEach(function(b){b.classList.remove('activo');});
    var nb=document.getElementById('nav-'+sec);
    if(nb) nb.classList.add('activo');
}

// ===== BUSCAR =====
function cargarHabsInicial(){
    fetch(API+'?accion=listar_habitaciones')
    .then(function(r){return r.json();})
    .then(function(d){if(d.success&&d.habitaciones.length)pintarHabs(d.habitaciones,false);})
    .catch(function(){});
}

function buscar(){
    var fe=document.getElementById('fe').value, fs=document.getElementById('fs').value;
    // MAL: validación duplicada — copia 1
    if(!fe||!fs){alerta('Seleccione ambas fechas','err');return;}
    if(new Date(fs)<=new Date(fe)){alerta('La salida debe ser posterior a la entrada','err');return;}
    var btn=document.getElementById('btn-buscar');
    btn.textContent='Buscando...'; btn.disabled=true;
    fetch(API+'?accion=listar_habitaciones&f_entrada='+fe+'&f_salida='+fs)
    .then(function(r){return r.json();})
    .then(function(d){
        btn.textContent='Buscar Disponibilidad'; btn.disabled=false;
        if(d.success){
            if(!d.habitaciones.length) document.getElementById('lista-habs').innerHTML='<p class="vacio">No hay habitaciones disponibles para esas fechas.</p>';
            else pintarHabs(d.habitaciones,true);
        } else {
            alerta((d.errores||['Error']).join(', '),'err');
        }
    })
    .catch(function(){
        btn.textContent='Buscar Disponibilidad'; btn.disabled=false;
        alerta('Error de conexión con el servidor','err');
    });
}

// MAL: lógica de renderizado mezclada con HTML por concatenación
function pintarHabs(habs,conPrecio){
    var cont=document.getElementById('lista-habs');
    var icos={simple:'🛏️',doble:'🛏️🛏️',suite:'👑'};
    var tags={simple:'ts',doble:'td',suite:'tsu'};
    var html='';
    for(var i=0;i<habs.length;i++){
        var h=habs[i];
        var pest=h.precio_estimado?parseFloat(h.precio_estimado):parseFloat(h.precio_base);
        // MAL: precio recalculado en JS duplicando lógica del servidor — copia 2
        if(conPrecio&&!h.precio_estimado){
            var fe2=new Date(document.getElementById('fe').value);
            var n2=Math.floor((new Date(document.getElementById('fs').value)-fe2)/86400000);
            var m2=fe2.getMonth()+1;
            var mult=MESES_A.indexOf(m2)>=0?1.5:1.0;
            if(h.tipo==='suite') mult*=1.15;
            if(h.tipo==='doble') mult*=1.05;
            pest=Math.round(parseFloat(h.precio_base)*n2*mult*100)/100;
        }
        var noches=h.noches||Math.floor((new Date(document.getElementById('fs').value)-new Date(document.getElementById('fe').value))/86400000);
        var temp=h.temporada||(MESES_A.indexOf(new Date(document.getElementById('fe').value).getMonth()+1)>=0?'alta':'baja');
        var badge=conPrecio?(temp==='alta'?'<span class="balta">🔥 Temporada Alta</span>':'<span class="bbaja">❄️ Temporada Baja</span>'):'';
        var precioH=conPrecio?('<span class="ptotal">TOTAL ('+noches+' noches): <strong>$'+pest.toFixed(2)+'</strong></span>'+badge):'';
        // MAL: objeto serializado en onclick
        var hj=JSON.stringify(h).replace(/\\/g,'\\\\').replace(/'/g,"\\'");
        html+='<div class="card">';
        html+='<div class="chead"><span style="font-size:1.8rem">'+(icos[h.tipo]||'🏨')+'</span>';
        html+='<h3>Habitación '+h.numero+'</h3><span class="tag '+(tags[h.tipo]||'')+'">'+h.tipo.toUpperCase()+'</span></div>';
        html+='<p class="cdesc">'+h.descripcion+'</p>';
        html+='<p class="ccap">👥 Capacidad: '+h.capacidad+' persona(s)</p>';
        html+='<div class="cprecios"><span class="pb">Base: $'+parseFloat(h.precio_base).toFixed(2)+'/noche</span>'+precioH+'</div>';
        html+='<button class="btn-res" onclick="seleccionar(this)" data-hab=\''+hj+'\'>Reservar esta habitación</button>';
        html+='</div>';
    }
    cont.innerHTML=html;
}

// ===== SELECCIONAR HABITACIÓN =====
function seleccionar(btn){
    var raw=btn.getAttribute('data-hab');
    try{ habSel=JSON.parse(raw); }catch(e){ alerta('Error al leer habitación','err'); return; }
    irA('reservar');
    document.getElementById('hab-id').value=habSel.id;
    document.getElementById('hab-info').innerHTML=
        '<strong>Habitación '+habSel.numero+'</strong> — '+habSel.tipo.toUpperCase()+
        ' &nbsp;|&nbsp; Base: <strong>$'+parseFloat(habSel.precio_base).toFixed(2)+'/noche</strong>';
    // resetear servicios
    ['desayuno','spa','parking'].forEach(function(s){
        svcOn[s]=false;
        document.getElementById('svc-'+s).classList.remove('on');
    });
    calcPrecio();
}

// ===== SERVICIOS =====
function toggleSvc(s){
    svcOn[s]=!svcOn[s];
    document.getElementById('svc-'+s).classList.toggle('on',svcOn[s]);
    calcPrecio();
}

// ===== CALCULAR PRECIO =====
function calcPrecio(){
    if(!habSel) return;
    var fe=document.getElementById('fe').value, fs=document.getElementById('fs').value;
    // MAL: validación duplicada — copia 3
    if(!fe||!fs||new Date(fs)<=new Date(fe)){
        document.getElementById('precio-box').innerHTML='<span style="color:#ff8f7e">Fechas inválidas</span>'; return;
    }
    var des=svcOn.desayuno?'1':'0', spa=svcOn.spa?'1':'0', par=svcOn.parking?'1':'0';
    var url=API+'?accion=calcular_precio&habitacion_id='+habSel.id+'&f_entrada='+fe+'&f_salida='+fs+'&desayuno='+des+'&spa='+spa+'&parking='+par;
    document.getElementById('precio-box').innerHTML='<span style="color:#888">Calculando...</span>';
    fetch(url)
    .then(function(r){return r.json();})
    .then(function(d){
        if(d.precio_total!==undefined){
            document.getElementById('precio-box').innerHTML=
                '<div><span class="pnum">$'+parseFloat(d.precio_total).toFixed(2)+'</span>'+
                '<span class="pdet">'+d.noches+' noches · Temporada '+d.temporada.toUpperCase()+'</span></div>';
        } else {
            document.getElementById('precio-box').innerHTML='<span style="color:#ff8f7e">'+(d.error||'Error al calcular')+'</span>';
        }
    })
    .catch(function(){
        document.getElementById('precio-box').innerHTML='<span style="color:#aaa">Sin conexión</span>';
    });
}

// ===== CONFIRMAR RESERVA =====
function confirmar(){
    var nombre=document.getElementById('inp-nombre').value.trim();
    var email=document.getElementById('inp-email').value.trim();
    var tel=document.getElementById('inp-tel').value.trim();
    var fe=document.getElementById('fe').value, fs=document.getElementById('fs').value;
    var des=svcOn.desayuno?'1':'0', spa=svcOn.spa?'1':'0', par=svcOn.parking?'1':'0';
    // MAL: validación duplicada — copia 4
    var errs=[];
    if(!nombre)                        errs.push('El nombre es obligatorio');
    if(!email||!email.includes('@'))   errs.push('Email inválido');
    if(!habSel)                        errs.push('No hay habitación seleccionada');
    if(!fe||!fs)                       errs.push('Faltan las fechas');
    if(fe&&fs&&new Date(fs)<=new Date(fe)) errs.push('Fechas incorrectas');
    if(errs.length){alerta(errs.join(' | '),'err');return;}
    emailG=email;
    var fd=new FormData();
    fd.append('habitacion_id',habSel.id); fd.append('nombre',nombre);
    fd.append('email',email);             fd.append('telefono',tel);
    fd.append('f_entrada',fe);            fd.append('f_salida',fs);
    fd.append('desayuno',des);            fd.append('spa',spa);
    fd.append('parking',par);
    var btn=document.getElementById('btn-confirmar');
    btn.textContent='Procesando...'; btn.disabled=true;
    fetch(API+'?accion=hacer_reserva',{method:'POST',body:fd})
    .then(function(r){return r.json();})
    .then(function(d){
        btn.textContent='Confirmar Reserva'; btn.disabled=false;
        if(d.success){
            habSel=null;
            document.getElementById('inp-nombre').value='';
            document.getElementById('inp-email').value='';
            document.getElementById('inp-tel').value='';
            ['desayuno','spa','parking'].forEach(function(s){svcOn[s]=false;document.getElementById('svc-'+s).classList.remove('on');});
            irA('buscar');
            var svcTxt=d.servicios&&d.servicios.length?'<p>✨ Servicios: '+d.servicios.join(', ')+'</p>':'';
            document.getElementById('alerta-global').innerHTML=
                '<div class="ok-grande"><h3>✅ ¡Reserva Confirmada!</h3>'+
                '<p>Número: <strong>#'+d.reserva_id+'</strong></p>'+
                '<p>Total: <strong>$'+parseFloat(d.precio).toFixed(2)+'</strong></p>'+
                '<p>'+d.noches+' noches · Temporada '+d.temporada+'</p>'+
                svcTxt+
                '<p style="font-size:.85rem;color:#aaa;margin-top:8px">📧 Confirmación enviada a '+email+'</p></div>';
            window.scrollTo(0,0);
        } else {
            alerta((d.errores||['Error desconocido']).join(' | '),'err');
        }
    })
    .catch(function(){btn.textContent='Confirmar Reserva';btn.disabled=false;alerta('Error de conexión','err');});
}

// ===== MIS RESERVAS =====
function cargarReservas(){
    var email=document.getElementById('inp-email-res').value.trim();
    // MAL: validación duplicada — copia 5
    if(!email||!email.includes('@')){alerta('Ingrese un email válido','err');return;}
    emailG=email;
    fetch(API+'?accion=mis_reservas&email='+encodeURIComponent(email))
    .then(function(r){return r.json();})
    .then(function(d){if(d.success)pintarReservas(d.reservas);else alerta(d.error||'Error','err');})
    .catch(function(){alerta('Error de conexión','err');});
}

function pintarReservas(rs){
    var cont=document.getElementById('lista-reservas');
    if(!rs||!rs.length){cont.innerHTML='<p class="vacio">No tiene reservas con ese email.</p>';return;}
    var html='';
    for(var i=0;i<rs.length;i++){
        var r=rs[i];
        var col=r.estado==='activa'?'#27ae60':r.estado==='cancelada'?'#e74c3c':'#7f8c8d';
        var svcTxt='';
        try{var sv=JSON.parse(r.servicios_extra||'[]');if(sv.length)svcTxt='<p>✨ Servicios: '+sv.join(', ')+'</p>';}catch(e){}
        var bCan=r.estado==='activa'?'<button class="bcan" onclick="cancelarId('+r.id+')">Cancelar</button>':'';
        html+='<div class="cres"><div class="rhead"><strong>Reserva #'+r.id+'</strong><span class="est" style="background:'+col+'">'+r.estado.toUpperCase()+'</span></div>';
        html+='<p>🏨 Hab. '+r.numero+' ('+r.tipo+') — '+r.descripcion+'</p>';
        html+='<p>📅 Entrada: '+r.fecha_entrada+' | Salida: '+r.fecha_salida+'</p>';
        html+='<p>🌙 '+r.noches+' noches | Temporada: '+r.temporada+'</p>';
        html+='<p class="pres">💰 Total: $'+parseFloat(r.precio_total).toFixed(2)+'</p>';
        html+=svcTxt+bCan+'</div>';
    }
    cont.innerHTML=html;
}

// ===== CANCELAR =====
function cancelarId(rid){
    var email=emailG||document.getElementById('inp-email-res').value.trim();
    if(!email||!email.includes('@')){alerta('Primero busque sus reservas ingresando su email','err');return;}
    if(!confirm('¿Cancelar la reserva #'+rid+'?')) return;
    _cancelar(rid,email);
}

function cancelarPorForm(){
    var rid=document.getElementById('inp-rid').value.trim();
    var email=document.getElementById('inp-email-can').value.trim();
    // MAL: validación duplicada — copia 6
    if(!rid||isNaN(rid)){alerta('Número de reserva inválido','err');return;}
    if(!email||!email.includes('@')){alerta('Email inválido','err');return;}
    if(!confirm('¿Cancelar la reserva #'+rid+'?')) return;
    emailG=email; _cancelar(parseInt(rid),email);
}

function _cancelar(rid,email){
    var fd=new FormData();
    fd.append('reserva_id',rid); fd.append('email_usuario',email);
    fetch(API+'?accion=cancelar_reserva',{method:'POST',body:fd})
    .then(function(r){return r.json();})
    .then(function(d){
        if(d.success){
            alerta(d.mensaje,'ok');
            if(document.getElementById('sec-mis-reservas').style.display!=='none')
                setTimeout(cargarReservas,700);
        } else {
            alerta(d.mensaje||'No se pudo cancelar','err');
        }
    })
    .catch(function(){alerta('Error de conexión','err');});
}

// ===== ALERTA =====
function alerta(msg,tipo){
    var cls=tipo==='err'?'alerta-err':'alerta-ok';
    var ico=tipo==='err'?'❌':'✅';
    document.getElementById('alerta-global').innerHTML='<div class="alerta '+cls+'">'+ico+' '+msg+'</div>';
    window.scrollTo(0,0);
    setTimeout(function(){document.getElementById('alerta-global').innerHTML='';},5000);
}
</script>
</body>
</html>
