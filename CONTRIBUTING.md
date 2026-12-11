# Como contribuir com o upScale

## Documentação de integração (obrigatório)

A documentação que as plataformas de rifa usam é **`documentacao/API_UPSCALE.html`**, servida em
`https://upscalefunnel.site/documentacao/API_UPSCALE.html`. Ela é o contrato com os parceiros.

- Mudou um endereço, campo, cabeçalho, código de resposta ou regra de nova tentativa da API? **Atualize a doc no mesmo PR.**
- Nunca documente um endereço antes de ele existir no código e estar no ar.
- `tests/Integration/DocsContractTest.php` falha a suíte quando a doc cita endereço que não existe, campo que o código não devolve,
  ou quando somem as proteções do nginx. Se ele falhar, corrija a doc ou o código — não o teste.
- Guias por parceiro (Sorteamos, Incrível Tech, Conrado Tech) ficam nos documentos do Claude e devem seguir esta doc.
- Documentação interna (Markdown, `docs/`, `docs/legado/`) nunca é servida pelo site: o nginx bloqueia `*.md` e essas pastas.

## Regras gerais

1. PHP puro e JS puro, sem frameworks novos. Classes em `src/` (namespace `App\`), endpoints em `api/`.
2. Toda mudança de banco tem duas migrations (`NNNN_nome.mysql.sql` e `NNNN_nome.sqlite.sql`), só aditivas.
3. Toda query isolada por `workspace_id`.
4. Segredos só no Ambiente do EasyPanel.
5. Todo comportamento novo com teste; `php scripts/test.php` verde (há uma falha antiga conhecida em `MasterUsersAndWorkspacesTest`).
