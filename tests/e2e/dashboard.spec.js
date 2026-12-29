const { test, expect } = require('./fixtures');

test.describe('Dashboard da intranet', () => {
  test('solicita senha em vez de CPF como credencial', async ({ request }) => {
    const response = await request.get('intranet_login.php');
    expect(response.ok()).toBe(true);
    const body = await response.text();
    expect(body).toContain('<label for="password">Senha</label>');
    expect(body).toContain('placeholder="Digite sua senha"');
  });

  test('não expõe arquivos internos pelo servidor local', async ({ request }) => {
    const responses = await Promise.all([
      request.get('scripts/dev-server.php'),
      request.get('.env'),
      request.get('sql/criar_tabelas_localizacao.sql'),
      request.get('%2e%2e%2fscripts/dev-server.php'),
      request.get('shared/theme/theme.css'),
    ]);

    expect(responses.map((response) => response.status())).toEqual([404, 404, 404, 404, 200]);
    expect(responses[4].headers()['content-type']).toContain('text/css');
  });

  test('mantém acessos não configurados no dashboard e abre somente o aviso', async ({ authenticatedPage }) => {
    const card = authenticatedPage.locator('.module-card').first();
    const title = (await card.locator('.module-title').textContent()).trim();
    const pageUrl = authenticatedPage.url();

    await card.click();

    const dialog = authenticatedPage.getByRole('dialog', { name: 'Acesso indisponível' });
    await expect(dialog).toBeVisible();
    await dialog.evaluate(async (element) => {
      await Promise.all(element.getAnimations().map((animation) => animation.finished));
    });
    const dialogBox = await dialog.boundingBox();
    const viewport = authenticatedPage.viewportSize();
    expect(dialogBox).not.toBeNull();
    expect(viewport).not.toBeNull();
    expect(dialogBox.x + dialogBox.width / 2).toBeCloseTo(viewport.width / 2, 0);
    expect(dialogBox.y + dialogBox.height / 2).toBeCloseTo(viewport.height / 2, 0);
    await expect(dialog).toHaveCSS('animation-name', 'sample-module-enter');
    await expect(dialog).toContainText(`O acesso a ${title} ainda não está configurado nesta Intranet.`);
    await expect(dialog).toContainText('Solicite à equipe responsável');
    await expect(dialog.getByRole('link')).toHaveCount(0);
    expect(authenticatedPage.url()).toBe(pageUrl);

    await dialog.getByRole('button', { name: 'Entendi' }).click();
    await expect(dialog).not.toBeVisible();
  });

  test('não mantém páginas próprias para acessos não configurados', async ({ request }) => {
    const moduleRoutes = [
      'chamados/',
      'ehs/',
      'impressao/',
      'ppc/',
      'programacao/',
      'welcome/',
      'consulta_expedicao.php',
      'modulo_expedicao.php',
      'modulo_expedicao_fornecedor.php',
    ];
    const responses = await Promise.all(moduleRoutes.map((route) => request.get(route)));

    expect(responses.map((response) => response.status())).toEqual(moduleRoutes.map(() => 404));
  });

  test('exibe os sistemas cadastrados', async ({ authenticatedPage }) => {
    await expect(authenticatedPage).toHaveTitle(/Painel de Controle - Intranet/);
    await expect(authenticatedPage.getByRole('heading', { name: 'INTRANET' })).toBeVisible();
    expect(await authenticatedPage.locator('.module-card').count()).toBeGreaterThan(0);
    const canSeeSystemStatus = process.env.QA_ADMIN === 'true' || process.env.QA_IT === 'true';
    await expect(authenticatedPage.locator('.system-info-toggle')).toHaveCount(
      canSeeSystemStatus ? await authenticatedPage.locator('.module-card').count() : 0
    );
    await expect(authenticatedPage.locator('#systemStatusDialog')).toHaveCount(canSeeSystemStatus ? 1 : 0);
    await expect(authenticatedPage.locator('.status-overview')).toHaveCount(0);
    await expect(authenticatedPage.locator('.indicator-card')).toHaveCount(
      await authenticatedPage.locator('.module-card').count()
    );
    await expect(authenticatedPage.getByRole('heading', { name: 'Notícias e comunicados' })).toBeVisible();
  });

  test('exibe indicadores fictícios compactos em cada sistema acessível', async ({ authenticatedPage }) => {
    const accordion = authenticatedPage.locator('.indicator-accordion');
    const indicatorCards = authenticatedPage.locator('.indicator-card');
    const badges = indicatorCards.locator('.indicator-card-subtitle');

    await expect(accordion).toBeVisible();
    expect(await accordion.evaluate((element) => element.open)).toBe(false);
    await accordion.locator('summary').click();
    await expect(indicatorCards.first()).toBeVisible();
    await expect(indicatorCards).toHaveCount(await authenticatedPage.locator('.module-card').count());
    for (const badge of await badges.all()) {
      await expect(badge).toHaveText('AMOSTRA');
    }

    const minimumHeight = await indicatorCards.first().evaluate((card) => (
      Number.parseFloat(getComputedStyle(card).minHeight)
    ));
    expect(minimumHeight).toBeLessThan(80);
  });

  test('exibe comunicados de referência quando não há publicações', async ({ authenticatedPage }) => {
    const publishedAnnouncements = authenticatedPage.locator(
      '#noticias .announcement-feature[data-announcement-id], #noticias .announcement-item[data-announcement-id]'
    );
    const sampleAnnouncements = authenticatedPage.locator('#noticias .announcement-sample-item');

    if (await publishedAnnouncements.count() > 0) {
      await expect(sampleAnnouncements).toHaveCount(0);
      return;
    }

    await expect(sampleAnnouncements).toHaveCount(3);
    await expect(authenticatedPage.locator('#noticias .announcement-sample-note')).toBeVisible();
    await expect(sampleAnnouncements.locator('.announcement-type')).toHaveText(['Amostra', 'Amostra', 'Amostra']);
  });

  test('informa que mudança de senha está indisponível', async ({ authenticatedPage }) => {
    await authenticatedPage.locator('.user-info').click();
    await authenticatedPage.getByRole('button', { name: /Mudar senha/ }).click();

    const dialog = authenticatedPage.getByRole('dialog', { name: /Alteração de senha/ });
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('não está habilitada nesta instalação');
    await dialog.getByRole('button', { name: 'Entendi' }).click();
    await expect(dialog).not.toBeVisible();
  });

  test('exibe o status detalhado no popup de informações do sistema', async ({ authenticatedPage }) => {
    test.skip(
      process.env.QA_ADMIN !== 'true' && process.env.QA_IT !== 'true',
      'Requer administrador ou usuário de TI configurado em QA.'
    );
    await authenticatedPage.locator('.system-info-toggle').first().click();
    const dialog = authenticatedPage.locator('#systemStatusDialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('.system-status-current')).toBeVisible();
    await dialog.getByRole('button', { name: 'Fechar informações do status' }).click();
    await expect(dialog).not.toBeVisible();
  });

  test('busca sem acentos e mantém favoritos entre recargas', async ({ authenticatedPage }) => {
    const card = authenticatedPage.locator('.module-card').first();
    const searchText = await card.locator('.module-title').textContent();
    const favorite = card.locator('xpath=..').locator('.favorite-toggle');

    if (await favorite.getAttribute('aria-pressed') !== 'true') await favorite.click();
    await expect(favorite).toHaveAttribute('aria-pressed', 'true');
    await authenticatedPage.reload();

    const refreshedCard = authenticatedPage.locator('.module-card').first();
    const refreshedFavorite = refreshedCard.locator('xpath=..').getByRole('button', { name: /Remover .* dos favoritos/ });
    await expect(refreshedFavorite).toHaveAttribute('aria-pressed', 'true');

    const searchTermWithoutAccents = searchText.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    await authenticatedPage.getByRole('searchbox', { name: 'Buscar sistema por nome ou descrição' }).fill(searchTermWithoutAccents);
    await expect(authenticatedPage.locator('.module-item:visible')).toHaveCount(1);
    await expect(authenticatedPage.locator('.module-item:visible .favorite-toggle')).toHaveAttribute('aria-pressed', 'true');
  });

  test('cartão de RH também informa quando o acesso não está configurado', async ({ authenticatedPage }) => {
    const rhCard = authenticatedPage.locator('.module-card').filter({ hasText: 'Recursos Humanos' });
    await expect(rhCard).toHaveAttribute('type', 'button');
    await expect(rhCard).toHaveAttribute('aria-haspopup', 'dialog');
    await expect(rhCard).not.toHaveAttribute('href');
  });

  test('administrador acessa o CRUD de sistemas sem mutar dados', async ({ authenticatedPage }) => {
    test.skip(process.env.QA_ADMIN !== 'true', 'Requer usuário administrador configurado em QA_ADMIN=true.');
    await authenticatedPage.getByRole('button', { name: 'Gerenciar sistemas' }).click();
    await expect(authenticatedPage.getByRole('heading', { name: 'Sistemas cadastrados' })).toBeVisible();
    await expect(authenticatedPage.getByRole('button', { name: 'Adicionar sistema' })).toBeVisible();
    await expect(authenticatedPage.getByRole('link', { name: 'Editar' }).first()).toBeVisible();
  });
});
