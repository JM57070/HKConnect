const managementPrice = (cents) => (Number(cents || 0) / 100).toFixed(2);
const managementEur = (cents) => managementPrice(cents).replace('.', ',') + ' €';
const escapeManagementHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));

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

function showManagementError(message) {
  const error = document.getElementById('managementError');
  error.textContent = message;
  error.hidden = false;
}

async function loadManagement() {
  const session = await window.HKAuth.current();
  if (!session.user || session.user.role !== 'RESTAURANT') {
    location.replace('login.html?role=restaurant');
    return;
  }

  try {
    const data = await managementRequest('../api/management.php');
    document.getElementById('metricOrders').textContent = String(data.metrics.today_orders);
    document.getElementById('metricRevenue').textContent = managementEur(data.metrics.today_revenue_cents);
    document.getElementById('metricOpenOrders').textContent = String(data.metrics.open_orders);
    document.getElementById('metricCustomers').textContent = String(data.metrics.customers);
    document.getElementById('managementProductCount').textContent = `${data.products.length} produits`;
    document.getElementById('newProductCategory').innerHTML = data.categories.map((category) => `
      <option value="${category.id}">${escapeManagementHtml(category.name)}</option>
    `).join('');
    document.getElementById('newProductSubmit').disabled = data.categories.length === 0;
    document.getElementById('managementProducts').innerHTML = data.products.length
      ? data.products.map((product) => `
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
  } catch (error) {
    if (error.status === 401 || error.status === 403) {
      location.replace('login.html?role=restaurant');
      return;
    }
    showManagementError(error.message);
  }
}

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
  document.getElementById('managementError').hidden = true;
  try {
    const token = window.HKAuth.csrfToken();
    await managementRequest('../api/management.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
      body: JSON.stringify({
        action: 'propose-product-update',
        product_id: Number(form.dataset.product),
        price_cents: Math.round(price * 100),
        is_available: form.elements.available.checked,
      }),
    });
    button.textContent = 'En attente';
  } catch (error) {
    showManagementError(error.message);
    button.disabled = false;
    return;
  } finally {
    if (button.textContent !== 'En attente') button.disabled = false;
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
  document.getElementById('managementError').hidden = true;
  try {
    await managementRequest('../api/management.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.HKAuth.csrfToken() },
      body: JSON.stringify({
        action: 'propose-product-create',
        category_id: Number(form.elements.category_id.value),
        name: form.elements.name.value.trim(),
        description: form.elements.description.value.trim(),
        price_cents: Math.round(price * 100),
      }),
    });
    form.reset();
    button.textContent = 'Demande envoyée';
  } catch (error) {
    showManagementError(error.message);
    button.disabled = false;
  }
});

document.getElementById('managementLogout').addEventListener('click', async () => {
  try {
    await window.HKAuth.post({ action: 'logout' });
    location.replace('login.html?role=restaurant');
  } catch (error) {
    showManagementError(error.message);
  }
});

loadManagement();
