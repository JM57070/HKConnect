const managementPrice = (cents) => (Number(cents || 0) / 100).toFixed(2);
const managementEur = (cents) => managementPrice(cents).replace('.', ',') + ' €';
const escapeManagementHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));
const orderStatusNames = {
  PENDING: 'Nouvelle',
  ACCEPTED: 'Acceptée',
  PREPARING: 'En préparation',
  READY: 'Prête',
  COMPLETED: 'Terminée',
  CANCELLED: 'Annulée',
};
let managementRole = '';
let managementRestaurantId = null;
let managementRestaurantSlug = '';
let orderMode = '';
let orderRequestBusy = false;

async function managementRequest(url, options) {
  const response = await fetch(url, options);
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = new Error(data.error || `Erreur HTTP ${response.status}`);
    error.status = response.status;
    throw error;
  }
  return data;
}

async function managementPost(url, payload) {
  return managementRequest(url, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-CSRF-Token': window.HKAuth.csrfToken(),
    },
    body: JSON.stringify(payload),
  });
}

function showManagementError(message) {
  const error = document.getElementById('managementError');
  error.textContent = message;
  error.hidden = false;
}

function showManagementStatus(elementId, message, isError = false) {
  const status = document.getElementById(elementId);
  status.textContent = message;
  status.classList.toggle('error', isError);
  status.hidden = false;
}

function managementQuery() {
  return managementRole === 'SUPER_ADMIN' ? `?restaurant_id=${managementRestaurantId}` : '';
}

function renderProducts(products, categories) {
  document.getElementById('managementProductCount').textContent = `${products.length} produits`;
  document.getElementById('newProductCategory').innerHTML = categories.map((category) => `
    <option value="${category.id}">${escapeManagementHtml(category.name)}</option>
  `).join('');
  document.getElementById('newProductSubmit').disabled = categories.length === 0;
  document.getElementById('managementProducts').innerHTML = products.length
    ? products.map((product) => `
      <form class="management-product" data-product="${product.id}">
        <div class="management-product-name">
          <span class="badge">${escapeManagementHtml(product.category_name)}</span>
          <strong>${escapeManagementHtml(product.name)}</strong>
        </div>
        <label class="management-price">Prix (€)
          <input class="text-input" name="price" type="number" min="0" max="9999.99" step="0.01" value="${managementPrice(product.price_cents)}" required>
        </label>
        <label class="management-availability">
          <input name="available" type="checkbox" ${product.is_available ? 'checked' : ''}>
          Disponible
        </label>
        <button class="btn btn-outline btn-small" type="submit">Soumettre</button>
      </form>
    `).join('')
    : '<p class="empty-state">Aucun produit au menu.</p>';
}

function renderCustomers(customers, loyalty) {
  document.getElementById('customerCount').textContent = `${customers.length} client${customers.length === 1 ? '' : 's'} affiché${customers.length === 1 ? '' : 's'}`;
  document.getElementById('customerRows').innerHTML = customers.length
    ? customers.map((customer) => `
      <tr>
        <td>${escapeManagementHtml(customer.first_name)}</td>
        <td>${customer.email ? escapeManagementHtml(customer.email) : 'Commande sans compte'}</td>
        <td>${customer.order_count}</td>
        <td>${managementEur(customer.spend_cents)}</td>
        <td>${loyalty.earning_basis === 'ITEM' ? customer.stamp_items : customer.stamp_orders} / ${loyalty.threshold}
          ${loyalty.enabled && (loyalty.earning_basis === 'ITEM' ? customer.stamp_items : customer.stamp_orders) >= loyalty.threshold
            ? `<button class="btn btn-gold btn-small" type="button" data-redeem-customer="${customer.id}">Valider la récompense</button>`
            : ''}
        </td>
        <td>${new Date(String(customer.last_order).replace(' ', 'T')).toLocaleDateString('fr-FR')}</td>
      </tr>
    `).join('')
    : '<tr><td colspan="6">Aucun client avec commande pour ce restaurant.</td></tr>';
}

