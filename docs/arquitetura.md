# Arquitetura e organização do projeto

## Diagnóstico

O projeto é uma aplicação PHP server-rendered, executada no Apache ou no servidor local. Não há framework PHP ou build de frontend. Os caminhos públicos são preservados por regras no `.htaccess` da raiz, que encaminham as requisições para pequenos adaptadores em `public/`; estes carregam as implementações organizadas em `app/Http/`.

Há dois sistemas lógicos no mesmo deploy:

1. **Intranet**: login, sessão, dashboard, catálogo de sistemas, comunicados, administração de usuários e controles de acesso.
2. **Recursos Humanos**: formulários de solicitações, consulta, aprovação, relatórios e apoio à sincronização/cadastro de funcionários.

As áreas compartilham o runtime PHP e a sessão. A configuração do banco é local e carregada de `.env`; os fluxos de RH usam registros locais de referência quando não há fontes operacionais configuradas. `includes/` contém helpers reutilizados, mas páginas de negócio extensas ainda concentram apresentação, acesso a dados e regras de fluxo na mesma unidade. `modulo_rh.php`, `admin_users.php`, `index.php` e páginas de consulta/aprovação estão entre os arquivos maiores.

## Organização existente por responsabilidade

| Caminho | Responsabilidade atual |
| --- | --- |
| Raiz (`.htaccess`) | Reescreve os caminhos públicos PHP antigos para os adaptadores em `public/`. |
| `public/` | Adaptadores HTTP de compatibilidade; o acesso direto à pasta física é negado. |
| `app/Http/Shared/` | Implementações compartilhadas de autenticação, sessão, autorização e APIs comuns. |
| `app/Http/Intranet/` | Implementações do dashboard e administração da Intranet. |
| `app/Http/RecursosHumanos/` | Implementações do fluxo de solicitações de RH. |
| `app/Http/Legado/` | Implementações legadas ainda presentes no código. |
| `app/bootstrap.php` | Define `APP_ROOT` e mantém o diretório de trabalho na raiz para compatibilidade dos caminhos legados. |
| `includes/` | Helpers compartilhados de autorização, acesso a sistemas, dashboard, origem de funcionários, protocolo e histórico. |
| `scripts/` | Importação, migração, manutenção e diagnóstico executados operacionalmente. |
| `sql/` | Criação de tabelas, seeds e migrações; consultas pontuais ficam em `sql/diagnostics/`. |
| `tests/Unit/`, `tests/e2e/` | Testes PHPUnit de regras/helpers e testes Playwright concentrados no dashboard. |
| `qa/` | Configurações de k6 e OWASP ZAP. |
| `data/private/` | CSV e planilha de importação locais; ignorados pelo Git e protegidos contra acesso HTTP. |
| `shared/theme/` | Folha de estilos local para as preferências de tema. |
| `docs/` | Arquitetura, QA, controles de segurança e fluxos de negócio. |
| `uploads/`, `logs/`, `backups/` | Dados operacionais que precisam de acesso restrito e política de retenção. |
| `vendor/`, `node_modules/` | Dependências instaladas pelo Composer e npm; não são código-fonte do produto. |

