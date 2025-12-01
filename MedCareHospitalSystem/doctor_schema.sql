-- Doctor Side Hospital Management System Database Schema
-- Additional tables for doctor functionality

-- Add password column to doctors table if it doesn't exist
ALTER TABLE doctors ADD COLUMN IF NOT EXISTS password VARCHAR(255) DEFAULT NULL;
ALTER TABLE doctors ADD COLUMN IF NOT EXISTS phone VARCHAR(15) DEFAULT NULL;
ALTER TABLE doctors DROP COLUMN IF EXISTS bio;

CREATE TABLE IF NOT EXISTS qualifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) UNIQUE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS doctor_qualifications (
    doctor_id INT NOT NULL,
    qualification_id INT NOT NULL,
    PRIMARY KEY (doctor_id, qualification_id),
    CONSTRAINT fk_dq_doctor FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
    CONSTRAINT fk_dq_qualification FOREIGN KEY (qualification_id) REFERENCES qualifications(id) ON DELETE RESTRICT
);
SET @has_qualification_column := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'doctors'
      AND COLUMN_NAME = 'qualification'
);

SET @seed_qualification_sql := IF(
    @has_qualification_column > 0,
    'INSERT INTO qualifications (name)
     SELECT DISTINCT TRIM(qualification)
     FROM doctors
     WHERE qualification IS NOT NULL AND TRIM(qualification) <> ''
     ON DUPLICATE KEY UPDATE name = VALUES(name)',
    'SELECT 1'
);
PREPARE stmt FROM @seed_qualification_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @seed_doctor_qualification_sql := IF(
    @has_qualification_column > 0,
    'INSERT INTO doctor_qualifications (doctor_id, qualification_id)
     SELECT d.id, q.id
     FROM doctors d
     JOIN qualifications q ON q.name = TRIM(d.qualification)
     WHERE d.qualification IS NOT NULL AND TRIM(d.qualification) <> ''
     ON DUPLICATE KEY UPDATE qualification_id = VALUES(qualification_id)',
    'SELECT 1'
);
PREPARE stmt FROM @seed_doctor_qualification_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @drop_qualification_sql := IF(
    @has_qualification_column > 0,
    'ALTER TABLE doctors DROP COLUMN qualification',
    'SELECT 1'
);
PREPARE stmt FROM @drop_qualification_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
SET @qualification_fk := (
    SELECT CONSTRAINT_NAME
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'doctors'
      AND COLUMN_NAME = 'qualification_id'
      AND REFERENCED_TABLE_NAME = 'qualifications'
    LIMIT 1
);
SET @drop_fk_sql := IFNULL(CONCAT('ALTER TABLE doctors DROP FOREIGN KEY ', @qualification_fk), 'SELECT 1');
PREPARE stmt FROM @drop_fk_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @qualification_index := (
    SELECT INDEX_NAME
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'doctors'
      AND COLUMN_NAME = 'qualification_id'
      AND INDEX_NAME <> 'PRIMARY'
    LIMIT 1
);
SET @drop_idx_sql := IFNULL(CONCAT('DROP INDEX ', @qualification_index, ' ON doctors'), 'SELECT 1');
PREPARE stmt FROM @drop_idx_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @drop_col_sql := (
    SELECT IF(
        COUNT(*) > 0,
        'ALTER TABLE doctors DROP COLUMN qualification_id',
        'SELECT 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'doctors'
      AND COLUMN_NAME = 'qualification_id'
);
PREPARE stmt FROM @drop_col_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
-- Update existing doctors with passwords and phone numbers
UPDATE doctors SET 
    password = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', -- password: 'password'
    phone = contact
WHERE password IS NULL;
-- Table: availableday (stores canonical day names)
CREATE TABLE IF NOT EXISTS availableday (
    id TINYINT AUTO_INCREMENT PRIMARY KEY,
    day_name VARCHAR(20) NOT NULL UNIQUE,
    sort_order TINYINT NOT NULL UNIQUE
);

INSERT INTO availableday (day_name, sort_order) VALUES
    ('Monday', 1),
    ('Tuesday', 2),
    ('Wednesday', 3),
    ('Thursday', 4),
    ('Friday', 5),
    ('Saturday', 6),
    ('Sunday', 7)
ON DUPLICATE KEY UPDATE
    day_name = VALUES(day_name),
    sort_order = VALUES(sort_order);
-- Table: doctor_availability
CREATE TABLE doctor_availability (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_id INT NOT NULL,
    available_day_id TINYINT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
   FOREIGN KEY (available_day_id) REFERENCES availableday(id) ON DELETE RESTRICT,
    UNIQUE KEY unique_doctor_day_time (doctor_id, available_day_id, start_time)
);

-- Table: feedback
CREATE TABLE feedback (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    doctor_id INT NOT NULL,
    appointment_id INT DEFAULT NULL,
    feedback_text TEXT NOT NULL,
    rating INT NOT NULL CHECK (rating >= 1 AND rating <= 5),
    feedback_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL
);

-- Add indexes for better performance
CREATE INDEX idx_doctor_availability_doctor ON doctor_availability(doctor_id);
CREATE INDEX idx_doctor_availability_day ON doctor_availability(available_day_id);
CREATE INDEX idx_feedback_doctor ON feedback(doctor_id);
CREATE INDEX idx_feedback_patient ON feedback(patient_id);
CREATE INDEX idx_feedback_rating ON feedback(rating);
CREATE INDEX idx_feedback_date ON feedback(feedback_date);

-- Create a view for doctor statistics
CREATE OR REPLACE VIEW doctor_stats AS
SELECT 
    d.id,
    d.name,
    COALESCE(s.name, 'Not specified') AS specialization_name,
    COUNT(DISTINCT a.id) AS total_appointments,
    COUNT(DISTINCT CASE WHEN a.status = 'Completed' THEN a.id END) AS completed_appointments,
    COUNT(DISTINCT CASE WHEN a.appointment_date >= CURDATE() THEN a.id END) AS upcoming_appointments,
    COUNT(DISTINCT f.id) AS total_feedback,
    ROUND(AVG(f.rating), 1) AS average_rating
FROM doctors d
LEFT JOIN specializations s ON d.specialization_id = s.id
LEFT JOIN appointments a ON d.id = a.doctor_id
LEFT JOIN feedback f ON d.id = f.doctor_id
GROUP BY d.id, d.name, specialization_name;


-- Create a view for doctor schedule
CREATE VIEW doctor_schedule AS
SELECT 
    a.id,
    a.appointment_date,
    a.appointment_time,
    a.status,
    a.notes,
    d.name AS doctor_name,
    p.name AS patient_name,
    p.phone AS patient_phone,
    p.email AS patient_email
FROM appointments a
JOIN doctors d ON a.doctor_id = d.id
JOIN patients p ON a.patient_id = p.id
ORDER BY a.appointment_date DESC, a.appointment_time DESC;