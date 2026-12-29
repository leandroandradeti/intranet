<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este utilitario somente pode ser executado pela linha de comando.');
}

echo "Utilitario demonstrativo: use admin_users.php para alterar niveis ficticios." . PHP_EOL;
