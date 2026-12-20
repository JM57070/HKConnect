const API_BASE = '../api';
const RESTAURANT = 'hk-doner';
const STATUS_LABELS = {
  PENDING: 'À accepter',
  ACCEPTED: 'Acceptée',
  PREPARING: 'En préparation',
  READY: 'Prête',
  COMPLETED: 'Terminée',
  CANCELLED: 'Annulée',
};

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));
const eur = (cents) => (Number(cents || 0) / 100).toFixed(2).replace('.', ',') + ' €';
let busy = false;
let csrfToken = '';

async function requestJson(url, options) {
  const response = await fetch(url, options);
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = new Error(data.error || `Erreur HTTP ${response.status}`);
    error.status = response.status;
    throw error;
  }
  return data;
}

async function verifyKitchenSession() {
  const { user, csrf_token: token } = await window.HKAuth.current();
  if (!user || user.role !== 'RESTAURANT') {
    location.replace('login.html?role=restaurant');
    return false;
  }
  csrfToken = token;
  return true;
}

function showKitchenNotice(message, isError = false) {
  const notice = document.getElementById('kitchenNotice');
  notice.textContent = message;
  notice.classList.toggle('error', isError);
  notice.hidden = false;
  window.clearTimeout(showKitchenNotice.timeout);
  showKitchenNotice.timeout = window.setTimeout(() => { notice.hidden = true; }, 7000);
}

function formatTime(value) {
  if (!value) return 'Heure à définir';
  const date = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? 'Heure à définir' : date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
}

function renderOrders(orders) {
  const board = document.getElementById('ordersBoard');
  if (!orders.length) {
    board.innerHTML = '<div class="empty-state"><strong>Aucune commande en cours</strong><span>Les nouvelles commandes apparaîtront ici.</span></div>';
    return;
  }
  board.innerHTML = orders.map((order) => {
    const status = String(order.status);
    const next = { PENDING: 'ACCEPTED', ACCEPTED: 'PREPARING', PREPARING: 'READY', READY: 'COMPLETED' }[status];
    const nextLabel = { ACCEPTED: 'Accepter', PREPARING: 'Commencer', READY: 'Marquer prête', COMPLETED: 'Terminer' }[next];
    return `
      <article class="order-card ${status === 'PENDING' ? 'order-pending' : ''}">
        <div class="order-card-heading">
          <div><p class="eyebrow">${escapeHtml(order.order_number)}</p><h2>${escapeHtml(order.customer_first_name || 'Client')}</h2></div>
          <span class="status-pill status-${status.toLowerCase()}">${escapeHtml(STATUS_LABELS[status] || status)}</span>
        </div>
        <div class="order-meta">
          <span>${order.fulfillment_type === 'SUR_PLACE' ? `Sur place${order.table_label ? ` · ${escapeHtml(order.table_label)}` : ''}` : escapeHtml(({ A_EMPORTER: 'À emporter', LIVRAISON_BIENTOT: 'Livraison' })[order.fulfillment_type] || order.fulfillment_type)}</span>
          ${order.customer_phone_masked ? `<span>Tél. ${escapeHtml(order.customer_phone_masked)}</span>` : ''}
          <span>Prévue : <strong>${formatTime(order.promised_at)}</strong></span>
          ${Number(order.total_adjustment_minutes) ? `<span>Décalage total : +${Number(order.total_adjustment_minutes)} min</span>` : ''}
        </div>
        <ul class="kitchen-items">${(order.items || []).map((item) => `
          <li><span><strong>${Number(item.quantity)}×</strong> ${escapeHtml(item.name)}
            ${(item.options || []).map((option) => `<small>${escapeHtml(option.name)}</small>`).join('')}</span>
            <span>${eur(Number(item.unit_price_cents) * Number(item.quantity))}</span></li>
        `).join('')}</ul>
        <div class="order-card-bottom"><strong>${eur(order.total_cents)}</strong><div class="order-actions">
          ${next ? `<button class="btn ${status === 'PENDING' ? 'btn-gold' : 'btn-outline'} btn-small" data-status="${next}" data-order="${Number(order.id)}">${nextLabel}</button>` : ''}
          ${['ACCEPTED', 'PREPARING'].includes(status) ? `
            <button class="btn btn-time" data-adjust="5" data-order="${Number(order.id)}">+5 min</button>
            <button class="btn btn-time" data-adjust="10" data-order="${Number(order.id)}">+10 min</button>
          ` : ''}
        </div></div>
      </article>
    `;
  }).join('');

  board.querySelectorAll('[data-status]').forEach((button) => button.addEventListener('click', () => {
    updateStatus(Number(button.dataset.order), button.dataset.status);
  }));
  board.querySelectorAll('[data-adjust]').forEach((button) => button.addEventListener('click', () => {
    adjustTime(Number(button.dataset.order), Number(button.dataset.adjust));
  }));
}

async function loadOrders() {
  if (busy) return;
  try {
    const data = await requestJson(`${API_BASE}/kitchen_orders.php?restaurant=${encodeURIComponent(RESTAURANT)}`);
    renderOrders(data.orders || []);
    document.getElementById('lastUpdated').textContent = `Mis à jour à ${new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })}`;
  } catch (error) {
    if (error.status === 401 || error.status === 403) {
      location.replace('login.html?role=restaurant');
      return;
    }
    showKitchenNotice(error.message, true);
    document.getElementById('ordersBoard').innerHTML = '<p class="empty-state">Impossible de charger les commandes. Réessayez.</p>';
  }
}

async function postAction(action, payload) {
  busy = true;
  try {
    await requestJson(`${API_BASE}/kitchen_orders.php?action=${encodeURIComponent(action)}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ ...payload, actor: 'kitchen_tablet' }),
    });
    await loadOrdersAfterAction();
  } catch (error) {
    showKitchenNotice(error.message, true);
  } finally {
    busy = false;
  }
}

async function loadOrdersAfterAction() {
  const data = await requestJson(`${API_BASE}/kitchen_orders.php?restaurant=${encodeURIComponent(RESTAURANT)}`);
  renderOrders(data.orders || []);
  document.getElementById('lastUpdated').textContent = `Mis à jour à ${new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })}`;
}

async function updateStatus(orderId, status) {
  await postAction('status', { order_id: orderId, status });
}

async function adjustTime(orderId, deltaMinutes) {
  await postAction('adjust-time', { order_id: orderId, delta_minutes: deltaMinutes, reason_code: 'RUSH' });
}

document.getElementById('refreshOrders').addEventListener('click', loadOrders);
document.getElementById('kitchenLogout').addEventListener('click', async () => {
  try {
    await window.HKAuth.post({ action: 'logout' });
    location.replace('login.html?role=restaurant');
  } catch (error) {
    showKitchenNotice(error.message, true);
  }
});

verifyKitchenSession().then((isRestaurant) => {
  if (!isRestaurant) return;
  loadOrders();
  window.setInterval(loadOrders, 15000);
}).catch((error) => showKitchenNotice(error.message, true));