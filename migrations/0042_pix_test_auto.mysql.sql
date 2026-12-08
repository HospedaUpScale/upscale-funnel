-- Migration 0042: Pix de teste com confirmação automática (segundos depois de gerar; NULL ou 0 = só pelo botão).
ALTER TABLE workspaces ADD COLUMN pix_test_auto_seconds INT NULL;