function renderStatistics(stats, metrics) {
  const totals = stats.reduce((sum, day) => ({
    orders: sum.orders + day.orders,
    revenue: sum.revenue + day.revenue_cents,
    commission: sum.commission + day.commission_cents,
  }), { orders: 0, revenue: 0, commission: 0 });
  document.getElementById('statOrders').textContent = String(totals.orders);
  document.getElementById('statRevenue').textContent = managementEur(totals.revenue);
  document.getElementById('statCommission').textContent = managementEur(totals.commission);
  document.getElementById('statCustomers').textContent = String(metrics.customers);
  document.getElementById('statisticsRows').innerHTML = stats.length
    ? stats.map((day) => `
      <tr>
        <td>${new Date(`${day.date}T12:00:00`).toLocaleDateString('fr-FR', { weekday: 'short', day: '2-digit', month: '2-digit' })}</td>
        <td>${day.orders}</td>
        <td>${managementEur(day.revenue_cents)}</td>
        <td>${managementEur(day.commission_cents)}</td>
      </tr>
    `).join('')
    : '<tr><td colspan="4">Aucune commande sur les sept derniers jours.</td></tr>';
}

function renderLoyalty(loyalty, products) {
  document.getElementById('loyaltyEnabled').checked = loyalty.enabled;
  document.getElementById('loyaltyBasis').value = loyalty.earning_basis;
  document.getElementById('loyaltyThreshold').value = String(loyalty.threshold);
  document.getElementById('loyaltyReward').value = loyalty.reward_label || '';
  document.getElementById('loyaltyMembers').textContent = String(loyalty.members_count);
  document.getElementById('loyaltyRedemptions').textContent = String(loyalty.redemptions_count);
  document.getElementById('loyaltyRewardSummary').textContent = loyalty.reward_label || 'À définir';
  const eligibleIds = new Set(loyalty.eligible_product_ids.map(Number));
  document.getElementById('loyaltyEligibleProducts').innerHTML = products.map((product) => `
    <label class="loyalty-product-option">
      <input type="checkbox" name="eligible_product_ids" value="${product.id}" ${eligibleIds.has(Number(product.id)) ? 'checked' : ''}>
      ${escapeManagementHtml(product.name)}
    </label>
  `).join('');
  updateLoyaltyBasis();
}

function updateLoyaltyBasis() {
  const isItemBasis = document.getElementById('loyaltyBasis').value === 'ITEM';
  document.getElementById('loyaltyThresholdUnit').textContent = isItemBasis ? 'articles éligibles' : 'commandes';
  document.getElementById('loyaltyEligibleProducts').hidden = !isItemBasis;
}

function renderRestaurantSettings(restaurant) {
  document.getElementById('settingIsOpen').checked = restaurant.is_open;
  document.getElementById('settingDelivery').checked = restaurant.delivery_enabled;
  document.getElementById('settingClosingTime').value = String(restaurant.closing_time || '').slice(0, 5);
  document.getElementById('settingPrepMinutes').value = String(restaurant.prep_minutes_default);
  const storeStatus = document.getElementById('storeStatus');
  storeStatus.textContent = restaurant.is_open ? 'OUVERTE' : 'FERMÉE';
  storeStatus.classList.toggle('is-open', restaurant.is_open);
  storeStatus.classList.toggle('is-closed', !restaurant.is_open);
}

async function loadManagementData() {
  const data = await managementRequest(`../api/management.php${managementQuery()}`);
  managementRestaurantId = data.restaurant.id;
  managementRestaurantSlug = data.restaurant.slug;
  document.getElementById('metricOrders').textContent = String(data.metrics.today_orders);
  document.getElementById('metricRevenue').textContent = managementEur(data.metrics.today_revenue_cents);
  document.getElementById('metricCommission').textContent = managementEur(data.metrics.today_commission_cents);
  document.getElementById('metricGuestOrders').textContent = String(data.metrics.guest_orders);
  renderProducts(data.products, data.categories);
  renderCustomers(data.customers, data.loyalty);
  renderStatistics(data.stats, data.metrics);
  renderLoyalty(data.loyalty, data.products);
  renderRestaurantSettings(data.restaurant);
  await loadOrders();
}

