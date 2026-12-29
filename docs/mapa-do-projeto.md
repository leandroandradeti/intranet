# Mapa do projeto

Aplicação PHP para centralizar acessos, administração interna e processos de
Recursos Humanos. Os adaptadores HTTP estão em `public/`, as implementações em
`app/Http/` e a configuração local fica em `.env` (não versionado). Dados de
referência são usados onde fontes locais ou integrações ainda não foram
configuradas.

## Componentes principais

| Caminho | Responsabilidade |
| --- | --- |
| `public/` | Adaptadores HTTP para login, dashboard, administração e processos internos. |
| `app/Http/Shared/` | Sessão, autenticação, autorização e funções compartilhadas. |
| `app/Http/Intranet/` | Dashboard e administração de usuários/permissões. |
| `app/Http/RecursosHumanos/` | Solicitações, consultas e aprovações de Recursos Humanos. |
| `includes/` | Configuração de ambiente, conexão ao banco e helpers reutilizados. |
| `shared/theme/` | Folha de estilos local para os temas da interface. |
| `scripts/` | Inicialização local, migrações e tarefas CLI. |
| `sql/` | Esquemas e migrações do banco da aplicação. |
| `tests/` | Testes PHPUnit e Playwright. |
| `qa/` | Configurações de testes de carga e análise dinâmica. |
| `data/private/`, `uploads/`, `logs/`, `backups/` | Pastas locais protegidas e não destinadas ao versionamento. |
| `docs/` | Arquitetura, instruções e decisões do projeto. |

O `.htaccess` mantém as URLs públicas e encaminha páginas PHP para os
adaptadores em `public/`. As pastas internas são bloqueadas para acesso HTTP
direto. O servidor local de desenvolvimento atende apenas arquivos estáticos
explicitamente permitidos e páginas PHP presentes em `public/`.

## Rotas principais

| Rota | Responsabilidade |
| --- | --- |
| `intranet_login.php`, `logout.php` | Autenticação e encerramento da sessão. |
| `index.php` | Dashboard, indicadores e comunicados. |
| `admin_users.php`, `permissoes.php` | Administração de usuários e permissões. |
| `modulo_rh.php`, `consultar_solicitacoes_rh.php` | Solicitações e consultas de RH. |
| `aprovar_solicitacoes_rh.php`, `relatorios_historico.php` | Aprovações e relatórios de RH. |

As demais rotas são adaptadores de suporte ou compatibilidade. Consulte os
arquivos em `public/` e `app/Http/` antes de adicionar ou publicar novos fluxos.

## Desenvolvimento local

Copie `.env.example` para `.env` e configure um banco descartável. O script
`scripts/setup_local.php` recria as tabelas da aplicação; execute-o apenas
depois de confirmar que o banco selecionado não contém dados a preservar.
Nunca inclua `.env`, dados operacionais, exports ou arquivos temporários no Git.

O cache do PHPUnit, os resultados do Playwright e os ambientes de dependências
são artefatos locais regeneráveis; os diretórios não versionados devem seguir
as regras de `.gitignore`.

## Como validar após alterações

1. `php -l` nos adaptadores e implementações PHP.
2. `vendor/bin/phpunit --configuration phpunit.xml.dist`.
3. `npm run test:e2e -- --list`; rodar E2E completo somente contra um ambiente e banco de QA.
4. Conferir os caminhos HTTP de login, dashboard, RH e APIs em Apache/XAMPP.
5. Não testar scripts mutáveis contra produção; verificar backup e autorização antes de qualquer operação administrativa.
