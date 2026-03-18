<?php
// ARCHIVO DE DIAGNÓSTICO — ábrelo en http://localhost/spaghetti/test.php
// Si ves este archivo con resultados verdes, el sistema puede funcionar.
?><!DOCTYPE html>
<html><head><meta charset="UTF-8"><title>Diagnóstico</title>
<style>body{font-family:monospace;background:#111;color:#eee;padding:20px}
.ok{color:#2ecc71}.er{color:#e74c3c}.ti{color:#f0c040;font-size:1.1rem;margin:16px 0 6px;border-bottom:1px solid #333}
pre{background:#1a1a1a;padding:12px;border-radius:6px;overflow:auto}
</style></head><body>
<h2 style="color:#f0c040">🔧 Diagnóstico Sistema 3 — Reservas Hotel</h2>

<?php
$ok = true;

// 1. PHP
echo '<p class="ti">1. Versión PHP</p>';
echo '<p class="ok">✅ PHP '.phpversion().'</p>';

// 2. MySQLi
echo '<p class="ti">2. Extensión MySQLi</p>';
if (extension_loaded('mysqli')) echo '<p class="ok">✅ MySQLi disponible</p>';
else { echo '<p class="er">❌ MySQLi NO disponible — habilítalo en php.ini</p>'; $ok=false; }

// 3. Conexión DB
echo '<p class="ti">3. Conexión a MySQL</p>';
$db = @new mysqli('localhost','root','','hotel_reservas');
if ($db->connect_error) {
    echo '<p class="er">❌ Error: '.$db->connect_error.'</p>';
    echo '<p class="er">→ Asegúrate de haber importado database.sql en phpMyAdmin</p>';
    $ok = false;
} else {
    echo '<p class="ok">✅ Conectado a hotel_reservas</p>';

    // 4. Tablas
    echo '<p class="ti">4. Tablas en la base de datos</p>';
    $tablas = ['habitaciones','usuarios','reservas','notificaciones'];
    foreach ($tablas as $t) {
        $r = $db->query("SHOW TABLES LIKE '$t'");
        if ($r && $r->num_rows>0) echo '<p class="ok">✅ Tabla `'.$t.'` existe</p>';
        else { echo '<p class="er">❌ Tabla `'.$t.'` NO existe — importa database.sql</p>'; $ok=false; }
    }

    // 5. Habitaciones
    echo '<p class="ti">5. Datos en habitaciones</p>';
    $r = $db->query("SELECT COUNT(*) as n FROM habitaciones WHERE disponible=1");
    if ($r) {
        $row = $r->fetch_assoc();
        if ($row['n']>0) echo '<p class="ok">✅ '.$row['n'].' habitaciones disponibles</p>';
        else { echo '<p class="er">❌ No hay habitaciones — importa database.sql</p>'; $ok=false; }
    }

    // 6. Test endpoint listar
    echo '<p class="ti">6. Test endpoint listar_habitaciones</p>';
    $res = $db->query("SELECT * FROM habitaciones WHERE disponible=1 ORDER BY tipo LIMIT 3");
    if ($res) {
        echo '<p class="ok">✅ Query funciona — habitaciones encontradas:</p><pre>';
        while ($row=$res->fetch_assoc()) echo $row['numero'].' | '.$row['tipo'].' | $'.$row['precio_base']."\n";
        echo '</pre>';
    } else {
        echo '<p class="er">❌ Error en query: '.$db->error.'</p>'; $ok=false;
    }
}

// 7. hotel.php existe
echo '<p class="ti">7. Archivo hotel.php</p>';
if (file_exists(__DIR__.'/hotel.php')) echo '<p class="ok">✅ hotel.php existe</p>';
else { echo '<p class="er">❌ hotel.php NO existe en '.htmlspecialchars(__DIR__).'</p>'; $ok=false; }

// 8. index.html existe
echo '<p class="ti">8. Archivo index.html</p>';
if (file_exists(__DIR__.'/index.html')) echo '<p class="ok">✅ index.html existe</p>';
else { echo '<p class="er">❌ index.html NO existe</p>'; $ok=false; }

// Resumen
echo '<p class="ti">RESULTADO</p>';
if ($ok) echo '<p class="ok" style="font-size:1.2rem">✅ Todo listo — abre http://localhost/spaghetti/</p>';
else      echo '<p class="er" style="font-size:1.2rem">❌ Hay errores — corrígelos arriba antes de usar el sistema</p>';
?>
</body></html>
