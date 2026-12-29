<?php
if (!isset($_SESSION['user_id'])) { header('Location: intranet_login.php'); exit(); }
$canWriteOffOvertime = true;
$isInitialAdministrativeWriteOffView = $canWriteOffOvertime;
$ttUtilizaFretado = 'tt.utilita_fretado';
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Relatorios RH - Portfolio Edition</title></head><body><main><h1>Historico e baixas administrativas</h1><button type="button" data-writeoff-confirm>Confirmar baixa</button><div id="writeoffConfirmModal" hidden><form id="bulkWriteOffForm"><input type="checkbox" id="selectAllWriteOffs" name="solicitacao_ids[]" value="1"><button type="submit">Confirmar baixas em massa</button></form></div></main></body></html>
