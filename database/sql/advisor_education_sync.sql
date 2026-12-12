-- Run on the configured reporting database (normally student_dw).
CREATE TABLE IF NOT EXISTS advisor_education_sync (
    id TINYINT UNSIGNED PRIMARY KEY,
    status VARCHAR(16) NOT NULL DEFAULT 'idle',
    run_id CHAR(36) NULL,
    updated_at DATETIME NULL,
    last_successful_sync_at DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS advisor_education_students (
    student_code VARCHAR(64) PRIMARY KEY,
    cohort_year SMALLINT UNSIGNED NOT NULL,
    academic_year SMALLINT UNSIGNED NULL,
    plan_status VARCHAR(16) NOT NULL,
    assessed BOOLEAN NOT NULL,
    pending_courses LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO advisor_education_sync (id) VALUES (1);
