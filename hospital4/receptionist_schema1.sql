-- ===========================
-- Reception / Availability patch (idempotent)
-- ===========================

-- 1) Receptionists
CREATE TABLE IF NOT EXISTS receptionists (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- 2) Appointments: extend status enum & tracking columns
ALTER TABLE appointments
    MODIFY COLUMN status ENUM('Pending', 'Confirmed', 'Completed', 'Cancelled', 'Rejected') DEFAULT 'Pending',
    ADD COLUMN IF NOT EXISTS handled_by_receptionist_id INT NULL AFTER status,
    ADD COLUMN IF NOT EXISTS handled_at TIMESTAMP NULL DEFAULT NULL AFTER handled_by_receptionist_id,
    ADD COLUMN IF NOT EXISTS status_updated_at TIMESTAMP NULL DEFAULT NULL AFTER handled_at,
    ADD COLUMN IF NOT EXISTS status_updated_by_role ENUM('patient', 'doctor', 'receptionist', 'system') DEFAULT NULL AFTER status_updated_at,
    ADD COLUMN IF NOT EXISTS status_updated_by_id INT NULL AFTER status_updated_by_role,
    ADD COLUMN IF NOT EXISTS appointment_updated_at TIMESTAMP NULL DEFAULT NULL AFTER status_updated_by_id,
    ADD COLUMN IF NOT EXISTS appointment_updated_by_role ENUM('patient', 'doctor', 'receptionist', 'system') DEFAULT NULL AFTER appointment_updated_at,
    ADD COLUMN IF NOT EXISTS appointment_updated_by_id INT NULL AFTER appointment_updated_by_role;

-- Link handled_by_receptionist_id to receptionists table (idempotent)
SET @fk_exists := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointments'
      AND CONSTRAINT_NAME = 'fk_appointments_receptionist'
);
SET @fk_sql := IF(@fk_exists = 0,
    'ALTER TABLE appointments ADD CONSTRAINT fk_appointments_receptionist FOREIGN KEY (handled_by_receptionist_id) REFERENCES receptionists(id) ON DELETE SET NULL',
    'SELECT 1');
PREPARE fk_stmt FROM @fk_sql;
EXECUTE fk_stmt;
DEALLOCATE PREPARE fk_stmt;

-- Helpful index for reporting by receptionist
CREATE INDEX IF NOT EXISTS idx_appointment_receptionist ON appointments(handled_by_receptionist_id);
CREATE INDEX IF NOT EXISTS idx_appointment_status_updated_role ON appointments(status_updated_by_role);
CREATE INDEX IF NOT EXISTS idx_appointment_schedule_updated_role ON appointments(appointment_updated_by_role);

-- 3) Doctor availability
DROP TABLE IF EXISTS doctor_availability;
CREATE TABLE doctor_availability (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_id INT NOT NULL,
    available_day ENUM('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday') NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_doctor_availability_doctor
        FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
    UNIQUE KEY unique_doctor_day_time (doctor_id, available_day, start_time)
);
CREATE TABLE IF NOT EXISTS doctor_slot_overrides (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_id INT NOT NULL,
    slot_date DATE NOT NULL,
    slot_time TIME NOT NULL,
    is_available BOOLEAN NOT NULL DEFAULT FALSE,
    note VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_reception_doctor_slot_overrides_doctor
        FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_doctor_slot (doctor_id, slot_date, slot_time)
);
-- 4) Indexes (drop if exist to avoid duplicate-key errors)
-- Note: IF EXISTS is supported in MySQL 8.0+. If you're on 5.7, remove IF EXISTS and ignore 'can't drop' warnings.

-- appointments.status
DROP INDEX IF EXISTS idx_appointments_status ON appointments;
CREATE INDEX idx_appointments_status ON appointments(status);

-- appointments.appointment_date
-- (You might already have idx_appointment_date from the base schema; this uses a distinct name.)
DROP INDEX IF EXISTS idx_appointments_date ON appointments;
CREATE INDEX idx_appointments_date ON appointments(appointment_date);

-- doctor_availability indexes
DROP INDEX IF EXISTS idx_doctor_availability_doctor ON doctor_availability;
CREATE INDEX idx_doctor_availability_doctor ON doctor_availability(doctor_id);

DROP INDEX IF EXISTS idx_doctor_availability_day ON doctor_availability;
CREATE INDEX idx_doctor_availability_day ON doctor_availability(available_day);
CREATE INDEX IF NOT EXISTS idx_doctor_slot_overrides_doc_date ON doctor_slot_overrides(doctor_id, slot_date);

-- 4) Track which receptionist created a patient profile
ALTER TABLE patients
    ADD COLUMN IF NOT EXISTS registered_by_receptionist_id INT NULL AFTER department_id;

SET @patient_fk_exists := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'patients'
      AND CONSTRAINT_NAME = 'fk_patients_registered_by_receptionist'
);
SET @patient_fk_sql := IF(@patient_fk_exists = 0,
    'ALTER TABLE patients ADD CONSTRAINT fk_patients_registered_by_receptionist FOREIGN KEY (registered_by_receptionist_id) REFERENCES receptionists(id) ON DELETE SET NULL',
    'SELECT 1');
PREPARE patient_fk_stmt FROM @patient_fk_sql;
EXECUTE patient_fk_stmt;
DEALLOCATE PREPARE patient_fk_stmt;

CREATE INDEX IF NOT EXISTS idx_patients_registered_by ON patients(registered_by_receptionist_id);