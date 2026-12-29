CREATE TABLE IF NOT EXISTS user_theme_preferences (
    user_id INT NOT NULL PRIMARY KEY,
    theme VARCHAR(16) NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_user_theme_preferences_theme CHECK (theme IN ('claro', 'escuro'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
