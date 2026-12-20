const statusLabels = {
  PENDING: 'En attente',
  ACCEPTED: 'Acceptée',
  PREPARING: 'En préparation',
  READY: 'Prête à récupérer',
  COMPLETED: 'Terminée',
  CANCELLED: 'Annulée',
};
const escapeAccountHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));
const formatAccountPrice = (cents) => (Number(cents || 0) / 100).toFixed(2).replace('.', ',') + ' €';

async function loadAccount() {
  const { user } = await window.HKAuth.current();
  if (!user || user.role !== 'CUSTOMER') {
    location.href = 'login.html';
    return;
  }
  document.getElementById('accountName').textContent = user.first_name;
  document.getElementById('accountEmail').textContent = user.email;

  const response = await fetch('../api/customer_orders.php', { credentials: 'same-origin' });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(data.error || `Erreur HTTP ${response.status}`);
  const loyalty = data.loyalty;
  document.getElementById('orderStampCount').textContent = loyalty?.enabled
    ? `${loyalty.current_units} / ${loyalty.threshold}`
    : '—';
  document.getElementById('loyaltyProgress').textContent = loyalty?.enabled
    ? `${loyalty.earning_basis === 'ITEM' ? 'articles' : 'commandes'} · récompense : ${loyalty.reward_label}`
    : 'Programme actuellement inactif';
  const list = document.getElementById('customerOrders');
  list.innerHTML = data.orders.length ? data.orders.map((order) => `
    <article class="account-order">
      <div><strong>${escapeAccountHtml(order.order_number)}</strong><small>${new Date(String(order.created_at).replace(' ', 'T')).toLocaleString('fr-FR')}</small></div>
      <span class="status-pill status-${String(order.status).toLowerCase()}">${escapeAccountHtml(statusLabels[order.status] || order.status)}</span>
      <strong>${formatAccountPrice(order.total_cents)}</strong>
      <a class="btn btn-outline btn-small" href="track.html?order_number=${encodeURIComponent(order.order_number)}">Suivre</a>
    </article>
  `).join('') : '<p class="empty-state">Vos commandes connectées apparaîtront ici.</p>';
}

document.getElementById('logoutButton').addEventListener('click', async () => {
  const button = document.getElementById('logoutButton');
  button.disabled = true;
  try {
    await window.HKAuth.post({ action: 'logout' });
    location.href = 'index.html';
  } catch (error) {
    document.getElementById('accountError').textContent = error.message;
    button.disabled = false;
  }
});

loadAccount().catch((error) => {
  document.getElementById('accountError').textContent = error.message;
});
