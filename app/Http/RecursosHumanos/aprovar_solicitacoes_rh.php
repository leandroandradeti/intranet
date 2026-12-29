<?php
if (!isset($_SESSION['user_id'])) { header('Location: intranet_login.php'); exit(); }
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Aprovacoes RH - Portfolio Edition</title></head><body><main><h1>Aprovacoes de Recursos Humanos</h1><div id="approvalRejectModal" hidden><label for="approvalRejectReason">Motivo</label><textarea id="approvalRejectReason"></textarea></div></main><script>function processarAcao(){}</script></body></html>
