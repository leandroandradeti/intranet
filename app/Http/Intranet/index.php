<?php
// Verificar timeout de sessão
require_once(APP_ROOT . "/app/Http/Shared/check_session_timeout.php");
require_once(APP_ROOT . "/includes/SystemAccess.php");
require_once(APP_ROOT . "/includes/Dashboard.php");

// Verificar se o usuário está autenticado
if (!isset($_SESSION["user_id"])) {
    header("Location: intranet_login.php");
    exit();
}

$isAdmin = isset($_SESSION['nivel']) && (int)$_SESSION['nivel'] === 5;
$conn = intranetDatabase();
$sistemas = [];
$systemAccessReady = false;
$systemAccessMap = null;
$systemFavoriteIds = [];
$systemFavoritesReady = false;
$sistemaEmEdicao = null;
$mensagemSistema = '';
$comunicadoEmEdicao = null;
$mensagemComunicado = '';
$comunicados = [];
$dashboardDataError = false;
$dashboardAnnouncementsReady = false;
$dashboardManualStatusReady = false;
$announcementUploadLimits = dashboardAnnouncementUploadLimits();
$employeeValidationPendingCount = null;
$showEmployeeValidationNotice = false;
$showDashboardSystemStatus = $isAdmin;

if (!isset($_SESSION['dashboard_csrf_token']) || !is_string($_SESSION['dashboard_csrf_token'])) {
    $_SESSION['dashboard_csrf_token'] = bin2hex(random_bytes(32));
}
$dashboardCsrfToken = $_SESSION['dashboard_csrf_token'];

