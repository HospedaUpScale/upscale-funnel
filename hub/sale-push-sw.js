self.addEventListener('push', event => {
  let sale;
  try { sale = event.data?.json(); } catch { return; }
  if (sale?.type !== 'upsell-paid' || !Number.isInteger(sale.orderId)) return;
  event.waitUntil(self.registration.showNotification('Nova venda de upsell', {
    body: 'Um pagamento foi confirmado. Confira a venda no Hub.',
    tag: 'upsell-paid-' + sale.orderId,
    data: {url: new URL('./', self.registration.scope).href}
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(self.clients.openWindow(new URL('./', self.registration.scope).href));
});
