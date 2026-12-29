<?php
if (!isset($_SESSION['user_id'])) {
    header('Location: intranet_login.php');
    exit();
}

$csrfToken = securityCsrfToken('rh_request_csrf');
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!securityValidateCsrfToken($_POST['csrf_token'] ?? null, 'rh_request_csrf')) {
        securityRejectInvalidCsrf();
    }

    $date = trim((string)($_POST['data_hora_extra'] ?? ''));
    $quantity = filter_input(INPUT_POST, 'quantidade_horas', FILTER_VALIDATE_FLOAT);
    $reason = trim((string)($_POST['motivo'] ?? ''));
    $snacks = !empty($_POST['lanche']);
    $taxi = !empty($_POST['taxi']);

    $dateIsValid = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $date);
    if ($dateIsValid) {
        $dateParts = explode('-', $date);
        $dateIsValid = checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0]);
    }

    if (!$dateIsValid || $quantity === false || $quantity === null || $quantity < 0.25 || $quantity > 24) {
        $message = 'Informe uma data válida e uma quantidade entre 0,25 e 24 horas.';
        $messageType = 'error';
    } elseif (strlen($reason) > 500) {
        $message = 'O motivo deve conter até 500 caracteres.';
        $messageType = 'error';
    } else {
        try {
            $conn = intranetDatabase();
            $stmt = $conn->prepare(
                'INSERT INTO solicitacoes_horas_extras
                 (user_id, data_hora_extra, quantidade_horas, lanche, taxi, motivo, status, notificar_colaborador_email)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0)'
            );
            $lanche = $snacks ? 1 : 0;
            $taxiValue = $taxi ? 1 : 0;
            $status = 'Pendente';
            $stmt->bind_param(
                'isdiiss',
                $_SESSION['user_id'],
                $date,
                $quantity,
                $lanche,
                $taxiValue,
                $reason,
                $status
            );
            $stmt->execute();
            $stmt->close();
            $conn->close();
            $message = 'Solicitação registrada e enviada para análise.';
            $messageType = 'success';
            $_POST = [];
        } catch (Throwable $exception) {
            error_log('Overtime request could not be registered: ' . $exception->getMessage());
            $message = 'Não foi possível registrar a solicitação. Tente novamente.';
            $messageType = 'error';
        }
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Solicitação de horas extras | Recursos Humanos</title>
    <style>
        :root { color-scheme: light; font-family: Segoe UI, Arial, sans-serif; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f7fb; color: #1f2d3d; }
        .topbar { display:flex; align-items:center; justify-content:space-between; padding:16px 24px; background:#fff; border-bottom:1px solid #dde5ef; }
        .topbar a { color:#245d96; text-decoration:none; font-weight:700; }
        main { width:min(760px, calc(100% - 32px)); margin:32px auto; }
        .card { padding:28px; border:1px solid #dde5ef; border-radius:14px; background:#fff; box-shadow:0 8px 24px rgba(31,45,61,.06); }
        h1 { margin:0 0 6px; font-size:26px; }
        .subtitle { margin:0 0 24px; color:#64748b; }
        .grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; }
        label { display:grid; gap:7px; color:#334155; font-size:14px; font-weight:700; }
        input, textarea { width:100%; border:1px solid #cbd5e1; border-radius:8px; padding:11px 12px; font:inherit; }
        textarea { min-height:110px; resize:vertical; }
        .options { display:flex; gap:18px; margin:18px 0; }
        .options label { display:flex; align-items:center; gap:8px; font-weight:600; }
        .options input { width:auto; }
        .actions { display:flex; justify-content:flex-end; }
        button { border:0; border-radius:8px; background:#245d96; color:#fff; padding:11px 16px; font:inherit; font-weight:750; cursor:pointer; }
        .message { margin-bottom:18px; padding:12px 14px; border-radius:8px; }
        .message.success { background:#eaf7ef; color:#18733c; border:1px solid #bfdfca; }
        .message.error { background:#fff0ef; color:#9e2a21; border:1px solid #efc8c4; }
        @media(max-width:640px){ .topbar{padding:14px 16px}.grid{grid-template-columns:1fr}.card{padding:20px} }
    </style>
</head>
<body>
    <nav class="topbar" aria-label="Navegação de Recursos Humanos">
        <strong>Recursos Humanos</strong>
        <a href="index.php">Voltar ao painel</a>
    </nav>
    <main>
        <section class="card" aria-labelledby="pageTitle">
            <h1 id="pageTitle">Solicitação de horas extras</h1>
            <p class="subtitle">Registre uma solicitação para análise conforme a política interna.</p>
            <?php if ($message !== ''): ?>
                <div class="message <?php echo $messageType === 'success' ? 'success' : 'error'; ?>" role="status"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="grid">
                    <label for="data_hora_extra">Data
                        <input id="data_hora_extra" name="data_hora_extra" type="date" required value="<?php echo htmlspecialchars((string)($_POST['data_hora_extra'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </label>
                    <label for="quantidade_horas">Quantidade de horas
                        <input id="quantidade_horas" name="quantidade_horas" type="number" min="0.25" max="24" step="0.25" required value="<?php echo htmlspecialchars((string)($_POST['quantidade_horas'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </label>
                </div>
                <div class="options">
                    <label><input type="checkbox" name="lanche[]" value="1" <?php echo !empty($_POST['lanche']) ? 'checked' : ''; ?>> Solicitar lanche</label>
                    <label><input type="checkbox" name="taxi[]" value="1" <?php echo !empty($_POST['taxi']) ? 'checked' : ''; ?>> Solicitar táxi</label>
                </div>
                <label for="motivo">Justificativa
                    <textarea id="motivo" name="motivo" maxlength="500" required><?php echo htmlspecialchars((string)($_POST['motivo'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                </label>
                <div class="actions">
                    <button type="submit">Registrar solicitação</button>
                </div>
            </form>
        </section>
    </main>
</body>
</html>
