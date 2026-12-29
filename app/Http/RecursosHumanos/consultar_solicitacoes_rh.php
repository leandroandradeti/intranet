<?php
if (!isset($_SESSION['user_id'])) { header('Location: intranet_login.php'); exit(); }
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Consultas RH - Portfolio Edition</title></head><body><main><h1>Consultas de Recursos Humanos</h1><button type="button" id="deleteConfirmModal" onclick="openDeleteConfirm()">Excluir demonstracao</button></main><script>function openDeleteConfirm(){}</script></body></html>
