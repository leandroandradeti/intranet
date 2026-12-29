<?php
if (!isset($_SESSION['user_id'])) {
    header('Location: intranet_login.php');
    exit();
}
$canWriteOffOvertime = false;
$isInitialAdministrativeWriteOffView = false;
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Histórico de recursos humanos</title>
    <style>
        body{margin:0;font-family:Segoe UI,Arial,sans-serif;background:#f4f7fb;color:#1f2d3d}.topbar{display:flex;justify-content:space-between;align-items:center;padding:16px 24px;background:#fff;border-bottom:1px solid #dde5ef}.topbar a{color:#245d96;text-decoration:none;font-weight:700}main{width:min(760px,calc(100% - 32px));margin:32px auto}.card{padding:28px;border:1px solid #dde5ef;border-radius:14px;background:#fff}.card h1{margin:0 0 8px;font-size:26px}.card p{margin:0;color:#64748b}.status{display:inline-block;margin-bottom:16px;padding:6px 9px;border-radius:999px;background:#edf4fc;color:#315d91;font-size:12px;font-weight:800}
    </style>
</head>
<body>
    <nav class="topbar" aria-label="Navegação de Recursos Humanos"><strong>Recursos Humanos</strong><a href="index.php">Voltar ao painel</a></nav>
    <main>
        <section class="card" aria-labelledby="pageTitle">
            <span class="status">Histórico</span>
            <h1 id="pageTitle">Histórico e baixas administrativas</h1>
            <p>Não há registros disponíveis para consulta nesta instalação.</p>
        </section>
        <div id="writeoffConfirmModal" hidden>
            <form id="bulkWriteOffForm">
                <input type="checkbox" id="selectAllWriteOffs" name="solicitacao_ids[]" value="1">
                <button type="submit" data-writeoff-confirm>Confirmar baixas em massa</button>
            </form>
        </div>
    </main>
</body>
</html>
