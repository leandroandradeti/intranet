<?php
session_start();

// Verificar timeout de sessão
require_once(APP_ROOT . "/app/Http/Shared/check_session_timeout.php");

// Verificar se o usuário está autenticado
if (!isset($_SESSION["user_id"])) {
    header("Location: intranet_login.php");
    exit();
}

// Configurações de conexão
$conn = intranetDatabase();

if ($conn->connect_error) {
    die("Erro ao conectar ao banco de dados: " . $conn->connect_error);
}

$success_message = "";
$error_message = "";
$wmsCsrfToken = securityCsrfToken('wms_receipt_csrf');

// API para salvar recebimento (AJAX)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["api"])) {
    header('Content-Type: application/json');

    if (!securityValidateCsrfToken($_POST['csrf_token'] ?? null, 'wms_receipt_csrf')) {
        securityRejectInvalidCsrf();
    }
    
    if ($_POST["api"] == "salvar_recebimento") {
        $numero_nf = trim((string)($_POST["numero_nf"] ?? ""));
        $deposito_id = filter_input(INPUT_POST, "deposito_id", FILTER_VALIDATE_INT);
        $quantidade = filter_input(INPUT_POST, "quantidade", FILTER_VALIDATE_INT);
        $observacoes = trim((string)($_POST["observacoes"] ?? ""));
        
        // Validar se tem exatamente 44 dígitos
        if (strlen($numero_nf) != 44 || !ctype_digit($numero_nf)) {
            echo json_encode(["success" => false, "message" => "Etiqueta inválida! O código deve conter exatamente 44 dígitos."]);
            exit();
        }
        
        if (!empty($numero_nf) && $deposito_id !== false && $deposito_id !== null && $quantidade !== false && $quantidade !== null && $quantidade >= 1) {
            $sql = "INSERT INTO recebimento_wms (user_id, numero_etiqueta, deposito_id, quantidade, observacoes) VALUES (?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("isiis", $_SESSION["user_id"], $numero_nf, $deposito_id, $quantidade, $observacoes);
            
            if ($stmt->execute()) {
                echo json_encode(["success" => true, "message" => "Recebimento registrado com sucesso!"]);
            } else {
                error_log("WMS receipt could not be registered: " . $stmt->error);
                echo json_encode(["success" => false, "message" => "Não foi possível registrar o recebimento."]);
            }
            $stmt->close();
        } else {
            echo json_encode(["success" => false, "message" => "Por favor, preencha todos os campos obrigatórios."]);
        }
    }
    exit();
}