function renderOrders(orders) {
  const board = document.getElementById('managementOrders');
  if (!orders.length) {
    board.innerHTML = '<div class="empty-state"><strong>Aucune commande en cours</strong><span>Les nouvelles commandes apparaîtront ici.</span></div>';
    return;
  }

  const nextStatus = { PENDING: 'ACCEPTED', ACCEPTED: 'PREPARING', PREPARING: 'READY', READY: 'COMPLETED' };
  const buttonLabels = { ACCEPTED: 'Accepter', PREPARING: 'Commencer', READY: 'Marquer prête', COMPLETED: 'Terminer' };
  board.innerHTML = orders.map((order) => {
    const status = String(order.status);
    const next = nextStatus[status];
    return `
      <article class="order-card ${status === 'PENDING' ? 'order-pending' : ''}">
        <div class="order-card-heading">
          <div><p class="eyebrow">${escapeManagementHtml(order.order_number)}</p><h2>${escapeManagementHtml(order.customer_first_name || 'Client')}</h2></div>
          <span class="status-pill status-${status.toLowerCase()}">${escapeManagementHtml(orderStatusNames[status] || status)}</span>
        </div>
        <div class="order-meta">
          <span>${order.fulfillment_type === 'SUR_PLACE' ? `Sur place${order.table_label ? ` · ${escapeManagementHtml(order.table_label)}` : ''}` : escapeManagementHtml(({ A_EMPORTER: 'Click & Collect', LIVRAISON_BIENTOT: 'Livraison' })[order.fulfillment_type] || order.fulfillment_type)}</span>
          <span>Prévue : <strong>${formatManagementTime(order.promised_at)}</strong></span>
          ${Number(order.total_adjustment_minutes) ? `<span>Décalage : +${Number(order.total_adjustment_minutes)} min</span>` : ''}
        </div>
        <ul class="kitchen-items">${(order.items || []).map((item) => `
          <li><span><strong>${Number(item.quantity)}×</strong> ${escapeManagementHtml(item.name)}
            ${(item.options || []).map((option) => `<small>${escapeManagementHtml(option.name)}</small>`).join('')}</span>
            <span>${managementEur(Number(item.unit_price_cents) * Number(item.quantity))}</span></li>
        `).join('')}</ul>
        <div class="order-card-bottom"><strong>${managementEur(order.total_cents)}</strong><div class="order-actions">
          ${next ? `<button class="btn ${status === 'PENDING' ? 'btn-gold' : 'btn-outline'} btn-small" data-order-status="${next}" data-order="${Number(order.id)}">${buttonLabels[next]}</button>` : ''}
          ${['ACCEPTED', 'PREPARING'].includes(status) ? `
            <button class="btn btn-time" data-order-adjust="5" data-order="${Number(order.id)}">+5 min</button>
            <button class="btn btn-time" data-order-adjust="10" data-order="${Number(order.id)}">+10 min</button>
          ` : ''}
        </div></div>
      </article>
    `;
  }).join('');
}

function formatManagementTime(value) {
  if (!value) return 'À définir';
  const date = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? 'À définir' : date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
}

async function loadOrders() {
  if (!managementRestaurantSlug) return;
  const query = new URLSearchParams({ restaurant: managementRestaurantSlug });
  if (orderMode) query.set('mode', orderMode);
  try {
    const data = await managementRequest(`../api/kitchen_orders.php?${query}`);
    renderOrders(data.orders || []);
    document.getElementById('ordersUpdated').textContent = `Mis à jour à ${new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })}`;
  } catch (error) {
    showManagementError(error.message);
    document.getElementById('managementOrders').innerHTML = '<p class="empty-state">Impossible de charger les commandes.</p>';
  }
}

