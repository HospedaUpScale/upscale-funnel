# Armazenamento das imagens: proposta (D-30)

Hoje as imagens enviadas pelo painel ficam no disco do container (`uploads/`). Com mais de um container, a imagem
enviada por um não aparece no outro. Até a mudança ficar pronta, o site segue com **um container**.

## Recomendação: Cloudflare R2

| | Cloudflare R2 | Backblaze B2 | AWS S3 (EUA) |
|---|---|---|---|
| Guardar 1 GB por mês | US$ 0,0185 a partir de 2027 (hoje US$ 0,015); 10 GB grátis | US$ 0,00695 | cerca de US$ 0,023 |
| Entregar ao comprador | grátis | grátis até 3 vezes o volume guardado, depois US$ 0,01 por GB | cerca de US$ 0,09 por GB |
| Compatível com S3 | sim | sim | é o próprio |

Preços pesquisados em 17/12/2026, em dólar e sem impostos. O do R2 foi conferido na página oficial, que já anuncia o
aumento de 2027; os do B2 e da AWS vieram de busca e precisam ser conferidos se um deles for o escolhido. Não achei o preço da AWS em São Paulo, que costuma ser maior.
Fontes: [R2](https://developers.cloudflare.com/r2/pricing/), [B2](https://www.backblaze.com/cloud-storage/pricing),
[comparação B2 x S3](https://www.backblaze.com/cloud-storage/comparison/backblaze-vs-s3).

**Por quê:** aqui o peso está em entregar a imagem a muitos compradores, e o R2 não cobra entrega.

**Custo estimado:** com até 10 GB de imagens e 10 milhões de leituras por mês, US$ 0. Com 50 GB e 20 milhões de leituras,
cerca de US$ 4,34 por mês (40 GB x US$ 0,0185 + 10 milhões x US$ 0,36 por milhão). O tamanho atual de `uploads` na produção
não foi medido (`du -sh /var/www/html/uploads` no container mostra).

## Como vai funcionar

1. `api/admin/upload.php` grava no armazenamento em vez do disco, com a mesma validação de hoje.
2. O endereço continua `/uploads/arquivo`. O Nginx busca no armazenamento e guarda em cache, então nenhuma página,
   fatura ou e-mail já criado muda.
3. Uma rotina copia as imagens atuais, confere a quantidade e o tamanho, e o disco fica de reserva por 30 dias.
4. Sem as variáveis do armazenamento, tudo continua no disco, como hoje.
5. Depois de conferido na homologação, dá para subir mais containers do site (`APP_ROLE=web`).

O armazenamento protege contra perda do servidor, mas não contra apagar por engano: o backup do volume continua
necessário até haver cópia separada.

## O que falta

- **Lucas:** aprovar o provedor e criar a conta e o bucket (pede cartão). As chaves vão direto no EasyPanel.
- **Devs:** implementar os passos 1 a 4 e testar na homologação.