if (!$conn->connect_error) {
    $conn->set_charset('utf8mb4');
    $dashboardUser = null;
    $dashboardUserStmt = $conn->prepare('SELECT u.nivel, u.setor, d.codigo AS departamento_codigo, d.nome AS departamento_nome
        FROM usuarios u
        LEFT JOIN departamentos d ON d.id = u.departamento_id
        WHERE u.id = ? AND u.ativo = 1
        LIMIT 1');
    if (!$dashboardUserStmt) {
        error_log('Dashboard employee validation notice could not prepare user lookup: ' . $conn->error);
    } else {
        $dashboardUserId = (int)$_SESSION['user_id'];
        $dashboardUserStmt->bind_param('i', $dashboardUserId);
        if ($dashboardUserStmt->execute()) {
            $dashboardUser = $dashboardUserStmt->get_result()->fetch_assoc() ?: null;
        } else {
            error_log('Dashboard employee validation notice user lookup failed: ' . $dashboardUserStmt->error);
        }
        $dashboardUserStmt->close();
    }

    $isItUser = isDashboardItUser($dashboardUser ?? []);
    $showDashboardSystemStatus = $isAdmin || canViewDashboardSystemStatus($dashboardUser ?? []);
    $showEmployeeValidationNotice = $isAdmin || $isItUser;
    if ($showEmployeeValidationNotice) {
        $validationTable = $conn->query("SHOW TABLES LIKE 'usuarios_validacao_pendencias'");
        if (!$validationTable) {
            error_log('Dashboard employee validation notice could not inspect queue table: ' . $conn->error);
        } elseif ($validationTable->num_rows > 0) {
            $pendingCountResult = $conn->query("SELECT COUNT(*) AS total
                FROM usuarios_validacao_pendencias
                WHERE status_validacao IN ('PENDENTE', 'REVISAR')");
            if ($pendingCountResult) {
                $employeeValidationPendingCount = (int)($pendingCountResult->fetch_assoc()['total'] ?? 0);
                $pendingCountResult->free();
            } else {
                error_log('Dashboard employee validation notice count failed: ' . $conn->error);
            }
        }
        if ($validationTable) {
            $validationTable->free();
        }
    }

    $systemAccessReady = ensureSystemAccessSchema($conn);
    if ($systemAccessReady) {
        $systemAccessMap = loadUserSystemAccessMap($conn, (int)$_SESSION['user_id']);
        $loadedFavorites = loadUserSystemFavorites($conn, (int)$_SESSION['user_id']);
        $systemFavoritesReady = $loadedFavorites !== null;
        $systemFavoriteIds = $loadedFavorites ?? [];
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao_favorito_sistema'])) {
        header('Content-Type: application/json; charset=utf-8');
        $csrfSubmitted = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($dashboardCsrfToken, $csrfSubmitted)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sessão de segurança inválida. Atualize a página e tente novamente.']);
            $conn->close();
            exit();
        }
        if (!$systemAccessReady) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'O armazenamento dos favoritos não está disponível.']);
            $conn->close();
            exit();
        }

        $favoriteAction = (string)$_POST['acao_favorito_sistema'];
        $userId = (int)$_SESSION['user_id'];
        $favoriteSaved = false;
        if ($favoriteAction === 'toggle') {
            $systemId = (int)($_POST['system_id'] ?? 0);
            $isFavorite = (string)($_POST['favorite'] ?? '') === '1';
            $favoriteSaved = $systemId > 0 && setUserSystemFavorite($conn, $userId, $systemId, $isFavorite);
        } elseif ($favoriteAction === 'migrate') {
            $legacyIds = $_POST['system_ids'] ?? [];
            $favoriteSaved = is_array($legacyIds) && saveUserSystemFavorites($conn, $userId, $legacyIds);
        }

        if (!$favoriteSaved) {
            http_response_code(400);
        }
        echo json_encode([
            'success' => $favoriteSaved,
            'favorite_ids' => $favoriteSaved ? loadUserSystemFavorites($conn, $userId) : null,
            'message' => $favoriteSaved ? '' : 'Não foi possível salvar seus favoritos.',
        ]);
        $conn->close();
        exit();
    }
    $dashboardManualStatusReady = ensureDashboardManualStatusSchema($conn);
    if (!$dashboardManualStatusReady) {
        error_log('Dashboard manual status schema could not be initialized: ' . $conn->error);
        $dashboardDataError = true;
    }
    $dashboardAnnouncementsReady = ensureDashboardAnnouncementsSchema($conn);
    if (!$dashboardAnnouncementsReady) {
        error_log('Dashboard announcements schema could not be initialized: ' . $conn->error);
        $dashboardDataError = true;
    }

    if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao_sistema'])) {
        $csrfSubmitted = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($dashboardCsrfToken, $csrfSubmitted)) {
            $mensagemSistema = 'Sessão de segurança inválida. Atualize a página e tente novamente.';
        } else {
        $acao = $_POST['acao_sistema'] ?? '';
        $id = (int)($_POST['id'] ?? 0);
        $nome = trim($_POST['nome'] ?? '');
        $descricao = trim($_POST['descricao'] ?? '');
        $url = trim($_POST['url'] ?? '');
        $icone = trim($_POST['icone'] ?? '🔗');
        $statusManual = trim((string)($_POST['status_manual'] ?? ''));
        $statusObservacao = trim((string)($_POST['status_observacao'] ?? ''));

        if ($acao === 'excluir' && $id > 0) {
            $stmt = $conn->prepare('DELETE FROM sistemas_dashboard WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            header('Location: index.php?sistemas=excluido');
            exit();
        }

        $urlValida = $url !== ''
            && !preg_match('/^\s*(javascript|data|vbscript):/i', $url)
            && preg_match('/^(https?:\/\/|\/|[A-Za-z0-9])/', $url);
        $statusManualValido = in_array($statusManual, ['', 'operacional', 'instavel', 'indisponivel'], true);
        $statusObservacaoValida = strlen($statusObservacao) <= 255;
        if (($acao === 'criar' || $acao === 'editar') && $nome !== '' && $descricao !== '' && $urlValida
            && $statusManualValido && $statusObservacaoValida
            && ($dashboardManualStatusReady || ($statusManual === '' && $statusObservacao === ''))
        ) {
            if ($acao === 'criar' && !$systemAccessReady) {
                $mensagemSistema = 'Não foi possível preparar as permissões para disponibilizar o novo sistema.';
            } else {
                $statusObservacao = $statusManual === '' || $statusObservacao === '' ? null : $statusObservacao;
                $statusManual = $statusManual === '' ? null : $statusManual;
                if ($acao === 'editar' && $id > 0) {
                    if ($dashboardManualStatusReady) {
                        $stmt = $conn->prepare('UPDATE sistemas_dashboard SET nome = ?, descricao = ?, url = ?, icone = ?, status_manual = ?, status_observacao = ? WHERE id = ?');
                        $stmt->bind_param('ssssssi', $nome, $descricao, $url, $icone, $statusManual, $statusObservacao, $id);
                    } else {
                        $stmt = $conn->prepare('UPDATE sistemas_dashboard SET nome = ?, descricao = ?, url = ?, icone = ? WHERE id = ?');
                        $stmt->bind_param('ssssi', $nome, $descricao, $url, $icone, $id);
                    }
                } else {
                    if ($dashboardManualStatusReady) {
                        $stmt = $conn->prepare('INSERT INTO sistemas_dashboard (nome, descricao, url, icone, status_manual, status_observacao) VALUES (?, ?, ?, ?, ?, ?)');
                        $stmt->bind_param('ssssss', $nome, $descricao, $url, $icone, $statusManual, $statusObservacao);
                    } else {
                        $stmt = $conn->prepare('INSERT INTO sistemas_dashboard (nome, descricao, url, icone) VALUES (?, ?, ?, ?)');
                        $stmt->bind_param('ssss', $nome, $descricao, $url, $icone);
                    }
                }

                $creatingSystem = $acao === 'criar';
                $saveSucceeded = !$creatingSystem || $conn->begin_transaction();
                if ($saveSucceeded && $stmt && $stmt->execute()) {
                    if ($creatingSystem) {
                        $newSystemId = (int)$conn->insert_id;
                        $newSystemKey = 'system_' . $newSystemId;
                        $keyStmt = $conn->prepare('UPDATE sistemas_dashboard SET access_key = ? WHERE id = ?');
                        if ($keyStmt) {
                            $keyStmt->bind_param('si', $newSystemKey, $newSystemId);
                            $saveSucceeded = $keyStmt->execute();
                        } else {
                            $saveSucceeded = false;
                            error_log('Dashboard new system access key could not be prepared: ' . $conn->error);
                        }
                        if ($keyStmt) {
                            $keyStmt->close();
                        }
                    }
                } else {
                    $saveSucceeded = false;
                    error_log('Dashboard system save failed: ' . ($stmt ? $stmt->error : $conn->error));
                }
                if ($stmt) {
                    $stmt->close();
                }
                if ($creatingSystem) {
                    $saveSucceeded = $saveSucceeded && $conn->commit();
                    if (!$saveSucceeded) {
                        $conn->rollback();
                    }
                }
                if ($saveSucceeded) {
                    header('Location: index.php?sistemas=salvo');
                    exit();
                }
                $mensagemSistema = 'Não foi possível salvar o sistema.';
            }
        } else {
            $mensagemSistema = !$dashboardManualStatusReady && ($statusManual !== '' || $statusObservacao !== '')
                ? 'O armazenamento do status manual não está disponível.'
                : 'Preencha os campos, a observação deve ter até 255 caracteres e a URL deve ser válida.';
        }
        }
    }

    if ($isAdmin && $dashboardAnnouncementsReady && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao_comunicado'])) {
        $csrfSubmitted = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($dashboardCsrfToken, $csrfSubmitted)) {
            $mensagemComunicado = 'Sessão de segurança inválida. Atualize a página e tente novamente.';
        } else {
            $acaoComunicado = (string)$_POST['acao_comunicado'];
            $idComunicado = (int)($_POST['id_comunicado'] ?? 0);

            if ($acaoComunicado === 'excluir' && $idComunicado > 0) {
                $attachmentStmt = $conn->prepare('SELECT anexos_json FROM dashboard_comunicados WHERE id = ? LIMIT 1');
                $attachmentsToDelete = [];
                if ($attachmentStmt) {
                    $attachmentStmt->bind_param('i', $idComunicado);
                    if ($attachmentStmt->execute()) {
                        $attachmentStmt->bind_result($attachmentsJsonToDelete);
                        if ($attachmentStmt->fetch()) {
                            $attachmentsToDelete = decodeDashboardAnnouncementAttachments($attachmentsJsonToDelete);
                        }
                    }
                    $attachmentStmt->close();
                }
                $stmt = $conn->prepare('DELETE FROM dashboard_comunicados WHERE id = ?');
                if ($stmt) {
                    $stmt->bind_param('i', $idComunicado);
                    if ($stmt->execute()) {
                        $stmt->close();
                        $attachmentDirectory = APP_ROOT . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'dashboard_comunicados';
                        foreach ($attachmentsToDelete as $attachment) {
                            $attachmentPath = $attachmentDirectory . DIRECTORY_SEPARATOR . $attachment['stored_name'];
                            if (is_file($attachmentPath) && !unlink($attachmentPath)) {
                                error_log('Could not remove deleted dashboard announcement attachment: ' . $attachmentPath);
                            }
                        }
                        header('Location: index.php?comunicado=excluido');
                        exit();
                    }
                    error_log('Dashboard announcement delete failed: ' . $stmt->error);
                    $stmt->close();
                } else {
                    error_log('Dashboard announcement delete could not be prepared: ' . $conn->error);
                }
                $mensagemComunicado = 'Não foi possível excluir o comunicado.';
            } elseif ($acaoComunicado === 'salvar') {
                $tituloComunicado = trim((string)($_POST['titulo_comunicado'] ?? ''));
                $conteudoComunicado = trim((string)($_POST['conteudo_comunicado'] ?? ''));
                $tipoComunicado = (string)($_POST['tipo_comunicado'] ?? 'comunicado');
                $destaqueComunicado = isset($_POST['destaque_comunicado']) ? 1 : 0;
                $tiposComunicadoValidos = ['noticia', 'comunicado', 'urgente'];
                $uploadFiles = [];
                if (isset($_FILES['anexos_comunicado']) && is_array($_FILES['anexos_comunicado']['name'] ?? null)) {
                    foreach ($_FILES['anexos_comunicado']['name'] as $index => $uploadedName) {
                        $uploadFiles[] = [
                            'name' => $uploadedName,
                            'type' => $_FILES['anexos_comunicado']['type'][$index] ?? '',
                            'tmp_name' => $_FILES['anexos_comunicado']['tmp_name'][$index] ?? '',
                            'error' => $_FILES['anexos_comunicado']['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                            'size' => $_FILES['anexos_comunicado']['size'][$index] ?? 0,
                        ];
                    }
                } elseif (isset($_FILES['anexos_comunicado']) && is_array($_FILES['anexos_comunicado'])) {
                    $uploadFiles[] = $_FILES['anexos_comunicado'];
                }
                $uploadFiles = array_values(array_filter(
                    $uploadFiles,
                    static fn(array $file): bool => (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
                ));
                $attachmentsToRemove = $_POST['remover_anexos'] ?? [];
                if (!is_array($attachmentsToRemove)) {
                    $attachmentsToRemove = [];
                }

                if ($tituloComunicado === '' || strlen($tituloComunicado) > 150
                    || $conteudoComunicado === '' || strlen($conteudoComunicado) > 10000
                    || !in_array($tipoComunicado, $tiposComunicadoValidos, true)
                ) {
                    $mensagemComunicado = 'Informe título, conteúdo e uma categoria válida.';
                } else {
                    $existingAttachments = [];
                    if ($idComunicado > 0) {
                        $existingAttachmentStmt = $conn->prepare('SELECT anexos_json FROM dashboard_comunicados WHERE id = ? LIMIT 1');
                        if ($existingAttachmentStmt) {
                            $existingAttachmentStmt->bind_param('i', $idComunicado);
                            if ($existingAttachmentStmt->execute()) {
                                $existingAttachmentStmt->bind_result($existingAttachmentsJson);
                                if ($existingAttachmentStmt->fetch()) {
                                    $existingAttachments = decodeDashboardAnnouncementAttachments($existingAttachmentsJson);
                                } else {
                                    $mensagemComunicado = 'O comunicado selecionado não foi encontrado.';
                                }
                            } else {
                                error_log('Dashboard announcement attachment lookup failed: ' . $existingAttachmentStmt->error);
                                $mensagemComunicado = 'Não foi possível carregar os anexos atuais.';
                            }
                            $existingAttachmentStmt->close();
                        } else {
                            error_log('Dashboard announcement attachment lookup could not be prepared: ' . $conn->error);
                            $mensagemComunicado = 'Não foi possível carregar os anexos atuais.';
                        }
                    }

                    $removeNames = array_values(array_filter($attachmentsToRemove, 'is_string'));
                    $retainedAttachments = array_values(array_filter(
                        $existingAttachments,
                        static fn(array $attachment): bool => !in_array($attachment['stored_name'], $removeNames, true)
                    ));
                    $removedAttachments = array_values(array_filter(
                        $existingAttachments,
                        static fn(array $attachment): bool => in_array($attachment['stored_name'], $removeNames, true)
                    ));
                    $newAttachments = [];
                    $attachmentDirectory = APP_ROOT . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'dashboard_comunicados';

                    if ($mensagemComunicado === '' && count($uploadFiles) > $announcementUploadLimits['max_files']) {
                        $mensagemComunicado = 'É permitido selecionar até 5 anexos por comunicado.';
                    } elseif ($mensagemComunicado === '' && count($retainedAttachments) + count($uploadFiles) > 5) {
                        $mensagemComunicado = 'Remova anexos existentes para manter no máximo 5 arquivos por comunicado.';
                    } elseif ($mensagemComunicado === '' && array_sum(array_map(
                        static fn(array $file): int => (int)($file['size'] ?? 0),
                        $uploadFiles
                    )) > $announcementUploadLimits['max_total_size']) {
                        $mensagemComunicado = 'O total dos anexos excede o limite de envio do servidor (' . number_format($announcementUploadLimits['max_total_size'] / 1048576, 2, ',', '.') . ' MB).';
                    }

                    if ($mensagemComunicado === '') {
                        foreach ($uploadFiles as $uploadFile) {
                            $uploadError = '';
                            $storedAttachment = storeDashboardAnnouncementAttachment($uploadFile, $attachmentDirectory, $uploadError);
                            if ($storedAttachment === null) {
                                $mensagemComunicado = $uploadError;
                                break;
                            }
                            $newAttachments[] = $storedAttachment;
                        }
                    }

                    if ($mensagemComunicado !== '') {
                        foreach ($newAttachments as $attachment) {
                            $newPath = $attachmentDirectory . DIRECTORY_SEPARATOR . $attachment['stored_name'];
                            if (is_file($newPath) && !unlink($newPath)) {
                                error_log('Could not clean up invalid dashboard announcement upload: ' . $newPath);
                            }
                        }
                    } else {
                        $allAttachments = array_merge($retainedAttachments, $newAttachments);
                        $attachmentsJson = json_encode($allAttachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        $stmt = $idComunicado > 0
                            ? $conn->prepare('UPDATE dashboard_comunicados SET titulo = ?, conteudo = ?, tipo = ?, destaque = ?, anexos_json = ? WHERE id = ?')
                            : $conn->prepare('INSERT INTO dashboard_comunicados (titulo, conteudo, tipo, destaque, criado_por, anexos_json) VALUES (?, ?, ?, ?, ?, ?)');
                    if ($stmt) {
                        if ($idComunicado > 0) {
                            $stmt->bind_param('sssisi', $tituloComunicado, $conteudoComunicado, $tipoComunicado, $destaqueComunicado, $attachmentsJson, $idComunicado);
                        } else {
                            $usuarioCriador = (int)$_SESSION['user_id'];
                            $stmt->bind_param('sssiis', $tituloComunicado, $conteudoComunicado, $tipoComunicado, $destaqueComunicado, $usuarioCriador, $attachmentsJson);
                        }
                        if ($stmt->execute()) {
                            $stmt->close();
                            foreach ($removedAttachments as $attachment) {
                                $removedPath = $attachmentDirectory . DIRECTORY_SEPARATOR . $attachment['stored_name'];
                                if (is_file($removedPath) && !unlink($removedPath)) {
                                    error_log('Could not remove detached dashboard announcement file: ' . $removedPath);
                                }
                            }
                            header('Location: index.php?comunicado=salvo');
                            exit();
                        }
                        error_log('Dashboard announcement insert failed: ' . $stmt->error);
                        $stmt->close();
                    } else {
                        error_log('Dashboard announcement insert could not be prepared: ' . $conn->error);
                    }
                        foreach ($newAttachments as $attachment) {
                            $newPath = $attachmentDirectory . DIRECTORY_SEPARATOR . $attachment['stored_name'];
                            if (is_file($newPath) && !unlink($newPath)) {
                                error_log('Could not clean up unsaved dashboard announcement attachment: ' . $newPath);
                            }
                        }
                        $mensagemComunicado = 'Não foi possível salvar o comunicado.';
                    }
                }
            } else {
                $mensagemComunicado = 'Ação de comunicado inválida.';
            }
        }
    }

    if ($isAdmin && isset($_GET['editar_sistema'])) {
        $idEdicao = (int)$_GET['editar_sistema'];
        $camposEdicaoStatus = $dashboardManualStatusReady ? ', status_manual, status_observacao' : '';
        $stmt = $conn->prepare('SELECT id, nome, descricao, url, icone' . $camposEdicaoStatus . ' FROM sistemas_dashboard WHERE id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $idEdicao);
            $stmt->execute();
            if ($dashboardManualStatusReady) {
                $stmt->bind_result($sistemaId, $sistemaNome, $sistemaDescricao, $sistemaUrl, $sistemaIcone, $sistemaStatusManual, $sistemaStatusObservacao);
            } else {
                $stmt->bind_result($sistemaId, $sistemaNome, $sistemaDescricao, $sistemaUrl, $sistemaIcone);
                $sistemaStatusManual = null;
                $sistemaStatusObservacao = null;
            }
            if ($stmt->fetch()) {
                $sistemaEmEdicao = [
                    'id' => $sistemaId,
                    'nome' => $sistemaNome,
                    'descricao' => $sistemaDescricao,
                    'url' => $sistemaUrl,
                    'icone' => $sistemaIcone,
                    'status_manual' => $sistemaStatusManual,
                    'status_observacao' => $sistemaStatusObservacao,
                ];
            }
            $stmt->close();
        }
    }

    if ($isAdmin && $dashboardAnnouncementsReady && isset($_GET['editar_comunicado'])) {
        $idEdicaoComunicado = (int)$_GET['editar_comunicado'];
        $stmt = $conn->prepare('SELECT id, titulo, conteudo, tipo, destaque, anexos_json FROM dashboard_comunicados WHERE id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $idEdicaoComunicado);
            $stmt->execute();
            $stmt->bind_result($comunicadoId, $comunicadoTitulo, $comunicadoConteudo, $comunicadoTipo, $comunicadoDestaque, $comunicadoAnexosJson);
            if ($stmt->fetch()) {
                $comunicadoEmEdicao = [
                    'id' => $comunicadoId,
                    'titulo' => $comunicadoTitulo,
                    'conteudo' => $comunicadoConteudo,
                    'tipo' => $comunicadoTipo,
                    'destaque' => $comunicadoDestaque,
                    'anexos' => decodeDashboardAnnouncementAttachments($comunicadoAnexosJson),
                ];
            }
            $stmt->close();
        }
    }

    $camposStatusSistema = $dashboardManualStatusReady ? ', status_manual, status_observacao' : '';
    $camposAcessoSistema = $systemAccessReady ? ', access_key' : '';
    $resultadoSistemas = ($systemAccessReady || $isAdmin)
        ? $conn->query('SELECT id, nome, descricao, url, icone' . $camposAcessoSistema . ', atualizado_em' . $camposStatusSistema . ' FROM sistemas_dashboard ORDER BY nome')
        : false;
    if ($resultadoSistemas) {
        while ($sistema = $resultadoSistemas->fetch_assoc()) {
            $systemKey = (string)($sistema['access_key'] ?? '');
            if ($isAdmin || ($systemAccessMap !== null && userCanAccessSystem($systemAccessMap, $systemKey))) {
                $sistema['status_manual'] = $sistema['status_manual'] ?? null;
                $sistema['status_observacao'] = $sistema['status_observacao'] ?? null;
                $sistemas[] = $sistema;
            }
        }
        $resultadoSistemas->free();
    } elseif ($systemAccessReady || $isAdmin) {
        error_log('Dashboard systems could not be loaded: ' . $conn->error);
        $dashboardDataError = true;
    }

    if ($dashboardAnnouncementsReady) {
        $resultadoComunicados = $conn->query('SELECT id, titulo, conteudo, anexos_json, tipo, destaque, criado_em, atualizado_em FROM dashboard_comunicados WHERE ativo = 1 ORDER BY CASE WHEN tipo = "urgente" THEN 0 ELSE 1 END, destaque DESC, atualizado_em DESC');
        if ($resultadoComunicados) {
            while ($comunicado = $resultadoComunicados->fetch_assoc()) {
                $comunicado['anexos'] = decodeDashboardAnnouncementAttachments($comunicado['anexos_json'] ?? null);
                $comunicados[] = $comunicado;
            }
            $resultadoComunicados->free();
        } else {
            error_log('Dashboard announcements could not be loaded: ' . $conn->error);
            $dashboardDataError = true;
        }
    }

    $conn->close();
} else {
    error_log('Dashboard database connection failed: ' . $conn->connect_error);
    $dashboardDataError = true;
}

// Logout
if (isset($_GET["logout"])) {
    session_destroy();
    header("Location: intranet_login.php");
    exit();
}

$statusSistemas = $showDashboardSystemStatus ? getDashboardServiceStatuses($sistemas) : [];
$sampleIndicatorDefinitions = [
    'admin' => ['value' => 24, 'detail' => 'Usuários fictícios'],
    'chamados_ti' => ['value' => 6, 'detail' => 'Abertos · 2 prioritários'],
    'dashboard' => ['value' => 3, 'detail' => 'Comunicados · 2 em destaque'],
    'conferencia_expedicao' => ['value' => 12, 'detail' => 'Processos · 3 aguardando'],
    'gestao_ehs' => ['value' => null, 'detail' => 'Inspeções pendentes', 'source' => 'safety'],
    'impressao_monitor' => ['value' => 10, 'detail' => 'Impressoras · 2 alertas'],
    'ppc_monitor' => ['value' => null, 'detail' => 'NG · inclui críticos', 'source' => 'ppc'],
    'inv_programacao' => ['value' => 18, 'detail' => 'Faróis · 4 em alerta'],
    'solicitacao_rh' => ['value' => null, 'detail' => 'Solicitações em aprovação', 'source' => 'rh'],
    'welcome_board' => ['value' => 5, 'detail' => 'Comunicados · 2 nesta semana'],
];

// Função para obter ícone de nível
function getNivelIcon($nivel) {
    switch ($nivel) {
        case 3:
            return "👨‍💼";
        case 2:
            return "👤";
        case 1:
        default:
            return "👤";
    }
}

// Função para obter nome do nível
function getNivelNome($nivel) {
    switch ($nivel) {
        case 3:
            return "Administrador";
        case 2:
            return "RH/Supervisor";
        case 1:
        default:
            return "Usuário";
    }
}

$healthLabels = [
    'operacional' => 'Operacional',
    'instavel' => 'Instável',
    'indisponivel' => 'Indisponível',
    'nao_configurado' => 'Sem verificação',
];
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Painel de Controle - Intranet</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --dashboard-card-radius: 14px;
            --dashboard-card-gap: 12px;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            color: #172b4d;
            background: #f5f7fa;
            min-height: 100vh;
        }

        .navbar {
            position: sticky;
            top: 0;
            z-index: 1000;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 22px;
            min-height: 48px;
            padding: 4px max(20px, calc((100vw - 1280px) / 2));
            border-bottom: 1px solid rgba(255, 255, 255, .2);
            background: #0754a6;
            color: #fff;
            box-shadow: 0 5px 20px rgba(7, 42, 82, .2);
            backdrop-filter: blur(14px);
        }

        .navbar-brand {
            display: flex;
            flex: 0 0 auto;
            align-items: center;
        }

        .navbar-brand img {
            height: 36px !important;
            width: auto;
        }

        .navbar-menu {
            display: flex;
            flex: 0 0 auto;
            align-items: center;
            gap: 12px;
        }

        .user-info {
            display: flex;
            align-items: center;
            gap: 10px;
            border: 1px solid rgba(255, 255, 255, .38);
            background: rgba(255, 255, 255, .12);
            padding: 6px 10px;
            border-radius: 10px;
            color: #fff;
            cursor: pointer;
        }
        .user-info:hover, .user-info:focus-visible { border-color: rgba(255, 255, 255, .7); background: rgba(255, 255, 255, .22); outline: none; }

        .user-info span {
            font-size: 14px;
        }

        /* User menu dropdown */
        .user-menu { position: relative; }
        .user-dropdown {
            display: none;
            position: absolute;
            right: 0;
            top: calc(100% + 8px);
            background: white;
            border: 1px solid #e0e0e0;
            border-radius: 6px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.12);
            min-width: 180px;
            z-index: 2000;
            overflow: hidden;
        }
        .user-dropdown.active { display: block; }
        .user-dropdown a {
            display: block;
            padding: 10px 12px;
            color: #333;
            text-decoration: none;
            font-size: 14px;
        }
        .user-dropdown a:hover { background: #f5f5f5; }
        .user-dropdown .separator { height: 1px; background: #eee; margin: 6px 0; }
        .user-dropdown a.icon, .user-dropdown button.icon { display:flex; align-items:center; gap:8px; }
        .user-dropdown button.icon { width:100%; border:0; background:transparent; text-align:left; font:inherit; cursor:pointer; }
        .user-dropdown button.icon:hover { background:#f5f5f5; }
        .btn-logout { display: none; }

        .sample-dialog { width:min(440px, calc(100vw - 32px)); max-width:none; margin:auto; padding:0; border:1px solid #e2e8f0; border-radius:16px; color:#172b4d; box-shadow:0 24px 70px rgba(15, 35, 65, .25); }
        .sample-dialog::backdrop { background:rgba(13, 30, 52, .55); backdrop-filter:blur(3px); }
        .sample-dialog-header { display:flex; align-items:flex-start; justify-content:space-between; gap:16px; padding:20px 22px 12px; }
        .sample-dialog-title { display:flex; align-items:center; gap:9px; margin:0; color:#173b68; font-size:18px; }
        .sample-dialog-badge { padding:3px 7px; border-radius:999px; background:#edf4fc; color:#315d91; font-size:10px; font-weight:800; letter-spacing:.04em; }
        .sample-dialog-close { width:32px; height:32px; border:0; border-radius:8px; background:transparent; color:#69788b; font-size:20px; cursor:pointer; }
        .sample-dialog-close:hover { background:#f2f5f8; }
        .sample-dialog-body { padding:0 22px 20px; color:#526174; font-size:14px; line-height:1.6; }
        .sample-dialog-note { margin-top:12px; padding:11px 12px; border:1px solid #dce8f5; border-radius:10px; background:#f6f9fd; color:#526174; font-size:12px; }
        .sample-dialog-actions { display:flex; justify-content:flex-end; margin-top:16px; }
        .sample-dialog-confirm { min-height:38px; padding:8px 15px; border:0; border-radius:8px; background:#0754a6; color:#fff; font:inherit; font-size:13px; font-weight:650; cursor:pointer; }
        .sample-dialog-confirm:hover { background:#06458a; }

        .btn-logout {
            background-color: rgba(255, 255, 255, 0.2);
            color: white;
            border: 1px solid white;
            padding: 8px 16px;
            border-radius: 5px;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-block;
        }

        .btn-logout:hover {
            background-color: rgba(255, 255, 255, 0.3);
        }

        .container {
            max-width: 1320px;
            margin: 22px auto 40px;
            padding: 0 24px;
        }
        .container section[id], .dashboard-heading[id] { scroll-margin-top: 72px; }

        .dashboard-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            margin-bottom: 18px;
        }

        .dashboard-heading h1 { color: #172b4d; font-size: clamp(25px, 3vw, 32px); letter-spacing: -.03em; margin-bottom: 4px; }
        .dashboard-heading p { color: #687386; }
        .dashboard-hybrid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(290px, 350px); align-items: start; gap: 20px; }
        .dashboard-hybrid > #sistemas { min-width: 0; }
        .dashboard-sidebar { min-width: 0; min-height: 0; aspect-ratio: 1; }
        .dashboard-sidebar #noticias { display: flex; height: 100%; flex-direction: column; margin-bottom: 0; overflow: hidden; padding: 16px; }
        .dashboard-sidebar #noticias .section-heading { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 10px; }
        .dashboard-sidebar #noticias .section-heading > div:first-child { min-width: 0; }
        .dashboard-sidebar #noticias .section-heading h2 { font-size: 15px; line-height: 1.35; }
        .dashboard-sidebar #noticias .announcement-heading-actions { display: flex; flex: 0 0 auto; align-items: center; justify-content: flex-end; gap: 5px; }
        .dashboard-sidebar #noticias .announcement-ticker { display: none; }
        .dashboard-sidebar #noticias .announcements-layout { grid-template-columns: minmax(0, 1fr); }
        .dashboard-sidebar #noticias .announcement-feature,
        .dashboard-sidebar #noticias .announcement-item { padding: 10px 11px; border-color: #e7edf4; border-radius: 11px; background: #fff; }
        .dashboard-sidebar #noticias .announcement-feature { border-left: 3px solid #2b73b8; background: #f8fbff; }
        .dashboard-sidebar #noticias .announcement-feature.has-attachments,
        .dashboard-sidebar #noticias .announcement-item.has-attachments { display: grid; grid-template-columns: minmax(0, 1fr) minmax(92px, 34%); align-items: center; gap: 8px 10px; }
        .dashboard-sidebar #noticias .announcement-copy { min-width: 0; }
        .dashboard-sidebar #noticias .announcement-feature h3 { margin: 5px 0 4px; font-size: 14px; }
        .dashboard-sidebar #noticias .announcement-feature p,
        .dashboard-sidebar #noticias .announcement-item p { font-size: 12px; line-height: 1.5; }
        .dashboard-sidebar #noticias .announcement-feature p,
        .dashboard-sidebar #noticias .announcement-item p { display: -webkit-box; max-height: none; overflow: hidden; -webkit-box-orient: vertical; -webkit-line-clamp: 3; }
        .dashboard-sidebar #noticias .announcement-feature.is-expanded p,
        .dashboard-sidebar #noticias .announcement-item.is-expanded p { display: block; max-height: none; overflow: visible; -webkit-line-clamp: unset; }
        .dashboard-sidebar #noticias .announcement-read-more { display: inline-flex; margin-top: 4px; padding: 0; border: 0; background: none; color: #075aaa; font: inherit; font-size: 11px; font-weight: 750; text-align: left; cursor: pointer; }
        .dashboard-sidebar #noticias .announcement-feature time,
        .dashboard-sidebar #noticias .announcement-item time { margin-top: 7px; }
        .announcement-read-more:hover, .announcement-read-more:focus-visible { color: #043f7c; text-decoration: underline; outline: none; }
        .announcement-list-content .announcement-read-more { display: none; }
        .dashboard-sidebar #noticias .announcement-attachments { gap: 8px; }
        .dashboard-sidebar #noticias .announcement-feature.has-attachments > .announcement-gallery,
        .dashboard-sidebar #noticias .announcement-item.has-attachments > .announcement-gallery,
        .dashboard-sidebar #noticias .announcement-feature.has-attachments > .announcement-attachments,
        .dashboard-sidebar #noticias .announcement-item.has-attachments > .announcement-attachments { grid-column: 2; grid-row: 1; align-self: center; }
        .dashboard-sidebar #noticias .announcement-attachment-preview { flex-basis: 84px; width: 84px; max-width: 100%; border-radius: 10px; box-shadow: none; }
        .dashboard-sidebar #noticias .announcement-attachment-preview:not(.announcement-pdf-preview):not(.announcement-file-preview) { position: relative; display: block; aspect-ratio: 1; }
        .dashboard-sidebar #noticias .announcement-attachment-preview-name { padding: 5px 6px; font-size: 9px; }
        .dashboard-sidebar #noticias .announcement-attachment-preview:not(.announcement-pdf-preview):not(.announcement-file-preview) .announcement-attachment-preview-name { position: absolute; right: 0; bottom: 0; left: 0; overflow: hidden; border-top: 1px solid rgba(220, 229, 240, .8); background: rgba(255, 255, 255, .9); text-overflow: ellipsis; white-space: nowrap; }
        .dashboard-sidebar #noticias .announcement-feature h3,
        .dashboard-sidebar #noticias .announcement-item h3 { display: -webkit-box; overflow: hidden; -webkit-box-orient: vertical; -webkit-line-clamp: 2; line-height: 1.35; }
        .dashboard-sidebar #noticias .announcement-attachment-preview img { width: 100%; height: 100%; aspect-ratio: 1; object-fit: contain; background: #eef3f8; }
        .dashboard-sidebar #noticias .announcement-gallery { position: relative; display: flex; align-items: center; justify-content: center; min-width: 0; margin: 0; padding: 0; }
        .dashboard-sidebar #noticias .announcement-gallery-button { position: absolute; z-index: 1; top: calc(50% - 14px); width: 24px; height: 28px; margin-inline: 0; font-size: 16px; }
        .dashboard-sidebar #noticias .announcement-gallery-button:first-child { left: 0; }
        .dashboard-sidebar #noticias .announcement-gallery-button:last-child { right: 0; }
        .dashboard-sidebar #noticias .announcement-attachments { flex: 0 1 84px; width: 84px; margin-top: 0; padding: 2px; }
        .announcement-feed-control { margin: 0; padding: 6px 9px; border: 1px solid #d9e4f0; border-radius: 8px; background: #fff; color: #45617f; font: inherit; font-size: 11px; font-weight: 700; white-space: nowrap; cursor: pointer; }
        .announcement-feed-control:hover, .announcement-feed-control:focus-visible { border-color: #9bb9da; background: #f4f8fd; outline: none; }
        .announcement-feed { flex: 1 1 auto; height: auto; min-height: 0; overflow-y: auto; scrollbar-width: thin; scrollbar-color: #bfd0e3 transparent; }
        .announcement-feed.is-animated { overflow: hidden; -webkit-mask-image: linear-gradient(to bottom, transparent 0, #000 28px, #000 calc(100% - 28px), transparent 100%); mask-image: linear-gradient(to bottom, transparent 0, #000 28px, #000 calc(100% - 28px), transparent 100%); }
        .announcement-feed-track { display: grid; gap: 12px; }
        .announcement-feed-cycle { display: grid; gap: 12px; }
        .announcement-feed.is-animated .announcement-feed-track { animation: announcementFeedScroll var(--announcement-feed-duration, 40s) linear infinite; }
        .announcement-feed.is-animated:hover .announcement-feed-track,
        .announcement-feed.is-animated:focus-within .announcement-feed-track,
        .announcement-feed.is-animated.is-paused .announcement-feed-track { animation-play-state: paused; }
        .announcement-feed.is-expanded { height: auto; min-height: 0; overflow: visible; -webkit-mask-image: none; mask-image: none; }
        .announcement-feed.is-expanded .announcement-feed-track { animation: none; transform: none; }
        .announcement-feed.is-expanded .announcement-feed-cycle[data-feed-copy="true"] { display: none; }
        @media (max-width: 560px) {
            .dashboard-sidebar #noticias .section-heading { align-items: flex-start; }
            .dashboard-sidebar #noticias .section-heading h2 { font-size: 14px; }
            .dashboard-sidebar #noticias .announcement-feed-control { padding: 5px 7px; font-size: 10px; }
            .dashboard-sidebar #noticias .announcement-feature.has-attachments,
            .dashboard-sidebar #noticias .announcement-item.has-attachments { grid-template-columns: minmax(0, 1fr) 96px; gap: 7px; }
            .dashboard-sidebar #noticias .announcement-attachment-preview,
            .dashboard-sidebar #noticias .announcement-attachments { flex-basis: 76px; width: 76px; }
        }
        @keyframes announcementFeedScroll { to { transform: translateY(calc(-1 * var(--announcement-feed-distance, 100%))); } }
        .announcement-open-all { flex: 0 0 auto; padding: 7px 10px; border: 0; border-radius: 8px; background: transparent; color: #075aaa; font: inherit; font-size: 12px; font-weight: 750; cursor: pointer; }
        .announcement-open-all:hover, .announcement-open-all:focus-visible { background: #edf5ff; outline: none; }
        .announcement-list-dialog { position: fixed; inset: 0; width: min(820px, calc(100vw - 32px)); height: min(850px, calc(100dvh - 32px)); max-width: none; max-height: none; margin: auto; padding: 0; overflow: hidden; border: 1px solid #dce5f0; border-radius: 18px; background: #f7f9fc; color: #172b4d; box-shadow: 0 28px 90px rgba(8, 17, 35, .38); }
        .announcement-list-dialog::backdrop { background: rgba(12, 22, 39, .64); backdrop-filter: blur(7px); }
        .announcement-list-dialog .announcement-preview-header { min-height: 60px; }
        .announcement-list-content { flex: 1 1 auto; min-height: 0; overflow: auto; padding: 20px; }
        .announcement-list-content .announcement-feed-cycle { display: grid; gap: 12px; }
        .announcement-list-content .announcements-layout { grid-template-columns: minmax(0, 1fr); }
        .announcement-list-content .announcement-attachments { scroll-snap-type: x proximity; }
        .admin-actions { display: flex; gap: 10px; flex-wrap: wrap; justify-content: flex-end; }
        .admin-toggle { background: #014DA1; color: white; border: 0; padding: 9px 13px; border-radius: 8px; cursor: pointer; font-weight: 650; }
        .admin-toggle:hover { background: #fca311; color: #14213d; }
        .admin-toggle.secondary { background: #fff; color: #14213d; border: 1px solid #d8dee8; }
        .admin-toggle.secondary:hover { background: #f2f2f7; border-color: #007aff; }
        .admin-panel { display: none; position: fixed; inset: 0; z-index: 3000; align-items: center; justify-content: center; padding: 24px; background: rgba(18, 24, 38, .42); backdrop-filter: blur(18px) saturate(130%); }
        .admin-panel.open { display: flex; }
        .admin-modal { width: min(760px, 100%); max-height: min(720px, calc(100vh - 48px)); overflow-y: auto; position: relative; background: rgba(255, 255, 255, .96); color: #1c1c1e; padding: 32px; border: 1px solid rgba(255,255,255,.8); border-radius: 24px; box-shadow: 0 28px 80px rgba(8, 17, 35, .28); animation: modalReveal .25s ease-out both; }
        .admin-modal h2 { padding-right: 42px; margin-bottom: 26px; color: #1c1c1e; font-size: 26px; font-weight: 750; letter-spacing: -.02em; }
        .modal-close { position: absolute; top: 18px; right: 18px; width: 34px; height: 34px; border: 0; border-radius: 50%; background: #f2f2f7; color: #6e6e73; font-size: 21px; line-height: 1; cursor: pointer; transition: background .2s ease, color .2s ease, transform .2s ease; }
        .modal-close:hover { background: #e5e5ea; color: #1c1c1e; transform: rotate(90deg); }
        .system-form { display: grid; grid-template-columns: 1fr 1.5fr; gap: 14px; align-items: end; }
        .system-form > div:nth-of-type(3) { grid-column: 1 / -1; }
        .system-form > button { grid-column: 1 / -1; }
        .system-form label { display: block; color: #6e6e73; font-size: 12px; font-weight: 650; margin: 0 0 7px 2px; }
        .system-form input, .system-form select { width: 100%; border: 1px solid #e5e5ea; outline: 0; border-radius: 11px; padding: 13px 14px; background: #f2f2f7; color: #1c1c1e; font: inherit; transition: border-color .2s ease, box-shadow .2s ease, background .2s ease; }
        .system-form input:focus, .system-form select:focus { border-color: #007aff; background: #fff; box-shadow: 0 0 0 4px rgba(0, 122, 255, .14); }
        .system-form button { padding: 13px 16px; border: 0; border-radius: 11px; background: #007aff; color: #fff; font-weight: 700; cursor: pointer; white-space: nowrap; transition: background .2s ease, transform .2s ease; }
        .system-form button:hover { background: #006ee6; transform: translateY(-1px); }
        .system-list { margin-top: 24px; border-top: 1px solid #e5e5ea; padding-top: 14px; }
        .system-list-title { margin-bottom: 6px; color: #1c1c1e; font-size: 15px; }
        .system-row { display: flex; align-items: center; justify-content: space-between; gap: 15px; padding: 10px 0; }
        .system-row small { color: #6e6e73; }
        .system-actions { display: flex; gap: 8px; }
        .system-actions a, .system-actions button { color: #007aff; background: transparent; border: 0; border-radius: 7px; padding: 6px 8px; text-decoration: none; cursor: pointer; font: inherit; font-size: 13px; font-weight: 650; }
        .system-actions a:hover { background: #f2f2f7; }
        .system-actions button { color: #ff3b30; }
        .system-actions button:hover { background: #fff1f0; }
        .modal-error { color: #ff3b30; margin: 8px 0 14px; }
        .modal-cancel { display: inline-block; color: #007aff; margin-top: 12px; font-size: 13px; text-decoration: none; }

        .welcome-section {
            background: white;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            margin-bottom: 30px;
        }

        .welcome-section h1 {
            color: #333;
            margin-bottom: 10px;
        }

        .welcome-section p {
            color: #666;
            font-size: 16px;
        }

        .highlight {
            color: #3c4191;
            font-weight: 600;
        }

        .modules-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
            gap: 12px;
            margin-bottom: 22px;
            justify-content: start;
        }

        .module-card {
            position: relative;
            isolation: isolate;
            min-width: 0;
            min-height: 142px;
            width: 100%;
            padding: 0;
            background: #fff;
            border: 1px solid #e3eaf3;
            border-radius: 13px;
            box-shadow: 0 3px 10px rgba(20, 43, 77, .045);
            overflow: hidden;
            transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
            color: #173b68;
            cursor: pointer;
            font: inherit;
            text-align: left;
            appearance: none;
            display: flex;
            flex-direction: column;
            animation: cardReveal .3s both;
        }

        .module-card:hover {
            transform: translateY(-1px);
            box-shadow: 0 7px 18px rgba(20, 43, 77, .09);
            border-color: var(--module-accent, #79a9dc);
        }

        .module-card:focus-visible {
            outline: 3px solid rgba(1, 77, 161, .24);
            outline-offset: 2px;
        }

        .module-header {
            position: relative;
            flex: 1;
            min-height: 138px;
            padding: 15px 15px 52px;
            display: flex;
            flex-direction: row;
            align-items: center;
            justify-content: flex-start;
            gap: 12px;
            border-left: 4px solid var(--module-accent, #2b73b8);
            background: #fff;
            color: #173b68;
            overflow: hidden;
        }

        .module-header::before,
        .module-header::after {
            content: "";
            position: absolute;
            z-index: 0;
            display: none;
            pointer-events: none;
        }

        .module-icon {
            position: relative;
            z-index: 1;
            flex: 0 0 44px;
            width: 44px;
            height: 44px;
            display: grid;
            place-items: center;
            border: 1px solid color-mix(in srgb, var(--module-accent, #2b73b8) 17%, white);
            border-radius: 12px;
            background: color-mix(in srgb, var(--module-accent, #2b73b8) 10%, white);
            color: var(--module-accent, #2b73b8);
            font-size: 22px;
        }

        .module-header > div:last-child { flex: 1; min-width: 0; }
        .module-title {
            position: relative;
            z-index: 1;
            color: #173b68;
            font-size: 14px;
            line-height: 1.3;
            font-weight: 600;
            margin-bottom: 6px;
            text-transform: none;
        }

        .module-status {
            position: relative;
            z-index: 1;
            color: #718198;
            font-size: 12px;
            line-height: 1.45;
            text-transform: none;
            overflow-wrap: anywhere;
        }

        .favorite-toggle {
            top: 10px;
            right: 10px;
            width: 32px;
            height: 32px;
            border: 1px solid rgba(255, 255, 255, .44);
            border-radius: 50%;
            background: rgba(18, 47, 82, .38);
            color: #fff;
            backdrop-filter: blur(4px);
        }
        .favorite-toggle[aria-pressed="true"] {
            color: #ffe08a;
            background: rgba(18, 47, 82, .72);
            border-color: rgba(255, 255, 255, .65);
        }

        .dashboard-section {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: 0 2px 6px rgba(20, 33, 61, .035);
            padding: 18px;
            margin-bottom: 18px;
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 12px;
        }

        .section-heading h2 { font-size: 18px; color: #172b4d; }
        .section-heading p { color: #687386; font-size: 13px; margin-top: 4px; }
        .health-label, .announcement-type {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 6px 10px;
            font-size: 12px;
            font-weight: 700;
        }
        .health-operacional { color: #11623d; background: #e6f6ed; }
        .health-instavel { color: #8b5800; background: #fff3d5; }
        .health-indisponivel { color: #a32b27; background: #ffebe9; }
        .health-nao_configurado { color: #596579; background: #edf0f5; }
        .health-indicator { width: 9px; height: 9px; border-radius: 50%; }
        .health-indicator.health-operacional { background: #20a464; }
        .health-indicator.health-instavel { background: #e5a21a; }
        .health-indicator.health-indisponivel { background: #d54842; }
        .health-indicator.health-nao_configurado { background: #8a94a4; }

        .announcements-layout { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(240px, 1fr); gap: 12px; }
        .urgent-announcements { display: grid; gap: 10px; margin-bottom: 14px; }
        .announcement-feature, .announcement-item { min-width: 0; border: 1px solid #e8edf4; border-radius: 10px; padding: 14px; }
        .announcement-feature { background: #f7faff; }
        .announcement-feature h3 { margin: 9px 0 7px; font-size: 18px; color: #172b4d; }
        .announcement-feature p, .announcement-item p { color: #536174; line-height: 1.55; overflow-wrap: anywhere; }
        .announcement-feature time, .announcement-item time { display: block; margin-top: 12px; color: #7b8798; font-size: 11px; }
        .announcement-type { text-transform: uppercase; letter-spacing: .04em; }
        .announcement-type.noticia { color: #075aaa; background: #e5f1ff; }
        .announcement-type.comunicado { color: #465267; background: #edf0f5; }
        .announcement-type.urgente { color: #a32b27; background: #ffebe9; }
        .announcement-type.sample { color: #315d91; background: #edf4fc; }
        .announcement-list { display: grid; gap: 8px; align-content: start; }
        .announcement-sample-list { flex: 1 1 auto; min-height: 0; display: grid; align-content: start; gap: 8px; overflow-y: auto; scrollbar-width: thin; }
        .announcement-sample-item { border-left: 3px solid #6b8db7; background: #fff; }
        .announcement-sample-item .announcement-type { padding: 3px 6px; font-size: 8px; }
        .announcement-sample-item h3 { margin: 5px 0 3px; font-size: 12px; }
        .announcement-sample-item p { color: #66758a; font-size: 10px; line-height: 1.4; }
        .announcement-item h3 { margin: 7px 0 5px; font-size: 14px; color: #172b4d; }
        .announcement-empty { color: #687386; padding: 4px 0; font-size: 13px; }
        .announcement-sample-note { margin: -4px 0 8px; color: #738298; font-size: 10px; }
        .announcement-ticker { position: relative; display: flex; align-items: center; gap: 12px; margin: 0 0 16px; padding: 8px; overflow: hidden; border: 1px solid #d9e6f6; border-radius: 14px; background: linear-gradient(110deg, #eef5ff, #fff 55%, #f4f8ff); }
        .announcement-ticker::before, .announcement-ticker::after { position: absolute; z-index: 1; top: 0; bottom: 0; width: 28px; content: ""; pointer-events: none; }
        .announcement-ticker::before { left: 96px; background: linear-gradient(90deg, #eef5ff, transparent); }
        .announcement-ticker::after { right: 52px; background: linear-gradient(270deg, #f4f8ff, transparent); }
        .announcement-ticker-label { z-index: 2; display: inline-flex; flex: 0 0 auto; align-items: center; gap: 7px; padding: 8px 10px; border-radius: 9px; background: #174f91; color: #fff; font-size: 10px; font-weight: 850; letter-spacing: .08em; text-transform: uppercase; }
        .announcement-ticker-label::before { width: 7px; height: 7px; border-radius: 50%; background: #8be0b2; content: ""; box-shadow: 0 0 0 3px rgba(139, 224, 178, .16); }
        .announcement-ticker-viewport { min-width: 0; flex: 1; overflow: hidden; }
        .announcement-ticker-track { display: flex; width: max-content; animation: announcementTickerScroll var(--ticker-duration, 36s) linear infinite; will-change: transform; }
        .announcement-ticker:hover .announcement-ticker-track, .announcement-ticker:focus-within .announcement-ticker-track, .announcement-ticker.is-paused .announcement-ticker-track { animation-play-state: paused; }
        .announcement-ticker-group { display: flex; flex: 0 0 auto; align-items: stretch; justify-content: space-around; gap: 10px; padding-right: 10px; }
        .announcement-ticker-item { display: flex; flex: 0 0 auto; align-items: center; gap: 10px; max-width: min(520px, 68vw); min-height: 46px; padding: 8px 13px; border: 1px solid #e3eaf4; border-radius: 10px; background: rgba(255, 255, 255, .92); box-shadow: 0 2px 7px rgba(20, 43, 77, .045); }
        .announcement-ticker-item .announcement-type { flex: 0 0 auto; padding: 5px 8px; font-size: 9px; }
        .announcement-ticker-copy { display: grid; min-width: 0; gap: 2px; }
        .announcement-ticker-copy strong { overflow: hidden; color: #173b68; font-size: 12px; font-weight: 800; text-overflow: ellipsis; white-space: nowrap; }
        .announcement-ticker-copy span { overflow: hidden; color: #66758a; font-size: 11px; text-overflow: ellipsis; white-space: nowrap; }
        .announcement-ticker-control { z-index: 2; display: grid; flex: 0 0 auto; place-items: center; width: 34px; height: 34px; border: 1px solid #d8e3f1; border-radius: 9px; background: #fff; color: #315b8d; font-size: 13px; cursor: pointer; }
        .announcement-ticker-control:hover { border-color: #9ebbe2; background: #f5f9ff; }
        .announcement-ticker-control:focus-visible { outline: 3px solid rgba(35, 103, 209, .2); outline-offset: 2px; }
        @keyframes announcementTickerScroll { from { transform: translateX(0); } to { transform: translateX(-50%); } }
        @media (prefers-reduced-motion: reduce) {
            .announcement-ticker-viewport { overflow-x: auto; scrollbar-width: thin; }
            .announcement-ticker-track { animation: none; transform: none; will-change: auto; }
            .announcement-ticker-group[aria-hidden="true"] { display: none; }
            .announcement-ticker-control { display: none; }
        }
        @media (max-width: 560px) {
            .announcement-ticker { gap: 8px; padding: 6px; }
            .announcement-ticker-label { padding: 7px; font-size: 9px; }
            .announcement-ticker::before { left: 84px; }
            .announcement-ticker-item { max-width: 72vw; }
            .announcement-preview-dialog { width: calc(100vw - 16px); height: calc(100dvh - 16px); border-radius: 13px; }
            .announcement-list-dialog { width: calc(100vw - 16px); height: calc(100dvh - 16px); border-radius: 13px; }
            .announcement-list-content { padding: 12px; }
            .announcement-preview-header { align-items: flex-start; padding: 12px; }
            .announcement-preview-download { min-height: 34px; padding: 0 9px; }
            .announcement-preview-stage { padding: 8px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .announcement-attachment-preview, .announcement-attachment-preview img { transition: none; }
        }

        #indicadores.dashboard-section { margin-bottom: 14px; padding: 0; }
        #indicadores .indicator-accordion > summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 16px; list-style: none; cursor: pointer; }
        #indicadores .indicator-accordion > summary::-webkit-details-marker { display: none; }
        #indicadores .section-heading { flex: 1; min-width: 0; margin: 0; }
        #indicadores .section-heading h2 { font-size: 16px; }
        #indicadores .section-heading p { margin-top: 2px; font-size: 11px; }
        #indicadores .indicator-toggle { display: inline-flex; flex: 0 0 auto; align-items: center; gap: 8px; color: #64748b; font-size: 11px; font-weight: 650; }
        #indicadores .indicator-chevron { display: inline-block; transition: transform .16s ease; }
        #indicadores .indicator-accordion[open] .indicator-chevron { transform: rotate(180deg); }
        #indicadores .indicator-collapse-label { display: none; }
        #indicadores .indicator-accordion[open] .indicator-collapse-label { display: inline; }
        #indicadores .indicator-accordion[open] .indicator-expand-label { display: none; }
        #indicadores .indicator-grid { padding: 0 16px 14px; }
        .indicator-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 132px), 1fr)); gap: 8px; }
        .indicator-card { position: relative; display: grid; grid-template-columns: minmax(0, 1fr); gap: 5px; min-height: 68px; padding: 8px 10px; overflow: hidden; border: 1px solid #e3eaf3; border-radius: 10px; background: linear-gradient(125deg, #fff 35%, #f5f9ff); }
        .indicator-card::before { position: absolute; inset: 0 auto 0 0; width: 3px; background: var(--indicator-accent, #2b73b8); content: ""; }
        .indicator-card-safety { --indicator-accent: #2878c7; --indicator-tint: #eaf3ff; --indicator-ink: #15599c; }
        .indicator-card-rh { --indicator-accent: #198253; --indicator-tint: #e9f7ef; --indicator-ink: #146940; }
        .indicator-card-ppc { --indicator-accent: #c47719; --indicator-tint: #fff3df; --indicator-ink: #92550b; }
        .indicator-card-sample { --indicator-accent: #4775ad; --indicator-tint: #edf4fc; --indicator-ink: #315d91; }
        .indicator-card-heading { display: flex; min-width: 0; align-items: center; justify-content: space-between; gap: 6px; }
        .indicator-card-label { min-width: 0; overflow: hidden; color: #173b68; font-size: 11px; font-weight: 750; line-height: 1.25; text-overflow: ellipsis; white-space: nowrap; }
        .indicator-card-subtitle { display: inline-flex; flex: 0 0 auto; width: fit-content; align-items: center; padding: 2px 6px; border: 1px solid color-mix(in srgb, var(--indicator-accent, #2b73b8) 18%, white); border-radius: 999px; background: var(--indicator-tint, #eaf3ff); color: var(--indicator-ink, #15599c); font-size: 8px; font-weight: 800; letter-spacing: .04em; line-height: 1.3; }
        .indicator-card-details { display: flex; min-width: 0; align-items: center; justify-content: space-between; gap: 8px; }
        .indicator-card strong { flex: 0 0 auto; color: var(--indicator-ink, #173b68); font-size: 20px; line-height: 1; }
        .indicator-card small { min-width: 0; color: #7b8798; font-size: 9px; line-height: 1.3; }
        .indicator-state { display: inline-flex; align-items: center; gap: 6px; color: #738298; }
        .indicator-state::before { width: 7px; height: 7px; flex: 0 0 auto; border-radius: 50%; background: currentColor; content: ""; }
        .indicator-state[data-state="ready"] { color: #198253; }
        .indicator-state[data-state="error"] { color: #9b6670; }
        .indicator-state[data-state="loading"] { color: #7b8798; }
        .indicator-state[data-state="sample"] { color: #66758a; }
        .indicator-state[data-state="loading"]::before { background: #dba328; }
        .indicator-state[data-state="error"]::before { background: #c47782; }
        .indicator-state[data-state="ready"]::before { background: #35a574; }
        .indicator-state[data-state="sample"]::before { background: #8aa4c2; }
        .integration-note { color: #687386; font-size: 12px; margin-top: 14px; line-height: 1.5; }

        .module-toolbar { display: grid; grid-template-columns: 1fr; gap: 11px; margin-bottom: 12px; }
        .module-toolbar h2 { font-size: 20px; color: #172b4d; }
        .module-search { width: 100%; min-height: 46px; border: 1px solid #d8dee8; border-radius: 11px; padding: 11px 15px; color: #14213d; font: inherit; outline: 0; background: #fff; box-shadow: 0 2px 7px rgba(20, 43, 77, .035); }
        .module-search:focus { border-color: #075aaa; box-shadow: 0 0 0 3px rgba(7, 90, 170, .13); }
        .module-filters { display: flex; flex-wrap: wrap; gap: 7px; }
        .module-filter { min-height: 30px; padding: 6px 11px; border: 1px solid #e0e7f0; border-radius: 999px; background: #fff; color: #5e7086; font: inherit; font-size: 11px; font-weight: 700; cursor: pointer; transition: background .16s ease, border-color .16s ease, color .16s ease; }
        .module-filter:hover { border-color: #b9cce2; background: #f5f9fd; }
        .module-filter.is-active { border-color: #c8dcf2; background: #eaf3fc; color: #075aaa; }
        .module-filter:focus-visible { outline: 3px solid rgba(35, 103, 209, .18); outline-offset: 2px; }
        .module-favorite-message:not([hidden]) { color: #9a3412; font-size: 12px; font-weight: 600; }
        .favorite-toggle:disabled { cursor: not-allowed; opacity: .55; }
        .modules-grid { grid-template-columns: repeat(auto-fit, minmax(min(100%, 205px), 1fr)); gap: var(--dashboard-card-gap); }
        .module-item { position: relative; display: flex; min-width: 0; }
        .module-item[hidden] { display: none; }
        .module-card { flex: 1; min-height: 138px; border-radius: var(--dashboard-card-radius); }
        .favorite-toggle { position: absolute; z-index: 2; top: auto; right: 12px; bottom: 12px; width: 30px; height: 30px; border: 1px solid #dce5ef; border-radius: 9px; background: #f7f9fc; color: #738198; font-size: 19px; line-height: 1; cursor: pointer; transition: background .16s ease, border-color .16s ease, color .16s ease; }
        .favorite-toggle:hover { border-color: #f3d58c; background: #fff8e6; color: #b77900; }
        .favorite-toggle[aria-pressed="true"] { color: #b77900; background: #fff8e6; border-color: #f3d58c; }
        .favorite-toggle:focus-visible { outline: 3px solid rgba(1, 77, 161, .24); outline-offset: 2px; }
        .empty-search { display: none; color: #687386; padding: 12px 0; }

        .system-info-toggle { position: absolute; z-index: 2; right: 50px; bottom: 12px; display: grid; place-items: center; width: 30px; height: 30px; padding: 0; border: 1px solid #dce5ef; border-radius: 9px; background: #f7f9fc; color: #506a87; font: 700 15px/1 Georgia, serif; cursor: pointer; box-shadow: 0 2px 7px rgba(20, 43, 77, .08); transition: background .18s ease, border-color .18s ease, color .18s ease; }
        .system-info-toggle:hover { background: #edf5ff; border-color: #bfd4eb; color: #075aaa; transform: translateY(-1px); }
        .system-info-toggle:focus-visible { outline: 3px solid rgba(35, 103, 209, .24); outline-offset: 2px; }
        .system-status-dialog { position: fixed; inset: 0; width: min(480px, calc(100% - 28px)); max-width: none; max-height: min(80vh, 620px); margin: auto; padding: 0; overflow: auto; border: 1px solid #dce5f0; border-radius: 18px; color: #172b4d; box-shadow: 0 24px 70px rgba(8, 17, 35, .28); }
        .system-status-dialog::backdrop { background: rgba(15, 23, 42, .52); backdrop-filter: blur(4px); }
        .system-status-dialog-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 22px 22px 16px; border-bottom: 1px solid #e8edf4; }
        .system-status-dialog-header h2 { margin: 0; color: #173b68; font-size: 20px; line-height: 1.3; }
        .system-status-dialog-description { margin: 5px 0 0; color: #66758a; font-size: 13px; line-height: 1.5; }
        .system-status-close { flex: 0 0 auto; display: grid; place-items: center; width: 32px; height: 32px; border: 1px solid #e2e8f0; border-radius: 50%; background: #f7f9fc; color: #52627a; font-size: 20px; cursor: pointer; }
        .system-status-dialog-body { display: grid; gap: 14px; padding: 20px 22px 22px; }
        .system-status-current { display: flex; align-items: center; gap: 10px; padding: 13px; border: 1px solid #e3ebf5; border-radius: 12px; background: #f7faff; }
        .system-status-current .health-label { margin-left: auto; }
        .system-status-detail { display: grid; grid-template-columns: minmax(110px, .7fr) minmax(0, 1.3fr); gap: 12px; padding: 10px 0; border-bottom: 1px solid #edf1f6; font-size: 13px; }
        .system-status-detail:last-child { border-bottom: 0; }
        .system-status-detail strong { color: #52627a; }
        .system-status-detail span { color: #243b53; overflow-wrap: anywhere; }
        .employee-validation-notice { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin: 0 0 16px; padding: 13px 16px; border: 1px solid #f1d28a; border-left: 4px solid #d69b19; border-radius: 10px; background: #fffaf0; }
        .employee-validation-notice strong { color: #624407; font-size: 14px; }
        .employee-validation-notice p { margin-top: 3px; color: #71644c; font-size: 12px; }
        .employee-validation-notice a { flex: 0 0 auto; color: #075aaa; font-size: 13px; font-weight: 700; text-decoration: none; }
        .employee-validation-notice a:hover { text-decoration: underline; }
        .dashboard-section-empty { padding: 12px 0; border: 0; box-shadow: none; background: transparent; }
        .dashboard-section-empty .section-heading { display: inline-flex; margin: 0 10px 0 0; }
        .dashboard-section-empty .section-heading h2 { font-size: 14px; }
        .dashboard-section-empty .section-heading p { display: none; }
        .dashboard-section-empty .announcement-empty { display: inline; }

        .announcement-form { display: grid; gap: 12px; }
        .announcement-form label { display: block; color: #6e6e73; font-size: 12px; font-weight: 650; margin: 0 0 7px 2px; }
        .announcement-form input, .announcement-form select, .announcement-form textarea { width: 100%; border: 1px solid #e5e5ea; outline: 0; border-radius: 11px; padding: 12px 14px; background: #f2f2f7; color: #1c1c1e; font: inherit; }
        .announcement-form textarea { min-height: 130px; resize: vertical; }
        .announcement-form input:focus, .announcement-form select:focus, .announcement-form textarea:focus { border-color: #007aff; background: #fff; box-shadow: 0 0 0 4px rgba(0, 122, 255, .14); }
        .announcement-form .checkbox-row { display: flex; align-items: center; gap: 8px; color: #465267; font-size: 13px; }
        .announcement-form .checkbox-row input { width: auto; }
        .announcement-gallery { display: grid; grid-template-columns: 34px minmax(0, 1fr) 34px; align-items: center; gap: 8px; width: 100%; max-width: 100%; min-width: 0; margin: 14px 0 0; }
        .announcement-gallery-button { display: grid; place-items: center; width: 34px; height: 34px; padding: 0; border: 1px solid #d6e2f0; border-radius: 50%; background: #fff; color: #315b8d; font-size: 20px; line-height: 1; cursor: pointer; box-shadow: 0 3px 10px rgba(20, 43, 77, .08); transition: background .18s ease, border-color .18s ease, transform .18s ease; }
        .announcement-gallery:not(.is-overflowing) { grid-template-columns: minmax(0, 1fr); }
        .announcement-gallery:not(.is-overflowing) .announcement-gallery-button { display: none; }
        .announcement-gallery-button:hover:not(:disabled) { transform: scale(1.06); border-color: #9bb9df; background: #f2f7fd; }
        .announcement-gallery-button:focus-visible { outline: 3px solid rgba(35, 103, 209, .22); outline-offset: 2px; }
        .announcement-gallery-button:disabled { opacity: .38; cursor: default; }
        .announcement-attachments { display: flex; width: 100%; max-width: 100%; min-width: 0; gap: 12px; overflow-x: auto; overscroll-behavior-inline: contain; padding: 3px 2px 8px; margin: 0; scrollbar-width: thin; scrollbar-color: #b8cbe2 transparent; scroll-snap-type: x mandatory; scroll-behavior: smooth; touch-action: pan-x pan-y; }
        .announcement-attachments.is-dragging { scroll-snap-type: none; cursor: grabbing; user-select: none; }
        .announcement-attachments.is-dragging a { pointer-events: none; }
        .announcement-attachments::-webkit-scrollbar { height: 6px; }
        .announcement-attachments::-webkit-scrollbar-thumb { border-radius: 999px; background: #b8cbe2; }
        .announcement-attachment { display: inline-flex; align-items: center; gap: 7px; width: fit-content; color: #075aaa; font-size: 12px; overflow-wrap: anywhere; }
        .announcement-attachment-preview { display: grid; flex: 0 0 min(260px, 100%); width: min(260px, 100%); min-width: 0; gap: 0; overflow: hidden; padding: 0; border: 1px solid #d5e1ef; border-radius: 15px; background: linear-gradient(145deg, #f2f7fd, #fff); color: #174f91; text-decoration: none; box-shadow: 0 5px 16px rgba(20, 43, 77, .08); transition: border-color .18s ease, box-shadow .18s ease, transform .18s ease; scroll-snap-align: start; }
        .announcement-attachment-preview:hover { transform: translateY(-2px); border-color: #9bb9df; box-shadow: 0 10px 24px rgba(20, 43, 77, .14); }
        .announcement-attachment-preview:focus-visible { outline: 3px solid rgba(35, 103, 209, .22); outline-offset: 2px; }
        .announcement-attachment-preview img { display: block; width: 100%; height: 180px; aspect-ratio: 4 / 3; border-radius: 0; background: radial-gradient(ellipse at center, #fff 0, #edf3fa 100%); object-fit: cover; transition: transform .25s ease; }
        .announcement-attachment-preview:hover img { transform: scale(1.015); }
        .announcement-attachment-preview-name { display: block; overflow: hidden; padding: 10px 13px; border-top: 1px solid #e7edf5; background: rgba(255, 255, 255, .92); color: #526780; font-size: 11px; font-weight: 650; text-overflow: ellipsis; white-space: nowrap; }
        .announcement-pdf-preview { min-height: 170px; align-content: center; justify-items: center; gap: 10px; padding: 18px; background: linear-gradient(145deg, #fff7f5, #fff 78%); }
        .announcement-pdf-preview .announcement-attachment-preview-name { width: calc(100% + 36px); margin: 8px -18px -18px; text-align: center; }
        .announcement-pdf-icon { display: grid; place-items: center; width: 48px; height: 54px; border: 1px solid #f0c6c1; border-radius: 10px; background: #ffebe9; color: #a32b27; font-size: 12px; font-weight: 900; box-shadow: 0 4px 10px rgba(163, 43, 39, .08); }
        .announcement-file-preview { min-height: 170px; align-content: center; justify-items: center; gap: 10px; padding: 18px; background: linear-gradient(145deg, #f4f7fb, #fff 78%); }
        .announcement-file-icon { display: grid; place-items: center; min-width: 48px; height: 54px; padding: 0 8px; border: 1px solid #cbd9eb; border-radius: 10px; background: #eaf2fc; color: #315b8d; font-size: 11px; font-weight: 900; text-transform: uppercase; }
        .announcement-file-preview .announcement-attachment-preview-name { width: calc(100% + 36px); margin: 8px -18px -18px; text-align: center; }
        .announcement-preview-dialog { position: fixed; inset: 0; width: min(1080px, calc(100vw - 32px)); height: min(860px, calc(100dvh - 32px)); max-width: none; max-height: none; margin: auto; padding: 0; overflow: hidden; border: 1px solid rgba(220, 229, 240, .9); border-radius: 18px; background: #fff; color: #172b4d; box-shadow: 0 28px 90px rgba(8, 17, 35, .38); }
        .announcement-preview-dialog::backdrop { background: rgba(12, 22, 39, .64); backdrop-filter: blur(7px); }
        .sample-module-dialog {
            position: fixed;
            top: 50%;
            right: auto;
            bottom: auto;
            left: 50%;
            margin: 0;
            width: min(520px, calc(100vw - 32px));
            max-height: calc(100dvh - 32px);
            overflow: auto;
            padding: 0;
            border: 1px solid #dce6f2;
            border-radius: 16px;
            background: #fff;
            color: #18304f;
            box-shadow: 0 24px 80px rgba(8, 24, 48, .28);
            transform: translate(-50%, -50%);
        }
        .sample-module-dialog[open] {
            animation: sample-module-enter 220ms cubic-bezier(.2, .8, .2, 1) both;
        }
        .sample-module-dialog::backdrop {
            background: rgba(12, 22, 39, .58);
            backdrop-filter: blur(5px);
        }
        .sample-module-dialog[open]::backdrop {
            animation: sample-module-backdrop-enter 220ms ease-out both;
        }
        @keyframes sample-module-enter {
            from { opacity: 0; transform: translate(-50%, -46%) scale(.96); }
            to { opacity: 1; transform: translate(-50%, -50%) scale(1); }
        }
        @keyframes sample-module-backdrop-enter {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        @media (prefers-reduced-motion: reduce) {
            .sample-module-dialog[open],
            .sample-module-dialog[open]::backdrop { animation: none; }
        }
        .sample-module-shell { padding: 24px; }
        .sample-module-eyebrow {
            display: inline-flex;
            margin-bottom: 8px;
            padding: 5px 9px;
            border-radius: 999px;
            background: #eef5ff;
            color: #2563ad;
            font-size: 12px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .04em;
        }
        .sample-module-shell h2 { margin: 0 0 8px; font-size: 22px; }
        .sample-module-shell p { margin: 0; color: #5d6f85; line-height: 1.55; }
        .sample-module-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 22px; }
        .sample-module-actions button {
            min-height: 38px;
            padding: 9px 14px;
            border: 1px solid #d6e1ee;
            border-radius: 8px;
            background: #fff;
            color: #315270;
            font: inherit;
            font-weight: 750;
            text-decoration: none;
            cursor: pointer;
        }
        .announcement-preview-shell { display: flex; flex-direction: column; width: 100%; height: 100%; min-height: 0; }
        .announcement-preview-header { display: flex; flex: 0 0 auto; align-items: center; justify-content: space-between; gap: 14px; padding: 14px 18px; border-bottom: 1px solid #e7edf5; background: #fff; }
        .announcement-preview-heading { display: grid; min-width: 0; gap: 3px; }
        .announcement-preview-heading strong { overflow: hidden; color: #173b68; font-size: 14px; text-overflow: ellipsis; white-space: nowrap; }
        .announcement-preview-heading span { color: #748399; font-size: 11px; }
        .announcement-preview-actions { display: flex; flex: 0 0 auto; align-items: center; gap: 8px; }
        .announcement-preview-download, .announcement-preview-close { display: inline-flex; min-height: 36px; align-items: center; justify-content: center; padding: 0 12px; border: 1px solid #d8e3f1; border-radius: 9px; background: #f7faff; color: #315b8d; font: inherit; font-size: 12px; font-weight: 750; text-decoration: none; cursor: pointer; }
        .announcement-preview-close { width: 36px; padding: 0; font-size: 20px; }
        .announcement-preview-download:hover, .announcement-preview-close:hover { border-color: #a9c1df; background: #edf5ff; }
        .announcement-preview-stage { display: grid; flex: 1 1 auto; width: 100%; min-width: 0; min-height: 0; place-items: center; overflow: auto; padding: 16px; background: #e9eef5; }
        .announcement-preview-image { display: block; width: auto; height: auto; max-width: 100%; max-height: min(100%, calc(100dvh - 120px)); object-fit: contain; border-radius: 6px; box-shadow: 0 8px 28px rgba(16, 31, 52, .18); }
        .announcement-preview-pdf { display: block; width: 100%; height: 100%; min-height: 0; border: 0; border-radius: 8px; background: #fff; }
        .announcement-preview-unavailable { display: grid; justify-items: center; gap: 12px; max-width: 460px; padding: 30px; border: 1px solid #d9e3ef; border-radius: 16px; background: #fff; text-align: center; box-shadow: 0 12px 30px rgba(16, 31, 52, .08); }
        .announcement-preview-unavailable .announcement-file-icon { width: 58px; height: 64px; font-size: 13px; }
        .announcement-preview-unavailable strong { color: #173b68; font-size: 16px; }
        .announcement-preview-unavailable p { color: #66758a; font-size: 13px; line-height: 1.55; }
        .announcement-preview-error { color: #a32b27; font-size: 13px; text-align: center; }
        @media (max-width: 560px) {
            .announcement-preview-dialog { width: calc(100vw - 16px); height: calc(100dvh - 16px); border-radius: 13px; }
            .announcement-preview-header { align-items: flex-start; padding: 12px; }
            .announcement-preview-download { min-height: 34px; padding: 0 9px; }
            .announcement-preview-stage { padding: 8px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .announcement-attachment-preview, .announcement-attachment-preview img { transition: none; }
        }
        .announcement-attachment small { color: #7b8798; }
        .announcement-attachment-remove { display: flex; align-items: center; gap: 7px; color: #a32b27; font-size: 12px; }
        .announcement-form .announcement-attachment-remove-toggle { display: inline-flex; flex: 0 0 auto; align-items: center; gap: 5px; margin: 0; color: #a32b27; cursor: pointer; white-space: nowrap; }
        .announcement-attachment-remove input { flex: 0 0 auto; width: auto; margin: 0; padding: 0; accent-color: #a32b27; background: transparent; }
        .announcement-attachment-upload input { padding: 9px 0; background: transparent; }
        .announcement-attachment-help { color: #687386; font-size: 11px; }
        .announcement-form button { grid-column: 1 / -1; }
        .announcement-form button { padding: 13px 16px; border: 0; border-radius: 11px; background: #007aff; color: #fff; font-weight: 700; cursor: pointer; }
        .announcement-admin-list { margin-top: 22px; border-top: 1px solid #e5e5ea; padding-top: 12px; }

        .module-card:nth-child(2) { animation-delay: .08s; }
        .module-card:nth-child(3) { animation-delay: .16s; }
        .module-card:nth-child(4) { animation-delay: .24s; }

        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(14px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes modalReveal {
            from { opacity: 0; transform: translateY(12px) scale(.98); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        @media (max-width: 768px) {
            .dashboard-heading { align-items: start; flex-direction: column; }
            .system-form { grid-template-columns: 1fr; }
            .system-form > div:nth-of-type(3), .system-form > button { grid-column: auto; }
            .admin-panel { padding: 14px; }
            .admin-modal { padding: 24px 18px; max-height: calc(100vh - 28px); }
            .system-row { align-items: start; flex-direction: column; }
            .announcements-layout { grid-template-columns: 1fr; }
            .module-toolbar { align-items: stretch; flex-direction: column; }
            .module-search { width: 100%; }
            .dashboard-section { padding: 16px; }
            .section-heading { align-items: start; flex-direction: column; }
            .navbar {
                position: sticky;
                flex-wrap: wrap;
                gap: 2px 10px;
                padding: 4px 12px 0;
            }

            .navbar-brand { min-height: 38px; }
            .navbar-brand img { height: 34px !important; }
            .navbar-menu {
                margin-left: auto;
                gap: 6px;
            }

            .user-info {
                width: auto;
                justify-content: flex-end;
            }

            .modules-grid {
                grid-template-columns: repeat(auto-fit, minmax(min(100%, 230px), 1fr));
                gap: 10px;
            }

            .module-header { min-height: 138px; padding: 16px 14px 52px; }
            .module-card { min-height: 138px; }
            .dashboard-hybrid { grid-template-columns: minmax(0, 1fr) minmax(260px, 320px); gap: 14px; }
            .dashboard-sidebar #noticias { padding: 14px; }
            .dashboard-section-empty { display: block; }
            .employee-validation-notice { align-items: flex-start; flex-direction: column; gap: 8px; }
            }
            @media (max-width: 900px) {
                .dashboard-hybrid { grid-template-columns: minmax(0, 1fr); }
                .dashboard-sidebar #noticias { margin-top: 2px; }
                .dashboard-sidebar #noticias .announcements-layout { grid-template-columns: minmax(0, 1.4fr) minmax(220px, 1fr); }
                .dashboard-sidebar #noticias .announcement-ticker { display: flex; }
                .announcement-feed { flex: 1 1 auto; height: auto; min-height: 0; overflow-y: auto; }
                .announcement-feed-track { display: block; }
                .announcement-feed-cycle { display: grid; gap: 12px; }
            }
            @media (prefers-reduced-motion: reduce) {
                .announcement-feed.is-animated .announcement-feed-track { animation: none; }
            }
    </style>
</head>
<body>
    <!-- Modal de Aviso de Sessão Expirando -->
    <div id="modalSessaoExpirada" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 9999; align-items: center; justify-content: center;">
        <div style="background: white; padding: 40px; border-radius: 10px; box-shadow: 0 10px 40px rgba(0,0,0,0.3); text-align: center; max-width: 400px;">
            <div style="font-size: 48px; margin-bottom: 20px;">⏱️</div>
            <h2 style="color: #c33; margin-bottom: 10px;">Sessão Expirando!</h2>
            <p style="color: #666; font-size: 16px; margin-bottom: 20px;">
                Você ficou inativo e sua sessão expirará em:
            </p>
            <div style="font-size: 48px; font-weight: bold; color: #3c4191; margin-bottom: 20px;">
                <span id="countdownTimer">120</span>s
            </div>
            <p style="color: #999; font-size: 14px; margin-bottom: 20px;">
                Faça alguma atividade para renovar sua sessão.
            </p>
            <button onclick="renovarSessao()" style="padding: 12px 30px; background: #4CAF50; color: white; border: none; border-radius: 5px; font-weight: 600; cursor: pointer; margin-right: 10px; font-size: 16px;">
                Continuar Trabalhando
            </button>
            <button onclick="window.location.href='intranet_login.php'" style="padding: 12px 30px; background: #999; color: white; border: none; border-radius: 5px; font-weight: 600; cursor: pointer; font-size: 16px;">
                Sair
            </button>
        </div>
    </div>
    <!-- Navbar -->
    <nav class="navbar" aria-label="Navegação principal">
        <div class="navbar-brand">
            <a href="#inicio" aria-label="Início da intranet" style="font-size:24px;font-weight:800;text-decoration:none;color:inherit;">🌐</a>
        </div>
        <div class="navbar-menu">
            <div class="user-menu">
                <div class="user-info" onclick="toggleUserMenu(event)" role="button" tabindex="0" aria-haspopup="true" aria-expanded="false">
                    <span><?php echo getNivelIcon($_SESSION["nivel"]); ?></span>
                    <span><?php echo htmlspecialchars($_SESSION["nome"]); ?></span>
                    <span style="margin-left:8px; opacity:0.85;">▾</span>
                </div>

                <div id="userDropdown" class="user-dropdown" role="menu" aria-label="Menu do usuário">
                    <?php if (isset($_SESSION['nivel']) && $_SESSION['nivel'] == 5): ?>
                        <a class="icon" href="admin_users.php">🧾 <span>Administração</span></a>
                    <?php endif; ?>
                    <button type="button" class="icon" aria-haspopup="dialog" aria-controls="samplePasswordDialog" onclick="document.getElementById('samplePasswordDialog').showModal()">🔒 <span>Mudar senha</span></button>
                    <div class="separator"></div>
                    <a class="icon" href="?logout=true"> <span>Sair</span></a>
                </div>
            </div>
        </div>
    </nav>
    <dialog id="samplePasswordDialog" class="sample-dialog" aria-labelledby="samplePasswordTitle">
        <div class="sample-dialog-header">
            <h2 class="sample-dialog-title" id="samplePasswordTitle">🔒 Alteração de senha <span class="sample-dialog-badge">Indisponível</span></h2>
            <button type="button" class="sample-dialog-close" aria-label="Fechar" onclick="document.getElementById('samplePasswordDialog').close()">×</button>
        </div>
        <div class="sample-dialog-body">
            <p>A alteração de senha não está habilitada nesta instalação.</p>
            <p class="sample-dialog-note">A atualização de credenciais ainda não está integrada à gestão de contas.</p>
            <form method="dialog" class="sample-dialog-actions">
                <button type="submit" class="sample-dialog-confirm">Entendi</button>
            </form>
        </div>
    </dialog>

    <!-- Container Principal -->
    <div class="container">
        <div class="dashboard-heading" id="inicio">
            <div>
                <h1>INTRANET</h1>
                <p>Acesse os serviços em um só lugar.</p>
            </div>
            <?php if ($isAdmin): ?>
                <div class="admin-actions">
                    <button type="button" class="admin-toggle secondary" onclick="abrirComunicadosAdmin()">Gerenciar comunicados</button>
                    <button type="button" class="admin-toggle secondary" onclick="abrirSistemasAdmin(true)">Gerenciar sistemas</button>
                    <button type="button" class="admin-toggle" onclick="abrirSistemasAdmin(false)">+ Adicionar sistema</button>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($sistemas): ?>
        <section id="indicadores" class="dashboard-section" aria-labelledby="indicadoresTitulo">
            <details class="indicator-accordion">
                <summary>
                    <div class="section-heading">
                        <div>
                            <h2 id="indicadoresTitulo">Indicadores</h2>
                            <p>Amostras fictícias para apresentar cada sistema.</p>
                        </div>
                    </div>
                    <span class="indicator-toggle" aria-hidden="true">
                        <span class="indicator-expand-label">Expandir</span>
                        <span class="indicator-collapse-label">Recolher</span>
                        <span class="indicator-chevron">⌄</span>
                    </span>
                </summary>
                <div class="indicator-grid">
                <?php foreach ($sistemas as $sistema): ?>
                    <?php
                    $systemKey = (string)($sistema['access_key'] ?? inferDashboardSystemKey((string)$sistema['url'], (int)$sistema['id']));
                    $indicator = $sampleIndicatorDefinitions[$systemKey] ?? ['value' => 3, 'detail' => 'Itens fictícios'];
                    $indicatorClass = match ($indicator['source'] ?? '') {
                        'safety' => 'indicator-card-safety',
                        'rh' => 'indicator-card-rh',
                        'ppc' => 'indicator-card-ppc',
                        default => 'indicator-card-sample',
                    };
                    $indicatorTitle = formatDashboardSystemName((string)$sistema['nome']);
                    ?>
                    <article class="indicator-card <?php echo $indicatorClass; ?>">
                        <div class="indicator-card-heading">
                            <span class="indicator-card-label"><?php echo htmlspecialchars($sistema['icone'] . ' ' . $indicatorTitle, ENT_QUOTES, 'UTF-8'); ?></span>
                            <span class="indicator-card-subtitle">AMOSTRA</span>
                        </div>
                        <div class="indicator-card-details">
                            <?php if (($indicator['source'] ?? '') === 'safety'): ?>
                                <small class="indicator-state" data-state="loading" data-safety-indicator-description>Consultando amostra…</small>
                                <strong data-safety-indicator="pending">—</strong>
                            <?php elseif (($indicator['source'] ?? '') === 'rh'): ?>
                                <small class="indicator-state" data-state="loading" data-rh-indicator-description="rh_pending">Consultando amostra…</small>
                                <strong data-rh-indicator="rh_pending">—</strong>
                            <?php elseif (($indicator['source'] ?? '') === 'ppc'): ?>
                                <small class="indicator-state" data-state="loading" data-ppc-indicator-description>Consultando amostra…</small>
                                <strong data-ppc-indicator="ng_total">—</strong>
                            <?php else: ?>
                                <small class="indicator-state" data-state="sample"><?php echo htmlspecialchars($indicator['detail'], ENT_QUOTES, 'UTF-8'); ?></small>
                                <strong><?php echo number_format($indicator['value'], 0, ',', '.'); ?></strong>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
                </div>
            </details>
        </section>
        <?php endif; ?>

        <?php if ($showEmployeeValidationNotice && $employeeValidationPendingCount !== null && $employeeValidationPendingCount > 0): ?>
            <aside class="employee-validation-notice" role="status">
                <div>
                    <strong><?php echo number_format($employeeValidationPendingCount, 0, ',', '.'); ?> <?php echo $employeeValidationPendingCount === 1 ? 'pendência aguardando' : 'pendências aguardando'; ?> conferência</strong>
                    <p>Este é o total atual da fila. “Detectar novos” informa apenas registros novos ou atualizados; por isso, pode mostrar zero enquanto estas pendências continuam aguardando. Nenhuma conta é criada antes da aprovação.</p>
                </div>
                <a href="admin_users.php?abrir_pendencias=1">Abrir pendências</a>
            </aside>
        <?php endif; ?>

        <?php if ($dashboardDataError): ?>
            <p class="integration-note" role="status">Alguns dados do painel não puderam ser carregados. Consulte os logs do servidor para detalhes.</p>
        <?php endif; ?>

        <?php if ($isAdmin): ?>
            <section id="sistemasAdmin" class="admin-panel<?php echo $sistemaEmEdicao || $mensagemSistema ? ' open' : ''; ?>">
                <div class="admin-modal" role="dialog" aria-modal="true" aria-labelledby="tituloSistema">
                    <button type="button" class="modal-close" onclick="fecharSistemasAdmin()" aria-label="Fechar">&times;</button>
                    <h2 id="tituloSistema"><?php echo $sistemaEmEdicao ? 'Editar sistema' : 'Novo sistema'; ?></h2>
                    <?php if ($mensagemSistema): ?><p class="modal-error"><?php echo htmlspecialchars($mensagemSistema); ?></p><?php endif; ?>
                    <form method="post" class="system-form">
                    <input type="hidden" name="acao_sistema" value="<?php echo $sistemaEmEdicao ? 'editar' : 'criar'; ?>">
                    <input type="hidden" name="id" value="<?php echo (int)($sistemaEmEdicao['id'] ?? 0); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($dashboardCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <div><label for="nomeSistema">Nome</label><input id="nomeSistema" name="nome" required maxlength="120" value="<?php echo htmlspecialchars($sistemaEmEdicao['nome'] ?? ''); ?>" placeholder="Ex.: Portal de Compras"></div>
                    <div><label for="descricaoSistema">Descrição</label><input id="descricaoSistema" name="descricao" required maxlength="255" value="<?php echo htmlspecialchars($sistemaEmEdicao['descricao'] ?? ''); ?>" placeholder="Ex.: Gestão de pedidos e fornecedores"></div>
                    <div><label for="urlSistema">Diretório ou URL</label><input id="urlSistema" name="url" required maxlength="500" value="<?php echo htmlspecialchars($sistemaEmEdicao['url'] ?? ''); ?>" placeholder="https://... ou modulo.php"></div>
                    <div><label for="iconeSistema">Ícone</label><input id="iconeSistema" name="icone" maxlength="20" value="<?php echo htmlspecialchars($sistemaEmEdicao['icone'] ?? '🔗'); ?>" placeholder="🔗"></div>
                    <div>
                        <label for="statusManualSistema">Status manual</label>
                        <select id="statusManualSistema" name="status_manual" <?php echo $dashboardManualStatusReady ? '' : 'disabled'; ?>>
                            <option value="" <?php echo empty($sistemaEmEdicao['status_manual']) ? 'selected' : ''; ?>>Automático</option>
                            <option value="operacional" <?php echo ($sistemaEmEdicao['status_manual'] ?? '') === 'operacional' ? 'selected' : ''; ?>>Operacional</option>
                            <option value="instavel" <?php echo ($sistemaEmEdicao['status_manual'] ?? '') === 'instavel' ? 'selected' : ''; ?>>Instável</option>
                            <option value="indisponivel" <?php echo ($sistemaEmEdicao['status_manual'] ?? '') === 'indisponivel' ? 'selected' : ''; ?>>Indisponível</option>
                        </select>
                    </div>
                    <div>
                        <label for="statusObservacaoSistema">Observação do status (opcional)</label>
                        <input id="statusObservacaoSistema" name="status_observacao" maxlength="255" value="<?php echo htmlspecialchars($sistemaEmEdicao['status_observacao'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="Ex.: Manutenção programada" <?php echo $dashboardManualStatusReady ? '' : 'disabled'; ?>>
                    </div>
                    <button type="submit"><?php echo $sistemaEmEdicao ? 'Salvar' : 'Adicionar'; ?></button>
                    </form>
                    <?php if (!$dashboardManualStatusReady): ?><p class="modal-error">O status manual não está disponível; verifique a configuração do banco.</p><?php endif; ?>
                    <?php if ($sistemaEmEdicao): ?><a class="modal-cancel" href="index.php">Cancelar edição</a><?php endif; ?>
                    <?php if ($sistemas): ?>
                        <div class="system-list">
                            <h3 class="system-list-title">Sistemas cadastrados</h3>
                            <?php foreach ($sistemas as $sistema): ?>
                                <div class="system-row">
                                    <div>
                                        <strong><?php echo htmlspecialchars($sistema['icone'] . ' ' . $sistema['nome']); ?></strong><br>
                                        <small><?php echo htmlspecialchars($sistema['url']); ?></small><br>
                                        <?php if (!empty($sistema['status_manual'])): ?><small>Status manual: <?php echo htmlspecialchars($healthLabels[$sistema['status_manual']] ?? 'Indefinido'); ?><?php if (!empty($sistema['status_observacao'])): ?> — <?php echo htmlspecialchars($sistema['status_observacao'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?></small><?php endif; ?>
                                    </div>
                                    <div class="system-actions">
                                        <a href="?editar_sistema=<?php echo (int)$sistema['id']; ?>">Editar</a>
                                        <form method="post" onsubmit="return confirm('Excluir este sistema do dashboard?');">
                                            <input type="hidden" name="acao_sistema" value="excluir"><input type="hidden" name="id" value="<?php echo (int)$sistema['id']; ?>">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($dashboardCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                            <button type="submit">Excluir</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <section id="comunicadosAdmin" class="admin-panel<?php echo $comunicadoEmEdicao || $mensagemComunicado ? ' open' : ''; ?>">
                <div class="admin-modal" role="dialog" aria-modal="true" aria-labelledby="tituloComunicadosAdmin">
                    <button type="button" class="modal-close" onclick="fecharComunicadosAdmin()" aria-label="Fechar">&times;</button>
                    <h2 id="tituloComunicadosAdmin"><?php echo $comunicadoEmEdicao ? 'Editar comunicado' : 'Novo comunicado'; ?></h2>
                    <?php if ($mensagemComunicado): ?><p class="modal-error"><?php echo htmlspecialchars($mensagemComunicado, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
                    <?php if (!$dashboardAnnouncementsReady): ?>
                        <p class="modal-error">O armazenamento de comunicados não está disponível.</p>
                    <?php else: ?>
                        <form method="post" class="announcement-form" enctype="multipart/form-data">
                            <input type="hidden" name="acao_comunicado" value="salvar">
                            <input type="hidden" name="id_comunicado" value="<?php echo (int)($comunicadoEmEdicao['id'] ?? 0); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($dashboardCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                            <div>
                                <label for="tituloComunicado">Título</label>
                                <input id="tituloComunicado" name="titulo_comunicado" required maxlength="150" value="<?php echo htmlspecialchars($comunicadoEmEdicao['titulo'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                            <div>
                                <label for="tipoComunicado">Categoria</label>
                                <select id="tipoComunicado" name="tipo_comunicado" required>
                                    <?php foreach (['noticia' => 'Notícia', 'comunicado' => 'Comunicado', 'urgente' => 'Aviso urgente'] as $tipo => $rotulo): ?>
                                        <option value="<?php echo $tipo; ?>" <?php echo ($comunicadoEmEdicao['tipo'] ?? 'comunicado') === $tipo ? 'selected' : ''; ?>><?php echo $rotulo; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label for="conteudoComunicado">Conteúdo</label>
                                <textarea id="conteudoComunicado" name="conteudo_comunicado" required maxlength="10000"><?php echo htmlspecialchars($comunicadoEmEdicao['conteudo'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                            <?php if (!empty($comunicadoEmEdicao['anexos'])): ?>
                                <div>
                                    <label>Anexos atuais</label>
                                    <p class="announcement-attachment-help">Marque “Remover” nos arquivos desejados e clique em “Salvar alterações”.</p>
                                    <div class="announcement-attachments">
                                        <?php foreach ($comunicadoEmEdicao['anexos'] as $attachment): ?>
                                            <div class="announcement-attachment-remove">
                                                <label class="announcement-attachment-remove-toggle">
                                                    <input type="checkbox" name="remover_anexos[]" value="<?php echo htmlspecialchars($attachment['stored_name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    <span>Remover</span>
                                                </label>
                                                <a class="announcement-attachment" href="dashboard_attachment.php?id=<?php echo (int)$comunicadoEmEdicao['id']; ?>&amp;file=<?php echo rawurlencode($attachment['stored_name']); ?>"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                                                <small>(<?php echo number_format(((int)$attachment['size']) / 1048576, 2, ',', '.'); ?> MB)</small>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <div class="announcement-attachment-upload">
                                <label for="anexosComunicado"><?php echo $comunicadoEmEdicao ? 'Adicionar anexos' : 'Anexos'; ?></label>
                                <input id="anexosComunicado" type="file" name="anexos_comunicado[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.ppt,.pptx">
                                <p class="announcement-attachment-help">Até 5 arquivos por comunicado; cada arquivo pode ter até <?php echo number_format($announcementUploadLimits['max_file_size'] / 1048576, 2, ',', '.'); ?> MB, respeitando o limite total de <?php echo number_format($announcementUploadLimits['max_total_size'] / 1048576, 2, ',', '.'); ?> MB por envio. PDF, imagens e arquivos Office.</p>
                            </div>
                            <label class="checkbox-row">
                                <input type="checkbox" name="destaque_comunicado" value="1" <?php echo !empty($comunicadoEmEdicao['destaque']) ? 'checked' : ''; ?>>
                                Exibir como notícia principal
                            </label>
                            <button type="submit"><?php echo $comunicadoEmEdicao ? 'Salvar alterações' : 'Publicar'; ?></button>
                        </form>
                        <?php if ($comunicadoEmEdicao): ?><a class="modal-cancel" href="index.php">Cancelar edição</a><?php endif; ?>
                        <div class="announcement-admin-list">
                            <h3 class="system-list-title">Comunicados publicados</h3>
                            <?php if (!$comunicados): ?>
                                <p class="announcement-empty">Nenhum comunicado publicado.</p>
                            <?php else: ?>
                                <?php foreach ($comunicados as $comunicado): ?>
                                    <div class="system-row">
                                        <div><strong><?php echo htmlspecialchars($comunicado['titulo'], ENT_QUOTES, 'UTF-8'); ?></strong><br><small><?php echo htmlspecialchars(ucfirst($comunicado['tipo']), ENT_QUOTES, 'UTF-8'); ?></small></div>
                                        <div class="system-actions">
                                            <a href="?editar_comunicado=<?php echo (int)$comunicado['id']; ?>">Editar</a>
                                            <form method="post" onsubmit="return confirm('Excluir este comunicado?');">
                                                <input type="hidden" name="acao_comunicado" value="excluir">
                                                <input type="hidden" name="id_comunicado" value="<?php echo (int)$comunicado['id']; ?>">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($dashboardCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                                <button type="submit">Excluir</button>
                                            </form>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php
        $featuredAnnouncement = null;
        $otherAnnouncements = [];
        $urgentAnnouncements = [];
        foreach ($comunicados as $comunicado) {
            if ($comunicado['tipo'] === 'urgente') {
                $urgentAnnouncements[] = $comunicado;
            } elseif ($featuredAnnouncement === null && (int)$comunicado['destaque'] === 1) {
                $featuredAnnouncement = $comunicado;
            } else {
                $otherAnnouncements[] = $comunicado;
            }
        }
        if ($featuredAnnouncement === null && $otherAnnouncements) {
            $featuredAnnouncement = array_shift($otherAnnouncements);
        }
        ?>

        <div class="dashboard-hybrid">
        <section id="sistemas" aria-labelledby="sistemasTitulo">
            <div class="module-toolbar">
                <h2 id="sistemasTitulo">Central de acesso rápido</h2>
                <input id="buscaSistemas" class="module-search" type="search" placeholder="Buscar sistema..." aria-label="Buscar sistema por nome ou descrição">
                <div class="module-filters" role="group" aria-label="Filtrar sistemas">
                    <button type="button" class="module-filter is-active" data-system-filter="all" aria-pressed="true">Todos</button>
                    <button type="button" class="module-filter" data-system-filter="favorites" aria-pressed="false">★ Favoritos</button>
                </div>
                <span id="systemFavoriteMessage" class="module-favorite-message" role="status" aria-live="polite" hidden></span>
            </div>
            <div class="modules-grid" id="gradeSistemas">
            <?php foreach ($sistemas as $sistema): ?>
                <?php
                $automaticStatus = $statusSistemas[(int)$sistema['id']] ?? ['status' => 'nao_configurado', 'http_status' => null, 'latency_ms' => null, 'checked_at' => null];
                $health = applyDashboardManualStatus($automaticStatus, $sistema['status_manual']);
                $healthStatus = $health['status'];
                $healthLabel = $healthLabels[$healthStatus] ?? 'Sem verificação';
                $updatedAt = strtotime((string)$sistema['atualizado_em']) ?: 0;
                $systemDisplayName = formatDashboardSystemName((string)$sistema['nome']);
                $moduleAccent = match ((string)$sistema['access_key']) {
                    'chamados_ti' => '#138a83',
                    'impressao_monitor' => '#138a83',
                    'conferencia_expedicao' => '#d87932',
                    'inv_programacao', 'ppc_monitor' => '#7562b5',
                    'solicitacao_rh' => '#3675bd',
                    'welcome_board' => '#a47a18',
                    default => '#2b73b8',
                };
                ?>
                <div class="module-item" data-system-id="<?php echo (int)$sistema['id']; ?>">
                    <button type="button" class="module-card" data-module-sample="true" aria-haspopup="dialog" aria-controls="sampleModuleDialog" style="--module-accent: <?php echo $moduleAccent; ?>" data-updated-at="<?php echo $updatedAt; ?>" data-search="<?php echo htmlspecialchars($systemDisplayName . ' ' . $sistema['descricao'], ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="module-header">
                            <div class="module-icon"><?php echo htmlspecialchars($sistema['icone'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div>
                                <div class="module-title"><?php echo htmlspecialchars($systemDisplayName, ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="module-status"><?php echo htmlspecialchars($sistema['descricao'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                    </button>
                    <?php if ($showDashboardSystemStatus): ?>
                        <button
                            type="button"
                            class="system-info-toggle"
                            aria-label="Ver status de <?php echo htmlspecialchars($systemDisplayName, ENT_QUOTES, 'UTF-8'); ?>"
                            aria-haspopup="dialog"
                            data-system-name="<?php echo htmlspecialchars($sistema['icone'] . ' ' . $systemDisplayName, ENT_QUOTES, 'UTF-8'); ?>"
                            data-system-description="<?php echo htmlspecialchars($sistema['descricao'], ENT_QUOTES, 'UTF-8'); ?>"
                            data-health-status="<?php echo htmlspecialchars($healthStatus, ENT_QUOTES, 'UTF-8'); ?>"
                            data-health-label="<?php echo htmlspecialchars($healthLabel, ENT_QUOTES, 'UTF-8'); ?>"
                            data-is-manual="<?php echo $health['is_manual'] ? '1' : '0'; ?>"
                            data-manual-note="<?php echo htmlspecialchars((string)($sistema['status_observacao'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                            data-automatic-label="<?php echo htmlspecialchars($healthLabels[$health['automatic_status']] ?? 'Sem verificação', ENT_QUOTES, 'UTF-8'); ?>"
                            data-checked-at="<?php echo $health['checked_at'] ? date('d/m/Y H:i:s', strtotime($health['checked_at'])) : ''; ?>"
                            data-http-status="<?php echo $health['http_status'] !== null ? (int)$health['http_status'] : ''; ?>"
                            data-latency-ms="<?php echo $health['latency_ms'] !== null ? (int)$health['latency_ms'] : ''; ?>"
                            title="Ver informações do status"
                        >i</button>
                    <?php endif; ?>
                    <button type="button" class="favorite-toggle" data-system-id="<?php echo (int)$sistema['id']; ?>" aria-pressed="<?php echo in_array((string)(int)$sistema['id'], $systemFavoriteIds, true) ? 'true' : 'false'; ?>" aria-label="<?php echo in_array((string)(int)$sistema['id'], $systemFavoriteIds, true) ? 'Remover ' : 'Adicionar '; ?><?php echo htmlspecialchars($systemDisplayName, ENT_QUOTES, 'UTF-8'); ?><?php echo in_array((string)(int)$sistema['id'], $systemFavoriteIds, true) ? ' dos' : ' aos'; ?> favoritos" title="Favoritar sistema"><?php echo in_array((string)(int)$sistema['id'], $systemFavoriteIds, true) ? '★' : '☆'; ?></button>
                </div>
            <?php endforeach; ?>
            </div>
            <p id="semResultadoBusca" class="empty-search">Nenhum sistema corresponde à busca.</p>
        </section>

        <?php if ($showDashboardSystemStatus): ?>
            <dialog id="systemStatusDialog" class="system-status-dialog" aria-labelledby="systemStatusTitle">
                <div class="system-status-dialog-header">
                    <div>
                        <h2 id="systemStatusTitle">Status do sistema</h2>
                        <p id="systemStatusDescription" class="system-status-dialog-description"></p>
                    </div>
                    <button type="button" class="system-status-close" aria-label="Fechar informações do status">&times;</button>
                </div>
                <div class="system-status-dialog-body">
                    <div class="system-status-current">
                        <span id="systemStatusIndicator" class="health-indicator" aria-hidden="true"></span>
                        <strong>Status atual</strong>
                        <span id="systemStatusLabel" class="health-label"></span>
                    </div>
                    <div class="system-status-detail" id="systemStatusSourceRow"><strong>Origem</strong><span id="systemStatusSource"></span></div>
                    <div class="system-status-detail" id="systemStatusCheckedRow"><strong>Última verificação</strong><span id="systemStatusChecked"></span></div>
                    <div class="system-status-detail" id="systemStatusHttpRow"><strong>Resposta automática</strong><span id="systemStatusHttp"></span></div>
                </div>
            </dialog>
        <?php endif; ?>

        <aside class="dashboard-sidebar" aria-label="Comunicados recentes">
        <section id="noticias" class="dashboard-section<?php echo !$comunicados && !$dashboardAnnouncementsReady ? ' dashboard-section-empty' : ''; ?>" aria-labelledby="noticiasTitulo">
            <div class="section-heading">
                <div>
                    <h2 id="noticiasTitulo">Notícias e comunicados</h2>
                    <?php if ($comunicados): ?><p>Informações publicadas pela administração do portal.</p><?php endif; ?>
                    <?php if (!$comunicados && $dashboardAnnouncementsReady): ?><p class="announcement-sample-note">Comunicados de referência; nenhum aviso representa uma ocorrência real.</p><?php endif; ?>
                </div>
                <?php if ($comunicados): ?>
                    <div class="announcement-heading-actions">
                        <button type="button" class="announcement-feed-control" id="announcementFeedControl" aria-controls="announcementFeed" aria-pressed="false">Pausar rolagem</button>
                        <button type="button" class="announcement-open-all" id="announcementOpenAll" aria-haspopup="dialog" aria-controls="announcementListDialog">Ver todos</button>
                    </div>
                <?php endif; ?>
            </div>
            <?php if (!$dashboardAnnouncementsReady): ?>
                <p class="announcement-empty">Não foi possível carregar os comunicados neste momento.</p>
            <?php elseif (!$comunicados): ?>
                <div class="announcement-sample-list" aria-label="Notícias e comunicados de referência">
                    <article class="announcement-item announcement-sample-item">
                        <div class="announcement-copy">
                            <span class="announcement-type sample">Amostra</span>
                            <h3>Atualização do painel</h3>
                            <p>Os indicadores exibidos são dados de referência e não estão conectados a sistemas corporativos.</p>
                        </div>
                    </article>
                    <article class="announcement-item announcement-sample-item">
                        <div class="announcement-copy">
                            <span class="announcement-type sample">Amostra</span>
                            <h3>Dica de segurança</h3>
                            <p>Mantenha seus dispositivos atualizados e use senhas fortes.</p>
                        </div>
                    </article>
                    <article class="announcement-item announcement-sample-item">
                        <div class="announcement-copy">
                            <span class="announcement-type sample">Amostra</span>
                            <h3>Manutenção programada</h3>
                            <p>Este exemplo de aviso operacional é fictício. Nenhuma manutenção real está agendada.</p>
                        </div>
                    </article>
                </div>
            <?php else: ?>
                <div class="announcement-ticker" id="announcementTicker" style="--ticker-duration: <?php echo max(28, count($comunicados) * 8); ?>s" role="region" aria-label="Notícias e comunicados em destaque">
                    <span class="announcement-ticker-label">Em destaque</span>
                    <div class="announcement-ticker-viewport">
                        <div class="announcement-ticker-track">
                            <?php for ($tickerCopy = 0; $tickerCopy < 2; $tickerCopy++): ?>
                                <div class="announcement-ticker-group"<?php echo $tickerCopy === 1 ? ' aria-hidden="true"' : ''; ?>>
                                    <?php foreach ($comunicados as $tickerAnnouncement): ?>
                                        <?php
                                        $tickerContent = trim(preg_replace('/\s+/', ' ', strip_tags((string)$tickerAnnouncement['conteudo'])));
                                        if (function_exists('mb_strimwidth')) {
                                            $tickerContent = mb_strimwidth($tickerContent, 0, 110, '…', 'UTF-8');
                                        } elseif (strlen($tickerContent) > 110) {
                                            $tickerContent = substr($tickerContent, 0, 107) . '...';
                                        }
                                        ?>
                                        <article class="announcement-ticker-item">
                                            <span class="announcement-type <?php echo htmlspecialchars($tickerAnnouncement['tipo'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($tickerAnnouncement['tipo'] === 'urgente' ? 'Urgente' : ucfirst($tickerAnnouncement['tipo']), ENT_QUOTES, 'UTF-8'); ?></span>
                                            <div class="announcement-ticker-copy">
                                                <strong><?php echo htmlspecialchars($tickerAnnouncement['titulo'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <span><?php echo htmlspecialchars($tickerContent, ENT_QUOTES, 'UTF-8'); ?></span>
                                            </div>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            <?php endfor; ?>
                        </div>
                    </div>
                    <button type="button" class="announcement-ticker-control" aria-label="Pausar animação dos comunicados" aria-pressed="false" title="Pausar animação">Ⅱ</button>
                </div>
                <div class="announcement-feed" id="announcementFeed" role="region" aria-label="Rolagem contínua de notícias e comunicados">
                    <div class="announcement-feed-track">
                        <div class="announcement-feed-cycle">
                <div class="urgent-announcements">
                    <?php foreach ($urgentAnnouncements as $comunicado): ?>
                        <article class="announcement-item<?php echo !empty($comunicado['anexos']) ? ' has-attachments' : ''; ?>" data-announcement-id="<?php echo (int)$comunicado['id']; ?>">
                            <div class="announcement-copy">
                                <span class="announcement-type urgente">Aviso urgente</span>
                                <h3><?php echo htmlspecialchars($comunicado['titulo'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                <p><?php echo nl2br(htmlspecialchars($comunicado['conteudo'], ENT_QUOTES, 'UTF-8')); ?></p>
                                <button type="button" class="announcement-read-more" aria-expanded="false">Ler comunicado</button>
                                <time datetime="<?php echo htmlspecialchars($comunicado['atualizado_em'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo date('d/m/Y H:i', strtotime($comunicado['atualizado_em'])); ?></time>
                            </div>
                            <?php if (!empty($comunicado['anexos'])): ?>
                                <div class="announcement-attachments" aria-label="Anexos">
                                    <?php foreach ($comunicado['anexos'] as $attachment): ?>
                                        <?php $attachmentUrl = 'dashboard_attachment.php?id=' . (int)$comunicado['id'] . '&file=' . rawurlencode($attachment['stored_name']); ?>
                                        <?php if (isDashboardAnnouncementPreviewable($attachment) && str_starts_with($attachment['mime'], 'image/')): ?>
                                            <a class="announcement-attachment-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="image" data-preview-url="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="<?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Visualizar <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <img src="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" alt="Prévia de <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                                                <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            </a>
                                        <?php elseif (($attachment['mime'] ?? '') === 'application/pdf'): ?>
                                            <a class="announcement-attachment-preview announcement-pdf-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="pdf" data-preview-url="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="PDF" aria-label="Visualizar PDF <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <span class="announcement-pdf-icon" aria-hidden="true">PDF</span>
                                                <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?> · Abrir prévia</span>
                                            </a>
                                        <?php else: ?>
                                            <a class="announcement-attachment-preview announcement-file-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="download" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="<?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Informações e download de <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <span class="announcement-file-icon" aria-hidden="true"><?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?></span>
                                                <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?> · Abrir arquivo</span>
                                            </a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
                <div class="announcements-layout">
                    <?php if ($featuredAnnouncement): ?>
                        <article class="announcement-feature<?php echo !empty($featuredAnnouncement['anexos']) ? ' has-attachments' : ''; ?>" data-announcement-id="<?php echo (int)$featuredAnnouncement['id']; ?>">
                            <div class="announcement-copy">
                                <span class="announcement-type <?php echo htmlspecialchars($featuredAnnouncement['tipo'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ucfirst($featuredAnnouncement['tipo']), ENT_QUOTES, 'UTF-8'); ?></span>
                                <h3><?php echo htmlspecialchars($featuredAnnouncement['titulo'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                <p><?php echo nl2br(htmlspecialchars($featuredAnnouncement['conteudo'], ENT_QUOTES, 'UTF-8')); ?></p>
                                <button type="button" class="announcement-read-more" aria-expanded="false">Ler comunicado</button>
                                <time datetime="<?php echo htmlspecialchars($featuredAnnouncement['atualizado_em'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo date('d/m/Y H:i', strtotime($featuredAnnouncement['atualizado_em'])); ?></time>
                            </div>
                            <?php if (!empty($featuredAnnouncement['anexos'])): ?>
                                <div class="announcement-attachments" aria-label="Anexos">
                                    <?php foreach ($featuredAnnouncement['anexos'] as $attachment): ?>
                                        <?php $attachmentUrl = 'dashboard_attachment.php?id=' . (int)$featuredAnnouncement['id'] . '&file=' . rawurlencode($attachment['stored_name']); ?>
                                        <?php if (isDashboardAnnouncementPreviewable($attachment) && str_starts_with($attachment['mime'], 'image/')): ?>
                                            <a class="announcement-attachment-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="image" data-preview-url="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="<?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Visualizar <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <img src="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" alt="Prévia de <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                                                <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            </a>
                                        <?php elseif (($attachment['mime'] ?? '') === 'application/pdf'): ?>
                                            <a class="announcement-attachment-preview announcement-pdf-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="pdf" data-preview-url="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="PDF" aria-label="Visualizar PDF <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <span class="announcement-pdf-icon" aria-hidden="true">PDF</span>
                                                <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?> · Abrir prévia</span>
                                            </a>
                                        <?php else: ?>
                                            <a class="announcement-attachment-preview announcement-file-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="download" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="<?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Informações e download de <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <span class="announcement-file-icon" aria-hidden="true"><?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?></span>
                                                <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?> · Abrir arquivo</span>
                                            </a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endif; ?>
                    <div class="announcement-list">
                        <?php foreach ($otherAnnouncements as $comunicado): ?>
                            <article class="announcement-item<?php echo !empty($comunicado['anexos']) ? ' has-attachments' : ''; ?>" data-announcement-id="<?php echo (int)$comunicado['id']; ?>">
                                <div class="announcement-copy">
                                    <span class="announcement-type <?php echo htmlspecialchars($comunicado['tipo'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ucfirst($comunicado['tipo']), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <h3><?php echo htmlspecialchars($comunicado['titulo'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                    <p><?php echo nl2br(htmlspecialchars($comunicado['conteudo'], ENT_QUOTES, 'UTF-8')); ?></p>
                                    <button type="button" class="announcement-read-more" aria-expanded="false">Ler comunicado</button>
                                    <time datetime="<?php echo htmlspecialchars($comunicado['atualizado_em'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo date('d/m/Y H:i', strtotime($comunicado['atualizado_em'])); ?></time>
                                </div>
                                <?php if (!empty($comunicado['anexos'])): ?>
                                    <div class="announcement-attachments" aria-label="Anexos">
                                        <?php foreach ($comunicado['anexos'] as $attachment): ?>
                                            <?php $attachmentUrl = 'dashboard_attachment.php?id=' . (int)$comunicado['id'] . '&file=' . rawurlencode($attachment['stored_name']); ?>
                                            <?php if (isDashboardAnnouncementPreviewable($attachment) && str_starts_with($attachment['mime'], 'image/')): ?>
                                                <a class="announcement-attachment-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="image" data-preview-url="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="<?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Visualizar <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    <img src="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" alt="Prévia de <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                                                    <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                </a>
                                            <?php elseif (($attachment['mime'] ?? '') === 'application/pdf'): ?>
                                                <a class="announcement-attachment-preview announcement-pdf-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="pdf" data-preview-url="<?php echo htmlspecialchars($attachmentUrl . '&preview=1', ENT_QUOTES, 'UTF-8'); ?>" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="PDF" aria-label="Visualizar PDF <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    <span class="announcement-pdf-icon" aria-hidden="true">PDF</span>
                                                    <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?> · Abrir prévia</span>
                                                </a>
                                            <?php else: ?>
                                                <a class="announcement-attachment-preview announcement-file-preview js-announcement-preview" href="<?php echo htmlspecialchars($attachmentUrl, ENT_QUOTES, 'UTF-8'); ?>" data-preview-kind="download" data-file-name="<?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>" data-file-type="<?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Informações e download de <?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    <span class="announcement-file-icon" aria-hidden="true"><?php echo htmlspecialchars(strtoupper(pathinfo($attachment['name'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8'); ?></span>
                                                    <span class="announcement-attachment-preview-name"><?php echo htmlspecialchars($attachment['name'], ENT_QUOTES, 'UTF-8'); ?> · Abrir arquivo</span>
                                                </a>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        </aside>
        </div>

        <?php if ($comunicados): ?>
            <dialog id="announcementListDialog" class="announcement-list-dialog" aria-labelledby="announcementListTitle">
                <div class="announcement-preview-shell">
                    <header class="announcement-preview-header">
                        <div class="announcement-preview-heading">
                            <strong id="announcementListTitle">Notícias e comunicados</strong>
                            <span><?php echo count($comunicados); ?> publicações</span>
                        </div>
                        <button type="button" class="announcement-preview-close" aria-label="Fechar notícias">&times;</button>
                    </header>
                    <div class="announcement-list-content" id="announcementListContent"></div>
                </div>
            </dialog>
        <?php endif; ?>

        <dialog id="sampleModuleDialog" class="sample-module-dialog" aria-labelledby="sampleModuleTitle">
            <div class="sample-module-shell">
                <span class="sample-module-eyebrow">Integração não configurada</span>
                <h2 id="sampleModuleTitle">Acesso indisponível</h2>
                <p id="sampleModuleMessage">O acesso a este sistema ainda não está configurado nesta Intranet. Solicite à equipe responsável a inclusão do endereço e das permissões.</p>
                <div class="sample-module-actions">
                    <button type="button" id="sampleModuleClose">Entendi</button>
                </div>
            </div>
        </dialog>

        <dialog id="announcementPreviewDialog" class="announcement-preview-dialog" aria-labelledby="announcementPreviewTitle">
            <div class="announcement-preview-shell">
                <header class="announcement-preview-header">
                    <div class="announcement-preview-heading">
                        <strong id="announcementPreviewTitle">Prévia do anexo</strong>
                        <span id="announcementPreviewType"></span>
                    </div>
                    <div class="announcement-preview-actions">
                        <a id="announcementPreviewDownload" class="announcement-preview-download" href="#" download>Baixar arquivo</a>
                        <button type="button" class="announcement-preview-close" aria-label="Fechar prévia">&times;</button>
                    </div>
                </header>
                <div id="announcementPreviewStage" class="announcement-preview-stage"></div>
            </div>
        </dialog>

    </div>
</body>
</html>

<script>
    // Variáveis de controle de sessão
    let verificarSessaoInterval;
    let countdownInterval;
    let tempoRestante = 0;
    let modalExibida = false;

    const safetyIndicator = document.querySelector('[data-safety-indicator="pending"]');
    const safetyIndicatorDescription = document.querySelector('[data-safety-indicator-description]');
    if (safetyIndicator && safetyIndicatorDescription) {
        fetch('safety_dashboard_indicators_api.php', {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' }
        })
        .then(async (response) => {
            const payload = await response.json();
            if (!response.ok || payload.success !== true) {
                throw new Error(payload.message || 'Não foi possível consultar as inspeções pendentes.');
            }
            const { pending, byStatus, generatedAt } = payload;
            if (
                !Number.isSafeInteger(pending) || pending < 0
                || !byStatus
                || !Number.isSafeInteger(byStatus.draft) || byStatus.draft < 0
                || !Number.isSafeInteger(byStatus.in_progress) || byStatus.in_progress < 0
                || pending !== byStatus.draft + byStatus.in_progress
            ) {
                throw new Error('A API retornou dados inválidos para as inspeções pendentes.');
            }

            safetyIndicator.textContent = pending.toLocaleString('pt-BR');
            const generatedDate = generatedAt ? new Date(generatedAt) : null;
            const updatedAt = generatedDate && !Number.isNaN(generatedDate.getTime())
                ? ' · atualizado às ' + generatedDate.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
                : '';
            const draftLabel = byStatus.draft === 1 ? 'rascunho' : 'rascunhos';
            safetyIndicatorDescription.textContent = byStatus.draft + ' ' + draftLabel + ' · '
                + byStatus.in_progress + ' em andamento' + updatedAt;
            safetyIndicatorDescription.dataset.state = 'ready';
        })
        .catch((error) => {
            safetyIndicator.textContent = '—';
            safetyIndicatorDescription.textContent = error instanceof Error && error.message
                ? error.message
                : 'Indicador indisponível no momento.';
            safetyIndicatorDescription.dataset.state = 'error';
            console.error('Falha ao carregar indicadores da Patrulha da Segurança:', error);
        });
    }

    const rhIndicatorValues = Array.from(document.querySelectorAll('[data-rh-indicator]'));
    if (rhIndicatorValues.length > 0) {
        fetch('rh_dashboard_indicators_api.php', {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' }
        })
        .then(async (response) => {
            const payload = await response.json();
            if (!response.ok || payload.success !== true) {
                throw new Error(payload.message || 'Não foi possível carregar os indicadores do RH.');
            }
            return payload;
        })
        .then((payload) => {
            const generatedAt = payload.generated_at ? new Date(payload.generated_at) : null;
            const updatedLabel = generatedAt && !Number.isNaN(generatedAt.getTime())
                ? 'Atualizado às ' + generatedAt.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
                : 'Dados atualizados agora';

            rhIndicatorValues.forEach((valueElement) => {
                const key = valueElement.dataset.rhIndicator;
                const value = payload.indicators?.[key];
                if (!Number.isSafeInteger(value) || value < 0) {
                    throw new Error('A API retornou um indicador do RH inválido.');
                }
                valueElement.textContent = value.toLocaleString('pt-BR');
                const description = document.querySelector('[data-rh-indicator-description="' + key + '"]');
                if (description) {
                    description.textContent = 'Em aprovação · ' + updatedLabel;
                    description.dataset.state = 'ready';
                }
            });
        })
        .catch((error) => {
            rhIndicatorValues.forEach((valueElement) => {
                valueElement.textContent = '—';
                const description = document.querySelector('[data-rh-indicator-description="' + valueElement.dataset.rhIndicator + '"]');
                if (description) {
                    description.textContent = 'Indicador indisponível no momento.';
                    description.dataset.state = 'error';
                }
            });
            console.error('Falha ao carregar indicadores do RH:', error);
        });
    }

    const ppcIndicator = document.querySelector('[data-ppc-indicator="ng_total"]');
    const ppcIndicatorDescription = document.querySelector('[data-ppc-indicator-description]');
    if (ppcIndicator && ppcIndicatorDescription) {
        fetch('ppc_dashboard_indicators_api.php', {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' }
        })
        .then(async (response) => {
            const payload = await response.json();
            if (!response.ok || payload.success !== true) {
                throw new Error(payload.message || 'Não foi possível carregar os indicadores do PPC Monitor.');
            }
            for (const key of ['ng_count', 'critical_count']) {
                if (!Number.isSafeInteger(payload[key]) || payload[key] < 0) {
                    throw new Error('A API retornou um indicador inválido do PPC Monitor.');
                }
            }
            const ngTotal = payload.ng_count + payload.critical_count;
            if (!Number.isSafeInteger(ngTotal)) {
                throw new Error('A soma de NG e críticos retornada pelo PPC Monitor é inválida.');
            }
            payload.ng_total = ngTotal;
            return payload;
        })
        .then((payload) => {
            ppcIndicator.textContent = payload.ng_total.toLocaleString('pt-BR');
            const generatedDate = payload.generated_at ? new Date(payload.generated_at) : null;
            const updatedAt = generatedDate && !Number.isNaN(generatedDate.getTime())
                ? 'Atualizado às ' + generatedDate.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
                : 'Dados atualizados agora';
            const criticalLabel = payload.critical_count === 1 ? 'crítico' : 'críticos';
            ppcIndicatorDescription.textContent = payload.ng_count + ' NG · '
                + payload.critical_count + ' ' + criticalLabel + ' · ' + updatedAt;
            ppcIndicatorDescription.dataset.state = 'ready';
        })
        .catch((error) => {
            ppcIndicator.textContent = '—';
            ppcIndicatorDescription.textContent = 'Indicador indisponível no momento.';
            ppcIndicatorDescription.dataset.state = 'error';
            console.error('Falha ao carregar indicadores do PPC Monitor:', error);
        });
    }

    // Função para renovar a sessão
    function renovarSessao() {
        // Desabilitar botão temporariamente
        const botao = event.target;
        botao.disabled = true;
        botao.textContent = 'Renovando...';
        
        // Faz uma requisição para renovar a sessão
        fetch('renovar_sessao.php', {
            method: 'GET',
            credentials: 'same-origin'
        }).then(response => response.json())
        .then(data => {
            if (data.success === true || data.status === 'renovado') {
                // Sucesso! Fechar modal
                document.getElementById('modalSessaoExpirada').style.display = 'none';
                modalExibida = false;
                tempoRestante = 0;
                
                // Resetar contador
                document.getElementById('countdownTimer').textContent = '120';
                
                // Restaurar botão
                botao.disabled = false;
                botao.textContent = 'Continuar Trabalhando';
                
                console.log('✓ Sessão renovada com sucesso!', data.mensagem);
                
                // Fazer uma verificação imediata após renovação
                setTimeout(() => {
                    verificarStatusSessao();
                }, 500);
            } else {
                // Sessão expirada, redirecionar para login
                console.warn('Falha ao renovar:', data.mensagem);
                window.location.href = 'intranet_login.php?timeout=true';
            }
        }).catch(error => {
            console.error('Erro ao renovar sessão:', error);
            // Restaurar botão
            botao.disabled = false;
            botao.textContent = 'Continuar Trabalhando';
            // Em caso de erro, redireciona para login com segurança
            window.location.href = 'intranet_login.php';
        });
    }

    // Função para iniciar contagem regressiva
    function iniciarContagem(tempo) {
        if (countdownInterval) {
            clearInterval(countdownInterval);
        }
        
        tempoRestante = tempo;
        document.getElementById('countdownTimer').textContent = tempoRestante;
        
        countdownInterval = setInterval(function() {
            tempoRestante--;
            document.getElementById('countdownTimer').textContent = tempoRestante;
            
            if (tempoRestante <= 0) {
                clearInterval(countdownInterval);
                // Sessão expirou, redirecionar para login
                window.location.href = 'intranet_login.php?timeout=true';
            }
        }, 1000);
    }

    // Função para verificar status da sessão a cada 30 segundos
    function verificarStatusSessao() {
        fetch('check_session_status.php', {
            method: 'GET',
            credentials: 'same-origin'
        })
        .then(response => response.json())
        .then(data => {
            if (data.status === 'expirando') {
                // Sessão expirando em breve
                if (!modalExibida) {
                    document.getElementById('modalSessaoExpirada').style.display = 'flex';
                    modalExibida = true;
                    iniciarContagem(data.tempo_restante);
                }
            } else if (data.status === 'ativo') {
                // Sessão está ativa, fechar modal se aberto
                if (modalExibida) {
                    document.getElementById('modalSessaoExpirada').style.display = 'none';
                    modalExibida = false;
                    if (countdownInterval) {
                        clearInterval(countdownInterval);
                    }
                }
            } else if (data.status === 'expirada') {
                // Sessão expirou
                window.location.href = 'intranet_login.php?timeout=true';
            }
        })
        .catch(error => console.error('Erro ao verificar sessão:', error));
    }

    // Atividades do usuário - atualizar último acesso
    function marcarAtividade() {
        // Fazer uma requisição APENAS para renovar o timeout (sem recarregar a página)
        fetch('renovar_sessao.php', {
            method: 'GET',
            credentials: 'same-origin'
        }).catch(error => {
            // Silenciosamente ignorar erros de fetch em background
            console.log('Atividade registrada (background)');
        });
    }

    // Detectar atividade do usuário (mouse, teclado, etc)
    document.addEventListener('mousemove', marcarAtividade);
    document.addEventListener('mousedown', marcarAtividade);
    document.addEventListener('keydown', marcarAtividade);
    document.addEventListener('scroll', marcarAtividade);
    document.addEventListener('touchmove', marcarAtividade);

    // Iniciar verificação de timeout a cada 30 segundos
    verificarSessaoInterval = setInterval(verificarStatusSessao, 30000);
    
    // Fazer verificação inicial
    verificarStatusSessao();

    // Limpar intervals quando deixar a página
    window.addEventListener('beforeunload', function() {
        if (verificarSessaoInterval) {
            clearInterval(verificarSessaoInterval);
        }
        if (countdownInterval) {
            clearInterval(countdownInterval);
        }
    });

    // Controle do menu de usuário (toggle + fechar ao clicar fora ou ESC)
    function abrirSistemasAdmin(focarLista) {
        const painel = document.getElementById('sistemasAdmin');
        if (painel) {
            painel.classList.add('open');
            document.body.style.overflow = 'hidden';
            const primeiroCampo = painel.querySelector('input:not([type="hidden"])');
            const lista = painel.querySelector('.system-list');
            if (focarLista && lista) {
                setTimeout(() => lista.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 50);
            } else if (primeiroCampo) {
                primeiroCampo.focus();
            }
        }
    }

    function fecharSistemasAdmin() {
        const painel = document.getElementById('sistemasAdmin');
        if (painel) {
            painel.classList.remove('open');
            sincronizarBloqueioRolagem();
        }
    }

    function abrirComunicadosAdmin() {
        const painel = document.getElementById('comunicadosAdmin');
        if (painel) {
            painel.classList.add('open');
            document.body.style.overflow = 'hidden';
            const primeiroCampo = painel.querySelector('input:not([type="hidden"])');
            if (primeiroCampo) primeiroCampo.focus();
        }
    }

    function fecharComunicadosAdmin() {
        const painel = document.getElementById('comunicadosAdmin');
        if (painel) {
            painel.classList.remove('open');
            sincronizarBloqueioRolagem();
        }
    }

    function sincronizarBloqueioRolagem() {
        document.body.style.overflow = document.querySelector('.admin-panel.open') ? 'hidden' : '';
    }

    function toggleUserMenu(event) {
        const dd = document.getElementById('userDropdown');
        if (!dd) return;
        dd.classList.toggle('active');
        event.stopPropagation();
    }

    document.addEventListener('click', function(e) {
        const userMenu = document.querySelector('.user-menu');
        const dd = document.getElementById('userDropdown');
        if (!userMenu || !dd) return;
        if (!userMenu.contains(e.target)) {
            dd.classList.remove('active');
        }
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            if (e.target instanceof Element && e.target.closest('#sistemasAdmin .system-form input:not([type="hidden"]), #sistemasAdmin .system-form select, #sistemasAdmin .system-form textarea')) {
                return;
            }
            const dd = document.getElementById('userDropdown');
            if (dd) dd.classList.remove('active');
            fecharSistemasAdmin();
            fecharComunicadosAdmin();
        }
    });

    document.querySelector('#sistemasAdmin .system-form')?.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && e.target instanceof HTMLInputElement) {
            e.preventDefault();
        }
    });

    document.getElementById('sistemasAdmin')?.addEventListener('click', function(e) {
        if (e.target === this) fecharSistemasAdmin();
    });
    document.getElementById('comunicadosAdmin')?.addEventListener('click', function(e) {
        if (e.target === this) fecharComunicadosAdmin();
    });

    const systemStatusDialog = document.getElementById('systemStatusDialog');
    if (systemStatusDialog) {
        const statusTitle = document.getElementById('systemStatusTitle');
        const statusDescription = document.getElementById('systemStatusDescription');
        const statusIndicator = document.getElementById('systemStatusIndicator');
        const statusLabel = document.getElementById('systemStatusLabel');
        const statusSource = document.getElementById('systemStatusSource');
        const statusChecked = document.getElementById('systemStatusChecked');
        const statusHttp = document.getElementById('systemStatusHttp');

        document.querySelectorAll('.system-info-toggle').forEach((button) => {
            button.addEventListener('click', () => {
                const status = button.dataset.healthStatus || 'nao_configurado';
                const isManual = button.dataset.isManual === '1';
                const checkedAt = button.dataset.checkedAt || '';
                const httpStatus = button.dataset.httpStatus || '';
                const latency = button.dataset.latencyMs || '';
                const manualNote = button.dataset.manualNote || '';

                statusTitle.textContent = 'Status: ' + (button.dataset.systemName || 'Sistema');
                statusDescription.textContent = button.dataset.systemDescription || '';
                statusIndicator.className = 'health-indicator health-' + status;
                statusLabel.className = 'health-label health-' + status;
                statusLabel.textContent = button.dataset.healthLabel || 'Sem verificação';
                statusSource.textContent = isManual
                    ? 'Definido manualmente' + (manualNote ? ' — ' + manualNote : '') + '. Status automático: ' + (button.dataset.automaticLabel || 'Sem verificação') + '.'
                    : 'Verificação HTTP automática.';
                statusChecked.textContent = checkedAt || 'Sem verificação automática registrada.';
                statusHttp.textContent = httpStatus
                    ? 'HTTP ' + httpStatus + (latency ? ' · ' + latency + ' ms' : '')
                    : 'Sem resposta HTTP registrada.';

                systemStatusDialog.showModal();
            });
        });

        systemStatusDialog.querySelector('.system-status-close')?.addEventListener('click', () => {
            systemStatusDialog.close();
        });
        systemStatusDialog.addEventListener('click', (event) => {
            if (event.target === systemStatusDialog) systemStatusDialog.close();
        });
    }

    document.querySelectorAll('.announcement-attachments').forEach((viewport, index) => {
        const attachments = Array.from(viewport.querySelectorAll('.announcement-attachment-preview'));
        if (attachments.length < 2) return;

        const gallery = document.createElement('div');
        gallery.className = 'announcement-gallery';
        gallery.setAttribute('role', 'group');
        gallery.setAttribute('aria-label', 'Galeria de anexos');
        const previousButton = document.createElement('button');
        previousButton.type = 'button';
        previousButton.className = 'announcement-gallery-button';
        previousButton.setAttribute('aria-label', 'Anexo anterior');
        previousButton.setAttribute('aria-controls', 'announcementAttachments' + index);
        previousButton.textContent = '‹';
        const nextButton = document.createElement('button');
        nextButton.type = 'button';
        nextButton.className = 'announcement-gallery-button';
        nextButton.setAttribute('aria-label', 'Próximo anexo');
        nextButton.setAttribute('aria-controls', 'announcementAttachments' + index);
        nextButton.textContent = '›';

        viewport.id = 'announcementAttachments' + index;
        viewport.parentNode.insertBefore(gallery, viewport);
        gallery.append(previousButton, viewport, nextButton);

        const updateButtons = () => {
            const maxScroll = viewport.scrollWidth - viewport.clientWidth;
            gallery.classList.toggle('is-overflowing', maxScroll > 1);
            previousButton.disabled = viewport.scrollLeft <= 1;
            nextButton.disabled = viewport.scrollLeft >= maxScroll - 1;
        };
        const scrollByCard = (direction) => {
            const firstCard = viewport.querySelector('.announcement-attachment-preview');
            const gap = parseFloat(getComputedStyle(viewport).columnGap) || 0;
            const distance = firstCard ? firstCard.getBoundingClientRect().width + gap : viewport.clientWidth;
            viewport.scrollBy({
                left: direction * distance,
                behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'
            });
        };

        previousButton.addEventListener('click', () => scrollByCard(-1));
        nextButton.addEventListener('click', () => scrollByCard(1));
        viewport.addEventListener('scroll', updateButtons, { passive: true });
        window.addEventListener('resize', updateButtons, { passive: true });

        let pointerStartX = 0;
        let scrollStartX = 0;
        let activePointerId = null;
        let dragged = false;
        let suppressClick = false;

        viewport.addEventListener('pointerdown', (event) => {
            if (event.pointerType !== 'mouse' || event.button !== 0) return;
            pointerStartX = event.clientX;
            scrollStartX = viewport.scrollLeft;
            activePointerId = event.pointerId;
            dragged = false;
        });
        window.addEventListener('pointermove', (event) => {
            if (activePointerId === null || event.pointerId !== activePointerId) return;
            const distance = event.clientX - pointerStartX;
            if (!dragged && Math.abs(distance) > 6) {
                dragged = true;
                viewport.classList.add('is-dragging');
            }
            if (dragged) viewport.scrollLeft = scrollStartX - distance;
        });
        const finishDrag = (event) => {
            if (activePointerId === null || event.pointerId !== activePointerId) return;
            activePointerId = null;
            viewport.classList.remove('is-dragging');
            if (dragged) {
                suppressClick = true;
                window.setTimeout(() => { suppressClick = false; }, 0);
            }
        };
        window.addEventListener('pointerup', finishDrag);
        window.addEventListener('pointercancel', finishDrag);
        viewport.addEventListener('click', (event) => {
            if (!suppressClick) return;
            event.preventDefault();
            event.stopPropagation();
        }, true);

        updateButtons();
    });

    const announcementListDialog = document.getElementById('announcementListDialog');
    const announcementOpenAll = document.getElementById('announcementOpenAll');
    const announcementListContent = document.getElementById('announcementListContent');
    if (announcementListDialog && announcementOpenAll && announcementListContent) {
        const announcementListClose = announcementListDialog.querySelector('.announcement-preview-close');
        announcementOpenAll.addEventListener('click', () => {
            const originalCycle = document.querySelector('#announcementFeed .announcement-feed-cycle:not([data-feed-copy="true"])');
            if (!originalCycle) return;

            const newsCopy = originalCycle.cloneNode(true);
            newsCopy.querySelectorAll('.announcement-gallery').forEach((gallery) => {
                const attachments = gallery.querySelector('.announcement-attachments');
                if (attachments) gallery.replaceWith(attachments);
                else gallery.remove();
            });
            newsCopy.querySelectorAll('[id]').forEach((element) => element.removeAttribute('id'));
            newsCopy.querySelectorAll('[aria-controls]').forEach((element) => element.removeAttribute('aria-controls'));
            announcementListContent.replaceChildren(newsCopy);
            announcementListDialog.showModal();
        });

        announcementListClose?.addEventListener('click', () => announcementListDialog.close());
        announcementListDialog.addEventListener('click', (event) => {
            if (event.target === announcementListDialog) announcementListDialog.close();
        });
    }

    const announcementPreviewDialog = document.getElementById('announcementPreviewDialog');
    if (announcementPreviewDialog) {
        const previewTitle = document.getElementById('announcementPreviewTitle');
        const previewType = document.getElementById('announcementPreviewType');
        const previewStage = document.getElementById('announcementPreviewStage');
        const previewDownload = document.getElementById('announcementPreviewDownload');
        const previewClose = announcementPreviewDialog.querySelector('.announcement-preview-close');

        document.addEventListener('click', (event) => {
            const link = event.target instanceof Element
                ? event.target.closest('.js-announcement-preview')
                : null;
            if (!link) return;

            event.preventDefault();
            const name = link.dataset.fileName || 'Anexo';
            const type = (link.dataset.fileType || 'ARQUIVO').toUpperCase();
            const kind = link.dataset.previewKind || 'download';
            const previewUrl = link.dataset.previewUrl || '';
            const downloadUrl = link.href;

            previewTitle.textContent = name;
            previewType.textContent = type + ' · Prévia protegida';
            previewDownload.href = downloadUrl;
            previewDownload.setAttribute('download', name);
            previewStage.replaceChildren();

            if (kind === 'image') {
                const image = document.createElement('img');
                image.className = 'announcement-preview-image';
                image.alt = 'Prévia de ' + name;
                image.src = previewUrl;
                image.addEventListener('error', () => {
                    const errorMessage = document.createElement('p');
                    errorMessage.className = 'announcement-preview-error';
                    errorMessage.textContent = 'Não foi possível carregar a imagem. Você ainda pode baixar o arquivo.';
                    previewStage.replaceChildren(errorMessage);
                }, { once: true });
                previewStage.appendChild(image);
            } else if (kind === 'pdf') {
                const frame = document.createElement('iframe');
                frame.className = 'announcement-preview-pdf';
                frame.title = 'Prévia do PDF ' + name;
                frame.loading = 'lazy';
                frame.src = previewUrl;
                previewStage.appendChild(frame);
            } else {
                const message = document.createElement('div');
                message.className = 'announcement-preview-unavailable';
                const icon = document.createElement('span');
                icon.className = 'announcement-file-icon';
                icon.setAttribute('aria-hidden', 'true');
                icon.textContent = type.slice(0, 8);
                const heading = document.createElement('strong');
                heading.textContent = name;
                const description = document.createElement('p');
                description.textContent = 'Este formato não pode ser exibido diretamente no navegador. Baixe o arquivo para abri-lo no aplicativo compatível.';
                message.append(icon, heading, description);
                previewStage.appendChild(message);
            }
            announcementPreviewDialog.showModal();
        });

        previewClose?.addEventListener('click', () => announcementPreviewDialog.close());
        announcementPreviewDialog.addEventListener('click', (event) => {
            if (event.target === announcementPreviewDialog) announcementPreviewDialog.close();
        });
        announcementPreviewDialog.addEventListener('close', () => {
            previewStage.replaceChildren();
        });
    }

    const announcementTicker = document.getElementById('announcementTicker');
    const announcementTickerControl = announcementTicker?.querySelector('.announcement-ticker-control');
    if (announcementTicker && announcementTickerControl) {
        const tickerViewport = announcementTicker.querySelector('.announcement-ticker-viewport');
        const tickerGroups = Array.from(announcementTicker.querySelectorAll('.announcement-ticker-group'));
        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
        const sizeTickerGroups = () => {
            if (!tickerViewport || reducedMotion.matches) {
                tickerGroups.forEach((group) => { group.style.minWidth = ''; });
                return;
            }
            const viewportWidth = Math.ceil(tickerViewport.getBoundingClientRect().width);
            tickerGroups.forEach((group) => { group.style.minWidth = viewportWidth + 'px'; });
        };
        sizeTickerGroups();
        window.addEventListener('resize', sizeTickerGroups, { passive: true });
        reducedMotion.addEventListener?.('change', sizeTickerGroups);

        announcementTickerControl.addEventListener('click', () => {
            const paused = announcementTicker.classList.toggle('is-paused');
            announcementTickerControl.setAttribute('aria-pressed', paused ? 'true' : 'false');
            announcementTickerControl.setAttribute('aria-label', paused ? 'Retomar animação dos comunicados' : 'Pausar animação dos comunicados');
            announcementTickerControl.title = paused ? 'Retomar animação' : 'Pausar animação';
            announcementTickerControl.textContent = paused ? '▶' : 'Ⅱ';
        });
    }

    const announcementFeed = document.getElementById('announcementFeed');
    const announcementFeedTrack = announcementFeed?.querySelector('.announcement-feed-track');
    const announcementFeedCycle = announcementFeedTrack?.querySelector('.announcement-feed-cycle');
    const announcementFeedControl = document.getElementById('announcementFeedControl');
    if (announcementFeed && announcementFeedTrack && announcementFeedCycle && announcementFeedControl) {
        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
        const smallScreen = window.matchMedia('(max-width: 900px)');
        const configureAnnouncementFeed = () => {
            announcementFeedTrack.querySelectorAll('.announcement-feed-cycle[data-feed-copy="true"]').forEach((copy) => copy.remove());
            announcementFeed.classList.remove('is-animated', 'is-paused');
            announcementFeedControl.hidden = true;
            if (announcementFeed.classList.contains('is-expanded')) return;

            const articleCount = announcementFeedCycle.querySelectorAll('.announcement-feature, .announcement-item').length;
            if (reducedMotion.matches || smallScreen.matches || articleCount < 2) return;

            const cycleHeight = announcementFeedCycle.getBoundingClientRect().height;
            const cycleGap = parseFloat(getComputedStyle(announcementFeedTrack).rowGap) || 0;
            const distance = cycleHeight + cycleGap;
            const viewportHeight = announcementFeed.clientHeight;
            if (distance <= 0 || viewportHeight <= 0) return;

            const copiesNeeded = Math.ceil(viewportHeight / distance);
            for (let index = 0; index < copiesNeeded; index++) {
                const copy = announcementFeedCycle.cloneNode(true);
                copy.dataset.feedCopy = 'true';
                copy.inert = true;
                copy.setAttribute('aria-hidden', 'true');
                copy.removeAttribute('id');
                copy.querySelectorAll('[id]').forEach((element) => element.removeAttribute('id'));
                copy.querySelectorAll('[aria-controls]').forEach((element) => element.removeAttribute('aria-controls'));
                announcementFeedTrack.appendChild(copy);
            }

            announcementFeed.style.setProperty('--announcement-feed-distance', distance + 'px');
            announcementFeed.style.setProperty('--announcement-feed-duration', Math.max(28, distance / 18) + 's');
            announcementFeed.classList.add('is-animated');
            announcementFeedControl.hidden = false;
        };

        announcementFeedControl.addEventListener('click', () => {
            const paused = announcementFeed.classList.toggle('is-paused');
            announcementFeedControl.setAttribute('aria-pressed', paused ? 'true' : 'false');
            announcementFeedControl.textContent = paused ? 'Retomar rolagem' : 'Pausar rolagem';
        });

        let feedResizeFrame = 0;
        const scheduleFeedConfiguration = () => {
            window.cancelAnimationFrame(feedResizeFrame);
            feedResizeFrame = window.requestAnimationFrame(configureAnnouncementFeed);
        };
        announcementFeed.addEventListener('click', (event) => {
            const button = event.target instanceof Element
                ? event.target.closest('.announcement-read-more')
                : null;
            if (!button) return;

            const article = button.closest('.announcement-feature, .announcement-item');
            if (!article) return;

            const expanded = article.classList.toggle('is-expanded');
            button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            button.textContent = expanded ? 'Mostrar menos' : 'Ler comunicado';

            if (expanded) {
                announcementFeed.classList.add('is-expanded');
                announcementFeed.classList.remove('is-animated', 'is-paused');
                announcementFeedTrack.querySelectorAll('.announcement-feed-cycle[data-feed-copy="true"]').forEach((copy) => copy.remove());
                announcementFeedControl.hidden = true;
                announcementFeedControl.setAttribute('aria-pressed', 'false');
                announcementFeedControl.textContent = 'Pausar rolagem';
                return;
            }

            const hasExpandedArticle = announcementFeedCycle.querySelector('.announcement-feature.is-expanded, .announcement-item.is-expanded');
            if (!hasExpandedArticle) {
                announcementFeed.classList.remove('is-expanded');
                scheduleFeedConfiguration();
            }
        });
        configureAnnouncementFeed();
        window.addEventListener('resize', scheduleFeedConfiguration, { passive: true });
        if ('ResizeObserver' in window) {
            new ResizeObserver(scheduleFeedConfiguration).observe(announcementFeedCycle);
        }
        reducedMotion.addEventListener?.('change', configureAnnouncementFeed);
        smallScreen.addEventListener?.('change', configureAnnouncementFeed);
    }

    sincronizarBloqueioRolagem();

    const sampleModuleDialog = document.getElementById('sampleModuleDialog');
    const sampleModuleMessage = document.getElementById('sampleModuleMessage');
    const sampleModuleClose = document.getElementById('sampleModuleClose');

    if (sampleModuleDialog && sampleModuleMessage && sampleModuleClose) {
        document.querySelectorAll('.module-card[data-module-sample="true"]').forEach((card) => {
            card.addEventListener('click', () => {
                const title = card.querySelector('.module-title')?.textContent?.trim() || 'Modulo';
                sampleModuleMessage.textContent = `O acesso a ${title} ainda não está configurado nesta Intranet. Solicite à equipe responsável a inclusão do endereço e das permissões.`;
                if (typeof sampleModuleDialog.showModal === 'function') {
                    sampleModuleDialog.showModal();
                }
            });
        });

        sampleModuleClose.addEventListener('click', () => sampleModuleDialog.close());
        sampleModuleDialog.addEventListener('click', (event) => {
            if (event.target === sampleModuleDialog) sampleModuleDialog.close();
        });
    }

    const gradeSistemas = document.getElementById('gradeSistemas');
    const buscaSistemas = document.getElementById('buscaSistemas');
    const semResultadoBusca = document.getElementById('semResultadoBusca');
    if (gradeSistemas && buscaSistemas) {
        const favoriteCsrfToken = <?php echo json_encode($dashboardCsrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const favoriteStorageKey = 'intranet-dashboard-favoritos-<?php echo (int)$_SESSION['user_id']; ?>';
        const favoritesMigrationKey = `${favoriteStorageKey}-migrated`;
        let favoritos = new Set(<?php echo json_encode($systemFavoriteIds, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>.map(String));
        const mensagemFavoritos = document.getElementById('systemFavoriteMessage');

        const itens = Array.from(gradeSistemas.querySelectorAll('.module-item'));
        const botoesFavorito = Array.from(gradeSistemas.querySelectorAll('.favorite-toggle'));
        const filtrosSistema = Array.from(document.querySelectorAll('[data-system-filter]'));
        let filtroSistemaAtivo = 'all';
        const normalizeSearchText = (value) => value
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLocaleLowerCase('pt-BR');
        const showFavoriteMessage = (message) => {
            if (!mensagemFavoritos) return;
            mensagemFavoritos.textContent = message;
            mensagemFavoritos.hidden = message === '';
        };
        const migrationPromise = (async () => {
            if (!<?php echo $systemFavoritesReady ? 'true' : 'false'; ?>) return;
            try {
                if (localStorage.getItem(favoritesMigrationKey) === 'true') return;
                const legacyFavorites = JSON.parse(localStorage.getItem(favoriteStorageKey) || '[]');
                if (!Array.isArray(legacyFavorites) || legacyFavorites.length === 0) {
                    localStorage.setItem(favoritesMigrationKey, 'true');
                    return;
                }
                const favoritesToMigrate = new Set([...favoritos, ...legacyFavorites.map(String)]);
                const body = new URLSearchParams({
                    acao_favorito_sistema: 'migrate',
                    csrf_token: favoriteCsrfToken,
                });
                favoritesToMigrate.forEach((id) => body.append('system_ids[]', id));
                const response = await fetch('index.php', { method: 'POST', body });
                const result = await response.json();
                if (!response.ok || !result.success || !Array.isArray(result.favorite_ids)) {
                    throw new Error(result.message || 'Não foi possível migrar os favoritos salvos anteriormente.');
                }
                favoritos = new Set(result.favorite_ids.map(String));
                localStorage.setItem(favoritesMigrationKey, 'true');
                atualizarFavoritos();
            } catch (error) {
                console.warn('Não foi possível sincronizar os favoritos antigos com a conta.', error);
            }
        })();
        function atualizarFavoritos() {
            botoesFavorito.forEach((botao) => {
                const id = botao.dataset.systemId;
                const favorito = favoritos.has(id);
                const nome = botao.closest('.module-item')?.querySelector('.module-title')?.textContent || 'sistema';
                botao.textContent = favorito ? '★' : '☆';
                botao.setAttribute('aria-pressed', favorito ? 'true' : 'false');
                botao.setAttribute('aria-label', (favorito ? 'Remover ' : 'Adicionar ') + nome + ' ' + (favorito ? 'dos' : 'aos') + ' favoritos');
            });

            itens.sort((a, b) => {
                const aFavorito = favoritos.has(a.dataset.systemId) ? 1 : 0;
                const bFavorito = favoritos.has(b.dataset.systemId) ? 1 : 0;
                if (aFavorito !== bFavorito) return bFavorito - aFavorito;
                const aAtualizado = Number(a.querySelector('.module-card')?.dataset.updatedAt || 0);
                const bAtualizado = Number(b.querySelector('.module-card')?.dataset.updatedAt || 0);
                return bAtualizado - aAtualizado;
            });
            itens.forEach((item) => gradeSistemas.appendChild(item));
            filtrarSistemas();
        }

        function filtrarSistemas() {
            const termo = normalizeSearchText(buscaSistemas.value.trim());
            let visiveis = 0;
            itens.forEach((item) => {
                const card = item.querySelector('.module-card');
                const textoBusca = normalizeSearchText(`${card?.dataset.search || ''} ${card?.textContent || ''}`);
                const correspondeBusca = textoBusca.includes(termo);
                const correspondeFiltro = filtroSistemaAtivo !== 'favorites' || favoritos.has(item.dataset.systemId);
                const corresponde = correspondeBusca && correspondeFiltro;
                item.hidden = !corresponde;
                if (corresponde) visiveis++;
            });
            if (semResultadoBusca) {
                semResultadoBusca.textContent = filtroSistemaAtivo === 'favorites'
                    ? 'Nenhum favorito corresponde à busca.'
                    : 'Nenhum sistema corresponde à busca.';
                semResultadoBusca.style.display = visiveis === 0 ? 'block' : 'none';
            }
        }

        filtrosSistema.forEach((botao) => {
            botao.addEventListener('click', () => {
                filtroSistemaAtivo = botao.dataset.systemFilter || 'all';
                filtrosSistema.forEach((filtro) => {
                    const ativo = filtro === botao;
                    filtro.classList.toggle('is-active', ativo);
                    filtro.setAttribute('aria-pressed', ativo ? 'true' : 'false');
                });
                filtrarSistemas();
            });
        });
        if (!<?php echo $systemFavoritesReady ? 'true' : 'false'; ?>) {
            showFavoriteMessage('Favoritos temporariamente indisponíveis. Atualize a página ou contate o suporte.');
            botoesFavorito.forEach((botao) => { botao.disabled = true; });
        }
        botoesFavorito.forEach((botao) => {
            botao.addEventListener('click', async () => {
                await migrationPromise;
                const id = botao.dataset.systemId;
                try {
                    const isFavorite = !favoritos.has(id);
                    const body = new URLSearchParams({
                        acao_favorito_sistema: 'toggle',
                        csrf_token: favoriteCsrfToken,
                        system_id: id,
                        favorite: isFavorite ? '1' : '0',
                    });
                    const response = await fetch('index.php', { method: 'POST', body });
                    const result = await response.json();
                    if (!response.ok || !result.success || !Array.isArray(result.favorite_ids)) {
                        throw new Error(result.message || 'Não foi possível salvar este favorito.');
                    }
                    favoritos = new Set(result.favorite_ids.map(String));
                    showFavoriteMessage('');
                    atualizarFavoritos();
                } catch (error) {
                    console.error('Não foi possível salvar os favoritos do dashboard.', error);
                    showFavoriteMessage(error.message || 'Não foi possível salvar seus favoritos. Tente novamente.');
                }
            });
        });
        buscaSistemas.addEventListener('input', filtrarSistemas);
        atualizarFavoritos();
    }
</script>