// Buscar depósitos
$depositos = [];
$sql = "SELECT id, codigo, nome FROM depositos WHERE ativo = 1 ORDER BY codigo";
$result = $conn->query($sql);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $depositos[] = $row;
    }
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Logística</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f5f5f5;
        }

        .navbar {
            background: linear-gradient(50deg, #014DA1 50%, #b8b9cd 100%);
            color: white;
            padding: 20px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        }

        .navbar-brand {
            font-size: 24px;
            font-weight: 600;
        }

        .navbar-menu {
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .btn-voltar {
            background: rgba(255, 255, 255, 0.2);
            color: white;
            padding: 8px 16px;
            border-radius: 5px;
            text-decoration: none;
            transition: 0.3s;
            border: none;
            cursor: pointer;
        }

        .btn-voltar:hover {
            background: rgba(255, 255, 255, 0.3);
        }

        .btn-logout {
            background: rgba(255, 51, 51, 0.8);
            color: white;
            padding: 8px 16px;
            border-radius: 5px;
            text-decoration: none;
            transition: 0.3s;
        }

        .btn-logout:hover {
            background: rgba(255, 51, 51, 1);
        }

        .container {
            max-width: 800px;
            margin: 20px auto;
            padding: 0 20px;
        }

        .header {
            background: white;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            margin-bottom: 30px;
            text-align: center;
        }

        .header h1 {
            color: #333;
            margin-bottom: 10px;
            font-size: 28px;
        }

        .header p {
            color: #666;
            font-size: 16px;
        }

        .form-card {
            background: white;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 25px;
        }

        label {
            display: block;
            margin-bottom: 10px;
            color: #333;
            font-weight: 600;
            font-size: 16px;
        }

        input[type="text"],
        input[type="number"],
        textarea,
        select {
            width: 100%;
            padding: 14px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-family: inherit;
            font-size: 16px;
            transition: all 0.3s;
        }

        input[type="text"]:focus,
        input[type="number"]:focus,
        textarea:focus,
        select:focus {
            outline: none;
            border-color: #014DA1;
            box-shadow: 0 0 0 3px rgba(60, 65, 145, 0.1);
        }

        input[type="number"] {
            text-align: center;
            font-size: 18px;
            font-weight: bold;
        }

        textarea {
            resize: vertical;
            min-height: 80px;
        }

        .btn-group {
            display: flex;
            gap: 10px;
            margin-top: 30px;
        }

        .btn-submit {
            flex: 1;
            padding: 14px 30px;
            background: #4CAF50;
            color: white;
            border: none;
            border-radius: 5px;
            font-weight: 600;
            font-size: 16px;
            cursor: pointer;
            transition: all 0.3s;
        }

        .btn-submit:hover {
            background: #45a049;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(76, 175, 80, 0.4);
        }

        .btn-limpar {
            padding: 14px 30px;
            background: #f44336;
            color: white;
            border: none;
            border-radius: 5px;
            font-weight: 600;
            font-size: 16px;
            cursor: pointer;
            transition: all 0.3s;
        }

        .btn-limpar:hover {
            background: #da190b;
            transform: translateY(-2px);
        }

        .alert {
            padding: 16px;
            border-radius: 5px;
            margin-bottom: 20px;
            animation: slideDown 0.3s ease-out;
            font-weight: 500;
        }

        .alert-success {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
        }

        .alert-error {
            background: #f8d7da;
            border: 1px solid #f5c6cb;
            color: #721c24;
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

        .info-box {
            background: #e3f2fd;
            border-left: 4px solid #2196F3;
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 3px;
            font-size: 14px;
            color: #0c3a75;
        }

        .info-box strong {
            display: block;
            margin-bottom: 5px;
        }

        @media (max-width: 768px) {
            .navbar {
                flex-direction: column;
                gap: 15px;
            }

            .navbar-menu {
                width: 100%;
                justify-content: space-between;
            }

            .container {
                max-width: 100%;
            }

            .header {
                padding: 20px;
            }

            .header h1 {
                font-size: 22px;
            }

            .form-card {
                padding: 20px;
            }

            input,
            select,
            textarea {
                font-size: 16px !important;
            }

            label {
                font-size: 14px;
            }

            .btn-group {
                flex-direction: column;
            }

            .btn-submit,
            .btn-limpar {
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <!-- Navbar -->
    <nav class="navbar">
        <div class="navbar-brand">
            📦 Logística
        </div>
        <div class="navbar-menu">
            <button class="btn-voltar" onclick="window.location.href='index.php';">← Voltar</button>
            <a href="intranet_login.php?logout=true" class="btn-logout">Sair</a>
        </div>
    </nav>

    <!-- Container Principal -->
    <div class="container">
        <div class="header">
            <h1>📱 Sistema de Recebimento</h1>
            <p>Interface otimizada para scanners Android</p>
        </div>

        <div class="form-card">
            <div class="info-box">
                <strong>ℹ️ Instruções:</strong>
                1. Selecione o Depósito de Destino<br>
                2. Digite a Quantidade<br>
                3. Escanear a NF (44 dígitos) - O registro será feito automaticamente
            </div>

            <form id="formRecebimento">
                <input type="hidden" name="csrf_token" id="csrf_token" value="<?php echo htmlspecialchars($wmsCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="form-group">
                    <label for="deposito_id">🏢 Depósito de Destino *</label>
                    <select id="deposito_id" name="deposito_id" required autofocus>
                        <option value="">-- Selecione o Depósito --</option>
                        <?php foreach ($depositos as $deposito): ?>
                            <option value="<?php echo htmlspecialchars($deposito['id']); ?>">
                                [<?php echo htmlspecialchars($deposito['codigo']); ?>] <?php echo htmlspecialchars($deposito['nome']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="quantidade">📦 Quantidade *</label>
                    <input 
                        type="number" 
                        id="quantidade" 
                        name="quantidade" 
                        min="1" 
                        placeholder="0" 
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="numero_nf">📍 Código da NF (44 dígitos) *</label>
                    <input 
                        type="text" 
                        id="numero_nf" 
                        name="numero_nf" 
                        placeholder="Escanear NF aqui..." 
                        maxlength="44"
                        inputmode="numeric"
                    >
                </div>

                <div id="alertContainer"></div>

                <div class="btn-group">
                    <button type="button" class="btn-limpar" onclick="limparFormulario()">🔄 Limpar Tudo</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // Elementos do formulário
        const deposito_id = document.getElementById('deposito_id');
        const quantidade = document.getElementById('quantidade');
        const numero_nf = document.getElementById('numero_nf');
        const alertContainer = document.getElementById('alertContainer');

        // Função para mostrar alerta
        function mostrarAlerta(mensagem, tipo) {
            alertContainer.innerHTML = '';
            const alert = document.createElement('div');
            alert.className = `alert alert-${tipo}`;
            alert.innerHTML = (tipo === 'success' ? '✓ ' : '✗ ') + mensagem;
            alertContainer.appendChild(alert);

            // Auto-remover após 4 segundos se for sucesso
            if (tipo === 'success') {
                setTimeout(() => {
                    alert.style.opacity = '0';
                    setTimeout(() => alert.remove(), 300);
                }, 4000);
            }
        }

        // Função para limpar o formulário
        function limparFormulario() {
            document.getElementById('formRecebimento').reset();
            alertContainer.innerHTML = '';
            deposito_id.focus();
        }

        // Listener para o campo de NF
        numero_nf.addEventListener('input', function() {
            // Remover caracteres que não são dígitos
            this.value = this.value.replace(/[^0-9]/g, '');
            
            // Se tiver 44 dígitos, validar e enviar automaticamente
            if (this.value.length === 44) {
                setTimeout(() => validarESubmeter(), 100);
            } else if (this.value.length > 0) {
                // Mostrar quantos dígitos faltam
                alertContainer.innerHTML = '';
            }
        });

        // Listener para Enter no campo de NF
        numero_nf.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (this.value.length !== 44) {
                    mostrarAlerta('Código de barras fora do padrão! Digite exatamente 44 dígitos.', 'error');
                    this.value = '';
                    this.focus();
                } else {
                    validarESubmeter();
                }
            }
        });

        // Função para validar e enviar
        function validarESubmeter() {
            // Validar campos obrigatórios
            if (!deposito_id.value) {
                mostrarAlerta('Selecione um Depósito!', 'error');
                deposito_id.focus();
                return;
            }

            if (!quantidade.value || quantidade.value < 1) {
                mostrarAlerta('Digite uma Quantidade válida!', 'error');
                quantidade.focus();
                return;
            }

            if (numero_nf.value.length !== 44) {
                mostrarAlerta('Código de barras fora do padrão! Digite exatamente 44 dígitos.', 'error');
                numero_nf.value = '';
                numero_nf.focus();
                return;
            }

            // Se chegou aqui, enviar
            const formData = new FormData();
            formData.append('api', 'salvar_recebimento');
            formData.append('numero_nf', numero_nf.value);
            formData.append('deposito_id', deposito_id.value);
            formData.append('quantidade', quantidade.value);
            formData.append('csrf_token', document.getElementById('csrf_token').value);

            fetch('', {
                method: 'POST',
                headers: { 'Accept': 'application/json' },
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    mostrarAlerta(data.message, 'success');
                    
                    // Limpar campos e retornar foco
                    document.getElementById('formRecebimento').reset();
                    numero_nf.value = '';
                    quantidade.value = '';
                    
                    // Foco para próximo scan
                    setTimeout(() => {
                        numero_nf.focus();
                    }, 500);
                } else {
                    mostrarAlerta(data.message, 'error');
                    numero_nf.value = '';
                    numero_nf.focus();
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                mostrarAlerta('Erro ao processar a solicitação.', 'error');
                numero_nf.value = '';
                numero_nf.focus();
            });
        }

        // Focar no campo de depósito ao carregar
        window.addEventListener('load', function() {
            deposito_id.focus();
        });
    </script>
</body>
</html>
