# Relatório de implementação da Intranet

## Alteracoes realizadas

- README reestruturado para documentar arquitetura, autenticação, autorização,
  hierarquia, permissoes, banco de dados, instalacao e limitacoes.
- Configuração local centralizada em `.env` e `.env.example`.
- Credenciais locais configuráveis e senhas armazenadas com hash.
- Usuários locais de desenvolvimento criados para administrador, gestor, supervisor, RH,
  colaborador e perfil restrito.
- Rotas de RH migradas para implementacoes locais dentro do repositorio.
- Integracoes privadas desativadas por padrao.
- URLs internas, logotipo corporativo e logos externos removidos da interface
  principal.
- Logs, backups, EVTX e JSON de eventos removidos ou ignorados.
- Scripts ajustados para usar registros locais de referência.
- Avisos de sessao duplicada removidos nos modulos administrativos.
- Setup local ampliado com schemas necessarios a administracao.

## Funcionalidades preservadas

- Login por sessao.
- Controle por nivel e permissoes por modulo.
- Acesso individual por chave de sistema.
- Dashboard e comunicados.
- Administracao de usuarios.
- Módulos de RH com solicitações, aprovações e consultas.
- Catálogo configurado com 10 sistemas e 12 departamentos.
- Permissoes do modulo RH centralizadas em uma secao expandivel no modal
  de edicao de usuarios.
- Os cartões sem destino configurado informam que a integração ainda não está
  disponível.
- Temas e preferências.
- Testes PHPUnit e Playwright.

## Integrações não configuradas

- Diretorios corporativos de RH.
- APIs privadas de indicadores.
- Servicos SMTP corporativos.
- Sistemas externos monitorados por IP privado.
- Importacoes com nomes, e-mails e matriculas reais.

## Validacao

- Configuração local executada com sucesso.
- Login administrativo, comum e restrito testado.
- Pagina `admin_users.php` validada sem erros PHP.
- Usuario restrito recebeu redirecionamento ao acessar administracao.
- PHPUnit: 105 testes, 723 assertions, com 1 teste privado marcado como
  skip e 2 deprecacoes existentes.
- Arquivos operacionais e de acompanhamento interno foram excluídos do
  repositório.

## Publicacao

O arquivo `.env` permanece local e ignorado pelo Git. Os registros de referência
São registros locais de referência; configure contas e integrações operacionais antes de qualquer uso
operacional.
