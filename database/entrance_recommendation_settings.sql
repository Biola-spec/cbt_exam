-- Single global placement & auto-recommendation settings for all student entrance exams
CREATE TABLE IF NOT EXISTS entrance_recommendation_settings (
    id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    direct_cutoff DECIMAL(5,2) NOT NULL DEFAULT 50.00,
    intervention_min DECIMAL(5,2) NOT NULL DEFAULT 40.00,
    max_intervention_subjects INT(11) NOT NULL DEFAULT 2,
    step_down_max DECIMAL(5,2) NOT NULL DEFAULT 39.00,
    officer_name VARCHAR(150) NOT NULL DEFAULT '',
    officer_title VARCHAR(150) NOT NULL DEFAULT 'Examination Officer',
    office_banner VARCHAR(150) NOT NULL DEFAULT 'OFFICE OF THE EXAMINATION OFFICER',
    rc_number VARCHAR(50) NOT NULL DEFAULT '953785',
    school_email VARCHAR(150) NOT NULL DEFAULT 'info@famaiis.sch.ng',
    school_website VARCHAR(150) NOT NULL DEFAULT 'www.famaiis.sch.ng',
    school_full_address VARCHAR(255) NOT NULL DEFAULT 'No 4, A Close Musa Danjuma Street, Off 69 Road, Gwarimpa 2, Abuja.',
    bank_name VARCHAR(150) NOT NULL DEFAULT 'Jaiz bank',
    bank_account_name VARCHAR(150) NOT NULL DEFAULT 'Fama Islamic International School',
    bank_account_number VARCHAR(50) NOT NULL DEFAULT '0000102602',
    updated_by INT(11) DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Run once on existing databases to record the chosen class upon admission:
-- (Skip if column `admitted_class_id` already exists.)
ALTER TABLE entrance_applications
    ADD COLUMN admitted_class_id INT(11) DEFAULT NULL AFTER target_class_id;
