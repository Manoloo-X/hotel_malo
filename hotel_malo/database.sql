-- ============================================================
-- SISTEMA 3: RESERVAS DE HOTEL
-- Ejecutar en phpMyAdmin ANTES de usar el sistema
-- Credenciales XAMPP por defecto: host=localhost, user=root, pass=''
-- ============================================================

CREATE DATABASE IF NOT EXISTS hotel_reservas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE hotel_reservas;

CREATE TABLE IF NOT EXISTS habitaciones (
    id INT AUTO_INCREMENT PRIMARY KEY,
    numero VARCHAR(10) NOT NULL UNIQUE,
    tipo ENUM('simple','doble','suite') NOT NULL,
    precio_base DECIMAL(10,2) NOT NULL,
    descripcion TEXT,
    disponible TINYINT(1) DEFAULT 1,
    capacidad INT DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS usuarios (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    telefono VARCHAR(20),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS reservas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id INT NOT NULL,
    usuario_id INT NOT NULL,
    fecha_entrada DATE NOT NULL,
    fecha_salida DATE NOT NULL,
    precio_total DECIMAL(10,2) NOT NULL,
    estado ENUM('activa','cancelada','completada') DEFAULT 'activa',
    servicios_extra TEXT,
    temporada ENUM('alta','baja') DEFAULT 'baja',
    noches INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
);

CREATE TABLE IF NOT EXISTS notificaciones (
    id INT AUTO_INCREMENT PRIMARY KEY,
    reserva_id INT,
    tipo ENUM('confirmacion','cancelacion') NOT NULL,
    mensaje TEXT,
    enviado TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (reserva_id) REFERENCES reservas(id)
);

INSERT INTO habitaciones (numero, tipo, precio_base, descripcion, disponible, capacidad) VALUES
('101', 'simple', 80.00,  'Habitación simple con vista al jardín, cama individual', 1, 1),
('102', 'simple', 85.00,  'Habitación simple con vista a la piscina, cama individual', 1, 1),
('201', 'doble',  120.00, 'Habitación doble con terraza, cama matrimonial', 1, 2),
('202', 'doble',  130.00, 'Habitación doble de lujo, jacuzzi privado', 1, 2),
('301', 'suite',  250.00, 'Suite presidencial con sala de estar y vista panorámica', 1, 4),
('302', 'suite',  280.00, 'Suite con terraza privada y piscina, 2 habitaciones', 1, 4);

INSERT INTO usuarios (nombre, email, telefono) VALUES
('Juan Pérez',    'juan@ejemplo.com',   '555-1234'),
('María García',  'maria@ejemplo.com',  '555-5678'),
('Carlos López',  'carlos@ejemplo.com', '555-9012');
