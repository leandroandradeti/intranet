# Relatorio da Portfolio Edition

## Alteracoes realizadas

- README reestruturado para documentar arquitetura, autenticacao, autorizacao,
  hierarquia, permissoes, banco de dados, instalacao e limitacoes.
- Configuracao local centralizada em `.env` e `.env.example`.
- Credenciais demonstrativas configuraveis e senhas armazenadas com hash.
- Usuarios ficticios criados para administrador, gestor, supervisor, RH,
  colaborador e perfil restrito.
- Rotas de RH migradas para implementacoes locais dentro do repositorio.
- Integracoes privadas desativadas por padrao.
- URLs internas, logotipo corporativo e logos externos removidos da interface
  principal.
- Logs, backups, EVTX e JSON de eventos removidos ou ignorados.
- Scripts com dados reais substituidos por adaptadores demonstrativos seguros.
- Avisos de sessao duplicada removidos nos modulos administrativos.
- Setup local ampliado com schemas necessarios a administracao.

## Funcionalidades preservadas

- Login por sessao.
- Controle por nivel e permissoes por modulo.
- Acesso individual por chave de sistema.
- Dashboard e comunicados.
- Administracao de usuarios.
- Modulos RH demonstrativos.
- Catalogo restaurado com 10 sistemas e 12 departamentos demonstrativos.
- Permissoes do modulo RH centralizadas em uma secao expandivel no modal
  de edicao de usuarios.
- Os cartões de módulos demonstrativos abrem o modal informativo compartilhado.
- Temas e preferencias.
- Testes PHPUnit e Playwright.

## Integracoes removidas ou simuladas

- Diretorios corporativos de RH.
- APIs privadas de indicadores.
- Servicos SMTP corporativos.
- Sistemas externos monitorados por IP privado.
- Importacoes com nomes, e-mails e matriculas reais.

## Validacao

- Setup local executado com sucesso.
- Login administrativo, comum e restrito testado.
- Pagina `admin_users.php` validada sem erros PHP.
- Usuario restrito recebeu redirecionamento ao acessar administracao.
- PHPUnit: 105 testes, 723 assertions, com 1 teste privado marcado como
  skip e 2 deprecacoes existentes.
- Arquivos operacionais e de acompanhamento interno foram excluídos da edição de portfólio.

## Publicacao

O arquivo `.env` permanece local e ignorado pelo Git. A edição de portfólio usa
dados fictícios e não deve ser exposta com contas ou integrações de produção.