Arquivos na raiz como `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `phpunit.xml.dist`, `playwright.config.js`, `.env.example` e `.gitignore` são configurações reconhecidas por padrão pelas respectivas ferramentas ou usadas no fluxo atual. Mantê-los na raiz evita opções de CLI desnecessárias e caminhos de configuração customizados.

## Problemas de organização e manutenção

- As rotas públicas mantêm seus nomes antigos por rewrite Apache; os adaptadores em `public/` devem ser preservados enquanto clientes usarem essas URLs.
- As páginas principais são monolíticas e misturam UI, autorização, acesso ao banco e fluxo de negócio, dificultando testes unitários e evolução isolada.
- As áreas funcionais compartilham recursos; páginas extensas ainda concentram apresentação, banco e regras de negócio.
- A configuração do banco é centralizada em `includes/AppConfig.php` e carregada de `.env`.
- Os testes existentes cobrem helpers e sintaxe PHP; Playwright cobre principalmente o dashboard. Não há evidência nesta suíte de regressão completa do ciclo de RH.
- As páginas de negócio mais antigas ainda são monolíticas e misturam UI, autorização, acesso ao banco e regras de negócio; organizar arquivos não as transforma, por si só, em Clean Architecture.
- A tela de login legada `loginlogsystem.php` foi removida; a autenticação disponível usa somente hashes de senha.
- Pastas de dependências e resultados de testes são artefatos locais gerados, não código versionado do produto.

## Decisões desta reorganização

- Documentação de QA e arquitetura está agrupada em `docs/`; SQL pontual fica em `sql/diagnostics/`.
- Scripts operacionais e importadores CLI estão agrupados em `scripts/`.
- CSVs/planilhas locais estão em `data/private/`, ignorados pelo Git e bloqueados para HTTP.
- A folha de estilos do tema fica em `shared/theme/`.
- As implementações HTTP estão em `app/Http/{Shared,Intranet,RecursosHumanos,Legado}/`, com adaptadores em `public/`.
- O `.htaccess` da raiz reescreve os caminhos públicos antigos para `public/`; o `.htaccess` dessa pasta bloqueia acesso direto, enquanto permite requisições encaminhadas internamente pelo Apache.
- `app/`, `scripts/`, `sql/` e `public/` têm regras Apache contra acesso HTTP direto às implementações, ferramentas e caminhos físicos dos adaptadores.
- [docs/mapa-do-projeto.md](mapa-do-projeto.md) documenta as rotas, pastas locais, configurações e decisões de compatibilidade.
- PHPUnit valida sintaxe de adaptadores/implementações e verifica que cada rota pública possui um destino existente.
- Configurações padrão do Composer, PHPUnit, npm e Playwright permanecem na raiz, onde as ferramentas já as procuram.
- Cache PHPUnit e bytecode Python gerados são ignorados/removidos; ambientes instalados (`vendor/`, `node_modules/`, `.venv/`) não foram movidos.

## Estrutura atual após a reorganização

```text
intranet/
├── app/
│   ├── bootstrap.php               # APP_ROOT e compatibilidade de paths legados
│   ├── Http/
│   │   ├── Shared/                 # Implementações de rotas compartilhadas
│   │   ├── Intranet/               # Dashboard e administração
│   │   ├── RecursosHumanos/        # Solicitações, aprovação, consulta e relatórios
│   │   └── Legado/                 # Implementações legadas ainda presentes
│   └── .htaccess                   # Nega acesso HTTP direto às implementações
├── .htaccess                       # Mantém os caminhos públicos PHP via mod_rewrite
├── public/                         # Adaptadores HTTP; nomes públicos antigos preservados
├── includes/                       # Helpers compartilhados ainda usados pelas páginas
├── scripts/                        # Operação e migrações executáveis
│   └── imports/                    # Importadores CLI
├── sql/                            # DDL, seeds e migrações versionadas
├── tests/
│   ├── Unit/
│   └── e2e/
├── qa/                             # k6 e ZAP
├── docs/                           # Arquitetura, QA e documentação do produto
├── shared/theme/                   # Folha de estilos local
├── data/private/                   # Importações locais, não publicadas
├── uploads/                         # Armazenamento privado; fora do acesso HTTP direto
├── logs/                            # Logs operacionais protegidos
└── backups/                         # Diretório local de dados protegido
```

O Apache encaminha as URLs PHP existentes aos adaptadores de `public/`; estes carregam `app/bootstrap.php` e incluem uma implementação por domínio. O bootstrap define `APP_ROOT` para que requires, uploads, CSVs e demais caminhos filesystem das páginas legadas continuem relativos à raiz original. A URL do navegador não muda. `public/.htaccess` e `app/.htaccess` negam acesso direto às pastas físicas; a raiz bloqueia arquivos e diretórios internos.

Esta é uma primeira organização do limite HTTP, não uma Clean Architecture completa. O conteúdo de páginas pode continuar monolítico. A extração de domínio, aplicação, infraestrutura e views deve ser gradual, precedida de testes de caracterização, sem adicionar framework ou dependências por padrão.

## Sequência recomendada para evolução

1. Mapear consumidores de cada rota: dashboard, formulários, URLs persistidas, jobs, ferramentas e integrações externas.
2. Criar testes de caracterização para autenticação, criação/consulta/aprovação de cada tipo de solicitação e permissões.
3. Extrair primeiro helpers puros e serviços de domínio para `app/Shared`, `app/Intranet` e `app/RecursosHumanos`, preservando os adaptadores PHP atuais.
4. Centralizar a configuração do banco de forma compatível com XAMPP e deployment, sem colocar credenciais em `.env.example` ou no código.
5. Migrar os documentos do banco e artefatos privados para locais fora do document root, após validar backups, permissões e rotina de deploy.
6. Só introduzir um front controller ou alterar URLs quando Apache, redirects, cartões cadastrados e integrações tiverem plano de migração e cobertura de regressão.

## Validação disponível

Consulte [qa.md](qa.md) para os comandos de PHPUnit, Playwright, k6 e OWASP ZAP. Os testes mutáveis devem apontar apenas para banco e contas de QA. O workflow CI instala PHP 8.2, `mysqli` e `mbstring`; ausência local de extensões necessárias impede que PHPUnit seja executado, mas não justifica alterar as dependências do projeto.
