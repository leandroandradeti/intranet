<?php

declare(strict_types=1);

function rhThemeNormalizePreference(?string $theme): string
{
    $theme = is_string($theme) ? strtolower(trim($theme)) : '';
    return in_array($theme, ['claro', 'escuro'], true) ? $theme : 'colorido';
}

function rhThemeLoadPreference(mysqli $connection, int $userId): string
{
    $table = $connection->query("SHOW TABLES LIKE 'user_theme_preferences'");
    if (!$table || $table->num_rows === 0) {
        return 'colorido';
    }

    $statement = $connection->prepare(
        'SELECT theme FROM user_theme_preferences WHERE user_id = ? LIMIT 1'
    );
    if (!$statement) {
        return 'colorido';
    }
    $statement->bind_param('i', $userId);
    $statement->execute();
    $result = $statement->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $statement->close();
    return rhThemeNormalizePreference(is_array($row) ? ($row['theme'] ?? null) : null);
}

function rhThemePersistPreference(mysqli $connection, int $userId, string $theme): bool
{
    $theme = rhThemeNormalizePreference($theme);
    $connection->query(
        "CREATE TABLE IF NOT EXISTS user_theme_preferences (
            user_id INT NOT NULL PRIMARY KEY,
            theme VARCHAR(20) NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $statement = $connection->prepare(
        'INSERT INTO user_theme_preferences (user_id, theme)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE theme = VALUES(theme)'
    );
    if (!$statement) {
        return false;
    }
    $statement->bind_param('is', $userId, $theme);
    $saved = $statement->execute();
    $statement->close();
    return $saved;
}

function rhThemeLocalPath(string $path): string
{
    $basePath = '/intranet';
    if (function_exists('appBaseUrl')) {
        $configuredPath = parse_url(appBaseUrl(), PHP_URL_PATH);
        if (is_string($configuredPath)) {
            $basePath = rtrim($configuredPath, '/');
        }
    }

    return $basePath . '/' . ltrim($path, '/');
}

function rhThemeInjectResponse(string $html): string
{
    $theme = rhThemeNormalizePreference(
        is_array($_SESSION ?? null) ? ($_SESSION['ui_theme'] ?? null) : null
    );

    $headMarker = '</head>';
    $themeTag = '<meta name="imp-theme" data-theme="' . htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') . '" content="' . htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') . '">'
        . '<link rel="stylesheet" href="' . htmlspecialchars(
            rhThemeLocalPath('shared/theme/theme.css'),
            ENT_QUOTES,
            'UTF-8'
        ) . '">';
    if (stripos($html, $headMarker) !== false) {
        $html = preg_replace('/<\/head>/i', $themeTag . '</head>', $html, 1) ?? $html;
    }

    if (!isset($_SESSION['user_id'])) {
        return $html;
    }

    $userId = (int)$_SESSION['user_id'];
    $csrf = isset($_SESSION['theme_preferences_csrf']) && is_string($_SESSION['theme_preferences_csrf'])
        ? $_SESSION['theme_preferences_csrf']
        : '';
    $picker = '<button class="shared-theme-picker" data-theme="' . htmlspecialchars($theme, ENT_QUOTES, 'UTF-8')
        . '" data-user-id="' . $userId
        . '" data-csrf="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8')
        . '" data-endpoint="' . htmlspecialchars(
            rhThemeLocalPath('theme_preferences.php'),
            ENT_QUOTES,
            'UTF-8'
        ) . '">Tema</button>';

    $navbarMarker = '</nav>';
    if (stripos($html, $navbarMarker) !== false) {
        $html = preg_replace('/<\/nav>/i', $picker . '</nav>', $html, 1) ?? $html;
    }

    return $html;
}
