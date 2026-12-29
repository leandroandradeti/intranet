<?php

$error_message = "";
$postLoginReturn = '';
$requestedReturn = trim((string)($_POST['return'] ?? $_GET['return'] ?? ''));
if (
    $requestedReturn !== ''
    && preg_match('/[\r\n\\\\]/', $requestedReturn) !== 1
) {
    $returnParts = parse_url($requestedReturn);
    $returnPath = is_array($returnParts) ? rawurldecode((string)($returnParts['path'] ?? '')) : '';
    $hasExternalTarget = is_array($returnParts)
        && (isset($returnParts['scheme']) || isset($returnParts['host']) || isset($returnParts['user']) || isset($returnParts['pass']));
    $hasTraversal = preg_match('#(?:^|/)\.\.?(/|$)#', $returnPath) === 1;
    if (
        !$hasExternalTarget
        && !$hasTraversal
        && preg_match('#^/rh(?:/|$)#', $returnPath) === 1
    ) {
        $postLoginReturn = (string)($returnParts['path'] ?? '');
        if (isset($returnParts['query'])) {
            $postLoginReturn .= '?' . $returnParts['query'];
        }
    }
}

// Se a sessão expirou por timeout
if (isset($_GET["timeout"]) && $_GET["timeout"] === "true") {
    $error_message = "⏱️ Sessão expirada! Você ficou inativo por mais de 15 minutos e foi desconectado por segurança.";
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $submittedCsrf = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null;
    if (!securityValidateCsrfToken($submittedCsrf)) {
        header('Location: /intranet/', true, 303);
        exit;
    }

    $login = trim($_POST["login"] ?? "");
    $password = $_POST["password"] ?? "";

    if (empty($login) || empty($password)) {
        $error_message = "Matrícula/usuário e credencial são obrigatórios!";
    } else {
        $conn = intranetDatabase();

        if ($conn->connect_error) {
            error_log('Login database connection failed: ' . $conn->connect_error);
            $error_message = "Não foi possível acessar o serviço de autenticação. Tente novamente.";
        } else {
            $isAdminLogin = $login === 'admin';
            $sql = $isAdminLogin
                ? "SELECT id, login, nome, email, senha, nivel, ativo FROM usuarios WHERE login = ? AND nivel = 5 AND ativo = 1 LIMIT 1"
                : "SELECT id, login, nome, email, senha, nivel, ativo FROM usuarios WHERE matricula = ? AND ativo = 1 LIMIT 1";
            $stmt = $conn->prepare($sql);

            if ($stmt) {
                $stmt->bind_param("s", $login);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows > 0) {
                    $row = $result->fetch_assoc();

                    $storedPassword = (string) $row['senha'];
                    $passwordValid = password_verify($password, $storedPassword);
                    $needsRehash = $passwordValid && password_needs_rehash($storedPassword, PASSWORD_DEFAULT);

                    if ($passwordValid) {
                        session_regenerate_id(true);
                        if ($needsRehash) {
                            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                            $stmt_password = $conn->prepare("UPDATE usuarios SET senha = ? WHERE id = ?");
                            if ($stmt_password) {
                                $stmt_password->bind_param("si", $passwordHash, $row['id']);
                                $stmt_password->execute();
                                $stmt_password->close();
                            }
                        }

                        $_SESSION["user_id"] = $row['id'];
                        $_SESSION["login"] = $row['login'];
                        $_SESSION["nome"] = $row['nome'];
                        $_SESSION["email"] = $row['email'];
                        $_SESSION["nivel"] = $row['nivel'];
                        $_SESSION["ultimo_acesso"] = time();
                        $_SESSION['ui_theme'] = rhThemeLoadPreference($conn, (int)$row['id']);
                        writeDailyLog('LOGIN', 'Usuário realizou login.', 'SUCESSO', (string)$row['nome']);

                        $sql_update = "UPDATE usuarios SET ultimo_acesso = NOW() WHERE id = ?";
                        $stmt_update = $conn->prepare($sql_update);
                        if ($stmt_update) {
                            $stmt_update->bind_param("i", $row['id']);
                            $stmt_update->execute();
                            $stmt_update->close();
                        }

                        header("Location: " . ($postLoginReturn !== '' ? $postLoginReturn : 'index.php'));
                        exit();
                    } else {
                        $error_message = "Credenciais incorretas!";
                    }
                } else {
                    $error_message = "Credenciais incorretas!";
                }

                $stmt->close();
            } else {
                error_log('Login query prepare failed: ' . $conn->error);
                $error_message = "Não foi possível processar a autenticação. Tente novamente.";
            }

            $conn->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Intranet</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(50deg, #014DA1 50%, #b8b9cd 100%);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .container {
            width: 100%;
            max-width: 400px;
            padding: 20px;
        }

        .login-box {
            background: white;
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.2);
            overflow: hidden;
            animation: slideIn 0.5s ease-out;
        }

        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateY(-30px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .header {
            background: linear-gradient(50deg, #014DA1 100%, #b8b9cd 100%);
            color: white;
            padding: 40px 20px;
            text-align: center;
        }

        .header h1 {
            font-size: 28px;
            margin-bottom: 10px;
            font-weight: 600;
        }

        .header p {
            font-size: 14px;
            opacity: 0.9;
        }

        .form-container {
            padding: 30px 25px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        label {
            display: block;
            margin-bottom: 8px;
            color: #333;
            font-weight: 500;
            font-size: 14px;
        }

        input[type="text"],
        input[type="password"] {
            width: 100%;
            padding: 12px 15px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
            transition: all 0.3s ease;
            font-family: inherit;
        }

        input[type="text"]:focus,
        input[type="password"]:focus {
            outline: none;
            border-color: #3c4191;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }

        .remember-forgot {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            font-size: 13px;
        }

        .remember-me {
            display: flex;
            align-items: center;
            gap: 5px;
        }

        input[type="checkbox"] {
            cursor: pointer;
            width: 16px;
            height: 16px;
            accent-color: #667eea;
        }

        .remember-me label {
            margin: 0;
            cursor: pointer;
            color: #666;
            font-weight: normal;
        }

        .forgot-password {
            color: #667eea;
            text-decoration: none;
            transition: color 0.3s ease;
            padding: 0;
            border: 0;
            background: transparent;
            font: inherit;
            cursor: pointer;
        }

        .forgot-password:hover {
            color: #764ba2;
            text-decoration: underline;
        }

        .forgot-password:focus-visible,
        .forgot-modal-close:focus-visible,
        .forgot-modal-confirm:focus-visible {
            outline: 3px solid rgba(1, 77, 161, .3);
            outline-offset: 3px;
        }

        .forgot-modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(15, 31, 51, .58);
            backdrop-filter: blur(4px);
        }

        .forgot-modal-backdrop.is-open {
            display: flex;
        }

        .forgot-modal {
            width: min(100%, 420px);
            overflow: hidden;
            border: 1px solid #dce5ee;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 24px 70px rgba(8, 32, 59, .28);
            animation: slideIn .2s ease-out;
        }

        .forgot-modal-header {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 18px 20px 10px;
        }

        .forgot-modal-icon {
            display: grid;
            flex: 0 0 38px;
            width: 38px;
            height: 38px;
            place-items: center;
            border-radius: 50%;
            background: #eaf3fc;
            color: #014da1;
            font-size: 22px;
            font-weight: 700;
        }

        .forgot-modal-heading {
            flex: 1;
            min-width: 0;
        }

        .forgot-modal-heading h2 {
            margin: 1px 0 4px;
            color: #16324d;
            font-size: 18px;
        }

        .forgot-modal-heading p {
            margin: 0;
            color: #68798a;
            font-size: 13px;
            line-height: 1.5;
        }

        .forgot-modal-close {
            flex: 0 0 32px;
            width: 32px;
            height: 32px;
            padding: 0;
            border: 0;
            border-radius: 6px;
            background: transparent;
            color: #68798a;
            font-size: 22px;
            line-height: 1;
            cursor: pointer;
        }

        .forgot-modal-close:hover {
            background: #f0f4f8;
            color: #16324d;
        }

        .forgot-modal-actions {
            display: flex;
            justify-content: flex-end;
            padding: 8px 20px 16px;
        }

        .forgot-modal-confirm {
            min-width: 88px;
            padding: 9px 16px;
            border: 0;
            border-radius: 6px;
            background: #014da1;
            color: #fff;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        .forgot-modal-confirm:hover {
            background: #003e83;
        }

        .btn-login {
            width: 100%;
            padding: 12px;
            background: linear-gradient(50deg, #014DA1 50%, #b8b9cd 100%);
            color: white;
            border: none;
            border-radius: 5px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
        }

        .btn-login:active {
            transform: translateY(0);
        }

        .alert {
            padding: 12px 15px;
            border-radius: 5px;
            margin-bottom: 20px;
            font-size: 14px;
            animation: slideDown 0.3s ease-out;
        }

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .alert-error {
            background-color: #fee;
            border: 1px solid #fcc;
            color: #c33;
        }

        .info-box {
            background: #f0f0f0;
            border-left: 4px solid #3c4191;
            padding: 12px;
            margin-top: 20px;
            border-radius: 3px;
            font-size: 12px;
            color: #666;
        }

        .info-box strong {
            color: #333;
        }

        @media (max-width: 480px) {
            .container {
                padding: 10px;
            }

            .login-box {
                border-radius: 8px;
            }

            .header {
                padding: 30px 15px;
            }

            .header h1 {
                font-size: 24px;
            }

            .form-container {
                padding: 25px 20px;
            }
        }
    </style>
</head>

<body>
    <div class="container">
        <div class="login-box">
            <div class="header">
                <div aria-label="INTRANET" style="font-size:30px;font-weight:700;letter-spacing:2px;">INTRANET</div>
                <p>Acesso Restrito</p>
            </div>

            <div class="form-container">
                <?php if (!empty($error_message)): ?>
                    <div class="alert alert-error">
                        <strong>Erro:</strong> <?php echo securityEsc($error_message); ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?php echo securityEsc(securityCsrfToken()); ?>">
                    <?php if ($postLoginReturn !== ''): ?>
                        <input type="hidden" name="return" value="<?php echo htmlspecialchars($postLoginReturn, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php endif; ?>
                    <div class="form-group">
                        <label for="login">Matrícula</label>
                        <input
                            type="text"
                            id="login"
                            name="login"
                            placeholder="Digite sua matrícula"
                            value="<?php echo isset($_POST['login']) ? securityEsc(trim((string)$_POST['login'])) : ''; ?>"
                            required
                            autofocus>
                    </div>

                    <div class="form-group">
                        <label for="password">Senha</label>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Digite sua senha"
                            required>
                    </div>

                    <div class="remember-forgot">
                        <div class="remember-me">
                            <input type="checkbox" id="remember" name="remember">
                            <label for="remember">Lembrar-me</label>
                        </div>
                        <button type="button" class="forgot-password" id="forgotPasswordButton" aria-haspopup="dialog" aria-controls="forgotPasswordModal">Esqueceu a senha?</button>
                    </div>

                    <button type="submit" class="btn-login">Entrar</button>
                </form>

            </div>
        </div>
    </div>
    <div class="forgot-modal-backdrop" id="forgotPasswordModal" aria-hidden="true">
        <section class="forgot-modal" role="dialog" aria-modal="true" aria-labelledby="forgotPasswordTitle" aria-describedby="forgotPasswordMessage">
            <div class="forgot-modal-header">
                <div class="forgot-modal-icon" aria-hidden="true">?</div>
                <div class="forgot-modal-heading">
                    <h2 id="forgotPasswordTitle">Redefinição de senha</h2>
                    <p id="forgotPasswordMessage">Procure o departamento de TI para redefinir sua senha.</p>
                </div>
                <button type="button" class="forgot-modal-close" id="forgotPasswordClose" aria-label="Fechar">&times;</button>
            </div>
            <div class="forgot-modal-actions">
                <button type="button" class="forgot-modal-confirm" id="forgotPasswordConfirm">Entendi</button>
            </div>
        </section>
    </div>
    <script>
        const forgotPasswordButton = document.getElementById('forgotPasswordButton');
        const forgotPasswordModal = document.getElementById('forgotPasswordModal');
        const forgotPasswordClose = document.getElementById('forgotPasswordClose');
        const forgotPasswordConfirm = document.getElementById('forgotPasswordConfirm');

        function closeForgotPasswordModal() {
            forgotPasswordModal.classList.remove('is-open');
            forgotPasswordModal.setAttribute('aria-hidden', 'true');
            forgotPasswordButton.focus();
        }

        forgotPasswordButton.addEventListener('click', () => {
            forgotPasswordModal.classList.add('is-open');
            forgotPasswordModal.setAttribute('aria-hidden', 'false');
            forgotPasswordClose.focus();
        });
        forgotPasswordClose.addEventListener('click', closeForgotPasswordModal);
        forgotPasswordConfirm.addEventListener('click', closeForgotPasswordModal);
        forgotPasswordModal.addEventListener('click', (event) => {
            if (event.target === forgotPasswordModal) closeForgotPasswordModal();
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && forgotPasswordModal.classList.contains('is-open')) {
                closeForgotPasswordModal();
            }
        });
    </script>
</body>

</html>