-- Per-class visibility controls for Early Years report headings, content, and scores.
CREATE TABLE IF NOT EXISTS early_years_class_report_visibility (
    class_id INT NOT NULL PRIMARY KEY,
    settings_json LONGTEXT NOT NULL,
    updated_by INT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ey_visibility_class
        FOREIGN KEY (class_id) REFERENCES early_years_classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