async function updateOrder(action, payload) {
  if (orderRequestBusy) return;
  orderRequestBusy = true;
  try {
    await managementPost(`../api/kitchen_orders.php?action=${encodeURIComponent(action)}`, {
      ...payload,
      restaurant_slug: managementRestaurantSlug,
      actor: 'management',
    });
    document.getElementById('managementError').hidden = true;
    await loadOrders();
  } catch (error) {
    showManagementError(error.message);
  } finally {
    orderRequestBusy = false;
  }
}

async function loadManagement() {
  try {
    const session = await window.HKAuth.current();
    if (!session.user || !['RESTAURANT', 'SUPER_ADMIN'].includes(session.user.role)) {
      location.replace('login.html');
      return;
    }

    managementRole = session.user.role;
    const isSuperAdmin = managementRole === 'SUPER_ADMIN';
    document.getElementById('adminSpaceLink').hidden = !isSuperAdmin;
    document.getElementById('managementRestaurantField').hidden = !isSuperAdmin;

    if (isSuperAdmin) {
      const { restaurants } = await managementRequest('../api/management.php?scope=restaurants');
      const selector = document.getElementById('managementRestaurant');
      selector.innerHTML = restaurants.map((restaurant) => `
        <option value="${restaurant.id}">${escapeManagementHtml(restaurant.name)}</option>
      `).join('');
      if (!restaurants.length) throw new Error('Aucun restaurant n’est disponible pour la gestion.');

      const requestedId = Number(new URLSearchParams(location.search).get('restaurant_id'));
      managementRestaurantId = restaurants.some((restaurant) => restaurant.id === requestedId)
        ? requestedId
        : restaurants[0].id;
      selector.value = String(managementRestaurantId);
      selector.addEventListener('change', async () => {
        managementRestaurantId = Number(selector.value);
        const url = new URL(location.href);
        url.searchParams.set('restaurant_id', String(managementRestaurantId));
        history.replaceState(null, '', url);
        document.getElementById('managementOrders').innerHTML = '<p class="empty-state">Chargement des commandes…</p>';
        try {
          await loadManagementData();
        } catch (error) {
          showManagementError(error.message);
        }
      });
    }

    document.querySelectorAll('[data-management-tab]').forEach((button) => {
      button.addEventListener('click', () => {
        document.querySelectorAll('[data-management-tab]').forEach((tab) => tab.classList.toggle('active', tab === button));
        document.querySelectorAll('.management-section').forEach((section) => {
          const active = section.id === `management-${button.dataset.managementTab}`;
          section.hidden = !active;
          section.classList.toggle('active', active);
        });
      });
    });

    await loadManagementData();
    window.setInterval(loadOrders, 15000);
  } catch (error) {
    if (error.status === 401 || error.status === 403) {
      location.replace('login.html');
      return;
    }
    showManagementError(error.message);
  }
}

document.getElementById('managementOrders').addEventListener('click', (event) => {
  const statusButton = event.target.closest('[data-order-status]');
  if (statusButton) {
    updateOrder('status', {
      order_id: Number(statusButton.dataset.order),
      status: statusButton.dataset.orderStatus,
    });
    return;
  }
  const adjustButton = event.target.closest('[data-order-adjust]');
  if (adjustButton) {
    updateOrder('adjust-time', {
      order_id: Number(adjustButton.dataset.order),
      delta_minutes: Number(adjustButton.dataset.orderAdjust),
      reason_code: 'RUSH',
    });
  }
});

document.getElementById('customerRows').addEventListener('click', async (event) => {
  const button = event.target.closest('[data-redeem-customer]');
  if (!button) return;
  button.disabled = true;
  try {
    const result = await managementPost('../api/management.php', {
      action: 'redeem-loyalty',
      restaurant_id: managementRestaurantId,
      customer_id: Number(button.dataset.redeemCustomer),
    });
    showManagementStatus('loyaltyNotice', `Récompense validée : ${result.reward_label}`);
    await loadManagementData();
  } catch (error) {
    showManagementError(error.message);
    button.disabled = false;
  }
});

document.querySelectorAll('[data-order-mode]').forEach((button) => {
  button.addEventListener('click', () => {
    orderMode = button.dataset.orderMode;
    document.querySelectorAll('[data-order-mode]').forEach((filter) => filter.classList.toggle('active', filter === button));
    loadOrders();
  });
});

