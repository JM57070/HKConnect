const API_BASE = '../api';
const STATUS_LABELS = {
  PENDING: 'En attente',
  ACCEPTED: 'Acceptée',
  PREPARING: 'En préparation',
  READY: 'Prête à récupérer',
  COMPLETED: 'Terminée',
  CANCELLED: 'Annulée',
};

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));
const eur = (cents) => (Number(cents || 0) / 100).toFixed(2).replace('.', ',') + ' €';
let currentOrder = null;
let refreshTimer = null;

function startPolling(orderNumber) {
  window.clearInterval(refreshTimer);
  refreshTimer = window.setInterval(() => loadOrder(orderNumber, false), 15000);
}

async function requestJson(url, options) {
  const response = await fetch(url, options);
  const data = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(data.error || `Erreur HTTP ${response.status}`);
  return data;
}

function showError(message) {
  const error = document.getElementById('trackError');
  error.textContent = message;
  error.hidden = false;
}

function formatTime(value) {
  if (!value) return null;
  const date = new Date(String(value).replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) return null;
  return date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
}

function renderOrder(order) {
  currentOrder = order;
  document.getElementById('trackError').hidden = true;
  document.getElementById('trackResult').hidden = false;
  document.getElementById('trackedNumber').textContent = order.order_number;
  const status = document.getElementById('trackedStatus');
  status.textContent = STATUS_LABELS[order.status] || order.status;
  status.className = `status-pill status-${String(order.status).toLowerCase()}`;
  document.getElementById('trackedRestaurant').textContent = order.restaurant?.name || '';
  document.getElementById('trackTotal').textContent = eur(order.total_cents);
  document.getElementById('fulfillmentText').textContent = ({
    A_EMPORTER: 'À emporter',
    SUR_PLACE: order.table_label ? `Sur place · ${order.table_label}` : 'Sur place',
    LIVRAISON_BIENTOT: 'Livraison',
  })[order.fulfillment_type] || order.fulfillment_type;

  const promisedTime = formatTime(order.timestamps?.promised_at);
  document.getElementById('promisedTime').textContent = promisedTime
    ? `Aujourd’hui vers ${promisedTime}`
    : order.status === 'PENDING' ? 'En attente d’acceptation' : 'Heure à confirmer';
  document.getElementById('remainingTime').textContent = order.timestamps?.remaining_minutes !== null
    && order.timestamps?.remaining_minutes !== undefined
    ? `${order.timestamps.remaining_minutes} min restantes`
    : '';
  document.getElementById('trackedItems').innerHTML = (order.items || []).map((item) => `
    <li><span><strong>${Number(item.quantity)}×</strong> ${escapeHtml(item.name)}
      ${(item.options || []).map((option) => `<small>${escapeHtml(option.name)}</small>`).join('')}</span>
      <span>${eur(Number(item.unit_price_cents) * Number(item.quantity))}</span></li>
  `).join('');
  const last = order.eta?.last_adjustment;
  document.getElementById('lastAdjustment').textContent = last
    ? `Dernière mise à jour : ${last.delta_minutes > 0 ? '+' : ''}${last.delta_minutes} min`
    : '';

  const alert = document.getElementById('etaAlert');
  alert.hidden = !order.eta?.dirty;
  if (order.eta?.dirty) {
    const delta = Number(order.eta.total_adjustment_minutes || 0);
    document.getElementById('etaMessage').textContent = delta
      ? `Votre heure estimée a été ajustée de ${delta > 0 ? '+' : ''}${delta} min.`
      : 'Votre heure estimée a été mise à jour.';
  }
}

async function loadOrder(orderNumber, showLoadingError = true) {
  if (!orderNumber) return;
  try {
    const data = await requestJson(`${API_BASE}/order_status.php?order_number=${encodeURIComponent(orderNumber)}`);
    renderOrder(data.order);
  } catch (error) {
    if (showLoadingError) {
      document.getElementById('trackResult').hidden = true;
      showError(error.message);
    }
  }
}

async function acknowledgeEta() {
  if (!currentOrder?.order_number || !currentOrder.eta?.version) return;
  const button = document.getElementById('acknowledgeEta');
  button.disabled = true;
  try {
    const data = await requestJson(`${API_BASE}/order_status.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        order_number: currentOrder.order_number,
        eta_version: currentOrder.eta.version,
      }),
    });
    if (data.acknowledged) {
      currentOrder.eta.dirty = false;
      document.getElementById('etaAlert').hidden = true;
    } else {
      await loadOrder(currentOrder.order_number);
    }
  } catch (error) {
    showError(error.message);
  } finally {
    button.disabled = false;
  }
}

document.getElementById('trackForm').addEventListener('submit', (event) => {
  event.preventDefault();
  const orderNumber = document.getElementById('orderNumberInput').value.trim().toUpperCase();
  document.getElementById('orderNumberInput').value = orderNumber;
  const url = new URL(window.location.href);
  url.searchParams.set('order_number', orderNumber);
  window.history.replaceState({}, '', url);
  loadOrder(orderNumber);
  startPolling(orderNumber);
});
document.getElementById('acknowledgeEta').addEventListener('click', acknowledgeEta);

const initialOrderNumber = new URLSearchParams(window.location.search).get('order_number');
if (initialOrderNumber) {
  document.getElementById('orderNumberInput').value = initialOrderNumber.toUpperCase();
  loadOrder(initialOrderNumber.toUpperCase());
  startPolling(initialOrderNumber.toUpperCase());
}