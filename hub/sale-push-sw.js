self.addEventListener('push', event => {
  let sale;
  try { sale = event.data?.json(); } catch { return; }
  if (sale?.type !== 'upsell-paid' || !Number.isInteger(sale.orderId)) return;
  const value = Number.isFinite(sale.amount)
    ? sale.amount.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'}) : '';
  const title = (sale.simulated ? 'Teste · Venda aprovada' : 'Venda aprovada') + (value ? ' · ' + value : '');
  const detail = sale.deviceTest ? 'Exemplo de pagamento Pix de upsell.' :
    [sale.workspace, 'Pix de upsell', 'Pedido #' + sale.orderId].filter(Boolean).join(' · ');
  event.waitUntil(self.registration.showNotification(title, {
    body: detail,
    icon: new URL('upscale-blue-192.png', self.registration.scope).href,
    tag: sale.deviceTest ? 'teste-notificacao' : 'upsell-paid-' + sale.orderId,
    data: {url: new URL('./', self.registration.scope).href}
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(self.clients.openWindow(new URL('./', self.registration.scope).href));
});