document.getElementById('managementProducts').addEventListener('submit', async (event) => {
  const form = event.target.closest('[data-product]');
  if (!form) return;
  event.preventDefault();
  const button = form.querySelector('button[type="submit"]');
  const price = Number(form.elements.price.value);
  if (!Number.isFinite(price) || price < 0 || price > 9999.99) {
    showManagementError('Le prix doit être compris entre 0 et 9 999,99 €.');
    return;
  }
  button.disabled = true;
  try {
    await managementPost('../api/management.php', {
      action: 'propose-product-update',
      restaurant_id: managementRestaurantId,
      product_id: Number(form.dataset.product),
      price_cents: Math.round(price * 100),
      is_available: form.elements.available.checked,
    });
    button.textContent = 'En attente';
  } catch (error) {
    showManagementError(error.message);
    button.disabled = false;
  }
});

document.getElementById('newProductForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const button = document.getElementById('newProductSubmit');
  const price = Number(form.elements.price.value);
  if (!Number.isFinite(price) || price < 0 || price > 9999.99) {
    showManagementError('Le prix doit être compris entre 0 et 9 999,99 €.');
    return;
  }
  button.disabled = true;
  try {
    await managementPost('../api/management.php', {
      action: 'propose-product-create',
      restaurant_id: managementRestaurantId,
      category_id: Number(form.elements.category_id.value),
      name: form.elements.name.value.trim(),
      description: form.elements.description.value.trim(),
      price_cents: Math.round(price * 100),
    });
    form.reset();
    button.textContent = 'Demande envoyée';
  } catch (error) {
    showManagementError(error.message);
    button.disabled = false;
  }
});

document.getElementById('loyaltyBasis').addEventListener('change', updateLoyaltyBasis);
document.querySelectorAll('[data-reward]').forEach((button) => {
  button.addEventListener('click', () => {
    document.getElementById('loyaltyReward').value = button.dataset.reward;
  });
});

document.getElementById('loyaltyForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const button = document.getElementById('loyaltySave');
  button.disabled = true;
  try {
    await managementPost('../api/management.php', {
      action: 'save-loyalty',
      restaurant_id: managementRestaurantId,
      enabled: document.getElementById('loyaltyEnabled').checked,
      earning_basis: form.elements.earning_basis.value,
      threshold: Number(form.elements.threshold.value),
      reward_label: form.elements.reward_label.value.trim(),
      eligible_product_ids: [...form.querySelectorAll('[name="eligible_product_ids"]:checked')].map((input) => Number(input.value)),
    });
    showManagementStatus('loyaltyNotice', 'Règles de fidélité enregistrées.');
  } catch (error) {
    showManagementStatus('loyaltyNotice', error.message, true);
  } finally {
    button.disabled = false;
  }
});

document.getElementById('restaurantSettingsForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const button = event.currentTarget.querySelector('button[type="submit"]');
  button.disabled = true;
  try {
    await managementPost('../api/management.php', {
      action: 'update-settings',
      restaurant_id: managementRestaurantId,
      is_open: document.getElementById('settingIsOpen').checked,
      delivery_enabled: document.getElementById('settingDelivery').checked,
      closing_time: document.getElementById('settingClosingTime').value,
      prep_minutes_default: Number(document.getElementById('settingPrepMinutes').value),
    });
    showManagementStatus('settingsStatus', 'Réglages enregistrés.');
    document.getElementById('storeStatus').textContent = document.getElementById('settingIsOpen').checked ? 'OUVERTE' : 'FERMÉE';
  } catch (error) {
    showManagementStatus('settingsStatus', error.message, true);
  } finally {
    button.disabled = false;
  }
});

document.getElementById('managementLogout').addEventListener('click', async () => {
  try {
    await window.HKAuth.post({ action: 'logout' });
    location.replace('login.html');
  } catch (error) {
    showManagementError(error.message);
  }
});

loadManagement();
