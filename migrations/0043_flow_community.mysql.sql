-- Migration 0043: página da Comunidade VIP no fim do fluxo de ofertas (config em JSON + endereço /g/{slug}).
ALTER TABLE offer_flows ADD COLUMN community TEXT NULL;
ALTER TABLE offer_flows ADD COLUMN community_slug VARCHAR(40) NULL;
CREATE INDEX idx_offer_flows_community ON offer_flows (community_slug);
