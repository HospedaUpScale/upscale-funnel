self.addEventListener('push', event => {
  let sale;
  try { sale = event.data?.json(); } catch { return; }
  if (sale?.type !== 'upsell-paid' || !Number.isInteger(sale.orderId)) return;
  const value = Number.isFinite(sale.amount)
    ? sale.amount.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'}) : '';
  const title = sale.simulated ? 'Teste · Venda realizada' : 'Venda realizada';
  const details = [];
  if (value) details.push('Valor da venda: ' + value);
  if (sale.workspace) details.push(sale.workspace);
  if (!sale.deviceTest) details.push('Pedido #' + sale.orderId);
  event.waitUntil(self.registration.showNotification(title, {
    body: [details[0], details.slice(1).join(' · ')].filter(Boolean).join('\n'),
    icon: new URL('upscale-blue-192.png', self.registration.scope).href,
    tag: sale.deviceTest ? 'teste-notificacao' : 'upsell-paid-' + sale.orderId,
    data: {url: new URL('./', self.registration.scope).href}
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(self.clients.openWindow(new URL('./', self.registration.scope).href));
});
